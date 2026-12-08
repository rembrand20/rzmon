<?php
declare(strict_types=1);

/**
 * 1.408.0: Instellingen → Systeem → Resources. In één overzicht hoeveel CPU, geheugen en schijf RzSense zelf en de
 * agents gebruiken, met concreet advies. Alles uit wat er al gemeten wordt (SelfStatus, Perf, de daemon-stand van de
 * Go-agents); niets nieuws op de servers.
 */
final class Resources
{
    /** @return array<string, mixed> */
    public static function report(): array
    {
        $self = SelfStatus::get();
        $perf = Perf::report();
        $op = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $children = getenv('RZMON_FPM_CHILDREN');
        $php = [
            'container' => getenv('RZMON_CONTAINER') === '1',
            'fpm_children' => is_string($children) && ctype_digit($children) ? (int) $children : null,
            'mem_limit' => (string) ini_get('memory_limit'),
            'opcache_web' => is_array($op) && !empty($op['opcache_enabled']),
            'opcache_cron' => setting('cron_opcache', '') === '' ? null : setting('cron_opcache', '') === '1',
        ];
        $reports = ['n' => 0, 'avg' => 0, 'max' => 0];
        foreach ($perf['agent'] as $r) {
            if ($r['name'] === 'agent') {
                $reports = ['n' => $r['n'], 'avg' => $r['avg'], 'max' => $r['max']];
            }
        }
        $free = (int) q('SELECT COALESCE(SUM(data_free), 0) FROM information_schema.TABLES WHERE table_schema = DATABASE()')->fetchColumn();
        $last = json_decode((string) setting('perf_auto_opt_last', ''), true);
        $db = ['size' => $self['db']['size'] ?? null, 'growth_day' => $self['db']['growth_day'] ?? null, 'free' => $free,
            'candidates' => Perf::optimizeCandidates(), 'auto' => setting('db_auto_optimize', '1') === '1', 'last' => is_array($last) ? $last : null];
        $out = [
            'server' => ['cpu' => $self['cpu'], 'mem' => $self['mem'], 'disk' => $self['disk'], 'src' => $self['src'], 'approx' => $self['approx']],
            'php' => $php,
            'cron' => $self['cron'] + ['top' => array_slice(array_values(array_filter($perf['cron'], static fn($r) => $r['name'] !== 'start' && !str_starts_with($r['name'], 'zwaar:'))), 0, 5),
                // 1.410.0: de zware baan (cron/heavy.php) en hoeveel checks tegelijk
                'heavy' => array_slice(array_values(array_map(static fn($r) => ['name' => substr($r['name'], 6), 'avg' => $r['avg'], 'max' => $r['max'], 'n' => $r['n']],
                    array_filter($perf['cron'], static fn($r) => str_starts_with($r['name'], 'zwaar:') && $r['total'] > 0))), 0, 5),
                'heavy_at' => (string) setting('cron_heavy_at', ''), 'workers' => Workers::count(), 'slow' => self::slowChecks()],
            'reports' => $reports + ['parts' => array_slice($perf['parts'], 0, 5)],
            'db' => $db,
            'agents' => self::agents(),
            'limits' => agent_limits(),
        ];
        $out['tips'] = self::tips($out);
        return $out;
    }

