<?php
declare(strict_types=1);

/**
 * 1.411.0: wie of wat veroorzaakt een CPU-, RAM- of diskmelding?
 * - CPU en RAM: de agent stuurt bij elk rapport de grootste gebruikers mee ("top": per programmanaam de CPU over dezelfde
 *   2 seconden als de CPU-meting, het geheugen, een voorbeeld-PID, de systemd-dienst of container, de gebruiker en het begin
 *   van de opdrachtregel), en op een server met ZFS hoeveel geheugen de ZFS-cache (ARC) vasthoudt.
 * - Disk: zit een disk op of boven de drempel van zijn check, dan zoekt de agent wat hem vult ("diskscan": de 5 grootste
 *   bestanden, de mappen met de meeste ruimte, de verdeling direct onder de mount en wat het meest groeide).
 * In de melding: de grootste boosdoener op de eerste regel (die komt ook in gebundelde meldingen), daaronder de top 5 en
 * advies. Alleen namen, groottes en de opdrachtregel (met geheimen weggelakt); nooit de inhoud van bestanden.
 */
final class Cause
{
    /** Ouder dan dit (seconden): niet meer gebruiken, het zegt niets meer over nu */
    private const MAX_AGE = 600;
    /** Een zoektocht naar wat de disk vult: na zoveel uur te oud om te noemen */
    private const SCAN_MAX_AGE = 12 * 3600;
    /** Ruimte voor de onderste regels van een melding (de kolom heeft 1000 tekens; de eerste regel en het voorvoegsel ook) */
    private const DETAIL_MAX = 700;

    /** Zo lang (seconden) blijft een verzoek "zoek nu wat de disk vult" staan (Nu zoeken, of de disk groeit hard) */
    public const REQ_WAIT = 1800;
    /** Een mount: Linux (/, /data) of Windows (C:, D:\Data) */
    public const MOUNT_RE = '#^(/|[A-Za-z]:)[^\t\r\n]{0,200}$#';

    /**
     * Regels voor de agent: per disk-check "0 <tab> diskscan <tab> drempel <tab> mount [<tab> verzoek]" (de laagste
     * drempel per mount). Staat er een verzoek open (1.412.0: Nu zoeken, of de disk groeit hard), dan drempel 0 en het
     * tijdstip van het verzoek: de agent zoekt dan meteen, ook onder de drempel. Draait RzSense zelf op deze server
     * (dezelfde machine-id), dan ook de disk-checks van de server "RzSense" (lokaal).
     * @return list<string>
     */
    public static function diskScanLines(int $hostId): array
    {
        $hosts = [$hostId];
        if (self::isOwnMachine($hostId)) {
            foreach (q("SELECT id FROM hosts WHERE mode = 'local' AND enabled = 1") as $h) {
                $hosts[] = (int) $h['id'];
            }
        }
        $in = implode(',', array_map('intval', $hosts));
        $per = [];
        foreach (q("SELECT target, warn_threshold, crit_threshold FROM checks WHERE host_id IN ($in) AND type = 'disk' AND enabled = 1") as $c) {
            $path = (string) ($c['target'] ?: '/');
            $pct = $c['warn_threshold'] ?? $c['crit_threshold'];
            if ($pct === null || !preg_match(self::MOUNT_RE, $path)) {
                continue;
            }
            $pct = max(1, min(100, (int) floor((float) $pct)));
            $per[$path] = min($per[$path] ?? 100, $pct);
        }
        $out = [];
        foreach ($per as $path => $pct) {
            $req = self::scanRequested($hostId, $path);
            $out[] = implode("\t", $req ? [0, 'diskscan', 0, $path, $req] : [0, 'diskscan', $pct, $path]);
        }
        return $out;
    }

    /** "Zoek nu wat de disk vult" (Nu zoeken, of de disk groeit hard): bij de volgende ronde, ook onder de drempel */
    public static function requestScan(int $hostId, string $mount): int
    {
        $at = time();
        AgentData::put($hostId, 'dscan_req:' . mb_substr($mount, 0, 170), ['at' => $at]);
        return $at;
    }

    /** Het tijdstip van een openstaand verzoek, of 0 (afgehandeld of verlopen) */
    public static function scanRequested(int $hostId, string $mount): int
    {
        $r = AgentData::get($hostId, 'dscan_req:' . mb_substr($mount, 0, 170));
        $at = (int) ($r['at'] ?? 0);
        if ($at <= 0 || $at < time() - self::REQ_WAIT) {
            return 0;
        }
        $d = AgentData::get($hostId, 'dscan:' . $mount);
        return $d !== null && (int) ($d['at'] ?? 0) >= $at ? 0 : $at;
    }

    /** De machine-id van de server waar RzSense op draait, gehasht zoals de agent (of '' als die er niet is) */
    public static function ownMid(): string
    {
        static $mid = null;
        if ($mid === null) {
            $raw = (string) @file_get_contents('/etc/machine-id', false, null, 0, 64);
            $hex = (string) preg_replace('/[^0-9a-f]/', '', $raw);
            $mid = $hex === '' ? '' : substr(hash('sha256', $hex), 0, 32);
        }
        return $mid;
    }

