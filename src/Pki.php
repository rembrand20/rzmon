<?php
declare(strict_types=1);

/**
 * Koppeling met RzPKI (https://github.com/rembrand20/RzPKI): certificaten voor de verbinding tussen de agents en RzSense.
 *
 * Drie delen, elk apart aan te zetten bij Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → RzPKI:
 *  1. Servercertificaat: RzSense vraagt bij RzPKI een certificaat aan voor zijn eigen namen en IP-adressen (sjabloon
 *     'web') en koppelt het aan de agents zoals een eigen certificaat (Certs::upload + Certs::bind: eerst de nieuwe
 *     vingerafdruk naar de agents, dan wisselen). Vernieuwen na 2/3 van de looptijd.
 *  2. Agents controleren met de root: de agents krijgen de root van RzPKI (versleuteld) en controleren het certificaat
 *     van RzSense daarmee ("ca:<sha256>" in url_pins). Zolang de terugval aan staat, mogen ze ook de vingerafdruk nog
 *     gebruiken; dan melden ze dat (pki.ca = fail).
 *  3. Clientcertificaat per agent (mTLS): de agent maakt zelf een sleutel (die gaat nooit van de server af) en een
 *     aanvraag (CSR); RzSense stuurt die naar RzPKI (sjabloon 'client') en geeft het certificaat terug. De webserver
 *     vraagt op de poort van het eigen certificaat om een clientcertificaat; RzSense meet of controleert het per server.
 *
 * Waarom de API en geen ACME: de agents bereiken RzSense op het IP-adres, en ACME (http-01) werkt niet voor IP-adressen
 * zonder extra software. De API-token (met automatisch goedkeuren) is een geheim (SettingsMeta: 'token'): nooit naar de
 * browser of de export. De root plakt de beheerder zelf en bevestigt de vingerafdruk; RzSense haalt hem nooit op zonder
 * controle. Alle verbindingen met RzPKI controleren het certificaat (met de bevestigde root en de gewone CA's).
 */
final class Pki
{
    public const TPL_SERVER = 'web';
    public const TPL_AGENT = 'client';
    /** Vernieuwen na dit deel van de looptijd */
    public const RENEW = 2 / 3;
    private const MAX_PEM = 20000;
    /** 1.426.0: zoveel dagen voor het einde terug naar het zelfgemaakte certificaat als er geen nieuw van RzPKI is */
    public const FALLBACK_DAYS = 7;
    private const BEGIN = '# RzSense RzPKI begin (niet zelf wijzigen)';
    private const END = '# RzSense RzPKI einde';

    // ------------------------------------------------------------------ instellingen en root

    /** Map voor de wachtende sleutel van het servercertificaat en (container) de bestanden voor nginx */
    public static function dir(): string
    {
        return (string) config('pki_dir', Installer::HELPER_DIR . '/pki');
    }

    /** Is de koppeling compleet (adres, token, bevestigde root)? */
    public static function on(): bool
    {
        return self::url() !== '' && (string) setting('pki_token', '') !== '' && self::root() !== '';
    }

    public static function url(): string
    {
        $u = rtrim(trim((string) setting('pki_url', '')), '/');
        return preg_match('#^https://[A-Za-z0-9.\-\[\]:]+(/[A-Za-z0-9._~/-]*)?$#', $u) ? $u : '';
    }

    public static function root(): string
    {
        return trim((string) setting('pki_root', ''));
    }

    /** SHA-256 (hex) van een certificaat (DER), zoals RzPKI en de agents hem tonen */
    public static function fp(string $pem): string
    {
        if (!preg_match('/-----BEGIN CERTIFICATE-----([A-Za-z0-9+\/=\s]+)-----END CERTIFICATE-----/', $pem, $m)) {
            return '';
        }
        $der = base64_decode((string) preg_replace('/\s+/', '', $m[1]), true);
        return $der === false ? '' : hash('sha256', $der);
    }

    public static function rootFp(): string
    {
        $r = self::root();
        return $r !== '' ? self::fp($r) : '';
    }

