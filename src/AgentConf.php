<?php
declare(strict_types=1);

/**
 * 1.401.0: instellingen van de agent per server vanuit RzSense (Agent Manager → ⚙️ Instellingen voor deze server).
 *
 * Alleen gewone instellingen: welke certificaten, welke containers, diepere service-checks, het logbestand voor logins.
 * De veiligheidsgrenzen (IDS_BLOCK, COMMANDS, HEAL, LOG_DIRS_MAX, REMOTE_UPDATE …) blijven altijd op de server: een
 * RzSense die in verkeerde handen valt, kan die niet ruimer zetten. Wat op de server zelf staat, wint altijd.
 * De waarden gaan alleen mee in een versleuteld antwoord ("0 <tab> conf <tab> SLEUTEL <tab> waarde"); de Go-agent
 * (0.47.0) controleert ze opnieuw. De bash-agent (TrueNAS, Home Assistant) gebruikt alleen zijn eigen bestand.
 */
final class AgentConf
{
    /** sleutel => [soort, omschrijving] */
    public const KEYS = [
        'CERTS' => ['certs', 'Certificaten om uit te lezen (bestanden of host:poort)'],
        'CERT_DIRS' => ['paths', 'Mappen waarin de agent naar certificaten zoekt'],
        'CERT_INTERVAL' => ['interval', 'Hoe vaak de certificaten uitlezen (seconden)'],
        'PODMAN' => ['onoff', 'Podman-containers'],
        'DOCKER' => ['onoff', 'Docker-containers'],
        'PODMAN_USERS' => ['users', 'Gebruikers met rootless containers'],
        'SERVICE_DEEP' => ['onoff', 'Diepere service-controle'],
        'AUTH_LOGS' => ['logpaths', 'Logbestand(en) voor logins'],
        'AUTH_SOURCE' => ['source', 'Logins lezen uit'],
    ];

    private const PATH = '#^/[A-Za-z0-9._@+/-]{1,200}$#';
    private const HOSTPORT = '/^[A-Za-z0-9.-]{1,253}:\d{1,5}$/';
    private const USER = '/^[a-z_][a-z0-9_.-]{0,31}$/';

    /**
     * Eén waarde controleren. null = ongeldig. Lege tekst = niet instellen (de agent houdt zijn standaard).
     */
    public static function clean(string $key, string $value): ?string
    {
        if (!isset(self::KEYS[$key])) {
            return null;
        }
        $v = trim((string) preg_replace('/\s+/', ' ', $value));
        if ($v === '') {
            return '';
        }
        $words = explode(' ', $v);
        $path = static fn(string $p): bool => (bool) preg_match(self::PATH, $p) && !str_contains($p, '..') && !str_contains($p, '//');
        $ok = match (self::KEYS[$key][0]) {
            'onoff' => in_array($v, ['0', '1'], true),
            'interval' => ctype_digit($v) && (int) $v >= 300 && (int) $v <= 86400,
            'source' => in_array($v, ['file', 'auto'], true),
            'paths' => count($words) <= 20 && array_filter($words, $path) === $words,
            'logpaths' => count($words) <= 10 && array_filter($words, static fn($p) => $path($p) && str_starts_with($p, '/var/log/')) === $words,
            'certs' => count($words) <= 50 && array_filter($words, static fn($p) => $path($p) || (preg_match(self::HOSTPORT, $p) && (int) substr($p, strrpos($p, ':') + 1) <= 65535)) === $words,
            default => in_array($v, ['auto', 'none'], true) || (count($words) <= 20 && array_filter($words, static fn($u) => (bool) preg_match(self::USER, $u)) === $words),   // users
        };
        return $ok ? $v : null;
    }

    /** @return array<string, string> wat in RzSense voor deze server staat */
    public static function get(int $hostId): array
    {
        $d = json_decode((string) q('SELECT agent_conf FROM hosts WHERE id = ?', [$hostId])->fetchColumn(), true);
        $out = [];
        foreach (is_array($d) ? $d : [] as $k => $v) {
            if (is_string($k) && is_string($v) && ($c = self::clean($k, $v)) !== null && $c !== '') {
                $out[$k] = $c;
            }
        }
        return $out;
    }

    /**
     * Opslaan: sleutel => waarde (leeg = weghalen)
     * @param array<mixed> $in
     * @return array<string, string>|string het nieuwe geheel, of een foutmelding
     */
    public static function save(int $hostId, array $in): array|string
    {
        if (!q("SELECT 1 FROM hosts WHERE id = ? AND mode = 'agent'", [$hostId])->fetchColumn()) {
            return t('Dit kan alleen op een server met de agent');
        }
        $new = [];
        foreach ($in as $k => $v) {
            $k = (string) $k;
            if (!isset(self::KEYS[$k])) {
                continue;
            }
            $c = self::clean($k, is_scalar($v) ? (string) $v : '');
            if ($c === null) {
                return t('{k}: deze waarde kan niet', ['k' => $k]);
            }
            if ($c !== '') {
                $new[$k] = $c;
            }
        }
        q('UPDATE hosts SET agent_conf = ? WHERE id = ?', [$new ? json_encode($new, JSON_UNESCAPED_SLASHES) : null, $hostId]);
        return $new;
    }

    /**
     * Regels voor de agent, alleen in een versleuteld antwoord
     * @return list<string>
     */
    public static function agentLines(int $hostId, bool $secure): array
    {
        if (!$secure) {
            return [];
        }
        $out = [];
        foreach (self::get($hostId) as $k => $v) {
            $out[] = implode("\t", [0, 'conf', $k, $v]);
        }
        return $out;
    }

    /**
     * Voor de Agent Manager: wat in RzSense staat, en welke sleutels op de server zelf staan (die winnen)
     * @return array{values: array<string, string>, local: list<string>, keys: array<string, array{0: string, 1: string}>}
     */
    public static function view(int $hostId): array
    {
        $cfg = AgentAudit::cfg($hostId);
        $local = array_values(array_filter((array) ($cfg['set'] ?? []), static fn($k) => is_string($k) && isset(self::KEYS[$k])));
        return ['values' => self::get($hostId), 'local' => $local, 'keys' => self::KEYS];
    }
}
