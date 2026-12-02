<?php
declare(strict_types=1);

/**
 * 1.383.0: ruiscontrole. Elke nacht (in de ronde van Advies, vanaf 4:30) kijkt RzSense naar de meldingen van de laatste
 * 7 dagen: hoe vaak, hoe lang, vanzelf weer goed, en rond hetzelfde tijdstip? Per lawaaimaker de kleinste ingreep die
 * werkt. Dit bouwt op wat er al was (SelfTune, Advice, Smart) en maakt niets dubbel:
 *
 *  - kort en willekeurig → melden na N (SelfTune::noise, nu ruimer: 80% binnen de grens voor "kort", standaard 15 min);
 *  - rond hetzelfde tijdstip, een meetwaarde die te hoog was (warnings) → de check naar slim met vangnet (Smart leert per
 *    uur van de week): 'tsmart';
 *  - rond hetzelfde tijdstip, critical (onbereikbaar, back-up) of geen meetwaarde → een stil venster voor alleen die check: 'twin'.
 *    Is het na het venster nog mis, dan komt de melding alsnog (onderhoud houdt notified_status vast);
 *  - een warning die steeds net boven een vaste drempel komt en vanzelf weer goed is → de warning iets hoger: 'value'
 *    (hooguit 10% per week, nooit tot critical; critical blijft hoe het was);
 *  - meldingen zonder check (systeem, info, logbewaking, IDS, beveiliging): dezelfde melding binnen X minuten telt als
 *    één (damp); een melding die in een week vaak terugkomt krijgt een langere pauze.
 *
 * De eerste week (proefweek, vanaf de eerste nacht) alleen voorstellen bij Advies; daarna zelf toepassen, met een
 * ℹ️-melding en een regel in het logboek (terug te zetten). De regels van SelfTune gelden: schakelaars, per check, hooguit
 * één aanpassing per check per week, en een teruggedraaide check stelt RzSense niet meer zelf in.
 */
final class Noise
{
    public const WIN_MARK = '🤫';
    private const WEEK = 7 * 86400;
    private const SPAN = 30;          // minuten rond hetzelfde tijdstip (±)
    private const MAX_COOLDOWN = 360; // langste pauze voor een terugkerende melding zonder check (minuten)

    /** Wanneer een storing "kort" is: zoveel seconden (instelling noise_short_min, 5–60 minuten) */
    public static function shortSec(): int
    {
        return max(5, min(60, (int) setting('noise_short_min', '15'))) * 60;
    }

    /** Pauze voor dezelfde melding zonder check (minuten, 0 = uit) */
    public static function dampMin(): int
    {
        $n = (int) setting('notify_damp_min', '15');
        return $n <= 0 ? 0 : min(120, $n);
    }

    /** Einde van de proefweek van de ruiscontrole (begint bij de eerste nacht) */
    public static function trialUntil(): int
    {
        $t = (int) setting('noise2_trial_until', '0');
        if ($t <= 0) {
            $t = time() + self::WEEK;
            save_setting('noise2_trial_until', (string) $t);
        }
        return $t;
    }

    public static function inTrial(): bool
    {
        return self::trialUntil() > time();
    }

    // ------------------------------------------------------------------ rond hetzelfde tijdstip

