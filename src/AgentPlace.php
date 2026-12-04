<?php
declare(strict_types=1);

/**
 * 1.392.0: staat een server (met een agent) binnen of buiten je lokale netwerk?
 *
 * Buiten = het IP-adres waarmee de agent rapporteert (of, voor een nieuwe server, het adres dat je bij de server invulde)
 * valt niet in *Lokale netwerken* (Instellingen → Toegang tot RzSense → Inloggen). Dan horen de installatiecommando's en
 * de agent het **externe adres** van RzSense te gebruiken (de Externe URL, anders het beheeradres) en niet het lokale
 * adres, en krijgt de agent het externe adres van de reserve.
 */
final class AgentPlace
{
    /** Het externe adres van RzSense: de Externe URL, anders het beheeradres ('' = niet ingesteld) */
    public static function externalUrl(): string
    {
        foreach ([(string) config('external_url', ''), Https::adminUrl()] as $u) {
            $u = rtrim(trim($u), '/');
            if ($u !== '' && AgentCrypto::validUrl($u)) {
                return $u;
            }
        }
        return '';
    }

    /** Het externe adres van de reserve voor agents buiten je netwerk (Instellingen → Systeem → Reserve-RzSense) */
    public static function reserveExternal(): string
    {
        return rtrim((string) setting('reserve_agent_url_ext', ''), '/');
    }

    /** Valt dit IP-adres buiten de lokale netwerken? null = onbekend (geen geldig IP-adres) */
    public static function outsideIp(string $ip): ?bool
    {
        $ip = trim($ip, '[] ');
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }
        if (ip_in_list($ip, ['127.0.0.0/8', '::1/128'])) {
            return false;
        }
        return !ip_in_list($ip, parse_list((string) setting('trusted_networks', '')));
    }

    /**
     * Het IP-adres van een server: waarmee de agent het laatst rapporteerde, anders het ingevulde adres (een IP-adres,
     * of een naam die we kunnen opzoeken).
     *
     * @param array<string, mixed> $host
     */
    public static function hostIp(array $host): string
    {
        $ip = (string) ($host['agent_ip'] ?? '');
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
        $a = trim((string) ($host['address'] ?? ''), '[] ');
        if ($a === '' || filter_var($a, FILTER_VALIDATE_IP)) {
            return $a;
        }
        if (preg_match('/^[a-z0-9.-]+$/i', $a) && str_contains($a, '.')) {
            $r = @gethostbyname($a);
            return $r !== $a && filter_var($r, FILTER_VALIDATE_IP) ? $r : '';
        }
        return '';
    }

    /**
     * Voor het installatievenster: welke kant (intern of extern) standaard, en waarom.
     * Met een bekend IP-adres van de server telt dat; zonder telt waar jij nu RzSense opent.
     *
     * @param array<string, mixed>|null $host
     * @return array{auto: string, why: string, ip: string, external: string, internal: string, reserve_ext: string}
     */
    public static function info(?array $host): array
    {
        $ext = self::externalUrl();
        $ip = $host ? self::hostIp($host) : '';
        $out = $ip !== '' ? self::outsideIp($ip) : null;
        $why = 'host';
        if ($out === null) {
            $out = self::outsideIp(client_ip());
            $why = 'browser';
        }
        $auto = $out && $ext !== '' ? 'external' : 'internal';
        if ($out && $ext === '') {
            $why = 'no_external';
        } elseif (!$out) {
            $why = $ip !== '' ? 'host_inside' : 'browser_inside';
        }
        return ['auto' => $auto, 'why' => $why, 'ip' => $ip, 'external' => $ext, 'internal' => rtrim((string) config('base_url', ''), '/'),
            'reserve_ext' => self::reserveExternal()];
    }

    /**
     * Advies voor een bestaande agent: hij staat buiten, maar gebruikt (nog) niet het externe adres.
     *
     * @param array<string, mixed> $host
     */
    public static function advise(array $host): ?string
    {
        $ext = self::externalUrl();
        $ip = (string) ($host['agent_ip'] ?? '');
        if ($ext === '' || $ip === '' || self::outsideIp($ip) !== true) {
            return null;
        }
        $cur = rtrim((string) ($host['agent_url'] ?? ''), '/');
        $want = rtrim((string) ($host['agent_url_want'] ?? ''), '/');
        $h = static fn(string $u): string => strtolower((string) parse_url($u, PHP_URL_HOST));
        if (($cur !== '' && $h($cur) === $h($ext)) || ($want !== '' && $h($want) === $h($ext))) {
            return null;
        }
        return $ext;
    }
}
