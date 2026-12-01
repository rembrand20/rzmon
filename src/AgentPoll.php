<?php
declare(strict_types=1);

/**
 * 1.378.0 (Go-agent 0.40.0): snel vragen. De Go-agent (daemon op Linux, service op Windows) vraagt elke paar seconden
 * met een heel klein, versleuteld verzoek of er iets klaarstaat. Zo ja, dan stuurt hij meteen een rapport in plaats van
 * bij de volgende minuut, en krijgt hij in het antwoord wat er klaarstond (de gewone weg).
 *
 * Bewust licht: geen rapport, geen agent_seen, alleen het tijdstip van het laatste vragen (hosts.agent_poll). Klaar staat:
 * - een andere testlijst dan de agent heeft (checks, instellingen, opdrachten die via de testlijst gaan);
 * - bijwerken dat je met de knop vroeg en dat nog niet gestuurd is;
 * - herstelcommando's die klaarstaan.
 */
final class AgentPoll
{
    /** Standaard zo vaak vragen (seconden); de instelling agent_poll_sec, 0 = uit */
    public const DEFAULT_SEC = 15;

    /** Hoe vaak de agent mag vragen (seconden, 0 = niet) */
    public static function interval(): int
    {
        $n = (int) setting('agent_poll_sec', (string) self::DEFAULT_SEC);
        return $n <= 0 ? 0 : max(5, min(600, $n));
    }

    /**
     * Het antwoord op een vraag van de agent.
     * @param array<string, mixed> $host
     * @param array<string, mixed> $in
     * @return array{ok: bool, poll: int, go: bool, why: string}
     */
    public static function answer(array $host, array $in): array
    {
        $id = (int) $host['id'];
        q('UPDATE hosts SET agent_poll = ? WHERE id = ?', [now(), $id]);
        return ['ok' => true, 'poll' => 1, 'go' => ($why = self::pending($id, (string) ($in['tests_rev'] ?? ''))) !== '', 'why' => $why];
    }

    /** Wat er klaarstaat voor deze server ('' = niets) */
    public static function pending(int $hostId, string $testsRev): string
    {
        if (preg_match('/^[0-9a-f]{12}$/', $testsRev) && $testsRev !== agent_tests_rev($hostId, true)) {
            return 'testlijst';
        }
        $h = q('SELECT agent_update_req, agent_update_sent FROM hosts WHERE id = ?', [$hostId])->fetch();
        if ($h && $h['agent_update_req'] !== null && $h['agent_update_sent'] === null && !Reserve::active()) {
            return 'bijwerken';
        }
        if (Heal::runList($hostId)) {
            return 'herstellen';
        }
        if (q('SELECT 1 FROM hosts WHERE id = ? AND go_cleanup_req IS NOT NULL AND go_solo IS NULL', [$hostId])->fetchColumn()) {
            return 'opruimen';   // 1.381.0: de knop Bash-agent opruimen
        }
        if (AgentDaemon::testRequested($hostId)) {
            return 'verbindingstest';   // 1.379.0: knop Nu testen
        }
        return '';
    }
}