    /**
     * Komen de storingen steeds rond hetzelfde tijdstip? Minstens 3 storingen op 3 verschillende dagen, en 70% ervan binnen
     * een half uur van hetzelfde moment van de dag. Dan het venster dat ze dekt.
     * @param list<array{0: int, 1: int}> $eps [begin, duur in seconden]
     * @return array{start: string, minutes: int, times: int, of: int, days: int}|null
     */
    public static function cluster(array $eps): ?array
    {
        if (count($eps) < 3) {
            return null;
        }
        $mod = static fn(int $t): int => (int) date('G', $t) * 60 + (int) date('i', $t);
        $dist = static fn(int $a, int $b): int => min(abs($a - $b), 1440 - abs($a - $b));
        $best = null;
        foreach ($eps as [$t]) {
            $c = $mod($t);
            $in = array_values(array_filter($eps, static fn($e) => $dist($mod($e[0]), $c) <= self::SPAN));
            if ($best === null || count($in) > count($best[1])) {
                $best = [$c, $in];
            }
        }
        [$c, $in] = $best;
        $days = count(array_unique(array_map(static fn($e) => date('Y-m-d', $e[0]), $in)));
        if (count($in) < 3 || $days < 3 || count($in) / count($eps) < 0.7) {
            return null;
        }
        // Begin en einde ten opzichte van het midden (over middernacht heen)
        $lo = PHP_INT_MAX;
        $hi = PHP_INT_MIN;
        foreach ($in as [$t, $dur]) {
            $off = $mod($t) - $c;
            $off = $off > 720 ? $off - 1440 : ($off < -720 ? $off + 1440 : $off);
            $lo = min($lo, $off);
            $hi = max($hi, $off + (int) ceil($dur / 60));
        }
        $start = (($c + $lo - 5) % 1440 + 1440) % 1440;
        $start -= $start % 5;
        $minutes = max(15, min(120, (int) (ceil(($hi - $lo + 15) / 5) * 5)));
        return ['start' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60), 'minutes' => $minutes, 'times' => count($in), 'of' => count($eps), 'days' => $days];
    }

    // ------------------------------------------------------------------ voorstellen

    /**
     * De voorstellen van de ruiscontrole: [soort, check, vingerafdruk, gegevens]
     * @param array<int, list<array{0: int, 1: int}>> $eps storingen per check (7 dagen, afgerond)
     * @return list<array{0: string, 1: int, 2: string, 3: array<string, mixed>}>
     */
    public static function proposals(array $eps): array
    {
        $alerts = q('SELECT check_id, COUNT(*) FROM alerts WHERE check_id IS NOT NULL AND status <> ? AND created_at >= NOW() - INTERVAL 7 DAY GROUP BY check_id HAVING COUNT(*) >= 3', [STATUS_OK])->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!$alerts) {
            return [];
        }
        $out = [];
        $checks = q('SELECT c.*, h.name AS host FROM checks c JOIN hosts h ON h.id = c.host_id WHERE c.enabled = 1 AND c.info_only = 0 AND c.self_tune = 1')->fetchAll(PDO::FETCH_UNIQUE);
        foreach ($alerts as $id => $n) {
            $c = $checks[$id] ?? null;
            if (!$c) {
                continue;
            }
            $c['id'] = (int) $id;
            $list = $eps[$id] ?? [];
            $cl = self::cluster($list);
            // Slim helpt alleen bij een meetwaarde die te hoog was (warnings). Was het critical (onbereikbaar, kapot), dan een
            // stil venster, ook bij een check met een meetwaarde (een ping die 's nachts wegvalt).
            $crit = $cl !== null && (int) q('SELECT COUNT(*) FROM status_changes WHERE check_id = ? AND from_status = ? AND to_status = ? AND created_at >= NOW() - INTERVAL 7 DAY',
                [$id, STATUS_OK, STATUS_CRIT])->fetchColumn() * 2 >= count($list);
            $smart = Smart::eligible($c) && !$crit;
            if ($cl !== null && $smart && $c['thresh_mode'] === 'manual') {
                $out[] = ['tsmart', (int) $id, 'guard', ['alerts' => (int) $n] + $cl];
                continue;
            }
            if ($cl !== null && $smart) {
                continue;   // leert al per uur (slim): niets dubbel
            }
            if ($cl !== null && !self::covered((int) $id, (int) $c['host_id'], $cl['start'])) {
                $out[] = ['twin', (int) $id, $cl['start'] . '|' . $cl['minutes'], ['alerts' => (int) $n] + $cl];
                continue;
            }
            if ($cl === null && $c['thresh_mode'] === 'manual' && ($v = self::valueFor($c)) !== null) {
                $out[] = ['value', (int) $id, 'w' . $v['to'], ['alerts' => (int) $n] + $v];
            }
        }
        return $out;
    }

    /** Valt dit tijdstip al in een vast venster van deze check of zijn server? */
    private static function covered(int $checkId, int $hostId, string $start): bool
    {
        [$h, $m] = array_map('intval', explode(':', $start));
        $ts = (int) strtotime(date('Y-m-d') . sprintf(' %02d:%02d:00', $h, $m)) + 600;
        return Advice::windowFor($checkId, $hostId, $ts) !== null;
    }

    /**
     * Een warning die steeds net boven de vaste drempel komt: minstens 3 warnings in 7 dagen, nooit critical, elke keer
     * vanzelf weer goed, en 80% van de pieken hooguit 10% boven de warning. Dan de warning net boven die pieken (hooguit
     * 10% hoger, en altijd onder critical). Alleen als hoger = erger (critical boven warning).
     * @param array<string, mixed> $c
     * @return array{from: float, to: float, peaks: int, near: int, crit: float}|null
     */
    public static function valueFor(array $c): ?array
    {
        if (!is_numeric($c['warn_threshold'] ?? null) || !is_numeric($c['crit_threshold'] ?? null)) {
            return null;
        }
        $w = (float) $c['warn_threshold'];
        $cr = (float) $c['crit_threshold'];
        if ($w <= 0 || $cr <= $w) {
            return null;
        }
        $peaks = [];
        $cur = null;
        foreach (q('SELECT status, value FROM results WHERE check_id = ? AND created_at >= NOW() - INTERVAL 7 DAY ORDER BY id', [$c['id']]) as $r) {
            $st = (int) $r['status'];
            if ($st === STATUS_CRIT) {
                return null;   // ook echt critical geweest: daar blijven we van af
            }
            if ($st === STATUS_WARN && is_numeric($r['value'])) {
                $cur = max($cur ?? (float) $r['value'], (float) $r['value']);
            } elseif ($st === STATUS_OK && $cur !== null) {
                $peaks[] = $cur;
                $cur = null;
            }
        }
        if ($cur !== null || count($peaks) < 3) {
            return null;   // nog bezig, of te weinig
        }
        $near = array_values(array_filter($peaks, static fn($p) => $p <= $w * 1.10));
        if (count($near) / count($peaks) < 0.8) {
            return null;
        }
        $to = min(max($near) * 1.02, $w * 1.10, $w + ($cr - $w) * 0.6);
        $to = self::nice($to, $w);
        if ($to <= $w || $to >= $cr) {
            return null;
        }
        return ['from' => $w, 'to' => $to, 'peaks' => count($peaks), 'near' => count($near), 'crit' => $cr];
    }

    /** Een nette waarde net boven $v (hele getallen bij grotere waarden) */
    private static function nice(float $v, float $from): float
    {
        $step = $from >= 20 ? 1.0 : ($from >= 2 ? 0.1 : 0.01);
        return round(ceil($v / $step) * $step, 2);
    }

    // ------------------------------------------------------------------ toepassen

    /** Na de proefweek: de open voorstellen van de ruiscontrole zelf toepassen (als de check het mag) */
    public static function autoApply(): void
    {
        if (self::inTrial()) {
            return;
        }
        $kind = ['tsmart' => 'thresh', 'twin' => 'noise', 'value' => 'value'];
        foreach (q("SELECT * FROM advice WHERE kind IN ('tsmart', 'twin', 'value') AND state = 'open'")->fetchAll() as $a) {
            if (!SelfTune::allowed((int) $a['ref_id'], $kind[$a['kind']])) {
                continue;
            }
            try {
                self::apply($a, true);
                q("UPDATE advice SET state = 'applied', decided_at = ? WHERE id = ?", [now(), $a['id']]);
            } catch (Throwable $e) {
                error_log('RzSense ruiscontrole: ' . $e->getMessage());
            }
        }
    }

    /**
     * Eén voorstel uitvoeren (met de knop Toepassen, of zelf na de proefweek)
     * @param array<string, mixed> $a een rij uit advice
     */
    public static function apply(array $a, bool $auto): string
    {
        $id = (int) $a['ref_id'];
        $d = json_decode((string) $a['data'], true) ?: [];
        $before = ChangeLog::checkRow($id);
        if (!$before) {
            throw new InvalidArgumentException(t('Deze check bestaat niet meer'));
        }
        $host = (string) $before['_host'];
        $name = (string) $before['name'];
        $why = t('{t} van de {o} storingen in 7 dagen begonnen rond {s}', ['t' => (int) ($d['times'] ?? 0), 'o' => (int) ($d['of'] ?? 0), 's' => (string) ($d['start'] ?? '?')]);
        switch ($a['kind']) {
            case 'tsmart':
                $guard = is_numeric($before['guard_threshold'] ?? null) ? (float) $before['guard_threshold'] : Smart::guardDefault($before);
                q("UPDATE checks SET thresh_mode = 'guard', guard_threshold = ? WHERE id = ?", [$guard, $id]);
                $label = '🧠 ' . t('Slim met vangnet tegen ruis: {c} op {h}', ['c' => $name, 'h' => $host]);
                $msg = t('{c}: slim met vangnet. {w}; slim leert per uur wat normaal is, dus dat moment geeft geen melding meer. Critical blijft komen.', ['c' => $name, 'w' => $why]);
                ChangeLog::record('check', $id, 'update', $label, $before, ChangeLog::checkRow($id), $auto);
                break;
            case 'twin':
                q('INSERT INTO maint_windows (scope, ref_id, dow, start, minutes, reason, created_at) VALUES (?, ?, 0, ?, ?, ?, ?)',
                    ['check', $id, (string) $d['start'], (int) $d['minutes'], self::WIN_MARK . ' ' . t('ruiscontrole: storing die steeds rond dit tijdstip vanzelf herstelde'), now()]);
                $wid = (int) db()->lastInsertId();
                Advice::resetWindows();
                $label = self::WIN_MARK . ' ' . t('Stil venster tegen ruis: {c} op {h}, elke dag {s} ({m} min)', ['c' => $name, 'h' => $host, 's' => $d['start'], 'm' => (int) $d['minutes']]);
                ChangeLog::record('window', $wid, 'create', $label, null, ['check' => $id], $auto);
                $msg = t('{c}: elke dag van {s} een stil venster van {m} minuten. {w}. Is het daarna nog mis, dan krijg je de melding alsnog.',
                    ['c' => $name, 's' => $d['start'], 'm' => (int) $d['minutes'], 'w' => $why]);
                break;
            case 'value':
                $to = (float) $d['to'];
                $cr = is_numeric($before['crit_threshold'] ?? null) ? (float) $before['crit_threshold'] : null;
                if ($cr === null || $to >= $cr) {
                    throw new InvalidArgumentException(t('De warning zou niet meer onder critical liggen'));
                }
                q('UPDATE checks SET warn_threshold = ? WHERE id = ?', [$to, $id]);
                $label = '🎚️ ' . t('Warning-drempel iets hoger tegen ruis: {c} op {h} ({f} → {t})', ['c' => $name, 'h' => $host, 'f' => Smart::fmt($d['from']), 't' => Smart::fmt($to)]);
                ChangeLog::record('check', $id, 'update', $label, $before, ChangeLog::checkRow($id), $auto);
                $msg = t('{c}: warning vanaf {t} (was {f}). {n} van de {p} warnings in 7 dagen kwamen net boven de drempel en waren vanzelf weer goed. Critical blijft {k}.',
                    ['c' => $name, 't' => Smart::fmt($to), 'f' => Smart::fmt($d['from']), 'n' => (int) $d['near'], 'p' => (int) $d['peaks'], 'k' => Smart::fmt($d['crit'])]);
                break;
            default:
                throw new InvalidArgumentException(t('Onbekend voorstel'));
        }
        if ($auto) {
            SelfTune::mark($id);
            Monitor::sysInfo('alert_auto', (int) $before['host_id'], $host, 'ℹ️ INFO: ' . $host, static fn() => '🤫 ' . $msg . ' ' . t('Terugzetten kan in het wijzigingslogboek.'));
        }
        return $msg;
    }

    /**
     * Tekst bij een voorstel (Advies)
     * @param array<string, mixed> $d
     */
    public static function text(string $kind, array $d): string
    {
        $why = t('{t} van de {o} storingen in 7 dagen begonnen rond {s}', ['t' => (int) ($d['times'] ?? 0), 'o' => (int) ($d['of'] ?? 0), 's' => (string) ($d['start'] ?? '?')]);
        return match ($kind) {
            'tsmart' => t('Slim met vangnet: {w}. Slim leert per uur wat normaal is; critical blijft komen.', ['w' => $why]),
            'twin' => t('Stil venster elke dag {s} ({m} min): {w}, en herstelde vanzelf. Is het daarna nog mis, dan krijg je de melding alsnog.',
                ['s' => (string) ($d['start'] ?? ''), 'm' => (int) ($d['minutes'] ?? 0), 'w' => $why]),
            'value' => t('Warning vanaf {t} (nu {f}): {n} van de {p} warnings kwamen net boven de drempel en waren vanzelf weer goed. Critical blijft {k}.',
                ['t' => Smart::fmt($d['to'] ?? 0), 'f' => Smart::fmt($d['from'] ?? 0), 'n' => (int) ($d['near'] ?? 0), 'p' => (int) ($d['peaks'] ?? 0), 'k' => Smart::fmt($d['crit'] ?? 0)]),
            default => '',
        };
    }

    // ------------------------------------------------------------------ meldingen zonder check

    /**
     * Dezelfde melding zonder check (zelfde soort, titel en tekst; getallen tellen niet mee) binnen de pauze: niet nog eens
     * versturen. Elke melding komt in noise_log (voor de weekcijfers). @return bool true = dempen (niet versturen)
     */
    public static function damp(string $key, string $title, string $event): bool
    {
        $base = self::dampMin();
        if ($base === 0) {
            return false;
        }
        try {
            $k = sha1($key);
            $cool = (int) (q('SELECT cooldown FROM noise_keys WHERE k = ?', [$k])->fetchColumn() ?: $base);
            $last = q('SELECT MAX(at) FROM noise_log WHERE k = ? AND damped = 0 AND at >= NOW() - INTERVAL ? MINUTE', [$k, $cool])->fetchColumn();
            $damped = $last !== null && $last !== false;
            q('INSERT INTO noise_log (k, label, event, damped, at) VALUES (?, ?, ?, ?, ?)', [$k, mb_substr($title, 0, 200), mb_substr($event, 0, 32), $damped ? 1 : 0, now()]);
            return $damped;
        } catch (Throwable) {
            return false;   // dempen mag een melding nooit tegenhouden door een fout
        }
    }

    /** De sleutel voor dempen: soort, titel en tekst, zonder getallen (tijden, aantallen) */
    public static function key(string $kind, string $title, string $message): string
    {
        return $kind . '|' . $title . '|' . preg_replace('/\d+/', '#', mb_substr($message, 0, 300));
    }

    /**
     * 's Nachts: een melding zonder check die in 7 dagen 5 keer of vaker verstuurd werd, krijgt een langere pauze (het
     * dubbele, 60 minuten tot 6 uur); een die rustig is geworden weer de gewone. In de proefweek alleen tellen.
     */
    public static function nightly(): void
    {
        q('DELETE FROM noise_log WHERE at < NOW() - INTERVAL 14 DAY');
        $base = self::dampMin();
        if ($base === 0) {
            return;
        }
        $sent = q('SELECT k, SUM(damped = 0) FROM noise_log WHERE at >= NOW() - INTERVAL 7 DAY GROUP BY k')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (q('SELECT k, cooldown FROM noise_keys')->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $cool) {
            if ((int) ($sent[$k] ?? 0) < 2) {
                q('DELETE FROM noise_keys WHERE k = ?', [$k]);
            }
        }
        if (self::inTrial() || setting('self_tune', '1') !== '1' || setting('noise_auto', '1') !== '1') {
            return;
        }
        foreach ($sent as $k => $n) {
            if ((int) $n < 5) {
                continue;
            }
            $cur = (int) (q('SELECT cooldown FROM noise_keys WHERE k = ?', [$k])->fetchColumn() ?: $base);
            $new = min(self::MAX_COOLDOWN, max(60, $cur * 2));
            q('INSERT INTO noise_keys (k, cooldown, set_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE cooldown = VALUES(cooldown), set_at = VALUES(set_at)', [$k, $new, now()]);
        }
    }

    // ------------------------------------------------------------------ weekoverzicht

    /**
     * Ruis deze week: de grootste lawaaimakers (checks en meldingen zonder check), wat RzSense eraan deed of voorstelt, en
     * de totalen.
     * @param array<int, list<array{0: int, 1: int}>>|null $eps
     * @return array<string, mixed>
     */
    public static function week(?array $eps = null): array
    {
        $eps ??= Advice::episodes(7);
        $short = self::shortSec();
        $rows = [];
        foreach (q('SELECT a.check_id, COUNT(*) AS n, c.name, h.name AS host FROM alerts a JOIN checks c ON c.id = a.check_id JOIN hosts h ON h.id = c.host_id
                    WHERE a.status <> ? AND a.created_at >= NOW() - INTERVAL 7 DAY GROUP BY a.check_id, c.name, h.name ORDER BY n DESC LIMIT 10', [STATUS_OK]) as $r) {
            $id = (int) $r['check_id'];
            $list = $eps[$id] ?? [];
            $cl = self::cluster($list);
            $did = q("SELECT label FROM change_log WHERE auto = 1 AND undone_at IS NULL AND at >= NOW() - INTERVAL 7 DAY
                      AND ((kind = 'check' AND ref_id = ?) OR (kind = 'window' AND after_data = ?)) ORDER BY at DESC LIMIT 1", [$id, json_encode(['check' => $id])])->fetchColumn();
            $open = q("SELECT kind, data FROM advice WHERE ref_id = ? AND state = 'open' AND kind IN ('noise', 'fails', 'tsmart', 'twin', 'value') ORDER BY created_at DESC LIMIT 1", [$id])->fetch();
            $rows[] = ['src' => 'check', 'id' => $id, 'label' => $r['host'] . ' – ' . $r['name'], 'n' => (int) $r['n'], 'episodes' => count($list),
                'short' => count(array_filter($list, static fn($e) => $e[1] <= $short)), 'at' => $cl['start'] ?? null,
                'did' => $did !== false ? (string) $did : null, 'plan' => $open ? self::planText((string) $open['kind'], json_decode((string) $open['data'], true) ?: []) : null];
        }
        foreach (q('SELECT k, MAX(label) AS label, MAX(event) AS event, SUM(damped = 0) AS sent, SUM(damped) AS damped, COUNT(*) AS n FROM noise_log
                    WHERE at >= NOW() - INTERVAL 7 DAY GROUP BY k HAVING n >= 3 ORDER BY n DESC LIMIT 10') as $r) {
            $cool = q('SELECT cooldown FROM noise_keys WHERE k = ?', [$r['k']])->fetchColumn();
            $rows[] = ['src' => 'event', 'label' => (string) $r['label'], 'n' => (int) $r['n'], 'sent' => (int) $r['sent'], 'damped' => (int) $r['damped'],
                'did' => $cool ? t('pauze van {m} minuten tussen dezelfde melding', ['m' => (int) $cool]) : null, 'plan' => null];
        }
        usort($rows, static fn($a, $b) => $b['n'] <=> $a['n']);
        return ['rows' => array_slice($rows, 0, 10),
            'alerts' => (int) q('SELECT COUNT(*) FROM alerts WHERE status <> ? AND created_at >= NOW() - INTERVAL 7 DAY', [STATUS_OK])->fetchColumn(),
            'damped' => (int) q('SELECT COUNT(*) FROM noise_log WHERE damped = 1 AND at >= NOW() - INTERVAL 7 DAY')->fetchColumn(),
            'changes' => (int) q("SELECT COUNT(*) FROM change_log WHERE auto = 1 AND undone_at IS NULL AND kind IN ('check', 'window') AND at >= NOW() - INTERVAL 7 DAY")->fetchColumn(),
            'open' => (int) q("SELECT COUNT(*) FROM advice WHERE state = 'open' AND kind IN ('noise', 'fails', 'tsmart', 'twin', 'value', 'maint')")->fetchColumn(),
            'trial' => self::inTrial(), 'trial_until' => date('Y-m-d H:i:s', self::trialUntil()), 'short_min' => intdiv($short, 60), 'damp_min' => self::dampMin(),
            'last' => setting('advice_day', '')];
    }

    /** @param array<string, mixed> $d */
    private static function planText(string $kind, array $d): string
    {
        return match ($kind) {
            'noise', 'fails' => t('voorstel: melden na {n}', ['n' => (int) ($d['n'] ?? 0)]),
            'tsmart' => t('voorstel: slim met vangnet'),
            'twin' => t('voorstel: stil venster {s} ({m} min)', ['s' => (string) ($d['start'] ?? ''), 'm' => (int) ($d['minutes'] ?? 0)]),
            'value' => t('voorstel: warning vanaf {t}', ['t' => Smart::fmt($d['to'] ?? 0)]),
            default => '',
        };
    }
}
