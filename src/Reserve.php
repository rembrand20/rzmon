<?php
declare(strict_types=1);

/**
 * 1.286.0: reserve-RzSense. Een tweede RzSense (bv. een container op een andere machine) die een kopie bijhoudt van de
 * hoofdserver, zodat hij later het werk kan overnemen (1.287.0).
 *
 * - Koppelen: op de hoofdserver een koppelcode maken (1 uur geldig), op de reserve het adres van de hoofdserver en die
 *   code invullen. Daarna delen ze een geheime sleutel; alles tussen de twee is daarmee versleuteld (sodium secretbox)
 *   en ondertekend (HMAC), bovenop https.
 * - De reserve doet al het werk: elke minuut vraagt hij de hoofdserver hoe het gaat (dat is meteen de controle of hij
 *   bereikbaar is) en haalt hij nieuwe kopieën op, in stukken van 16 MB, een paar per minuut. De hoofdserver hoeft de
 *   reserve dus niet te kunnen bereiken.
 * - De hoofdserver maakt elke 15 minuten een kleine kopie (servers, checks, agentsleutels, instellingen, gebruikers;
 *   zonder geschiedenis en logs) en één keer per nacht een volledige kopie (met geschiedenis).
 * - Op de reserve blijven eigen dingen staan: sessies, onthouden logins en passkeys (horen bij zijn eigen adres), en
 *   (1.394.0) de toegestane apparaten gaan wél mee: het apparaat-cookie geldt dan voor het domein dat beide delen; wat
 *   op de reserve zelf is toegestaan blijft daar ook staan;
 *   de instellingen voor zijn eigen adres, proxy, https, toegang, back-ups en updates.
 * - Een reserve in stand-by doet verder niets: geen checks, geen meldingen, geen rapporten.
 * - 1.287.0: overnemen. De hoofdserver geeft zijn agents (1.111.0+) het adres van de reserve. Een agent die de hoofdserver
 *   en zijn reserve-adres niet bereikt, probeert de reserve. Die neemt het werk over als de hoofdserver voor hem zelf al
 *   minstens 5 minuten onbereikbaar is én er een echt (versleuteld) rapport van een bekende agent binnenkomt. Zo nemen er
 *   nooit twee tegelijk het werk: ziet de reserve de hoofdserver nog, dan zegt hij 503 en houdt de agent zijn metingen vast.
 *   Overnemen en teruggeven gaan met een melding via je kanalen. Is de hoofdserver tien minuten achter elkaar weer
 *   bereikbaar, dan gaat de reserve terug naar stand-by en gaan de agents vanzelf terug. Op een actieve reserve
 *   verandert niets aan de agents: geen nieuwe sleutels, adressen of updates.
 * - 1.393.0: altijd maar één actieve node. Zolang de reserve actief is (hij meldt dat elke minuut), weigert de
 *   hoofdserver rapporten van agents (503) en verstuurt hij geen meldingen; zo kan een agent die de hoofdserver weer ziet
 *   niets op de verkeerde plek afleveren. Agents (1.126.0+, Go-agent 0.45.0+) blijven bij de reserve tot die zegt dat hij weer stand-by is
 *   (503); dat is het seintje om terug te gaan. Na hoeveel minuten de reserve overneemt, stel je zelf in (1-30).
 */
final class Reserve
{
    /** Zo groot is één stuk bij het ophalen (ruim onder de 50 MB) */
    public const CHUNK = 16 * 1024 * 1024;
    /** Zoveel stukken per minuut (rustig: ~48 MB per minuut) */
    private const CHUNKS_PER_RUN = 3;
    private const SNAP_MINUTES = 15;
    private const MAX_SKEW = 300;
    private const CODE_TTL = 3600;
    private const UA = 'RzSense-reserve';
    /** Zo lang moet de hoofdserver standaard onbereikbaar zijn voor de reserve overneemt (1.393.0: zelf in te stellen) */
    public const TAKEOVER_AFTER = 300;
    /** Zo vaak achter elkaar moet de hoofdserver weer antwoorden voor de reserve teruggeeft (1 per minuut; 1.393.0: 10) */
    public const BACK_AFTER = 10;
    /** 1.432.1: een kleine kopie (elke 15 min) ouder dan dit is te oud */
    public const SNAP_LATE = 3600;
    /** 1.393.0: zo lang geldt "de reserve is actief" op de hoofdserver na het laatste contact (daarna neemt hij weer aan) */
    // 1.398.1: 15 minuten (was 3). Zei de Standby "ik ben actief", dan blijft de Active weigeren tot de Standby zegt dat hij
    // weer stand-by is. Alleen als de Standby een kwartier niets van zich laat horen (weg?), neemt de Active het weer aan.
    // Met 3 minuten namen 's nachts beide nodes om de beurt rapporten aan (de Standby meldde zich maar eens per 11 minuten).
    private const PEER_ACTIVE_TTL = 900;

    /** 1.393.0: na hoeveel seconden zonder hoofdserver de reserve overneemt (1-30 minuten, standaard 5) */
    public static function takeoverAfter(): int
    {
        $m = (int) setting('reserve_takeover_min', '0');
        return $m >= 1 && $m <= 30 ? 60 * $m : self::TAKEOVER_AFTER;
    }

    /** 1.393.0: op de hoofdserver: na hoeveel minuten de reserve overneemt (gaat met het volgende contact naar de reserve) */
    public static function setTakeoverMin(int $n): ?string
    {
        if ($n < 1 || $n > 30) {
            return t('Kies een aantal minuten van 1 tot 30');
        }
        save_setting('reserve_takeover_min', (string) $n);
        return null;
    }

    /**
     * 1.393.0: op de hoofdserver: de reserve meldt dat hij nu het werk doet (de hoofdserver was voor hem weg). Dan is de
     * reserve de actieve node; deze hoofdserver neemt geen rapporten aan tot de reserve weer stand-by is, of de reserve drie
     * minuten niets meer liet horen.
     */
    public static function peerActive(): bool
    {
        if (self::role() !== 'primary' || self::key() === '') {
            return false;
        }
        $st = json_decode((string) setting('reserve_status', ''), true);
        $seen = strtotime((string) setting('reserve_seen', '')) ?: 0;
        return is_array($st) && ($st['state'] ?? '') === 'active' && $seen >= time() - self::PEER_ACTIVE_TTL;
    }
    /** Agent met het reserve-adres */
    public const AGENT_MIN = '1.111.0';

    /** Tabellen die bij de reserve van hemzelf blijven (nooit overschreven) */
    // 1.394.0: trusted_devices gaat wél mee (toegestane apparaten ook op de reserve; het cookie geldt dan voor het gedeelde domein)
    public const LOCAL_TABLES = ['certs', 'php_sessions', 'agent_nonces', 'remember_tokens', 'user_sessions', 'passkeys', 'jobs', 'rate_hits',
        'security_fails', 'login_log', 'stealth_doors', 'password_resets', 'password_reset_log', 'device_requests', 'notify_queue', 'reserve_beats'];   // 1.403.0: hartslag
    /** Bij de kleine kopie (elke 15 minuten) ook niet: geschiedenis, gebeurtenissen en gedownloade lijsten (die komen 's nachts mee) */
    public const SNAP_SKIP = ['alerts', 'status_changes', 'change_log', 'ids_signals', 'ids_evidence', 'app_errors', 'heal_log', 'block_log', 'path_events',
        'path_runs', 'log_batches', 'log_daily', 'net_presence', 'net_counters', 'net_traffic_day', 'net_wan_day', 'proxy_traffic', 'proxy_uniq', 'waf_events',
        'av_events', 'inet_speed', 'stats_daily', 'ti_ip', 'ti_hash', 'ti_list', 'ti_queue', 'vuln_cve', 'vuln_findings', 'vuln_inventory', 'vuln_buzz',
        'vuln_resolved', 'hibp_breaches', 'hibp_catalog', 'ip_info', 'dns_seen', 'edr_seen', 'app_seen', 'agent_gaps', 'incident_notes', 'incident_refs',
        'ids_triage', 'ioc_hunts', 'ai_advice', 'insight_score', 'insight_seen', 'log_watch_counts'];
    /** Instellingen die bij de reserve van hemzelf blijven (LIKE: \_ = een echt liggend streepje, % = de rest) */
    /**
     * 1.416.0: de toegang van een server zelf (Standby-koppeling, beheeradres, certificaten, https, Let's Encrypt, lokale
     * netwerken en proxies). Blijft bij de sync van de Standby én bij het terugzetten van een back-up op een ingerichte server.
     */
    public const ACCESS_SETTINGS = ['reserve\_%', 'https\_%', 'hsts\_%', 'le\_%', 'admin\_url', 'http\_login\_block', 'trusted\_networks',
        'trusted\_proxies', 'lan\_no\_login', 'lan\_as\_admin', 'url\_trust', 'cert\_admin', 'cert\_agents', 'certs\_%'];
    /** 1.416.0: de schakelaars van Beheer van buiten (stealth_%) volgen de Active; de eigen apparaten blijven (reserve_own_devices) */
    public const LOCAL_SETTINGS = ['reserve\_%', 'backup\_%', 'https\_%', 'hsts\_%', 'update\_%', 'le\_%', 'admin\_url', 'http\_login\_block',
        'trusted\_networks', 'trusted\_proxies', 'lan\_no\_login', 'lan\_as\_admin', 'url\_trust', 'cron\_overlap\_at',
        'cert\_admin', 'cert\_agents', 'certs\_%'];   // 1.388.0: eigen certificaten en hun koppelingen zijn per server

    public static function role(): string
    {
        $r = (string) setting('reserve_role', '');
        return in_array($r, ['primary', 'reserve'], true) ? $r : '';
    }

