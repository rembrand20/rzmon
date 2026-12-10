<?php
declare(strict_types=1);

/**
 * 1.417.0: stil tijdens onderhoud. Staat een server in onderhoud (Servers → Onderhoud, of onderhoud voor alles), dan
 * krijgt wat er op die server zelf gebeurt (sudo, processen, bestanden, logregels, logins vanuit je eigen netwerken) geen
 * push: dat ben jij meestal zelf. Het staat gewoon bij IDS, Logs en Meldingen. Wél een push bij echt gevaar: iets van een
 * IP van buiten, ransomware, en alles wat "mogelijk gelukt" is. Na het onderhoud één samenvatting, als er iets stil is
 * gehouden.
 */
final class MaintQuiet
{
    /** Altijd een push, ook tijdens onderhoud */
    public const LOUD_TYPES = ['ransom', 'ransom_mass'];
    private const METRIC = 'maint_muted';

    /** Staat deze server in onderhoud (de server zelf of alles)? */
    public static function active(?int $hid): bool
    {
        if (Monitor::globalMaintenance() !== null) {
            return true;
        }
        return $hid !== null && $hid > 0 && UpdateWindow::maintenance($hid);
    }

    /** Komt dit van buiten (een IP dat niet bij je eigen netwerken hoort)? */
    public static function external(?string $ip): bool
    {
        $ip = trim((string) $ip);
        return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false && !Ids::internalIp($ip);
    }

    /**
     * Een IDS-incident stil houden? Telt hem dan mee voor de samenvatting.
     * @param array<string, mixed> $i rij uit ids_incidents
     */
    public static function incident(array $i): bool
    {
        $hid = (int) ($i['host_id'] ?? 0);
        if (!self::active($hid) || in_array((string) ($i['type'] ?? ''), self::LOUD_TYPES, true) || self::external($i['ip'] ?? null)) {
            return false;
        }
        if (Protect::describe($i)['outcome']['k'] === 'maybe') {
            return false;   // doorgelaten, mogelijk gelukt
        }
        self::count($hid, 'ids');
        return true;
    }

    /** Een logmelding, login of ander bericht over deze server stil houden? Telt hem dan mee (behalve $count = false). */
    public static function hold(?int $hid, ?string $ip, string $what, bool $count = true): bool
    {
        if ($hid === null || $hid <= 0 || !self::active($hid) || self::external($ip)) {
            return false;
        }
        if ($count) {
            self::count($hid, $what);
        }
        return true;
    }

    private static function count(int $hid, string $what): void
    {
        try {
            $d = AgentData::get($hid, self::METRIC) ?? [];
            $d['since'] ??= now();
            $d[$what] = (int) ($d[$what] ?? 0) + 1;
            AgentData::put($hid, self::METRIC, $d);
        } catch (Throwable) {
            // tellen mag een melding nooit laten mislukken
        }
    }

    /**
     * Wat er nu stil gehouden wordt (voor de IDS-pagina): servers in onderhoud met hun tellers
     * @return list<array{host_id: int, host: string, ids: int, logs: int, login: int, since: string}>
     */
    public static function current(): array
    {
        $out = [];
        foreach (q("SELECT d.host_id, d.value, h.name FROM agent_data d JOIN hosts h ON h.id = d.host_id WHERE d.metric = ? ORDER BY h.name", [self::METRIC])->fetchAll() as $r) {
            $d = json_decode((string) $r['value'], true);
            if (!is_array($d) || !self::active((int) $r['host_id'])) {
                continue;
            }
            $out[] = ['host_id' => (int) $r['host_id'], 'host' => (string) $r['name'], 'ids' => (int) ($d['ids'] ?? 0), 'logs' => (int) ($d['logs'] ?? 0),
                'login' => (int) ($d['login'] ?? 0), 'since' => (string) ($d['since'] ?? '')];
        }
        return $out;
    }

    /** Cron: is het onderhoud voorbij? Dan één samenvatting per server en de tellers weg. */
    public static function cron(): ?string
    {
        $sent = 0;
        foreach (q("SELECT d.host_id, d.value, h.name FROM agent_data d JOIN hosts h ON h.id = d.host_id WHERE d.metric = ?", [self::METRIC])->fetchAll() as $r) {
            $hid = (int) $r['host_id'];
            if (self::active($hid)) {
                continue;
            }
            AgentData::put($hid, self::METRIC, null);
            $d = json_decode((string) $r['value'], true);
            if (!is_array($d)) {
                continue;
            }
            [$ids, $logs, $login] = [(int) ($d['ids'] ?? 0), (int) ($d['logs'] ?? 0), (int) ($d['login'] ?? 0)];
            if ($ids + $logs + $login === 0) {
                continue;
            }
            I18n::forNotify(static function () use ($r, $ids, $logs, $login): void {
                $msg = self::summary((string) $r['name'], $ids, $logs, $login);
                if ($msg === null) {
                    return;
                }
                // Via dezelfde pushdiensten als de IDS-meldingen (gewone prioriteit, niets te bevestigen)
                $n = Notify::send($msg[0], $msg[1], ['channels' => ['pushover' => IdsPush::via('classic'), 'webpush' => IdsPush::via('web'), 'email' => false, 'webhook' => false],
                    'status' => STATUS_OK, 'event' => 'info', 'anchor' => '#ids', 'prio' => 0, 'host' => (string) $r['name'], 'host_id' => (int) $r['host_id']]);
                q("INSERT INTO alerts (check_id, host_id, status, title, message, sent_ok, chat_ok, kind) VALUES (NULL, ?, ?, ?, ?, ?, ?, 'ids')",
                    [(int) $r['host_id'], STATUS_OK, mb_substr($msg[0], 0, 250), mb_substr($msg[1] . Notify::errText($n['errors']), 0, 1000), $n['push'] ? 1 : 0, Notify::flag($n['chat'])]);
            });
            $sent++;
        }
        return $sent ? "onderhoud voorbij: $sent samenvatting(en)" : null;
    }

    /**
     * De tekst van de samenvatting, of null als er niets stil gehouden is
     * @return array{0: string, 1: string}|null
     */
    public static function summary(string $host, int $ids, int $logs, int $login): ?array
    {
        if ($ids + $logs + $login === 0) {
            return null;
        }
        $parts = array_values(array_filter([
            $ids ? t('{n} IDS-melding(en)', ['n' => $ids]) : null,
            $logs ? t('{n} logmelding(en)', ['n' => $logs]) : null,
            $login ? t('{n} login(s) vanuit je eigen netwerk', ['n' => $login]) : null,
        ]));
        return ['🔧 ' . t('Onderhoud van {host} voorbij', ['host' => $host]),
            t('Tijdens het onderhoud stil gehouden: {list}. Niets van buiten: dat had je meteen gehoord. Alles staat bij IDS, Logs en Meldingen.', ['list' => implode(', ', $parts)])];
    }
}
