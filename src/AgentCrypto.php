<?php
declare(strict_types=1);

/**
 * Versleutelde berichten tussen agent en RzSense (agent 1.49.0+), bovenop HTTPS.
 *
 * Eén sleutel (Instellingen → 🔐 Versleuteling, 32 bytes hex). Daaruit twee afgeleide sleutels:
 * enc = HMAC-SHA256(sleutel, "enc") voor AES-256-CBC, mac = HMAC-SHA256(sleutel, "mac") voor de handtekening.
 * Bericht van de agent:  {"rzenc":1,"t":<tijd>,"n":<nonce>,"iv":<hex>,"d":<base64>,"m":<HMAC over "rzenc1|t|n|iv|d">}
 * Antwoord van RzSense:    {"rzenc":1,"t":<tijd>,"rn":<nonce van het verzoek>,"iv":…,"d":…,"m":<HMAC over "rzenc1r|t|rn|iv|d">}
 * Eerst de handtekening controleren, pas dan uitpakken (encrypt-then-MAC). Een bericht ouder dan 5 minuten, of
 * met een nonce die al eens binnenkwam, wordt geweigerd. Na een nieuwe sleutel blijft de oude nog 24 uur geldig,
 * zodat elke agent de nieuwe (versleuteld met de oude) bij zijn volgende rapport krijgt.
 *
 * Beveiligde verbinding (agent 1.50.0+): elke agent krijgt een eigen sleutel (hosts.agent_key). De agent stuurt dan
 * geen token meer mee, alleen het kenmerk van zijn sleutel (X-Agent-Key bij een versleuteld bericht, X-Agent-Auth
 * met een handtekening bij een GET). Een nieuwe agent koppel je met een koppelcode (eenmalig, 15 minuten geldig):
 * de agent haalt zijn sleutel op in een bericht dat met de koppelcode is versleuteld, dus nooit leesbaar.
 * Een bestaande agent krijgt zijn eigen sleutel in het versleutelde antwoord (met de algemene sleutel).
 * De eigen sleutel wordt na agent_key_days dagen vanzelf vernieuwd; de vorige blijft dan nog 24 uur geldig.
 */
final class AgentCrypto
{
    public const MODES = ['off', 'on', 'required'];
    public const AGENT_MIN = '1.49.0';
    public const OWNKEY_MIN = '1.50.0';
    /** 1.318.0: Windows-agent met overstappen naar een ander adres, twee vingerafdrukken en de reserve-RzSense */
    public const WIN_URL_MIN = '0.6.0';
    /** 1.432.2: vanaf deze versie neemt de Go-agent op Linux het adres van de Standby over uit het antwoord */
    public const GO_RESERVE_MIN = '0.38.0';

    /**
     * 1.318.0: met welke versie van de Linux-agent een agent vergeleken wordt voor de versleuteling, de adressen en de
     * reserve. De Windows-agent heeft een eigen nummer (0.x): eigen sleutel (en vernieuwen) vanaf de eerste versie, en
     * vanaf 0.6.0 ook overstappen, vingerafdrukken per adres en de reserve-RzSense.
     */
    /**
     * 1.432.2: kan deze agent het adres van de Standby gebruiken? De Go-agent op Linux kreeg het nooit (hij telt voor de
     * rest als bash-agent 1.53.0) en werd op de kaart Standby als "bijwerken" geteld, net als elke agent met een 0.x-nummer.
     */
    public static function reserveCapable(?string $version, ?string $os): bool
    {
        if ($version === null || $version === '') {
            return false;
        }
        return match ($os) {
            'windows' => version_compare($version, self::WIN_URL_MIN, '>='),
            'linux-go' => version_compare($version, self::GO_RESERVE_MIN, '>='),
            default => version_compare($version, Reserve::AGENT_MIN, '>='),
        };
    }

    public static function capVersion(?string $version, ?string $os): ?string
    {
        if ($version !== null && $os === 'linux-go') {
            return self::PINURL_MIN;   // 1.344.0: de Go-agent op Linux: eigen sleutel en de controle per adres
        }
        if ($version === null || $os !== 'windows') {
            return $version;
        }
        return version_compare($version, self::WIN_URL_MIN, '>=') ? Reserve::AGENT_MIN : self::OWNKEY_MIN;
    }
    public const PAIR_MINUTES = 15;
    private const GRACE = 86400;
    private const MAX_AGE = 300;