    /**
     * 1.371.0: de instellingen die van deze reserve zelf zijn (LIKE-patronen). Met een eigen instelling voor e-mail en
     * meldkanalen ook die; anders volgen ze de hoofdserver.
     * @return list<string>
     */
    public static function localPatterns(): array
    {
        return array_merge(self::LOCAL_SETTINGS, setting('reserve_own_notify', '0') === '1' ? ReserveGuard::NOTIFY_SETTINGS : []);
    }

    /**
     * 1.373.0: hoofdserver die het werk met de hand heeft overgedragen aan de reserve (gepland onderhoud). Dan doet hij
     * geen checks en meldingen, en weigert hij rapporten van agents (503), zodat die naar de reserve gaan. De reserve neemt
     * meteen over en geeft het niet terug zolang dit aan staat.
     */
    public static function handedOver(): bool
    {
        return self::role() === 'primary' && self::key() !== '' && (string) setting('reserve_handover', '') !== '';
    }

    /** 1.373.0: de laatst teruggezette kleine kopie (0 = nog geen: dan niet overnemen) */
    private static function snapAt(): int
    {
        return (int) setting('reserve_snap_at', '0') ?: (int) setting('reserve_full_at', '0');
    }

    /**
     * 1.373.0: "Nu overnemen" (op de reserve) of "Overdragen aan de reserve" (op de hoofdserver). Op de reserve: de
     * hoofdserver vragen het over te dragen; is hij niet bereikbaar, dan meteen overnemen. Geeft een foutmelding of null.
     */
    public static function takeNow(): ?string
    {
        if (self::key() === '') {
            return t('Er is geen Standby gekoppeld');
        }
        if (self::role() === 'primary') {
            save_setting('reserve_handover', now());
            return null;
        }
        if (self::active()) {
            return null;
        }
        $r = self::call((string) setting('reserve_primary_url', ''), 'handover', ['on' => true], self::key(), 20);
        self::activate($r['ok'] ? now() : ((string) setting('reserve_primary_down_since', '') ?: now()));
        save_setting('reserve_notify', 'handover');
        return null;
    }

    /**
     * 1.373.0: "Teruggeven". Op de hoofdserver: de overdracht stoppen; de reserve ziet dat bij zijn volgende contact en
     * geeft het werk terug (met de geschiedenis). Op de reserve: dat aan de hoofdserver vragen (die moet bereikbaar zijn).
     */
    public static function giveBack(): ?string
    {
        if (self::role() === 'primary') {
            save_setting('reserve_handover', '');
            return null;
        }
        if (!self::active()) {
            return null;
        }
        $r = self::call((string) setting('reserve_primary_url', ''), 'handover', ['on' => false], self::key(), 20);
        return $r['ok'] ? null : t('De Active is niet bereikbaar: teruggeven kan pas als hij er weer is ({e})', ['e' => (string) $r['error']]);
    }

    /** 1.371.0: is deze RzSense gekoppeld (als hoofdserver of reserve)? */
    public static function paired(): bool
    {
        return self::key() !== '';
    }

    /** Deze RzSense is een reserve die (nu) niets overneemt: dan doet de cron alleen het bijhouden */
    public static function standby(): bool
    {
        return self::role() === 'reserve' && (string) setting('reserve_key', '') !== '' && setting('reserve_state', '') !== 'active';
    }

    /**
     * 1.381.2: een passieve node: een reserve in stand-by, of een hoofdserver die het werk met de hand heeft overgedragen.
     * Die verstuurt geen enkele automatische melding (Notify::send); ze komen wel op de pagina Meldingen.
     */
    public static function passive(): bool
    {
        return self::standby() || self::handedOver() || self::peerActive();   // 1.393.0: of de reserve is nu actief
    }

    /** 1.287.0: deze reserve doet nu het werk van de hoofdserver */
    public static function active(): bool
    {
        return self::role() === 'reserve' && (string) setting('reserve_key', '') !== '' && setting('reserve_state', '') === 'active';
    }

    // ------------------------------------------------------------------ 1.287.0: overnemen en teruggeven

    /** Op de reserve, aan het begin van elk agentverzoek: in stand-by alleen een rapport (dat beslist na het aanmelden) */
    public static function gate(string $action): void
    {
        // 1.373.0: overgedragen aan de reserve: rapporten van agents horen daar (503 telt voor de agent als niet bereikbaar)
        // 1.393.0: ook als de reserve zelf heeft overgenomen: er is altijd maar één actieve node
        if ((self::handedOver() || self::peerActive()) && in_array($action, ['agent', 'agent_shadow', 'agent_logs', 'agent_pkg_progress'], true)) {
            self::busy();
        }
        if (self::role() !== 'reserve' || self::active() || $action === 'agent' || $action === 'ping') {
            return;
        }
        self::busy();
    }

    /** Op de reserve, na een geldig aangemeld rapport van een agent: overnemen, of 503 (de hoofdserver is er nog) */
    /** @param array<string, mixed> $host */
    public static function agentArrived(bool $encrypted, array $host = []): void
    {
        if (self::role() !== 'reserve' || self::active()) {
            return;
        }
        if ($encrypted) {   // 1.403.0: deze agent bereikte de Active niet (het tweede signaal om over te nemen)
            ReserveBeat::log('agent', false, 0, (string) ($host['name'] ?? ('#' . ($host['id'] ?? '?'))));
        }
        $down = (string) setting('reserve_primary_down_since', '');
        if ($encrypted && self::key() !== '' && (int) setting('reserve_snap_at', '0') > 0 && $down !== '' && strtotime($down) <= time() - self::takeoverAfter()) {
            self::activate($down);
            return;
        }
        self::busy();
    }

    /** "Ik ben stand-by": de agent houdt zijn metingen vast en probeert het de volgende keer weer bij de hoofdserver */
    private static function busy(): never
    {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        header('Retry-After: 60');
        echo '{"error":"reserve stand-by"}';
        exit;
    }

    /**
     * 1.398.1: mag de Standby het werk teruggeven? Als de Active al BACK_AFTER minuten aan één stuk antwoordt (sinds de
     * eerste keer contact na de laatste fout), met minstens twee keer contact.
     */
    public static function backDue(int $since, int $contacts, int $now): bool
    {
        return $contacts >= 2 && $now - $since >= self::BACK_AFTER * 60;
    }

    private static function activate(string $downSince): void
    {
        save_setting('reserve_back_since', '');
        save_setting('reserve_state', 'active');
        save_setting('reserve_active_since', now());
        save_setting('reserve_active_down', $downSince);
        save_setting('reserve_back_ok', '0');
        save_setting('reserve_warn_sent', '');   // 1.403.0: geen "Active reageert weer" na het teruggeven (dat zegt "Active is terug")
        save_setting('reserve_notify', 'takeover');   // de melding gaat in de cron (niet dit rapport laten wachten)
    }

    /**
     * Op een actieve reserve, elke minuut: de melding van het overnemen, en contact met de hoofdserver. Antwoordt die
     * BACK_AFTER keer achter elkaar, dan teruggeven. Geeft true als de reserve nu weer stand-by is (dan geen checks meer).
     */
    public static function activeCron(): bool
    {
        if (!self::active()) {
            return false;
        }
        $base = (string) setting('reserve_primary_url', '');
        if (setting('reserve_notify', '') === 'handover') {   // 1.373.0
            save_setting('reserve_notify', '');
            I18n::forNotify(static fn() => Monitor::notifySystem('🛟 ' . t('Standby-RzSense heeft het werk overgenomen (op verzoek)'),
                t('Het werk van {url} is overgedragen aan de Standby, bijvoorbeeld voor onderhoud. De agents rapporteren nu aan de Standby; checks en meldingen lopen hier door. Met "Teruggeven" gaat het terug.',
                    ['url' => $base]), STATUS_WARN, 'system'));
        }
        if (setting('reserve_notify', '') === 'takeover') {
            save_setting('reserve_notify', '');
            $since = (string) setting('reserve_active_down', '');
            I18n::forNotify(static fn() => Monitor::notifySystem('🛟 ' . t('Standby-RzSense heeft het werk overgenomen'),
                t('De Active {url} is sinds {t} niet bereikbaar. De agents rapporteren nu aan de Standby; checks en meldingen lopen hier door.',
                    ['url' => $base, 't' => $since !== '' ? date('d-m-Y H:i', (int) strtotime($since)) : '?']), STATUS_CRIT, 'system'));
        }
        $t0 = microtime(true);
        $r = self::call($base, 'hello', ['version' => RZMON_VERSION, 'url' => public_url(), 'status' => self::localStatus()], self::key(), 20);
        ReserveBeat::log('out', $r['ok'], (int) round((microtime(true) - $t0) * 1000), $r['ok'] ? '' : (string) $r['error']);   // 1.403.0
        if (!$r['ok']) {
            save_setting('reserve_back_ok', '0');
            save_setting('reserve_back_since', '');
            self::setError((string) $r['error']);
            return false;
        }
        save_setting('reserve_primary_seen', now());
        self::setError('');   // 1.432.1: anders bleef een oude fout (bv. HTTP 502) staan terwijl de Active al weer antwoordde
        $hm = json_decode((string) $r['body'], true);
        self::takeTakeoverMin(is_array($hm) ? $hm : []);
        self::takePub(is_array($hm) ? $hm : []);   // 1.432.2
        if (is_array($hm) && !empty($hm['handover'])) {   // 1.373.0: overgedragen: actief blijven tot "Teruggeven"
            save_setting('reserve_back_ok', '0');
            save_setting('reserve_back_since', '');
            return false;
        }
        $n = (int) setting('reserve_back_ok', '0') + 1;
        save_setting('reserve_back_ok', (string) $n);
        // 1.398.1: BACK_AFTER minuten aan één stuk bereikbaar (in tijd, niet in aantal keren contact: kwam de Standby maar
        // eens per 11 minuten aan het contact toe, dan duurde teruggeven bijna twee uur)
        $since = strtotime((string) setting('reserve_back_since', '')) ?: 0;
        if ($since === 0) {
            save_setting('reserve_back_since', now());
            return false;
        }
        if (!self::backDue($since, $n, time())) {
            return false;
        }
        self::deactivate($base);
        // 1.393.0: meteen laten weten dat de reserve weer stand-by is: dan neemt de hoofdserver de rapporten weer aan
        self::call($base, 'hello', ['version' => RZMON_VERSION, 'url' => public_url(), 'status' => self::localStatus()], self::key(), 20);
        return true;
    }

