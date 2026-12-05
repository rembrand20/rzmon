<?php
declare(strict_types=1);

/**
 * 1.399.0: updatevenster van RzSense en zijn agents (los van UpdateWindow: dat gaat over het pakketbeheer, dnf en apt). Tijdens het bijwerken van een agent (of van RzSense zelf) en 10 minuten daarna geen losse
 * meldingen over wat de update zelf doet: de agent is even stil, zijn bestanden veranderen, de dienst herstart. Een
 * melding wordt uitgesteld, niet weggegooid: is er na het venster nog iets mis, dan komt hij alsnog.
 *
 * Het venster gaat open als RzSense een agent een nieuwe versie aanbiedt, als een agent met een nieuwe versie rapporteert,
 * en (voor alle servers, host 0) als RzSense zelf bijgewerkt is. Het duurt hooguit 30 minuten vanaf het begin: een update
 * die steeds mislukt, houdt de meldingen niet eeuwig tegen.
 */
final class AgentUpdateWindow
{
    /** Na de update nog zo lang stil (seconden) */
    public const AFTER = 600;
    /** Hooguit zo lang vanaf het begin (seconden) */
    public const MAX = 1800;
    private const KEY = 'agent_update_window';

    /** Venster openen of verlengen voor een server (0 = RzSense zelf: alle servers) */
    public static function start(int $hostId, int $secs = self::AFTER, ?int $now = null): void
    {
        $now ??= time();
        try {
            $all = self::read();
            [$first, $until] = $all[$hostId] ?? [0, 0];
            if ($first < $now - 3600) {
                $first = $now;   // een nieuwe update (de vorige is langer dan een uur geleden begonnen)
                $until = 0;
            }
            $all[$hostId] = [$first, min($first + self::MAX, max($until, $now + $secs))];
            // oude vensters opruimen
            $all = array_filter($all, static fn($w) => (int) $w[0] >= $now - 7200);
            save_setting(self::KEY, (string) json_encode($all));
        } catch (Throwable) {
            // een venster mag een rapport nooit laten mislukken
        }
    }

    /**
     * Een update die bij elk rapport opnieuw aangeboden wordt (de Go-agent): het venster één keer per versie openen, niet
     * steeds opnieuw als het bijwerken blijft mislukken
     */
    public static function startOnce(int $hostId, string $version): void
    {
        if (Once::claimFor('agent_update_window_once', $hostId . '|' . $version, 6 * 3600)) {
            self::start($hostId);
        }
    }

    /** Staat het venster open voor deze server (of voor RzSense zelf, $global)? */
    public static function open(?int $hostId, bool $global = true, ?int $now = null): bool
    {
        $now ??= time();
        $all = self::read();
        $in = static fn(int $id): bool => isset($all[$id]) && (int) $all[$id][1] > $now;
        return ($hostId !== null && $hostId > 0 && $in($hostId)) || ($global && $in(0));
    }

    /**
     * Een probleemmelding van een check uitstellen? Op de server die bijgewerkt wordt alles behalve "onbereikbaar" (ping,
     * TCP, HTTP critical: dat doet een agent-update niet); als RzSense zelf bijgewerkt is alleen "onbekend" (de agents
     * konden even niet rapporteren).
     * @param array<string, mixed> $check
     */
    public static function hold(array $check, int $status): bool
    {
        $hid = isset($check['hid']) ? (int) $check['hid'] : (isset($check['host_id']) ? (int) $check['host_id'] : null);
        if ($hid !== null && self::open($hid, false)) {
            return !($status === STATUS_CRIT && in_array((string) ($check['type'] ?? ''), ['ping', 'tcp', 'http'], true));
        }
        return $status === STATUS_UNKNOWN && self::open(null);
    }

    /** Gaat een tekst over RzSense of zijn agent? (een IDS- of logmelding tijdens het venster) */
    public static function aboutAgent(string $text): bool
    {
        return (bool) preg_match('/rzsense|rzmon-agent|rzmon_agent/i', $text);
    }

    /** @return array<int, array{0: int, 1: int}> */
    private static function read(): array
    {
        $all = json_decode((string) setting(self::KEY, ''), true);
        $out = [];
        foreach (is_array($all) ? $all : [] as $id => $w) {
            if (is_array($w) && count($w) === 2) {
                $out[(int) $id] = [(int) $w[0], (int) $w[1]];
            }
        }
        return $out;
    }
}
