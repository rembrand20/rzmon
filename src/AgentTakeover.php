<?php
/**
 * 1.344.0: overnemen per server. De Go-agent (rzsense) doet op een Linux-server het werk van de bash-agent, als jij dat
 * per server vraagt en het veilig kan:
 *   - de proef liep lang genoeg en was (bijna) altijd gelijk aan de bash-agent;
 *   - de server gebruikt niets wat de Go-agent nog niet meet (anders zou dat stilvallen);
 *   - op de server staat alles klaar om terug te vallen op de bash-agent.
 * RzSense vraagt het dan in het antwoord op een proefronde. De bash-agent wordt uitgezet, niet weggehaald; vraag je het
 * terug, valt een onderdeel later toch buiten wat de Go-agent kan, of lukt het rapporteren niet, dan gaat hij weer aan.
 */
final class AgentTakeover
{
    public const ROUNDS = 60;     // zoveel vergeleken proefrondes (een uur)
    public const PCT = 98.0;      // zoveel procent daarvan gelijk
    public const OS = 'linux-go'; // hosts.os zolang de Go-agent het werk doet

    /** Regels in de testlijst die de Go-agent uitvoert, of die alleen een losse vraag zijn (dan gebeurt er even niets) */
    private const LINES_OK = ['goauto', 'limits', 'conf', 'auth', 'cmd', 'db', 'heal', 'watchdog', 'log', 'logsrc', 'logship', 'logscan', 'logpause', 'logdirs', 'logbrowse', 'patch', 'path', 'pathtp', 'iperfs', 'tick', 'ival', 'svc', 'ports', 'url', 'port', 'cert', 'certdirs', 'certscan', 'proc', 'selftest', 'exprobe', 'diag', 'diskscan', 'dclean',
        // 1.360.0 (Go-agent 0.29.0): het IDS, met blokkeren, de lokaas-poort, een proces stoppen, isoleren en bestanden bewaken
        'ids', 'block', 'knet', 'outblock', 'decoy', 'kill', 'isolate', 'userlock', 'fim', 'truenas_fw',
        // 1.361.0 (Go-agent 0.30.0): Realtime en de endpoint-sensoren (de eigen watcher van de Go-agent)
        'realtime', 'edr', 'edrself',
        // 1.362.0 (Go-agent 0.31.0): ransomware herkennen
        'ransom', 'ransompath',
        // 1.363.0 (Go-agent 0.32.0): Programma's, jagen op sporen en tijdelijk sudo
        'apps', 'appblock', 'iochunt', 'iocsha', 'iocpath', 'sudo',
        // 1.364.0 (Go-agent 0.33.0): logs van webdiensten
        'weblog',
        // 1.365.0 (Go-agent 0.34.0): de reverse proxy beschermen (de WAF, antivirus en Suricata nog niet)
        'proxy', 'proxylan', 'proxysite', 'proxyblock', 'proxytags', 'proxypass', 'proxytrust', 'proxydev',
        // 1.366.0 (Go-agent 0.35.0): de WAF op de reverse proxy
        'waf', 'wafsite', 'wafex',
        // 1.367.0 (Go-agent 0.36.0): uploads scannen (ClamAV) en Suricata op het proxynetwerk
        'av', 'avdir', 'avfull', 'avrestore', 'avdelete', 'nids'];
    /** Agent-checks die de Go-agent meet; andere soorten die van de agent komen, houden het overnemen tegen */
    private const CHECKS_BLOCK = ['ha'];