    /**
     * 1.432.2: de publieke adressen van je netwerk bij elk contact overnemen, niet alleen met de kleine kopie: maakte de
     * Active geen kopieën, dan kende de Standby ze nooit en weigerde hij je agents na een overname
     * @param array<string, mixed> $m het antwoord van de Active
     */
    public static function takePub(array $m): void
    {
        if (self::role() !== 'reserve' || !isset($m['pub']) || !is_string($m['pub'])) {
            return;
        }
        $list = array_slice(array_values(array_filter(parse_list($m['pub']), static fn($e) => ReservePub::check($e) === null)), 0, ReservePub::MAX);
        $new = implode("\n", $list);
        if ($new !== (string) setting('standby_pub', '')) {
            save_setting('standby_pub', $new);
        }
    }

    /** @param array<string, mixed> $m het antwoord van de hoofdserver: na hoeveel minuten overnemen (1.393.0) */
    private static function takeTakeoverMin(array $m): void
    {
        $n = (int) ($m['takeover_min'] ?? 0);
        if ($n >= 1 && $n <= 30 && (string) $n !== (string) setting('reserve_takeover_min', '')) {
            save_setting('reserve_takeover_min', (string) $n);
        }
    }

    /** 1.432.1: de laatste fout in het contact met de Active, met de tijd erbij (leeg = wissen) */
    private static function setError(string $e): void
    {
        $e = mb_substr($e, 0, 300);
        save_setting('reserve_error', $e);
        save_setting('reserve_error_at', $e === '' ? '' : now());
    }

    /** 1.432.1: wat een HTTP-code van (de proxy vóór) de Active betekent */
    public static function httpWhy(int $code): string
    {
        return match ($code) {
            404 => t('De Active weigert (verkeerde code of sleutel, of ontkoppeld)'),
            502 => t('HTTP 502: de reverse proxy vóór de Active bereikt RzSense niet. Is de container van RzSense herstart of opnieuw gemaakt? Dan heeft hij soms een nieuw intern adres: herstart de proxy.'),
            503 => t('HTTP 503: de Active is even niet beschikbaar (bijwerken, onderhoud of te druk)'),
            504 => t('HTTP 504: de reverse proxy vóór de Active wachtte te lang op RzSense (de Active is overbelast of hangt)'),
            default => "HTTP $code",
        };
    }

    /**
     * 1.432.1: is de kleine kopie op de Standby te oud (meer dan een uur), en waarom? null = op tijd of nog geen kopie.
     * @return array{late: bool, why: string}|null
     */
    public static function snapWhy(?int $now = null): ?array
    {
        $now ??= time();
        $at = (int) setting('reserve_snap_at', '0');
        if ($at <= 0 || $now - $at < self::SNAP_LATE) {
            return null;
        }
        if (self::active()) {
            return ['late' => false, 'why' => t('De Standby doet nu het werk; nieuwe kopieën komen weer na het teruggeven.')];
        }
        $pv = (string) setting('reserve_primary_version', '');
        $err = (string) setting('reserve_error', '');
        $pSnap = (int) setting('reserve_primary_snap_at', '0');
        $why = match (true) {
            $pv !== '' && version_compare(RZMON_VERSION, $pv, '<') => t('De Standby heeft RzSense {r} en de Active {p}: zolang de Standby niet bijgewerkt is, haalt hij geen kopieën op.', ['r' => RZMON_VERSION, 'p' => $pv]),
            $err !== '' => t('Geen contact met de Active: {e}', ['e' => $err]),
            (string) setting('reserve_apply_error', '') !== '' => t('Terugzetten mislukt: {e}', ['e' => (string) setting('reserve_apply_error', '')]),
            is_array(json_decode((string) setting('reserve_dl', ''), true)) => t('De Standby is bezig met het ophalen van een kopie.'),
            $pSnap > 0 && $pSnap <= $at => t('De Active heeft sinds {t} geen nieuwe kleine kopie gemaakt: kijk op de Active bij de kaart Standby-RzSense.', ['t' => date('d-m-Y H:i', $pSnap)]),
            default => t('De Standby haalt de nieuwe kopie bij de volgende ronde op.'),
        };
        return ['late' => true, 'why' => $why];
    }

    private static function deactivate(string $base): void
    {
        $from = (string) setting('reserve_active_since', '');
        $to = now();
        $periods = json_decode((string) setting('reserve_periods', '[]'), true) ?: [];
        $periods[] = ['from' => $from, 'to' => $to, 'down' => (string) setting('reserve_active_down', ''), 'sent' => false];
        save_setting('reserve_periods', (string) json_encode(array_slice($periods, -20)));
        // De geschiedenis van deze periode staat alleen hier: geen volledige kopie terugzetten tot hij terug is (1.288.0)
        save_setting('reserve_hold_full', '1');
        save_setting('reserve_state', '');
        save_setting('reserve_active_since', '');
        save_setting('reserve_back_ok', '0');
        save_setting('reserve_back_since', '');
        save_setting('reserve_primary_down_since', '');
        self::setError('');
        // 1.381.2: de reserve is nu al weer passief, maar deze ene melding (het teruggeven zelf) moet nog weg
        I18n::forNotify(static fn() => Monitor::notifySystem('✅ ' . t('Active is terug'),
            t('{url} is weer bereikbaar. De Standby deed het werk van {from} tot {to} en is weer stand-by; de agents gaan vanzelf terug.',
                ['url' => $base, 'from' => $from !== '' ? date('d-m-Y H:i', (int) strtotime($from)) : '?', 'to' => date('d-m-Y H:i')]), STATUS_OK, 'system', true));
    }

    /**
     * Op de hoofdserver: het adres van de reserve voor een agent (in het versleutelde antwoord), of null (niets sturen).
     * @return array{url: string, pin: string}|null
     */
    public static function agentField(?string $agentVersion, string $agentIp = ''): ?array
    {
        if (!$agentVersion || version_compare($agentVersion, self::AGENT_MIN, '<') || self::role() === 'reserve') {
            return null;
        }
        $url = ReserveCert::agentUrl();   // 1.375.0: zonder proxy de nooddeur van de reserve (gedeeld certificaat)
        // 1.392.0: een agent buiten je lokale netwerk krijgt het externe adres van de reserve (als dat is ingesteld)
        if ($url !== '' && $agentIp !== '' && AgentPlace::reserveExternal() !== '' && AgentPlace::outsideIp($agentIp) === true) {
            $url = AgentPlace::reserveExternal();
        }
        if (self::role() !== 'primary' || self::key() === '' || $url === '' || !AgentCrypto::validUrl($url)) {
            return ['url' => '', 'pin' => ''];   // geen reserve (meer): de agent haalt het adres weg
        }
        $spec = AgentCrypto::urlSpec($url);
        return $spec === null ? null : ['url' => $url, 'pin' => $spec];
    }

    public static function dir(): string
    {
        return Backup::dir() . '/reserve';
    }

    // ------------------------------------------------------------------ sleutels en enveloppen

    private static function key(): string
    {
        $k = (string) setting('reserve_key', '');
        return preg_match('/^[0-9a-f]{64}$/', $k) ? (string) hex2bin($k) : '';
    }

    private static function sub(string $key, string $what): string
    {
        return hash_hmac('sha256', "rzsense-reserve-$what", $key, true);
    }

