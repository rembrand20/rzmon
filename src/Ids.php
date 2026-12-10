<?php
declare(strict_types=1);

/**
 * Intrusion detection (pagina 🛡️ IDS). De agent verzamelt; hier wordt vergeleken met wat normaal is.
 *
 * - Aan/uit (ids_enabled, standaard uit) en Leren/Blokkeren (ids_mode): leren = alleen melden,
 *   blokkeren = brute force ook echt blokkeren (lokaal op die server, nftables-tabel "rzmon" van de agent).
 * - Basismeting: de eerste ids_baseline_hours van een server wordt alleen vastgelegd wat er is (bestanden,
 *   gebruikers, poorten, SUID, modules, login-IP's); daarna is elke afwijking een incident.
 * - Incidenten: warning (1) of critical (2). Critical gaat ook naar Pushover, ook tijdens stille uren.
 *   Dezelfde gebeurtenis binnen 24 uur wordt opgeteld bij het bestaande incident.
 * - Blokkeren: per server, eerst ids_block_hours, bij herhaling ids_repeat_days. Nooit automatisch: privé-
 *   adressen (LAN), RzSense zelf en de whitelist (1.83.0, IDS → Blokkades). Met de hand kan ook een LAN-adres (behalve het eigen IP).
 * - Bestanden bewaken (FIM): paden uit ids_fim (algemeen) en hosts.ids_fim (per server). De agent stuurt alleen
 *   wat veranderd is; hier wordt altijd vergeleken met de eigen basismeting (kind 'fim': hash|grootte|rechten|eigenaar),
 *   dus een rapport dat twee keer binnenkomt geeft geen dubbele incidenten.
 */
final class Ids
{
    public const SEVERITY = [1 => 'warning', 2 => 'critical'];
    // Bestanden waarvan een wijziging critical is (andere gevoelige bestanden: warning)
    private const CRIT_FILES = ['#^/root/\.ssh/authorized_keys$#', '#^/etc/sudoers(\.d/.*)?$#', '#^/etc/ld\.so\.preload$#', '#^/etc/pam\.d/#'];
    // Sinds agent 1.54.0 ("fv":2) bewaakt: de eerste keer stil vastleggen (anders na de update een incident per bestand)
    private const FILES_V2 = '#^(/etc/pam\.d/|/etc/(hosts|resolv\.conf|environment)$|/var/spool/(at|cron/atjobs)/|/root/\.(bashrc|bash_profile|profile)$|/etc/systemd/user/|/root/\.config/systemd/user/|/home/[^/]+/\.config/systemd/user/)#';
    /** Honeypot-gebruikers (1.81.0): standaard, aan te vullen bij Instellingen → Bescherming */
    public const DECOY_USERS = 'admin test guest user oracle ubuntu pi ftp support postgres';
    // Diensten die bij elke start een willekeurige poort kiezen: alleen de naam telt
    private const RANDOM_PORT_PROCS = ['rpc.statd', 'rpc.mountd', 'rpcbind', 'rpc.rquotad', 'avahi-daemon', 'chronyd', 'dhclient', 'NetworkManager'];
    private const BAD_PORTS = [1337, 4444, 4445, 5555, 6666, 6667, 6697, 12345, 31337];
    public const FIM_MAX_PATHS = 20;
    // Meer dan zoveel wijzigingen onder één pad in één rapport: één incident met de lijst
    private const FIM_BULK = 10;

    public static function enabled(): bool
    {
        return setting('ids_enabled', '0') === '1';
    }

    public static function blocking(): bool
    {
        return self::enabled() && setting('ids_mode', 'learn') === 'block';
    }

    /** Regels voor de testlijst van de agent: IDS aan + modus, en de te blokkeren IP's (ip <tab> verloopt, 0 = nooit). */
    public static function agentLines(int $hostId): array
    {
        // Isoleren en gebruikers vergrendelen (1.88.0): los van het IDS, het is een opdracht van een beheerder
        $resp = self::responseLines($hostId);
        if (!self::enabled()) {
            return $resp;
        }
        $out = [implode("\t", [0, 'ids', self::blocking() ? 'block' : 'learn']), ...$resp];
        // Bestanden bewaken: e <tab> epoch, p <tab> ernst <tab> pad, x <tab> uitsluiten (base64, één regel)
        $paths = self::fimPaths($hostId);
        if ($paths) {
            $cfg = "e\t" . (int) q('SELECT fim_epoch FROM ids_state WHERE host_id = ?', [$hostId])->fetchColumn() . "\n";
            foreach ($paths as $p) {
                $cfg .= "p\t{$p['s']}\t{$p['p']}\n";
            }
            foreach (parse_list((string) setting('ids_fim_exclude', '')) as $x) {
                $cfg .= "x\t$x\n";
            }
            $out[] = implode("\t", [0, 'fim', base64_encode($cfg)]);
        }
        // 1.174.0 (agent 1.77.0): op TrueNAS alleen blokkeren als de beheerder het voor deze server heeft toegestaan
        if ((int) q('SELECT truenas_fw FROM hosts WHERE id = ?', [$hostId])->fetchColumn() === 1) {
            $out[] = implode("\t", [0, 'truenas_fw', 1]);
        }
        if (self::blocking()) {
            foreach (self::blocksFor($hostId) as $b) {
                $out[] = implode("\t", [0, 'block', $b['ip'], $b['until'] ? strtotime($b['until']) : 0]);
            }
        }
        if (($port = self::decoyPort()) !== null) {
            $out[] = implode("\t", [0, 'decoy', $port]);
        }
        // Bekende aanvallers (1.82.0): bereiken voor een aparte set in de firewall (alleen in de modus blokkeren)
        foreach (IpIntel::agentNets() as $net) {
            $out[] = implode("\t", [0, 'knet', $net]);
        }
        // 1.89.0: logs van webdiensten (SWAG, Home Assistant, Vaultwarden)
        array_push($out, ...WebLog::agentLines());
        // 1.87.0: ook uitgaand naar bekende aanvallers blokkeren, en processen stoppen (webshell)
        if (self::blocking() && setting('ids_outbound_block', '0') === '1') {
            $out[] = implode("\t", [0, 'outblock', 1]);
        }
        array_push($out, ...self::killLines($hostId));
        return $out;
    }

    // ------------------------------------------------------------------ Windows (1.315.0, Windows-agent 0.3.0)

    /** Groepen waar een nieuw lid een critical is: beheerders van de server of het domein */
    private const WIN_ADMIN_GROUPS = '/^(administrators|administrateurs|administratoren|domain admins|enterprise admins|schema admins|backup operators|remote desktop users|dnsadmins)$/i';

    /**
     * Beveiligingsgebeurtenissen van een Windows-server (de agent stuurt alleen wat ertoe doet): nieuwe service of
     * geplande taak, nieuwe gebruiker, lid van een beheerdersgroep, logboek gewist, malware, Defender uitgezet,
     * verdacht PowerShell-script, en een webserver of database die een shell start.
     * @param array<string, mixed> $ctx
     * @param array<int|string, mixed> $events
     */
    private static function windowsEvents(array $ctx, array $events): void
    {
        $s = static fn($v, int $n = 200) => mb_substr(trim((string) $v), 0, $n);
        foreach (array_slice($events, 0, 200) as $e) {
            if (!is_array($e)) {
                continue;
            }
            $name = $s($e['name'] ?? '');
            $by = $s($e['user'] ?? '', 100);
            $byTxt = $by !== '' && $by !== '-' ? ' · ' . t('door {u}', ['u' => $by]) : '';
            match ((string) ($e['k'] ?? '')) {
                'service' => self::incident($ctx, 1, 'win_service', $name, t('Nieuwe service geïnstalleerd: {n}', ['n' => $name]),
                    t('Programma') . ': ' . $s($e['path'] ?? '', 300) . ($by !== '' ? ' · ' . t('account') . ' ' . $by : '') . ' · '
                    . t('Zo blijft een aanvaller na een herstart aanwezig. Kwam hij van een installatie of van jou? Dan kun je dit afhandelen.')),
                'task' => self::incident($ctx, 1, 'win_task', $name, t('Nieuwe geplande taak: {n}', ['n' => $name]) . $byTxt,
                    t('Een taak die op een vaste tijd of bij het opstarten draait. Aanvallers gebruiken dit om terug te komen.')),
                'user' => self::incident($ctx, 1, 'win_user', $name, t('Nieuwe of aangezette gebruiker: {n}', ['n' => $name]) . $byTxt, t('Een account op deze server.')),
                'group' => self::incident($ctx, preg_match(self::WIN_ADMIN_GROUPS, $s($e['group'] ?? '')) ? 2 : 1, 'win_group', $name . '|' . $s($e['group'] ?? ''),
                    t('{n} toegevoegd aan de groep {g}', ['n' => $name, 'g' => $s($e['group'] ?? '')]) . $byTxt,
                    t('Lid van een beheerdersgroep = alle rechten op deze server (of het domein). Was jij dit niet, dan is dit een teken van inbraak.')),
                'logclear' => self::incident($ctx, 2, 'win_logclear', (string) ($e['ch'] ?? ''), t('Logboek gewist ({c})', ['c' => $s($e['ch'] ?? '', 60)]) . $byTxt,
                    t('Aanvallers wissen het logboek om hun sporen uit te wissen.')),
                'malware' => self::incident($ctx, 2, 'win_malware', $name . '|' . $s($e['path'] ?? ''), t('Microsoft Defender vond malware: {n}', ['n' => $name]),
                    t('Bestand') . ': ' . $s($e['path'] ?? '', 300) . (($e['act'] ?? '') !== '' ? ' · ' . t('actie') . ': ' . $s($e['act'], 60) : '')),
                'av_off' => self::incident($ctx, 2, 'win_av_off', 'rt', t('Realtime-bescherming van Microsoft Defender uitgezet'),
                    t('Malware zet de virusscanner vaak eerst uit. Zet hem weer aan, tenzij je een andere virusscanner gebruikt.')),
                'ps' => self::incident($ctx, 2, 'win_ps', $name . '|' . md5((string) ($e['cmd'] ?? '')), t('Verdacht PowerShell-script ({n})', ['n' => $name]),
                    $s($e['cmd'] ?? '', 400) . (($e['path'] ?? '') !== '' ? ' · ' . $s($e['path'], 200) : '')),
                'proc' => self::incident($ctx, 2, 'proc_suspicious', basename(str_replace('\\', '/', (string) ($e['parent'] ?? ''))) . '|' . basename(str_replace('\\', '/', $name)),
                    t('Webserver of database start een shell: {p} → {c}', ['p' => basename(str_replace('\\', '/', (string) ($e['parent'] ?? ''))), 'c' => basename(str_replace('\\', '/', $name))]),
                    $s($e['cmd'] ?? '', 400) . ($by !== '' ? ' · ' . t('gebruiker') . ' ' . $by : '') . ' · ' . t('Een webserver of database die een opdrachtregel start, is vaak een webshell of een aanval.')),
                default => null,
            };
        }
    }

    /**
     * Microsoft Defender: realtime-bescherming uit, of definities ouder dan 7 dagen
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $av
     */
    private static function windowsDefender(array $ctx, array $av): void
    {
        if (empty($av['present'])) {
            return;   // geen Defender: een andere virusscanner (die ziet RzSense niet)
        }
        if (empty($av['rt']) || empty($av['on'])) {
            self::incident($ctx, 2, 'win_av_off', 'rt', t('Microsoft Defender staat uit (realtime-bescherming)'),
                t('Zonder realtime-bescherming wordt malware niet tegengehouden. Zet hem weer aan, tenzij je een andere virusscanner gebruikt.'));
        }
        if (is_numeric($av['sig_age'] ?? null) && (int) $av['sig_age'] > 7) {
            self::incident($ctx, 1, 'win_av_old', 'sig', t('Definities van Microsoft Defender zijn {n} dagen oud', ['n' => (int) $av['sig_age']]),
                t('Windows Update haalt nieuwe definities; staat die uit of lukt hij niet?'));
        }
    }

    // ------------------------------------------------------------------ isoleren en gebruikers (1.88.0)

    /** Regels voor de agent: isoleren (tot, toegestane netwerken) en te vergrendelen of vrij te geven gebruikers */
    private static function responseLines(int $hostId): array
    {
        $out = [];
        $h = q('SELECT isolate_until, isolate_allow FROM hosts WHERE id = ?', [$hostId])->fetch();
        if ($h && $h['isolate_until'] && strtotime((string) $h['isolate_until']) > time()) {
            $allow = array_values(array_unique(array_merge(parse_list((string) setting('trusted_networks', '')), parse_list((string) $h['isolate_allow']))));
            $out[] = implode("\t", [0, 'isolate', strtotime((string) $h['isolate_until']), implode(' ', array_slice($allow, 0, 50))]);
        }
        foreach (q('SELECT username, action FROM ids_userlocks WHERE host_id = ? AND created_at >= ?', [$hostId, date('Y-m-d H:i:s', time() - 86400)])->fetchAll() as $u) {
            $out[] = implode("\t", [0, 'userlock', $u['username'], $u['action']]);
        }
        return $out;
    }

    /** Server isoleren: $hours 1–72; het IP van de beheerder mag erbij (en je LAN, en RzSense zelf) */
    public static function isolate(int $hostId, int $hours, string $by, string $byIp, string $reason = ''): void
    {
        $until = date('Y-m-d H:i:s', time() + max(1, min(72, $hours)) * 3600);
        q('UPDATE hosts SET isolate_until = ?, isolate_by = ?, isolate_allow = ?, isolate_state = ?, isolate_reason = ?, isolate_at = ? WHERE id = ?',
            [$until, mb_substr($by, 0, 64), @inet_pton($byIp) !== false ? $byIp : null, 'wacht op de agent', $reason !== '' ? mb_substr($reason, 0, 255) : null, now(), $hostId]);
        $name = (string) q('SELECT name FROM hosts WHERE id = ?', [$hostId])->fetchColumn();
        ActionLog::by($by, $hostId, 'isolate', t('Isoleren gevraagd'), t('tot {t}', ['t' => $until]) . ($reason !== '' ? ' · ' . $reason : '') . ($byIp !== '' ? ' · ' . t('toegestaan: {ip}', ['ip' => $byIp]) : ''));
        Monitor::sysInfo('isolate', $hostId, $name, '🧱 ' . t('Server geïsoleerd: {name}', ['name' => $name]),
            fn() => t('{name} is geïsoleerd door {by}: alleen RzSense, je LAN en {ip} kunnen er nog bij, tot {t}', ['name' => $name, 'by' => $by, 'ip' => $byIp, 't' => date('d-m H:i', strtotime($until))]), force: 1);   // 1.278.1: altijd via alle kanalen, hoge prioriteit
    }

    public static function unisolate(int $hostId, string $by): void
    {
        q('UPDATE hosts SET isolate_until = NULL, isolate_state = ? WHERE id = ?', ['wordt opgeheven', $hostId]);
        $name = (string) q('SELECT name FROM hosts WHERE id = ?', [$hostId])->fetchColumn();
        ActionLog::by($by, $hostId, 'isolate', t('Isolatie opheffen gevraagd'));
        Monitor::sysInfo('isolate', $hostId, $name, '🔓 ' . t('Isolatie opgeheven: {name}', ['name' => $name]), fn() => t('{name} is weer gewoon bereikbaar (door {by})', ['name' => $name, 'by' => $by]), force: 0);   // 1.278.1: ook altijd via alle kanalen
    }

    /** 1.172.0: servers die nu geïsoleerd zijn (voor de banner bovenaan de pagina) */
    public static function isolated(): array
    {
        return array_map(static fn($h) => ['id' => (int) $h['id'], 'name' => (string) $h['name'], 'address' => (string) $h['address'], 'until' => $h['isolate_until'],
            'at' => $h['isolate_at'], 'by' => (string) $h['isolate_by'], 'reason' => (string) $h['isolate_reason'], 'state' => (string) $h['isolate_state']],
            q('SELECT id, name, address, isolate_until, isolate_at, isolate_by, isolate_reason, isolate_state FROM hosts WHERE isolate_until > NOW() ORDER BY isolate_at DESC, name')->fetchAll());
    }

