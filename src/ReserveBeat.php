<?php

declare(strict_types=1);

/**
 * 1.403.0: de hartslag tussen Active en Standby, zichtbaar gemaakt.
 *
 * De Standby stuurt de Active elke minuut een ondertekend `hello` (los van het kopiëren, met een eigen slot). Elke poging
 * komt hier, met de responstijd of de fout ('out'). De Active bewaart wat hij ontvangt ('in'). Een agent die bij een
 * Standby in stand-by aanklopt (hij bereikte de Active niet), komt hier als 'agent': dat is het tweede signaal dat de
 * Standby nodig heeft om over te nemen. Alles 25 uur bewaard; de tabel is per server (Reserve::LOCAL_TABLES).
 */
final class ReserveBeat
{
    /** Na zoveel minuten zonder antwoord van de Active: de vroege waarschuwing (melding en chip) */
    public const WARN_AFTER = 2;
    private const KEEP_HOURS = 25;

    public static function log(string $side, bool $ok, int $ms = 0, string $note = ''): void
    {
        try {
            q('INSERT INTO reserve_beats (at, side, ok, ms, note) VALUES (?, ?, ?, ?, ?)',
                [now(), $side, $ok ? 1 : 0, max(0, min($ms, 600000)), mb_substr($note, 0, 120)]);
            if (random_int(1, 30) === 1) {
                q('DELETE FROM reserve_beats WHERE at < ?', [date('Y-m-d H:i:s', time() - self::KEEP_HOURS * 3600)]);
            }
        } catch (Throwable) {
            // de tabel komt pas bij de eerste ronde na een update (Installer::ensureSchema)
        }
    }

    /**
     * Op de Standby, na een mislukte hartslag: de vroege waarschuwing, één keer per storing. Een Standby in stand-by is
     * passief en meldt niets; deze melding gaat wel weg (passiveOk), want alleen de Standby merkt dit.
     */
    public static function missed(string $base, string $downSince, string $error): void
    {
        $down = (int) strtotime($downSince);
        if ($down <= 0 || $down > time() - self::WARN_AFTER * 60 || setting('reserve_warn_sent', '') !== '') {
            return;
        }
        save_setting('reserve_warn_sent', now());
        $min = (int) (Reserve::takeoverAfter() / 60);
        Monitor::notifySystem('⚠️ ' . t('Active reageert niet'),
            t('De Standby bereikt {url} sinds {t} niet ({e}). Bereikt ook een agent de Active niet, dan neemt de Standby het werk over na {n} minuten zonder Active.',
                ['url' => $base, 't' => date('H:i', $down), 'e' => $error, 'n' => $min]), STATUS_WARN, 'system', true);
    }

    /** Op de Standby, na een gelukte hartslag: was er gewaarschuwd, dan melden dat de Active weer antwoordt */
    public static function answered(string $base): void
    {
        $sent = (string) setting('reserve_warn_sent', '');
        if ($sent === '') {
            return;
        }
        save_setting('reserve_warn_sent', '');
        Monitor::notifySystem('✅ ' . t('Active reageert weer'),
            t('{url} antwoordt weer (sinds {t} gemist). De Standby heeft niets overgenomen.', ['url' => $base, 't' => date('H:i', (int) strtotime($sent))]),
            STATUS_OK, 'system', true);
    }

    /**
     * Wat de pagina laat zien: 24 uur per kwartier, het laatste uur per minuut, de cijfers, de agents die aanklopten en
     * (op de Standby) waar de beslissing om over te nemen nu staat.
     * @return array<string, mixed>
     */
    public static function view(string $role): array
    {
        $side = $role === 'primary' ? 'in' : 'out';
        $now = time();
        $from = $now - 24 * 3600;
        try {
            $rows = q('SELECT at, ok, ms, note FROM reserve_beats WHERE side = ? AND at >= ? ORDER BY at', [$side, date('Y-m-d H:i:s', $from)])->fetchAll();
            $knock = $role === 'reserve' ? q("SELECT note, COUNT(*) n, MAX(at) last FROM reserve_beats WHERE side = 'agent' AND at >= ? GROUP BY note ORDER BY last DESC LIMIT 20",
                [date('Y-m-d H:i:s', $from)])->fetchAll() : [];
        } catch (Throwable) {
            $rows = $knock = [];
        }
        $out = self::buckets($rows, $now);
        $out['side'] = $side;
        // 1.404.0: voor de ring (de klok van de server, en de laatste poging) en het gesprekslog van het laatste uur
        $out['now'] = date('Y-m-d H:i:s', $now);
        $out['last_at'] = $rows ? (string) end($rows)['at'] : '';
        try {
            $out['log'] = array_map(static fn(array $r): array => ['at' => (string) $r['at'], 'side' => (string) $r['side'], 'ok' => (int) $r['ok'] === 1,
                'ms' => (int) $r['ms'], 'note' => (string) $r['note']],
                q("SELECT at, side, ok, ms, note FROM reserve_beats WHERE side IN (?, 'agent') AND at >= ? ORDER BY at DESC, id DESC LIMIT 90",
                    [$side, date('Y-m-d H:i:s', $now - 3600)])->fetchAll());
        } catch (Throwable) {
            $out['log'] = [];
        }
        $out['agents'] = array_map(static fn(array $k): array => ['name' => (string) $k['note'], 'n' => (int) $k['n'], 'last' => (string) $k['last']], $knock);
        if ($role === 'reserve') {
            $out['steps'] = self::steps();
        }
        return $out;
    }

