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

    /**
     * Regels voor de agent: per disk-check "0 <tab> diskscan <tab> drempel <tab> mount" (de laagste drempel per mount)
     * @return list<string>
     */
    public static function diskScanLines(int $hostId): array
    {
        $per = [];
        foreach (q("SELECT target, warn_threshold, crit_threshold FROM checks WHERE host_id = ? AND type = 'disk' AND enabled = 1", [$hostId]) as $c) {
            $path = (string) ($c['target'] ?: '/');
            $pct = $c['warn_threshold'] ?? $c['crit_threshold'];
            if ($pct === null || !preg_match('#^/[^\t\r\n]{0,200}$#', $path)) {
                continue;
            }
            $pct = max(1, min(100, (int) floor((float) $pct)));
            $per[$path] = min($per[$path] ?? 100, $pct);
        }
        $out = [];
        foreach ($per as $path => $pct) {
            $out[] = implode("\t", [0, 'diskscan', $pct, $path]);
        }
        return $out;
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
            if (!is_array($d) || !is_string($d['mount'] ?? null) || !str_starts_with($d['mount'], '/')) {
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