    /** Stand van de agent: iso (actief, uit, fout) en de uitkomst van gebruikers vergrendelen */
    public static function agentState(array $host, array $in): void
    {
        $hid = (int) $host['id'];
        if (is_array($in['iso'] ?? null)) {
            $st = (string) ($in['iso']['state'] ?? '');
            $prev = (string) ($host['isolate_state'] ?? q('SELECT isolate_state FROM hosts WHERE id = ?', [$hid])->fetchColumn());
            if ($st !== '' && $st !== $prev && !($prev === 'fout: ' . ($in['iso']['err'] ?? '') && $st === 'error')) {   // 1.226.0: alleen als het verandert
                ActionLog::add($hid, 'agent', 'isolate', match ($st) { 'active' => t('Server geïsoleerd'), 'off' => t('Isolatie opgeheven'), default => t('Isoleren mislukt') },
                    $st === 'error' ? (string) ($in['iso']['err'] ?? '') : '', $st !== 'error', '', null, 'agent');
            }
            q('UPDATE hosts SET isolate_state = ? WHERE id = ?', [mb_substr($st === 'error' ? 'fout: ' . ($in['iso']['err'] ?? '') : $st, 0, 255), $hid]);
            if ($st === 'off') {
                q('UPDATE hosts SET isolate_until = NULL WHERE id = ? AND isolate_until <= ?', [$hid, now()]);   // verlopen
            }
        }
        foreach (array_slice((array) ($in['userlock'] ?? []), 0, 20) as $u) {
            [$name, $act, $res] = [(string) ($u[0] ?? ''), (string) ($u[1] ?? ''), (string) ($u[2] ?? '')];
            $n = q('UPDATE ids_userlocks SET done_at = ?, result = ? WHERE host_id = ? AND username = ? AND action = ? AND done_at IS NULL', [now(), mb_substr($res, 0, 50), $hid, $name, $act])->rowCount();
            if ($n > 0) {   // 1.226.0: de uitkomst één keer in het logboek
                ActionLog::add($hid, 'agent', 'userlock', $act === 'lock' ? t('Gebruiker {u} vergrendeld', ['u' => $name]) : t('Gebruiker {u} vrijgegeven', ['u' => $name]),
                    $act === 'lock' && $res === 'ok' ? t('processen van deze gebruiker gestopt') : $res, $res === 'ok', '', null, 'agent');
            }
        }
    }

    /** Gebruiker op een server vergrendelen (en zijn processen stoppen) of weer vrijgeven */
    public static function userLock(int $hostId, string $user, bool $lock, string $by): true|string
    {
        if (!preg_match('/^[a-z_][a-z0-9._-]{0,31}$/', $user) || $user === 'root') {
            return t('Ongeldige gebruikersnaam (root kan niet)');
        }
        q('INSERT INTO ids_userlocks (host_id, username, action, created_by, created_at) VALUES (?, ?, ?, ?, ?)
           ON DUPLICATE KEY UPDATE action = VALUES(action), created_by = VALUES(created_by), created_at = VALUES(created_at), done_at = NULL, result = NULL',
            [$hostId, $user, $lock ? 'lock' : 'unlock', mb_substr($by, 0, 64), now()]);
        $name = (string) q('SELECT name FROM hosts WHERE id = ?', [$hostId])->fetchColumn();
        ActionLog::by($by, $hostId, 'userlock', $lock ? t('Gebruiker {u} vergrendelen gevraagd', ['u' => $user]) : t('Gebruiker {u} vrijgeven gevraagd', ['u' => $user]));
        return true;
    }

    public static function userLocks(int $hostId): array
    {
        return q('SELECT username, action, created_by, created_at, done_at, result FROM ids_userlocks WHERE host_id = ? ORDER BY created_at DESC', [$hostId])->fetchAll();
    }

    // ------------------------------------------------------------------ tijdlijn per IP (1.88.0)

