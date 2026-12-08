<?php
declare(strict_types=1);

/**
 * 1.379.0 (Go-agent 0.41.0): de stand van de daemon van de Go-agent (workers, verbindingen, TLS, versleuteling) zoals
 * hij die in zijn rapport meestuurt, de verbindingstest op verzoek (knop Nu testen) en de controle van de hash: RzSense
 * legt de SHA-256 van het bestand op de server naast het ondertekende bestand dat hij zelf aanbiedt.
 */
final class AgentDaemon
{
    private const MAX = 16384;

    /**
     * Wat de agent meestuurt, opgeschoond (alleen bekende velden, beperkte lengte).
     * @param mixed $d
     * @return array<string, mixed>|null
     */
    public static function clean(mixed $d): ?array
    {
        if (!is_array($d)) {
            return null;
        }
        $s = static fn($v, int $n = 200) => mb_substr(is_scalar($v) ? (string) $v : '', 0, $n);
        $i = static fn($v) => is_numeric($v) ? (int) $v : 0;
        $sub = static fn($v) => is_array($v) ? $v : [];
        $r = $sub($d['rounds'] ?? null);
        $p = $sub($d['poll'] ?? null);
        $conns = [];
        foreach (array_slice(is_array($d['conns'] ?? null) ? $d['conns'] : [], 0, 6) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $t = $sub($c['tls'] ?? null);
            $conns[] = ['addr' => $s($c['addr'] ?? '', 120), 'open' => $i($c['open'] ?? 0), 'opened_at' => $i($c['opened_at'] ?? 0),
                'requests' => $i($c['requests'] ?? 0), 'errors' => $i($c['errors'] ?? 0), 'last_at' => $i($c['last_at'] ?? 0), 'last_err' => $s($c['last_err'] ?? ''),
                'seal_at' => $i($c['seal_at'] ?? 0), 'seal_err' => $s($c['seal_err'] ?? ''),
                'tls' => $t ? ['version' => $s($t['version'] ?? '', 20), 'cipher' => $s($t['cipher'] ?? '', 60), 'subject' => $s($t['subject'] ?? ''),
                    'issuer' => $s($t['issuer'] ?? ''), 'not_after' => $i($t['not_after'] ?? 0), 'pinned' => !empty($t['pinned'])] : null];
        }
        return ['at' => $i($d['at'] ?? 0), 'version' => preg_match('/^\d+\.\d+\.\d+$/', (string) ($d['version'] ?? '')) ? (string) $d['version'] : '',
            'started' => $i($d['started'] ?? 0), 'kind' => $s($d['kind'] ?? '', 80), 'mem_mb' => $i($d['mem_mb'] ?? 0), 'goroutines' => $i($d['goroutines'] ?? 0),
            'work' => ($d['work'] ?? '') === 'active' ? 'active' : 'shadow', 'stale' => !empty($d['stale']),
            'rounds' => ['n' => $i($r['n'] ?? 0), 'fails' => $i($r['fails'] ?? 0), 'last' => $i($r['last'] ?? 0), 'ms' => $i($r['ms'] ?? 0),
                'ok' => !empty($r['ok']), 'busy' => !empty($r['busy']), 'next' => $i($r['next'] ?? 0)],
            'poll' => ['every' => $i($p['every'] ?? 0), 'last' => $i($p['last'] ?? 0), 'state' => $s($p['state'] ?? '', 160), 'n' => $i($p['n'] ?? 0), 'kicks' => $i($p['kicks'] ?? 0)],
            'watch' => $s($d['watch'] ?? '', 20), 'conns' => $conns, 'queue' => $i($d['queue'] ?? 0),
            'limits' => is_array($d['limits'] ?? null) ? ['cpu' => $i($d['limits']['cpu'] ?? 0), 'mem' => $i($d['limits']['mem'] ?? 0),   // 1.408.0
                'src' => in_array($d['limits']['src'] ?? '', ['rzsense', 'lokaal', 'standaard'], true) ? (string) $d['limits']['src'] : '',
                'ok' => !empty($d['limits']['ok']), 'err' => $s($d['limits']['err'] ?? ''), 'restart_mb' => $i($d['limits']['restart_mb'] ?? 0)] : null,
            'exe' => preg_match('/^[0-9a-f]{64}$/', (string) ($d['exe'] ?? '')) ? (string) $d['exe'] : '',
            'arch' => in_array($d['arch'] ?? '', [...AgentShadow::ARCHS, 'windows'], true) ? (string) $d['arch'] : ''];
    }

    /** 1.409.0: wat de langzame baan van de Go-agent kan uitstellen */
    public const CALM_PARTS = ['updates', 'softwarelijst', 'certificaten', 'logbestanden'];