    /** Draait deze agent op dezelfde machine als RzSense? */
    public static function isOwnMachine(int $hostId): bool
    {
        $own = self::ownMid();
        return $own !== '' && AgentData::raw($hostId, 'mid') === $own;
    }

    /**
     * Waar de oorzaak vandaan komt: een server met de agent zelf; de server "RzSense" (lokaal) via de agent op dezelfde
     * machine (machine-id). Zonder agent: null.
     * @param array<string, mixed> $host
     * @return array<string, mixed>|null
     */
    public static function agentHostFor(array $host): ?array
    {
        if (($host['mode'] ?? '') === 'agent' && !empty($host['id'])) {
            return $host;
        }
        if (($host['mode'] ?? '') !== 'local' || self::ownMid() === '') {
            return null;
        }
        static $cache = [];
        if (!array_key_exists('own', $cache)) {
            $id = q("SELECT d.host_id FROM agent_data d JOIN hosts h ON h.id = d.host_id WHERE d.metric = 'mid' AND d.value = ? AND h.mode = 'agent' AND h.enabled = 1
                     ORDER BY h.agent_seen DESC LIMIT 1", [self::ownMid()])->fetchColumn();
            $cache['own'] = $id === false ? null : (q('SELECT * FROM hosts WHERE id = ?', [(int) $id])->fetch() ?: null);
        }
        return $cache['own'];
    }

    /**
     * Opslaan wat de agent meestuurde (top, zfs_arc, diskscan)
     * @param array<string, mixed> $in
     */
    public static function store(int $hostId, array $in): void
    {
        if (isset($in['top']) && is_array($in['top'])) {
            $rows = [];
            foreach (array_slice($in['top'], 0, 12) as $p) {
                if (!is_array($p) || !isset($p['n'])) {
                    continue;
                }
                $rows[] = [
                    'n' => self::clean($p['n'], 40), 'k' => max(1, (int) ($p['k'] ?? 1)), 'pid' => max(0, (int) ($p['pid'] ?? 0)),
                    'cpu' => max(0.0, round((float) ($p['cpu'] ?? 0), 1)), 'rss' => max(0, (int) ($p['rss'] ?? 0)),
                    'user' => self::clean($p['user'] ?? '', 32), 'unit' => self::clean($p['unit'] ?? '', 120), 'ctr' => self::clean($p['ctr'] ?? '', 80),
                    'args' => self::redact(self::clean($p['args'] ?? '', 160)),
                ];
            }
            $arc = isset($in['zfs_arc']) && is_numeric($in['zfs_arc']) ? max(0, (int) $in['zfs_arc']) : null;
            AgentData::put($hostId, 'top', ['at' => time(), 'procs' => $rows, 'arc' => $arc]);
        }
        foreach (array_slice(is_array($in['diskscan'] ?? null) ? $in['diskscan'] : [], 0, 20) as $d) {
            if (!is_array($d) || !is_string($d['mount'] ?? null) || !preg_match(self::MOUNT_RE, $d['mount'])) {
                continue;
            }
            $list = static fn($l, int $n): array => array_values(array_map(static fn($x) => [max(0, (int) $x[0]), self::clean($x[1], 300)],
                array_filter(array_slice(is_array($l) ? $l : [], 0, $n), static fn($x) => is_array($x) && isset($x[0], $x[1]) && is_numeric($x[0]))));
            AgentData::put($hostId, 'dscan:' . mb_substr($d['mount'], 0, 180), [
                'at' => (int) ($d['at'] ?? time()), 'secs' => (int) ($d['secs'] ?? 0), 'partial' => !empty($d['partial']),
                'used' => (int) ($d['used'] ?? 0), 'n' => (int) ($d['n'] ?? 0), 'sum' => (int) ($d['sum'] ?? 0),
                'since' => is_numeric($d['since'] ?? null) ? (int) $d['since'] : null,
                'files' => $list($d['files'] ?? [], 5), 'dirs' => $list($d['dirs'] ?? [], 5), 'top' => $list($d['top'] ?? [], 8), 'grow' => $list($d['grow'] ?? [], 3),
            ]);
        }
    }

    /**
     * De oorzaak achter een melding plakken: kort achter de eerste regel, de rest eronder
     * @param array{0: string, 1: list<string>} $cause
     */
    public static function add(string $message, array $cause): string
    {
        [$short, $lines] = $cause;
        if ($short === '' && !$lines) {
            return $message;
        }
        $detail = '';
        foreach ($lines as $l) {
            if (mb_strlen($detail) + mb_strlen($l) + 1 > self::DETAIL_MAX) {
                break;
            }
            $detail .= "\n" . $l;
        }
        return $message . ($short !== '' ? ' · ' . $short : '') . $detail;
    }

    /**
     * CPU: wie gebruikt hem?
     * @return array{0: string, 1: list<string>}
     * @param array<string, mixed> $host
     */
    public static function cpu(array $host, int $cores): array
    {
        $top = self::top((int) $host['id']);
        if ($top === null) {
            return ['', []];
        }
        $procs = array_values(array_filter($top['procs'], static fn($p) => $p['cpu'] >= 1));
        usort($procs, static fn($a, $b) => $b['cpu'] <=> $a['cpu']);
        if (!$procs) {
            return ['', [t('Geen enkel programma gebruikte in de meting duidelijk CPU: waarschijnlijk korte processen (cron, scripts) of de kernel (wachten op de disk).')]];
        }
        $p = $procs[0];
        $short = t('meeste CPU: {p}', ['p' => self::name($p) . ' ' . self::pct($p['cpu'])]);
        $lines = [t('Grootste gebruikers (CPU, 100% = één core):')];
        foreach (array_slice($procs, 0, 5) as $i => $x) {
            $lines[] = ($i + 1) . '. ' . self::name($x) . ' — ' . self::pct($x['cpu']) . ' · ' . Checks::bytes($x['rss'] * 1024) . self::where($x);
        }
        foreach (self::cpuAdvice($procs, $cores) as $a) {
            $lines[] = '💡 ' . $a;
        }
        return [$short, $lines];
    }

    /**
     * RAM: wie gebruikt het geheugen?
     * @return array{0: string, 1: list<string>}
     * @param array<string, mixed> $host
     */
    public static function ram(array $host, float $total, float $swapTotal, float $swapFree): array
    {
        $top = self::top((int) $host['id']);
        if ($top === null || $total <= 0) {
            return ['', []];
        }
        $procs = $top['procs'];
        usort($procs, static fn($a, $b) => $b['rss'] <=> $a['rss']);
        $lines = [];
        $short = '';
        if ($procs) {
            $p = $procs[0];
            $short = t('meeste geheugen: {p}', ['p' => self::name($p) . ' ' . Checks::bytes($p['rss'] * 1024) . ' (' . round($p['rss'] * 1024 / $total * 100) . '%)']);
            $lines[] = t('Grootste gebruikers (geheugen):');
            foreach (array_slice($procs, 0, 5) as $i => $x) {
                $lines[] = ($i + 1) . '. ' . self::name($x) . ' — ' . Checks::bytes($x['rss'] * 1024) . ' (' . round($x['rss'] * 1024 / $total * 100) . '%)' . self::where($x);
            }
        }
        $arc = (int) ($top['arc'] ?? 0);
        if ($arc > 0.1 * $total) {
            $lines[] = '💡 ' . t('De ZFS-cache (ARC) houdt {b} vast ({p}% van het geheugen). Linux telt dat als gebruikt, maar ZFS geeft het vrij als een programma het nodig heeft: zolang er geen swap gebruikt wordt is dit meestal geen probleem. Wil je het begrenzen: zfs_arc_max.', ['b' => Checks::bytes($arc), 'p' => round($arc / $total * 100)]);
            $short = $short !== '' ? $short . ' · ' . t('ZFS-cache {b}', ['b' => Checks::bytes($arc)]) : t('ZFS-cache {b}', ['b' => Checks::bytes($arc)]);
        }
        if ($swapTotal > 0 && ($swapTotal - $swapFree) / $swapTotal > 0.5) {
            $lines[] = '💡 ' . t('Meer dan de helft van de swap is in gebruik: het geheugen is echt te krap en de server wordt traag. Geef de grootste gebruiker hierboven minder geheugen, of de server meer.');
        }
        foreach (self::ramAdvice($procs, $total) as $a) {
            $lines[] = '💡 ' . $a;
        }
        return [$short, $lines];
    }

    /**
     * Disk: wat vult hem?
     * @return array{0: string, 1: list<string>}
     * @param array<string, mixed> $host
     */
    public static function disk(array $host, string $path): array
    {
        $d = AgentData::get((int) $host['id'], 'dscan:' . $path);
        if ($d === null || (int) ($d['at'] ?? 0) < time() - self::SCAN_MAX_AGE) {
            return ['', []];
        }
        $lines = [];
        $short = '';
        $grow = (array) ($d['grow'] ?? []);
        $dirs = (array) ($d['dirs'] ?? []);
        if ($grow && !empty($d['since'])) {
            $short = t('groeit het snelst: {p} (+{b})', ['p' => $grow[0][1], 'b' => Checks::bytes((float) $grow[0][0])]);
        } elseif ($dirs) {
            $short = t('grootste map: {p} ({b})', ['p' => $dirs[0][1], 'b' => Checks::bytes((float) $dirs[0][0])]);
        }
        if (!empty($d['files'])) {
            $files = (array) $d['files'];
            usort($files, static fn($a, $b) => $b[0] <=> $a[0]);
            $lines[] = t('Grootste bestanden:');
            foreach ($files as $i => $f) {
                $lines[] = ($i + 1) . '. ' . Checks::bytes((float) $f[0]) . ' ' . $f[1];
            }
        }
        if ($dirs) {
            $lines[] = t('Mappen met de meeste ruimte:') . ' ' . implode(' · ', array_map(static fn($x) => $x[1] . ' ' . Checks::bytes((float) $x[0]), array_slice($dirs, 0, 4)));
        }
        if ($grow && !empty($d['since'])) {
            $lines[] = t('Gegroeid sinds {t}:', ['t' => date('d-m H:i', (int) $d['since'])]) . ' ' . implode(' · ', array_map(static fn($x) => $x[1] . ' +' . Checks::bytes((float) $x[0]), $grow));
        }
        foreach (self::diskAdvice($d) as $a) {
            $lines[] = '💡 ' . $a;
        }
        $lines[] = '(' . t('gezocht om {t}', ['t' => date('H:i', (int) $d['at'])]) . (!empty($d['partial']) ? ', ' . t('deels: het zoeken duurde te lang') : '') . ')';
        return [$short, $lines];
    }

    /** @return array{at: int, procs: list<array<string, mixed>>, arc: ?int}|null */
    private static function top(int $hostId): ?array
    {
        $t = AgentData::get($hostId, 'top');
        if ($t === null || (int) ($t['at'] ?? 0) < time() - self::MAX_AGE || !is_array($t['procs'] ?? null)) {
            return null;
        }
        $procs = array_values(array_filter($t['procs'], 'is_array'));
        return ['at' => (int) $t['at'], 'procs' => $procs, 'arc' => isset($t['arc']) ? (int) $t['arc'] : null];
    }

    /** @param array<string, mixed> $p */
    private static function name(array $p): string
    {
        return $p['n'] . ((int) $p['k'] > 1 ? " ({$p['k']}×)" : '');
    }

    /** @param array<string, mixed> $p */
    private static function where(array $p): string
    {
        $w = [];
        if ($p['ctr'] !== '') {
            $w[] = t('container {c}', ['c' => $p['ctr']]);
        } elseif ($p['unit'] !== '') {
            $w[] = t('dienst {s}', ['s' => $p['unit']]);
        }
        if ($p['user'] !== '' && $p['user'] !== 'root') {
            $w[] = t('gebruiker {u}', ['u' => $p['user']]);
        }
        $w[] = 'pid ' . $p['pid'];
        if ($p['args'] !== '' && $p['args'] !== $p['n']) {
            $w[] = mb_strimwidth($p['args'], 0, 70, '…');
        }
        return ' · ' . implode(' · ', $w);
    }

    private static function pct(float $v): string
    {
        return ($v >= 10 ? (string) round($v) : (string) round($v, 1)) . '%';
    }

    /**
     * @param list<array<string, mixed>> $procs gesorteerd op CPU
     * @return list<string>
     */
    private static function cpuAdvice(array $procs, int $cores): array
    {
        $out = [];
        $p = $procs[0];
        $n = strtolower((string) $p['n']);
        $map = [
            '/^kswapd/' => t('kswapd is de kernel die geheugen vrijmaakt: de echte oorzaak is te weinig geheugen. Kijk naar de RAM-check van deze server.'),
            '/^(rzsense|rzmon-agent)/' => t('Dit is de agent van RzSense zelf. Begrens hem onder Instellingen → Systeem → Resources; in Agent Manager zie je welk onderdeel van de agent traag is.'),
            '/^(php-fpm|php|apache2|httpd|nginx|caddy|lighttpd)/' => t('De webserver is druk. Kijk of er veel bezoekers zijn of een aanval (IDS en de logs van de webserver); bij PHP helpen opcache en minder workers (pm.max_children).'),
            '/^(mariadbd|mysqld|postgres|mongod|redis-server)/' => t('De database is druk. Zoek de trage queries (bij MariaDB/MySQL de slow query log) en kijk welke app ze stuurt.'),
            '/^(ffmpeg|plex transcod|jellyfin|handbrake)/' => t('Video wordt omgezet (transcoderen). Dat is tijdelijk; gebeurt het vaak, zet dan hardwareversnelling aan of kies een formaat dat de speler direct kan afspelen.'),
            '/^(clamd|clamscan|freshclam)/' => t('De virusscanner is bezig. Plan de volledige scan \'s nachts of sluit grote mappen (back-ups, media) uit.'),
            '/^(apt|apt-get|dpkg|unattended-upgr|dnf|yum|packagekitd|rpm)/' => t('Er worden updates geïnstalleerd. Dat is tijdelijk; zakt de CPU daarna niet, kijk dan in de logs van de updates.'),
            '/^(updatedb|mlocate|plocate|find|du|rsync|borg|restic|tar|gzip|zstd|xz|pigz|proxmox-backup|vzdump)/' => t('Een back-up, inpak- of zoekopdracht loopt. Plan die buiten de drukke uren, of geef hem een lagere voorrang (nice/ionice).'),
            '/^(kvm|qemu)/' => t('Een virtuele machine gebruikt de CPU. Kijk in Proxmox welke VM (de PID staat hierboven) en wat daarbinnen draait.'),
            '/^(java)/' => t('Een Java-programma is druk; vaak garbage collection als zijn geheugen (-Xmx) te krap is.'),
            '/^(node|python|python3|ruby|perl|bash|sh)$/' => t('Een script is druk: de opdrachtregel hierboven laat zien welk. Hangt het (loopt het al lang op 100%), herstart dan de dienst die het startte.'),
            // Windows (de naam zonder .exe)
            '/^msmpeng$/' => t('Microsoft Defender scant. Plan de volledige scan buiten de drukke uren en sluit grote mappen uit die veilig zijn (back-ups, databasebestanden, de map van RzSense).'),
            '/^(tiworker|trustedinstaller|wuauclt|usoclient|musnotification)$/' => t('Windows Update installeert of ruimt op. Dat is tijdelijk; blijft het lang zo, kijk dan bij Windows Update of een update blijft hangen.'),
            '/^svchost$/' => t('Een Windows-dienst in svchost is druk: welke staat hierboven bij de dienst. Herstart die dienst, of zoek in de logboeken van Windows waarom hij zo bezig is.'),
            '/^(sqlservr|sqlwriter)$/' => t('SQL Server is druk. Zoek de zware queries (Activity Monitor of Query Store) en kijk welke app ze stuurt.'),
            '/^w3wp$/' => t('Een IIS-app (application pool) is druk. Kijk welke pool (de opdrachtregel) en of er veel bezoekers of een aanval zijn.'),
            '/^(searchindexer|searchprotocolhost)$/' => t('Windows Search indexeert. Dat zakt vanzelf; op een server kun je de dienst Windows Search vaak uitzetten.'),
            '/^(xmrig|kdevtmpfsi|kinsing|minerd|cpuminer)/' => t('Dit lijkt een cryptominer: bijna altijd een inbraak. Isoleer de server en kijk in het IDS en de EDR van RzSense.'),
        ];
        foreach ($map as $re => $txt) {
            if (preg_match($re, $n)) {
                $out[] = $txt;
                break;
            }
        }
        if ($p['ctr'] !== '') {
            $out[] = t('Het zit in container {c}. Geef die een CPU-grens (--cpus) als hij de rest van de server hindert.', ['c' => $p['ctr']]);
        }
        if ($cores > 1 && $p['cpu'] >= 95 && $p['cpu'] <= 105 && count($procs) === 1) {
            $out[] = t('Eén programma gebruikt precies één core volledig: vaak een lus die vastzit. Herstarten helpt meestal meteen.');
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $procs gesorteerd op geheugen
     * @return list<string>
     */
    private static function ramAdvice(array $procs, float $total): array
    {
        if (!$procs) {
            return [];
        }
        $p = $procs[0];
        $n = strtolower((string) $p['n']);
        $out = [];
        $map = [
            '/^(mariadbd|mysqld)/' => t('MariaDB/MySQL houdt vooral zijn cache vast (innodb_buffer_pool_size). Zet die op wat de server kan missen, bijvoorbeeld de helft van het geheugen op een databaseserver.'),
            '/^postgres/' => t('PostgreSQL: kijk naar shared_buffers en work_mem (per verbinding!) en het aantal verbindingen.'),
            '/^(php-fpm|php|apache2|httpd)/' => t('Veel webserver-processen tellen samen op. Verlaag het aantal (pm.max_children bij PHP-FPM, MaxRequestWorkers bij Apache) of geef PHP minder memory_limit.'),
            '/^java/' => t('Java neemt wat het mag (-Xmx). Zet die grens lager als de rest van de server ruimte nodig heeft.'),
            '/^(kvm|qemu)/' => t('Virtuele machines gebruiken het geheugen. Geef ze minder, of zet ballooning aan zodat ze geheugen teruggeven.'),
            '/^(elasticsearch|opensearch)/' => t('Elasticsearch/OpenSearch: zet de heap (-Xms/-Xmx) op hooguit de helft van het geheugen.'),
            '/^(chrome|chromium|firefox|electron)/' => t('Een browser (of een programma dat er een gebruikt) kost veel geheugen. Sluit tabbladen of herstart hem.'),
            '/^(rzsense|rzmon-agent)/' => t('Dit is de agent van RzSense zelf. Begrens hem onder Instellingen → Systeem → Resources.'),
            '/^sqlservr$/' => t('SQL Server neemt standaard bijna al het geheugen. Stel "Maximum server memory" in (SQL Server Management Studio → Eigenschappen → Geheugen).'),
            '/^w3wp$/' => t('Een IIS-app (application pool) gebruikt veel geheugen. Stel bij de pool een geheugengrens in (Recycling → Private Memory Limit).'),
            '/^(vmmem|vmmemwsl|vmwp)$/' => t('Virtuele machines (Hyper-V of WSL) gebruiken het geheugen. Geef ze minder, of zet dynamisch geheugen aan.'),
            '/^msmpeng$/' => t('Microsoft Defender gebruikt veel geheugen, vaak tijdens een scan. Sluit grote mappen uit die veilig zijn.'),
        ];
        foreach ($map as $re => $txt) {
            if (preg_match($re, $n)) {
                $out[] = $txt;
                break;
            }
        }
        if ($p['ctr'] !== '') {
            $out[] = t('Het zit in container {c}. Geef die een geheugengrens (--memory) zodat hij de rest niet verdringt.', ['c' => $p['ctr']]);
        }
        if ((int) $p['k'] > 1) {
            $out[] = t('{n} bestaat uit {k} processen; gedeeld geheugen telt daarbij soms dubbel, het echte gebruik kan lager zijn.', ['n' => $p['n'], 'k' => $p['k']]);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $d de zoektocht naar wat de disk vult
     * @return list<string>
     */
    private static function diskAdvice(array $d): array
    {
        $paths = [];
        foreach (['grow', 'dirs', 'files'] as $k) {
            foreach ((array) ($d[$k] ?? []) as $x) {
                $paths[] = (string) $x[1];
            }
        }
        $all = "\n" . implode("\n", $paths) . "\n";
        $rules = [
            '#/var/log/journal#' => t('De systeemlogboeken (journal) zijn groot: begrens ze met SystemMaxUse=500M in /etc/systemd/journald.conf, of ruim nu op met journalctl --vacuum-size=500M.'),
            '#/var/lib/(docker|containers)(/|\n)#' => t('Containers nemen de ruimte: oude images, gestopte containers en de build-cache. Ruim op met docker system prune (of podman system prune); met -a ook ongebruikte images.'),
            '#\.local/share/containers(/|\n)#' => t('Containers van een gebruiker (rootless Podman) nemen de ruimte: ruim op met podman system prune als die gebruiker.'),
            '#/var/cache/(apt|dnf|yum)#' => t('De cache van de pakketbeheerder is groot: apt-get clean (of dnf clean all) haalt de gedownloade pakketten weg.'),
            '#/var/lib/(mysql|mariadb)/[^\n]*-bin\.\d+#' => t('Binaire logs van MariaDB/MySQL stapelen op: zet binlog_expire_logs_seconds (bijvoorbeeld 7 dagen) of ruim op met PURGE BINARY LOGS.'),
            '#/var/lib/(mysql|mariadb|postgresql)#' => t('De database groeit. Kijk welke tabellen het grootst zijn (RzSense: Database-check) en of er oude gegevens weg kunnen.'),
            '#(/var/lib/vz/dump|\.vma(\.zst|\.gz|\.lzo)?\n|vzdump-)#' => t('Oude back-ups van Proxmox nemen de ruimte: stel bij de back-uptaak een bewaarbeleid in (Keep Last) of verplaats ze naar een andere opslag.'),
            '#(/var/lib/systemd/coredump|/var/crash|/core(\.\d+)?\n)#' => t('Crashdumps (core dumps) nemen ruimte: ze kunnen weg zodra je weet welk programma crashte.'),
            '#/var/lib/snapd#' => t('Snap bewaart oude versies: snap set system refresh.retain=2 houdt er minder.'),
            '#\.(iso|img|qcow2|vmdk)\n#' => t('Er staan grote schijf- of installatiebestanden (iso, img, qcow2). Haal weg wat niet meer gebruikt wordt.'),
            // Windows (paden met /: C:/Windows/…)
            '#^[A-Za-z]:/Windows/SoftwareDistribution(/|\n)#m' => t('De downloads van Windows Update zijn groot. Ruim op met Schijfopruiming (cleanmgr, "Systeembestanden opschonen") of stop de dienst wuauserv en leeg SoftwareDistribution\\Download.'),
            '#^[A-Za-z]:/Windows/WinSxS(/|\n)#m' => t('De onderdelenopslag (WinSxS) is groot. Ruim veilig op met: Dism.exe /Online /Cleanup-Image /StartComponentCleanup. Verwijder daar nooit zelf bestanden.'),
            '#^[A-Za-z]:/(pagefile|swapfile)\.sys\n#m' => t('Het wisselbestand (pagefile.sys) is groot. Zet het op een vaste grootte of op een andere schijf (Systeem → Geavanceerd → Prestaties → Virtueel geheugen).'),
            '#^[A-Za-z]:/hiberfil\.sys\n#m' => t('Het slaapstandbestand (hiberfil.sys) neemt ruimte; op een server kan het weg met: powercfg /hibernate off.'),
            '#/\$Recycle\.Bin(/|\n)#i' => t('De prullenbak is vol. Leeg hem (ook die van andere gebruikers, via Schijfopruiming).'),
            '#^[A-Za-z]:/inetpub/logs(/|\n)#m' => t('De logs van IIS stapelen op. Laat ze automatisch opruimen (een taak die bestanden ouder dan 30 dagen weghaalt) of zet ze op een andere schijf.'),
            '#(/AppData/Local/Temp|^[A-Za-z]:/Windows/Temp)(/|\n)#m' => t('Tijdelijke bestanden nemen ruimte: wat ouder is dan een paar dagen kan meestal weg (Schijfopruiming).'),
            '#^[A-Za-z]:/Users(/|\n)#m' => t('Bestanden van gebruikers nemen de meeste ruimte. Vraag de eigenaar wat weg of naar een andere schijf kan.'),
            '#/var/log(?!/journal)(/|\n)#' => t('Logbestanden nemen veel ruimte: kijk of logrotate voor dat programma werkt (comprimeren, oude weg). Een log dat snel groeit wijst vaak op een fout die steeds terugkomt.'),
            '#/(tmp|var/tmp)(/|\n)#' => t('Tijdelijke bestanden nemen ruimte: wat ouder is dan een paar dagen kan meestal weg.'),
            '#/home(/|\n)#' => t('Bestanden van gebruikers nemen de meeste ruimte. Vraag de eigenaar wat weg of naar een andere schijf kan.'),
            '#/var/lib/rzmon|/var/log/rzmon|rzsense#' => t('Gegevens van RzSense zelf nemen ruimte: kijk onder Instellingen → Systeem → Resources hoe lang RzSense bewaart.'),
        ];
        $out = [];
        foreach ($rules as $re => $txt) {
            if (preg_match($re, $all)) {
                $out[] = $txt;
                if (count($out) >= 2) {
                    break;
                }
            }
        }
        if (!$out && !empty($d['grow']) && !empty($d['since'])) {
            $out[] = t('Kijk eerst naar wat groeit: dat bepaalt wanneer de disk vol is.');
        }
        return $out;
    }

    // ---------------------------------------------------------------- Opruimen (1.412.0)

    /** Hoe lang (seconden) een opruimverzoek blijft staan voor de agent het oppakt */
    public const CLEAN_WAIT = 900;

    /**
     * Wat de agent mag opruimen: vaste, ingebouwde acties (geen vrije commando's). [label, wanneer aanbieden (regex op de
     * gevonden paden), wat er gebeurt]
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function cleanActions(): array
    {
        return [
            'journal' => [t('Systeemlogboeken (journal) inkorten tot 500 MB'), '#/var/log/journal#', 'journalctl --vacuum-size=500M'],
            'docker' => [t('Docker opruimen'), '#/var/lib/docker(/|$)#', t('docker image prune -f en docker builder prune -f: losse images (zonder naam) en de build-cache. Containers, volumes en images met een naam blijven.')],
            'podman' => [t('Podman opruimen'), '#/var/lib/containers(/|$)#', t('podman image prune -f: losse images (zonder naam). Containers, volumes en images met een naam blijven.')],
            'pkgcache' => [t('Pakketcache legen'), '#/var/cache/(apt|dnf|yum)#', t('apt-get clean (of dnf/yum clean packages): gedownloade pakketten weg; geïnstalleerde software blijft')],
        ];
    }

    /**
     * Welke opruimacties passen bij wat de agent vond (op deze mount)
     * @param array<string, mixed> $d de zoektocht
     * @return list<string>
     */
    public static function cleanFor(array $d): array
    {
        $paths = [];
        foreach (['dirs', 'files', 'grow', 'top'] as $k) {
            foreach ((array) ($d[$k] ?? []) as $x) {
                $paths[] = (string) ($x[1] ?? '');
            }
        }
        $out = [];
        foreach (self::cleanActions() as $k => $a) {
            foreach ($paths as $p) {
                if (preg_match($a[1], $p)) {
                    $out[] = $k;
                    break;
                }
            }
        }
        return $out;
    }

    /** Opruimen vragen (de agent doet het bij zijn volgende ronde). @return int|string het id, of een foutmelding */
    public static function requestClean(int $hostId, string $mount, string $action, string $by): int|string
    {
        if (!isset(self::cleanActions()[$action]) || !preg_match(self::MOUNT_RE, $mount) || $mount[0] !== '/') {
            return t('Onbekende opruimactie');
        }
        $h = q('SELECT mode, agent_version, os FROM hosts WHERE id = ?', [$hostId])->fetch();
        if (!$h || $h['mode'] !== 'agent') {
            return t('Opruimen kan alleen op een server met de agent');
        }
        if (AgentAudit::isOff($hostId, 'cleanup')) {
            return t('Opruimen staat uit op deze server (CLEANUP=0).');
        }
        $v = (string) $h['agent_version'];
        $go = str_starts_with((string) ($h['os'] ?? ''), 'linux-go');
        if ($v === '' || version_compare($v, $go ? '0.52.0' : '1.130.0', '<')) {
            return t('Werk eerst de agent bij: opruimen kan vanaf agent {v}', ['v' => $go ? '0.52.0' : '1.130.0']);
        }
        $id = (int) (microtime(true) * 1000);
        AgentData::put($hostId, 'dclean_req', ['id' => $id, 'at' => time(), 'action' => $action, 'mount' => $mount, 'by' => mb_substr($by, 0, 64)]);
        ActionLog::by($by, $hostId, 'disk', t('Opruimen gevraagd: {a}', ['a' => self::cleanActions()[$action][0]]), $mount);
        return $id;
    }

    /**
     * Regel voor de agent (alleen in een versleuteld antwoord): 0 <tab> dclean <tab> id <tab> actie <tab> mount
     * @return list<string>
     */
    public static function cleanLines(int $hostId, bool $secure): array
    {
        $r = AgentData::get($hostId, 'dclean_req');
        if (!$secure || $r === null || time() - (int) ($r['at'] ?? 0) > self::CLEAN_WAIT || !isset(self::cleanActions()[(string) ($r['action'] ?? '')])) {
            return [];
        }
        $done = AgentData::get($hostId, 'dclean');
        if ($done !== null && (int) ($done['id'] ?? 0) === (int) $r['id']) {
            return [];
        }
        return [implode("\t", [0, 'dclean', (int) $r['id'], (string) $r['action'], (string) $r['mount']])];
    }

    /**
     * Wat de agent terugmeldde: {"id", "action", "ok": 0|1|2 (2 = niet toegestaan op de server), "freed": bytes, "msg"}
     * @param array<string, mixed> $host
     * @param array<string, mixed> $in
     */
    public static function cleanResult(array $host, array $in): void
    {
        $c = $in['dclean'] ?? null;
        $r = AgentData::get((int) $host['id'], 'dclean_req');
        if (!is_array($c) || $r === null || (int) ($c['id'] ?? 0) !== (int) $r['id']) {
            return;
        }
        $done = AgentData::get((int) $host['id'], 'dclean');
        if ($done !== null && (int) ($done['id'] ?? 0) === (int) $r['id']) {
            return;   // al verwerkt (het rapport kwam nog eens)
        }
        $ok = (int) ($c['ok'] ?? 0);
        $freed = max(0, (int) ($c['freed'] ?? 0));
        $msg = self::clean($c['msg'] ?? '', 300);
        AgentData::put((int) $host['id'], 'dclean', ['id' => (int) $r['id'], 'at' => time(), 'action' => (string) $r['action'], 'mount' => (string) $r['mount'],
            'ok' => $ok, 'freed' => $freed, 'msg' => $msg]);
        $label = self::cleanActions()[(string) $r['action']][0] ?? (string) $r['action'];
        ActionLog::add((int) $host['id'], 'agent', 'disk', $ok === 1 ? t('Opgeruimd: {a}', ['a' => $label]) : ($ok === 2 ? t('Opruimen niet toegestaan op de server: {a}', ['a' => $label]) : t('Opruimen mislukt: {a}', ['a' => $label])),
            ($ok === 1 ? t('{b} vrijgekomen', ['b' => Checks::bytes((float) $freed)]) . ($msg !== '' ? ' · ' : '') : '') . $msg, $ok === 1, '', null, 'agent');
        self::requestScan((int) $host['id'], (string) $r['mount']);   // daarna opnieuw kijken wat de disk vult
    }

    /**
     * Voor de popup van een disk-check: wat de agent vond, wat er op te ruimen valt, en de stand van een opruimverzoek
     * @param array<string, mixed> $host
     * @return array<string, mixed>
     */
    public static function diskView(array $host, string $path): array
    {
        $ah = self::agentHostFor($host);
        if ($ah === null) {
            return ['agent' => false];
        }
        $hid = (int) $ah['id'];
        $d = AgentData::get($hid, 'dscan:' . $path);
        $req = AgentData::get($hid, 'dclean_req');
        $done = AgentData::get($hid, 'dclean');
        $pending = $req !== null && time() - (int) ($req['at'] ?? 0) <= self::CLEAN_WAIT && (int) ($done['id'] ?? 0) !== (int) $req['id'];
        $acts = [];
        foreach ($d !== null ? self::cleanFor($d) : [] as $k) {
            $a = self::cleanActions()[$k];
            $acts[] = ['key' => $k, 'label' => $a[0], 'what' => $a[2]];
        }
        return ['agent' => true, 'host_id' => $hid, 'host' => (string) $ah['name'], 'scan' => $d, 'cause' => $d !== null ? self::disk($ah, $path) : ['', []],
            'scanning' => self::scanRequested($hid, $path) > 0, 'clean' => $acts, 'can_clean' => $path !== '' && $path[0] === '/' && !AgentAudit::isOff($hid, 'cleanup'),
            'clean_off' => AgentAudit::isOff($hid, 'cleanup'),
            'pending' => $pending ? ['action' => (string) $req['action'], 'at' => (int) $req['at']] : null,
            'done' => $done !== null && (string) ($done['mount'] ?? '') === $path ? $done : null];
    }

    private static function clean(mixed $s, int $n): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', is_scalar($s) ? (string) $s : '')), 0, $n);
    }

    /** Geheimen in een opdrachtregel weglakken (wachtwoorden, tokens, mysql -pGEHEIM) */
    public static function redact(string $args): string
    {
        $args = Inspect::redactCmd($args);
        $args = (string) preg_replace('~((?:^|\s)-p)(?=\S)\S+~', '$1***', $args);   // mysql -pGEHEIM (zonder spatie)
        return (string) preg_replace('~((?:password|passwd|pwd|secret|token|apikey|api_key|key)[=:])\S+~i', '$1***', $args);
    }
}
