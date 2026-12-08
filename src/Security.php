<?php
declare(strict_types=1);

/**
 * Beveiliging van RzSense zelf (1.57.0):
 * - geblokkeerde IP-adressen en netwerken: heel RzSense (webpagina, inloggen, API en agents) geeft dan 403;
 * - ⚠️ niet-geautoriseerde verbindingen (agent met een fout token of een verkeerde sleutel, een verkeerde
 *   API-sleutel, 3 mislukte logins binnen 10 minuten): in Meldingen en altijd naar Pushover;
 * - ℹ️ logins in RzSense en agents die (opnieuw) verbinden: altijd in Meldingen, de rest volgt de rij Info.
 */
final class Security
{
    /** Per IP en soort hooguit één ⚠️-melding (met Pushover) per uur; daarna loopt alleen de teller op */
    private const SEC_WINDOW = 3600;

    // ------------------------------------------------------------------ blokkades

    /** Netwerk of adres netjes maken: 203.0.113.7, 203.0.113.0/24, 2001:db8::/32. @return string|null null = ongeldig */
    public static function normalize(string $net): ?string
    {
        $net = trim($net);
        [$ip, $bits] = array_pad(explode('/', $net, 2), 2, null);
        $bin = @inet_pton((string) $ip);
        if ($bin === false) {
            return null;
        }
        $max = strlen($bin) === 4 ? 32 : 128;
        if ($bits === null || $bits === '') {
            return inet_ntop($bin);
        }
        if (!ctype_digit($bits) || (int) $bits < 1 || (int) $bits > $max) {
            return null;
        }
        // Netwerkadres: de bits achter het prefix op 0 (203.0.113.7/24 → 203.0.113.0/24)
        $b = (int) $bits;
        $out = '';
        for ($i = 0; $i < strlen($bin); $i++) {
            $keep = max(0, min(8, $b - $i * 8));
            $out .= chr(ord($bin[$i]) & (0xFF << (8 - $keep)) & 0xFF);
        }
        return inet_ntop($out) . ($b === $max ? '' : "/$b");
    }

    /** @return array|null de blokkade waar dit IP onder valt */
    public static function blockFor(string $ip): ?array
    {
        if ($ip === '' || Whitelist::ip($ip)) {
            return null;   // whitelist (1.83.0): ook niet als het in een geblokkeerd netwerk valt
        }
        foreach (q('SELECT id, net FROM rz_blocks WHERE until IS NULL OR until > NOW()')->fetchAll() as $b) {
            if (ip_in_list($ip, [$b['net']])) {
                return $b;
            }
        }
        return null;
    }

    /** Aan het begin van elk webverzoek (niet voor cron): geblokkeerd? Dan 403 en verder niets. */
    public static function enforce(): void
    {
        try {
            $ip = client_ip();
            $b = self::blockFor($ip);
        } catch (Throwable) {
            return;   // database nog niet klaar (setup, update): niet blokkeren
        }
        if (!$b) {
            return;
        }
        q('UPDATE rz_blocks SET hits = hits + 1, last_hit = ? WHERE id = ?', [now(), $b['id']]);
        if (Stealth::hide()) {
            Stealth::notFound();   // niet herkenbaar: een geblokkeerd IP ziet een gewone 404 (1.86.0)
        }
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        exit("403 – geblokkeerd\n");
    }