    public static function globalMode(): string
    {
        $m = (string) setting('enc_mode', 'on');
        return in_array($m, self::MODES, true) ? $m : 'on';
    }

    /** Wat geldt voor deze server: zijn eigen keuze, anders de algemene */
    public static function hostMode(array $host): string
    {
        $m = $host['enc'] ?? null;
        return in_array($m, self::MODES, true) ? $m : self::globalMode();
    }

    public static function key(): string
    {
        $k = (string) setting('enc_key', '');
        return preg_match('/^[0-9a-f]{64}$/', $k) ? $k : '';
    }

    /** Geldige sleutels: de huidige, en de vorige zolang die nog 24 uur meetelt */
    public static function keys(): array
    {
        $keys = array_filter([self::key()]);
        $old = (string) setting('enc_key_old', '');
        if (preg_match('/^[0-9a-f]{64}$/', $old) && (int) setting('enc_key_old_until', '0') > time()) {
            $keys[] = $old;
        }
        return $keys;
    }

    /** Kort kenmerk van een sleutel (geen geheim): zo weet RzSense met welke sleutel de agent werkt */
    public static function keyId(string $key): string
    {
        return substr(self::sub($key, 'id'), 0, 16);
    }

    /** Nieuwe sleutel. De vorige blijft nog 24 uur geldig. @return string de nieuwe sleutel */
    public static function generate(string $by): string
    {
        $new = bin2hex(random_bytes(32));
        if (($cur = self::key()) !== '') {
            save_setting('enc_key_old', $cur);
            save_setting('enc_key_old_until', (string) (time() + self::GRACE));
        }
        save_setting('enc_key', $new);
        AgentCommands::audit($by, 'Nieuwe sleutel voor de agents', t('de vorige blijft nog 24 uur geldig'));
        return $new;
    }

    private static function sub(string $key, string $label): string
    {
        return hash_hmac('sha256', $label, (string) hex2bin($key));
    }

    /** Hooguit zo groot uitgepakt (een gecomprimeerd rapport van een agent) */
    public const UNZIP_MAX = 64 * 1048576;