    /**
     * Per minuut: antwoord (ok), mislukt (fail) of niets. Daarna 96 kwartieren en de laatste 60 minuten.
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public static function buckets(array $rows, int $now): array
    {
        $min = [];   // minuut (unix/60) => ['ok' => bool, 'fail' => bool, 'ms' => int, 'note' => string]
        $first = null;
        $ms = [];
        $lastOk = $lastFail = null;
        foreach ($rows as $r) {
            $t = (int) strtotime((string) $r['at']);
            $m = intdiv($t, 60);
            $first ??= $t;
            $cur = $min[$m] ?? ['ok' => false, 'fail' => false, 'ms' => 0, 'note' => ''];
            if ((int) $r['ok'] === 1) {
                $cur['ok'] = true;
                $cur['ms'] = max($cur['ms'], (int) $r['ms']);
                if ((int) $r['ms'] > 0) {
                    $ms[] = (int) $r['ms'];
                }
                $lastOk = ['at' => (string) $r['at'], 'ms' => (int) $r['ms']];
            } else {
                $cur['fail'] = true;
                $cur['note'] = (string) $r['note'];
                $lastFail = ['at' => (string) $r['at'], 'note' => (string) $r['note']];
            }
            $min[$m] = $cur;
        }
        $nowM = intdiv($now, 60);
        $state = static function (int $m) use ($min, $first): string {
            if ($first === null || $m * 60 + 59 < $first) {
                return 'none';   // van voor de eerste hartslag
            }
            $c = $min[$m] ?? null;
            return $c === null ? 'miss' : ($c['ok'] ? 'ok' : 'fail');
        };
        $hour = [];
        for ($m = $nowM - 59; $m <= $nowM; $m++) {
            $c = $min[$m] ?? null;
            $st = $state($m);
            // de minuut van nu kan nog komen
            $hour[] = ['t' => date('H:i', $m * 60), 's' => $m === $nowM && $st === 'miss' ? 'none' : $st, 'ms' => $c['ms'] ?? 0, 'e' => $c['note'] ?? ''];
        }
        $quarters = [];
        $okM = $failM = $missM = 0;
        $startQ = intdiv($now, 900) - 95;
        for ($q = $startQ; $q < $startQ + 96; $q++) {
            $n = ['ok' => 0, 'fail' => 0, 'miss' => 0];
            $max = 0;
            for ($m = $q * 15; $m < $q * 15 + 15; $m++) {
                if ($m > $nowM || ($m === $nowM && !isset($min[$m]))) {
                    continue;
                }
                $st = $state($m);
                if ($st !== 'none') {
                    $n[$st]++;
                    $max = max($max, $min[$m]['ms'] ?? 0);
                }
            }
            $okM += $n['ok'];
            $failM += $n['fail'];
            $missM += $n['miss'];
            $tot = $n['ok'] + $n['fail'] + $n['miss'];
            $bad = $n['fail'] + $n['miss'];
            $quarters[] = ['t' => date('H:i', $q * 900), 'ok' => $n['ok'], 'bad' => $bad, 'max' => $max,
                's' => $tot === 0 ? 'none' : ($bad === 0 ? 'ok' : ($bad >= max(3, (int) ceil($tot / 2)) ? 'bad' : 'warn'))];
        }
        sort($ms);
        return ['hour' => $hour, 'quarters' => $quarters, 'ok' => $okM, 'fail' => $failM, 'miss' => $missM,
            'avg' => $ms ? (int) round(array_sum($ms) / count($ms)) : 0, 'p95' => $ms ? $ms[(int) floor(0.95 * (count($ms) - 1))] : 0,
            'max' => $ms ? end($ms) : 0, 'last_ok' => $lastOk, 'last_fail' => $lastFail, 'since' => $first !== null ? date('Y-m-d H:i:s', $first) : ''];
    }

    /**
     * Op de Standby: de stappen naar overnemen (en terug), met waar het nu staat.
     * @return array<string, mixed>
     */
    private static function steps(): array
    {
        $down = (string) setting('reserve_primary_down_since', '');
        $downT = (int) strtotime($down);
        $knock = null;
        if ($downT > 0) {
            try {
                $k = q("SELECT COUNT(*) n, MAX(at) last FROM reserve_beats WHERE side = 'agent' AND at >= ?", [$down])->fetch();
                $knock = $k && (int) $k['n'] > 0 ? ['n' => (int) $k['n'], 'last' => (string) $k['last']] : null;
            } catch (Throwable) {
            }
        }
        $back = (int) strtotime((string) setting('reserve_back_since', ''));
        return ['active' => Reserve::active(), 'active_since' => (string) setting('reserve_active_since', ''), 'handover' => setting('reserve_notify', '') === 'handover',
            'down_since' => $down, 'down_s' => $downT > 0 ? time() - $downT : 0, 'need_s' => Reserve::takeoverAfter(), 'after' => Reserve::agentAfter(),
            'knock' => $knock, 'copy' => (int) setting('reserve_snap_at', '0') > 0, 'warn_sent' => (string) setting('reserve_warn_sent', ''),
            'back_s' => $back > 0 ? time() - $back : 0, 'back_need_s' => Reserve::BACK_AFTER * 60];
    }
}