    /**
     * Een geplakte root controleren: één certificaat, een CA, door zichzelf ondertekend, niet verlopen
     * @return array{pem: string, fp: string, subject: string, to: int}
     */
    public static function checkRoot(string $pem): array
    {
        if (strlen($pem) > self::MAX_PEM) {
            throw new InvalidArgumentException(t('Te groot voor een rootcertificaat'));
        }
        if (preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $pem, $m) !== 1) {
            throw new InvalidArgumentException(t('Plak precies één certificaat (-----BEGIN CERTIFICATE----- …)'));
        }
        $x = openssl_x509_read($m[0][0]);
        if ($x === false || !openssl_x509_export($x, $out)) {
            throw new InvalidArgumentException(t('Het certificaat kan niet gelezen worden'));
        }
        $i = Certs::info($out);
        if (!$i['ca'] || !$i['self'] || openssl_x509_verify($x, $x) !== 1) {
            throw new InvalidArgumentException(t('Dit is geen rootcertificaat (een CA die door zichzelf ondertekend is)'));
        }
        if ($i['to'] <= time()) {
            throw new InvalidArgumentException(t('Dit rootcertificaat is verlopen'));
        }
        return ['pem' => $out, 'fp' => self::fp($out), 'subject' => (string) ((openssl_x509_parse($out) ?: [])['subject']['CN'] ?? $i['subject']), 'to' => $i['to']];
    }

    /**
     * 1.422.0: de root uit een geüpload bestand (base64 van de bytes): PEM (ook een bundel met de keten: dan de enige
     * CA die door zichzelf ondertekend is) of DER (.cer/.der). Geeft één PEM-certificaat; checkRoot controleert het verder.
     */
    public static function rootFromUpload(string $b64): string
    {
        $raw = base64_decode($b64, true);
        if ($raw === false || $raw === '') {
            throw new InvalidArgumentException(t('Het certificaat kan niet gelezen worden'));
        }
        if (strlen($raw) > 262144) {
            throw new InvalidArgumentException(t('Te groot voor een rootcertificaat'));
        }
        if (str_contains($raw, '-----BEGIN CERTIFICATE-----')) {
            preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $raw, $m);
            if (count($m[0]) === 1) {
                return $m[0][0];
            }
            $roots = [];
            foreach ($m[0] as $pem) {
                $x = openssl_x509_read($pem);
                if ($x !== false && openssl_x509_verify($x, $x) === 1) {
                    $i = Certs::info($pem);
                    if ($i['ca'] && $i['self']) {
                        $roots[self::fp($pem)] = $pem;
                    }
                }
            }
            if (count($roots) !== 1) {
                throw new InvalidArgumentException(t('In het bestand staat geen of meer dan één rootcertificaat'));
            }
            return (string) reset($roots);
        }
        // DER: binair, één certificaat
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($raw), 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    /** @return array<string, mixed> */
    public static function state(): array
    {
        return json_decode((string) q("SELECT value FROM settings WHERE name = 'pki_state'")->fetchColumn(), true) ?: [];
    }

    /** @param array<string, mixed> $s */
    private static function saveState(array $s): void
    {
        save_setting('pki_state', (string) json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Instellingen opslaan. Een nieuwe root alleen met de vingerafdruk die de beheerder gezien heeft (root_fp).
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function save(array $in, string $by): array
    {
        if (array_key_exists('url', $in)) {
            $u = rtrim(trim((string) $in['url']), '/');
            if ($u !== '' && !preg_match('#^https://[A-Za-z0-9.\-\[\]:]+(/[A-Za-z0-9._~/-]*)?$#', $u)) {
                return ['ok' => false, 'error' => t('Het adres van RzPKI begint met https:// (bv. https://pki.thuis.lan)')];
            }
            save_setting('pki_url', $u);
        }
        if (isset($in['token']) && (string) $in['token'] !== '' && (string) $in['token'] !== '••••••••') {
            $tok = trim((string) $in['token']);
            if (!preg_match('/^rzp_[A-Za-z0-9_-]{20,200}$/', $tok)) {
                return ['ok' => false, 'error' => t('Een API-token van RzPKI begint met rzp_')];
            }
            save_setting('pki_token', $tok);
        }
        if (!empty($in['token_clear'])) {
            save_setting('pki_token', '');
        }
        if (isset($in['root']) && trim((string) $in['root']) !== '') {
            try {
                $r = self::checkRoot((string) $in['root']);
            } catch (InvalidArgumentException $e) {
                return ['ok' => false, 'error' => $e->getMessage()];
            }
            if (strtolower((string) ($in['root_fp'] ?? '')) !== $r['fp']) {
                return ['ok' => true, 'confirm' => ['fp' => $r['fp'], 'subject' => $r['subject'], 'to' => $r['to']]];
            }
            if ($r['fp'] !== self::rootFp()) {
                save_setting('pki_root', $r['pem']);
                $s = self::state();
                unset($s['inter'], $s['own_ok'], $s['own_at'], $s['test']);
                self::saveState($s);
                AgentCommands::audit($by, 'RzPKI: root bevestigd', $r['subject'] . ' · SHA-256 ' . $r['fp']);
            }
        }
        foreach (['tpl_server' => self::TPL_SERVER, 'tpl_agent' => self::TPL_AGENT] as $k => $def) {
            if (isset($in[$k])) {
                $v = trim((string) $in[$k]);
                save_setting("pki_$k", preg_match('/^[a-z0-9_-]{1,40}$/i', $v) ? $v : $def);
            }
        }
        foreach (['server', 'agent_ca', 'fallback', 'revoke'] as $k) {
            if (isset($in[$k])) {
                save_setting("pki_$k", !empty($in[$k]) ? '1' : '0');
            }
        }
        if (isset($in['mtls'])) {
            save_setting('pki_mtls', in_array($in['mtls'], ['off', 'measure', 'enforce'], true) ? (string) $in['mtls'] : 'off');
        }
        AgentCommands::audit($by, 'RzPKI: instellingen', 'server=' . setting('pki_server', '0') . ' agents=' . setting('pki_agent_ca', '0')
            . ' terugval=' . setting('pki_fallback', '1') . ' mtls=' . setting('pki_mtls', 'off') . ' intrekken=' . setting('pki_revoke', '0'));
        return ['ok' => true];
    }

    // ------------------------------------------------------------------ de API van RzPKI

    /** Root + de gewone CA's in één bestand (de API kan ook een certificaat van een andere CA hebben) */
    private static function caBundle(): string
    {
        $f = tempnam(sys_get_temp_dir(), 'rzpki');
        $sys = '';
        foreach ([openssl_get_cert_locations()['default_cert_file'] ?? '', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/certs/ca-certificates.crt'] as $c) {
            if ($c !== '' && is_readable($c)) {
                $sys = (string) file_get_contents($c);
                break;
            }
        }
        file_put_contents($f, self::root() . "\n" . $sys);
        return $f;
    }

    /**
     * Een verzoek aan de API van RzPKI (met controle van het certificaat)
     * @param array<string, mixed>|null $body
     * @return array{code: int, data: array<mixed>, error: string}
     */
    public static function api(string $method, string $path, ?array $body = null): array
    {
        $test = $GLOBALS['pki_api_fake'] ?? null;   // tests
        if (is_callable($test)) {
            return $test($method, $path, $body);
        }
        if (!self::on()) {
            return ['code' => 0, 'data' => [], 'error' => t('RzPKI is nog niet ingesteld (adres, token en root)')];
        }
        $ca = self::caBundle();
        try {
            $ch = curl_init(self::url() . $path);
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => array_merge(['Authorization: Bearer ' . (string) setting('pki_token', ''), 'Accept: application/json'],
                    $body !== null ? ['Content-Type: application/json'] : []),
                CURLOPT_POSTFIELDS => $body !== null ? (string) json_encode($body, JSON_UNESCAPED_SLASHES) : null,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'RzSense/' . RZMON_VERSION,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CAINFO => $ca,
            ]);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
        } finally {
            @unlink($ca);
        }
        if ($raw === false) {
            return ['code' => 0, 'data' => [], 'error' => t('Geen verbinding met RzPKI: {e}', ['e' => $err])];
        }
        $d = json_decode((string) $raw, true);
        $d = is_array($d) ? $d : [];
        $msg = $code >= 200 && $code < 300 ? '' : 'HTTP ' . $code . (isset($d['error']) ? ': ' . mb_substr((string) $d['error'], 0, 300) : '');
        return ['code' => $code, 'data' => $d, 'error' => $msg];
    }

    /**
     * 1.425.0: een openbaar bestand van RzPKI ophalen (de CRL), met dezelfde controle van het certificaat als de API
     * @return array{code: int, body: string, error: string}
     */
    public static function raw(string $path): array
    {
        if (!self::on()) {
            return ['code' => 0, 'body' => '', 'error' => t('RzPKI is nog niet ingesteld (adres, token en root)')];
        }
        $ca = self::caBundle();
        try {
            $ch = curl_init(self::url() . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'RzSense/' . RZMON_VERSION, CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CAINFO => $ca, CURLOPT_MAXFILESIZE => 2_000_000]);
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
        } finally {
            @unlink($ca);
        }
        if ($raw === false) {
            return ['code' => 0, 'body' => '', 'error' => t('Geen verbinding met RzPKI: {e}', ['e' => $err])];
        }
        return ['code' => $code, 'body' => (string) $raw, 'error' => $code === 200 ? '' : 'HTTP ' . $code];
    }

    /**
     * Verbinding testen: wie is de token, keurt hij zelf goed, en is het dezelfde root?
     * @return array<string, mixed>
     */
    public static function test(): array
    {
        $me = self::api('GET', '/api/v1/me');
        if ($me['error'] !== '') {
            $r = ['ok' => false, 'error' => $me['error']];
        } else {
            $ca = self::api('GET', '/api/v1/ca');
            $root = (string) ($ca['data']['root'] ?? '');
            $inter = (string) ($ca['data']['intermediate'] ?? '');
            if ($ca['error'] !== '' || self::fp($root) !== self::rootFp()) {
                $r = ['ok' => false, 'error' => $ca['error'] !== '' ? $ca['error'] : t('RzPKI gebruikt een andere root dan je bevestigd hebt')];
            } elseif ($inter === '' || self::verify($inter, '', true) !== null) {
                $r = ['ok' => false, 'error' => t('Het tussencertificaat van RzPKI hoort niet bij de root')];
            } else {
                $s = self::state();
                $s['inter'] = trim($inter) . "\n";
                self::saveState($s);
                $r = ['ok' => true, 'user' => (string) ($me['data']['username'] ?? ''), 'role' => (string) ($me['data']['role'] ?? ''),
                    'auto' => !empty($me['data']['auto_approve']), 'token' => (string) ($me['data']['token'] ?? ''), 'fqdn' => (string) ($ca['data']['fqdn'] ?? '')];
                if (!$r['auto']) {
                    $r['warn'] = t('Deze token keurt niet zelf goed: aanvragen wachten in RzPKI tot iemand ze goedkeurt. RzSense kijkt elke paar minuten of ze klaar zijn.');
                }
            }
        }
        $s = self::state();
        $s['test'] = $r + ['at' => time()];
        self::saveState($s);
        if ($r['ok']) {
            self::ownIsPki(true);   // 1.423.1: meteen opnieuw kijken welk certificaat de agents zien
        }
        return $r;
    }

    // ------------------------------------------------------------------ sleutels, aanvragen en controle

    /**
     * Nieuwe sleutel (EC P-256) en aanvraag met deze namen
     * @param list<string> $sans
     * @return array{0: string, 1: string} [sleutel-PEM, CSR-PEM]
     */
    public static function keyAndCsr(string $cn, array $sans): array
    {
        $cnf = tempnam(sys_get_temp_dir(), 'rzcsr');
        $san = implode(',', array_map(static fn($n) => (filter_var($n, FILTER_VALIDATE_IP) ? 'IP:' : 'DNS:') . $n, $sans));
        file_put_contents($cnf, "[req]\ndistinguished_name = dn\nreq_extensions = ext\n[dn]\n[ext]\n" . ($san !== '' ? "subjectAltName = $san\n" : '') . "basicConstraints = CA:FALSE\n");
        try {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $csr = $key ? openssl_csr_new(['commonName' => $cn], $key, ['config' => $cnf, 'digest_alg' => 'sha256', 'req_extensions' => 'ext']) : false;
            if (!$key || !$csr || !openssl_csr_export($csr, $csrPem) || !openssl_pkey_export($key, $keyPem)) {
                throw new RuntimeException(t('Aanvraag maken mislukt: {e}', ['e' => (string) openssl_error_string()]));
            }
        } finally {
            @unlink($cnf);
        }
        return [(string) $keyPem, (string) $csrPem];
    }

    /** Vingerafdruk van de publieke sleutel (zoals curl --pinnedpubkey) van een certificaat, sleutel of CSR */
    public static function pin(string $pem): string
    {
        $pub = str_contains($pem, 'CERTIFICATE REQUEST') ? openssl_csr_get_public_key($pem) : openssl_pkey_get_public($pem);
        if ($pub === false && str_contains($pem, 'PRIVATE KEY')) {
            $priv = openssl_pkey_get_private($pem);
            $pub = $priv !== false ? $priv : false;
        }
        $d = $pub !== false ? openssl_pkey_get_details($pub) : false;
        if (!$d || empty($d['key'])) {
            return '';
        }
        return base64_encode(hash('sha256', (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', (string) $d['key'])), true));
    }

    /**
     * Klopt dit certificaat met de root (via het tussencertificaat)? null = goed, anders de reden
     * @param bool $ca het is zelf een tussencertificaat
     */
    public static function verify(string $pem, string $chain, bool $ca = false, int $purpose = X509_PURPOSE_ANY): ?string
    {
        $root = self::root();
        if ($root === '') {
            return t('Er is nog geen root bevestigd');
        }
        $dir = sys_get_temp_dir();
        $rf = tempnam($dir, 'rzroot');
        $uf = tempnam($dir, 'rzchain');
        try {
            file_put_contents($rf, $root);
            $inter = trim($chain . "\n" . (string) (self::state()['inter'] ?? ''));
            file_put_contents($uf, $inter !== '' ? $inter . "\n" : $root);
            $x = openssl_x509_read($pem);
            if ($x === false) {
                return t('Het certificaat kan niet gelezen worden');
            }
            $ok = openssl_x509_checkpurpose($x, $ca ? X509_PURPOSE_ANY : $purpose, [$rf], $uf);
            return $ok === true ? null : t('Het certificaat is niet door RzPKI uitgegeven (of verlopen)');
        } finally {
            @unlink($rf);
            @unlink($uf);
        }
    }

    // ------------------------------------------------------------------ 1. het servercertificaat

    /**
     * De namen voor het servercertificaat: die van het eigen certificaat, zonder localhost
     * @return list<string>
     */
    public static function serverNames(): array
    {
        return array_values(array_filter(OwnCert::names(), static fn($n) => !in_array($n, ['localhost', '127.0.0.1', '::1'], true)));
    }

    /** Is het certificaat dat de agents nu zien van RzPKI? (elk uur opnieuw bekeken) */
    public static function ownIsPki(bool $fresh = false): bool
    {
        $s = self::state();
        // 1.425.2: "ja" en "nee" allebei maar 5 minuten bewaren (was "ja" een uur: na een wissel terug naar het eigen
        // certificaat stuurde RzSense de agents dan nog een uur naar de root, en vielen ze terug op de vingerafdruk)
        if (!$fresh && (int) ($s['own_at'] ?? 0) > time() - 300) {
            return !empty($s['own_ok']);
        }
        $ok = false;
        if (self::root() !== '') {
            $c = OwnCert::current();
            $ok = !empty($c['pem']) && self::verify((string) $c['pem'], '', false, X509_PURPOSE_SSL_SERVER) === null;
        }
        $s = self::state();
        $s['own_ok'] = $ok;
        $s['own_at'] = time();
        self::saveState($s);
        return $ok;
    }

    /** 1.425.2: het certificaat op de poort van de agents is net gewisseld: de volgende keer opnieuw kijken */
    public static function forgetOwn(): void
    {
        $s = self::state();
        if (isset($s['own_at'])) {
            unset($s['own_at']);
            self::saveState($s);
        }
    }

    /** Helpt de hulpdienst al ergens mee? (één verzoek tegelijk in cert.request) */
    private static function helperBusy(): bool
    {
        return Certs::helperBusy();
    }

    /**
     * Elke paar minuten: het servercertificaat aanvragen, ophalen, koppelen, vernieuwen en het oude opruimen
     * @return string|null wat er gebeurde (voor het cronlog)
     */
    public static function serverCron(bool $now = false): ?string
    {
        if (setting('pki_server', '0') !== '1' || !self::on() || Reserve::role() === 'reserve') {
            return null;
        }
        $s = self::state();
        $sv = (array) ($s['server'] ?? []);
        if (!$now && (int) ($sv['check'] ?? 0) > time() - 300) {
            return null;
        }
        $sv['check'] = time();
        $msg = null;
        $row = !empty($sv['cert']) ? Certs::row((int) $sv['cert']) : null;
        if (!empty($sv['req'])) {
            if (self::helperBusy()) {
                return null;
            }
            // Wacht op goedkeuring in RzPKI
            $r = self::api('GET', '/api/v1/requests/' . (int) $sv['req']);
            $msg = self::serverResult($sv, $r);
        } elseif ($row && $row['state'] === 'staged') {
            $msg = null;   // de hulpdienst zet het neer
        } elseif ($row && $row['state'] === 'error') {
            $sv['err'] = (string) $row['error'];
            $sv['fail'] = time();
            $sv['cert'] = null;
        } elseif ($row && $row['state'] === 'ready' && empty($sv['bound']) && !self::helperBusy()) {
            $b = Certs::bind('agents', 'up:' . (int) $row['id'], 'RzPKI');
            $sv['bound'] = time();
            $sv['err'] = !empty($b['ok']) ? '' : (string) ($b['error'] ?? '');
            $msg = 'RzPKI: servercertificaat gekoppeld aan de agents';
        } else {
            // Oude certificaten van RzPKI opruimen zodra ze nergens meer aan gekoppeld zijn
            $gone = false;
            foreach ((array) ($sv['old'] ?? []) as $i => $old) {
                if (!Certs::row((int) $old)) {
                    unset($sv['old'][$i]);
                } elseif (!Certs::usedBy((int) $old) && !self::helperBusy()) {
                    Certs::delete((int) $old, 'RzPKI');
                    $gone = true;
                    break;
                }
            }
            $sv['old'] = array_values((array) ($sv['old'] ?? []));
            // 1.424.0: ook andere ongebruikte certificaten die RzSense zelf bij RzPKI aanvroeg (label "RzPKI …"), één per ronde
            if (!$gone && !self::helperBusy()) {
                foreach (Certs::unused() as $u) {
                    if (str_starts_with($u['label'], 'RzPKI ') && (string) (Certs::row($u['id'])['created_by'] ?? '') === 'RzPKI') {
                        Certs::delete($u['id'], 'RzPKI');
                        break;
                    }
                }
            }
            $why = self::serverNeed($row);
            if (!empty($sv['force'])) {   // 1.426.0: "Vernieuwen bij RzPKI" (knop)
                $why ??= 'vernieuwen';
                unset($sv['force']);
            }
            // 1.423.2: alleen om andere namen hooguit één keer per dag opnieuw aanvragen (nooit meer een lus als RzPKI
            // een naam weglaat of anders schrijft); nieuw of vernieuwen gaat gewoon
            if ($why === 'namen' && !$now && (int) ($sv['names_at'] ?? 0) > time() - 86400) {
                $why = null;
            }
            if ($why === 'namen') {
                $sv['names_at'] = time();
            }
            if ($why !== null && ($now || (int) ($sv['fail'] ?? 0) < time() - 3600) && !self::helperBusy()) {
                $msg = self::serverRequest($sv, $why);
            }
        }
        $s = self::state();
        $s['server'] = $sv;
        self::saveState($s);
        return $msg;
    }

    /**
     * 1.426.0: het certificaat van RzPKI dat nu voor de agents (poort 443) gekoppeld is, of null
     * @return array<string, mixed>|null
     */
    public static function agentsRow(): ?array
    {
        $to = (string) setting('cert_agents', 'own');
        if (!preg_match('/^up:(\d+)$/', $to, $m)) {
            return null;
        }
        $row = Certs::row((int) $m[1]);
        return $row && (string) $row['created_by'] === 'RzPKI' && str_starts_with((string) $row['label'], 'RzPKI ') ? $row : null;
    }

    /**
     * 1.426.0: "Vernieuwen" terwijl het certificaat van RzPKI in gebruik is: meteen een nieuw aanvragen bij RzPKI (het
     * zelfgemaakte certificaat blijft erbuiten). Het nieuwe gaat in twee stappen naar de agents, net als normaal.
     * @return array<string, mixed>
     */
    public static function renewNow(string $by): array
    {
        if (setting('pki_server', '0') !== '1' || !self::on()) {
            return ['ok' => false, 'error' => t('Het servercertificaat via RzPKI staat uit')];
        }
        if (self::helperBusy()) {
            return ['ok' => false, 'error' => t('De hulpdienst is nog bezig; probeer het over een minuut opnieuw')];
        }
        $s = self::state();
        if (!empty($s['server']['req'])) {
            return ['ok' => false, 'error' => t('Er wacht al een aanvraag op goedkeuring in RzPKI')];
        }
        $s['server'] = ['force' => 1, 'fail' => 0] + (array) ($s['server'] ?? []);
        self::saveState($s);
        $msg = self::serverCron(true);
        $sv = (array) (self::state()['server'] ?? []);
        AgentCommands::audit($by, 'RzPKI: servercertificaat vernieuwen', (string) $msg);
        if (!empty($sv['err'])) {
            return ['ok' => false, 'error' => (string) $sv['err']];
        }
        return ['ok' => true, 'msg' => (string) $msg, 'approval' => !empty($sv['req'])];
    }

    /**
     * 1.426.0: verloopt het certificaat van RzPKI voor de agents binnen 7 dagen en is er nog geen nieuw (RzPKI niet
     * bereikbaar, aanvraag niet goedgekeurd)? Dan terug naar het zelfgemaakte certificaat van RzSense (in twee stappen,
     * de agents krijgen eerst de vingerafdruk), zodat geen agent op een verlopen certificaat stuit. Komt er later een
     * nieuw certificaat van RzPKI, dan koppelt RzSense dat weer zoals altijd.
     */
    public static function fallbackCron(?int $now = null): ?string
    {
        $now ??= time();
        if (setting('pki_server', '0') !== '1' || Reserve::role() === 'reserve') {
            return null;
        }
        $row = self::agentsRow();
        $to = $row ? (int) strtotime((string) $row['not_after']) : 0;
        if (!$row || $to > $now + self::FALLBACK_DAYS * 86400 || OwnCert::next() || self::helperBusy()) {
            return null;
        }
        $s = self::state();
        $sv = (array) ($s['server'] ?? []);
        $new = !empty($sv['cert']) && (int) $sv['cert'] !== (int) $row['id'] ? Certs::row((int) $sv['cert']) : null;
        if (($new && in_array($new['state'], ['ready', 'staged'], true)) || (int) ($sv['fb_at'] ?? 0) > $now - 3600) {
            return null;   // er komt al een nieuw certificaat van RzPKI, of net geprobeerd
        }
        $s['server'] = ['fb_at' => $now] + $sv;
        self::saveState($s);
        $b = Certs::bind('agents', 'own', 'RzPKI');
        $days = max(0, (int) floor(($to - $now) / 86400));
        Monitor::notifySystem('🔐 ' . t('RzPKI-certificaat verloopt: terug naar het zelfgemaakte certificaat'),
            t('Het certificaat van RzPKI voor de agents verloopt over {n} dagen ({d}) en RzSense kreeg geen nieuw ({e}). Om de agents verbonden te houden, gaat RzSense terug naar zijn zelfgemaakte certificaat (de agents krijgen eerst de nieuwe vingerafdruk). Zodra RzPKI weer een certificaat geeft, gebruikt RzSense dat weer.',
                ['n' => $days, 'd' => date('d-m-Y', $to), 'e' => (string) ($sv['err'] ?? '') ?: t('geen antwoord')])
            . (empty($b['ok']) ? ' ' . t('Terugzetten mislukte: {e}', ['e' => (string) ($b['error'] ?? '')]) : ''), STATUS_WARN, 'system');
        return 'RzPKI: certificaat verloopt over ' . $days . ' dagen, terug naar het zelfgemaakte certificaat';
    }

    /** Een naam of IP-adres in één vaste schrijfwijze (IPv6 verkort, kleine letters) */
    public static function normName(mixed $n): string
    {
        $n = strtolower(trim((string) $n));
        $bin = filter_var($n, FILTER_VALIDATE_IP) ? @inet_pton($n) : false;
        return $bin !== false ? (string) inet_ntop($bin) : $n;
    }

    /**
     * Is er een (nieuw) servercertificaat nodig? null = nee, anders de reden
     * @param array<string, mixed>|null $row
     */
    public static function serverNeed(?array $row): ?string
    {
        if (!$row) {
            return 'nieuw';
        }
        $from = strtotime((string) $row['not_before']) ?: 0;
        $to = strtotime((string) $row['not_after']) ?: 0;
        if ($to <= 0 || time() >= $from + (int) (($to - $from) * self::RENEW)) {
            return 'vernieuwen';
        }
        // 1.423.2: namen gelijk schrijven: een IPv6-adres staat in het certificaat voluit (fddb:…:0:0:0:1) en bij RzSense
        // verkort (fddb:…::1); zonder dit vroeg RzSense elke paar minuten een nieuw certificaat aan
        $have = array_map([self::class, 'normName'], (array) json_decode((string) $row['names'], true));
        if (array_diff(array_map([self::class, 'normName'], self::serverNames()), $have)) {
            return 'namen';
        }
        return null;
    }

    /** @param array<string, mixed> $sv */
    private static function serverRequest(array &$sv, string $why): ?string
    {
        $names = self::serverNames();
        if (!$names) {
            $sv['err'] = t('Geen namen of IP-adressen voor het certificaat gevonden');
            $sv['fail'] = time();
            return null;
        }
        $dns = array_values(array_filter($names, static fn($n) => !filter_var($n, FILTER_VALIDATE_IP)));
        try {
            [$key, $csr] = self::keyAndCsr($dns[0] ?? $names[0], $names);
        } catch (Throwable $e) {
            $sv['err'] = $e->getMessage();
            $sv['fail'] = time();
            return null;
        }
        $kf = self::dir() . '/server.key';
        $old = umask(077);
        $okDir = is_dir(self::dir()) || @mkdir(self::dir(), 0700, true);
        $w = $okDir && @file_put_contents($kf, $key) !== false;
        umask($old);
        if (!$w) {
            $sv['err'] = t('Kan {f} niet schrijven', ['f' => $kf]);
            $sv['fail'] = time();
            return null;
        }
        @chmod($kf, 0600);
        $r = self::api('POST', '/api/v1/requests', ['template' => (string) setting('pki_tpl_server', self::TPL_SERVER), 'csr' => $csr,
            'note' => 'RzSense ' . $why . ': ' . implode(', ', array_slice($names, 0, 6))]);
        $sv['pin'] = self::pin($csr);
        return self::serverResult($sv, $r);
    }

    /**
     * Het antwoord van RzPKI op de aanvraag van het servercertificaat verwerken
     * @param array<string, mixed> $sv
     * @param array{code: int, data: array<mixed>, error: string} $r
     */
    private static function serverResult(array &$sv, array $r): ?string
    {
        $d = $r['data'];
        if ($r['error'] !== '') {
            $sv['err'] = $r['error'];
            $sv['fail'] = time();
            if ($r['code'] === 404) {
                $sv['req'] = null;
            }
            return 'RzPKI: servercertificaat mislukt: ' . $r['error'];
        }
        $status = (string) ($d['status'] ?? '');
        if ($status === 'pending') {
            $sv['req'] = (int) ($d['id'] ?? 0);
            $sv['err'] = '';
            return null;
        }
        $sv['req'] = null;
        if ($status !== 'issued' || empty($d['certificate'])) {
            $sv['err'] = t('RzPKI gaf geen certificaat ({s}) {e}', ['s' => $status, 'e' => (string) ($d['error'] ?? '')]);
            $sv['fail'] = time();
            @unlink(self::dir() . '/server.key');
            return 'RzPKI: ' . $sv['err'];
        }
        $cert = trim((string) $d['certificate']) . "\n";
        $chain = trim((string) ($d['chain'] ?? '')) . "\n";
        $key = (string) @file_get_contents(self::dir() . '/server.key');
        $err = self::verify($cert, $chain, false, X509_PURPOSE_SSL_SERVER);
        if ($err === null && ($key === '' || !openssl_x509_check_private_key($cert, $key))) {
            $err = t('Het certificaat hoort niet bij de sleutel die RzSense maakte');
        }
        if ($err !== null) {
            $sv['err'] = $err;
            $sv['fail'] = time();
            @unlink(self::dir() . '/server.key');
            return 'RzPKI: ' . $err;
        }
        try {
            $up = Certs::upload(['pem' => $cert . $chain, 'key' => $key, 'label' => 'RzPKI ' . date('Y-m-d')], 'RzPKI');
        } catch (InvalidArgumentException $e) {
            $sv['err'] = $e->getMessage();
            $sv['fail'] = time();
            return 'RzPKI: ' . $e->getMessage();
        } finally {
            @unlink(self::dir() . '/server.key');
        }
        if (!empty($sv['cert'])) {
            $sv['old'] = array_values(array_unique(array_merge((array) ($sv['old'] ?? []), [(int) $sv['cert']])));
        }
        $sv['cert'] = (int) $up['id'];
        // 1.425.0: het serienummer bewaren, om het later in RzPKI in te trekken (alleen de laatste 10)
        $sv['serials'] = array_slice(array_replace((array) ($sv['serials'] ?? []), [(string) $up['id'] => PkiRevoke::serialOf($cert)]), -10, null, true);
        $sv['bound'] = 0;
        $sv['err'] = '';
        $sv['fail'] = 0;
        $sv['issued'] = time();
        return 'RzPKI: nieuw servercertificaat ontvangen';
    }

    // ------------------------------------------------------------------ 2. de agents controleren met de root

    /** Mogen de agents het certificaat van RzSense met de root controleren? */
    public static function caOn(): bool
    {
        return setting('pki_agent_ca', '0') === '1' && self::root() !== '' && self::ownIsPki();
    }

    /**
     * De controle voor een adres met het eigen certificaat: "ca:<sha256 root>", met de vingerafdrukken erachter zolang de
     * terugval aan staat
     */
    public static function caSpec(string $pins): string
    {
        $spec = 'ca:' . self::rootFp();
        return setting('pki_fallback', '1') !== '0' && str_starts_with($pins, 'sha256//') ? "$spec;$pins" : $spec;
    }

    /** Naam (CN) van het clientcertificaat van een agent */
    public static function agentCn(int $hostId): string
    {
        return 'rzsense-agent-' . $hostId;
    }

    /**
     * Wat de agent meldt (pki) verwerken en wat hij terugkrijgt: de root, een verzoek om een sleutel, het certificaat
     * @param array<string, mixed> $host
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    public static function fromAgent(array $host, array $in, bool $encrypted): array
    {
        $p = $in['pki'] ?? null;
        if (!is_array($p) || !$encrypted) {
            return [];
        }
        $id = (int) $host['id'];
        $hex = static fn($v) => is_string($v) && preg_match('/^[0-9a-f]{64}$/', $v) ? $v : '';
        $prev = AgentData::get($id, 'pki') ?? [];
        $ca = in_array($p['ca'] ?? '', ['ok', 'fail', 'none'], true) ? (string) $p['ca'] : 'none';
        $key = is_string($p['key'] ?? null) && preg_match('/^[A-Za-z0-9+\/]{43}=$/', (string) $p['key']) ? (string) $p['key'] : '';
        $now = ['ca' => $ca, 'ca_fp' => $hex($p['ca_fp'] ?? null), 'have' => $hex($p['cert_fp'] ?? null), 'until' => max(0, (int) ($p['cert_until'] ?? 0)),
            'key' => $key, 'kind' => !empty($in['go']) || in_array($in['os'] ?? '', ['windows'], true) ? 'go' : 'bash', 'at' => time(),
            'fail_at' => $ca === 'fail' ? time() : (int) ($prev['fail_at'] ?? 0), 'told' => (int) ($prev['told'] ?? 0)];
        if ($ca === 'fail' && ($prev['ca'] ?? '') !== 'fail' && $now['told'] < time() - 86400) {
            $now['told'] = time();
            Monitor::sysInfo('cert', $id, (string) $host['name'], '🔐 ' . t('{h}: certificaat van RzSense niet met de RzPKI-root te controleren', ['h' => $host['name']]),
                static fn() => t('De agent kon het certificaat van RzSense niet met de root van RzPKI controleren en gebruikte de vingerafdruk (terugval). Kijk bij Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → RzPKI.'));
        }
        AgentData::put($id, 'pki', $now);
        $out = [];
        $root = self::root();
        $mt = setting('pki_mtls', 'off') !== 'off' && self::on();
        if ($root !== '' && (setting('pki_agent_ca', '0') === '1' || $mt) && $now['ca_fp'] !== self::rootFp()) {
            $out['pki_ca'] = $root;
        }
        if (!$mt) {
            return $out;
        }
        $c = AgentData::get($id, 'pki_cert') ?? [];
        if (is_string($p['csr'] ?? null) && $p['csr'] !== '') {
            self::takeCsr($host, (string) $p['csr'], $key, $c);
        }
        $iss = is_array($c['issued'] ?? null) ? $c['issued'] : null;
        if ($iss && $iss['fp'] !== $now['have'] && $key !== '' && $iss['pin'] === $key) {
            $out['pki_cert'] = (string) $iss['pem'] . (string) $iss['chain'];
        } elseif (self::needCert($c, $now) && !AgentData::raw($id, 'pki_csr')) {
            $out['pki_want'] = ['cn' => self::agentCn($id)];
        }
        return $out;
    }

    /**
     * Heeft deze agent een (nieuw) clientcertificaat nodig?
     * @param array<string, mixed> $c pki_cert
     * @param array<string, mixed> $a pki (wat de agent meldt)
     */
    public static function needCert(array $c, array $a): bool
    {
        if (!empty($c['req']) || ($a['key'] ?? '') !== '' || (int) ($c['err_at'] ?? 0) > time() - 3600) {
            return false;   // wacht op RzPKI, de agent heeft al een sleutel klaar, of het ging net mis
        }
        $iss = is_array($c['issued'] ?? null) ? $c['issued'] : null;
        if (!$iss || ($a['have'] ?? '') !== $iss['fp']) {
            return true;
        }
        return time() >= (int) $iss['from'] + (int) (((int) $iss['until'] - (int) $iss['from']) * self::RENEW);
    }

    /**
     * Een aanvraag (CSR) van een agent controleren en klaarzetten voor RzPKI
     * @param array<string, mixed> $host
     * @param array<string, mixed> $c pki_cert
     */
    public static function takeCsr(array $host, string $csr, string $key, array $c): ?string
    {
        $id = (int) $host['id'];
        if (strlen($csr) > 8000 || !str_contains($csr, '-----BEGIN CERTIFICATE REQUEST-----')) {
            return 'vorm';
        }
        $subj = @openssl_csr_get_subject($csr, false);
        if (!is_array($subj) || (string) ($subj['commonName'] ?? '') !== self::agentCn($id)) {
            return 'naam';
        }
        $pub = @openssl_csr_get_public_key($csr);
        $d = $pub !== false ? openssl_pkey_get_details($pub) : false;
        $okKey = $d && (($d['type'] === OPENSSL_KEYTYPE_EC && ($d['ec']['curve_name'] ?? '') === 'prime256v1') || ($d['type'] === OPENSSL_KEYTYPE_RSA && (int) $d['bits'] >= 2048));
        $pin = self::pin($csr);
        if (!$okKey || $pin === '' || $pin !== $key) {
            return 'sleutel';
        }
        if ($pin === ($c['req_pin'] ?? '') || $pin === ($c['issued']['pin'] ?? '') || (int) ($c['err_at'] ?? 0) > time() - 3600) {
            return null;   // al aangevraagd, al uitgegeven, of het ging net mis
        }
        $q = AgentData::get($id, 'pki_csr');
        if (($q['pin'] ?? '') !== $pin) {
            AgentData::put($id, 'pki_csr', ['pem' => $csr, 'pin' => $pin, 'at' => time()]);
        }
        return null;
    }

    /** Elke minuut: aanvragen van agents naar RzPKI sturen en wachtende ophalen */
    public static function agentCron(): ?string
    {
        if (setting('pki_mtls', 'off') === 'off' || !self::on() || Reserve::role() === 'reserve') {
            return null;
        }
        $n = 0;
        foreach (q("SELECT d.host_id, d.value, h.name FROM agent_data d JOIN hosts h ON h.id = d.host_id WHERE d.metric = 'pki_csr' LIMIT 10")->fetchAll() as $r) {
            $q = json_decode((string) $r['value'], true) ?: [];
            $res = self::api('POST', '/api/v1/requests', ['template' => (string) setting('pki_tpl_agent', self::TPL_AGENT), 'csr' => (string) ($q['pem'] ?? ''),
                'note' => 'RzSense-agent ' . $r['name']]);
            AgentData::put((int) $r['host_id'], 'pki_csr', null);
            self::agentResult((int) $r['host_id'], $res, (string) ($q['pin'] ?? ''));
            $n++;
        }
        foreach (q("SELECT host_id, value FROM agent_data WHERE metric = 'pki_cert'")->fetchAll() as $r) {
            $c = json_decode((string) $r['value'], true) ?: [];
            if (!empty($c['req']) && (int) ($c['req_at'] ?? 0) < time() - 120 && $n < 20) {
                self::agentResult((int) $r['host_id'], self::api('GET', '/api/v1/requests/' . (int) $c['req']), (string) ($c['req_pin'] ?? ''));
                $n++;
            }
        }
        return $n ? "RzPKI: $n aanvraag/aanvragen van agents" : null;
    }

    /**
     * Het antwoord van RzPKI voor een agent verwerken
     * @param array{code: int, data: array<mixed>, error: string} $r
     */
    public static function agentResult(int $hostId, array $r, string $pin): void
    {
        $c = AgentData::get($hostId, 'pki_cert') ?? [];
        $d = $r['data'];
        $status = (string) ($d['status'] ?? '');
        if ($r['error'] === '' && $status === 'pending') {
            $c = array_merge($c, ['req' => (int) ($d['id'] ?? 0), 'req_pin' => $pin, 'req_at' => time(), 'err' => '']);
        } elseif ($r['error'] === '' && $status === 'issued' && !empty($d['certificate'])) {
            $cert = trim((string) $d['certificate']) . "\n";
            $chain = trim((string) ($d['chain'] ?? '')) . "\n";
            $err = self::verify($cert, $chain, false, X509_PURPOSE_SSL_CLIENT);
            if ($err === null && self::pin($cert) !== $pin) {
                $err = t('Het certificaat hoort niet bij de sleutel van de agent');
            }
            if ($err !== null) {
                $c = array_merge($c, ['req' => null, 'err' => $err, 'err_at' => time()]);
            } else {
                $i = Certs::info($cert);
                $iss = ['pem' => $cert, 'chain' => $chain, 'fp' => self::fp($cert), 'pin' => $pin, 'from' => $i['from'], 'until' => $i['to'],
                    'serial' => (string) ((openssl_x509_parse($cert) ?: [])['serialNumberHex'] ?? ''), 'at' => time()];
                $certs = array_values(array_filter((array) ($c['certs'] ?? []), static fn($x) => is_array($x) && (int) ($x['until'] ?? 0) > time() && $x['fp'] !== $iss['fp']));
                array_unshift($certs, ['fp' => $iss['fp'], 'until' => $iss['until'], 'serial' => $iss['serial']]);
                if (is_array($c['issued'] ?? null)) {
                    PkiRevoke::agentReplaced($hostId, $c['issued'], $iss['fp']);   // 1.425.0: het vorige intrekken
                }
                $c = array_merge($c, ['issued' => $iss, 'certs' => array_slice($certs, 0, 3), 'req' => null, 'req_pin' => '', 'err' => '', 'err_at' => 0]);
            }
        } else {
            $e = $r['error'] !== '' ? $r['error'] : t('RzPKI gaf geen certificaat ({s}) {e}', ['s' => $status, 'e' => (string) ($d['error'] ?? '')]);
            $c = array_merge($c, ['req' => $r['code'] === 0 ? ($c['req'] ?? null) : null, 'err' => $e, 'err_at' => time()]);
        }
        AgentData::put($hostId, 'pki_cert', $c);
    }

    // ------------------------------------------------------------------ 3. mTLS: het clientcertificaat bij binnenkomst

    /**
     * Het clientcertificaat van dit verzoek bekijken. Geeft een reden terug als het geweigerd moet worden (controleren),
     * anders null. Alleen op de virtuele host van het eigen certificaat (RZ_PKI), niet via een relay.
     * @param array<string, mixed> $host
     * @param array<string, mixed> $server $_SERVER
     */
    public static function mtls(array $host, array $server): ?string
    {
        $mode = (string) setting('pki_mtls', 'off');
        if ($mode === 'off' || Relay::current() !== null) {
            return null;
        }
        if (empty($server['RZ_PKI']) && empty($server['REDIRECT_RZ_PKI'])) {
            return null;   // niet via de poort van het eigen certificaat (bv. via je reverse proxy)
        }
        $id = (int) $host['id'];
        $verify = (string) ($server['SSL_CLIENT_VERIFY'] ?? '');
        $pem = (string) ($server['SSL_CLIENT_CERT'] ?? '');
        if (str_contains($pem, '%')) {
            $pem = rawurldecode($pem);   // nginx: $ssl_client_escaped_cert
        }
        $c = AgentData::get($id, 'pki_cert') ?? [];
        $known = array_column(array_filter((array) ($c['certs'] ?? []), 'is_array'), 'fp');
        $fp = $verify === 'SUCCESS' && $pem !== '' ? self::fp($pem) : '';
        $res = $fp !== '' ? (in_array($fp, $known, true) ? 'ok' : 'other') : ($verify === '' || $verify === 'NONE' ? 'none' : 'bad');
        if ($fp !== '' && PkiRevoke::isRevoked(PkiRevoke::serialOf($pem))) {
            $res = 'revoked';   // 1.425.1: ingetrokken in RzPKI (volgens de CRL)
        }
        $prev = AgentData::get($id, 'pki_mtls') ?? [];
        if (($prev['r'] ?? '') !== $res || (int) ($prev['at'] ?? 0) < time() - 600) {
            AgentData::put($id, 'pki_mtls', ['r' => $res, 'at' => time(), 'fp' => $fp]);
        }
        $a = AgentData::get($id, 'pki') ?? [];
        $active = in_array((string) ($a['have'] ?? ''), $known, true) && (self::state()['web']['state'] ?? '') === 'ok';
        if ($mode !== 'enforce' || $res === 'ok' || !$active) {
            return null;
        }
        return match ($res) {
            'none' => t('geen clientcertificaat (mTLS verplicht)'),
            'other' => t('clientcertificaat hoort niet bij deze server'),
            'revoked' => t('clientcertificaat is ingetrokken in RzPKI'),
            default => t('clientcertificaat ongeldig ({v})', ['v' => mb_substr($verify, 0, 60)]),
        };
    }

    // ------------------------------------------------------------------ de webserver: om een clientcertificaat vragen

    /** Root + tussencertificaat: waarmee de webserver clientcertificaten controleert */
    public static function bundle(): string
    {
        return trim(self::root()) . "\n" . trim((string) (self::state()['inter'] ?? '')) . "\n";
    }

    /** Moet de webserver om een clientcertificaat vragen? */
    public static function webWanted(): bool
    {
        return setting('pki_mtls', 'off') !== 'off' && self::root() !== '' && !empty(self::state()['inter']);
    }

    /** Wat de webserver nu hoort te hebben (root, tussencertificaat en de CRL), om te zien of hij bijgewerkt moet worden */
    public static function webHash(): string
    {
        return self::webWanted() ? hash('sha256', self::bundle()) : 'off';
    }

    /** Elke minuut: de webserver bijwerken als de keuze, de root of de CRL veranderde */
    public static function webCron(): ?string
    {
        $want = self::webWanted();
        $hash = self::webHash();
        $s = self::state();
        $w = (array) ($s['web'] ?? []);
        if (($w['hash'] ?? ($want ? '' : 'off')) === $hash && ($w['state'] ?? '') !== 'pending') {
            // 1.425.3: elke 10 minuten nakijken of de webserver het echt nog heeft (het blok kon uit Apache verdwijnen
            // terwijl RzSense dacht dat het er stond); zo niet, dan opnieuw instellen
            if (in_array($w['state'] ?? '', ['ok', 'off'], true) && (int) ($w['chk'] ?? 0) < time() - 600) {
                $s['web']['chk'] = time();
                self::saveState($s);
                $has = self::webPresent();
                if ($has === null || $has === $want) {
                    return null;
                }
                $w['fail'] = 0;
            } else {
                return null;
            }
        }
        if (($w['state'] ?? '') === 'pending' && (int) ($w['at'] ?? 0) > time() - 300) {
            return null;   // de hulpdienst is bezig
        }
        if ((int) ($w['fail'] ?? 0) > time() - 3600 && ($w['hash'] ?? '') === $hash && ($w['state'] ?? '') === 'error') {
            return null;
        }
        if (rz_container()) {
            $r = self::webApply();
        } elseif (OwnCert::via() === 'helper') {
            if (is_file(Installer::HELPER_DIR . '/cert.request')) {
                return null;
            }
            $tmp = Installer::HELPER_DIR . '/cert.request.tmp';
            $ok = @file_put_contents($tmp, (string) json_encode(['nonce' => bin2hex(random_bytes(16)), 'by' => 'RzSense', 'action' => 'pki_web'])) !== false
                && @rename($tmp, Installer::HELPER_DIR . '/cert.request');
            $r = $ok ? ['ok' => true, 'pending' => true] : ['ok' => false, 'error' => t('Kan geen verzoek neerzetten in {dir}', ['dir' => Installer::HELPER_DIR])];
        } else {
            $r = ['ok' => false, 'error' => t('Hiervoor is de hulpdienst nodig, of voer uit: {c}', ['c' => OwnCert::cliCommand() . ' --pki-web'])];
        }
        $s = self::state();
        $s['web'] = ['state' => !empty($r['pending']) ? 'pending' : (!empty($r['ok']) ? ($want ? 'ok' : 'off') : 'error'), 'error' => (string) ($r['error'] ?? ''),
            'hash' => $hash, 'at' => time(), 'fail' => empty($r['ok']) ? time() : 0];
        self::saveState($s);
        return !empty($r['ok']) ? null : 'RzPKI webserver: ' . ($r['error'] ?? '');
    }

    /**
     * 1.425.3: vraagt de webserver nu echt om een clientcertificaat? true/false, of null als RzSense dat niet kan zien
     * (het bestand is niet te lezen of niet gevonden)
     */
    public static function webPresent(): ?bool
    {
        if (isset($GLOBALS['pki_web_file'])) {   // tests
            $file = (string) $GLOBALS['pki_web_file'];
        } elseif (rz_container()) {
            return is_file(self::dir() . '/nginx-mtls.conf');
        } else {
            $file = (string) (OwnCert::paths()['from'] ?? '');
            if ($file === '' || $file === 'config.php') {
                return null;
            }
        }
        $conf = is_readable($file) ? @file_get_contents($file) : false;
        return $conf === false ? null : str_contains($conf, self::BEGIN);
    }

    /**
     * De webserver instellen (container: nginx; anders als root: Apache). Gaat de test mis, dan blijft het zoals het was.
     * @return array<string, mixed>
     */
    public static function webApply(): array
    {
        $want = self::webWanted();
        if (rz_container()) {
            $dir = self::dir();
            if ($want && !is_dir($dir) && !@mkdir($dir, 0750, true)) {
                return ['ok' => false, 'error' => t('Kan {f} niet maken', ['f' => $dir])];
            }
            if ($want && @file_put_contents("$dir/ca.pem", self::bundle()) === false) {
                return ['ok' => false, 'error' => t('Kan {f} niet schrijven', ['f' => "$dir/ca.pem"])];
            }
            // 1.425.1: geen CRL in nginx meer. De CRL van RzPKI (step-ca) heeft een Issuing Distribution Point dat niet bij het
            // CRL-adres in de certificaten past; OpenSSL vond dan geen geldige CRL en nginx weigerde elke agent met een
            // clientcertificaat. RzSense controleert ingetrokken serienummers nu zelf (Pki::mtls).
            @unlink("$dir/crl.pem");
            $conf = $want ? "# RzSense: om een clientcertificaat van RzPKI vragen (mTLS); niet zelf wijzigen\n"
                . "ssl_client_certificate $dir/ca.pem;\nssl_verify_client optional;\nssl_verify_depth 3;\n" : null;
            return LetsEncrypt::swap("$dir/nginx-mtls.conf", $conf, ['nginx', '-t', '-q', '-e', '/dev/stderr', '-c', LetsEncrypt::NGINX_MAIN],
                ['nginx', '-s', 'reload', '-e', '/dev/stderr', '-c', LetsEncrypt::NGINX_MAIN]);
        }
        $p = OwnCert::paths();
        $file = (string) ($p['from'] ?? '');
        if ($file === '' || $file === 'config.php' || !is_file($file)) {
            return ['ok' => false, 'error' => t('De virtuele host van het eigen certificaat is niet gevonden (alleen Apache van de installatie)')];
        }
        $deb = str_starts_with($file, '/etc/apache2/');
        $bundle = '/etc/pki/rzsense/rzpki-ca.pem';
        if ($want) {
            if (!is_dir(dirname($bundle)) && !@mkdir(dirname($bundle), 0755, true)) {
                return ['ok' => false, 'error' => t('Kan {f} niet maken', ['f' => dirname($bundle)])];
            }
            if (@file_put_contents($bundle, self::bundle()) === false) {
                return ['ok' => false, 'error' => t('Kan {f} niet schrijven', ['f' => $bundle])];
            }
            @chmod($bundle, 0644);
        }
        @unlink('/etc/pki/rzsense/rzpki-crl.pem');   // 1.425.1: geen CRL meer in de webserver (zie hierboven)
        $new = self::apacheBlock((string) file_get_contents($file), $want ? $bundle : null);
        if ($new === null) {
            return ['ok' => false, 'error' => t('In {f} staat geen SSLCertificateKeyFile', ['f' => $file])];
        }
        $ctl = $deb ? 'apache2ctl' : (is_executable('/usr/sbin/apachectl') ? '/usr/sbin/apachectl' : 'apachectl');
        return LetsEncrypt::swap($file, $new, [$ctl, 'configtest'], ['systemctl', 'reload', $deb ? 'apache2' : 'httpd']);
    }

    /**
     * Als root (hulpdienst of terminal): de webserver instellen en de uitkomst bewaren
     * @return array<string, mixed>
     */
    public static function helperWeb(string $by): array
    {
        $r = self::webApply();
        $want = self::webWanted();
        $s = self::state();
        $s['web'] = ['state' => !empty($r['ok']) ? ($want ? 'ok' : 'off') : 'error', 'error' => (string) ($r['error'] ?? ''),
            'hash' => self::webHash(), 'at' => time(), 'fail' => empty($r['ok']) ? time() : 0];
        self::saveState($s);
        AgentCommands::audit($by, 'RzPKI: webserver', $want ? 'om clientcertificaat vragen' : 'niet meer om clientcertificaat vragen');
        return $r;
    }

    /**
     * Het blok van RzPKI in de Apache-vhost zetten (na SSLCertificateKeyFile) of weghalen (bundel null)
     * @return string|null null als er geen SSLCertificateKeyFile is
     */
    public static function apacheBlock(string $conf, ?string $bundle): ?string
    {
        $conf = (string) preg_replace('/^[ \t]*' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . "[ \t]*\r?\n/ms", '', $conf);
        if ($bundle === null) {
            return $conf;
        }
        if (!preg_match('/^([ \t]*)SSLCertificateKeyFile[^\n]*\n/mi', $conf, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $in = $m[1][0];
        $block = "$in" . self::BEGIN . "\n{$in}SSLCACertificateFile $bundle\n{$in}SSLVerifyClient optional\n{$in}SSLVerifyDepth 3\n"
            . "{$in}SSLOptions +StdEnvVars +ExportCertData\n{$in}SetEnv RZ_PKI 1\n$in" . self::END . "\n";
        $at = (int) $m[0][1] + strlen($m[0][0]);
        return substr($conf, 0, $at) . $block . substr($conf, $at);
    }

    // ------------------------------------------------------------------ cron en overzicht

    /** Elke minuut (cron/run.php) */
    public static function cron(): ?string
    {
        $s = self::state();
        if (self::on() && empty($s['inter']) && (int) ($s['test']['at'] ?? 0) < time() - 3600) {
            self::test();   // het tussencertificaat is nodig om certificaten te controleren
        }
        $out = array_filter([PkiRevoke::crlCron(), self::webCron(), self::serverCron(), self::fallbackCron(), self::agentCron(), PkiRevoke::cron()]);
        if (setting('pki_agent_ca', '0') === '1') {
            self::ownIsPki();
        }
        return $out ? implode('; ', $out) : null;
    }

    /**
     * 1.424.1: hoe een agent het adres controleert waarmee hij rapporteert: 'relay' (via een relay), 'ca' (een publiek
     * vertrouwd certificaat, bv. Let's Encrypt: dan geen vingerafdruk en geen root), 'http', 'own' (het eigen
     * certificaat van RzSense: vingerafdruk of root), 'other', 'err' of '' (onbekend). Alleen wat al bekend is, geen
     * nieuwe verbinding.
     */
    public static function via(string $url): string
    {
        $url = rtrim($url, '/');
        if ($url === '') {
            return '';
        }
        if (Relay::pinForUrl($url) !== null) {
            return 'relay';
        }
        $k = (string) (AgentCrypto::urlTrust($url, false, false)['kind'] ?? '');
        return $k === 'unknown' ? '' : $k;
    }

    /** @return array<string, mixed> voor de pagina Certificaten (zonder token en zonder sleutels) */
    public static function overview(): array
    {
        $s = self::state();
        $root = self::root();
        $ri = $root !== '' ? Certs::info($root) : null;
        $sv = (array) ($s['server'] ?? []);
        $row = !empty($sv['cert']) ? Certs::row((int) $sv['cert']) : null;
        $agents = [];
        foreach (q("SELECT id, name, os, agent_version, relay_on, agent_url FROM hosts WHERE mode = 'agent' AND enabled = 1 ORDER BY name")->fetchAll() as $h) {
            $a = AgentData::get((int) $h['id'], 'pki');
            $c = AgentData::get((int) $h['id'], 'pki_cert') ?? [];
            $m = AgentData::get((int) $h['id'], 'pki_mtls') ?? [];
            $iss = is_array($c['issued'] ?? null) ? $c['issued'] : null;
            $agents[] = ['id' => (int) $h['id'], 'name' => (string) $h['name'], 'os' => (string) $h['os'], 'version' => (string) $h['agent_version'],
                'can' => $a !== null, 'ca' => (string) ($a['ca'] ?? ''), 'kind' => (string) ($a['kind'] ?? ''), 'relay' => (int) ($h['relay_on'] ?? 0) === 1,
                'via' => self::via((string) ($h['agent_url'] ?? '')),
                'cert' => $iss ? ['until' => (int) $iss['until'], 'serial' => (string) $iss['serial'], 'installed' => ($a['have'] ?? '') === $iss['fp']] : null,
                'pending' => !empty($c['req']) || AgentData::raw((int) $h['id'], 'pki_csr') !== null || ($a['key'] ?? '') !== '',
                'err' => (string) ($c['err'] ?? ''), 'mtls' => (string) ($m['r'] ?? ''), 'mtls_at' => (int) ($m['at'] ?? 0)];
        }
        return [
            'url' => (string) setting('pki_url', ''), 'token' => (string) setting('pki_token', '') !== '', 'on' => self::on(),
            'root' => $ri ? ['fp' => self::rootFp(), 'subject' => (string) ((openssl_x509_parse($root) ?: [])['subject']['CN'] ?? $ri['subject']), 'to' => $ri['to']] : null,
            'inter' => !empty($s['inter']), 'tpl_server' => (string) setting('pki_tpl_server', self::TPL_SERVER), 'tpl_agent' => (string) setting('pki_tpl_agent', self::TPL_AGENT),
            'server' => setting('pki_server', '0') === '1', 'agent_ca' => setting('pki_agent_ca', '0') === '1', 'fallback' => setting('pki_fallback', '1') !== '0',
            'mtls' => (string) setting('pki_mtls', 'off'), 'test' => $s['test'] ?? null, 'own_ok' => !empty($s['own_ok']),
            'srv' => ['cert' => $row ? ['id' => (int) $row['id'], 'label' => (string) $row['label'], 'to' => (string) $row['not_after'], 'state' => (string) $row['state'],
                'bound' => setting('cert_agents', 'own') === 'up:' . (int) $row['id']] : null, 'req' => (int) ($sv['req'] ?? 0), 'err' => (string) ($sv['err'] ?? '')],
            'web' => $s['web'] ?? null, 'container' => rz_container(), 'agents' => $agents, 'revoke' => PkiRevoke::overview(),
        ];
    }
}
