<?php
declare(strict_types=1);

/**
 * 1.431.0: de publieke adressen van je eigen netwerk, voor een Standby buiten dat netwerk.
 *
 * Bereiken je agents de Standby via internet, dan ziet die niet hun LAN-adres maar het publieke IP van je verbinding.
 * Het IP-slot (per server de bekende adressen) zou ze dan weigeren. Deze lijst, ingesteld op de Active en met de kopie
 * mee naar de Standby, zegt: "zo zien mijn agents eruit van buiten". Alleen de Standby gebruikt hem, en alleen voor een
 * agent die zich al met zijn eigen sleutel heeft aangemeld; het IP-slot op de Active blijft per server.
 *
 * Per regel: een IP-adres, een netwerk (CIDR) of een naam (DDNS, bv. thuis.voorbeeld.nl); een naam wordt opgezocht en
 * hooguit vijf minuten onthouden, zodat een wisselend IP vanzelf meegaat.
 */
final class ReservePub
{
    public const MAX = 20;
    private const TTL = 300;
    /** @var (Closure(string): list<string>)|null alleen voor de tests */
    public static ?Closure $resolver = null;
    /** @var array<string, array{ips: list<string>, at: int}> */
    private static array $mem = [];

    /** @return list<string> */
    public static function entries(): array
    {
        return array_slice(parse_list((string) setting('standby_pub', '')), 0, self::MAX);
    }

    /** Eén regel controleren: null = goed, anders de reden */
    public static function check(string $e): ?string
    {
        if (filter_var($e, FILTER_VALIDATE_IP)) {
            return null;
        }
        if (str_contains($e, '/')) {
            [$net, $bits] = explode('/', $e, 2);
            $max = filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : (filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 0);
            return $max > 0 && ctype_digit($bits) && (int) $bits >= ($max === 32 ? 8 : 16) && (int) $bits <= $max ? null
                : t('{e}: geen geldig netwerk (bv. 203.0.113.0/29)', ['e' => $e]);
        }
        return valid_domain($e) && !str_starts_with($e, '*.') ? null : t('{e}: geen IP-adres, netwerk of naam', ['e' => $e]);
    }

    /** Opslaan (op de Active); null = gelukt, anders de reden */
    public static function save(string $text, string $by): ?string
    {
        $list = array_values(array_unique(array_map('strtolower', parse_list($text))));
        if (count($list) > self::MAX) {
            return t('Hooguit {n} adressen', ['n' => self::MAX]);
        }
        foreach ($list as $e) {
            if (($err = self::check($e)) !== null) {
                return $err;
            }
        }
        $new = implode("\n", $list);
        if ($new !== (string) setting('standby_pub', '')) {
            save_setting('standby_pub', $new);
            AgentCommands::audit($by, 'Standby: publieke adressen van je netwerk', $new === '' ? '(leeg)' : implode(', ', $list));
        }
        return null;
    }

    /**
     * De IP-adressen van een naam (onthouden, ook als er niets uitkomt)
     * @return list<string>
     */
    public static function resolve(string $name): array
    {
        $hit = self::$mem[$name] ?? null;
        if ($hit !== null && $hit['at'] > time() - self::TTL) {
            return $hit['ips'];
        }
        if (self::$resolver !== null) {
            $ips = (self::$resolver)($name);
        } else {
            $ips = gethostbynamel($name) ?: [];
            foreach (@dns_get_record($name, DNS_AAAA) ?: [] as $r) {
                if (isset($r['ipv6'])) {
                    $ips[] = (string) $r['ipv6'];
                }
            }
        }
        $ips = array_slice(array_filter(array_unique($ips), static fn($ip) => (bool) filter_var($ip, FILTER_VALIDATE_IP)), 0, 16);
        self::$mem[$name] = ['ips' => $ips, 'at' => time()];
        return $ips;
    }

    /** Hoort dit adres bij de publieke adressen van je netwerk? */
    public static function matches(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        foreach (self::entries() as $e) {
            if (filter_var($e, FILTER_VALIDATE_IP) || str_contains($e, '/')) {
                if (ip_in_list($ip, [$e])) {
                    return true;
                }
            } elseif (ip_in_list($ip, self::resolve($e))) {
                return true;
            }
        }
        return false;
    }

    /** Alleen op de Standby: een agent van je eigen netwerk die via internet binnenkomt */
    public static function allowsAgent(string $ip): bool
    {
        return Reserve::role() === 'reserve' && self::matches($ip);
    }

    /**
     * Voor de kaart: per regel wat hij nu betekent. lan (1.432.2): een naam die hier een adres in je eigen netwerk geeft
     * (eigen DNS); de Standby zoekt de naam zelf op en krijgt meestal het publieke adres.
     * @return list<array{e: string, ips: list<string>, lan: bool}>
     */
    public static function view(): array
    {
        $out = [];
        foreach (self::entries() as $e) {
            $name = !filter_var($e, FILTER_VALIDATE_IP) && !str_contains($e, '/');
            $ips = $name ? self::resolve($e) : [$e];
            $lan = $name && array_filter($ips, static fn($ip) => !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) !== [];
            $out[] = ['e' => $e, 'ips' => $ips, 'lan' => $lan];
        }
        return $out;
    }

    /** Een voorstel: de naam van het externe adres van deze RzSense (meestal je DDNS-naam), als die er nog niet in staat */
    public static function suggest(): string
    {
        $host = strtolower((string) parse_url((string) config('external_url', ''), PHP_URL_HOST));
        return $host !== '' && valid_domain($host) && !in_array($host, self::entries(), true) ? $host : '';
    }

    public static function reset(): void
    {
        self::$mem = [];
    }
}