    /** Wat een regel in de testlijst voor de gebruiker is */
    private static function lineLabel(string $type): string
    {
        return match (true) {
            $type === 'realtime' => t('Realtime'),
            $type === 'auth' => t('Logins, sudo en su'),
            in_array($type, ['ids', 'block', 'unblock', 'isolate', 'userlock', 'decoy', 'fim', 'canary', 'knet', 'outblock', 'net'], true) => t('IDS'),
            str_starts_with($type, 'edr') => t('Endpoint-sensoren (EDR)'),
            in_array($type, ['weblog', 'web'], true) => t('Logs van webdiensten'),
            $type === 'watchdog' => t('De waakhond'),
            str_starts_with($type, 'log') => t('Logs verzamelen of doorzoeken'),
            $type === 'cmd' => t('Commando-checks'),
            in_array($type, ['apps', 'appctl', 'appblock'], true) => t('Programma\'s'),
            str_starts_with($type, 'ioc') => t('Jagen op sporen'),
            str_starts_with($type, 'ransom') => t('Ransomware herkennen'),
            $type === 'patch' => t('Updates'),
            in_array($type, ['relay', 'rchk'], true) => t('Relay'),
            $type === 'sudo' => t('Tijdelijk sudo'),
            str_starts_with($type, 'proxy') => t('Reverse proxy beschermen'),
            str_starts_with($type, 'waf') => t('WAF'),
            str_starts_with($type, 'av') => t('Antivirus (ClamAV)'),
            $type === 'nids' => t('Suricata'),
            in_array($type, ['path', 'pathtp', 'paths', 'iperf', 'iperfs', 'tp'], true) => t('Pad-checks en doorvoer'),
            $type === 'db' => t('Databasechecks'),
            $type === 'diag' => t('Diagnose voor AI-advies'),
            default => t('het onderdeel “{x}”', ['x' => $type]),
        };
    }

