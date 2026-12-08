<?php

declare(strict_types=1);

/**
 * 1.410.0: checks parallel uitvoeren. Een check wacht meestal op het netwerk (ping, http, SNMP, een time-out); één voor
 * één duurde een cron-ronde zo minuten. Nu verdeelt de planner de servers over een paar processen (cron/checks.php).
 *
 * De volgorde blijft kloppen: eerst alle servers op niveau 0 (zonder server erboven, volgens Afhankelijkheden), dan
 * niveau 1, enzovoort. Een server gaat altijd in zijn geheel naar één proces, met de ping eerst. Zo weten afhankelijke
 * checks nog steeds of hun route werkt. Meldingen gaan via de wachtrij in de database (notify_queue); die verstuurt de
 * planner zelf, dus bundelen werkt zoals altijd.
 *
 * Instelling: check_workers (1-8, standaard 4; 1 = alles in één proces, zoals vroeger).
 */
final class Workers
{
    /** Zo lang mag een proces met checks hooguit duren (s); daarna stopt de planner het */
    public const LIMIT = 170;
    /** Minder checks dan dit: geen processen starten (dat kost meer dan het oplevert) */
    public const MIN_CHECKS = 8;
    /** Geschatte duur van een check die nog nooit draaide (ms) */
    private const GUESS_MS = 1000;

    public static function count(): int
    {
        return max(1, min(8, (int) setting('check_workers', '4')));
    }

    /** Het php-commando voor de CLI (onder php-fpm is PHP_BINARY niet de CLI) */
    public static function php(): string
    {
        return preg_match('/^php[\d.]*$/', basename(PHP_BINARY)) ? PHP_BINARY : '/usr/bin/php';
    }

    /**
     * Het volledige pad van een script in cron/ (zonder "src/.."): de agents herkennen RzSense aan dat pad, en het
     * IDS mag RzSense zelf nooit blokkeren
     */
    public static function script(string $name): string
    {
        $p = SM_ROOT . "/cron/$name.php";
        return realpath($p) ?: $p;
    }

    /** Kunnen we hier processen starten? */
    public static function canSpawn(): bool
    {
        return PHP_SAPI === 'cli' && function_exists('proc_open') && is_file(SM_ROOT . '/cron/checks.php');
    }

    /**
     * Verdelen: per niveau (oplopend) de servers over hooguit $n emmers, de zwaarste server eerst in de lichtste emmer.
     * Binnen een server blijft de volgorde van $rows (ping eerst).
     * @param list<array<string, mixed>> $rows checks, al gesorteerd (niveau, ping eerst, id)
     * @param array<int, int> $depth niveau per server-id
     * @return list<list<list<int>>> per niveau de emmers met check-id's
     */
    public static function plan(array $rows, array $depth, int $n): array
    {
        $levels = [];
        foreach ($rows as $r) {
            $hid = (int) $r['hid'];
            $lv = (int) ($depth[$hid] ?? 0);
            $levels[$lv][$hid]['ids'][] = (int) $r['id'];
            $levels[$lv][$hid]['ms'] = ($levels[$lv][$hid]['ms'] ?? 0) + (((int) ($r['run_ms'] ?? 0)) ?: self::GUESS_MS);
        }
        ksort($levels);
        $out = [];
        foreach ($levels as $hosts) {
            uasort($hosts, static fn($a, $b) => $b['ms'] <=> $a['ms']);
            $k = max(1, min($n, count($hosts)));
            $buckets = array_fill(0, $k, ['ms' => 0, 'ids' => []]);
            foreach ($hosts as $h) {
                $i = 0;
                foreach ($buckets as $j => $b) {
                    if ($b['ms'] < $buckets[$i]['ms']) {
                        $i = $j;
                    }
                }
                $buckets[$i]['ms'] += $h['ms'];
                array_push($buckets[$i]['ids'], ...$h['ids']);
            }
            $out[] = array_values(array_map(static fn($b) => $b['ids'], $buckets));
        }
        return $out;
    }

    /**
     * Eén niveau uitvoeren: elke emmer in een eigen proces, en wachten tot ze allemaal klaar zijn (of de tijd op is).
     * Lukt het starten niet, dan doet de planner die emmer zelf ($inline).
     * @param list<list<int>> $buckets
     * @param callable(list<int>): void $inline
     */
    public static function runLevel(array $buckets, callable $inline): void
    {
        if (count($buckets) === 1) {
            $inline($buckets[0]);
            return;
        }
        $procs = [];
        foreach ($buckets as $ids) {
            $p = @proc_open([self::php(), self::script('checks'), implode(',', $ids)],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (is_resource($p)) {
                $procs[] = $p;
            } else {
                $inline($ids);
            }
        }
        $deadline = microtime(true) + self::LIMIT;
        while ($procs) {
            foreach ($procs as $i => $p) {
                if (!proc_get_status($p)['running']) {
                    proc_close($p);
                    unset($procs[$i]);
                } elseif (microtime(true) > $deadline) {
                    proc_terminate($p);
                    proc_close($p);
                    unset($procs[$i]);
                    SelfCheck::log('warning', 'checks: een proces met checks duurde langer dan ' . self::LIMIT . ' s en is gestopt', __FILE__, __LINE__);
                }
            }
            if ($procs) {
                usleep(50000);
            }
        }
    }
}