    /**
     * Blokkeren. Nooit de server zelf, en met de hand ook niet jezelf. $until: tot wanneer (null = blijvend);
     * $auto: door de inlogbeveiliging (dan is "jezelf" juist de bedoeling: dat is degene die het probeert).
     * @return true|string
     */
    public static function block(string $net, string $reason, string $by, ?string $until = null, bool $auto = false): true|string
    {
        $n = self::normalize($net);
        if ($n === null) {
            return t('Geen geldig IP-adres of netwerk: {n}', ['n' => mb_substr($net, 0, 64)]);
        }
        if (Whitelist::ruleFor($n)) {
            return t('{net} staat op de whitelist (IDS → Blokkades); haal het daar eerst af', ['net' => $n]);
        }
        $mine = client_ip();
        foreach (array_filter([$auto ? '' : $mine, '127.0.0.1', '::1', $_SERVER['SERVER_ADDR'] ?? '']) as $own) {
            if (ip_in_list($own, [$n])) {
                return $own === $mine
                    ? t('Daarmee blokkeer je jezelf ({ip}); dat kan niet', ['ip' => $mine])
                    : t('Daarmee blokkeer je de RzSense-server zelf ({ip}); dat kan niet', ['ip' => $own]);
            }
        }
        q('INSERT INTO rz_blocks (net, reason, created_by, created_at, until, auto, hits, last_hit) VALUES (?, ?, ?, ?, ?, ?, 0, NULL)
           ON DUPLICATE KEY UPDATE reason = VALUES(reason), created_by = VALUES(created_by), created_at = VALUES(created_at), until = VALUES(until), auto = VALUES(auto)',
            [$n, mb_substr(trim($reason), 0, 200) ?: null, mb_substr($by, 0, 64), now(), $until, $auto ? 1 : 0]);
        AgentCommands::audit($by, 'IP geblokkeerd', $n . ($reason !== '' ? " ($reason)" : ''));
        // ℹ️ in Meldingen: wat, door wie, waarom en tot wanneer
        Monitor::sysInfo('ip_block', null, null, '⛔ ' . t('IP geblokkeerd: {net}', ['net' => $n]), fn() => t('{net} is geblokkeerd door {by}', ['net' => $n, 'by' => $auto ? t('de inlogbeveiliging') : $by])
            . (trim($reason) !== '' ? ' · ' . t('reden') . ': ' . trim($reason) : '') . ' · ' . ($until ? t('tot {t}', ['t' => date('d-m H:i', strtotime($until))]) : t('tot een beheerder deblokkeert')),
            str_contains($n, '/') ? null : $n);
        return true;
    }

    public static function unblock(int $id, string $by): bool
    {
        $b = q('SELECT * FROM rz_blocks WHERE id = ?', [$id])->fetch();
        if (!$b) {
            return false;
        }
        self::logLifted($b, $by);
        q('DELETE FROM rz_blocks WHERE id = ?', [$id]);
        AgentCommands::audit($by, 'Blokkade opgeheven', (string) $b['net']);
        self::liftedInfo((string) $b['net'], t('door {by}', ['by' => $by]));
        return true;
    }

    /** Voor "Eerder" (1.83.0): een opgeheven of verlopen IP-blokkade bewaren. $by null = verlopen */
    private static function logLifted(array $b, ?string $by): void
    {
        q("INSERT INTO block_log (kind, value, reason, created_by, created_at, until, removed_at, removed_by) VALUES ('rz', ?, ?, ?, ?, ?, ?, ?)",
            [$b['net'], $b['reason'], $b['created_by'], $b['created_at'], $b['until'], now(), $by === null ? null : mb_substr($by, 0, 100)]);
    }

    /** Idem voor een account. $u met username, locked_*; $by null = verlopen */
    private static function logUnlocked(array $u, ?string $by): void
    {
        q("INSERT INTO block_log (kind, value, reason, ip, created_by, created_at, until, removed_at, removed_by) VALUES ('user', ?, ?, ?, ?, ?, ?, ?, ?)",
            [$u['username'], $u['locked_reason'] ?? null, $u['locked_ip'] ?? null, t('de inlogbeveiliging'), $u['locked_at'], $u['locked_until'], now(), $by === null ? null : mb_substr($by, 0, 100)]);
    }

    /** ℹ️ in Meldingen: een IP-blokkade is opgeheven (met de hand of verlopen) */
    private static function liftedInfo(string $net, string $how): void
    {
        Monitor::sysInfo('ip_unblock', null, null, '✅ ' . t('Blokkade opgeheven: {net}', ['net' => $net]),
            fn() => t('{net} heeft weer toegang tot RzSense', ['net' => $net]) . " · $how", str_contains($net, '/') ? null : $net);
    }