    /**
     * Wat deze server gebruikt dat de Go-agent nog niet kan (leeg = niets houdt het tegen)
     * @param array<string, mixed> $host
     * @return list<string>
     */
    public static function blockers(array $host): array
    {
        $id = (int) $host['id'];
        $out = [];
        if (($host['mode'] ?? 'agent') !== 'agent') {
            return [t('deze server werkt niet met een agent')];
        }
        // 1.394.1: TrueNAS SCALE nog niet: /usr en /etc komen bij elke TrueNAS-update terug zoals ze waren
        if (Truenas::is($id)) {
            $out[] = t('TrueNAS SCALE (de Go-agent wordt hier nog niet ondersteund)');
        }
        $tick = agent_tick((int) ($host['agent_tick'] ?? 0) ?: null);
        if ($tick < 60) {
            $out[] = t('rapporteert vaker dan elke minuut (elke {n} s)', ['n' => $tick]);
        }
        if (!function_exists('agent_tests_text')) {
            defined('RZ_API') || define('RZ_API', true);   // buiten de API (cron, tests)
            require_once __DIR__ . '/api/functies.php';
        }
        // 1.345.1: logs van webdiensten staan standaard voor elke server aan, maar tellen alleen waar de bash-agent zo'n log vond
        $web = q("SELECT src FROM weblog_state WHERE host_id = ? AND path IS NOT NULL AND path <> ''", [$id])->fetchAll(PDO::FETCH_COLUMN);
        foreach (explode("\n", agent_tests_text($id, false)) as $line) {
            $f = explode("\t", $line);
            if (count($f) >= 3 && $f[1] === 'weblog' && !in_array($f[2], $web, true)) {
                continue;
            }
            if (count($f) >= 3 && !in_array($f[1], self::LINES_OK, true) && !($f[1] === 'apps' && $f[2] === '0')) {   // apps 0: Programma's staat uit
                $out[] = self::lineLabel($f[1]);
            }
        }
        foreach (q('SELECT DISTINCT type FROM checks WHERE host_id = ? AND enabled = 1', [$id])->fetchAll(PDO::FETCH_COLUMN) as $type) {
            if (in_array($type, self::CHECKS_BLOCK, true)) {
                $out[] = t('een check van de soort “{x}”', ['x' => (string) $type]);
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * De stand voor één server: mag het, wat houdt het tegen, en wie doet nu het werk
     * @return array<string, mixed>
     */
    public static function check(int $hostId): array
    {
        $host = q('SELECT * FROM hosts WHERE id = ?', [$hostId])->fetch();
        if (!$host) {
            return ['can' => false, 'want' => false, 'active' => false, 'blockers' => [], 'proof' => [], 'ready' => [], 'note' => ''];
        }
        $active = ($host['os'] ?? '') === self::OS;
        $s = AgentData::get($hostId, 'shadow') ?? [];
        $live = AgentData::get($hostId, 'goready') ?? [];   // wat de Go-agent zelf het laatst meldde (ook als hij het werk doet)
        $ready = (array) ($live['ready'] ?? $s['ready'] ?? []);
        [$rounds, $okN] = AgentShadow::proof($s);   // 1.410.1: de laatste rondes, niet de hele proef
        $pct = $rounds > 0 ? round($okN / $rounds * 100, 1) : 0.0;
        $proof = [];
        if ($s === []) {
            $proof[] = t('de proef loopt nog niet op deze server');
        } else {
            if ($rounds < self::ROUNDS) {
                $proof[] = t('nog {n} proefrondes te gaan (er zijn er {need} nodig)', ['n' => self::ROUNDS - $rounds, 'need' => self::ROUNDS]);
            }
            if ($rounds > 0 && $pct < self::PCT) {
                $proof[] = t('{pct}% van de proefrondes was gelijk; er is {need}% nodig', ['pct' => $pct, 'need' => self::PCT]);
            }
            if (!$active && strtotime((string) ($s['at'] ?? '')) < time() - 300) {
                $proof[] = t('er komt geen proefronde meer binnen');
            }
            // 1.369.4: nieuwer dan de gebouwde versie is ook goed (tussen een nieuwe versie en het bouwen ervan)
            if (!$active && !(preg_match('/^\d+\.\d+\.\d+$/', (string) ($s['version'] ?? '')) && version_compare((string) $s['version'], AGENT_WIN_LATEST, '>='))) {
                $proof[] = t('de Go-agent op de server is nog niet bijgewerkt naar {v}', ['v' => AGENT_WIN_LATEST]);
            }
        }
        $need = [];
        if ($s !== [] && !$active) {
            foreach (['systemd' => t('de server gebruikt geen systemd'), 'bash_timer' => t('de bash-agent draait niet via zijn timer (rzmon-agent.timer)'),
                'fallback' => t('het bewakertje voor de terugval ontbreekt: voer het installatiecommando opnieuw uit'),
                'key_write' => t('de Go-agent mag niet in de sleutelmap schrijven: voer het installatiecommando opnieuw uit'),
                'cache_write' => t('de Go-agent mag niet in de map van de bash-agent schrijven (voor de stand van de logins): voer het installatiecommando opnieuw uit')] as $k => $why) {
                if (empty($ready[$k])) {
                    $need[] = $why;
                }
            }
        }
        $blockers = self::blockers($host);
        return [
            'can' => $blockers === [] && $proof === [] && $need === [],
            'want' => self::wanted($host),
            'auto' => self::auto() && ($host['go_no'] ?? null) === null,   // 1.406.0
            'active' => $active,
            'cleanup' => self::cleanupState($host),   // 1.381.0
            'seen' => $host['agent_seen'] ?? null,
            'version' => $active ? ($host['agent_version'] ?? null) : null,
            'blockers' => $blockers, 'proof' => $proof, 'need' => $need,
            'note' => (string) ($ready['note'] ?? ''),
            'install' => (array) (AgentData::get($hostId, 'goauto') ?? []),   // 1.406.0: wat de bash-agent meldde over het installeren
            'rounds' => self::ROUNDS, 'pct' => self::PCT,
        ];
    }

    /** 1.381.0: zoveel dagen doet de Go-agent het werk zonder terugval voordat de bash-agent opgeruimd mag worden (1.406.0: 5) */
    public const CLEANUP_DAYS = 5;

    /** 1.406.0: stappen bash-servers vanzelf over op de Go-agent? (Instellingen → Agents → Standaardinstellingen, standaard aan) */
    public static function auto(): bool
    {
        return setting('go_auto', '1') === '1';
    }

    /**
     * 1.406.0: moet de Go-agent op deze server het werk doen? Gevraagd met de knop, of automatisch zolang de gebruiker voor
     * deze server niet zelf voor de bash-agent koos.
     * @param array<string, mixed> $host
     */
    public static function wanted(array $host): bool
    {
        return (int) ($host['go_want'] ?? 0) === 1 || (self::auto() && ($host['go_no'] ?? null) === null);
    }

    /**
     * 1.406.0: moet de bash-agent op deze server de Go-agent zelf installeren? Alleen een gewone Linux-server met de
     * bash-agent (niet de Home Assistant-add-on, een relay, Windows of TrueNAS), en alleen als er nog geen proef loopt.
     * De bash-agent controleert zelf nog de processor, systemd en de handtekening.
     * @param array<string, mixed> $host
     */
    public static function installWanted(array $host): bool
    {
        if (!self::auto() || ($host['go_no'] ?? null) !== null || ($host['mode'] ?? '') !== 'agent' || in_array((string) ($host['os'] ?? ''), ['windows', self::OS], true)
            || ($host['agent_update_via'] ?? '') === 'ha' || (int) ($host['relay_on'] ?? 0) === 1 || Truenas::is((int) $host['id'])) {
            return false;
        }
        $s = AgentData::get((int) $host['id'], 'shadow');
        return $s === null || strtotime((string) ($s['at'] ?? '')) < time() - 86400;
    }

    /**
     * 1.381.0: mag de bash-agent opgeruimd worden?
     * @param array<string, mixed> $host
     * @return array{can: bool, why: string, days_left: int, req: ?string, solo: ?string, since: ?string, last: string}
     */
    public static function cleanupState(array $host): array
    {
        $since = $host['go_since'] ?? null;
        $solo = $host['go_solo'] ?? null;
        $req = $host['go_cleanup_req'] ?? null;
        $last = (string) ((AgentData::get((int) $host['id'], 'goready') ?? [])['ready']['cleanup'] ?? '');
        $left = $since ? max(0, (int) ceil((strtotime((string) $since) + self::CLEANUP_DAYS * 86400 - time()) / 86400)) : self::CLEANUP_DAYS;
        $why = '';
        if ($solo) {
            $why = t('de bash-agent is al opgeruimd');
        } elseif (($host['os'] ?? '') !== self::OS) {
            $why = t('de Go-agent doet het werk nog niet');
        } elseif ($left > 0) {
            $why = t('nog {n} dag(en) bedenktijd (de Go-agent moet {d} dagen het werk doen zonder terug te vallen)', ['n' => $left, 'd' => self::CLEANUP_DAYS]);
        } elseif ($req) {
            $why = t('opruimen is gevraagd; dat gebeurt bij het volgende rapport');
        }
        return ['can' => $why === '', 'why' => $why, 'days_left' => $left, 'req' => $req, 'solo' => $solo, 'since' => $since, 'last' => $last];
    }

    /**
     * 1.381.0: de knop Bash-agent opruimen
     * @return array<string, mixed>
     */
    public static function requestCleanup(int $hostId): array
    {
        $host = q('SELECT * FROM hosts WHERE id = ?', [$hostId])->fetch();
        if (!$host) {
            return ['error' => t('Server niet gevonden')];
        }
        $c = self::cleanupState($host);
        if (!$c['can']) {
            return ['error' => t('Opruimen kan nog niet: {why}', ['why' => $c['why']])];
        }
        q('UPDATE hosts SET go_cleanup_req = ? WHERE id = ?', [now(), $hostId]);
        ActionLog::add($hostId, 'rzsense', 'agent', t('Opruimen van de bash-agent gevraagd'), '', true);
        return ['ok' => true];
    }

    /**
     * 1.381.0: het overzetten per server, voor het overzicht op Servers. state: bash, proof, ready, active, solo, stays,
     * windows, none.
     * @return list<array<string, mixed>>
     */
    public static function overview(): array
    {
        $out = [];
        foreach (q("SELECT * FROM hosts WHERE mode = 'agent' AND enabled = 1 ORDER BY name") as $h) {
            $id = (int) $h['id'];
            $row = ['id' => $id, 'name' => $h['name'], 'version' => $h['agent_version'], 'seen' => $h['agent_seen']];
            if (($h['os'] ?? '') === 'windows') {
                $out[] = $row + ['state' => 'windows'];
                continue;
            }
            if (($h['agent_update_via'] ?? '') === 'ha' || (int) ($h['relay_on'] ?? 0) === 1) {
                $out[] = $row + ['state' => 'stays', 'why' => ($h['agent_update_via'] ?? '') === 'ha' ? t('Home Assistant-add-on') : t('relay')];
                continue;
            }
            if (($h['os'] ?? '') === self::OS) {
                $c = self::cleanupState($h);
                $out[] = $row + ['state' => $h['go_solo'] ? 'solo' : 'active', 'since' => $h['go_since'], 'solo' => $h['go_solo'], 'cleanup' => $c];
                continue;
            }
            if ($h['agent_seen'] === null) {
                $out[] = $row + ['state' => 'none'];
                continue;
            }
            $s = AgentData::get($id, 'shadow');
            if ($s === null) {
                $out[] = $row + ['state' => 'bash'];
                continue;
            }
            $c = self::check($id);
            [$rounds, $okN] = AgentShadow::proof($s);
            $out[] = $row + ['state' => $c['can'] ? 'ready' : 'proof', 'pct' => $rounds > 0 ? round($okN / $rounds * 100, 1) : null,
                'rounds' => $rounds, 'need' => self::ROUNDS, 'why' => implode('; ', [...$c['blockers'], ...$c['proof'], ...$c['need']])];
        }
        return $out;
    }

    /** Vraagt RzSense de Go-agent nu om over te nemen? (in het antwoord op een proefronde) */
    public static function shouldTake(int $hostId): bool
    {
        $c = self::check($hostId);
        return $c['want'] && !$c['active'] && $c['can'];
    }

    /**
     * 1.406.0: wat de bash-agent meldt over het zelf installeren van de Go-agent: st = ok, fail of skip (kan hier niet:
     * processor, geen systemd, OpenSSL te oud …), met een korte tekst. Een fout of "kan niet" één keer melden (per tekst).
     * @param array<string, mixed> $host
     * @param array<string, mixed> $in
     */
    public static function installReport(array $host, array $in): void
    {
        $st = in_array($in['st'] ?? '', ['ok', 'fail', 'skip'], true) ? (string) $in['st'] : '';
        if ($st === '') {
            return;
        }
        $msg = mb_substr(preg_replace('/[^\p{L}\p{N} .,:;()\/_+=%-]/u', '', (string) ($in['msg'] ?? '')) ?? '', 0, 200);
        $id = (int) $host['id'];
        $prev = AgentData::get($id, 'goauto') ?? [];
        AgentData::put($id, 'goauto', ['st' => $st, 'msg' => $msg, 'at' => now()]);
        if ($st === 'ok' || (($prev['st'] ?? '') === $st && ($prev['msg'] ?? '') === $msg)) {
            return;   // gelukt: de melding komt bij de eerste proefronde
        }
        $txt = $st === 'skip'
            ? static fn() => t('De Go-agent kan op deze server niet automatisch geïnstalleerd worden: {m}. De bash-agent blijft het werk doen.', ['m' => $msg])
            : static fn() => t('Automatisch installeren van de Go-agent is niet gelukt: {m}. De bash-agent blijft het werk doen en probeert het over 6 uur opnieuw.', ['m' => $msg]);
        ActionLog::add($id, 'agent', 'agent', t('Go-agent automatisch installeren'), $txt(), false, '', null, 'agent');
        Monitor::infoHost($host, $txt, 'agent_update_fail');
    }

    /**
     * De keuze van de gebruiker bewaren. Aanzetten kan alleen als niets het tegenhoudt.
     * @return array<string, mixed> de nieuwe stand, of ['error' => …]
     */
    public static function request(int $hostId, bool $on): array
    {
        $c = self::check($hostId);
        if ($on && !$c['can'] && !$c['active']) {
            return ['error' => t('Overnemen kan nog niet: {why}', ['why' => implode('; ', [...$c['blockers'], ...$c['proof'], ...$c['need']])])];
        }
        // 1.406.0: terug naar de bash-agent = deze server stapt ook niet meer vanzelf over (tot je het weer vraagt)
        q('UPDATE hosts SET go_want = ?, go_no = ? WHERE id = ?', [$on ? 1 : 0, $on ? null : now(), $hostId]);
        ActionLog::add($hostId, 'rzsense', 'agent', $on ? t('Overnemen door de Go-agent gevraagd') : t('Terug naar de bash-agent gevraagd'), '', true);
        return self::check($hostId);
    }

    /**
     * Wat de Go-agent over zichzelf meldt (proefronde of echt rapport): staat alles klaar, en zijn laatste opmerking
     * @return array<string, mixed>
     */
    public static function cleanReady(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        $out = ['mode' => ($in['mode'] ?? '') === 'active' ? 'active' : 'shadow', 'note' => mb_substr((string) ($in['note'] ?? ''), 0, 300)];
        foreach (['systemd', 'bash_timer', 'fallback', 'key_write', 'cache_write', 'standalone'] as $k) {
            $out[$k] = !empty($in[$k]);
        }
        $out['cleanup'] = mb_substr((string) ($in['cleanup'] ?? ''), 0, 300);   // 1.381.0: de uitkomst van het opruimen
        return $out;
    }

    /**
     * Een echt rapport van de Go-agent: zijn stand bewaren en bepalen wat er terug moet
     * @param array<string, mixed> $host
     * @param array<string, mixed> $in
     * @return array<string, mixed> velden voor het antwoord (go_back, go_update)
     */
    public static function fromAgent(array $host, array $in): array
    {
        $id = (int) $host['id'];
        $ready = self::cleanReady($in['ready'] ?? null);
        AgentData::put($id, 'goready', ['at' => now(), 'ready' => $ready, 'update_last' => mb_substr((string) ($in['update_last'] ?? ''), 0, 300)]);
        $host = q('SELECT * FROM hosts WHERE id = ?', [$id])->fetch() ?: $host;   // het rapport kent maar een deel van de kolommen
        $out = [];
        if ($host['go_since'] === null) {
            q('UPDATE hosts SET go_since = ? WHERE id = ?', [now(), $id]);   // 1.381.0: van vóór deze versie: de bedenktijd begint nu
        }
        // 1.381.0: zelfstandig (nieuwe server, of de bash-agent is opgeruimd): nooit terug naar bash, en "volledig verbonden"
        if ($ready['standalone']) {
            if ($host['go_solo'] === null) {
                q('UPDATE hosts SET go_solo = ?, go_want = 1, go_cleanup_req = NULL WHERE id = ?', [now(), $id]);
                $txt = $host['go_cleanup_req'] !== null ? static fn() => t('De bash-agent is opgeruimd: de server is volledig verbonden met de daemon van de Go-agent')
                    : static fn() => t('De server is zelfstandig verbonden met de daemon van de Go-agent (zonder bash-agent)');
                ActionLog::add($id, 'agent', 'agent', $txt(), $ready['cleanup'], true, '', null, 'agent');
                Monitor::infoHost($host, $txt);
            }
            if (($u = AgentShadow::updateFor((string) ($in['arch'] ?? ''), (string) ($in['agent_version'] ?? ''))) !== null) {
                $out['go_update'] = $u;
            }
            return $out;
        }
        // 1.406.0: automatisch: na de bedenktijd de bash-agent vanzelf opruimen
        if (self::wanted($host) && self::auto() && ($host['go_no'] ?? null) === null && $host['go_cleanup_req'] === null && self::cleanupState($host)['can']) {
            q('UPDATE hosts SET go_cleanup_req = ? WHERE id = ?', [now(), $id]);
            $host['go_cleanup_req'] = now();
            $txt = static fn() => t('De Go-agent doet al {d} dagen het werk zonder terug te vallen: de bash-agent wordt nu opgeruimd', ['d' => self::CLEANUP_DAYS]);
            ActionLog::add($id, 'agent', 'agent', t('Bash-agent automatisch opruimen'), $txt(), true, '', null, 'agent');
            Monitor::infoHost($host, $txt);
        }
        if ($host['go_cleanup_req'] !== null && self::wanted($host)) {
            $out['go_cleanup'] = true;   // 1.381.0: de knop Bash-agent opruimen (na de bedenktijd)
        }
        if (!self::wanted($host)) {
            $out['go_back'] = true;   // de gebruiker vroeg het terug
        } elseif (($why = self::blockers($host)) !== []) {
            $out['go_back'] = true;   // er is iets aangezet wat de Go-agent nog niet kan: dat mag niet stilvallen
            Monitor::infoHost($host, static fn() => t('De bash-agent neemt het werk weer over: {why} kan de Go-agent nog niet', ['why' => implode(', ', $why)]));
        } elseif (($u = AgentShadow::updateFor((string) ($in['arch'] ?? ''), (string) ($in['agent_version'] ?? ''))) !== null) {
            $out['go_update'] = $u;
        }
        return $out;
    }

    /**
     * Wisselde de agent die het werk doet? Dan één regel in het logboek en een bericht.
     * @param array<string, mixed> $host
     */
    public static function noteSwitch(array $host, string $os, ?string $version): void
    {
        $was = (string) ($host['os'] ?? '');
        if ($was === $os || ($was !== self::OS && $os !== self::OS)) {
            return;
        }
        $txt = $os === self::OS
            ? static fn() => t('De Go-agent {v} doet nu het werk op deze server; de bash-agent staat uit', ['v' => (string) $version])
            : static fn() => t('De bash-agent {v} doet het werk weer op deze server', ['v' => (string) $version]);
        // 1.381.0: de bedenktijd begint bij het overnemen, en opnieuw na een terugval
        q('UPDATE hosts SET go_since = ?, go_solo = NULL, go_cleanup_req = NULL WHERE id = ?', [$os === self::OS ? now() : null, (int) $host['id']]);
        ActionLog::add((int) $host['id'], 'agent', 'agent', $txt(), '', true, '', null, 'agent');
        Monitor::infoHost($host, $txt);
    }
}