    /**
     * 1.409.0 (Go-agent 0.50.0): "rustig aan": was de server druk (en wat wachtte er), of is de schijf bijna vol
     * @return array<string, mixed>|null
     */
    public static function cleanCalm(mixed $c): ?array
    {
        if (!is_array($c) || (empty($c['busy']) && empty($c['disk_low']))) {
            return null;
        }
        $sk = array_values(array_intersect(self::CALM_PARTS, array_map('strval', array_filter(is_array($c['skipped'] ?? null) ? $c['skipped'] : [], 'is_scalar'))));
        return ['busy' => !empty($c['busy']), 'why' => mb_substr(is_scalar($c['why'] ?? null) ? (string) $c['why'] : '', 0, 120),
            'load' => is_numeric($c['load'] ?? null) ? round((float) $c['load'], 2) : null, 'cores' => is_numeric($c['cores'] ?? null) ? (int) $c['cores'] : null,
            'psi' => is_numeric($c['psi'] ?? null) ? round((float) $c['psi'], 1) : null, 'skipped' => $sk, 'forced' => !empty($c['forced']),
            'since' => is_numeric($c['since'] ?? null) ? (int) $c['since'] : null, 'disk_low' => !empty($c['disk_low']), 'at' => time()];
    }

    /**
     * De uitkomst van een verbindingstest (rzsense connect en test), opgeschoond.
     * @param mixed $t
     * @return array<string, mixed>|null
     */
    public static function cleanTest(mixed $t): ?array
    {
        if (!is_array($t)) {
            return null;
        }
        $line = static fn($l) => is_array($l) ? ['k' => mb_substr((string) ($l['k'] ?? ''), 0, 20), 'ok' => in_array($l['ok'] ?? '', ['ok', 'warn', 'bad', 'info'], true) ? $l['ok'] : 'info',
            'label' => mb_substr((string) ($l['label'] ?? ''), 0, 60), 'detail' => mb_substr((string) ($l['detail'] ?? ''), 0, 300)] : null;
        $addrs = [];
        foreach (array_slice(is_array($t['addrs'] ?? null) ? $t['addrs'] : [], 0, 4) as $a) {
            if (is_array($a)) {
                $addrs[] = ['role' => in_array($a['role'] ?? '', ['main', 'fallback', 'reserve'], true) ? $a['role'] : 'main', 'url' => mb_substr((string) ($a['url'] ?? ''), 0, 200),
                    'lines' => array_values(array_filter(array_map($line, array_slice(is_array($a['lines'] ?? null) ? $a['lines'] : [], 0, 12))))];
            }
        }
        return ['at' => (int) ($t['at'] ?? time()), 'addrs' => $addrs,
            'test' => array_values(array_filter(array_map($line, array_slice(is_array($t['test'] ?? null) ? $t['test'] : [], 0, 16))))];
    }

    /**
     * Klopt de hash van het bestand op de server met het ondertekende bestand dat RzSense aanbiedt?
     * @param array<string, mixed> $d
     * @return array{state: string, version: string}  state: ok, bad, other (andere versie), unknown
     */
    public static function integrity(array $d): array
    {
        $arch = (string) ($d['arch'] ?? '');
        $exe = (string) ($d['exe'] ?? '');
        $built = trim((string) @file_get_contents(SM_ROOT . '/agent-win/dist/VERSION'));
        if ($exe === '' || !in_array($arch, [...AgentShadow::ARCHS, 'windows'], true) || !is_file(self::distFile($arch))) {
            return ['state' => 'unknown', 'version' => $built];
        }
        if (($d['version'] ?? '') !== $built) {
            return ['state' => 'other', 'version' => $built];
        }
        return ['state' => hash_equals(self::distSha($arch), $exe) ? 'ok' : 'bad', 'version' => $built];
    }

    /** Het ondertekende bestand voor deze processor; 1.380.0: ook de Windows-agent (.exe) */
    private static function distFile(string $arch): string
    {
        return $arch === 'windows' ? SM_ROOT . '/agent-win/dist/rzsense-agent.exe' : AgentShadow::file($arch);
    }

    /** SHA-256 van het ondertekende bestand (bewaard zolang het bestand niet verandert) */
    private static function distSha(string $arch): string
    {
        $f = self::distFile($arch);
        $key = $arch . ':' . (int) @filemtime($f) . ':' . (int) @filesize($f);
        $cache = json_decode((string) setting('go_dist_sha', ''), true) ?: [];
        if (!isset($cache[$key])) {
            $cache = array_filter($cache, static fn($k) => !str_starts_with((string) $k, $arch . ':'), ARRAY_FILTER_USE_KEY) + [$key => (string) hash_file('sha256', $f)];
            save_setting('go_dist_sha', (string) json_encode($cache));
        }
        return (string) $cache[$key];
    }

    /** De knop Nu testen: bij het volgende snelle vragen een rapport met de verbindingstest */
    public static function requestTest(int $hostId): void
    {
        AgentData::put($hostId, 'conn_test_req', (string) time());
    }

    public static function testRequested(int $hostId): bool
    {
        return (bool) q("SELECT 1 FROM agent_data WHERE host_id = ? AND metric = 'conn_test_req'", [$hostId])->fetchColumn();
    }

    /** Hoe groot mag het zijn (bytes JSON) */
    public static function fits(string $json): bool
    {
        return strlen($json) <= self::MAX;
    }
}