    /**
     * Elke minuut (cron): verlopen blokkades opruimen, met een ℹ️-melding. Ook zonder deze run gelden ze niet meer
     * (blockFor en accountLocked kijken zelf naar de tijd); dit zorgt alleen voor de melding en een nette lijst.
     */
    public static function expire(): void
    {
        Whitelist::expire();
        foreach (q('SELECT * FROM rz_blocks WHERE until IS NOT NULL AND until <= ?', [now()])->fetchAll() as $b) {
            self::logLifted($b, null);
            q('DELETE FROM rz_blocks WHERE id = ?', [$b['id']]);
            self::liftedInfo((string) $b['net'], t('de ingestelde tijd is voorbij'));
        }
        foreach (q('SELECT id, username, locked_at, locked_until, locked_ip, locked_reason FROM users WHERE locked_at IS NOT NULL AND locked_until IS NOT NULL AND locked_until <= ?', [now()])->fetchAll() as $u) {
            self::logUnlocked($u, null);
            q('UPDATE users SET locked_at = NULL, locked_until = NULL, locked_ip = NULL, locked_reason = NULL WHERE id = ?', [$u['id']]);
            self::unlockedInfo((string) $u['username'], t('de ingestelde tijd is voorbij'));
        }
    }

    /** ℹ️ in Meldingen: een account kan weer inloggen */
    private static function unlockedInfo(string $user, string $how): void
    {
        Monitor::sysInfo('account_unlock', null, null, '🔓 ' . t('Account gedeblokkeerd: {user}', ['user' => $user]),
            fn() => t('{user} kan weer overal inloggen', ['user' => $user]) . " · $how");
    }

    public static function blocks(): array
    {
        return q('SELECT id, net, reason, created_by, created_at, hits, last_hit, until, auto FROM rz_blocks ORDER BY created_at DESC')->fetchAll();
    }