    /**
     * 1.147.0: rapport van een agent uitpakken als het gecomprimeerd is (gzip, herkend aan de eerste twee bytes; agent 1.73.0+).
     * Niet gecomprimeerd: ongewijzigd terug. Kapot of groter dan UNZIP_MAX uitgepakt (een "zip-bom"): null.
     */
    public static function unzip(string $s): ?string
    {
        if (!str_starts_with($s, "\x1f\x8b")) {
            return $s;
        }
        if (!self::canUnzip()) {
            return null;
        }
        // In kleine stukken uitpakken en stoppen zodra het te groot wordt (gzdecode() met een maximum stopt daar niet op)
        $ctx = @inflate_init(ZLIB_ENCODING_GZIP);
        if ($ctx === false) {
            return null;
        }
        $out = '';
        foreach (str_split($s, 4096) as $chunk) {
            $part = @inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH);
            if ($part === false) {
                return null;
            }
            $out .= $part;
            if (strlen($out) > self::UNZIP_MAX) {
                return null;
            }
        }
        if (inflate_get_status($ctx) !== ZLIB_STREAM_END) {
            return null;   // afgekapt of kapot: de gzip-stroom is niet netjes geëindigd
        }
        return $out;
    }

    /** Kan PHP gecomprimeerde rapporten uitpakken (zlib)? Anders zegt RzSense de agents niet dat ze mogen comprimeren */
    public static function canUnzip(): bool
    {
        return function_exists('inflate_init');
    }

    /**
     * 1.292.0: de tijd waarmee een bericht vergeleken wordt. Gewoon nu; bij een verzoek dat RzSense bij een relay ophaalde
     * het moment waarop de relay het kreeg (door de relay ondertekend, hooguit een dag oud).
     */
    public static function refTime(): int
    {
        $rts = (int) ($GLOBALS['rz_pull']['rts'] ?? 0);
        return PHP_SAPI === 'cli' && $rts > time() - RelayPull::MAX_AGE && $rts <= time() + 300 ? $rts : time();
    }

    public static function isEnvelope(string $raw): bool
    {
        return str_starts_with(ltrim($raw), '{"rzenc":');
    }

    /**
     * Versleuteld bericht van een agent controleren en uitpakken.
     * @return array{0:string,1:string,2:string} [inhoud, gebruikte sleutel, nonce]
     * @throws RuntimeException met de reden (voor de ⚠️-melding)
     */
    public static function open(string $raw, ?array $keys = null): array
    {
        $keys ??= self::keys();
        $e = json_decode($raw, true);
        if (!is_array($e) || !is_int($e['t'] ?? null) || !preg_match('/^[0-9a-f]{32}$/', (string) ($e['n'] ?? ''))
            || !preg_match('/^[0-9a-f]{32}$/', (string) ($e['iv'] ?? '')) || !preg_match('#^[A-Za-z0-9+/=]+$#', (string) ($e['d'] ?? ''))
            || !preg_match('/^[0-9a-f]{64}$/', (string) ($e['m'] ?? ''))) {
            throw new RuntimeException(t('versleuteld bericht is onvolledig'));
        }
        if (abs(self::refTime() - $e['t']) > self::MAX_AGE) {
            throw new RuntimeException(t('versleuteld bericht is te oud of komt uit de toekomst (klopt de klok van de server?)'));
        }
        $used = null;
        foreach ($keys as $k) {
            if (hash_equals(hash_hmac('sha256', "rzenc1|{$e['t']}|{$e['n']}|{$e['iv']}|{$e['d']}", (string) hex2bin(self::sub($k, 'mac'))), $e['m'])) {
                $used = $k;
                break;
            }
        }
        if ($used === null) {
            throw new RuntimeException($keys ? t('verkeerde sleutel of ongeldige handtekening') : t('versleuteld bericht, maar RzSense heeft nog geen sleutel'));
        }
        if (q('INSERT IGNORE INTO agent_nonces (nonce, created_at) VALUES (?, ?)', [$e['n'], now()])->rowCount() === 0) {
            throw new RuntimeException(t('dit bericht kwam al eens binnen (opnieuw afgespeeld?)'));
        }
        $plain = openssl_decrypt((string) base64_decode($e['d'], true), 'aes-256-cbc', (string) hex2bin(self::sub($used, 'enc')), OPENSSL_RAW_DATA, (string) hex2bin($e['iv']));
        if ($plain === false) {
            throw new RuntimeException(t('versleuteld bericht is niet uit te pakken'));
        }
        return [$plain, $used, $e['n']];
    }

    /** Antwoord versleutelen, gebonden aan het verzoek (nonce) */
    public static function seal(string $plain, string $key, string $reqNonce): string
    {
        $iv = random_bytes(16);
        $t = time();
        $d = base64_encode((string) openssl_encrypt($plain, 'aes-256-cbc', (string) hex2bin(self::sub($key, 'enc')), OPENSSL_RAW_DATA, $iv));
        $ivh = bin2hex($iv);
        $m = hash_hmac('sha256', "rzenc1r|$t|$reqNonce|$ivh|$d", (string) hex2bin(self::sub($key, 'mac')));
        return '{"rzenc":1,"t":' . $t . ',"rn":"' . $reqNonce . '","iv":"' . $ivh . '","d":"' . $d . '","m":"' . $m . '"}';
    }

    /** Sleutel bij een kenmerk (header X-Agent-Enc van een GET-verzoek), of null */
    public static function keyById(string $id): ?string
    {
        foreach (self::keys() as $k) {
            if (hash_equals(self::keyId($k), $id)) {
                return $k;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- Eigen sleutel per agent

    /** Geldige sleutels van één server: de eigen, en de vorige zolang die nog 24 uur meetelt */
    public static function hostKeys(array $host): array
    {
        $keys = [];
        if (preg_match('/^[0-9a-f]{64}$/', (string) ($host['agent_key'] ?? ''))) {
            $keys[] = $host['agent_key'];
        }
        if (preg_match('/^[0-9a-f]{64}$/', (string) ($host['agent_key_old'] ?? '')) && strtotime((string) ($host['agent_key_old_until'] ?? '')) > time()) {
            $keys[] = $host['agent_key_old'];
        }
        return $keys;
    }

    /**
     * Nieuwe eigen sleutel voor een server. $keepOld: de huidige blijft nog 24 uur geldig (vernieuwen, zodat de agent
     * de nieuwe bij zijn volgende rapport krijgt); anders vervalt hij meteen (opnieuw koppelen).
     */
    public static function newHostKey(int $hostId, bool $keepOld): string
    {
        $new = bin2hex(random_bytes(32));
        $cur = (string) q('SELECT agent_key FROM hosts WHERE id = ?', [$hostId])->fetchColumn();
        $old = $keepOld && preg_match('/^[0-9a-f]{64}$/', $cur) ? $cur : null;
        q('UPDATE hosts SET agent_key = ?, agent_key_id = ?, agent_key_at = ?, agent_key_seen = IF(? IS NULL, 0, agent_key_seen), agent_key_old = ?, agent_key_old_id = ?, agent_key_old_until = ? WHERE id = ?',
            [$new, self::keyId($new), now(), $old, $old, $old ? self::keyId($old) : null, $old ? date('Y-m-d H:i:s', time() + self::GRACE) : null, $hostId]);
        return $new;
    }

    /** Is de eigen sleutel aan vernieuwing toe? (agent_key_days, 0 = alleen met de hand) */
    public static function rotateDue(array $host): bool
    {
        $days = (int) setting('agent_key_days', '30');
        return $days > 0 && !empty($host['agent_key_at']) && strtotime((string) $host['agent_key_at']) < time() - $days * 86400;
    }

    /**
     * Handtekening van een GET-verzoek controleren. Header X-Agent-Auth: kenmerk:tijd:nonce:HMAC(mac, "rzget1|actie|tijd|nonce").
     * @return array{0:string,1:string} [sleutel, nonce]
     * @throws RuntimeException met de reden
     */
    public static function verifyGet(string $header, array $keys, string $action): array
    {
        if (!preg_match('/^([0-9a-f]{16}):(\d{9,11}):([0-9a-f]{32}):([0-9a-f]{64})$/', $header, $m)) {
            throw new RuntimeException(t('handtekening onvolledig'));
        }
        if (abs(self::refTime() - (int) $m[2]) > self::MAX_AGE) {
            throw new RuntimeException(t('versleuteld bericht is te oud of komt uit de toekomst (klopt de klok van de server?)'));
        }
        foreach ($keys as $k) {
            if (hash_equals(self::keyId($k), $m[1])
                && hash_equals(hash_hmac('sha256', "rzget1|$action|{$m[2]}|{$m[3]}", (string) hex2bin(self::sub($k, 'mac'))), $m[4])) {
                if (q('INSERT IGNORE INTO agent_nonces (nonce, created_at) VALUES (?, ?)', [$m[3], now()])->rowCount() === 0) {
                    throw new RuntimeException(t('dit bericht kwam al eens binnen (opnieuw afgespeeld?)'));
                }
                return [$k, $m[3]];
            }
        }
        throw new RuntimeException(t('verkeerde sleutel of ongeldige handtekening'));
    }

    // ---------------------------------------------------------------- Koppelcode

    /** Sleutel bij een koppelcode (zelfde berekening als de agent: SHA-256 over "rzpair1|CODE", zonder streepjes) */
    public static function pairKey(string $code): string
    {
        return hash('sha256', 'rzpair1|' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code)));
    }

    /** Nieuwe koppelcode voor een server, 15 minuten geldig. Bv. K7QF-M2XA-9RTD-HC4P-WE8N (100 bits) */
    public static function pairCreate(int $hostId): array
    {
        $abc = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';   // geen 0/O en 1/I: makkelijk over te typen
        $code = '';
        foreach (str_split(random_bytes(20)) as $i => $b) {
            $code .= ($i && $i % 4 === 0 ? '-' : '') . $abc[ord($b) & 31];
        }
        $until = date('Y-m-d H:i:s', time() + self::PAIR_MINUTES * 60);
        q('UPDATE hosts SET pair_key = ?, pair_until = ? WHERE id = ?', [self::pairKey($code), $until, $hostId]);
        return ['code' => $code, 'until' => $until];
    }

    /** Server bij het kenmerk van een koppelcode (header X-Agent-Pair), of null (onbekend of verlopen) */
    public static function pairHost(string $id): ?array
    {
        foreach (q('SELECT * FROM hosts WHERE pair_key IS NOT NULL AND pair_until > ?', [now()])->fetchAll() as $h) {
            if (hash_equals(self::keyId((string) $h['pair_key']), $id)) {
                return $h;
            }
        }
        return null;
    }

    // ---------------------------------------------------------------- Certificaat vastzetten

    /**
     * Vingerafdruk van het eigen (self-signed) certificaat van RzSense, voor curl --pinnedpubkey (sha256//base64).
     * '' = niet vastzetten: uitgezet, geen https, of een certificaat dat gewoon te controleren is (bv. Let's Encrypt).
     * null = onbekend (niet te bepalen): dan verandert de agent niets aan wat hij heeft.
     * $fresh: niet uit de cache (een uur), bv. als een agent een ander certificaat zag.
     * Alleen een verzoek van een agent bewaart de uitkomst: die komt binnen op het adres dat de agents gebruiken.
     * De beheerpagina (misschien via een ander adres, bv. http op het LAN) leest de bewaarde waarde; is er nog
     * niets bewaard, dan bepaalt hij hem alleen voor zichzelf (voor het installatiecommando).
     */
    public static function pin(bool $fresh = false, bool $agent = true, ?array $host = null): ?string
    {
        if (!self::pinOn($host)) {
            return '';
        }
        $at = (int) setting('agent_pin_at', '0');
        if (!$fresh && ($at > time() - 3600 || (!$agent && $at > 0))) {
            $v = (string) setting('agent_pin_value', '');
            return $v === '?' ? null : $v;
        }
        $v = self::detectPin();
        if ($agent) {
            save_setting('agent_pin_value', $v ?? '?');
            save_setting('agent_pin_at', (string) time());
        }
        return $v;
    }

    /** Geldt vastzetten (voor deze server)? Zijn eigen keuze (hosts.pin_mode), anders de algemene */
    public static function pinOn(?array $host = null): bool
    {
        $m = $host['pin_mode'] ?? null;
        return in_array($m, ['on', 'off'], true) ? $m === 'on' : setting('agent_pin', '1') === '1';
    }

    /** Agent die zijn adres van RzSense kan wisselen en een reserve-adres kent (1.72.0) */
    public const URL_MIN = '1.51.0';

    /** Mag deze server alleen via https verbinden? Zijn eigen keuze (hosts.agent_https), anders de algemene */
    public static function httpsOnly(?array $host = null): bool
    {
        $m = $host['agent_https'] ?? null;
        return in_array($m, ['on', 'off'], true) ? $m === 'on' : setting('agent_https_only', '0') === '1';
    }

    /** Geldig adres van RzSense voor een agent: http(s)://naam[:poort][/pad], zonder ? of # */
    public static function validUrl(string $u): bool
    {
        return (bool) preg_match('~^https?://[a-z0-9.\-\[\]:]+(/[^\s?#]*)?$~i', $u) && strlen($u) <= 255;
    }

    /** Geldt het vaste IP-adres (voor deze server)? Zijn eigen keuze (hosts.ip_lock), anders de algemene */
    public static function ipLockOn(?array $host = null): bool
    {
        $m = $host['ip_lock'] ?? null;
        return in_array($m, ['on', 'off'], true) ? $m === 'on' : setting('agent_ip_lock', '1') === '1';
    }

    /** Het certificaat ophalen bij het adres waarop dit verzoek binnenkwam */
    private static function detectPin(): ?string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $fwd = !$https && Https::isHttps();   // via een vertrouwde reverse proxy
        // 1.130.0: via http geopend? Dan kijken of RzSense hier ook https heeft (poort 443, eigen certificaat): agents die
        // alleen via https mogen, krijgen dan een installatiecommando met https en deze vingerafdruk
        $local = !$https && !$fwd;
        $name = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
        $name = trim($name, '[]');
        if ($name === '') {
            return null;
        }
        // Rechtstreeks (zelfde webserver): de eigen poort; via een proxy: poort 443 van dat adres
        $target = $https ? '127.0.0.1:' . (int) ($_SERVER['SERVER_PORT'] ?? 443)
            : ($local ? '127.0.0.1:443' : (filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[$name]" : $name) . ':443');
        $get = static function (bool $verify) use ($target, $name) {
            $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => $verify, 'verify_peer_name' => $verify,
                'peer_name' => $name, 'SNI_enabled' => true, 'allow_self_signed' => !$verify]]);
            $c = @stream_socket_client("ssl://$target", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
            if (!$c) {
                return false;
            }
            $cert = stream_context_get_params($c)['options']['ssl']['peer_certificate'] ?? null;
            fclose($c);
            return $cert ?: false;
        };
        if ($get(true) !== false) {
            return '';   // geldig certificaat van een bekende uitgever: gewone controle is genoeg
        }
        $cert = $get(false);
        if ($cert === false && $local) {
            return '';   // alleen http: niets vast te zetten
        }
        if ($cert === false || !($pub = openssl_pkey_get_public($cert))) {
            return null;
        }
        $pem = (string) (openssl_pkey_get_details($pub)['key'] ?? '');
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
        return $der ? base64_encode(hash('sha256', $der, true)) : null;
    }

    // ---------------------------------------------------------------- Vertrouwen per adres (1.78.0)
    // Een agent kan twee adressen hebben (gewoon en reserve), bv. https://192.168.1.10 (eigen certificaat, vastzetten) en
    // https://rzmon.example.nl (Let's Encrypt via de proxy, gewone controle). RzSense kijkt per adres welk certificaat er
    // staat en geeft de agent (1.53.0+) per adres door hoe hij het moet controleren: "-" = gewone controle (of http),
    // "sha256//…" = alleen het eigen certificaat van RzSense (met een klaargezet nieuw certificaat erbij: "sha256//A;sha256//B").

    /** Agent die per adres een vingerafdruk kent */
    public const PINURL_MIN = '1.53.0';
    private const TRUST_TTL = 3600;

    /** Vingerafdrukken van het eigen certificaat: het huidige en (als het klaarstaat) het nieuwe. Een uur bewaard. */
    public static function ownPins(bool $fresh = false): array
    {
        $c = json_decode((string) setting('own_pin_cache', ''), true) ?: [];
        if ($fresh || (int) ($c['at'] ?? 0) < time() - self::TRUST_TTL) {
            $cur = OwnCert::current();
            $c = ['pin' => (string) ($cur['pin'] ?? ''), 'at' => time()];
            save_setting('own_pin_cache', json_encode($c));
        }
        $next = (string) ((json_decode((string) setting('own_cert_next', ''), true) ?: [])['pin'] ?? '');
        return array_values(array_unique(array_filter([(string) $c['pin'], $next])));
    }

    /**
     * Welk certificaat staat er op dit adres (gezien vanaf RzSense)? Een uur bewaard per adres.
     * @return array kind: http | ca (geldig certificaat) | own (eigen certificaat van RzSense) | other (onbekend) | err; error, issuer
     */
    public static function urlTrust(string $url, bool $fresh = false, bool $probe = true): array
    {
        $url = rtrim($url, '/');
        if (!self::validUrl($url)) {
            return ['kind' => 'err', 'error' => t('ongeldig adres')];
        }
        if (str_starts_with(strtolower($url), 'http://')) {
            return ['kind' => 'http'];
        }
        $all = self::trustAll();
        if (!$fresh && isset($all[$url]) && (!$probe || (int) ($all[$url]['at'] ?? 0) > time() - self::TRUST_TTL)) {
            return $all[$url];
        }
        if (!$probe) {
            return ['kind' => 'unknown'];
        }
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
        $c = Https::fetchCert($host, $port, $host, true);
        if (!$c['ok']) {
            $r = ['kind' => 'err', 'error' => (string) ($c['error'] ?? t('geen verbinding'))];
        } elseif ($c['trusted']) {
            $r = ['kind' => 'ca', 'issuer' => (string) ($c['issuer'] ?? '')];
        } else {
            $pin = OwnCert::spkiPin((string) ($c['pem'] ?? ''));
            $r = $pin !== null && in_array($pin, self::ownPins($fresh), true)
                ? ['kind' => 'own'] : ['kind' => 'other', 'issuer' => (string) ($c['issuer'] ?? ''), 'error' => t('onbekend certificaat (niet van RzSense en niet vertrouwd)')];
        }
        $r['at'] = time();
        $all[$url] = $r;
        // Alleen de laatste 20 adressen bewaren
        uasort($all, static fn($a, $b) => (int) ($b['at'] ?? 0) <=> (int) ($a['at'] ?? 0));
        save_setting('url_trust', json_encode(array_slice($all, 0, 20, true)));
        return $r;
    }

    /** Wat er per adres bekend is (rechtstreeks uit de database: setting() onthoudt de waarden van het begin van het verzoek) */
    private static function trustAll(): array
    {
        return json_decode((string) q("SELECT value FROM settings WHERE name = 'url_trust'")->fetchColumn(), true) ?: [];
    }

    /**
     * 1.381.3: de vingerafdruk voor de installatie- en koppelcommando's, per adres dat in zo'n commando kan staan (het
     * beheeradres of de Basis-URL, dat adres met https, en het adres waarmee je RzSense nu opent). Per adres wat daar
     * echt staat: het eigen certificaat van RzSense → die vingerafdruk; een geldig certificaat (bv. Let's Encrypt via de
     * proxy), http of onbekend → '' (gewone controle). Eerst stond er één vingerafdruk in alle commando's, bepaald door
     * wie RzSense het laatst opende: via het IP-adres het eigen certificaat, dus bij een commando met de domeinnaam
     * "public key does not match pinned public key".
     * @param array<string, mixed>|null $host
     * @return array<string, string> adres → vingerafdruk (zonder sha256//) of ''
     */
    public static function commandPins(?array $host = null): array
    {
        if (!self::pinOn($host)) {
            return [];
        }
        $cand = [rtrim(public_url(), '/'), rtrim((string) config('base_url', ''), '/')];
        if (($ext = AgentPlace::externalUrl()) !== '') {
            $cand[] = $ext;   // 1.392.0: het externe adres (voor servers buiten je lokale netwerk)
        }
        $name = trim(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '', '[]');
        if ($name !== '' && OwnCert::validName($name)) {
            $cand[] = (Https::isHttps() ? 'https' : 'http') . '://' . (string) ($_SERVER['HTTP_HOST'] ?? '');
        }
        $urls = [];
        foreach ($cand as $u) {
            if (!self::validUrl($u)) {
                continue;
            }
            $urls[] = $u;
            if (str_starts_with($u, 'http://')) {   // agents alleen via https: het commando gebruikt dan dit adres met https
                $urls[] = 'https://' . (string) preg_replace('#^([^/]+):80(?=/|$)#', '$1', substr($u, 7));
            }
        }
        $out = [];
        foreach (array_unique($urls) as $u) {
            if (!str_starts_with($u, 'https://')) {
                $out[$u] = '';
                continue;
            }
            $spec = self::urlSpec($u);
            $out[$u] = is_string($spec) && str_starts_with($spec, 'sha256//') ? substr(explode(';', $spec)[0], 8) : '';
        }
        return $out;
    }

    /** Hoe de agent dit adres moet controleren: "-" (gewoon), "sha256//…" (vastzetten), of null (onbekend: niets doorgeven) */
    public static function urlSpec(string $url, bool $probe = true): ?string
    {
        if (($rp = Relay::pinForUrl($url)) !== null) {
            return $rp;   // 1.282.0: adres van een relay: alleen het certificaat van die relay
        }
        $k = self::urlTrust($url, false, $probe)['kind'];
        if ($k === 'http' || $k === 'ca') {
            return '-';
        }
        if ($k === 'own' && ($pins = self::ownPins())) {
            return implode(';', array_map(static fn($p) => "sha256//$p", $pins));
        }
        return null;
    }

    // ---------------------------------------------------------------- Reserve-adres: één samengevatte melding (1.78.0)

    /**
     * Elke minuut (cron): agents die al 5 minuten via hun reserve-adres rapporteren in één ⚠️-melding, en agents die
     * daarna weer via hun gewone adres komen in één ✅-melding. Een korte onderbreking (bv. de proxy wordt bijgewerkt)
     * geeft zo geen meldingen.
     */
    public static function fallbackCron(): ?string
    {
        // Eerst: de adressen die agents gebruiken (of krijgen) opnieuw bekijken als dat langer dan een uur geleden is
        $urls = q("SELECT agent_url, agent_url_fb, agent_url_want, agent_url_want_fb FROM hosts WHERE mode = 'agent' AND enabled = 1")->fetchAll(PDO::FETCH_NUM);
        $urls = array_values(array_unique(array_filter(array_merge(...array_map('array_values', $urls ?: [[]])))));
        $all = self::trustAll();
        $n = 0;
        foreach ($urls as $u) {
            if ($n < 5 && str_starts_with(strtolower((string) $u), 'https://') && (int) ($all[rtrim((string) $u, '/')]['at'] ?? 0) < time() - self::TRUST_TTL) {
                self::urlTrust((string) $u, true);
                $n++;
            }
        }
        $down = q("SELECT id, name, agent_url FROM hosts WHERE mode = 'agent' AND agent_fb_at IS NOT NULL AND agent_fb_notified IS NULL
                   AND agent_fb_at <= ? ORDER BY name", [date('Y-m-d H:i:s', time() - 300)])->fetchAll();
        $up = q("SELECT id, name, agent_url FROM hosts WHERE mode = 'agent' AND agent_fb_at IS NULL AND agent_fb_notified IS NOT NULL ORDER BY name")->fetchAll();
        $msg = [];
        if ($down) {
            $names = array_column($down, 'name');
            $urls = array_values(array_unique(array_filter(array_column($down, 'agent_url'))));
            $title = count($down) === 1 ? t('Agent via reserve-adres: {name}', ['name' => $names[0]])
                : t('{n} agents via hun reserve-adres', ['n' => count($down)]);
            Monitor::notifySystem('⚠️ ' . $title,
                t('Deze agents bereiken RzSense al 5 minuten niet via hun gewone adres ({urls}) en rapporteren via hun reserve-adres: {names}. Werkt dat adres nog (bv. de reverse proxy, of https op RzSense zelf)?',
                    ['urls' => implode(', ', $urls) ?: '?', 'names' => implode(', ', $names)]), STATUS_WARN, 'problem');
            q('UPDATE hosts SET agent_fb_notified = ? WHERE id IN (' . implode(',', array_map('intval', array_column($down, 'id'))) . ')', [now()]);
            $msg[] = count($down) . ' via reserve-adres';
        }
        if ($up) {
            $names = array_column($up, 'name');
            $title = count($up) === 1 ? t('Agent weer via het gewone adres: {name}', ['name' => $names[0]])
                : t('{n} agents weer via hun gewone adres', ['n' => count($up)]);
            Monitor::notifySystem('✅ ' . $title, t('Weer via hun gewone adres: {names}.', ['names' => implode(', ', $names)]), STATUS_OK, 'recovery');
            q('UPDATE hosts SET agent_fb_notified = NULL WHERE id IN (' . implode(',', array_map('intval', array_column($up, 'id'))) . ')');
            $msg[] = count($up) . ' weer via het gewone adres';
        }
        return $msg ? 'Agents: ' . implode(', ', $msg) : null;
    }

    // ---------------------------------------------------------------- Vast IP-adres

    /** Mag deze server vanaf dit IP? Leert het eerste adres; een nieuw adres wacht op toestemming (Instellingen). */
    public static function ipAllowed(array $host, string $ip): bool
    {
        if (!self::ipLockOn($host)) {
            return true;
        }
        $ips = preg_split('/\s+/', trim((string) ($host['agent_ips'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        if (!$ips) {
            q('UPDATE hosts SET agent_ips = ? WHERE id = ?', [mb_substr($ip, 0, 45), $host['id']]);
            return true;
        }
        if (in_array($ip, $ips, true)) {
            return true;
        }
        // 1.431.0: op een Standby buiten je netwerk: het publieke adres van je eigen netwerk (Standby-kaart op de Active)
        if (ReservePub::allowsAgent($ip)) {
            return true;
        }
        q('UPDATE hosts SET agent_ip_new = ?, agent_ip_new_at = ? WHERE id = ?', [mb_substr($ip, 0, 45), now(), $host['id']]);
        return false;
    }

    /** Nieuw IP-adres toestaan (naast de bekende; hooguit 5) */
    public static function ipAllow(int $hostId, string $by): ?string
    {
        $h = q('SELECT name, agent_ips, agent_ip_new FROM hosts WHERE id = ?', [$hostId])->fetch();
        if (!$h || !$h['agent_ip_new']) {
            return null;
        }
        $ips = preg_split('/\s+/', trim((string) $h['agent_ips']), -1, PREG_SPLIT_NO_EMPTY);
        $ips[] = $h['agent_ip_new'];
        $ips = array_slice(array_values(array_unique($ips)), -5);
        q('UPDATE hosts SET agent_ips = ?, agent_ip_new = NULL, agent_ip_new_at = NULL WHERE id = ?', [implode(' ', $ips), $hostId]);
        AgentCommands::audit($by, 'IP-adres van de agent toegestaan', "{$h['name']}: {$h['agent_ip_new']}");
        return $h['agent_ip_new'];
    }
}