    /** Alles wat RzSense van één IP-adres weet, over al je servers, nieuwste eerst */
    public static function timeline(string $ip): array
    {
        $ev = [];
        $add = static function (?string $at, string $src, string $text, ?string $host = null, ?int $sev = null) use (&$ev) {
            if ($at) {
                $ev[] = ['at' => $at, 'src' => $src, 'text' => mb_substr($text, 0, 300), 'host' => $host, 'sev' => $sev];
            }
        };
        foreach (q('SELECT i.created_at, i.last_seen, i.severity, i.title, i.hits, h.name FROM ids_incidents i JOIN hosts h ON h.id = i.host_id WHERE i.ip = ? ORDER BY i.id DESC LIMIT 200', [$ip])->fetchAll() as $r) {
            $add($r['created_at'], 'ids', $r['title'] . ((int) $r['hits'] > 1 ? " ({$r['hits']}×)" : ''), $r['name'], (int) $r['severity']);
        }
        foreach (q('SELECT b.created_at, b.removed_at, b.removed_by, b.until, b.reason, h.name FROM ids_blocks b JOIN hosts h ON h.id = b.host_id WHERE b.ip = ? ORDER BY b.id DESC LIMIT 100', [$ip])->fetchAll() as $r) {
            $add($r['created_at'], 'block', t('Geblokkeerd') . ': ' . self::reasonText((string) $r['reason']), $r['name']);
            $add($r['removed_at'], 'unblock', t('Gedeblokkeerd') . ($r['removed_by'] ? ' · ' . self::reasonText((string) $r['removed_by']) : ''), $r['name']);
        }
        foreach (q("SELECT a.created_at, a.title, a.type, a.kind, h.name FROM access_log a JOIN hosts h ON h.id = a.host_id
                    WHERE JSON_UNQUOTE(JSON_EXTRACT(a.detail, '$.ip')) = ? ORDER BY a.id DESC LIMIT 200", [$ip])->fetchAll() as $r) {
            $add($r['created_at'], $r['kind'] === 'authfail' ? 'fail' : 'login', $r['title'], $r['name']);
        }
        foreach (q('SELECT created_at, status, title FROM alerts WHERE ip = ? ORDER BY id DESC LIMIT 200', [$ip])->fetchAll() as $r) {
            $add($r['created_at'], 'alert', $r['title'], 'RzSense');
        }
        foreach (q('SELECT l.created_at, l.ok, l.how, u.username FROM login_log l JOIN users u ON u.id = l.user_id WHERE l.ip = ? ORDER BY l.id DESC LIMIT 100', [$ip])->fetchAll() as $r) {
            $add($r['created_at'], (int) $r['ok'] ? 'login' : 'fail', ((int) $r['ok'] ? t('Ingelogd in RzSense') : t('Mislukte login in RzSense')) . ": {$r['username']} (" . t((string) $r['how']) . ')', 'RzSense');
        }
        foreach (q('SELECT created_at, until, reason FROM rz_blocks WHERE net = ?', [$ip])->fetchAll() as $r) {
            $add($r['created_at'], 'block', t('Geblokkeerd in RzSense') . ': ' . self::reasonText((string) $r['reason']), 'RzSense');
        }
        foreach (q("SELECT created_at, removed_at, removed_by, reason FROM block_log WHERE kind = 'rz' AND value = ?", [$ip])->fetchAll() as $r) {
            $add($r['created_at'], 'block', t('Geblokkeerd in RzSense') . ': ' . self::reasonText((string) $r['reason']), 'RzSense');
            $add($r['removed_at'], 'unblock', t('Gedeblokkeerd in RzSense'), 'RzSense');
        }
        usort($ev, static fn($a, $b) => strcmp($b['at'], $a['at']));
        $wl = Whitelist::ruleFor($ip);
        return [
            'ip' => $ip, 'cc' => IpIntel::lookupCountry($ip), 'bad' => IpIntel::bad($ip), 'internal' => self::internalIp($ip),
            'whitelist' => $wl ? ['until' => $wl['until'], 'value' => $wl['value']] : null,
            'blocked_rz' => (bool) Security::blockFor($ip),
            'blocked_ids' => q('SELECT h.name FROM ids_blocks b JOIN hosts h ON h.id = b.host_id WHERE b.ip = ? AND b.removed_at IS NULL AND (b.until IS NULL OR b.until > NOW())', [$ip])->fetchAll(PDO::FETCH_COLUMN),
            'first' => $ev ? end($ev)['at'] : null, 'events' => array_slice($ev, 0, 400),
            'hosts' => array_values(array_unique(array_filter(array_column($ev, 'host')))),
        ];
    }

    /** Honeypot-poort (1.81.0), of null (uit) */
    public static function decoyPort(): ?int
    {
        $p = (int) setting('ids_decoy_port', '2323');
        return $p >= 1 && $p <= 65535 ? $p : null;
    }

    /** Honeypot-gebruikers (kleine letters), zonder de namen op de whitelist (1.83.0) */
    public static function decoyUsers(): array
    {
        return array_values(array_diff(array_unique(array_map('strtolower', parse_list((string) setting('ids_decoy_users', self::DECOY_USERS)))), Whitelist::values('decoy')));
    }

    /**
     * Te blokkeren IP's voor een server: zijn eigen blokkades, en (1.81.0, "automatische blokkades op alle servers")
     * de automatische van de andere servers. Per IP één regel, met de langste duur.
     */
    public static function blocksFor(int $hostId): array
    {
        $shared = setting('ids_block_shared', '1') === '1';
        $out = [];
        foreach (q('SELECT ip, until, auto FROM ids_blocks WHERE removed_at IS NULL AND (until IS NULL OR until > NOW()) AND (host_id = ?' . ($shared ? ' OR auto = 1' : '') . ')',
            [$hostId])->fetchAll() as $b) {
            if (Whitelist::ip((string) $b['ip']) || ((int) $b['auto'] === 1 && self::isAgentIp((string) $b['ip']))) {
                continue;   // whitelist: nergens blokkeren; 1.262.0: een eigen agent-server niet automatisch
            }
            unset($b['auto']);
            $cur = $out[$b['ip']] ?? null;
            if (!$cur || ($cur['until'] !== null && ($b['until'] === null || $b['until'] > $cur['until']))) {
                $out[$b['ip']] = $b;
            }
        }
        return array_values($out);
    }

    /** Redenen van blokkades: zo bewaard (Nederlands), voor de lezer in zijn taal via I18n::stored (1.84.1) */
    public const REASONS = ['Honeypot-gebruiker: {user}', 'Honeypot-poort {port}', 'Brute force: {n} mislukte SSH-logins in {win} min', 'met de hand',
        'automatisch: {n} mislukte logins ({user})', '{n} mislukte logins binnen {m} minuten', 'Nooit blokkeren (IDS)', '{by}, via de whitelist', 'automatisch',
        'Web: aanvalspad {path}', 'Web: scanner {ua}', '{src}: {n} mislukte logins', 'Web: veel 404 (zoekt naar lekken)', 'Web: veel 401/403 (raadt wachtwoorden)',
        'Web: verzoeken zonder bekende hostnaam (scant je IP-adres)'];
    public const REASONS_OLD = ['Lokaas-gebruiker: {user}' => 'Honeypot-gebruiker: {user}', 'Lokaas-poort {port}' => 'Honeypot-poort {port}',
        // 1.221.3: "SWAG:" heet nu "Web:" (het gaat om de nginx-log van elke reverse proxy, niet alleen SWAG)
        'SWAG: aanvalspad {path}' => 'Web: aanvalspad {path}', 'SWAG: scanner {ua}' => 'Web: scanner {ua}',
        'SWAG: veel 404 (zoekt naar lekken)' => 'Web: veel 404 (zoekt naar lekken)', 'SWAG: veel 401/403 (raadt wachtwoorden)' => 'Web: veel 401/403 (raadt wachtwoorden)',
        'SWAG: verzoeken zonder bekende hostnaam (scant je IP-adres)' => 'Web: verzoeken zonder bekende hostnaam (scant je IP-adres)'];

    public static function reasonText(?string $r): ?string
    {
        return I18n::stored($r, self::REASONS, self::REASONS_OLD);
    }

    /** Blokkades met de teksten (reden, door) in de taal van de lezer */
    public static function readable(array $rows): array
    {
        foreach ($rows as &$r) {
            foreach (['reason', 'created_by', 'by', 'removed_by'] as $k) {
                if (isset($r[$k])) {
                    $r[$k] = self::reasonText((string) $r[$k]);
                }
            }
        }
        return $rows;
    }

    public static function activeBlocks(?int $hostId = null): array
    {
        return q('SELECT b.*, h.name AS host_name FROM ids_blocks b JOIN hosts h ON h.id = b.host_id
                  WHERE b.removed_at IS NULL AND (b.until IS NULL OR b.until > NOW())' . ($hostId ? ' AND b.host_id = ?' : '') . ' ORDER BY b.created_at DESC',
            $hostId ? [$hostId] : [])->fetchAll();
    }

    // ------------------------------------------------------------------ rapport verwerken

    /** Rapport van de agent: $ids = IDS-gegevens, $auth = logins, $ports = luisterende poorten. */
    public static function process(array $host, array $ids, array $auth, array $ports): void
    {
        if (!self::enabled()) {
            return;
        }
        $hid = (int) $host['id'];
        $st = q('SELECT * FROM ids_state WHERE host_id = ?', [$hid])->fetch();
        if (!$st) {
            $until = date('Y-m-d H:i:s', time() + 3600 * max(0, (int) setting('ids_baseline_hours', 24)));
            q('INSERT INTO ids_state (host_id, baseline_until, fim_epoch) VALUES (?, ?, ?)', [$hid, $until, time()]);
            $st = ['baseline_until' => $until];
        }
        $fw = (array) ($ids['fw'] ?? []);
        q('UPDATE ids_state SET last_report = NOW(), fw_state = ?, fw_error = ? WHERE host_id = ?',
            [mb_substr((string) ($fw['state'] ?? ''), 0, 20), mb_substr((string) ($fw['err'] ?? ''), 0, 255), $hid]);
        foreach ((array) ($fw['hits'] ?? []) as $ip => $n) {
            q('UPDATE ids_blocks SET hits = GREATEST(hits, ?) WHERE host_id = ? AND ip = ? AND removed_at IS NULL', [(int) $n, $hid, (string) $ip]);
        }

        $learning = strtotime($st['baseline_until']) > time();
        // Pakketupdate in het afgelopen kwartier: gewijzigde bestanden zijn dan waarschijnlijk de update
        $updating = (int) ($ids['pkg'] ?? 0) > time() - 900;
        $ctx = ['host' => $host, 'learning' => $learning,
            'users' => array_map(static fn($u) => strtolower((string) ($u[0] ?? '')), array_slice((array) ($ids['users'] ?? []), 0, 1000))];
        q('UPDATE ids_state SET decoy_state = ? WHERE host_id = ?', [isset($ids['decoy_err']) ? mb_substr((string) $ids['decoy_err'], 0, 100) : null, $hid]);

        // Gebruikers en groepen eerst: die veranderen ook passwd/shadow/group, dat hoeft niet apart
        $userChange = self::users($ctx, (array) ($ids['users'] ?? []));
        $userChange = self::groups($ctx, $ids['groups'] ?? null) || $userChange;
        self::files($ctx, (array) ($ids['files'] ?? []), $updating, $userChange, (int) ($ids['fv'] ?? 1));
        self::decoyHits($ctx, (array) ($ids['decoy'] ?? []));
        self::kevPorts($ctx);
        self::ports($ctx, $ports);
        self::simpleSet($ctx, 'suid', (array) ($ids['suid'] ?? []), 'suid_new', t('Nieuw SUID-bestand'), t('Kan gebruikt worden om root te worden.'), isset($ids['suid']));
        self::simpleSet($ctx, 'module', (array) ($ids['modules'] ?? []), 'module_new', t('Nieuwe kernelmodule'), t('Geladen sinds de vorige controle.'), isset($ids['modules']));
        self::simpleSet($ctx, 'pkg', array_slice((array) ($ids['pkgdiff'] ?? []), 0, 100), 'pkg_changed', t('Systeembestand wijkt af van het pakket'),
            t('rpm -Va / debsums: de inhoud komt niet overeen met het geïnstalleerde pakket.'), isset($ids['pkgdiff']));
        foreach (array_slice((array) ($ids['procs'] ?? []), 0, 20) as $p) {
            $exe = (string) ($p['exe'] ?? '');
            $memfd = str_starts_with($exe, '/memfd:');
            self::incident($ctx, $memfd ? 1 : 2, 'proc_suspicious', $exe,
                ($memfd ? t('Programma zonder bestand (memfd)') : t('Verdacht proces')) . ': ' . $exe,
                'pid ' . (int) ($p['pid'] ?? 0) . ' · ' . t('gebruiker') . ' ' . ($p['user'] ?? '?') . ' · ' . mb_substr((string) ($p['cmd'] ?? ''), 0, 300));
        }
        foreach (array_slice((array) ($ids['conns'] ?? []), 0, 20) as $c) {
            $peer = (string) ($c['peer'] ?? '');
            $ip = self::hostOf($peer);
            if (($c['kind'] ?? '') === 'shell') {
                self::incident($ctx, 2, 'revshell', ($c['proc'] ?? '') . '|' . $ip, t('Mogelijke reverse shell: {proc} verbonden met {peer}', ['proc' => $c['proc'] ?? '?', 'peer' => $peer]),
                    'pid ' . (int) ($c['pid'] ?? 0) . ' · ' . t('lokaal') . ' ' . ($c['local'] ?? ''), $ip);
            } else {
                self::incident($ctx, 1, 'outbound', $peer, t('Verbinding naar verdachte poort') . ': ' . $peer . ' (' . ($c['proc'] ?? '?') . ')',
                    t('Poorten als {ports} worden vaak door malware gebruikt.', ['ports' => implode(', ', self::BAD_PORTS)]), $ip);
            }
        }
        // Agent 1.56.0 (RzSense 1.87.0): webshell, automatisch startende diensten, uitgaande verbindingen, gestopte processen
        if (setting('ids_webshell', '1') === '1') {
            self::webshells($ctx, (array) ($ids['web'] ?? []));
        }
        // 1.315.0: Windows-agent: beveiligingsgebeurtenissen uit de Windows-logboeken, en Microsoft Defender
        if (isset($ids['win']) && is_array($ids['win'])) {
            self::windowsEvents($ctx, $ids['win']);
        }
        if (is_array($ids['win_av'] ?? null)) {
            self::windowsDefender($ctx, $ids['win_av']);
        }
        self::killResults($hid, (array) ($ids['killed'] ?? []));
        if (setting('ids_persist', '1') === '1' && isset($ids['units'])) {
            // Tijdens een pakketupdate: stil vastleggen (die zet zelf diensten aan)
            self::simpleSet($updating ? ['learning' => true] + $ctx : $ctx, 'unit', (array) $ids['units'], 'unit_new', t('Nieuwe automatisch startende dienst'),
                t('Een systemd-service of -timer die bij het opstarten (of op een vaste tijd) draait. Zo blijft een aanvaller na een herstart aanwezig. Kwam hij niet van een pakket of van jou? Kijk wat hij start: systemctl cat <naam>.'), true);
        }
        if (setting('ids_outbound', '1') === '1') {
            self::outbound($ctx, (array) ($ids['out'] ?? []));
        }
        // Hardening (1.88.0): score, en een incident als iets slechter wordt
        if (is_array($ids['hard'] ?? null) && Hardening::enabled()) {
            Hardening::store($host, $ids['hard'], fn(int $sev, string $type, string $key, string $title, string $detail) => self::incident($ctx, $sev, $type, $key, $title, $detail));
        }
        self::logins($ctx, $auth);
        if (is_array($ids['fim'] ?? null)) {
            q('UPDATE ids_state SET fim_count = ? WHERE host_id = ?', [max(0, (int) ($ids['fim']['n'] ?? 0)), $hid]);
            self::fim($ctx, $ids['fim']);
        } elseif (!self::fimPaths($hid)) {
            q("DELETE FROM ids_baseline WHERE host_id = ? AND kind = 'fim'", [$hid]);   // niets meer bewaakt
            q('UPDATE ids_state SET fim_count = NULL WHERE host_id = ?', [$hid]);
        }
        if (is_array($ids['fimc'] ?? null)) {
            $cand = array_filter(array_map('strval', array_slice($ids['fimc'], 0, 30)), fn($p) => preg_match('#^/[A-Za-z0-9._/-]{1,100}$#', $p));
            q('UPDATE ids_state SET fim_cand = ? WHERE host_id = ?', [mb_substr(implode(' ', $cand), 0, 1000), $hid]);
        }
    }

    // ------------------------------------------------------------------ bestanden bewaken (FIM)

    /** Lijst met paden opschonen: [['p' => '/pad', 's' => 1|2], …] (absoluut, niet /, /proc, /sys, /dev of /run). */
    public static function cleanFim(mixed $list): array
    {
        $out = [];
        foreach (array_slice(is_array($list) ? $list : [], 0, self::FIM_MAX_PATHS) as $e) {
            $p = preg_replace('#/+#', '/', trim((string) (is_array($e) ? ($e['p'] ?? '') : $e)));
            if ($p !== '/' && strlen($p) > 1) {
                $p = rtrim($p, '/');
            }
            if ($p === '' || $p[0] !== '/' || $p === '/' || strlen($p) > 300 || preg_match('/[\x00-\x1f]/', $p)
                || preg_match('#^/(proc|sys|dev|run)(/|$)#', $p) || isset($out[$p])) {
                continue;
            }
            $out[$p] = ['p' => $p, 's' => (int) (is_array($e) ? ($e['s'] ?? 1) : 1) === 2 ? 2 : 1];
        }
        return array_values($out);
    }

    /** Uitsluiten: patronen gescheiden door spaties, bv. *.log cache/ */
    public static function cleanFimExclude(string $v): string
    {
        return implode(' ', array_slice(array_filter(parse_list(mb_substr($v, 0, 2000)), fn($x) => strlen($x) <= 100 && !preg_match('/[\x00-\x1f]/', $x)), 0, 30));
    }

    /** Paden voor één server: de algemene lijst plus die van de server (de server wint bij hetzelfde pad). */
    public static function fimPaths(int $hostId): array
    {
        $all = [];
        foreach (self::cleanFim(json_decode((string) setting('ids_fim', '[]'), true)) as $p) {
            $all[$p['p']] = $p;
        }
        $own = q('SELECT ids_fim FROM hosts WHERE id = ?', [$hostId])->fetchColumn();
        foreach (self::cleanFim(json_decode((string) $own, true)) as $p) {
            $all[$p['p']] = $p;
        }
        return array_slice(array_values($all), 0, 2 * self::FIM_MAX_PATHS);
    }

    /**
     * Rapport van de agent: c = nieuw of veranderd [pad, grootte, rechten, eigenaar, hash, ernst, bewaakt pad],
     * d = verdwenen [pad, ernst, bewaakt pad], b = nieuw bewaakt pad (stil vastleggen), u = niet meer bewaakt,
     * full = de hele lijst (eerste keer of na een nieuwe basismeting).
     */
    private static function fim(array $ctx, array $fim): void
    {
        $hid = (int) $ctx['host']['id'];
        $full = !empty($fim['full']);
        $known = q("SELECT item, value FROM ids_baseline WHERE host_id = ? AND kind = 'fim'", [$hid])->fetchAll(PDO::FETCH_KEY_PAIR);
        $quiet = $ctx['learning'] || ($full && !$known);   // de eerste lijst is de basismeting
        $up = db()->prepare("INSERT INTO ids_baseline (host_id, kind, item, value) VALUES (?, 'fim', ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
        $del = db()->prepare("DELETE FROM ids_baseline WHERE host_id = ? AND kind = 'fim' AND item = ?");
        $entry = static function (mixed $e): ?array {
            $e = (array) $e;
            $path = mb_substr((string) ($e[0] ?? ''), 0, 255);
            if ($path === '' || $path[0] !== '/') {
                return null;
            }
            return ['path' => $path, 'size' => max(0, (int) ($e[1] ?? 0)), 'mode' => preg_replace('/[^0-7]/', '', (string) ($e[2] ?? '')),
                'owner' => mb_substr(preg_replace('/[^A-Za-z0-9._:-]/', '', (string) ($e[3] ?? '')), 0, 64),
                'hash' => preg_replace('/[^0-9a-fm.]/', '', (string) ($e[4] ?? '')), 'sev' => (int) ($e[5] ?? 1) === 2 ? 2 : 1,
                'root' => mb_substr((string) ($e[6] ?? ''), 0, 255)];
        };
        $val = static fn(array $x) => mb_substr("{$x['hash']}|{$x['size']}|{$x['mode']}|{$x['owner']}", 0, 255);

        foreach (array_slice((array) ($fim['b'] ?? []), 0, 20000) as $e) {
            if ($x = $entry($e)) {
                $up->execute([$hid, $x['path'], $val($x)]);
            }
        }
        foreach (array_slice((array) ($fim['u'] ?? []), 0, 20000) as $p) {
            $del->execute([$hid, mb_substr((string) $p, 0, 255)]);
        }
        $events = [];
        $seen = [];
        foreach (array_slice((array) ($fim['c'] ?? []), 0, 20000) as $e) {
            if (!($x = $entry($e))) {
                continue;
            }
            $seen[$x['path']] = true;
            $old = $known[$x['path']] ?? null;
            if ($old === $val($x)) {
                continue;
            }
            $up->execute([$hid, $x['path'], $val($x)]);
            if (!$quiet) {
                $events[$x['root']][] = ['op' => $old === null ? '+' : '~', 'x' => $x, 'old' => $old];
            }
        }
        foreach (array_slice((array) ($fim['d'] ?? []), 0, 20000) as $e) {
            $e = (array) $e;
            $path = mb_substr((string) ($e[0] ?? ''), 0, 255);
            if (!isset($known[$path])) {
                continue;
            }
            $del->execute([$hid, $path]);
            if (!$quiet) {
                $x = ['path' => $path, 'sev' => (int) ($e[1] ?? 1) === 2 ? 2 : 1, 'root' => mb_substr((string) ($e[2] ?? ''), 0, 255)];
                $events[$x['root']][] = ['op' => '-', 'x' => $x, 'old' => $known[$path]];
            }
        }
        if ($full) {
            // Volledige lijst: wat er niet in staat, wordt niet (meer) bewaakt
            foreach (array_keys($known) as $p) {
                if (!isset($seen[$p])) {
                    $del->execute([$hid, $p]);
                }
            }
        }
        // 1.398.0: de agent werkt zichzelf bij met een bestand van deze RzSense: dat is RzSense zelf, geen inbraak
        foreach ($events as $root => $list) {
            $events[$root] = array_values(array_filter($list, fn($ev) => !self::ownAgentFile($ev)));
            if (!$events[$root]) {
                unset($events[$root]);
            }
        }
        if (!$events) {
            return;
        }
        $ignored = array_flip(q("SELECT item FROM ids_baseline WHERE host_id = ? AND kind = 'ignore' AND (item LIKE 'fim|%' OR item LIKE 'fim\_bulk|%')",
            [$hid])->fetchAll(PDO::FETCH_COLUMN));
        foreach ($events as $root => $list) {
            if (isset($ignored["fim_bulk|$root"])) {
                continue;   // "niet meer bewaken" bij een bundel: dit hele pad
            }
            $list = array_values(array_filter($list, fn($ev) => !isset($ignored['fim|' . $ev['x']['path']])));
            if (!$list) {
                continue;
            }
            if (count($list) > self::FIM_BULK) {
                $n = ['+' => 0, '~' => 0, '-' => 0];
                foreach ($list as $ev) {
                    $n[$ev['op']]++;
                }
                $sum = implode(', ', array_filter([$n['+'] ? t('{n} nieuw', ['n' => $n['+']]) : '', $n['~'] ? t('{n} gewijzigd', ['n' => $n['~']]) : '', $n['-'] ? t('{n} verwijderd', ['n' => $n['-']]) : '']));
                $lines = array_map(fn($ev) => ['+' => '＋ ', '~' => '✎ ', '-' => '✕ '][$ev['op']] . $ev['x']['path'], array_slice($list, 0, 25));
                self::incident($ctx, max(array_map([self::class, 'fimSev'], $list)), 'fim_bulk', $root, t('{n} bestanden gewijzigd in {root}', ['n' => count($list), 'root' => $root]),
                    "$sum:\n" . implode("\n", $lines) . (count($list) > 25 ? "\n… " . t('en nog {n}', ['n' => count($list) - 25]) : ''), null, false, true);
            } else {
                foreach ($list as $ev) {
                    [$title, $detail] = self::fimText($ev);
                    self::incident($ctx, self::fimSev($ev), 'fim', $ev['x']['path'], $title, $detail, null, false, true);
                }
            }
        }
    }

    /**
     * 1.398.0: een wijziging door een agent-update van RzSense zelf? Alleen de bestanden van de agent in /usr/local/bin,
     * en alleen als de nieuwe inhoud precies een bestand is dat deze RzSense uitlevert (de Go-agent, zijn handtekening,
     * of de bash-agent). Een ander bestand onder die naam blijft gewoon een melding. Weghalen van de tijdelijke map van
     * de installatie (rzsense-install.*, vroeger .rzsense-new.*) en van rzsense.new mag altijd.
     * @param array<string, mixed> $ev
     */
    public static function ownAgentFile(array $ev): bool
    {
        $p = (string) ($ev['x']['path'] ?? '');
        $tmp = (bool) preg_match('#^/usr/local/bin/(\.rzsense-new\.[A-Za-z0-9]+|rzsense-install\.[A-Za-z0-9]+)/rzsense(\.sig(\.pq)?)?$#', $p);
        if (!$tmp && !preg_match('#^/usr/local/bin/(rzsense(\.new|\.check)?|\.rzsense-(new|check)|rzmon-agent\.sh)$#', $p)) {
            return false;
        }
        if (($ev['op'] ?? '') === '-') {
            return $tmp || in_array(basename($p), ['rzsense.new', 'rzsense.check', '.rzsense-new', '.rzsense-check'], true);
        }
        return isset(self::ownAgentHashes()[strtolower((string) ($ev['x']['hash'] ?? ''))]);
    }

    /** @return array<string, true> SHA-256 van de bestanden die RzSense als agent uitlevert */
    private static function ownAgentHashes(): array
    {
        static $h = null;
        if ($h === null) {
            $h = [];
            foreach (array_merge(glob(SM_ROOT . '/agent-win/dist/rzsense-linux-*') ?: [], [SM_ROOT . '/agent/rzmon-agent.sh']) as $f) {
                if (is_file($f) && filesize($f) < 64 * 1024 * 1024 && ($s = hash_file('sha256', $f))) {
                    $h[$s] = true;
                }
            }
        }
        return $h;
    }

    /** Ernst van een wijziging: die van het pad, of critical als er SUID/SGID bij kwam. */
    private static function fimSev(array $ev): int
    {
        $sev = $ev['x']['sev'];
        if ($ev['op'] !== '-') {
            $oldMode = $ev['old'] !== null ? octdec((string) (explode('|', $ev['old'])[2] ?? '0') ?: '0') : 0;
            if ((octdec($ev['x']['mode'] ?: '0') & 06000) & ~$oldMode) {
                $sev = 2;
            }
        }
        return $sev;
    }

    /** Titel en uitleg van één wijziging (nooit de inhoud, alleen hash, grootte, rechten en eigenaar). */
    private static function fimText(array $ev): array
    {
        $x = $ev['x'];
        $path = $x['path'];
        $hash = static fn(string $h) => $h === '' ? '?' : (str_starts_with($h, 'm') ? t('te groot voor een hash') : substr($h, 0, 12) . '…');
        $size = static fn($b) => Checks::bytes((float) $b);
        if ($ev['op'] === '-') {
            [, $s, $m, $o] = array_pad(explode('|', (string) $ev['old']), 4, '');
            return [t('Bestand verwijderd') . ": $path", t('Was {size} · rechten {mode} · eigenaar {owner}', ['size' => $size($s), 'mode' => $m, 'owner' => $o])];
        }
        if ($ev['op'] === '+') {
            return [t('Nieuw bestand') . ": $path", t('Bestond nog niet.') . ' ' . t('{size} · rechten {mode} · eigenaar {owner}', ['size' => $size($x['size']), 'mode' => $x['mode'], 'owner' => $x['owner']]) . ' · SHA-256 ' . $hash($x['hash'])];
        }
        [$h, $s, $m, $o] = array_pad(explode('|', (string) $ev['old']), 4, '');
        $parts = [];
        if ($h !== $x['hash']) {
            $parts[] = str_starts_with($x['hash'], 'm') ? t('Groot bestand: tijd of grootte gewijzigd') : t('Inhoud gewijzigd') . ': SHA-256 ' . $hash($h) . ' → ' . $hash($x['hash']);
        }
        if ((string) $s !== (string) $x['size']) {
            $parts[] = $size($s) . ' → ' . $size($x['size']);
        }
        if ($m !== $x['mode']) {
            $parts[] = t('rechten') . " $m → {$x['mode']}";
        }
        if ($o !== $x['owner']) {
            $parts[] = t('eigenaar') . " $o → {$x['owner']}";
        }
        $rights = $h === $x['hash'];
        return [($rights ? t('Rechten gewijzigd') : t('Bestand gewijzigd')) . ': ' . $path, ucfirst(implode(' · ', $parts)) . '.'];
    }

    private static function files(array $ctx, array $files, bool $updating, bool $userChange, int $fv = 1): void
    {
        if (!$files) {
            return;
        }
        $hid = (int) $ctx['host']['id'];
        $known = q("SELECT item, value FROM ids_baseline WHERE host_id = ? AND kind = 'file'", [$hid])->fetchAll(PDO::FETCH_KEY_PAIR);
        // Eerste rapport met de extra bestanden van agent 1.54.0: die stil vastleggen
        $v2quiet = false;
        if ($fv >= 2 && !q("SELECT 1 FROM ids_baseline WHERE host_id = ? AND kind = 'seen' AND item = 'files_v2'", [$hid])->fetchColumn()) {
            q("INSERT IGNORE INTO ids_baseline (host_id, kind, item) VALUES (?, 'seen', 'files_v2')", [$hid]);
            $v2quiet = true;
        }
        $up = db()->prepare("INSERT INTO ids_baseline (host_id, kind, item, value) VALUES (?, 'file', ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
        foreach (array_slice($files, 0, 1000, true) as $path => $hash) {
            $path = mb_substr((string) $path, 0, 255);
            $hash = preg_replace('/[^0-9a-f]/', '', (string) $hash);
            if ($hash === '' || ($known[$path] ?? null) === $hash) {
                continue;
            }
            $up->execute([$hid, $path, $hash]);
            if ($ctx['learning'] || $updating || ($userChange && preg_match('#^/etc/(passwd|shadow|group|gshadow)$#', $path))
                || ($v2quiet && !isset($known[$path]) && preg_match(self::FILES_V2, $path))) {
                continue;
            }
            $crit = (bool) array_filter(self::CRIT_FILES, fn($re) => preg_match($re, $path));
            $new = !isset($known[$path]);
            self::incident($ctx, $crit ? 2 : 1, 'file', $path, ($new ? t('Nieuw bestand') : t('Bestand gewijzigd')) . ': ' . $path,
                $new ? t('Dit bestand bestond nog niet.') : t('De inhoud is veranderd (SHA-256), buiten een pakketupdate om.'));
        }
    }

    /** @return bool true als er een gebruiker bij kwam of veranderde */
    private static function users(array $ctx, array $users): bool
    {
        if (!$users) {
            return false;
        }
        $changed = false;
        $hid = (int) $ctx['host']['id'];
        $known = q("SELECT item, value FROM ids_baseline WHERE host_id = ? AND kind = 'user'", [$hid])->fetchAll(PDO::FETCH_KEY_PAIR);
        $up = db()->prepare("INSERT INTO ids_baseline (host_id, kind, item, value) VALUES (?, 'user', ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
        foreach (array_slice($users, 0, 1000) as $u) {
            [$name, $uid] = [mb_substr((string) ($u[0] ?? ''), 0, 64), (string) (int) ($u[1] ?? -1)];
            if ($name === '') {
                continue;
            }
            // Tweede account met UID 0: altijd critical, ook tijdens de basismeting
            if ($uid === '0' && $name !== 'root') {
                self::incident($ctx, 2, 'uid0', $name, t('Tweede root-account: {name} (UID 0)', ['name' => $name]), t('Een account met UID 0 heeft volledige rechten; een klassieke achterdeur.'), null, true);
            }
            if (($known[$name] ?? null) === $uid) {
                continue;
            }
            $up->execute([$hid, $name, $uid]);
            $changed = true;
            if (!$ctx['learning'] && !isset($known[$name])) {
                self::incident($ctx, 1, 'user_new', $name, t('Nieuwe gebruiker: {name} (UID {uid})', ['name' => $name, 'uid' => $uid]), t('Toegevoegd aan /etc/passwd.'));
            }
        }
        return $changed;
    }

    /**
     * Leden van groepen die (bijna) root zijn: wheel, sudo, docker, root, adm, lxd (agent 1.54.0). Er komt iemand bij:
     * critical. Het eerste rapport is de basismeting. @return bool true als er iets veranderde
     */
    private static function groups(array $ctx, mixed $groups): bool
    {
        if (!is_array($groups)) {
            return false;
        }
        $hid = (int) $ctx['host']['id'];
        $known = array_flip(q("SELECT item FROM ids_baseline WHERE host_id = ? AND kind = 'group'", [$hid])->fetchAll(PDO::FETCH_COLUMN));
        $first = !$known && !q("SELECT 1 FROM ids_baseline WHERE host_id = ? AND kind = 'seen' AND item = 'groups'", [$hid])->fetchColumn();
        q("INSERT IGNORE INTO ids_baseline (host_id, kind, item) VALUES (?, 'seen', 'groups')", [$hid]);
        $now = [];
        foreach (array_slice($groups, 0, 20, true) as $g => $members) {
            if (!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', (string) $g)) {
                continue;
            }
            foreach (array_slice((array) $members, 0, 200) as $m) {
                if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', (string) $m)) {
                    $now["$g|$m"] = true;
                }
            }
        }
        $changed = false;
        foreach (array_keys($now) as $item) {
            if (isset($known[$item])) {
                continue;
            }
            q("INSERT IGNORE INTO ids_baseline (host_id, kind, item) VALUES (?, 'group', ?)", [$hid, $item]);
            $changed = true;
            if (!$first && !$ctx['learning']) {
                [$g, $m] = explode('|', $item, 2);
                self::incident($ctx, 2, 'group_add', $item, t('{user} toegevoegd aan de groep {group}', ['user' => $m, 'group' => $g]),
                    t('Lid van {group} is (bijna) hetzelfde als root. Was jij dit niet, verwijder het dan met: gpasswd -d {user} {group}', ['group' => $g, 'user' => $m]));
            }
        }
        foreach (array_keys($known) as $item) {
            if (!isset($now[$item])) {
                q("DELETE FROM ids_baseline WHERE host_id = ? AND kind = 'group' AND item = ?", [$hid, $item]);
                $changed = true;
            }
        }
        return $changed;
    }

    /**
     * Verbindingen met de honeypot-poort (1.81.0). Van buiten: incident en meteen blokkeren (in de modus blokkeren);
     * vanaf je eigen netwerk: critical (waarschijnlijk een besmet apparaat; LAN-adressen worden nooit automatisch geblokkeerd).
     */
    private static function decoyHits(array $ctx, array $ips): void
    {
        $port = self::decoyPort();
        $own = OwnCert::serverIps();
        foreach (array_slice($ips, 0, 50) as $ip) {
            $ip = (string) $ip;
            if (@inet_pton($ip) === false || ip_in_list($ip, ['127.0.0.0/8', '::1/128']) || in_array($ip, $own, true)) {
                continue;   // RzSense zelf (bv. een poortscan) telt niet
            }
            if (self::internalIp($ip)) {
                self::incident($ctx, 2, 'decoy_port', $ip, t('Honeypot-poort {port} benaderd vanaf {ip} (je eigen netwerk)', ['port' => $port, 'ip' => $ip]),
                    t('Niemand gebruikt deze poort; een apparaat in je eigen netwerk dat hem probeert, scant je netwerk. Waarschijnlijk is het besmet: zoek uit welk apparaat dit is.'), $ip);
            } else {
                $blocked = self::autoBlock($ctx['host'], $ip, t('Honeypot-poort {port}', ['port' => $port]));
                self::incident($ctx, 1, 'decoy_port', $ip, t('Honeypot-poort {port} benaderd vanaf {ip}', ['port' => $port, 'ip' => $ip]),
                    t('Niemand gebruikt deze poort, dus dit is een scanner.') . ($blocked ? " · ⛔ $blocked" : ''), $ip);
            }
        }
    }

    /**
     * Luisterende poort van een pakket met een actief misbruikte kwetsbaarheid (CISA KEV, pagina Kwetsbaarheden): critical
     * (1.82.0). De agent meldt al welke pakketten op welke poort luisteren; elke 6 uur per server bekeken.
     */
    private static function kevPorts(array $ctx): void
    {
        $hid = (int) $ctx['host']['id'];
        if (!Vulns::enabled() || strtotime((string) q('SELECT kev_at FROM ids_state WHERE host_id = ?', [$hid])->fetchColumn()) > time() - 6 * 3600) {
            return;
        }
        q('UPDATE ids_state SET kev_at = NOW() WHERE host_id = ?', [$hid]);
        $exposed = [];
        foreach ((array) json_decode((string) q('SELECT exposed FROM vuln_inventory WHERE host_id = ?', [$hid])->fetchColumn(), true) as $e) {
            if (is_array($e) && isset($e[0], $e[1])) {
                $exposed[(string) $e[0]][] = (int) $e[1] . '/' . (($e[2] ?? 'tcp') === 'udp' ? 'udp' : 'tcp');
            }
        }
        if (!$exposed) {
            return;
        }
        $rows = q("SELECT f.package, f.cve, f.fixed_version FROM vuln_findings f JOIN vuln_cve c ON c.cve = f.cve WHERE f.host_id = ? AND c.kev = 1
                   AND NOT EXISTS (SELECT 1 FROM vuln_ignore i WHERE i.cve = f.cve AND (i.package IS NULL OR i.package = f.package) AND (i.host_id IS NULL OR i.host_id = f.host_id) AND (i.until IS NULL OR i.until >= CURDATE()))",
            [$hid])->fetchAll();
        $per = [];
        foreach ($rows as $r) {
            if (isset($exposed[$r['package']])) {
                $per[$r['package']]['cves'][] = $r['cve'];
                $per[$r['package']]['fix'] = $r['fixed_version'] ?: ($per[$r['package']]['fix'] ?? null);
            }
        }
        foreach ($per as $pkg => $x) {
            $cves = array_values(array_unique($x['cves']));
            $ports = implode(', ', array_unique($exposed[$pkg]));
            self::incident($ctx, 2, 'kev_port', $pkg, t('Open poort met een actief misbruikte kwetsbaarheid: {pkg} ({ports})', ['pkg' => $pkg, 'ports' => $ports]),
                t('{cves} staat op de lijst van CISA (KEV): aanvallers gebruiken dit nu al. {pkg} luistert op {ports}.', ['cves' => implode(', ', array_slice($cves, 0, 5)), 'pkg' => $pkg, 'ports' => $ports])
                . ' ' . ($x['fix'] ? t('Werk bij naar {v} (pagina Kwetsbaarheden).', ['v' => $x['fix']]) : t('Er is nog geen update: zet de poort zo nodig dicht.')), null, false, true);
        }
    }

    private static function ports(array $ctx, array $ports): void
    {
        if (!$ports) {
            return;
        }
        $hid = (int) $ctx['host']['id'];
        $known = q("SELECT item FROM ids_baseline WHERE host_id = ? AND kind = 'port'", [$hid])->fetchAll(PDO::FETCH_COLUMN);
        $known = array_flip($known);
        $ins = db()->prepare("INSERT IGNORE INTO ids_baseline (host_id, kind, item, value) VALUES (?, 'port', ?, ?)");
        foreach (array_slice($ports, 0, 500) as $p) {
            $proc = (string) ($p['proc'] ?? '');
            $port = (int) ($p['port'] ?? 0);
            if ($port <= 0 || $proc === '') {
                continue;   // zonder proces (kernel, bv. NFS): niet te beoordelen
            }
            $key = in_array($proc, self::RANDOM_PORT_PROCS, true) ? "proc:$proc" : "$port";
            if (isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $ins->execute([$hid, $key, $proc]);
            if (!$ctx['learning']) {
                self::incident($ctx, 1, 'port_new', $key, t('Nieuwe luisterende poort: {port} ({proc})', ['port' => $port, 'proc' => $proc]), t('Luistert op {addr}.', ['addr' => $p['addr'] ?? '?']));
            }
        }
    }

    /** Lijst die alleen kan groeien (SUID-bestanden, kernelmodules): nieuw = incident. */
    private static function simpleSet(array $ctx, string $kind, array $items, string $type, string $label, string $detail, bool $reported): void
    {
        if (!$reported) {
            return;
        }
        $hid = (int) $ctx['host']['id'];
        $known = array_flip(q('SELECT item FROM ids_baseline WHERE host_id = ? AND kind = ?', [$hid, $kind])->fetchAll(PDO::FETCH_COLUMN));
        // De eerste lijst (bv. de eerste SUID-scan, die op de achtergrond loopt) is altijd de basismeting
        $first = !$known && !q("SELECT 1 FROM ids_baseline WHERE host_id = ? AND kind = 'seen' AND item = ?", [$hid, $kind])->fetchColumn();
        q("INSERT IGNORE INTO ids_baseline (host_id, kind, item) VALUES (?, 'seen', ?)", [$hid, $kind]);
        $ins = db()->prepare('INSERT IGNORE INTO ids_baseline (host_id, kind, item) VALUES (?, ?, ?)');
        foreach (array_slice($items, 0, 2000) as $item) {
            $item = mb_substr((string) $item, 0, 255);
            if ($item === '' || isset($known[$item])) {
                continue;
            }
            $ins->execute([$hid, $kind, $item]);
            if (!$ctx['learning'] && !$first) {
                self::incident($ctx, 1, $type, $item, "$label: $item", $detail);
            }
        }
    }

    // ------------------------------------------------------------------ webshell en uitgaand (1.87.0)

    /** Vrijgeven of "Dit is normaal" gebruikt? (dan geen incident en niets stoppen) */
    public static function ignored(int $hid, string $type, string $key): bool
    {
        return (bool) q("SELECT 1 FROM ids_baseline WHERE host_id = ? AND kind = 'ignore' AND item = ?", [$hid, mb_substr("$type|$key", 0, 255)])->fetchColumn();
    }

    /**
     * Webshell: een shell of netwerkprogramma gestart door een webserver (of als webgebruiker). Critical; in de modus
     * blokkeren (en met "proces stoppen" aan) stopt de agent het proces. Vrijgeven = voortaan niet meer (per webserver,
     * programma en het begin van de opdracht).
     */
    private static function webshells(array $ctx, array $list): void
    {
        $hid = (int) $ctx['host']['id'];
        foreach (array_slice($list, 0, 20) as $w) {
            $web = mb_substr((string) ($w['web'] ?? '?'), 0, 40);
            $tool = mb_substr((string) ($w['tool'] ?? '?'), 0, 40);
            $cmd = mb_substr((string) ($w['cmd'] ?? ''), 0, 300);
            // Handtekening: webserver, programma en de eerste twee woorden van de opdracht (zonder getallen)
            $words = array_slice(preg_split('/\s+/', trim((string) preg_replace('/\d+/', '#', $cmd))) ?: [], 0, 2);
            $key = "$web|$tool|" . implode(' ', $words);
            if (Edr::isSelfCmd($cmd) || self::ignored($hid, 'webshell', $key)) {   // 1.132.0: RzSense zelf (kenmerk of eigen cron)
                continue;
            }
            $kill = self::blocking() && setting('ids_webshell_kill', '0') === '1' && (int) ($w['pid'] ?? 0) > 1;
            $local = $kill && AgentAudit::isOff($hid, 'ids_block');   // 1.400.0: op deze server uitgezet
            $kill = $kill && !$local;
            self::incident($ctx, 2, 'webshell', $key, t('Mogelijke webshell: {web} start {tool}', ['web' => $web, 'tool' => $tool]),
                'pid ' . (int) ($w['pid'] ?? 0) . ' · ' . t('gebruiker') . ' ' . ($w['user'] ?? '?') . ' · ' . $cmd . ' · '
                . t('Een webserver hoort geen shell of netwerkprogramma te starten. Waarschijnlijk is via een lek in een website een opdracht uitgevoerd.')
                . ($kill ? ' · ⛔ ' . t('proces wordt gestopt') : '') . ($local ? ' · 🔒 ' . t('niet gestopt: op deze server uitgezet (IDS_BLOCK=0)') : ''), null, true);
            if ($kill) {
                q('INSERT IGNORE INTO ids_kills (host_id, pid, start, dkey, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$hid, (int) $w['pid'], (int) ($w['start'] ?? 0), mb_substr($key, 0, 255), now()]);
            }
        }
    }

    /** Uitkomst van "proces stoppen" van de agent: [pid, starttijd, ok|weg|fout] */
    private static function killResults(int $hid, array $list): void
    {
        foreach (array_slice($list, 0, 50) as $k) {
            [$pid, $start, $res] = [(int) ($k[0] ?? 0), (int) ($k[1] ?? 0), (string) ($k[2] ?? '')];
            $row = q('SELECT id, dkey FROM ids_kills WHERE host_id = ? AND pid = ? AND start = ? AND done_at IS NULL', [$hid, $pid, $start])->fetch();
            if (!$row) {
                continue;
            }
            $label = ['ok' => t('gestopt'), 'weg' => t('was al gestopt'), 'fout' => t('stoppen mislukt'), 'eigen' => t('niet gestopt: hoort bij RzSense')][$res] ?? $res;
            q('UPDATE ids_kills SET done_at = ?, result = ? WHERE id = ?', [now(), mb_substr($label, 0, 100), $row['id']]);
            ActionLog::add($hid, 'agent', 'kill', t('Proces {pid} {what}', ['pid' => $pid, 'what' => $label]), (string) $row['dkey'], $res === 'fout' ? false : ($res === 'ok' ? true : null), '', null, 'agent');
            q("UPDATE ids_incidents SET detail = LEFT(CONCAT(REPLACE(detail, ?, ''), ?), 1000) WHERE host_id = ? AND type = 'webshell' AND dkey = ? AND created_at >= NOW() - INTERVAL 1 DAY",
                [' · ⛔ ' . t('proces wordt gestopt'), " · ⛔ pid $pid $label", $hid, $row['dkey']]);
            // Endpoint-regels (1.110.0): "proces 123 wordt gestopt" → "pid 123 gestopt"
            q("UPDATE ids_incidents SET detail = LEFT(REPLACE(detail, ?, ?), 1000) WHERE host_id = ? AND type = 'edr' AND created_at >= NOW() - INTERVAL 1 DAY",
                [t('proces {pid} wordt gestopt', ['pid' => $pid]), "pid $pid $label", $hid]);
        }
    }

    /**
     * Aanval in de log van een webdienst (1.89.0): incident, en in de modus blokkeren (met "blokkeren" aan bij de logs)
     * een automatische blokkade. Via "automatische blokkades op alle servers" komt die ook op de server met SWAG.
     */
    public static function webAttack(array $host, string $src, string $ip, string $title, string $detail, string $reason, ?array $wpath = null): void
    {
        $ctx = ['host' => $host, 'learning' => false, 'users' => []];
        $blocked = self::blocking() && setting('weblog_block', '0') === '1' ? self::autoBlock($host, $ip, $reason) : null;
        self::incident($ctx, 1, 'web_attack', "$src|$ip", $title, $detail . ($blocked ? " · ⛔ $blocked" : ''), $ip);
        if ($wpath) {
            // 1.222.0: het pad (sites en diensten) bij het incident; bij een herhaling de aantallen per site optellen
            $row = q('SELECT id, wpath FROM ids_incidents WHERE host_id = ? AND type = ? AND dkey = ? ORDER BY id DESC LIMIT 1', [$host['id'], 'web_attack', mb_substr("$src|$ip", 0, 255)])->fetch();
            if ($row) {
                $old = json_decode((string) ($row['wpath'] ?? ''), true) ?: [];
                $by = [];
                foreach (array_merge((array) ($old['sites'] ?? []), $wpath['sites'] ?? []) as $x) {
                    $k = $x[0] . '|' . $x[1];
                    $by[$k] = isset($by[$k]) ? [$x[0], $x[1], $x[2] ?: $by[$k][2], $by[$k][3] + $x[3], $by[$k][4] + $x[4]] : $x;
                }
                $j = json_encode(['ua' => $wpath['ua'] ?: ($old['ua'] ?? ''), 'sites' => array_slice(array_values($by), 0, 6)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (strlen((string) $j) <= 1500) {
                    q('UPDATE ids_incidents SET wpath = ? WHERE id = ?', [$j, $row['id']]);
                }
            }
        }
    }

    /** Regels voor de agent: processen die gestopt moeten worden (hooguit 10 minuten geldig) */
    private static function killLines(int $hostId): array
    {
        // Webshells (ids_webshell_kill) of de endpoint-regels (edr_kill, 1.110.0)
        if (!self::blocking() || (setting('ids_webshell_kill', '0') !== '1' && setting('edr_kill', '1') !== '1')) {
            return [];
        }
        return array_map(static fn($k) => implode("\t", [0, 'kill', (int) $k['pid'], (int) $k['start']]),
            q('SELECT pid, start FROM ids_kills WHERE host_id = ? AND done_at IS NULL AND created_at >= ?', [$hostId, date('Y-m-d H:i:s', time() - 600)])->fetchAll());
    }

    /**
     * Uitgaande verbindingen: naar een bekende aanvaller critical (malware, cryptominer, command-and-control); naar een land
     * buiten je normale landen warning, per programma en land. Tijdens de basismeting wordt dat laatste stil aangeleerd.
     * Vrijgeven: een IP op de whitelist (dan ook niet meer geblokkeerd), of "Dit is normaal" voor programma + land.
     */
    private static function outbound(array $ctx, array $list): void
    {
        $hid = (int) $ctx['host']['id'];
        $countries = setting('ids_outbound_country', '1') === '1' ? IpIntel::allowedCountries() : [];
        $blocked = self::blocking() && setting('ids_outbound_block', '0') === '1' && IpIntel::blocklistsOn();
        foreach (array_slice($list, 0, 100) as $o) {
            $proc = mb_substr((string) ($o[0] ?? '?'), 0, 40) ?: '?';
            $ip = (string) preg_replace('/^::ffff:(?=\d+\.)/i', '', (string) ($o[1] ?? ''));
            $port = (int) ($o[2] ?? 0);
            if (@inet_pton($ip) === false || ip_in_list($ip, PRIVATE_NETWORKS) || self::internalIp($ip) || Whitelist::ip($ip)) {
                continue;
            }
            if ($bad = IpIntel::bad($ip)) {
                self::incident($ctx, 2, 'out_bad', "$proc|$ip", t('Uitgaande verbinding naar een bekende aanvaller: {proc} → {ip}', ['proc' => $proc, 'ip' => $ip]),
                    t('Poort {port}, lijst: {list}. Dit wijst vaak op malware (een cryptominer of een verbinding met de aanvaller).', ['port' => $port, 'list' => $bad])
                    . ($blocked ? ' · ⛔ ' . t('uitgaand verkeer naar bekende aanvallers wordt geblokkeerd') : ''), $ip);
                continue;
            }
            if ($countries && ($cc = IpIntel::country($ip)) !== null && !in_array($cc, $countries, true)) {
                if ($ctx['learning']) {
                    q("INSERT IGNORE INTO ids_baseline (host_id, kind, item) VALUES (?, 'ignore', ?)", [$hid, mb_substr("out_country|$proc|$cc", 0, 255)]);
                    continue;
                }
                self::incident($ctx, 1, 'out_country', "$proc|$cc", t('Uitgaande verbinding naar {cc}: {proc}', ['cc' => IpIntel::flag($cc), 'proc' => $proc]),
                    t('{proc} maakt verbinding met {ip} (poort {port}), buiten je normale landen. Is dat normaal voor dit programma (updates, een cloud-dienst)? Klik dan Dit is normaal.',
                        ['proc' => $proc, 'ip' => $ip, 'port' => $port]), $ip);
            }
        }
    }

    /** Logins: brute force (en blokkeren), inlog na brute force, root via SSH, nieuw IP. */
    private static function logins(array $ctx, array $auth): void
    {
        $hid = (int) $ctx['host']['id'];
        $win = max(1, (int) setting('ids_fail_minutes', 10));
        $limit = max(2, (int) setting('ids_fail_count', 10));
        foreach (array_slice((array) ($auth['fails'] ?? []), 0, 100) as $f) {
            $ip = (string) ($f['ip'] ?? '');
            $fk = (string) ($f['k'] ?? '');
            if (!in_array($fk, ['ssh', 'rdp', 'net'], true) || @inet_pton($ip) === false) {   // 1.315.0: ook RDP en het netwerk (Windows)
                continue;
            }
            $via = ['ssh' => 'SSH', 'rdp' => 'RDP', 'net' => t('het netwerk (SMB)')][$fk];
            q('INSERT INTO ids_attempts (host_id, ip, n) VALUES (?, ?, ?)', [$hid, $ip, max(1, (int) ($f['n'] ?? 1))]);
            // Honeypot-gebruiker (1.81.0): een naam die hier niet bestaat en die alleen aanvallers proberen; meteen blokkeren
            $decoy = array_values(array_diff(array_intersect(array_map(static fn($u) => strtolower((string) $u), (array) ($f['users'] ?? [])), self::decoyUsers()), $ctx['users'] ?? []));
            if ($decoy) {
                $internal = self::internalIp($ip);
                $blocked = $internal ? null : self::autoBlock($ctx['host'], $ip, t('Honeypot-gebruiker: {user}', ['user' => $decoy[0]]), $decoy[0]);
                self::incident($ctx, $internal ? 2 : 1, 'decoy_user', $ip, t('Inlogpoging met honeypot-gebruiker {user} vanaf {ip}', ['user' => implode(', ', $decoy), 'ip' => $ip]),
                    ($internal ? t('Een apparaat in je eigen netwerk probeert in te loggen met een naam die hier niet bestaat. Waarschijnlijk is het besmet: zoek uit welk apparaat dit is.')
                        : t('Een naam die op deze server niet bestaat en die alleen aanvallers proberen.')) . ($blocked ? " · ⛔ $blocked" : ''), $ip);
            }
            $n = (int) q('SELECT SUM(n) FROM ids_attempts WHERE host_id = ? AND ip = ? AND at >= NOW() - INTERVAL ? MINUTE', [$hid, $ip, $win])->fetchColumn();
            if ($n >= $limit) {
                $users = implode(', ', array_slice((array) ($f['users'] ?? []), 0, 5));
                $blocked = self::autoBlock($ctx['host'], $ip, t('Brute force: {n} mislukte logins via {via} in {win} min', ['n' => $n, 'via' => $via, 'win' => $win]));
                self::incident($ctx, 1, 'bruteforce', $ip, t('Brute force op {via} vanaf {ip} ({n} pogingen in {win} min)', ['via' => $via, 'ip' => $ip, 'n' => $n, 'win' => $win]),
                    t('Gebruikers') . ': ' . ($users ?: '?') . ($blocked ? " · ⛔ $blocked" : ''), $ip);
            }
        }
        foreach (array_slice((array) ($auth['events'] ?? []), 0, 300) as $e) {
            $k = (string) ($e['k'] ?? '');
            if ($k !== 'ssh' && $k !== 'console' && $k !== 'rdp') {   // 1.315.0: ook RDP (Windows)
                continue;
            }
            $ip = (string) ($e['ip'] ?? '');
            $user = mb_substr((string) ($e['u'] ?? '?'), 0, 64);
            $special = false;   // al een incident voor deze login (dan geen 🔑-incident of info erbij)
            if ($k === 'ssh' || $k === 'rdp') {
                // Gelukt na veel mislukte pogingen vanaf hetzelfde IP (afgelopen uur): mogelijk ingebroken
                $fails = (int) q('SELECT COALESCE(SUM(n), 0) FROM ids_attempts WHERE host_id = ? AND ip = ? AND at >= NOW() - INTERVAL 1 HOUR', [$hid, $ip])->fetchColumn();
                if ($fails >= max(3, intdiv($limit, 2))) {
                    $special = true;
                    self::incident($ctx, 2, 'breakin', "$user|$ip", t('Inlog na brute force: {user} vanaf {ip}', ['user' => $user, 'ip' => $ip]),
                        t('Eerst {n} mislukte pogingen vanaf dit IP in het afgelopen uur, daarna een geslaagde login. Controleer of jij dit was.', ['n' => $fails]), $ip, true);
                }
                if ($user === 'root' && $k === 'ssh') {
                    $special = true;
                    self::incident($ctx, 1, 'rootlogin', $ip, t('Root-login via SSH vanaf {ip}', ['ip' => $ip]), t('Inloggen als root via SSH; liever als gewone gebruiker en daarna sudo.'), $ip);
                }
                $known = q("SELECT 1 FROM ids_baseline WHERE host_id = ? AND kind = 'loginip' AND item = ?", [$hid, $ip])->fetchColumn();
                if (!$known && $ip !== '') {
                    q("INSERT IGNORE INTO ids_baseline (host_id, kind, item, value) VALUES (?, 'loginip', ?, ?)", [$hid, $ip, $user]);
                    if (!$ctx['learning']) {
                        $special = true;
                        self::incident($ctx, 1, 'newip', $ip, t('Login vanaf een nieuw IP: {user} vanaf {ip}', ['user' => $user, 'ip' => $ip]), t('Vanaf dit adres is op deze server nog niet eerder ingelogd.'), $ip);
                    }
                }
            }
            if ($k === 'ssh' && $ip !== '' && self::internalIp($ip)) {
                Chain::lateral($ctx['host'], $ip, $user);   // vanaf een eigen server waar net een aanval was? (1.111.0)
            }
            if ($special || AuthEvents::ignored([$user], $ip)) {
                continue;
            }
            self::loginSeen($ctx, $k, $user, $ip, (string) ($e['m'] ?? ''));
        }
    }

    /** Je eigen netwerken (Instellingen → Toegang tot RzSense → Inloggen); console-logins (zonder IP) gelden als binnen */
    public static function internalIp(string $ip): bool
    {
        $nets = parse_list((string) setting('trusted_networks', '')) ?: PRIVATE_NETWORKS;
        return $ip === '' || ip_in_list($ip, $nets);
    }

    /**
     * Gewone geslaagde login (1.80.0). Van buiten je netwerk: 🔑 incident (warning, met melding), dat open blijft tot
     * "Gezien" of "Dit is normaal"; zelfde gebruiker en IP binnen 24 uur telt op. Van binnen (en aan de console): een
     * ℹ️ systeeminfo-bericht, per kanaal aan of uit (Instellingen → Meldingen en rapporten → Wat krijg ik waar → Systeem).
     */
    private static function loginSeen(array $ctx, string $kind, string $user, string $ip, string $method): void
    {
        $host = (string) $ctx['host']['name'];
        $how = ['publickey' => t('sleutel'), 'password' => t('wachtwoord'), 'keyboard-interactive/pam' => t('wachtwoord')][$method] ?? '';
        if (!self::internalIp($ip)) {
            // Critical (1.82.0): vanuit een land dat niet bij "normale landen" staat, of vanaf een bekende aanvaller
            $cc = IpIntel::country($ip);
            $foreign = $cc !== null && !in_array($cc, IpIntel::allowedCountries(), true);
            $bad = IpIntel::bad($ip);
            $sev = $foreign || $bad ? 2 : 1;
            $where = $cc !== null ? ' (' . IpIntel::flag($cc) . ')' : '';
            $title = ($kind === 'rdp' ? t('RDP-login van buiten: {user} vanaf {ip}', ['user' => $user, 'ip' => $ip]) : t('SSH-login van buiten: {user} vanaf {ip}', ['user' => $user, 'ip' => $ip])) . $where;
            $why = $foreign ? ' ' . t('Vanuit {cc}: dat staat niet bij je normale landen.', ['cc' => IpIntel::flag($cc)]) : '';
            $new = self::incident($ctx, $sev, 'ssh_login', "$user|$ip", $title,
                t('Geslaagde login van buiten je netwerk{how}. Was jij dit? Klik dan Gezien, of Dit is normaal voor deze gebruiker en dit IP-adres.',
                    ['how' => $how !== '' ? ' (' . $how . ')' : '']) . $why, $ip);
            if ($new && $sev === 1) {   // critical gaat al via incident() naar Pushover
                self::notify($host . ': ' . $title, t('Geslaagde login van buiten je netwerk{how}.', ['how' => $how !== '' ? ' (' . $how . ')' : '']), STATUS_WARN);
            }
            return;
        }
        $title = match ($kind) {
            'console' => '🖥️ ' . t('Console-login: {u} op {host}', ['u' => $user, 'host' => $host]),
            'rdp' => '🖥️ ' . t('RDP-login: {u} op {host}', ['u' => $user, 'host' => $host]),   // 1.315.0
            default => '🔑 ' . t('SSH-login: {u} op {host}', ['u' => $user, 'host' => $host]),
        };
        Monitor::sysInfo('server_login', (int) $ctx['host']['id'], $host, $title,
            fn() => $kind === 'console' ? t('aan de console') : t('vanaf {ip}', ['ip' => $ip]) . ($how !== '' ? " ($how)" : ''), $ip !== '' ? $ip : null,
            null, MaintQuiet::hold((int) $ctx['host']['id'], $ip, 'login'));   // 1.417.0: tijdens onderhoud alleen op de pagina
    }

    private static function hostOf(string $peer): string
    {
        return preg_match('/^\[?([0-9a-fA-F:.]+?)\]?:\d+$/', $peer, $m) ? $m[1] : $peer;
    }

    // ------------------------------------------------------------------ incidenten

    /**
     * Incident vastleggen. Hetzelfde (server, soort, sleutel) binnen 24 uur: optellen bij het bestaande.
     * Uitzonderingen ("Dit is normaal") worden overgeslagen. Critical gaat ook naar Pushover.
     */
    /** @param bool $openOnly alleen optellen bij een open incident (bestanden: na goedkeuren is een nieuwe wijziging een nieuw incident) */
    private static function incident(array $ctx, int $sev, string $type, string $key, string $title, string $detail, ?string $ip = null, bool $always = false, bool $openOnly = false): bool
    {
        $hid = (int) $ctx['host']['id'];
        $key = mb_substr($key, 0, 255);
        if (q("SELECT 1 FROM ids_baseline WHERE host_id = ? AND kind = 'ignore' AND item = ?", [$hid, mb_substr("$type|$key", 0, 255)])->fetchColumn()) {
            return false;
        }
        // 1.132.0: uitzondering (IDS → Regels → Uitzonderingen): geen incident, wel een groene regel in IDS Live
        if ($exc = Exceptions::ids($ctx['host'], $type, $key, $title, $detail, $ip)) {
            Exceptions::logIds($ctx['host'], $exc, $type, $key, $title, $detail);
            Exceptions::flush();
            return false;
        }
        $prev = q('SELECT id FROM ids_incidents WHERE host_id = ? AND type = ? AND dkey = ? AND created_at >= NOW() - INTERVAL 1 DAY'
                  . ($openOnly ? " AND status = 'open'" : '') . ' ORDER BY id DESC LIMIT 1',
            [$hid, $type, $key])->fetchColumn();
        if ($prev) {
            q('UPDATE ids_incidents SET hits = hits + 1, last_seen = NOW(), title = ?, detail = ? WHERE id = ?',
                [mb_substr($title, 0, 250), mb_substr($detail, 0, 1000), $prev]);
            Chain::fromIncident($ctx['host'], $type, $key, $sev, $title, $ip, (int) $prev);
            return false;
        }
        // Land en bekende aanvaller (1.82.0)
        $cc = $ip !== null && $ip !== '' ? IpIntel::country($ip) : null;
        if ($ip !== null && $ip !== '' && ($bad = IpIntel::bad($ip))) {
            $detail .= ' · ☠️ ' . t('bekende aanvaller ({list})', ['list' => $bad]);
        }
        $fl = self::flowOf($type, $key, $title, $detail, $ip);   // 1.149.0: voor de aanvalskaart
        q('INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip, cc, mode, dport, proto, service, dir) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$hid, $sev, $type, $key, mb_substr($title, 0, 250), mb_substr($detail, 0, 1000), $ip !== null && $ip !== '' ? mb_substr($ip, 0, 45) : null, $cc, self::blocking() ? 'b' : 'l',
             $fl['port'], $fl['proto'], $fl['svc'] !== null ? mb_substr($fl['svc'], 0, 30) : null, $fl['dir']]);
        $newId = (int) db()->lastInsertId();
        Chain::fromIncident($ctx['host'], $type, $key, $sev, $title, $ip, $newId);
        if ($ip !== null && $ip !== '' && !in_array($type, ['ti_ip', 'chain'], true)) {
            ThreatIntel::queue('i', $ip, $hid, $newId);   // 1.112.0: wat is er over dit IP bekend? (in de cron)
        }
        // 1.115.0: Waarom, Trigger en Actie in de melding. 1.275.0: alleen pushen als je iets moet doen (IdsPush)
        if ($sev === 2 && IdsPush::now($newId)) {
            // 1.320.0: wat nu je aandacht nodig heeft via het beveiligingskanaal (blijft komen tot iemand bevestigt)
            if (!SecChannel::incident($newId, $ctx['host']['name'] . ': ' . $title, Protect::pushText($newId) ?? $detail)) {
                self::notify($ctx['host']['name'] . ': ' . $title, Protect::pushText($newId) ?? $detail);
            }
        }
        return true;
    }

    /** 1.149.0: bekende poorten → naam van de dienst (aanvalskaart) */
    public const PORT_NAMES = [21 => 'FTP', 22 => 'SSH', 23 => 'Telnet', 25 => 'SMTP', 53 => 'DNS', 80 => 'HTTP', 110 => 'POP3', 143 => 'IMAP', 443 => 'HTTPS',
        445 => 'SMB', 465 => 'SMTPS', 587 => 'SMTP', 993 => 'IMAPS', 1433 => 'MSSQL', 1883 => 'MQTT', 2323 => 'Telnet', 3306 => 'MySQL', 3389 => 'RDP',
        4444 => 'Metasploit', 5432 => 'PostgreSQL', 5900 => 'VNC', 6379 => 'Redis', 6667 => 'IRC', 8006 => 'Proxmox', 8080 => 'HTTP', 8123 => 'Home Assistant', 8443 => 'HTTPS', 8883 => 'MQTT'];
    /** Soorten die over SSH gaan */
    public const SSH_TYPES = ['bruteforce', 'breakin', 'rootlogin', 'newip', 'ssh_login', 'decoy_user', 'ssh'];

    /**
     * 1.149.0: poort, protocol, dienst en richting van een incident, voor de aanvalskaart. Uit de soort en de tekst (die
     * staan er al in), zodat het ook voor oude incidenten werkt. dir: i = van buiten naar je server, o = je apparaat naar buiten.
     * @return array{port: ?int, proto: ?string, svc: ?string, dir: string}
     */
    public static function flowOf(string $type, string $key, string $title, string $detail, ?string $ip): array
    {
        $port = null;
        $proto = null;
        $svc = null;
        $dir = 'i';
        $num = static fn(string $s): ?int => preg_match('/\b(?:poort|port|porta|puerto)\s+(\d{1,5})\b/iu', $s, $m) ? (int) $m[1] : null;
        $tail = static fn(string $s): ?int => preg_match('/:(\d{1,5})(?:\D*)$/', $s, $m) ? (int) $m[1] : null;
        if (in_array($type, self::SSH_TYPES, true)) {
            [$port, $proto, $svc] = [22, 'tcp', 'SSH'];
        } elseif ($type === 'decoy_port') {
            $port = preg_match('/(\d{2,5})/', $title, $m) ? (int) $m[1] : null;
            [$proto, $svc] = ['tcp', 'Honeypot'];
        } elseif ($type === 'web_attack') {
            $src = explode('|', $key)[0];
            [$port, $proto] = [443, 'tcp'];
            $svc = ['swag' => 'HTTPS', 'ha' => 'Home Assistant', 'vw' => 'Vaultwarden', 'vaultwarden' => 'Vaultwarden'][$src] ?? ucfirst($src);
        } elseif (in_array($type, ['web_cve', 'web_payload'], true)) {
            [$port, $proto, $svc] = [443, 'tcp', 'HTTPS'];
        } elseif ($type === 'suricata') {
            // "src:sport → dst:dport proto · …"; de kant van buiten is $ip: is dat de bron, dan is het inkomend
            if (preg_match('/^(\S+):(\d+) → (\S+):(\d+) ([A-Za-z0-9-]*)/u', $detail, $m)) {
                $dir = $ip !== null && $ip !== '' && $ip === $m[3] ? 'o' : 'i';
                $port = (int) $m[4];
                $proto = $m[5] !== '' ? strtolower($m[5]) : null;
            }
        } elseif ($type === 'revshell') {
            [$dir, $port, $proto, $svc] = ['o', $tail($title), 'tcp', 'Shell'];
        } elseif ($type === 'outbound') {
            [$dir, $port, $proto] = ['o', $tail($key), 'tcp'];
        } elseif (in_array($type, ['out_bad', 'out_country'], true)) {
            [$dir, $port, $proto] = ['o', $num($detail), 'tcp'];
        } elseif (in_array($type, ['ti_ip', 'edr'], true) && str_contains($title, '→')) {
            [$dir, $port] = ['o', $tail($title)];
        }
        if ($port !== null && ($port < 1 || $port > 65535)) {
            $port = null;
        }
        $svc ??= $port !== null ? (self::PORT_NAMES[$port] ?? null) : null;
        return ['port' => $port, 'proto' => $proto, 'svc' => $svc, 'dir' => $dir];
    }

    /** Categorie voor het filter op de aanvalskaart */
    public static function flowCat(string $type, string $dir): string
    {
        return match (true) {
            $dir === 'o' => 'out',
            in_array($type, self::SSH_TYPES, true) => 'ssh',
            in_array($type, ['web_attack', 'web_cve', 'web_payload'], true) => 'web',
            in_array($type, ['decoy_port', 'decoy_user'], true) => 'decoy',
            $type === 'suricata' => 'net',
            default => 'other',
        };
    }

    /**
     * 1.311.0: de live-aanvalsband boven Dashboard, IDS en Netwerk: de IDS-gebeurtenissen met een IP-adres sinds $since
     * (hooguit 15 minuten terug), de servers om te tekenen, en wat tellers. Alleen lezen.
     * @return array<string, mixed>
     */
    public static function band(int $since): array
    {
        $now = time();
        $since = $since > 0 ? max($now - 900, min($now, $since)) : $now - 900;
        $rows = q("SELECT i.id, i.host_id, h.name AS host, i.severity, i.type, i.dkey, i.title, i.detail, i.ip, i.dir, UNIX_TIMESTAMP(i.last_seen) AS ts
                     FROM ids_incidents i JOIN hosts h ON h.id = i.host_id
                    WHERE i.ip IS NOT NULL AND i.ip <> '' AND i.type NOT IN ('chain', 'anomaly') AND i.last_seen > FROM_UNIXTIME(?)
                    ORDER BY i.last_seen DESC LIMIT 40", [$since])->fetchAll();
        $rows = array_reverse($rows);
        $ips = array_values(array_unique(array_map(static fn(array $r): string => (string) $r['ip'], $rows)));
        $blocked = [];
        if ($ips) {
            $in = implode(',', array_fill(0, count($ips), '?'));
            foreach (q("SELECT DISTINCT ip FROM ids_blocks WHERE removed_at IS NULL AND (until IS NULL OR until > NOW()) AND ip IN ($in)", $ips)->fetchAll() as $b) {
                $blocked[(string) $b['ip']] = true;
            }
        }
        // Een eigen server als bron: dan is het een aanval van binnen, van die server
        $own = [];
        foreach (q('SELECT id, name, address, agent_ip FROM hosts')->fetchAll() as $h) {
            foreach ([$h['agent_ip'], $h['address']] as $a) {
                $a = trim((string) $a);
                if ($a !== '' && @inet_pton($a) !== false && !in_array($a, ['127.0.0.1', '::1'], true)) {
                    $own[$a] ??= ['id' => (int) $h['id'], 'name' => (string) $h['name']];
                }
            }
        }
        $events = [];
        $hostIds = [];
        foreach ($rows as $r) {
            $ip = (string) $r['ip'];
            $src = $own[$ip] ?? null;
            // Richting: i = naar de server toe, o = de server maakt zelf verbinding naar buiten (bv. een onbekend land)
            $dir = $r['dir'] ?? self::flowOf((string) $r['type'], (string) $r['dkey'], (string) $r['title'], (string) $r['detail'], $ip)['dir'];
            $events[] = ['id' => (int) $r['id'], 'ts' => (int) $r['ts'], 'ip' => $ip, 'dir' => $dir === 'o' ? 'o' : 'i', 'internal' => self::internalIp($ip) || $src !== null,
                'src' => $src['name'] ?? null, 'src_id' => $src['id'] ?? null, 'host_id' => (int) $r['host_id'], 'host' => (string) $r['host'],
                'what' => mb_strimwidth((string) $r['title'], 0, 80, '…'), 'sev' => (int) $r['severity'], 'blocked' => isset($blocked[$ip])];
            $hostIds[(int) $r['host_id']] = true;
        }
        // Servers om te tekenen: die in de gebeurtenissen, aangevuld met de meest aangevallen van de laatste dag (samen hooguit 5)
        $top = q("SELECT i.host_id, COUNT(*) AS n FROM ids_incidents i WHERE i.ip IS NOT NULL AND i.ip <> '' AND i.last_seen >= NOW() - INTERVAL 1 DAY
                   GROUP BY i.host_id ORDER BY n DESC LIMIT 5")->fetchAll();
        foreach ($top as $t) {
            if (count($hostIds) >= 5) {
                break;
            }
            $hostIds[(int) $t['host_id']] = true;
        }
        $ids = array_slice(array_keys($hostIds), 0, 5);
        $hosts = [];
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            foreach (q("SELECT id, name FROM hosts WHERE id IN ($in) ORDER BY name", $ids)->fetchAll() as $h) {
                $hosts[] = ['id' => (int) $h['id'], 'name' => (string) $h['name']];
            }
        }
        $today = (int) q("SELECT COALESCE(SUM(hits), 0) FROM ids_incidents WHERE ip IS NOT NULL AND ip <> '' AND type NOT IN ('chain', 'anomaly') AND last_seen >= NOW() - INTERVAL 1 DAY")->fetchColumn();
        $blocks = (int) q('SELECT COUNT(DISTINCT ip) FROM ids_blocks WHERE removed_at IS NULL AND (until IS NULL OR until > NOW())')->fetchColumn();
        $active = $events || (bool) q("SELECT 1 FROM ids_incidents WHERE ip IS NOT NULL AND ip <> '' AND last_seen >= NOW() - INTERVAL 7 DAY LIMIT 1")->fetchColumn();
        return ['now' => $now, 'active' => $active, 'events' => $events, 'hosts' => $hosts, 'today' => $today, 'blocks' => $blocks];
    }

    /**
     * 1.149.0: de aanvalskaart. Wie (IP, land) valt wat aan (server), via welke poort of dienst, en is het geblokkeerd.
     * Per lijn (bron, doelwit, poort, richting) de pogingen opgeteld; de 10 grootste bronnen apart, de rest als "overig".
     * Landen voor de wereldkaart altijd allemaal. Alleen wat al bekend is: geen nieuwe opvragingen naar buiten.
     * @param array{days?: int, mins?: int, host?: int, cc?: string, cat?: string, dir?: string, top?: int, live?: int} $o
     */
    public static function flows(array $o = []): array
    {
        $days = in_array((int) ($o['days'] ?? 1), [1, 7, 30], true) ? (int) $o['days'] : 1;
        // 1.153.0: ook een kort venster (15 minuten of een uur) voor de live Attack Flow
        $mins = in_array((int) ($o['mins'] ?? 0), [15, 60], true) ? (int) $o['mins'] : 0;
        $win = $mins ? "$mins MINUTE" : "$days DAY";
        $top = max(3, min(20, (int) ($o['top'] ?? 10)));
        $rows = q("SELECT i.id, i.host_id, h.name AS host, h.kind, h.kind_auto, h.mode, h.address, i.severity, i.type, i.dkey, i.title, i.detail, i.ip, i.cc, i.hits, i.status,
                          i.created_at, i.last_seen, i.dport, i.proto, i.service, i.dir
                     FROM ids_incidents i JOIN hosts h ON h.id = i.host_id
                    WHERE i.ip IS NOT NULL AND i.ip <> '' AND i.type NOT IN ('chain', 'anomaly') AND i.last_seen >= NOW() - INTERVAL $win
                    ORDER BY i.last_seen DESC LIMIT 3000")->fetchAll();
        $hostList = [];
        $ccList = [];
        $flows = [];
        $recent = [];
        foreach ($rows as $r) {
            if ($r['dir'] === null) {
                $f = self::flowOf((string) $r['type'], (string) $r['dkey'], (string) $r['title'], (string) $r['detail'], (string) $r['ip']);
                [$r['dport'], $r['proto'], $r['service'], $r['dir']] = [$f['port'], $f['proto'], $f['svc'], $f['dir']];
            }
            $ip = (string) $r['ip'];
            $internal = self::internalIp($ip);
            $cc = $internal ? 'LAN' : (string) ($r['cc'] ?: '??');
            $cat = self::flowCat((string) $r['type'], (string) $r['dir']);
            $hostList[(int) $r['host_id']] = $r['host'];
            $ccList[$cc] = true;
            if (!empty($o['host']) && (int) $r['host_id'] !== (int) $o['host']) {
                continue;
            }
            if (!empty($o['cc']) && $cc !== $o['cc']) {
                continue;
            }
            if (!empty($o['cat']) && $cat !== $o['cat']) {
                continue;
            }
            if (!empty($o['dir']) && $r['dir'] !== $o['dir']) {
                continue;
            }
            $k = $ip . '|' . $r['host_id'] . '|' . ($r['dport'] ?? '') . '|' . $r['dir'];
            if (!isset($flows[$k])) {
                $flows[$k] = ['ip' => $ip, 'cc' => $cc, 'internal' => $internal, 'host_id' => (int) $r['host_id'], 'port' => $r['dport'] !== null ? (int) $r['dport'] : null,
                    'proto' => $r['proto'], 'svc' => $r['service'], 'dir' => $r['dir'], 'hits' => 0, 'sev' => 0, 'n' => 0, 'id' => (int) $r['id'],
                    'first' => $r['created_at'], 'last' => $r['last_seen'], 'open' => false, 'cats' => [], 'types' => [], 'title' => $r['title'],
                    'host' => ['id' => (int) $r['host_id'], 'name' => $r['host'], 'kind' => $r['kind'], 'kind_auto' => $r['kind_auto'], 'mode' => $r['mode'], 'address' => $r['address']]];
            }
            $flows[$k]['hits'] += max(1, (int) $r['hits']);
            $flows[$k]['sev'] = max($flows[$k]['sev'], (int) $r['severity']);
            $flows[$k]['n']++;
            $flows[$k]['open'] = $flows[$k]['open'] || $r['status'] === 'open';
            $flows[$k]['cats'][$cat] = true;
            $flows[$k]['types'][(string) $r['type']] = true;   // 1.152.0: voor Attack Flow (waargenomen of afgeleid)
            if ($r['created_at'] < $flows[$k]['first']) {
                $flows[$k]['first'] = $r['created_at'];
            }
            if (count($recent) < 8) {
                $recent[] = ['id' => (int) $r['id'], 'at' => $r['last_seen'], 'ip' => $ip, 'cc' => $cc, 'host' => $r['host'], 'port' => $r['dport'] !== null ? (int) $r['dport'] : null,
                    'svc' => $r['service'], 'dir' => $r['dir'], 'title' => $r['title'], 'sev' => (int) $r['severity'], 'status' => $r['status']];
            }
        }
        // Per bron (IP) en per land
        $src = [];
        $countries = [];
        foreach (array_keys($flows) as $k) {
            $flows[$k]['cats'] = array_keys($flows[$k]['cats']);
            $flows[$k]['types'] = array_keys($flows[$k]['types']);
            $f = $flows[$k];
            $ip = $f['ip'];
            $src[$ip] ??= ['ip' => $ip, 'cc' => $f['cc'], 'internal' => $f['internal'], 'hits' => 0, 'sev' => 0, 'targets' => [], 'in' => false, 'out' => false, 'last' => $f['last']];
            $src[$ip]['hits'] += $f['hits'];
            $src[$ip]['sev'] = max($src[$ip]['sev'], $f['sev']);
            $src[$ip]['targets'][$f['host_id']] = true;
            $src[$ip][$f['dir'] === 'o' ? 'out' : 'in'] = true;
            $src[$ip]['last'] = max($src[$ip]['last'], $f['last']);
            $cc = $f['cc'];
            $countries[$cc] ??= ['cc' => $cc, 'hits' => 0, 'sev' => 0, 'ips' => [], 'in' => 0, 'out' => 0];
            $countries[$cc]['hits'] += $f['hits'];
            $countries[$cc]['sev'] = max($countries[$cc]['sev'], $f['sev']);
            $countries[$cc]['ips'][$ip] = true;
            $countries[$cc][$f['dir'] === 'o' ? 'out' : 'in'] += $f['hits'];
        }
        $src = array_values($src);
        if (!empty($o['live'])) {
            // 1.172.0: Attack Flow: eerst wie nu (laatste 15 minuten) aanvalt, de rest van de plekken voor de grootste van de periode
            $cut = date('Y-m-d H:i:s', time() - 900);
            $byHits = static fn($a, $b) => [$b['hits'], $b['sev']] <=> [$a['hits'], $a['sev']];
            $live = array_values(array_filter($src, static fn($s) => $s['last'] >= $cut));
            $old = array_values(array_filter($src, static fn($s) => $s['last'] < $cut));
            usort($live, $byHits);
            usort($old, $byHits);
            $nLive = min($top, count($live));
            $fill = max(0, $top - $nLive);
            $shown = array_merge(array_map(static fn($s) => $s + ['live' => true], array_slice($live, 0, $nLive)),
                array_map(static fn($s) => $s + ['live' => false], array_slice($old, 0, $fill)));
            $rest = array_merge(array_slice($live, $nLive), array_slice($old, $fill));
        } else {
            usort($src, static fn($a, $b) => [$b['sev'], $b['hits']] <=> [$a['sev'], $a['hits']]);
            $shown = array_slice($src, 0, $top);
            $rest = array_slice($src, $top);
        }
        $ips = array_column($shown, 'ip');
        // Geblokkeerd (IDS op een server, of in RzSense zelf) en reputatie (alleen uit de cache)
        $blocked = [];
        $rep = [];
        if ($ips) {
            $in = implode(',', array_fill(0, count($ips), '?'));
            foreach (q("SELECT b.ip, h.name FROM ids_blocks b JOIN hosts h ON h.id = b.host_id
                         WHERE b.ip IN ($in) AND b.removed_at IS NULL AND (b.until IS NULL OR b.until > NOW())", $ips)->fetchAll() as $b) {
                $blocked[$b['ip']][] = $b['name'];
            }
            foreach (q("SELECT ip, score, verdict FROM ti_ip WHERE ip IN ($in)", $ips)->fetchAll() as $t) {
                $rep[$t['ip']] = ['score' => (int) $t['score'], 'verdict' => (string) $t['verdict']];
            }
        }
        foreach (array_keys($shown) as $i) {
            $s = $shown[$i];
            $on = array_values(array_unique($blocked[$s['ip']] ?? []));
            $rz = !$s['internal'] && Security::blockFor($s['ip']) !== null;
            $s += ['blocked' => $on || $rz, 'blocked_on' => $on, 'blocked_rz' => $rz, 'rep' => $rep[$s['ip']] ?? null, 'bad' => $s['internal'] ? null : IpIntel::bad($s['ip'])];
            $s['ntargets'] = count($s['targets']);
            unset($s['targets']);
            $shown[$i] = $s;
        }
        $isBlocked = array_column($shown, 'blocked', 'ip');
        $lines = [];
        $targets = [];
        foreach ($flows as $f) {
            if (!isset($isBlocked[$f['ip']])) {
                continue;
            }
            $f['blocked'] = $isBlocked[$f['ip']];
            $hid = $f['host_id'];
            $targets[$hid] ??= $f['host'] + ['hits' => 0, 'sev' => 0, 'sources' => [], 'out' => false];
            $targets[$hid]['hits'] += $f['hits'];
            $targets[$hid]['sev'] = max($targets[$hid]['sev'], $f['sev']);
            $targets[$hid]['sources'][$f['ip']] = true;
            $targets[$hid]['out'] = $targets[$hid]['out'] || $f['dir'] === 'o';
            unset($f['host']);
            $lines[] = $f;
        }
        foreach (array_keys($targets) as $hid) {
            $targets[$hid]['nsources'] = count($targets[$hid]['sources']);
            unset($targets[$hid]['sources']);
        }
        usort($lines, static fn($a, $b) => $b['hits'] <=> $a['hits']);
        $targets = array_values($targets);
        usort($targets, static fn($a, $b) => [$b['sev'], $b['hits']] <=> [$a['sev'], $a['hits']]);
        foreach (array_keys($countries) as $cc) {
            $countries[$cc]['ips'] = count($countries[$cc]['ips']);
        }
        $countries = array_values($countries);
        usort($countries, static fn($a, $b) => $b['hits'] <=> $a['hits']);
        $allTargets = [];
        foreach ($flows as $f) {
            $allTargets[$f['host_id']] = true;
        }
        $nBlocked = count(array_filter($shown, static fn($s) => $s['blocked']));
        asort($hostList);
        $cs = array_keys($ccList);
        sort($cs);
        return [
            'days' => $days,
            'mins' => $mins,
            'home' => IpIntel::allowedCountries()[0] ?? 'NL',   // waar je eigen netwerk op de wereldkaart staat
            'kpi' => [
                'attacks' => array_sum(array_column($flows, 'hits')), 'lines' => count($flows), 'crit' => count(array_filter($flows, static fn($f) => $f['sev'] >= 2)),
                'sources' => count($src), 'countries' => count(array_filter(array_column($countries, 'cc'), static fn($c) => $c !== 'LAN' && $c !== '??')),
                'internal' => count(array_filter($src, static fn($s) => $s['internal'])), 'targets' => count($allTargets),
                'multi' => count(array_filter($shown, static fn($s) => $s['ntargets'] > 1)), 'blocked' => $nBlocked, 'shown' => count($shown),
                'out' => count(array_filter($src, static fn($s) => $s['out'])),
            ],
            'sources' => $shown,
            'rest' => ['n' => count($rest), 'hits' => array_sum(array_column($rest, 'hits'))],
            'targets' => $targets,
            'lines' => $lines,
            'countries' => $countries,
            'recent' => $recent,
            'filters' => ['hosts' => array_map(static fn($id, $n) => ['id' => $id, 'name' => $n], array_keys($hostList), $hostList), 'ccs' => $cs],
        ];
    }

    /**
     * Incident van buiten deze klasse (1.110.0: endpoint-sensoren en web-inspectie): zoals incident(), maar geeft het id
     * terug (nieuw of het bestaande van vandaag dat werd opgeteld), voor het bewijs (ids_evidence). null = genegeerd.
     */
    public static function raise(array $host, int $sev, string $type, string $key, string $title, string $detail, ?string $ip = null): ?int
    {
        $ctx = ['host' => $host, 'learning' => false, 'users' => []];
        self::incident($ctx, $sev, $type, $key, $title, $detail, $ip);
        $id = q('SELECT id FROM ids_incidents WHERE host_id = ? AND type = ? AND dkey = ? AND created_at >= NOW() - INTERVAL 1 DAY ORDER BY id DESC LIMIT 1',
            [$host['id'], $type, mb_substr($key, 0, 255)])->fetchColumn();
        return $id ? (int) $id : null;
    }

    /** Warning → critical, met de reden erbij en een melding (1.112.0: bv. ingelogd vanaf een bekende aanvaller) */
    public static function escalate(int $incidentId, string $why): void
    {
        $i = q('SELECT i.*, h.name AS host FROM ids_incidents i JOIN hosts h ON h.id = i.host_id WHERE i.id = ?', [$incidentId])->fetch();
        if (!$i || (int) $i['severity'] === 2) {
            return;
        }
        q('UPDATE ids_incidents SET severity = 2, detail = ? WHERE id = ?', [mb_substr($i['detail'] . ' · ⚠️ ' . $why, 0, 1000), $incidentId]);
        if (MaintQuiet::incident($i)) {
            return;   // 1.417.0: server in onderhoud, niets van buiten
        }
        if (SecChannel::incident($incidentId, $i['host'] . ': ' . $i['title'], $why . "\n" . (Protect::pushText($incidentId) ?? ''))) {
            return;   // 1.320.0: via het beveiligingskanaal
        }
        self::notify($i['host'] . ': ' . $i['title'], $why . "\n" . (Protect::pushText($incidentId) ?? ''));
    }

    /** Naar Pushover (ook tijdens stille uren), en in Meldingen. Critical, of (SSH-login van buiten) warning. */
    private static function notify(string $title, string $detail, int $status = STATUS_CRIT): void
    {
        static $done = [];   // 1.221.1: na een nieuwe poging (deadlock) niet nog eens pushen
        if (isset($done[$title])) {
            return;
        }
        $done[$title] = true;
        // 1.235.0: via Notify; alleen push (ook tijdens stille uren), zoals altijd
        $n = Notify::send("🛡️ IDS: $title", $detail, ['channels' => ['pushover' => IdsPush::via('classic'), 'webpush' => IdsPush::via('web'), 'email' => false, 'webhook' => false], 'status' => $status, 'event' => 'problem', 'anchor' => '#ids', 'ids' => true,
            'prio' => $status === STATUS_CRIT ? min(1, (int) setting('pushover_priority_crit', 1)) : min(1, (int) setting('pushover_priority_warn', 0)),
            'damp' => Noise::key('ids', $title, $detail)]);   // 1.383.0: dezelfde IDS-melding niet steeds opnieuw
        q("INSERT INTO alerts (check_id, status, title, message, sent_ok, chat_ok, kind) VALUES (NULL, ?, ?, ?, ?, ?, 'ids')",
            [$status, mb_substr("🛡️ IDS: $title", 0, 250), mb_substr($detail . Notify::errText($n['errors']), 0, 1000), $n['push'] ? 1 : 0, Notify::flag($n['chat'])]);
    }

    // ------------------------------------------------------------------ blokkeren

    /** IP's die nooit automatisch geblokkeerd worden: LAN, RzSense zelf en de eigen lijst. */
    public static function protectedIp(string $ip): bool
    {
        // 1.237.0: het adres uit base_url zit al in rzmonIps(); dat werd hier nog eens apart opgezocht
        return is_private_ip($ip) || Whitelist::ip($ip) || self::isRzmon($ip) || self::isAgentIp($ip);
    }

    /**
     * 1.262.0: de openbare adressen van je eigen agent-servers (adres van de server, het IP waarmee de agent rapporteert en
     * de toegestane agent-IP's). Een server die op internet staat mag het IDS niet automatisch buitensluiten: dan kan hij
     * RzSense niet meer bereiken en zie je hem niet meer. Met de hand blokkeren kan nog wel. Namen worden opgezocht en
     * 10 minuten onthouden (de cron en elk agentrapport gebruiken dit).
     */
    public static function agentIps(bool $fresh = false): array
    {
        static $ips = null, $at = 0;
        if (!$fresh && $ips !== null && time() - $at < 600) {
            return $ips;
        }
        $saved = json_decode((string) setting('agent_own_ips', ''), true);
        if (!$fresh && is_array($saved) && isset($saved['at'], $saved['ips']) && time() - (int) $saved['at'] < 600) {
            [$ips, $at] = [(array) $saved['ips'], (int) $saved['at']];
            return $ips;
        }
        $out = [];
        foreach (q("SELECT address, agent_ip, agent_ips FROM hosts WHERE mode = 'agent'")->fetchAll() as $h) {
            foreach (array_merge([(string) $h['agent_ip']], preg_split('/[\s,]+/', (string) $h['agent_ips']) ?: []) as $ip) {
                $out[] = trim($ip);
            }
            $addr = trim((string) $h['address']);
            if ($addr === '' || @inet_pton($addr) !== false) {
                $out[] = $addr;
            } elseif (preg_match('/^[a-z0-9.-]+$/i', $addr) && str_contains($addr, '.')) {
                array_push($out, ...(@gethostbynamel($addr) ?: []));
            }
        }
        $ips = array_slice(array_values(array_unique(array_filter($out, static fn($ip) => $ip !== '' && @inet_pton($ip) !== false && !is_private_ip($ip)))), 0, 500);
        $at = time();
        save_setting('agent_own_ips', json_encode(['at' => $at, 'ips' => $ips]));
        return $ips;
    }

    public static function isAgentIp(string $ip): bool
    {
        return $ip !== '' && in_array($ip, self::agentIps(), true);
    }

    /**
     * De adressen van RzSense zelf (1.114.0): het adres uit base_url, de naam van deze server en het adres waarop de
     * webserver bereikt wordt (onthouden, zodat de cron ze ook kent). Verkeer van of naar RzSense is toegestaan.
     */
    public static function rzmonIps(): array
    {
        static $ips = null, $raw = null;
        $cur = (string) setting('rz_own_ips', '[]');
        if ($ips !== null && $raw === $cur) {
            return $ips;
        }
        $saved = json_decode($cur, true) ?: [];
        $now = [];
        $base = (string) parse_url((string) config('base_url', ''), PHP_URL_HOST);
        if ($base !== '') {
            $now = @inet_pton($base) !== false ? [$base] : (@gethostbynamel($base) ?: []);
        }
        // 1.237.0: ook de adressen van de netwerkkaarten van deze server (NetScan), zodat "RzSense zelf" overal hetzelfde is
        $now = array_merge($now, @gethostbynamel((string) gethostname()) ?: [], isset($_SERVER['SERVER_ADDR']) ? [(string) $_SERVER['SERVER_ADDR']] : [], NetScan::ownIps());
        $now = array_values(array_filter(array_unique($now), static fn($ip) => @inet_pton($ip) !== false && !str_starts_with($ip, '127.') && $ip !== '::1'));
        $ips = array_values(array_unique(array_merge($saved, $now)));
        if (array_diff($ips, $saved)) {
            save_setting('rz_own_ips', json_encode(array_slice($ips, -20)));
        }
        $raw = (string) setting('rz_own_ips', '[]');
        return $ips;
    }

    public static function isRzmon(string $ip): bool
    {
        return $ip !== '' && in_array($ip, self::rzmonIps(), true);
    }

    /** @return string|null beschrijving van de blokkade, of null als er niet geblokkeerd is */
    public static function autoBlock(array $host, string $ip, string $reason, ?string $decoy = null): ?string
    {
        if (!self::blocking() || self::protectedIp($ip)) {
            return null;
        }
        $hid = (int) $host['id'];
        $fw = (string) q('SELECT fw_state FROM ids_state WHERE host_id = ?', [$hid])->fetchColumn();
        if ($fw === 'unsupported') {
            return null;   // bv. TrueNAS: alleen melden
        }
        if (q('SELECT 1 FROM ids_blocks WHERE host_id = ? AND ip = ? AND removed_at IS NULL AND (until IS NULL OR until > NOW())', [$hid, $ip])->fetchColumn()) {
            return t('al geblokkeerd');
        }
        // Eerder geblokkeerd (laatste 30 dagen): langer
        $repeat = (bool) q('SELECT 1 FROM ids_blocks WHERE host_id = ? AND ip = ? AND created_at >= NOW() - INTERVAL 30 DAY', [$hid, $ip])->fetchColumn();
        $hours = $repeat ? 24 * max(1, (int) setting('ids_repeat_days', 7)) : max(1, (int) setting('ids_block_hours', 24));
        q('INSERT INTO ids_blocks (host_id, ip, reason, auto, created_by, until, cc, decoy_user) VALUES (?, ?, ?, 1, ?, ?, ?, ?)',
            [$hid, $ip, mb_substr($reason . ($repeat ? ' (' . t('herhaling') . ')' : ''), 0, 255), t('automatisch'), date('Y-m-d H:i:s', time() + $hours * 3600), IpIntel::country($ip),
                $decoy === null ? null : mb_substr($decoy, 0, 64)]);
        return $hours >= 48 ? t('geblokkeerd voor {n} dagen', ['n' => intdiv($hours, 24)]) : t('geblokkeerd voor {n} uur', ['n' => $hours]);
    }

    /** Blokkade opheffen; ook de pogingen van dat IP vergeten (anders volgt meteen een nieuwe automatische). @return array|null de blokkade */
    public static function unblock(int $id, string $by): ?array
    {
        $b = q('SELECT * FROM ids_blocks WHERE id = ?', [$id])->fetch();
        if (!$b) {
            return null;
        }
        q('UPDATE ids_blocks SET removed_at = NOW(), removed_by = ? WHERE id = ? AND removed_at IS NULL', [mb_substr($by, 0, 100), $b['id']]);
        q('DELETE FROM ids_attempts WHERE host_id = ? AND ip = ?', [$b['host_id'], $b['ip']]);
        return $b;
    }

    /** Met de hand blokkeren. @return true|string */
    public static function block(int $hostId, string $ip, ?int $hours, string $reason, string $by, string $byIp): true|string
    {
        $ip = trim($ip);
        if (@inet_pton($ip) === false) {
            return t('Ongeldig IP-adres');
        }
        if ($ip === $byIp) {
            return t('Dit is het IP-adres waarmee je nu in RzSense zit; dat blokkeren we niet');
        }
        if (in_array($ip, ['127.0.0.1', '::1'], true)) {
            return t('Localhost blokkeren kan niet');
        }
        if (Whitelist::ip($ip)) {
            return t('{net} staat op de whitelist (IDS → Blokkades); haal het daar eerst af', ['net' => $ip]);
        }
        if (!q("SELECT 1 FROM hosts WHERE id = ? AND mode = 'agent'", [$hostId])->fetchColumn()) {
            return t('Kies een server met agent');
        }
        if (q('SELECT 1 FROM ids_blocks WHERE host_id = ? AND ip = ? AND removed_at IS NULL AND (until IS NULL OR until > NOW())', [$hostId, $ip])->fetchColumn()) {
            return t('Dit IP is op die server al geblokkeerd');
        }
        q('INSERT INTO ids_blocks (host_id, ip, reason, auto, created_by, until, cc) VALUES (?, ?, ?, 0, ?, ?, ?)',
            [$hostId, $ip, mb_substr($reason ?: t('met de hand'), 0, 255), $by, $hours ? date('Y-m-d H:i:s', time() + $hours * 3600) : null, IpIntel::country($ip)]);
        return true;
    }

    // ------------------------------------------------------------------ wekelijks overzicht (1.81.0)

    /** @return array{0:string,1:string,2:string} onderwerp, tekst (e-mail) en korte tekst (Pushover) */
    public static function weeklyText(): array
    {
        $since = date('Y-m-d H:i:s', time() - 7 * 86400);
        $inc = q('SELECT severity, COUNT(*) n FROM ids_incidents WHERE created_at >= ? GROUP BY severity', [$since])->fetchAll(PDO::FETCH_KEY_PAIR);
        $open = q("SELECT severity, COUNT(*) n FROM ids_incidents WHERE status = 'open' GROUP BY severity")->fetchAll(PDO::FETCH_KEY_PAIR);
        $blocks = q('SELECT auto, COUNT(*) n FROM ids_blocks WHERE created_at >= ? GROUP BY auto', [$since])->fetchAll(PDO::FETCH_KEY_PAIR);
        $decoy = (int) q("SELECT COALESCE(SUM(hits), 0) FROM ids_incidents WHERE created_at >= ? AND type IN ('decoy_user', 'decoy_port')", [$since])->fetchColumn();
        $fails = 0;
        $top = [];
        foreach (q("SELECT detail FROM access_log WHERE kind = 'authfail' AND type = 'ssh' AND created_at >= ?", [$since])->fetchAll(PDO::FETCH_COLUMN) as $d) {
            $d = json_decode((string) $d, true) ?: [];
            $n = max(1, (int) ($d['n'] ?? 1));
            $fails += $n;
            if (($d['ip'] ?? '') !== '') {
                $top[$d['ip']] = ($top[$d['ip']] ?? 0) + $n;
            }
        }
        arsort($top);
        $outside = q("SELECT i.title, i.hits, h.name FROM ids_incidents i JOIN hosts h ON h.id = i.host_id WHERE i.type = 'ssh_login' AND i.created_at >= ? ORDER BY i.created_at DESC LIMIT 10",
            [$since])->fetchAll();
        $openList = q("SELECT i.title, i.severity, h.name FROM ids_incidents i JOIN hosts h ON h.id = i.host_id WHERE i.status = 'open' ORDER BY i.severity DESC, i.created_at DESC LIMIT 10")->fetchAll();
        $nOpen = (int) ($open[2] ?? 0) + (int) ($open[1] ?? 0);

        $lines = [t('IDS-overzicht van {from} tot {to}', ['from' => date('d-m', time() - 7 * 86400), 'to' => date('d-m-Y')]), ''];
        $lines[] = '⛔ ' . t('Geblokkeerd: {n} (automatisch {a}, met de hand {m})', ['n' => array_sum($blocks), 'a' => (int) ($blocks[1] ?? 0), 'm' => (int) ($blocks[0] ?? 0)]);
        $lines[] = '❌ ' . t('Mislukte SSH-logins: {n}', ['n' => $fails]);
        $lines[] = '🍯 ' . t('Honeypot aangetikt: {n}×', ['n' => $decoy]);
        $lines[] = '⚠️ ' . t('Nieuwe incidenten: {c} critical, {w} warning', ['c' => (int) ($inc[2] ?? 0), 'w' => (int) ($inc[1] ?? 0)]);
        $lines[] = '📌 ' . t('Nu nog open: {c} critical, {w} warning', ['c' => (int) ($open[2] ?? 0), 'w' => (int) ($open[1] ?? 0)]);
        if ($top) {
            $lines[] = '';
            $lines[] = t('Meeste mislukte logins:');
            foreach (array_slice($top, 0, 5, true) as $ip => $n) {
                $cc = IpIntel::flag(IpIntel::country((string) $ip));
                $bad = IpIntel::bad((string) $ip) ? ' ☠️' : '';
                $lines[] = "  • $ip" . ($cc !== '' ? " ($cc)" : '') . "$bad: {$n}×";
            }
        }
        if ($outside) {
            $lines[] = '';
            $lines[] = t('SSH-logins van buiten:');
            foreach ($outside as $o) {
                $lines[] = "  • {$o['name']}: {$o['title']}" . ((int) $o['hits'] > 1 ? " ({$o['hits']}×)" : '');
            }
        }
        if ($openList) {
            $lines[] = '';
            $lines[] = t('Open incidenten:');
            foreach ($openList as $o) {
                $lines[] = '  • ' . ((int) $o['severity'] === 2 ? '🔴' : '🟠') . " {$o['name']}: {$o['title']}";
            }
        }
        $base = public_url();
        if ($base !== '') {
            $lines[] = '';
            $lines[] = "RzSense: $base/#ids";
        }
        $short = t('{b} geblokkeerd · {f} mislukte logins · {d}× honeypot · {o} open', ['b' => array_sum($blocks), 'f' => $fails, 'd' => $decoy, 'o' => $nOpen]);
        return ['🛡️ ' . t('IDS-weekoverzicht'), implode("\n", $lines), $short];
    }

    /**
     * Login-incidenten vanaf je eigen netwerk (nieuw IP, root-login) sluiten na 24 uur vanzelf (1.80.0); die van buiten
     * blijven open tot "Gezien" of "Dit is normaal". Inlog na brute force (critical) blijft altijd open.
     */
    public static function autoClose(): int
    {
        $n = 0;
        foreach (q("SELECT id, ip FROM ids_incidents WHERE status = 'open' AND type IN ('newip', 'rootlogin', 'ssh_login') AND last_seen < NOW() - INTERVAL 1 DAY")->fetchAll() as $i) {
            if (self::internalIp((string) $i['ip'])) {
                $n += q("UPDATE ids_incidents SET status = 'done', handled_by = 'RzSense', handled_at = NOW() WHERE id = ? AND status = 'open'", [$i['id']])->rowCount();
            }
        }
        return $n;
    }

    public static function purge(): void
    {
        Triage::purge();   // 1.223.0
        self::autoClose();
        q('DELETE FROM ids_attempts WHERE at < NOW() - INTERVAL 1 DAY');
        q('DELETE FROM ids_kills WHERE created_at < NOW() - INTERVAL 30 DAY');
        WebLog::purge();
        ProxyStats::purge();   // 1.264.0
        // 1.224.3: alleen afgehandelde incidenten, en pas na de laatste keer gezien (een open incident blijft staan)
        q("DELETE FROM ids_incidents WHERE status <> 'open' AND GREATEST(created_at, COALESCE(last_seen, created_at)) < NOW() - INTERVAL ? DAY", [Monitor::alertDays()]);
        // Bewaren zo lang als de meldingen, minstens 90 dagen (ook voor "eerder geblokkeerd": bij herhaling langer)
        $days = max(90, Monitor::alertDays());
        q('DELETE FROM ids_blocks WHERE (removed_at IS NOT NULL AND removed_at < NOW() - INTERVAL ? DAY) OR (until IS NOT NULL AND until < NOW() - INTERVAL ? DAY)', [$days, $days]);
    }
}