    /**
     * Overzicht voor IDS → Blokkades (1.83.0): alles wat nu geblokkeerd is (IP's in RzSense, accounts,
     * IDS per server) en wat eerder geblokkeerd was (opgeheven of verlopen, zo lang als de meldingen bewaard worden).
     * Per regel: src (rz | user | ids), id, value, type (ip | net | user), cc, where, reason, since, until, by, hits.
     */
    public static function overview(): array
    {
        $days = Monitor::alertDays();
        $cc = static fn(string $v) => str_contains($v, '/') || @inet_pton($v) === false ? null : IpIntel::country($v);
        $wlIp = static fn(string $v) => Whitelist::ruleFor($v) !== null;
        $active = $history = [];
        foreach (self::blocks() as $b) {
            if ($b['until'] && strtotime((string) $b['until']) <= time()) {
                continue;
            }
            $active[] = ['src' => 'rz', 'id' => (int) $b['id'], 'value' => $b['net'], 'type' => str_contains((string) $b['net'], '/') ? 'net' : 'ip', 'cc' => $cc((string) $b['net']),
                'where' => 'RzSense', 'reason' => $b['reason'], 'since' => $b['created_at'], 'until' => $b['until'], 'by' => $b['created_by'], 'auto' => (int) $b['auto'],
                'hits' => (int) $b['hits'], 'last_hit' => $b['last_hit'], 'wl' => $wlIp((string) $b['net'])];
        }
        foreach (q('SELECT id, username, locked_at, locked_until, locked_ip, locked_reason FROM users WHERE locked_at IS NOT NULL ORDER BY locked_at DESC')->fetchAll() as $u) {
            if (!self::accountLocked($u)) {
                continue;
            }
            $active[] = ['src' => 'user', 'id' => (int) $u['id'], 'value' => $u['username'], 'type' => 'user', 'cc' => null, 'where' => 'RzSense',
                'reason' => $u['locked_reason'] ?: t('te veel mislukte logins'), 'ip' => $u['locked_ip'], 'ip_cc' => $u['locked_ip'] ? $cc((string) $u['locked_ip']) : null,
                'since' => $u['locked_at'], 'until' => $u['locked_until'], 'by' => t('de inlogbeveiliging'), 'auto' => 1, 'wl' => Whitelist::user((string) $u['username'])];
        }
        $shared = setting('ids_block_shared', '1') === '1';
        $decoys = Ids::decoyUsers();
        foreach (Ids::activeBlocks() as $b) {
            $active[] = ['src' => 'ids', 'id' => (int) $b['id'], 'value' => $b['ip'], 'type' => 'ip', 'cc' => $b['cc'] ?: $cc((string) $b['ip']), 'where' => $b['host_name'],
                'all' => $shared && (int) $b['auto'], 'reason' => $b['reason'], 'since' => $b['created_at'], 'until' => $b['until'], 'by' => $b['created_by'], 'auto' => (int) $b['auto'],
                'hits' => (int) $b['hits'], 'decoy' => $b['decoy_user'] && in_array($b['decoy_user'], $decoys, true) ? $b['decoy_user'] : null, 'wl' => $wlIp((string) $b['ip'])];
        }
        foreach (q('SELECT * FROM block_log WHERE removed_at >= NOW() - INTERVAL ? DAY ORDER BY removed_at DESC LIMIT 500', [$days])->fetchAll() as $b) {
            $user = $b['kind'] === 'user';
            $history[] = ['src' => $b['kind'], 'value' => $b['value'], 'type' => $user ? 'user' : (str_contains((string) $b['value'], '/') ? 'net' : 'ip'),
                'cc' => $user ? null : $cc((string) $b['value']), 'ip' => $b['ip'], 'where' => 'RzSense', 'reason' => $b['reason'] ?: ($user ? t('te veel mislukte logins') : null),
                'since' => $b['created_at'], 'until' => $b['until'], 'by' => $b['created_by'], 'removed_at' => $b['removed_at'], 'removed_by' => $b['removed_by']];
        }
        foreach (q('SELECT b.*, h.name AS host_name FROM ids_blocks b JOIN hosts h ON h.id = b.host_id
                    WHERE (b.removed_at IS NOT NULL AND b.removed_at >= NOW() - INTERVAL ? DAY) OR (b.removed_at IS NULL AND b.until IS NOT NULL AND b.until <= NOW() AND b.until >= NOW() - INTERVAL ? DAY)
                    ORDER BY COALESCE(b.removed_at, b.until) DESC LIMIT 500', [$days, $days])->fetchAll() as $b) {
            $history[] = ['src' => 'ids', 'value' => $b['ip'], 'type' => 'ip', 'cc' => $b['cc'] ?: $cc((string) $b['ip']), 'where' => $b['host_name'], 'all' => $shared && (int) $b['auto'],
                'reason' => $b['reason'], 'since' => $b['created_at'], 'until' => $b['until'], 'by' => $b['created_by'],
                'removed_at' => $b['removed_at'] ?: $b['until'], 'removed_by' => $b['removed_at'] ? $b['removed_by'] : null];
        }
        usort($active, static fn($a, $b) => strcmp((string) $b['since'], (string) $a['since']));
        usort($history, static fn($a, $b) => strcmp((string) $b['removed_at'], (string) $a['removed_at']));
        $wl = Ids::readable(array_map(static fn($r) => $r + ['cc' => $r['kind'] === 'ip' ? $cc((string) $r['value']) : null], Whitelist::all()));
        return ['active' => Ids::readable($active), 'history' => Ids::readable(array_slice($history, 0, 500)), 'whitelist' => $wl, 'days' => $days, 'my_ip' => client_ip(),
            'ids' => Ids::enabled(), 'ids_blocking' => Ids::blocking()];
    }

    // ------------------------------------------------------------------ ⚠️ niet-geautoriseerd

    /**
     * Niet-geautoriseerde poging. $what: agent | api | login. Eén regel per IP en soort per uur (de teller loopt op);
     * alleen de eerste gaat naar Pushover, ook tijdens stille uren.
     */
    public static function unauthorized(string $what, string $reason, array $extra = []): void
    {
        try {
            $ip = client_ip();
            $label = ['agent' => t('agent'), 'api' => 'REST API', 'login' => t('inloggen')][$what] ?? $what;
            $key = "$what|$ip";
            $prev = q("SELECT id, detail FROM alerts WHERE kind = 'sec' AND ip = ? AND created_at >= ? AND JSON_UNQUOTE(JSON_EXTRACT(detail, '$.key')) = ?
                       ORDER BY id DESC LIMIT 1", [mb_substr($ip, 0, 45), date('Y-m-d H:i:s', time() - self::SEC_WINDOW), $key])->fetch();
            $msg = trim($reason . ($extra ? ' · ' . implode(' · ', array_map(fn($k, $v) => "$k: $v", array_keys($extra), $extra)) : ''));
            if ($prev) {
                $d = json_decode((string) $prev['detail'], true) ?: [];
                $d['n'] = (int) ($d['n'] ?? 1) + 1;
                $d['last'] = now();
                q('UPDATE alerts SET title = ?, message = ?, detail = ? WHERE id = ?', [
                    mb_substr('⚠️ ' . t('Niet-geautoriseerde verbinding') . " ({$d['n']}×): $label – $ip", 0, 250),
                    mb_substr($msg, 0, 1000), json_encode($d, JSON_UNESCAPED_UNICODE), $prev['id']]);
                return;
            }
            I18n::forNotify(function () use ($what, $ip, $msg, $key, $label) {
                $title = '⚠️ ' . t('Niet-geautoriseerde verbinding') . ": $label – $ip";
                // Kanalen en prioriteit: de rij ⚠️ bij ℹ️ Systeeminfo (standaard Pushover met geluid). Ook tijdens stille uren.
                $c = NotifyRules::sysinfo()['sec'];
                $n = Notify::send($title, $msg, ['channels' => $c, 'prio' => (int) $c['prio'], 'status' => STATUS_WARN, 'event' => 'unauthorized', 'anchor' => '#alerts',
                    'webhook_extra' => ['ip' => $ip], 'damp' => Noise::key('sec', $title, $msg)]);   // 1.235.0: via Notify; 1.383.0: dempen
                q("INSERT INTO alerts (check_id, status, title, message, sent_ok, email_ok, webhook_ok, chat_ok, kind, ip, detail) VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, 'sec', ?, ?)", [
                    STATUS_WARN, mb_substr($title, 0, 250), mb_substr($msg . Notify::errText($n['errors']), 0, 1000), $n['push'] ? 1 : 0, Notify::flag($n['email']), Notify::flag($n['webhook']), Notify::flag($n['chat']), Notify::ip($ip),
                    json_encode(['key' => $key, 'what' => $what, 'n' => 1, 'last' => now()], JSON_UNESCAPED_UNICODE)]);
            });
        } catch (Throwable) {
            // Nooit het verzoek zelf laten mislukken door een melding
        }
    }

    // ------------------------------------------------------------------ logins in RzSense

    /** Geslaagde login (wachtwoord, met 2FA, of een onthouden apparaat) */
    /** Voor "Mijn laatste logins" (Mijn account): gelukt of mislukt, per account */
    private static function logLogin(?int $userId, bool $ok, string $how): void
    {
        if (!$userId) {
            return;
        }
        try {
            q('INSERT INTO login_log (user_id, ok, ip, how, device, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$userId, $ok ? 1 : 0, mb_substr(client_ip(), 0, 45), $how,
                function_exists('device_name') ? mb_substr(device_name(), 0, 120) : null, now()]);
        } catch (Throwable) {
        }
    }

    /** De laatste logins van een account (nieuwste eerst) */
    public static function loginHistory(int $userId, int $limit = 10): array
    {
        return q('SELECT created_at, ok, ip, how, device FROM login_log WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)), [$userId])->fetchAll();
    }

    public static function loginOk(array $u, string $how): void
    {
        $ip = client_ip();
        self::logLogin(isset($u['id']) ? (int) $u['id'] : (int) q('SELECT id FROM users WHERE username = ?', [(string) $u['username']])->fetchColumn(), true, $how);
        try {
            q("DELETE FROM security_fails WHERE kind = 'login' AND user = ?", [(string) $u['username']]);   // gelukt: opnieuw tellen
        } catch (Throwable) {
        }
        $dev = function_exists('device_name') ? device_name() : '';
        Monitor::sysInfo('login_ok', null, null, 'ℹ️ ' . t('Ingelogd: {user}', ['user' => $u['username']]),
            fn() => t('{user} logde in vanaf {ip} ({how})', ['user' => $u['username'], 'ip' => $ip, 'how' => t($how)]) . ($dev !== '' ? " · $dev" : ''), $ip);
    }

    // ------------------------------------------------------------------ inlogbeveiliging

    /** Instellingen: na zoveel pogingen binnen zoveel minuten; account en/of IP; hoe lang (0 = tot een beheerder deblokkeert) */
    public static function lockConfig(): array
    {
        return [
            'fails' => max(1, min(50, (int) setting('login_lock_fails', '3'))),
            'window' => max(1, min(1440, (int) setting('login_lock_window', '10'))),
            'account' => setting('login_lock_account', '1') === '1',
            'ip' => setting('login_lock_ip', '1') === '1',
            'minutes' => max(0, min(525600, (int) setting('login_lock_minutes', '60'))),
        ];
    }

    /** Komt dit verzoek uit een van de lokale netwerken (Instellingen → Toegang)? Via een onbekende proxy: nee. */
    public static function fromLan(): bool
    {
        return Https::internal();
    }

    /** Is dit account (nu nog) geblokkeerd? @param array $u met locked_at en locked_until */
    public static function accountLocked(array $u): bool
    {
        return !empty($u['locked_at']) && (empty($u['locked_until']) || strtotime((string) $u['locked_until']) > time());
    }

    /** Beheerder deblokkeert een account (en de telling begint opnieuw) */
    public static function unlockUser(int $id, string $by): bool
    {
        $was = q('SELECT username, locked_at, locked_until, locked_ip, locked_reason FROM users WHERE id = ?', [$id])->fetch();
        if (!$was) {
            return false;
        }
        $name = (string) $was['username'];
        q('UPDATE users SET locked_at = NULL, locked_until = NULL, locked_ip = NULL, locked_reason = NULL WHERE id = ?', [$id]);
        q("DELETE FROM security_fails WHERE kind = 'login' AND user = ?", [$name]);
        AgentCommands::audit($by, 'Account gedeblokkeerd', $name);
        if (self::accountLocked($was)) {
            self::logUnlocked($was, $by);
            self::unlockedInfo($name, t('door {by}', ['by' => $by]));
        }
        return true;
    }

    /**
     * Mislukte login. Losse pogingen: ℹ️ (per IP één regel per uur met een teller). Zoveel als ingesteld binnen de tijd:
     * per account (vanaf welk IP dan ook) wordt het account geblokkeerd, per IP (van buiten het LAN) het IP; ⚠️ + Pushover.
     * $exists: of de gebruikersnaam bestaat (anders valt er geen account te blokkeren).
     */
    public static function loginFailed(string $username, string $why, bool $exists = false): void
    {
        try {
            $ip = client_ip();
            $cfg = self::lockConfig();
            $user = mb_substr(trim($username), 0, 64) ?: '?';
            if ($exists) {
                self::logLogin((int) q('SELECT id FROM users WHERE username = ?', [$user])->fetchColumn(), false, $why);
            }
            $since = date('Y-m-d H:i:s', time() - $cfg['window'] * 60);
            q("INSERT INTO security_fails (ip, kind, user, created_at) VALUES (?, 'login', ?, ?)", [mb_substr($ip, 0, 45), $user, now()]);
            $nIp = (int) q("SELECT COUNT(*) FROM security_fails WHERE ip = ? AND kind = 'login' AND created_at >= ?", [mb_substr($ip, 0, 45), $since])->fetchColumn();
            $nUser = $exists ? (int) q("SELECT COUNT(*) FROM security_fails WHERE user = ? AND kind = 'login' AND created_at >= ?", [$user, $since])->fetchColumn() : 0;
            $until = $cfg['minutes'] > 0 ? date('Y-m-d H:i:s', time() + $cfg['minutes'] * 60) : null;
            $done = [];
            // Whitelist (1.83.0): een account erop wordt nooit vergrendeld, een IP erop nooit geblokkeerd
            if ($cfg['account'] && $exists && $nUser >= $cfg['fails'] && !Whitelist::user($user)
                && q('UPDATE users SET locked_at = ?, locked_until = ?, locked_ip = ?, locked_reason = ? WHERE username = ? AND (locked_at IS NULL OR (locked_until IS NOT NULL AND locked_until <= NOW()))',
                    [now(), $until, mb_substr($ip, 0, 45), mb_substr(t('{n} mislukte logins binnen {m} minuten', ['n' => $nUser, 'm' => $cfg['window']]), 0, 200), $user])->rowCount() > 0) {
                $done[] = '🔒 ' . t('account {user} geblokkeerd', ['user' => $user]);
                Monitor::sysInfo('account_lock', null, null, '🔒 ' . t('Account geblokkeerd: {user}', ['user' => $user]),
                    fn() => t('Account {user} is geblokkeerd na {n} mislukte logins binnen {m} minuten (laatste vanaf {ip})', ['user' => $user, 'n' => $nUser, 'm' => $cfg['window'], 'ip' => $ip])
                        . ' · ' . ($until ? t('tot {t}', ['t' => date('d-m H:i', strtotime($until))]) : t('tot een beheerder deblokkeert')) . ' · ' . t('vanaf het lokale netwerk kan inloggen nog wel'), $ip);
            }
            if ($cfg['ip'] && $nIp >= $cfg['fails'] && !self::fromLan() && !Https::unknownProxy() && !self::blockFor($ip) && !Whitelist::ip($ip)
                && self::block($ip, t('automatisch: {n} mislukte logins ({user})', ['n' => $nIp, 'user' => $user]), 'automatisch', $until, true) === true) {
                $done[] = '⛔ ' . t('IP {ip} geblokkeerd', ['ip' => $ip]);
            }
            if ($done || max($nIp, $nUser) >= $cfg['fails']) {
                self::unauthorized('login', t('{n} mislukte logins binnen {m} minuten', ['n' => max($nIp, $nUser), 'm' => $cfg['window']])
                    . ($done ? ' · ' . implode(' · ', $done) . ($until ? ' ' . t('tot {t}', ['t' => date('d-m H:i', strtotime($until))]) : ' (' . t('tot een beheerder deblokkeert') . ')') : ''),
                    [t('gebruiker') => $user, t('laatste') => t($why)]);
                return;
            }
            // ℹ️, opgeteld per IP per uur
            $prev = q("SELECT id, detail FROM alerts WHERE kind = 'info' AND ip = ? AND created_at >= ? AND JSON_UNQUOTE(JSON_EXTRACT(detail, '$.key')) = 'loginfail'
                       ORDER BY id DESC LIMIT 1", [mb_substr($ip, 0, 45), date('Y-m-d H:i:s', time() - 3600)])->fetch();
            if ($prev) {
                $d = json_decode((string) $prev['detail'], true) ?: [];
                $d['n'] = (int) ($d['n'] ?? 1) + 1;
                $d['users'] = array_slice(array_values(array_unique(array_merge((array) ($d['users'] ?? []), [$user]))), 0, 10);
                q('UPDATE alerts SET title = ?, message = ?, detail = ? WHERE id = ?', [
                    mb_substr('ℹ️ ' . t('Mislukte login') . " ({$d['n']}×) – $ip", 0, 250),
                    mb_substr(t('Mislukte login vanaf {ip}: {why}', ['ip' => $ip, 'why' => t($why)]) . ' · ' . t('gebruiker') . ': ' . implode(', ', $d['users']), 0, 1000),
                    json_encode($d, JSON_UNESCAPED_UNICODE), $prev['id']]);
                return;
            }
            Monitor::sysInfo('login_fail', null, null, 'ℹ️ ' . t('Mislukte login') . " – $ip",
                fn() => t('Mislukte login vanaf {ip}: {why}', ['ip' => $ip, 'why' => t($why)]) . ' · ' . t('gebruiker') . ": $user", $ip,
                ['key' => 'loginfail', 'n' => 1, 'users' => [$user]]);
        } catch (Throwable) {
        }
    }

    // ------------------------------------------------------------------ agents

    /**
     * ℹ️ als een agent verbindt: de eerste keer, na stil te zijn geweest, of vanaf een ander IP-adres.
     * $prev = de server vóór dit rapport (agent_seen, agent_ip, agent_tick).
     */
    public static function agentConnected(array $prev, bool $encrypted): void
    {
        $ip = client_ip();
        $seen = $prev['agent_seen'] ?? null;
        $why = match (true) {
            !$seen => t('verbindt voor het eerst'),
            strtotime((string) $seen) < time() - agent_stale_seconds(isset($prev['agent_tick']) ? (int) $prev['agent_tick'] : null)
                => t('verbindt weer (stil sinds {t})', ['t' => date('d-m H:i', strtotime((string) $seen))]),
            ($prev['agent_ip'] ?? '') !== '' && $prev['agent_ip'] !== $ip => t('verbindt vanaf een ander IP-adres (was {old})', ['old' => $prev['agent_ip']]),
            default => null,
        };
        $gap = self::receiveGap();
        if ($why === null) {
            return;
        }
        // 1.410.0: was RzSense zelf (of de weg ernaartoe) stil, dan één bericht voor alle agents (receiveGap), niet per server
        if ($gap !== null && $seen && self::inGap((int) strtotime((string) $seen), $gap, time())
            && strtotime((string) $seen) < time() - agent_stale_seconds(isset($prev['agent_tick']) ? (int) $prev['agent_tick'] : null)) {
            return;
        }
        Monitor::sysInfo('agent_connect', (int) $prev['id'], (string) $prev['name'], 'ℹ️ ' . t('Agent verbonden: {name}', ['name' => $prev['name']]),
            fn() => t('Agent op {name} {why}', ['name' => $prev['name'], 'why' => $why]) . " · IP $ip · " . ($encrypted ? '🔒 ' . t('versleuteld') : '🔓 ' . t('niet versleuteld')), $ip);
    }

    /**
     * 1.410.0: kreeg RzSense een tijd van geen enkele agent een rapport? Dan lag het aan RzSense of de weg ernaartoe (proxy,
     * tunnel, netwerk), niet aan de servers: één bericht "de agents verbinden weer" in plaats van een per server, en geen
     * los bericht per server die in diezelfde tijd stil was. Wordt bij elk rapport aangeroepen; schrijft hooguit eens per
     * 30 seconden. Geeft [begin, einde] van het laatste gat terug, of null.
     * @return array{0: int, 1: int}|null
     */
    public static function receiveGap(?int $now = null): ?array
    {
        $now ??= time();
        $rx = q("SELECT value FROM settings WHERE name = 'agent_rx_last'")->fetchColumn();
        $last = $rx === false ? 0 : (int) $rx;
        if ($now - $last >= 30 && setting_swap('agent_rx_last', $rx === false ? null : (string) $rx, (string) $now)) {
            $agents = (int) q("SELECT COUNT(*) FROM hosts WHERE enabled = 1 AND mode = 'agent'")->fetchColumn();
            if ($last > 0 && $agents >= 3 && $now - $last > agent_stale_seconds(null)) {
                save_setting('agent_rx_gap', "$last,$now");
                Monitor::sysInfo('agent_connect', null, null, 'ℹ️ ' . t('Agents verbinden weer'),
                    fn() => t('RzSense kreeg van {from} tot {to} van geen enkele agent een rapport ({n} agents). Dan lag het aan RzSense zelf of de weg ernaartoe (proxy, tunnel, netwerk), niet aan de servers. De agents verbinden weer.',
                        ['from' => date('d-m H:i', $last), 'to' => date('H:i', $now), 'n' => $agents]));
            }
        }
        $g = array_map('intval', explode(',', (string) (q("SELECT value FROM settings WHERE name = 'agent_rx_gap'")->fetchColumn() ?: '')));
        return count($g) === 2 && $g[0] > 0 ? [$g[0], $g[1]] : null;
    }

    /**
     * Viel de stilte van deze agent samen met het gat van RzSense? (begon hooguit 15 minuten vóór het gat, en de agent komt
     * binnen een uur na het einde terug)
     * @param array{0: int, 1: int} $gap
     */
    public static function inGap(int $seen, array $gap, int $now): bool
    {
        return $seen >= $gap[0] - 900 && $seen <= $gap[1] && $now <= $gap[1] + 3600;
    }

    public static function purge(): void
    {
        q('DELETE FROM security_fails WHERE created_at < NOW() - INTERVAL 1 DAY');
        q('DELETE FROM login_log WHERE created_at < NOW() - INTERVAL 90 DAY');
        q('DELETE FROM block_log WHERE removed_at < NOW() - INTERVAL ? DAY', [Monitor::alertDays()]);
        Stealth::purge();
        q('DELETE FROM agent_nonces WHERE created_at < NOW() - INTERVAL ' . (RelayPull::any() ? 25 : 1) . ' HOUR');   // 1.292.0
    }
}