    /**
     * Per agent: soort, geheugen van de Go-agent, duur van een ronde en de grenzen; de zwaarste bovenaan
     * @return list<array<string, mixed>>
     */
    public static function agents(): array
    {
        $rows = q("SELECT h.id, h.name, h.os, h.mode, h.agent_seen, h.agent_update_via,
                          (SELECT value FROM agent_data d WHERE d.host_id = h.id AND d.metric = 'daemon') AS daemon,
                          (SELECT value FROM agent_data d WHERE d.host_id = h.id AND d.metric = 'timing') AS timing,
                          (SELECT value FROM agent_data d WHERE d.host_id = h.id AND d.metric = 'calm') AS calm
                   FROM hosts h WHERE h.mode = 'agent' AND h.agent_seen IS NOT NULL AND h.agent_seen > NOW() - INTERVAL 1 DAY")->fetchAll();
        $out = [];
        foreach ($rows as $h) {
            $d = json_decode((string) $h['daemon'], true);
            $d = is_array($d) && (int) ($d['at'] ?? 0) > time() - 900 ? $d : null;
            $tm = json_decode((string) $h['timing'], true);
            $calm = json_decode((string) $h['calm'], true);
            $calm = is_array($calm) && (int) ($calm['at'] ?? 0) > time() - 900 ? $calm : null;   // 1.409.0
            $out[] = ['id' => (int) $h['id'], 'name' => (string) $h['name'], 'kind' => agent_kind($h),
                'mem_mb' => $d !== null ? (int) ($d['mem_mb'] ?? 0) : null,
                'ms' => is_array($tm) && isset($tm['total']) ? (int) $tm['total'] : null,
                'limits' => $d['limits'] ?? null, 'calm' => $calm];
        }
        usort($out, static fn($a, $b) => [$b['mem_mb'] ?? -1, $b['ms'] ?? -1] <=> [$a['mem_mb'] ?? -1, $a['ms'] ?? -1]);
        return $out;
    }

    /**
     * 1.410.0: de traagste checks die RzSense zelf uitvoert (de laatste duur), voor de cron-ronde
     * @return list<array{id: int, name: string, host: string, type: string, ms: int}>
     */
    public static function slowChecks(int $limit = 8): array
    {
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'host' => (string) $r['host'], 'type' => (string) $r['type'], 'ms' => (int) $r['run_ms']],
            q("SELECT c.id, c.name, c.type, c.run_ms, h.name AS host FROM checks c JOIN hosts h ON h.id = c.host_id
               WHERE c.enabled = 1 AND h.enabled = 1 AND c.run_ms >= 1000 ORDER BY c.run_ms DESC LIMIT " . max(1, min(20, $limit)))->fetchAll());
    }

    /**
     * Concreet advies uit de cijfers: [niveau (0 = goed om te weten, 1 = let op, 2 = doen), tekst]
     * @param array<string, mixed> $r
     * @return list<array{lvl: int, txt: string}>
     */
    public static function tips(array $r): array
    {
        $tips = [];
        $add = static function (int $lvl, string $txt) use (&$tips): void {
            $tips[] = ['lvl' => $lvl, 'txt' => $txt];
        };
        $mem = $r['server']['mem'] ?? null;
        if (is_array($mem) && ($mem['pct'] ?? 0) >= 85) {
            $add(2, t('Het geheugen van de RzSense-server is voor {p}% gebruikt. Kijk welke processen het meeste gebruiken, of geef de machine meer geheugen.', ['p' => round((float) $mem['pct'])]));
        }
        $disk = $r['server']['disk'] ?? null;
        if (is_array($disk) && ($disk['pct'] ?? 0) >= 85) {
            $add((float) $disk['pct'] >= 95 ? 2 : 1, t('De schijf van de RzSense-server is voor {p}% vol. Bewaar meetwaarden of logs korter (Database en server → Opslag), of ruim back-ups op.', ['p' => round((float) $disk['pct'])]));
        }
        $cpu = $r['server']['cpu'] ?? null;
        if (is_array($cpu) && !empty($cpu['load'][1]) && !empty($cpu['cores']) && (float) $cpu['load'][1] > 1.5 * (int) $cpu['cores']) {
            $add(2, t('De RzSense-server is zwaar belast (load {l} op {n} core(s)). Kijk hieronder welke onderdelen van de cron-ronde het langst duren.', ['l' => number_format((float) $cpu['load'][1], 2, ',', ''), 'n' => (int) $cpu['cores']]));
        }
        if (($r['php']['opcache_cron'] ?? null) === false) {
            $add(1, $r['php']['container']
                ? t('De planner draait zonder opcache. Werk de container bij naar deze versie; daarna gaat het vanzelf.')
                : t('De planner (cron) draait zonder opcache: elke minuut wordt alle code opnieuw vertaald. Zet in de php.ini van de CLI opcache.enable_cli=1, opcache.file_cache=/var/tmp/rzsense-opcache en opcache.file_cache_only=1 (en maak die map aan voor de webgebruiker).'));
        }
        if (($r['php']['opcache_web'] ?? true) === false) {
            $add(2, t('PHP-OPcache staat uit voor de webserver: elke pagina leest alle code opnieuw in. Zet het aan (zie Prestaties en fouten).'));
        }
        $cr = $r['cron'] ?? [];
        if (($cr['avg'] ?? 0) >= 40) {
            $add(1, t('Een cron-ronde duurt gemiddeld {n} s (van de 60). Hieronder staat welk onderdeel het langst duurt.', ['n' => number_format((float) $cr['avg'], 0, ',', '')]));
        }
        if (($cr['over'] ?? 0) > 0) {
            $add(1, t('De cron-ronde liep {n}× uit (langer dan een minuut); de volgende ronde wacht dan.', ['n' => (int) $cr['over']]));
        }
        foreach (array_slice($cr['slow'] ?? [], 0, 3) as $c) {
            if ($c['ms'] >= 10000) {
                $add(1, t('De check {c} op {h} duurt {s} s. Vaak is dat een time-out: klopt het adres nog, en staat het apparaat aan?',
                    ['c' => $c['name'], 'h' => $c['host'], 's' => number_format($c['ms'] / 1000, 0, ',', '')]));
            }
        }
        if (($r['reports']['avg'] ?? 0) >= 1500) {
            $add(1, t('Een agentrapport verwerken duurt gemiddeld {n} ms. Hieronder staat welk onderdeel het zwaarst is.', ['n' => (int) $r['reports']['avg']]));
        }
        $win = array_sum(array_column($r['db']['candidates'] ?? [], 'free'));
        if ($win > 0) {
            $mb = (int) round($win / 1048576);
            $add($r['db']['auto'] ? 0 : 1, $r['db']['auto'] ? t('{n} MB in de database kan vrij; dat gebeurt vannacht rond 3:00 vanzelf.', ['n' => $mb])
                : t('{n} MB in de database kan vrij. Zet Elke nacht automatisch opschonen aan, of klik bij Database en server op Database optimaliseren.', ['n' => $mb]));
        }
        foreach ($r['agents'] ?? [] as $a) {
            if (($a['mem_mb'] ?? 0) >= 200) {
                $add(1, t('De Go-agent op {h} gebruikt {n} MB geheugen. Boven 256 MB start hij vanzelf opnieuw; blijft het hoog, stuur dan rzsense status mee bij een vraag.', ['h' => $a['name'], 'n' => (int) $a['mem_mb']]));
            }
            if (is_array($a['limits'] ?? null) && empty($a['limits']['ok']) && ($a['limits']['err'] ?? '') !== '') {
                $add(1, t('De grenzen voor de Go-agent op {h} zijn niet gezet: {e}', ['h' => $a['name'], 'e' => (string) $a['limits']['err']]));
            }
            $c = $a['calm'] ?? null;   // 1.409.0
            if (is_array($c) && !empty($c['busy']) && !empty($c['skipped'])) {
                $add(0, t('Op {h} wacht werk dat niet elke minuut hoeft ({w}), omdat de server druk is ({why}). Na hooguit 30 minuten gaat het toch door.',
                    ['h' => $a['name'], 'w' => implode(', ', array_map(static fn($s) => t((string) $s), (array) $c['skipped'])), 'why' => (string) ($c['why'] ?? '')]));
            }
            if (is_array($c) && !empty($c['disk_low'])) {
                $add(2, t('De schijf op {h} is bijna vol: de agent houdt zijn wachtrijen klein. Maak ruimte vrij.', ['h' => $a['name']]));
            }
            if (($a['ms'] ?? 0) >= 30000) {
                $add(1, t('Een ronde van de agent op {h} duurt {n} s; kijk in de Agent Manager bij Duur per onderdeel.', ['h' => $a['name'], 'n' => intdiv((int) $a['ms'], 1000)]));
            }
        }
        if (!$tips) {
            $add(0, t('Alles ziet er goed uit: RzSense en de agents gebruiken niet meer dan nodig.'));
        }
        usort($tips, static fn($a, $b) => $b['lvl'] <=> $a['lvl']);
        return $tips;
    }
}