    /** Sleutel uit een koppelcode (alleen bij het koppelen) */
    public static function codeKey(string $code): string
    {
        return hash('sha256', 'rzsense-reserve-pair:' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? ''), true);
    }

    public static function seal(string $data, string $key): string
    {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $n . sodium_crypto_secretbox($data, $n, self::sub($key, 'box'));
    }

    public static function open(string $box, string $key): ?string
    {
        if (strlen($box) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES || strlen($key) !== 32) {
            return null;
        }
        $r = sodium_crypto_secretbox_open(substr($box, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($box, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::sub($key, 'box'));
        return $r === false ? null : $r;
    }

    public static function sign(string $key, string $op, int $ts, string $nonce, string $body): string
    {
        return hash_hmac('sha256', "rzsense-reserve\n$ts\n$nonce\n$op\n" . hash('sha256', $body), self::sub($key, 'mac'));
    }

    // ------------------------------------------------------------------ hoofdserver: koppelcode en verzoeken van de reserve

    /** Nieuwe koppelcode (de oude vervalt); alleen de hoofdserver */
    public static function newCode(): string
    {
        $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $c = '';
        for ($i = 0; $i < 20; $i++) {
            $c .= $alpha[random_int(0, 31)];
        }
        save_setting('reserve_pair_code', $c);
        save_setting('reserve_pair_until', (string) (time() + self::CODE_TTL));
        return implode('-', str_split($c, 5));
    }

    /**
     * Een verzoek van de reserve (api.php?action=agent_reserve&op=…). Geeft het versleutelde antwoord, of null (= 404).
     * @param array<string, string> $h kopregels (kleine letters)
     */
    public static function handle(string $op, string $body, array $h): ?string
    {
        $ts = (int) ($h['x-rz-reserve-ts'] ?? 0);
        $nonce = (string) ($h['x-rz-reserve-nonce'] ?? '');
        $sig = (string) ($h['x-rz-reserve-sig'] ?? '');
        if (abs(time() - $ts) > self::MAX_SKEW || !preg_match('/^[0-9a-f]{32}$/', $nonce) || !preg_match('/^[0-9a-f]{64}$/', $sig)) {
            return null;
        }
        if ($op === 'pair') {
            $code = (string) setting('reserve_pair_code', '');
            if ($code === '' || (int) setting('reserve_pair_until', '0') < time() || !hash_equals(self::sign(self::codeKey($code), 'pair', $ts, $nonce, $body), $sig)) {
                return null;
            }
            $in = json_decode($body, true);
            $key = random_bytes(32);
            save_setting('reserve_key', bin2hex($key));
            save_setting('reserve_role', 'primary');
            save_setting('reserve_pair_code', '');
            save_setting('reserve_pair_until', '0');
            save_setting('reserve_url', mb_substr((string) ($in['url'] ?? ''), 0, 300));
            save_setting('reserve_version', mb_substr((string) ($in['version'] ?? ''), 0, 20));
            save_setting('reserve_paired_at', now());
            save_setting('reserve_seen', now());
            save_setting('reserve_snap', '');
            save_setting('reserve_full', '');
            save_setting('reserve_full_first', '1');   // meteen een volledige kopie, daarna 's nachts
            save_setting('reserve_ip', client_ip());
            return self::seal((string) json_encode(['key' => bin2hex($key), 'url' => public_url(), 'version' => RZMON_VERSION]), self::codeKey($code));
        }
        $key = self::key();
        if (self::role() !== 'primary' || $key === '' || !hash_equals(self::sign($key, $op, $ts, $nonce, $body), $sig) || !self::nonceFresh($nonce)) {
            return null;
        }
        $in = json_decode($body, true);
        $in = is_array($in) ? $in : [];
        if ($op === 'hello') {
            save_setting('reserve_seen', now());
            ReserveBeat::log('in', true);   // 1.403.0
            if (!empty($in['beat'])) {   // 1.403.0: alleen de hartslag: kort antwoord, de rest gaat met het gewone contact
                return self::seal((string) json_encode(['version' => RZMON_VERSION, 'time' => time(), 'handover' => self::handedOver(),
                    'takeover_min' => (int) (self::takeoverAfter() / 60), 'pub' => (string) setting('standby_pub', '')]), $key);   // 1.432.2: pub
            }
            save_setting('reserve_version', mb_substr((string) ($in['version'] ?? ''), 0, 20));
            save_setting('reserve_url', mb_substr((string) ($in['url'] ?? ''), 0, 300));
            save_setting('reserve_status', mb_substr((string) json_encode($in['status'] ?? null), 0, 2000));
            save_setting('reserve_ip', client_ip());
            $cert = ReserveCert::onHello($in);   // 1.375.0: gedeeld certificaat
            return self::seal((string) json_encode(['version' => RZMON_VERSION, 'url' => public_url(), 'time' => time(),
                'snap' => self::fileInfo('snap'), 'full' => self::fileInfo('full'), 'pass' => (string) setting('backup_pass', ''),
                'handover' => self::handedOver(), 'follow' => self::followInfo(), 'takeover_min' => (int) (self::takeoverAfter() / 60),
                'pub' => (string) setting('standby_pub', '')]
                + ($cert !== null ? ['cert' => $cert] : [])), $key);   // 1.373.0; 1.385.0: follow; 1.393.0: takeover_min
        }
        if ($op === 'handover') {
            // 1.373.0: de reserve vraagt het werk over te nemen (on) of terug te geven (off)
            save_setting('reserve_handover', !empty($in['on']) ? now() : '');
            return self::seal((string) json_encode(['ok' => true, 'handover' => self::handedOver()]), $key);
        }
        if ($op === 'hist') {
            // 1.288.0: een deel van de geschiedenis van een overname (versleuteld: meta-regel, dan de gzip)
            $plain = self::open($body, $key);
            $nl = $plain === null ? false : strpos($plain, "\n");
            if ($nl === false) {
                return null;
            }
            $meta = json_decode(substr((string) $plain, 0, $nl), true);
            $res = is_array($meta) ? ReserveHistory::receive($meta, substr((string) $plain, $nl + 1)) : null;
            return $res === null ? null : self::seal((string) json_encode($res), $key);
        }
        if ($op === 'hist_done') {
            return self::seal((string) json_encode(ReserveHistory::done((string) ($in['pid'] ?? ''), (int) ($in['parts'] ?? 0))), $key);
        }
        if ($op === 'chunk') {
            $id = (string) ($in['id'] ?? '');
            $off = (int) ($in['off'] ?? -1);
            $f = self::dir() . '/' . $id;
            if (!preg_match('/^(snap|full)-\d{8}-\d{6}-[0-9a-f]{8}\.zip$/', $id) || $off < 0 || !is_file($f) || $off > (int) filesize($f)) {
                return self::seal('', $key);
            }
            $fh = fopen($f, 'rb');
            fseek($fh, $off);
            $data = (string) fread($fh, self::CHUNK);
            fclose($fh);
            return self::seal($data, $key);
        }
        return null;
    }

    /** Een nonce maar één keer (tegen herhalen van een verzoek) */
    private static function nonceFresh(string $nonce): bool
    {
        $seen = json_decode((string) setting('reserve_nonces', '[]'), true) ?: [];
        $now = time();
        $seen = array_filter($seen, static fn($t) => $t > $now - 2 * self::MAX_SKEW);
        if (isset($seen[$nonce])) {
            return false;
        }
        $seen[$nonce] = $now;
        save_setting('reserve_nonces', (string) json_encode(array_slice($seen, -500, null, true)));
        return true;
    }

    /** @return array{id: string, size: int, sha: string, at: int}|null de laatste kopie van deze soort */
    private static function fileInfo(string $kind): ?array
    {
        $i = json_decode((string) setting("reserve_$kind", ''), true);
        if (!is_array($i) || !is_file(self::dir() . '/' . ($i['id'] ?? ''))) {
            return null;
        }
        return ['id' => (string) $i['id'], 'size' => (int) $i['size'], 'sha' => (string) $i['sha'], 'at' => (int) $i['at']];
    }

    /**
     * Hoofdserver, elke minuut: de kleine kopie elke 15 minuten, de volledige één keer per nacht (standaard om 3 uur).
     * Alleen als er een reserve is die de laatste dag nog iets vroeg.
     */
    public static function primaryCron(): ?string
    {
        if (self::role() !== 'primary' || self::key() === '') {
            return null;
        }
        $hist = ReserveHistory::importStep();   // 1.288.0: geschiedenis van een overname rustig inlezen
        self::behindCheck();   // 1.370.0
        self::followCheck();   // 1.385.0
        $cert = ReserveCert::primaryCron();   // 1.375.0
        if ($cert !== null) {
            $hist = $hist !== null ? "$hist; $cert" : $cert;
        }
        if (strtotime((string) setting('reserve_seen', '')) < time() - 86400) {
            return $hist;
        }
        if (setting('reserve_build_error', '') !== '' && strtotime((string) setting('reserve_build_try', '')) > time() - 600) {
            return $hist;   // mislukt: pas na 10 minuten opnieuw
        }
        save_setting('reserve_build_try', now());
        $out = [];
        $snap = self::fileInfo('snap');
        if ($snap === null || $snap['at'] < time() - self::SNAP_MINUTES * 60 + 30) {
            $out[] = self::build('snap');
        }
        $full = self::fileInfo('full');
        $hour = (int) setting('reserve_full_hour', '3');
        if ($full === null ? (int) date('G') === $hour || (int) setting('reserve_full_first', '1') === 1 : $full['at'] < time() - 22 * 3600 && (int) date('G') === $hour) {
            save_setting('reserve_full_first', '0');   // na het koppelen meteen één volledige kopie, daarna 's nachts
            $out[] = self::build('full');
        }
        if ($hist !== null) {
            $out[] = $hist;
        }
        return $out ? implode('; ', $out) : null;
    }

    /**
     * 1.432.2: op de Active: waarom er (al een tijd) geen kleine kopie is, of null. Eerder stond er alleen "nog niet".
     * Een mislukte kopie staat al als fout op de kaart (reserve_build_error).
     */
    public static function copyWhy(?int $now = null): ?string
    {
        $now ??= time();
        if (self::role() !== 'primary' || self::key() === '' || setting('reserve_build_error', '') !== '') {
            return null;
        }
        $snap = self::fileInfo('snap');
        if ($snap !== null && $snap['at'] >= $now - 2 * self::SNAP_MINUTES * 60) {
            return null;
        }
        if ((strtotime((string) setting('reserve_seen', '')) ?: 0) < $now - 86400) {
            return t('De Standby is langer dan een dag niet langs geweest; de kopieën komen weer zodra hij contact maakt.');
        }
        $try = strtotime((string) setting('reserve_build_try', '')) ?: 0;
        if ($try > 0 && (strtotime((string) setting('reserve_build_busy', '')) ?: 0) > $now - 300) {
            return t('De kopie van {t} is nog bezig. Duurt dat lang, kijk dan bij Instellingen → Systeem → Prestaties en fouten.', ['t' => date('d-m-Y H:i', $try)]);
        }
        if ($try < $now - 1200) {
            return $try === 0
                ? t('De cron is nog niet aan de kopie toegekomen. Kijk bij Instellingen → Systeem → Prestaties en fouten → Duur van een ronde, of probeer "Nu een kleine kopie maken".')
                : t('De cron kwam sinds {t} niet meer aan de kopie toe. Kijk bij Instellingen → Systeem → Prestaties en fouten → Duur van een ronde, of probeer "Nu een kleine kopie maken".', ['t' => date('d-m-Y H:i', $try)]);
        }
        return null;
    }

    /** Een kopie maken voor de reserve; de vorige blijft nog even staan (de reserve kan er middenin zitten) */
    public static function build(string $kind): string
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return t('Standby: kan de map {d} niet maken', ['d' => $dir]);
        }
        $id = sprintf('%s-%s-%s.zip', $kind, date('Ymd-His'), bin2hex(random_bytes(4)));
        $skip = $kind === 'snap' ? array_merge(self::LOCAL_TABLES, self::SNAP_SKIP) : self::LOCAL_TABLES;
        $r = Backup::export("$dir/$id", $kind === 'full', $kind === 'snap', $skip);
        if (!$r['ok']) {
            save_setting('reserve_build_error', mb_substr((string) $r['error'], 0, 300));
            return t('Standby: kopie maken mislukt: {e}', ['e' => $r['error']]);
        }
        save_setting("reserve_$kind", (string) json_encode(['id' => $id, 'size' => $r['size'], 'sha' => hash_file('sha256', "$dir/$id"), 'at' => time()]));
        save_setting('reserve_build_error', '');
        // Opruimen: van elke soort de laatste twee
        foreach (['snap', 'full'] as $k) {
            // 1.381.3: de kopie die net gemaakt is blijft altijd (in dezelfde seconde bepaalde de willekeurige naam de volgorde)
            $files = array_values(array_filter(glob("$dir/$k-*.zip") ?: [], static fn($f) => basename($f) !== $id));
            rsort($files);
            foreach (array_slice($files, $k === $kind ? 1 : 2) as $old) {
                @unlink($old);
            }
        }
        return $kind === 'snap' ? t('Standby: kleine kopie klaar ({s})', ['s' => self::mb($r['size'])]) : t('Standby: volledige kopie klaar ({s})', ['s' => self::mb($r['size'])]);
    }

    public static function unpair(): void
    {
        foreach (['reserve_key', 'reserve_role', 'reserve_url', 'reserve_version', 'reserve_seen', 'reserve_snap', 'reserve_full', 'reserve_primary_url',
            'reserve_dl', 'reserve_error', 'reserve_error_at', 'reserve_primary_snap_at', 'reserve_build_busy', 'reserve_status', 'reserve_pair_code', 'reserve_state', 'reserve_active_since', 'reserve_notify', 'reserve_agent_url', 'reserve_behind', 'reserve_handover',
            'reserve_hist', 'reserve_hist_in', 'reserve_periods', 'reserve_hold_full', 'reserve_cert_names', 'reserve_cert_pin', 'reserve_cert_need', 'reserve_door',
            'reserve_cert_sent', 'reserve_cert_asked', 'reserve_cert_state'] as $k) {
            save_setting($k, '');
        }
        foreach (glob(self::dir() . '/*') ?: [] as $f) {
            if (is_file($f) && preg_match('/^((snap|full)-[\w-]+\.zip(\.part)?|(in|out)-[0-9a-f]{16}-\d{3}\.jsonl\.gz|shared-cert\.json)$/', basename($f))) {
                @unlink($f);
            }
        }
    }

    // ------------------------------------------------------------------ reserve: koppelen, contact en ophalen

    /**
     * Een verzoek aan de hoofdserver.
     * @param array<string, mixed> $data
     * @param string|null $raw 1.288.0: in plaats van $data deze (al versleutelde) inhoud
     * @return array{ok: bool, body: ?string, error: ?string, code: int}
     */
    private static function call(string $base, string $op, array $data, string $key, int $timeout = 30, ?string $raw = null): array
    {
        $body = $raw ?? (string) json_encode($data, JSON_UNESCAPED_SLASHES);
        $ts = time();
        $nonce = bin2hex(random_bytes(16));
        $url = rtrim($base, '/') . '/api.php?action=agent_reserve&op=' . rawurlencode($op);
        if (!preg_match('#^https?://[^\s/?\#]+(/[^\s?\#]*)?$#i', rtrim($base, '/'))) {
            return ['ok' => false, 'body' => null, 'error' => t('Ongeldig adres'), 'code' => 0];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: ' . ($raw !== null ? 'application/octet-stream' : 'application/json'), "X-Rz-Reserve-Ts: $ts", "X-Rz-Reserve-Nonce: $nonce",
                'X-Rz-Reserve-Sig: ' . self::sign($key, $op, $ts, $nonce, $body)],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => self::UA . '/' . RZMON_VERSION,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($res === false) {
            return ['ok' => false, 'body' => null, 'code' => 0, 'error' => $errno === CURLE_OPERATION_TIMEDOUT
                ? t('Active niet bereikbaar: geen antwoord binnen {s} seconden (overbelast, of de verbinding valt weg)', ['s' => $timeout])
                : t('Active niet bereikbaar') . ": $err"];
        }
        if ($code !== 200) {
            return ['ok' => false, 'body' => null, 'error' => self::httpWhy($code), 'code' => $code];
        }
        $plain = self::open((string) $res, $key);
        return $plain === null ? ['ok' => false, 'body' => null, 'error' => t('Antwoord van de Active klopt niet'), 'code' => $code]
            : ['ok' => true, 'body' => $plain, 'error' => null, 'code' => $code];
    }

    /** Op de reserve: koppelen met de hoofdserver. Geeft een foutmelding of null. */
    public static function pair(string $primaryUrl, string $code): ?string
    {
        $primaryUrl = rtrim(trim($primaryUrl), '/');
        if (!preg_match('#^https?://#i', $primaryUrl)) {
            return t('Vul het adres van de Active in, met https://');
        }
        if (strlen(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '') !== 20) {
            return t('De koppelcode heeft 20 tekens (bv. ABCDE-FGHJK-LMNPQ-RSTUV)');
        }
        if (self::role() === 'primary') {
            return t('Deze RzSense is zelf een Active met een Standby');
        }
        $ck = self::codeKey($code);
        $r = self::call($primaryUrl, 'pair', ['url' => public_url(), 'version' => RZMON_VERSION], $ck);
        if (!$r['ok']) {
            return $r['error'];
        }
        $j = json_decode((string) $r['body'], true);
        if (!is_array($j) || !preg_match('/^[0-9a-f]{64}$/', (string) ($j['key'] ?? ''))) {
            return t('Antwoord van de Active klopt niet');
        }
        save_setting('reserve_key', (string) $j['key']);
        save_setting('reserve_role', 'reserve');
        save_setting('reserve_primary_url', $primaryUrl);
        save_setting('reserve_primary_version', (string) ($j['version'] ?? ''));
        save_setting('reserve_paired_at', now());
        save_setting('reserve_snap_at', '0');
        save_setting('reserve_full_at', '0');
        save_setting('reserve_dl', '');
        self::setError('');
        return null;
    }

    /** Op de reserve, elke minuut: contact met de hoofdserver, en kopieën ophalen en terugzetten */
    /**
     * 1.403.0: de hartslag van een Standby in stand-by: elke minuut, met een eigen slot vóór de gewone ronde (die kan
     * minutenlang kopieën ophalen, en dan kwam het contact maar eens per 11 minuten). Kort: een time-out van 10 seconden.
     */
    public static function standbyBeat(): void
    {
        if (!self::standby()) {
            return;
        }
        $base = (string) setting('reserve_primary_url', '');
        $t0 = microtime(true);
        $r = self::call($base, 'hello', ['version' => RZMON_VERSION, 'url' => public_url(), 'status' => self::localStatus(), 'beat' => 1], self::key(), 10);
        ReserveBeat::log('out', $r['ok'], (int) round((microtime(true) - $t0) * 1000), $r['ok'] ? '' : (string) $r['error']);
        if (!$r['ok']) {
            $down = (string) setting('reserve_primary_down_since', '') ?: now();
            save_setting('reserve_primary_down_since', $down);
            self::setError((string) $r['error']);
            ReserveBeat::missed($base, $down, (string) $r['error']);
            return;
        }
        save_setting('reserve_primary_seen', now());
        save_setting('reserve_primary_down_since', '');
        $bm = json_decode((string) $r['body'], true);
        self::takeTakeoverMin(is_array($bm) ? $bm : []);
        self::takePub(is_array($bm) ? $bm : []);   // 1.432.2
        ReserveBeat::answered($base);
    }

    public static function reserveCron(): ?string
    {
        if (!self::standby()) {
            return null;
        }
        $key = self::key();
        $base = (string) setting('reserve_primary_url', '');
        $r = self::call($base, 'hello', ['version' => RZMON_VERSION, 'url' => public_url(), 'status' => self::localStatus(), 'cert' => ReserveCert::hello()], $key, 20);
        if (!$r['ok']) {
            self::setError((string) $r['error']);
            save_setting('reserve_primary_down_since', setting('reserve_primary_down_since', '') ?: now());
            return 'Reserve: ' . $r['error'];
        }
        $m = json_decode((string) $r['body'], true) ?: [];
        save_setting('reserve_primary_seen', now());
        save_setting('reserve_primary_down_since', '');
        self::takeTakeoverMin($m);
        self::takePub($m);   // 1.432.2
        if (!empty($m['handover']) && self::snapAt() > 0) {   // 1.373.0: de hoofdserver heeft het werk overgedragen
            self::activate(now());
            save_setting('reserve_notify', 'handover');
            return t('Standby: het werk overgenomen op verzoek van de Active');
        }
        save_setting('reserve_primary_version', (string) ($m['version'] ?? ''));
        save_setting('reserve_primary_snap_at', (string) (int) (is_array($m['snap'] ?? null) ? ($m['snap']['at'] ?? 0) : 0));   // 1.432.1
        save_setting('reserve_clock_skew', (string) ((int) ($m['time'] ?? time()) - time()));
        $follow = self::follow($m);   // 1.385.0: de versie van de hoofdserver volgen
        if (version_compare(RZMON_VERSION, (string) ($m['version'] ?? '0'), '<')) {
            self::setError($follow ?? t('De Standby heeft RzSense {r}, de Active {p}: werk de Standby eerst bij (nieuwe image)', ['r' => RZMON_VERSION, 'p' => $m['version'] ?? '?']));
            return null;
        }
        self::setError('');
        $certMsg = ReserveCert::onReply($m);   // 1.375.0: het certificaat van de hoofdserver
        // 1.288.0: eerst de geschiedenis van een overname terug, dan pas kopieën ophalen
        $hist = ReserveHistory::reserveStep(static fn(string $op, string $meta, string $data) => $op === 'hist'
            ? self::call($base, 'hist', [], $key, 120, self::seal($meta . "\n" . $data, $key))
            : self::call($base, $op, json_decode($meta, true) ?: [], $key, 30));
        $dl = self::download($m, $key, $base);
        $msgs = array_filter([$certMsg, $hist, $dl], static fn($x) => $x !== null);
        return $msgs ? implode('; ', $msgs) : null;
    }

    /** @return array<string, mixed> wat de reserve aan de hoofdserver laat zien */
    private static function localStatus(): array
    {
        $dl = json_decode((string) setting('reserve_dl', ''), true);
        return ['snap_at' => (int) setting('reserve_snap_at', '0'), 'full_at' => (int) setting('reserve_full_at', '0'),
            'dl' => is_array($dl) ? ['kind' => $dl['kind'] ?? '', 'off' => (int) ($dl['off'] ?? 0), 'size' => (int) ($dl['size'] ?? 0)] : null,
            'apply_error' => (string) setting('reserve_apply_error', ''), 'state' => self::active() ? 'active' : 'standby',
            'follow' => json_decode((string) setting('reserve_follow_state', ''), true) ?: null,   // 1.385.0
            'active_since' => (string) setting('reserve_active_since', ''), 'periods' => json_decode((string) setting('reserve_periods', '[]'), true) ?: []];
    }

    /** @param array<string, mixed> $m wat de hoofdserver heeft */
    private static function download(array $m, string $key, string $base): ?string
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return t('Standby: kan de map {d} niet maken', ['d' => $dir]);
        }
        $dl = json_decode((string) setting('reserve_dl', ''), true);
        if (!is_array($dl)) {
            // Wat is er nieuw? Eerst de volledige kopie, anders de kleine
            $pick = null;
            foreach (['full', 'snap'] as $k) {
                $i = $m[$k] ?? null;
                if ($k === 'full' && setting('reserve_hold_full', '') === '1') {
                    continue;   // 1.287.0: de geschiedenis van een overname staat nog alleen hier
                }
                if ($pick === null && is_array($i) && (int) $i['at'] > (int) setting("reserve_{$k}_at", '0')) {
                    $pick = ['kind' => $k, 'id' => (string) $i['id'], 'size' => (int) $i['size'], 'sha' => (string) $i['sha'], 'at' => (int) $i['at'], 'off' => 0];
                }
            }
            if ($pick === null) {
                return null;
            }
            $dl = $pick;
            @unlink("$dir/{$dl['kind']}.part");
        }
        $part = "$dir/{$dl['kind']}.part";
        for ($i = 0; $i < self::CHUNKS_PER_RUN && $dl['off'] < $dl['size']; $i++) {
            $r = self::call($base, 'chunk', ['id' => $dl['id'], 'off' => $dl['off']], $key, 120);
            if (!$r['ok'] || $r['body'] === '' || $r['body'] === null) {
                // Weg bij de hoofdserver (een nieuwere is er al): opnieuw beginnen bij de volgende ronde
                save_setting('reserve_dl', '');
                @unlink($part);
                return t('Standby: ophalen afgebroken ({e})', ['e' => $r['error'] ?? t('bestand weg')]);
            }
            if (file_put_contents($part, $r['body'], FILE_APPEND) === false) {
                save_setting('reserve_dl', '');
                @unlink($part);
                return t('Standby: schrijven mislukt (schijf vol?)');
            }
            $dl['off'] += strlen($r['body']);
            save_setting('reserve_dl', (string) json_encode($dl));
        }
        if ($dl['off'] < $dl['size']) {
            return null;   // de volgende minuut verder
        }
        save_setting('reserve_dl', '');
        if (!hash_equals((string) $dl['sha'], (string) hash_file('sha256', $part))) {
            @unlink($part);
            return t('Standby: kopie beschadigd onderweg, opnieuw');
        }
        $res = self::apply($part, (string) ($m['pass'] ?? ''));
        @unlink($part);
        if ($res !== null) {
            save_setting('reserve_apply_error', mb_substr($res, 0, 300));
            return t('Standby: terugzetten mislukt: {e}', ['e' => $res]);
        }
        save_setting('reserve_apply_error', '');
        save_setting("reserve_{$dl['kind']}_at", (string) $dl['at']);
        save_setting("reserve_{$dl['kind']}_applied", now());
        if ($dl['kind'] === 'full') {
            save_setting('reserve_snap_at', '0');   // daarna meteen weer de nieuwste kleine kopie
        }
        return $dl['kind'] === 'full' ? t('Standby: volledige kopie teruggezet') : t('Standby: kleine kopie teruggezet');
    }

    /** Een kopie van de hoofdserver terugzetten; eigen instellingen en tabellen blijven. Geeft een foutmelding of null. */
    public static function apply(string $zip, string $pass): ?string
    {
        $local = self::localPatterns();
        $like = implode(' OR ', array_fill(0, count($local), 'name LIKE ?'));
        $mine = q("SELECT name, value FROM settings WHERE $like", $local)->fetchAll();
        $ownDevices = self::ownDevices();   // 1.394.0: apparaten die op de reserve zelf zijn toegestaan
        // admin_url niet laten staan tijdens het terugzetten: zo lezen we hieronder het adres van de hoofdserver
        // (het eigen adres van de reserve zit in $mine en komt daarna terug)
        $r = Backup::restore($zip, $pass !== '' ? $pass : null, false, array_values(array_diff($local, ['admin\_url'])));
        if (!$r['ok']) {
            return (string) $r['error'];
        }
        // 1.389.2: het beheeradres van de hoofdserver onthouden. Staat op de reserve hetzelfde adres (bv. na het terugzetten
        // van een back-up van de hoofdserver), dan is dat een kopie: weghalen, met https verplicht en http-login weigeren,
        // anders stuurt de reserve je naar de hoofdserver en kun je de reserve zelf niet instellen.
        $theirs = (string) q("SELECT value FROM settings WHERE name = 'admin_url'")->fetchColumn();
        $theirsHost = $theirs !== '' ? Https::adminHost($theirs) : '';
        if ($theirsHost !== '') {
            foreach ($mine as $s) {
                if ($s['name'] === 'admin_url' && Https::adminHost((string) $s['value']) === $theirsHost) {
                    $mine = array_values(array_filter($mine, static fn(array $x): bool => !in_array($x['name'], ['admin_url', 'https_only', 'http_login_block'], true)));
                    break;
                }
            }
        }
        // Wat de hoofdserver in deze instellingen had (bv. zijn eigen adres), hoort hier niet
        q("DELETE FROM settings WHERE $like", $local);
        foreach ($mine as $s) {
            save_setting((string) $s['name'], (string) $s['value']);
        }
        save_setting('reserve_primary_admin', $theirs);
        unset($GLOBALS['rz_settings']);
        self::restoreOwnDevices($ownDevices);
        return null;
    }

    /**
     * 1.394.0: de apparaten die op de reserve zelf zijn toegestaan (Stealth houdt hun vingerafdrukken bij in
     * reserve_own_devices). Die blijven staan als de kopie van de hoofdserver de lijst toegestane apparaten vervangt.
     * @return list<array<string, mixed>>
     */
    private static function ownDevices(): array
    {
        $l = json_decode((string) setting('reserve_own_devices', '[]'), true);
        $l = is_array($l) ? array_values(array_filter($l, static fn($h) => is_string($h) && preg_match('/^[0-9a-f]{64}$/', $h))) : [];
        if (!$l) {
            return [];
        }
        try {
            return q('SELECT user_id, name, key_hash, created_at, created_ip, last_seen, last_ip, last_cc FROM trusted_devices WHERE key_hash IN ('
                . implode(',', array_fill(0, count($l), '?')) . ')', $l)->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private static function restoreOwnDevices(array $rows): void
    {
        foreach ($rows as $r) {
            try {
                q('INSERT IGNORE INTO trusted_devices (user_id, name, key_hash, created_at, created_ip, last_seen, last_ip, last_cc) SELECT ?, ?, ?, ?, ?, ?, ?, ? FROM users WHERE id = ?',
                    [$r['user_id'], $r['name'], $r['key_hash'], $r['created_at'], $r['created_ip'], $r['last_seen'], $r['last_ip'], $r['last_cc'], $r['user_id']]);
            } catch (Throwable) {
                // gebruiker bestaat niet meer op de hoofdserver: dan vervalt dit apparaat ook
            }
        }
    }

    // ------------------------------------------------------------------ voor het scherm

    /**
     * 1.370.0: kort, voor de chip in de bovenbalk en het blokje op het dashboard, op beide nodes. null zonder gekoppelde
     * reserve. level: ok (alles bij), warn (even geen contact of een andere versie), bad (een uur geen kopie), active (de
     * reserve doet het werk).
     * @return array<string, mixed>|null
     */
    public static function summary(): ?array
    {
        $role = self::role();
        if ($role === '' || self::key() === '') {
            return null;
        }
        if ($role === 'primary') {
            $st = json_decode((string) setting('reserve_status', ''), true);
            $st = is_array($st) ? $st : [];
            $seen = (int) strtotime((string) setting('reserve_seen', ''));
            $snap = (int) ($st['snap_at'] ?? 0);
            $full = (int) ($st['full_at'] ?? 0);
            $other = (string) setting('reserve_url', '');
            $otherV = (string) setting('reserve_version', '');
            $active = ($st['state'] ?? '') === 'active' ? 'reserve' : 'primary';
        } else {
            $seen = (int) strtotime((string) setting('reserve_primary_seen', ''));
            $snap = (int) setting('reserve_snap_at', '0');
            $full = (int) setting('reserve_full_at', '0');
            $other = (string) setting('reserve_primary_url', '');
            $otherV = (string) setting('reserve_primary_version', '');
            $active = self::active() ? 'reserve' : 'primary';
        }
        $paired = (int) strtotime((string) setting('reserve_paired_at', ''));
        $why = [];
        $level = 'ok';
        if ($active === 'reserve') {
            $level = 'active';
            $why[] = t('de Standby doet het werk sinds {t}', ['t' => date('d-m H:i', (int) strtotime((string) setting($role === 'reserve' ? 'reserve_active_since' : 'reserve_seen', '')))]);
        } else {
            $copyAge = $snap > 0 ? time() - $snap : null;
            if (($copyAge === null && $paired > 0 && $paired < time() - 3600) || ($copyAge !== null && $copyAge > 3600)) {
                $level = 'bad';
                $why[] = $snap > 0 ? t('geen kopie sinds {t}', ['t' => date('d-m H:i', $snap)]) : t('nog geen kopie');
            }
            // 1.403.0: de Standby meldt zich elke minuut. Op de Standby: na WARN_AFTER minuten zonder antwoord al "let op".
            $down = $role === 'reserve' ? (int) strtotime((string) setting('reserve_primary_down_since', '')) : 0;
            if ($down > 0 && $down <= time() - ReserveBeat::WARN_AFTER * 60) {
                $level = $level === 'bad' ? 'bad' : 'warn';
                $why[] = t('Active reageert niet sinds {t}', ['t' => date('H:i', $down)]);
            } elseif ($seen < time() - ($role === 'primary' ? 300 : 600)) {
                $level = $level === 'bad' ? 'bad' : 'warn';
                $why[] = $role === 'primary' ? t('geen contact met de Standby sinds {t}', ['t' => $seen > 0 ? date('d-m H:i', $seen) : '?'])
                    : t('geen contact met de Active sinds {t}', ['t' => $seen > 0 ? date('d-m H:i', $seen) : '?']);
            }
            if ($otherV !== '' && $otherV !== RZMON_VERSION) {
                // 1.385.0: de reserve volgt de hoofdserver (nog binnen de wachttijd, of de update loopt): geen waarschuwing
                $fl = self::followText();
                if ($fl !== null && $fl['ok']) {
                    $why[] = $fl['text'];
                } else {
                    $level = $level === 'bad' ? 'bad' : 'warn';
                    // 1.410.0: zeg welke kant achterloopt (de Standby kan ook al nieuwer zijn dan de Active)
                    $why[] = $role === 'primary' && version_compare($otherV, RZMON_VERSION, '>')
                        ? t('de Standby draait al {b}, de Active nog {a}: werk de Active bij', ['a' => RZMON_VERSION, 'b' => $otherV])
                        : ($fl['text'] ?? t('andere versie ({a} en {b})', ['a' => RZMON_VERSION, 'b' => $otherV]));
                }
            }
        }
        $ts = static fn(int $t) => $t > 0 ? date('Y-m-d H:i:s', $t) : '';
        return ['role' => $role, 'active' => $active, 'level' => $level, 'why' => $why, 'other_url' => $other, 'other_seen' => $ts($seen),
            'other_version' => $otherV, 'version' => RZMON_VERSION, 'snap_at' => $ts($snap), 'full_at' => $ts($full),
            'agents' => self::agentCount(), 'after' => self::agentAfter(), 'handover' => self::handedOver(),
            'peer_active' => self::peerActive()];   // 1.393.0: de reserve doet nu het werk
    }

    // ------------------------------------------------------------------ 1.385.0: de reserve volgt de versie van de hoofdserver

    /** Wachttijden die je kunt kiezen (minuten): meteen, 30 minuten, 2 uur, 1 dag */
    public const FOLLOW_MINUTES = [0, 30, 120, 1440];

    /** Volgt de reserve de hoofdserver (instelling op de hoofdserver)? */
    public static function followOn(): bool
    {
        return setting('reserve_follow', '1') !== '0';   // leeg = de standaard (aan)
    }

    /** Na hoeveel minuten dat de hoofdserver goed draait op een nieuwe versie (standaard 30) */
    public static function followMinutes(): int
    {
        $v = (string) setting('reserve_follow_min', '30');
        $m = (int) $v;
        return $v !== '' && in_array($m, self::FOLLOW_MINUTES, true) ? $m : 30;   // leeg of onbekend = de standaard (30)
    }

    /** Sinds wanneer draait deze server op deze versie (de eerste keer dat hij hem ziet) */
    public static function versionSince(): int
    {
        if (setting('reserve_ver_seen', '') !== RZMON_VERSION) {
            save_setting('reserve_ver_seen', RZMON_VERSION);
            save_setting('reserve_ver_since', (string) time());
        }
        return (int) setting('reserve_ver_since', (string) time());
    }

    /**
     * Op de hoofdserver, in het antwoord op hello: volgen aan of uit, de wachttijd en sinds wanneer deze versie draait
     * @return array{on: bool, min: int, since: int}
     */
    private static function followInfo(): array
    {
        return ['on' => self::followOn(), 'min' => self::followMinutes(), 'since' => self::versionSince()];
    }

    /**
     * Op de reserve: draait de hoofdserver een andere versie (nieuwer, of terug naar een oudere), dan na de wachttijd
     * dezelfde versie aanvragen. Hoe dat gaat, regelt Updater: een installatie met git via de hulpdienst, een container via
     * de agent op die machine (update.agent), anders blijft het bij de commando's. Eén aanvraag per versie per uur.
     * @param array<string, mixed> $m het antwoord van de hoofdserver
     * @return string|null een regel voor de kaart Reserve-RzSense, of null als er niets te volgen is
     */
    public static function follow(array $m): ?string
    {
        $pv = (string) ($m['version'] ?? '');
        $f = is_array($m['follow'] ?? null) ? $m['follow'] : null;
        if (!preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $pv) || $pv === RZMON_VERSION || $f === null || empty($f['on'])) {
            if (setting('reserve_follow_state', '') !== '') {
                save_setting('reserve_follow_state', '');
            }
            return null;
        }
        $at = (int) ($f['since'] ?? 0) + max(0, min(1440, (int) ($f['min'] ?? 30))) * 60;
        $prev = json_decode((string) setting('reserve_follow_state', ''), true);
        $prev = is_array($prev) && ($prev['to'] ?? '') === $pv ? $prev : null;
        $save = static function (array $st): string {
            save_setting('reserve_follow_state', (string) json_encode($st, JSON_UNESCAPED_UNICODE));
            return (string) $st['msg'];
        };
        if (time() < $at) {
            return $save(['state' => 'wait', 'to' => $pv, 'from' => RZMON_VERSION, 'at' => $at,
                'msg' => t('De Active draait {p}. Als die {m} minuten goed draait, werkt de Standby zich bij naar dezelfde versie (om {t}).',
                    ['p' => $pv, 'm' => (int) ($f['min'] ?? 30), 't' => date('H:i', $at)])]);
        }
        if ($prev !== null && ($prev['state'] ?? '') === 'asked' && (int) ($prev['asked'] ?? 0) > time() - 3600) {
            return (string) $prev['msg'];   // aangevraagd; de update loopt of komt eraan
        }
        if (Updater::running()) {
            return $prev !== null ? (string) $prev['msg'] : null;
        }
        $res = Updater::request(true, t('Standby (volgt de Active)'), $pv);
        if ($res === true) {
            return $save(['state' => 'asked', 'to' => $pv, 'from' => RZMON_VERSION, 'asked' => time(), 'at' => $at,
                'msg' => t('De Standby wordt bijgewerkt naar {p}, dezelfde versie als de Active.', ['p' => $pv])]);
        }
        $cmd = rz_container() ? ' ' . t('Of op de server van de Standby: {c}', ['c' => Updater::containerCommands($pv)['podman']]) : '';
        return $save(['state' => 'error', 'to' => $pv, 'from' => RZMON_VERSION, 'at' => $at, 'asked' => time(),
            'msg' => t('De Standby kan zich niet zelf bijwerken naar {p}: {e}.', ['p' => $pv, 'e' => rtrim($res, '.')]) . $cmd]);
    }

    /**
     * Op de hoofdserver of de reserve: de stand van het volgen als zin, en of dat in orde is (wachten of bezig)
     * @return array{ok: bool, text: string}|null
     */
    public static function followText(): ?array
    {
        if (self::role() === 'primary') {
            $st = json_decode((string) setting('reserve_status', ''), true);
            $f = is_array($st) && is_array($st['follow'] ?? null) ? $st['follow'] : null;
        } else {
            $f = json_decode((string) setting('reserve_follow_state', ''), true);
        }
        if (!is_array($f) || !isset($f['msg'])) {
            return null;
        }
        $late = ($f['state'] ?? '') === 'asked' && (int) ($f['asked'] ?? 0) < time() - 3600;
        return ['ok' => in_array($f['state'] ?? '', ['wait', 'asked'], true) && !$late, 'text' => (string) $f['msg']];
    }

    /**
     * Voor de kaart Bijwerken en Reserve-RzSense op de hoofdserver: de schakelaar, de wachttijd en de stand (null als er geen
     * reserve gekoppeld is of dit de reserve is)
     * @return array{on: bool, min: int, choices: list<int>, reserve_version: string, text: ?string, ok: bool}|null
     */
    public static function followState(): ?array
    {
        if (self::role() !== 'primary' || self::key() === '') {
            return null;
        }
        $fl = self::followText();
        $rv = (string) setting('reserve_version', '');
        return ['on' => self::followOn(), 'min' => self::followMinutes(), 'choices' => self::FOLLOW_MINUTES, 'reserve_version' => $rv,
            'text' => $rv !== '' && $rv !== RZMON_VERSION ? ($fl['text'] ?? null) : null, 'ok' => $rv === RZMON_VERSION || ($fl['ok'] ?? false)];
    }

    /** Op de hoofdserver: melden als de reserve een uur na de wachttijd nog niet bijgewerkt is (één keer per versie) */
    private static function followCheck(): void
    {
        $rv = (string) setting('reserve_version', '');
        // 1.410.0: alleen als de Standby ouder is; is hij nieuwer (eerst daar bijgewerkt), dan is er niets in te halen
        if (!self::followOn() || $rv === '' || version_compare($rv, RZMON_VERSION, '>=')) {
            return;
        }
        $due = self::versionSince() + self::followMinutes() * 60 + 3600;
        if (time() < $due || setting('reserve_follow_warned', '') === RZMON_VERSION) {
            return;
        }
        save_setting('reserve_follow_warned', RZMON_VERSION);
        $fl = self::followText();
        I18n::forNotify(static fn() => Monitor::notifySystem('⚠️ ' . t('Standby-RzSense is niet bijgewerkt'),
            t('De Active draait {p}, de Standby nog {r}. {why} Kijk bij Instellingen → Systeem → Standby-RzSense.',
                ['p' => RZMON_VERSION, 'r' => setting('reserve_version', '?'), 'why' => $fl['text'] ?? '']), STATUS_WARN, 'system'));
    }

    /** 1.370.0: na hoeveel mislukte rapporten een agent de reserve probeert (1-10, standaard 3) */
    public static function agentAfter(): int
    {
        return max(1, min(10, (int) setting('reserve_agent_after', '3')));
    }

    /** 1.370.0: op de hoofdserver: melden als de reserve een uur geen kopie kreeg, en als hij weer bijloopt */
    private static function behindCheck(): void
    {
        $s = self::summary();
        $bad = $s !== null && $s['active'] === 'primary' && $s['level'] === 'bad';
        $was = (string) setting('reserve_behind', '') !== '';
        if ($bad && !$was) {
            save_setting('reserve_behind', now());
            I18n::forNotify(static fn() => Monitor::notifySystem('⚠️ ' . t('Standby-RzSense loopt achter'),
                t('De Standby {url} heeft geen recente kopie: {why}. Valt de Active nu weg, dan werkt de Standby met oude gegevens. Kijk bij Instellingen → Systeem → Standby-RzSense.',
                    ['url' => (string) $s['other_url'], 'why' => implode('; ', (array) $s['why'])]), STATUS_WARN, 'system'));
        } elseif (!$bad && $was) {
            save_setting('reserve_behind', '');
            I18n::forNotify(static fn() => Monitor::notifySystem('✅ ' . t('Standby-RzSense loopt weer bij'),
                t('De Standby {url} heeft weer een recente kopie.', ['url' => (string) setting('reserve_url', '')]), STATUS_OK, 'system'));
        }
    }

    /** @return array<string, mixed> */
    public static function overview(): array
    {
        $role = self::role();
        $o = ['role' => $role, 'paired' => self::key() !== '', 'version' => RZMON_VERSION, 'url' => public_url(), 'chunk_mb' => self::CHUNK >> 20];
        if (self::key() !== '' && in_array($role, ['primary', 'reserve'], true)) {
            $o['beat'] = ReserveBeat::view($role);   // 1.403.0: de hartslag
        }
        $ts = static fn($t) => (int) $t > 0 ? date('Y-m-d H:i:s', (int) $t) : '';   // tijden in de tijd van de server, zoals overal
        if ($role === 'primary') {
            $st = json_decode((string) setting('reserve_status', ''), true);
            $o += ['reserve_url' => (string) setting('reserve_url', ''), 'reserve_version' => (string) setting('reserve_version', ''),
                'seen' => (string) setting('reserve_seen', ''), 'paired_at' => (string) setting('reserve_paired_at', ''),
                'snap' => self::fileInfo('snap'), 'full' => self::fileInfo('full'), 'build_error' => (string) setting('reserve_build_error', ''), 'copy_why' => self::copyWhy(),
                'status' => is_array($st) ? ['snap_at' => $ts($st['snap_at'] ?? 0), 'full_at' => $ts($st['full_at'] ?? 0), 'dl' => $st['dl'] ?? null,
                    'apply_error' => (string) ($st['apply_error'] ?? ''), 'state' => (string) ($st['state'] ?? 'standby'),
                    'active_since' => (string) ($st['active_since'] ?? ''), 'periods' => (array) ($st['periods'] ?? [])] : null,
                'full_hour' => (int) setting('reserve_full_hour', '3'), 'agent_url' => (string) setting('reserve_agent_url', ''), 'agent_url_ext' => AgentPlace::reserveExternal(), 'after' => self::agentAfter(),
                'handover' => (string) setting('reserve_handover', ''), 'takeover_min' => (int) (self::takeoverAfter() / 60),   // 1.393.0
                'agents' => self::agentCount(), 'hist_in' => array_values(ReserveHistory::inbox()),
                // 1.371.0: wie mag op de reserve inloggen (beheerders met het vinkje)
                'logins' => (int) q("SELECT COUNT(*) FROM users WHERE reserve_login = 1 AND role = 'admin'")->fetchColumn(),
                'logins_all' => (int) q('SELECT COUNT(*) FROM users WHERE reserve_login = 1')->fetchColumn(), 'cert' => ReserveCert::primaryInfo(),
                'follow' => self::followState(),   // 1.385.0
                'pub' => ReservePub::view(), 'pub_suggest' => ReservePub::suggest()];   // 1.431.0
            foreach (['snap', 'full'] as $k) {
                if ($o[$k] !== null) {
                    $o[$k]['at'] = $ts($o[$k]['at']);
                }
            }
        } elseif ($role === 'reserve') {
            $dl = json_decode((string) setting('reserve_dl', ''), true);
            $o += ['primary_url' => (string) setting('reserve_primary_url', ''), 'primary_version' => (string) setting('reserve_primary_version', ''),
                'primary_seen' => (string) setting('reserve_primary_seen', ''), 'down_since' => (string) setting('reserve_primary_down_since', ''),
                'paired_at' => (string) setting('reserve_paired_at', ''), 'error' => (string) setting('reserve_error', ''),
                'error_at' => (string) setting('reserve_error_at', ''), 'snap_why' => self::snapWhy(),   // 1.432.1
                'apply_error' => (string) setting('reserve_apply_error', ''),
                'snap_at' => $ts(setting('reserve_snap_at', '0')), 'full_at' => $ts(setting('reserve_full_at', '0')),
                'snap_applied' => (string) setting('reserve_snap_applied', ''), 'full_applied' => (string) setting('reserve_full_applied', ''),
                'dl' => is_array($dl) ? ['kind' => $dl['kind'], 'off' => (int) $dl['off'], 'size' => (int) $dl['size']] : null,
                'state' => self::active() ? 'active' : 'standby', 'active_since' => (string) setting('reserve_active_since', ''),
                'periods' => json_decode((string) setting('reserve_periods', '[]'), true) ?: [], 'hold_full' => setting('reserve_hold_full', '') === '1',
                'hist' => self::histOut(), 'own_notify' => setting('reserve_own_notify', '0') === '1', 'local_logins' => ReserveGuard::localLogins(),
                'cert' => ReserveCert::reserveInfo(), 'follow' => self::followText(), 'update_how' => Updater::how(),   // 1.375.0; 1.385.0
                'pub' => ReservePub::view(), 'proxies' => count(parse_list((string) setting('trusted_proxies', '')))];   // 1.431.0
        } else {
            $until = (int) setting('reserve_pair_until', '0');
            $o['code_until'] = $until > time() && setting('reserve_pair_code', '') !== '' ? date('c', $until) : null;
        }
        return $o;
    }

    /** @return array{parts: int, next: int, rows: int}|null de geschiedenis die de reserve nu terugstuurt */
    private static function histOut(): ?array
    {
        $st = json_decode((string) setting('reserve_hist', ''), true);
        return is_array($st) ? ['parts' => count($st['parts'] ?? []), 'next' => (int) ($st['next'] ?? 0), 'rows' => (int) ($st['rows'] ?? 0)] : null;
    }

    /** @return array{ready: int, old: int} agents die het adres van de reserve kennen (1.111.0+) en oudere */
    private static function agentCount(): array
    {
        $ready = $old = 0;
        foreach (q("SELECT agent_version, os FROM hosts WHERE mode = 'agent' AND agent_version IS NOT NULL AND agent_version <> ''")->fetchAll() as $h) {
            AgentCrypto::reserveCapable((string) $h['agent_version'], $h['os'] !== null ? (string) $h['os'] : null) ? $ready++ : $old++;   // 1.432.2: per soort agent
        }
        return ['ready' => $ready, 'old' => $old];
    }

    /** Hoofdserver: het adres waarop agents de reserve bereiken (leeg = wat de reserve zelf meldt) */
    /** 1.372.0: na hoeveel mislukte rapporten een agent de reserve probeert (1-10) */
    public static function setAgentAfter(int $n): ?string
    {
        if ($n < 1 || $n > 10) {
            return t('Kies een aantal van 1 tot 10');
        }
        save_setting('reserve_agent_after', (string) $n);
        return null;
    }

    public static function setAgentUrl(string $url, ?string $ext = null): ?string
    {
        $url = rtrim(trim($url), '/');
        if ($url !== '' && !AgentCrypto::validUrl($url)) {
            return t('Ongeldig adres');
        }
        if ($ext !== null) {   // 1.392.0: het externe adres van de reserve, voor agents buiten je lokale netwerk
            $ext = rtrim(trim($ext), '/');
            if ($ext !== '' && !AgentCrypto::validUrl($ext)) {
                return t('Ongeldig extern adres');
            }
            if ($ext !== '' && AgentCrypto::urlTrust($ext, true)['kind'] === 'other') {
                return t('Op {url} staat een onbekend certificaat (niet van RzSense en niet vertrouwd); de agents zouden het weigeren', ['url' => $ext]);
            }
            save_setting('reserve_agent_url_ext', $ext);
        }
        save_setting('reserve_agent_url', $url);
        return null;
    }

    private static function mb(int $b): string
    {
        return $b >= 1 << 30 ? round($b / (1 << 30), 1) . ' GB' : ($b >= 1 << 20 ? (int) round($b / (1 << 20)) . ' MB' : max(1, (int) round($b / 1024)) . ' KB');
    }
}
