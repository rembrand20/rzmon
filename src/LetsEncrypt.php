<?php
declare(strict_types=1);

/**
 * Let's Encrypt-certificaat voor het beheeradres (Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → Let's Encrypt).
 *
 * Aanvragen gaat met certbot (EPEL op Rocky, Debian in de container) via HTTP-01 met --webroot: Let's Encrypt haalt een
 * controlebestand op via http://<domein>/.well-known/acme-challenge/…, dat de webserver uit WEBROOT geeft. Certbot
 * verandert zelf niets aan de webserver; dat doet RzSense hier, met een test vooraf en terugzetten als het misgaat.
 *
 * Koppelen: een eigen virtuele host op de domeinnaam (SNI), náást het eigen certificaat van RzSense:
 * - gewone installatie (install-rocky.sh, Apache): zz-rzmon-letsencrypt.conf, een kopie van het 443-blok van rzmon.conf
 *   met de domeinnaam en het Let's Encrypt-certificaat. De naam begint met zz, zodat rzmon.conf de standaard op poort
 *   443 blijft: agents die via het IP-adres verbinden (zonder SNI) zien zo nog steeds het eigen, vastgezette certificaat;
 * - container: een eigen https-poort in nginx (instelbaar op de kaart, anders RZMON_TLS_PORT, standaard 9443;
 *   de firewall van de host stuurt 443 daarheen).
 *
 * Alles wat root nodig heeft (certbot, Apache) gaat via de hulpdienst: de webpagina zet alleen een verzoek neer
 * (acme.request); systemd start dan als root `php install/install.php --acme --helper`, dat alles opnieuw controleert.
 * In de container draait RzSense zonder root en doet het dat zelf, als www-data, op de achtergrond.
 * Vernieuwen: elke dag vraagt RzSense certbot om te vernieuwen (certbot doet pas iets 30 dagen voor het verloopt).
 *
 * Via DNS (DNS-01, voor wie poort 80 niet vrij heeft en geen API bij zijn DNS-provider): één keer een NS-record dat
 * _acme-challenge.<domein> delegeert aan deze server. Tijdens een aanvraag of vernieuwing start RzSense een klein
 * DNS-servertje (src/AcmeDns.php, poort 8053; de firewall stuurt 53 daarheen) dat alleen die naam beantwoordt, en
 * certbot zet de controlecode via een hook (install.php --acme-hook). Koppelen aan de webserver gaat hetzelfde.
 *
 * Kan je DNS-beheer geen NS-record op een subdomein (bv. STRATO), dan nog twee manieren (1.390.0):
 * - acmedns: één keer een CNAME _acme-challenge.<domein> → een naam bij een acme-dns-server (standaard auth.acme-dns.io).
 *   RzSense meldt zich daar aan en zet bij elke aanvraag of vernieuwing de code via hun API; geen poort 53 nodig;
 * - manual: RzSense toont de code, jij zet hem als TXT-record; RzSense kijkt via de openbare DNS tot hij er staat.
 *   Vernieuwen kan dan niet vanzelf: RzSense meldt het 30 dagen vooraf.
 */
final class LetsEncrypt
{
    public const WEBROOT = Installer::HELPER_DIR . '/acme';
    public const APACHE_MAIN = '/etc/httpd/conf.d/rzmon.conf';
    public const APACHE_LE = '/etc/httpd/conf.d/zz-rzmon-letsencrypt.conf';
    public const NGINX_LE = '/tmp/rzsense-le.conf';
    public const NGINX_MAIN = '/tmp/rzsense-nginx.conf';
    public const TLS_PORT = 9443;           // container: standaard https-poort voor Let's Encrypt
    public const RENEW_DAYS = 30;           // certbot vernieuwt vanaf zoveel dagen voor het verloopt
    private const HB = 15;                  // het statusbestand wordt minstens zo vaak bijgewerkt terwijl het loopt
    private const ACTIONS = ['test', 'issue', 'renew', 'force', 'remove', 'deploy'];

    // ------------------------------------------------------------------ waar en hoe

    /** container | apache | none */
    public static function mode(): string
    {
        if (rz_container()) {
            return 'container';
        }
        return is_file(self::APACHE_MAIN) ? 'apache' : 'none';
    }

    /** Hoe het hier kan: direct (container), helper (hulpdienst als root), cli (alleen in de terminal), none */
    public static function via(): string
    {
        $m = self::mode();
        if ($m === 'container') {
            return 'direct';
        }
        if ($m === 'none') {
            return 'none';
        }
        $h = Installer::HELPER_DIR;
        return is_file("$h/acme.installed") && is_writable($h) ? 'helper' : 'cli';
    }

    public static function cliCommand(string $action = 'issue', string $domain = ''): string
    {
        return 'sudo php ' . (realpath(SM_ROOT) ?: SM_ROOT) . '/install/install.php --acme ' . $action . ($domain !== '' ? ' ' . $domain : '');
    }

    /**
     * De poort waarop https met het Let's Encrypt-certificaat binnenkomt (op de server zelf).
     * Container: de poort die je op de kaart koos (le_tls_port), anders RZMON_TLS_PORT, anders 9443.
     */
    public static function tlsPort(): int
    {
        if (self::mode() !== 'container') {
            return 443;
        }
        $p = (int) self::fresh('le_tls_port');
        if ($p > 1023 && $p < 65536) {
            return $p;
        }
        return self::envTlsPort();
    }

    /** De https-poort uit de omgeving van de container (RZMON_TLS_PORT), anders 9443 */
    public static function envTlsPort(): int
    {
        $p = (int) (getenv('RZMON_TLS_PORT') ?: self::TLS_PORT);
        return $p > 1023 && $p < 65536 ? $p : self::TLS_PORT;
    }

    /**
     * Is deze poort vrij op de server? Nee als er al iets op luistert (bv. een mailserver als Axigen)
     * of als RzSense er niet op kan binden. De container draait met het netwerk van de host.
     */
    public static function portFree(int $port): bool
    {
        foreach (['127.0.0.1', '[::1]'] as $h) {
            $c = @stream_socket_client("tcp://$h:$port", $en, $es, 1);
            if ($c) {
                fclose($c);
                return false;
            }
        }
        $s = @stream_socket_server("tcp://0.0.0.0:$port", $en, $es);
        if (!$s) {
            return false;
        }
        fclose($s);
        return true;
    }

    /**
     * 1.389.1: de https-poort van de container zelf kiezen (bv. als 9443 al bezet is door een mailserver).
     * Controleert of de poort vrij is, zet nginx om en kijkt of RzSense er daarna echt op luistert;
     * lukt dat niet, dan blijft alles zoals het was.
     *
     * @return array<string, mixed> ok, error, port
     */
    public static function setTlsPort(int $port, string $by): array
    {
        if (self::mode() !== 'container') {
            return ['ok' => false, 'error' => t('Alleen in de container: bij een gewone installatie gebruikt Apache poort 443')];
        }
        if ($port === 0) {
            $port = self::envTlsPort();   // leeg: terug naar de standaard
        }
        if ($port < 1024 || $port > 65535) {
            return ['ok' => false, 'error' => t('Kies een poort van 1024 tot en met 65535 (RzSense draait in de container zonder root)')];
        }
        $taken = [self::httpPort() => t('de webpoort'), OwnCert::port() => t('de nooddeur'), AcmeDns::port() => t('het DNS-servertje')];
        if (isset($taken[$port])) {
            return ['ok' => false, 'error' => t('Poort {p} gebruikt RzSense al voor {w}', ['p' => $port, 'w' => $taken[$port]])];
        }
        $old = self::tlsPort();
        if ($port === $old) {
            save_setting('le_tls_port', (string) $port);
            return ['ok' => true, 'port' => $port, 'same' => true];
        }
        if (!self::portFree($port)) {
            return ['ok' => false, 'error' => t('Poort {p} is al in gebruik op deze server (door een ander programma). Kies een andere poort.', ['p' => $port])];
        }
        $prev = self::fresh('le_tls_port');
        save_setting('le_tls_port', (string) $port);
        $conf = is_file(self::NGINX_LE) ? (string) file_get_contents(self::NGINX_LE) : '';
        if ($conf !== '') {
            $new = (string) preg_replace('/^(\s*listen\s+(?:\[::\]:)?)\d+(\s)/m', '${1}' . $port . '$2', $conf);
            $r = self::swap(self::NGINX_LE, $new, ['nginx', '-t', '-q', '-e', '/dev/stderr', '-c', self::NGINX_MAIN],
                ['nginx', '-s', 'reload', '-e', '/dev/stderr', '-c', self::NGINX_MAIN]);
            $up = false;
            if ($r['ok']) {
                for ($i = 0; $i < 10 && !$up; $i++) {   // nginx herlaadt op de achtergrond: even wachten
                    usleep(300000);
                    $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 1);
                    if ($c) {
                        fclose($c);
                        $up = true;
                    }
                }
            }
            if (!$up) {
                save_setting('le_tls_port', $prev);
                if ($r['ok']) {
                    self::swap(self::NGINX_LE, $conf, ['nginx', '-t', '-q', '-e', '/dev/stderr', '-c', self::NGINX_MAIN],
                        ['nginx', '-s', 'reload', '-e', '/dev/stderr', '-c', self::NGINX_MAIN]);
                }
                return ['ok' => false, 'error' => $r['ok'] ? t('RzSense luistert niet op poort {p}; alles blijft zoals het was', ['p' => $port]) : (string) $r['error']];
            }
        }
        self::log("https-poort van de container: $old → $port (door $by)");
        AgentCommands::audit($by, 'Let\'s Encrypt', "https-poort $old → $port");
        return ['ok' => true, 'port' => $port, 'old' => $old];
    }

    /** De poort waarop http binnenkomt (op de server zelf): daar haalt Let's Encrypt het controlebestand */
    public static function httpPort(): int
    {
        if (self::mode() !== 'container') {
            return 80;
        }
        $p = (int) getenv('RZMON_WEB_PORT');
        return $p > 0 && $p < 65536 ? $p : 8080;
    }

    /** Map van certbot: standaard /etc/letsencrypt, in de container in het datavolume */
    public static function configDir(): string
    {
        return self::mode() === 'container' ? Installer::HELPER_DIR . '/letsencrypt' : '/etc/letsencrypt';
    }

    /** @return array{cert: string, key: string} */
    public static function certFiles(string $domain): array
    {
        $d = self::configDir() . '/live/' . $domain;
        return ['cert' => "$d/fullchain.pem", 'key' => "$d/privkey.pem"];
    }

    public static function certbot(): ?string
    {
        foreach (['/usr/bin/certbot', '/usr/local/bin/certbot', '/snap/bin/certbot'] as $c) {
            if (is_executable($c)) {
                return $c;
            }
        }
        return null;
    }

    /** Een domeinnaam waarvoor Let's Encrypt een certificaat geeft: geen IP-adres, geen *, minstens één punt */
    public static function validDomain(string $d): bool
    {
        $d = strtolower($d);
        if ($d === '' || strlen($d) > 253 || filter_var($d, FILTER_VALIDATE_IP) || !str_contains($d, '.')) {
            return false;
        }
        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $d)) {
            return false;
        }
        return !preg_match('/\.(local|lan|home|internal|localdomain|arpa|test|invalid|example)$/', $d) && $d !== 'localhost';
    }

    /** De manieren om te bewijzen dat het domein van jou is */
    public const METHODS = ['http', 'dns', 'acmedns', 'manual'];
    public const ACMEDNS_SERVER = 'https://auth.acme-dns.io';
    private const MANUAL_WAIT = 2400;   // met de hand: zo lang wacht RzSense tot het TXT-record er staat (40 minuten)

    /** Hoe RzSense bewijst dat het domein van jou is: http (poort 80), dns (NS-delegatie), acmedns (CNAME) of manual (TXT met de hand) */
    public static function method(): string
    {
        $m = self::fresh('le_method');
        return in_array($m, self::METHODS, true) ? $m : 'http';
    }

    /** Standaardnaam van de DNS-server voor de delegatie: acme.<bovenliggend domein> */
    public static function defaultNs(string $domain): string
    {
        $p = array_values(array_filter(explode('.', strtolower($domain))));
        if (count($p) < 2) {
            return '';
        }
        return 'acme.' . (count($p) > 2 ? implode('.', array_slice($p, 1)) : implode('.', $p));
    }

    public static function ns(string $domain): string
    {
        $n = strtolower(self::fresh('le_ns'));
        return self::validDomain($n) ? $n : self::defaultNs($domain);
    }

    /** De poort waarop je RzSense van buiten met https opent (443, of bv. 9443 als 443 al bezet is) */
    public static function extPort(): int
    {
        $p = (int) self::fresh('le_port');
        return $p > 0 && $p < 65536 ? $p : 443;
    }

    // ------------------------------------------------------------------ stand

    /** @return array<string, mixed> wat er aan staat: domain, active, to, fp, issued_at, renewed_at, error, error_at */
    public static function state(): array
    {
        $s = json_decode((string) self::fresh('le_state'), true);
        return is_array($s) ? $s : [];
    }

    /** @param array<string, mixed> $s */
    private static function saveState(array $s): void
    {
        save_setting('le_state', $s ? (string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '');
        save_setting('le_active', !empty($s['active']) ? '1' : '0');   // voor Status en functies
    }

    /** Een instelling rechtstreeks uit de database (een lang lopende taak ziet anders een oude waarde) */
    private static function fresh(string $name): string
    {
        try {
            return (string) (q('SELECT value FROM settings WHERE name = ?', [$name])->fetchColumn() ?: '');
        } catch (Throwable) {
            return (string) setting($name, '');
        }
    }

    /** @return array<string, mixed>|null voortgang van de laatste opdracht */
    public static function status(): ?array
    {
        $s = json_decode((string) @file_get_contents(Installer::HELPER_DIR . '/acme.status'), true);
        if (!is_array($s)) {
            return null;
        }
        // Loopt hij nog? Het bestand wordt elke paar seconden bijgewerkt; anders is hij gestopt
        if (($s['state'] ?? '') === 'running' && (int) @filemtime(Installer::HELPER_DIR . '/acme.status') < time() - 4 * self::HB) {
            $s['state'] = 'error';
            $s['message'] = t('De opdracht is onverwacht gestopt (zie het logboek hieronder)');
        }
        // Verzoek neergezet, maar de hulpdienst pakt het niet op
        if (($s['state'] ?? '') === 'queued' && (int) ($s['at'] ?? 0) < time() - 60 && is_file(Installer::HELPER_DIR . '/acme.request')) {
            $s['state'] = 'error';
            $s['message'] = t('De hulpdienst reageert niet. Controleer op de server: systemctl status rzmon-acme.path');
        }
        $s['log'] = self::logTail();
        if (($s['state'] ?? '') === 'running' && ($m = self::manualPending())) {
            $s['manual'] = $m;   // met de hand: de code die je als TXT-record zet
        }
        return $s;
    }

    private static function logTail(int $lines = 40): string
    {
        $l = @file(Installer::HELPER_DIR . '/acme.log', FILE_IGNORE_NEW_LINES) ?: [];
        return implode("\n", array_slice($l, -$lines));
    }

    /** @return array<string, mixed> voor de kaart in de interface */
    public static function info(): array
    {
        $st = self::state();
        $mode = self::mode();
        $domain = (string) ($st['domain'] ?? '') ?: (Https::foreignAdmin() ? '' : Https::adminHost());   // 1.389.2: niet het adres van de hoofdserver
        $cert = null;
        if (!empty($st['active']) && !empty($st['domain'])) {
            $cert = Https::fetchCert('127.0.0.1', self::tlsPort(), (string) $st['domain']);
        }
        $main = $mode === 'apache' ? (string) @file_get_contents(self::APACHE_MAIN) : '';
        return [
            'mode' => $mode, 'via' => self::via(), 'cli' => self::cliCommand('issue', $domain), 'dir' => realpath(SM_ROOT) ?: SM_ROOT,
            'domain' => $domain, 'email' => (string) setting('le_email', ''), 'state' => $st ?: null, 'cert' => $cert,
            'status' => self::status(), 'check' => json_decode((string) setting('le_check', ''), true) ?: null,
            'certbot' => self::certbot() !== null, 'tls_port' => self::tlsPort(), 'http_port' => self::httpPort(),
            'tls_port_env' => self::envTlsPort(), 'tls_listen' => $mode === 'container' && is_file(self::NGINX_LE),
            'apache_443' => $mode !== 'apache' || self::apacheVhost($main, 'x.invalid', 'c', 'k') !== null,
            'apache_alias' => $mode !== 'apache' || str_contains($main, '/.well-known/acme-challenge/'),
            'server_ips' => OwnCert::serverIps(), 'via_proxy' => Https::viaProxy(), 'foreign_admin' => Https::foreignAdmin(),
            'admin_url' => Https::adminUrl(), 'https_only' => setting('https_only', '0') === '1',
            'renew_days' => self::RENEW_DAYS, 'warn_days' => Https::WARN_DAYS,
            'acmedns' => self::acmeDnsPublic(), 'acmedns_default' => self::ACMEDNS_SERVER, 'manual_wait' => self::MANUAL_WAIT,
            'method' => self::method(), 'ns' => self::ns($domain), 'ns_set' => self::validDomain(strtolower(self::fresh('le_ns'))),
            'ext_port' => self::extPort(), 'dns_port' => AcmeDns::port(),
        ];
    }

    // ------------------------------------------------------------------ voorcontrole (vanuit de webpagina, zonder root)

    /**
     * Kan Let's Encrypt het domein bereiken? Openbare DNS (via Cloudflare, zoals Let's Encrypt het ziet) tegenover
     * het publieke IP van deze internetlijn, en IPv6. De echte proef is de proefaanvraag (test).
     * @return array<string, mixed>
     */
    public static function precheck(string $domain): array
    {
        $r = ['at' => time(), 'domain' => $domain, 'a' => [], 'aaaa' => [], 'public_ip' => null, 'local' => [], 'notes' => []];
        if (!self::validDomain($domain)) {
            $r['notes'][] = ['bad', t('Geen geldige domeinnaam voor Let\'s Encrypt (een naam als rzsense.jouwdomein.nl; geen IP-adres en geen .local of .lan)')];
            return $r;
        }
        $r['a'] = self::doh($domain, 'A');
        $r['aaaa'] = self::doh($domain, 'AAAA');
        $r['local'] = gethostbynamel($domain) ?: [];
        try {
            $r['public_ip'] = NetChecks::ownPublicIp();
        } catch (Throwable) {
            $r['public_ip'] = null;
        }
        $pub = (string) $r['public_ip'];
        if ($r['a'] === null) {
            $r['notes'][] = ['warn', t('De openbare DNS kon niet worden opgevraagd (geen internet vanaf de server?). De proefaanvraag laat zien of het werkt.')];
        } elseif (!$r['a'] && !$r['aaaa']) {
            $r['notes'][] = ['bad', t('{d} staat niet in de openbare DNS. Maak bij je domeinprovider een A-record {d} → {ip}.', ['d' => $domain, 'ip' => $pub ?: t('je publieke IP-adres')])];
        } elseif ($pub !== '' && filter_var($pub, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !in_array($pub, (array) $r['a'], true)) {
            $r['notes'][] = ['bad', t('{d} wijst in de openbare DNS naar {a}, maar het publieke IP-adres van deze internetlijn is {ip}. Pas het A-record aan bij je domeinprovider.', ['d' => $domain, 'a' => implode(', ', (array) $r['a']) ?: '-', 'ip' => $pub])];
        } else {
            $r['notes'][] = ['good', t('Openbare DNS: {d} → {a}', ['d' => $domain, 'a' => implode(', ', array_merge((array) $r['a'], (array) $r['aaaa']))])
                . ($pub !== '' ? ' (' . t('het publieke IP-adres van deze internetlijn') . ')' : '')];
        }
        $zone = AcmeDns::zone($domain);
        if (self::method() === 'acmedns') {
            // Via CNAME: wijst _acme-challenge.<domein> naar de naam bij acme-dns?
            $reg = self::acmeDnsPublic();
            $cn = self::doh($zone, 'CNAME');
            if (!$reg) {
                $r['notes'][] = ['bad', t('Meld RzSense eerst aan bij acme-dns (knop hieronder); dan krijg je de naam waar de CNAME naar moet wijzen.')];
            } elseif ($cn === null) {
                // openbare DNS niet op te vragen: al gemeld
            } elseif (!$cn) {
                $r['notes'][] = ['bad', t('Er staat nog geen CNAME-record {z} → {t}. Maak die bij je DNS-beheer (naam: {n}).', ['z' => $zone, 't' => $reg['fulldomain'], 'n' => self::shortName($zone)])];
            } elseif (!in_array(strtolower($reg['fulldomain']), $cn, true)) {
                $r['notes'][] = ['bad', t('{z} wijst naar {a}, maar moet naar {t} wijzen. Pas de CNAME aan.', ['z' => $zone, 'a' => implode(', ', $cn), 't' => $reg['fulldomain']])];
            } else {
                $r['notes'][] = ['good', t('CNAME: {z} → {t}', ['z' => $zone, 't' => $reg['fulldomain']])];
            }
        } elseif (self::method() === 'manual') {
            $cn = self::doh($zone, 'CNAME');
            if ($cn) {
                $r['notes'][] = ['bad', t('Op {z} staat een CNAME-record ({a}). Met de hand werkt alleen een TXT-record: haal de CNAME eerst weg.', ['z' => $zone, 'a' => implode(', ', $cn)])];
            }
            $r['notes'][] = ['warn', t('Met de hand: bij de aanvraag toont RzSense de code. Zet die dan als TXT-record {z} bij je DNS-beheer; RzSense kijkt elke 15 seconden of hij er staat. Vernieuwen moet elke 60 dagen opnieuw; je krijgt dan een melding.', ['z' => $zone])];
        } elseif (self::method() === 'dns') {
            // Via DNS: de naam van de DNS-server moet naar dit IP-adres wijzen; de delegatie zelf test de proefaanvraag
            $ns = self::ns($domain);
            $na = self::doh($ns, 'A');
            $r['ns'] = $ns;
            if ($na === null) {
                // openbare DNS niet op te vragen: al gemeld
            } elseif (!$na) {
                $r['notes'][] = ['bad', t('{ns} staat niet in de openbare DNS. Maak een A-record {ns} → {ip}.', ['ns' => $ns, 'ip' => $pub ?: t('je publieke IP-adres')])];
            } elseif ($pub !== '' && !in_array($pub, $na, true)) {
                $r['notes'][] = ['bad', t('{ns} wijst naar {a}, maar het publieke IP-adres van deze server is {ip}. Pas het A-record aan.', ['ns' => $ns, 'a' => implode(', ', $na), 'ip' => $pub])];
            } else {
                $r['notes'][] = ['good', t('Openbare DNS: {ns} → {a}', ['ns' => $ns, 'a' => implode(', ', $na)])];
            }
            $r['notes'][] = ['warn', t('Of het NS-record {z} → {ns} er is en poort 53 open staat, kan alleen RzSense zelf testen terwijl het DNS-servertje draait: dat doet de proefaanvraag.', ['z' => AcmeDns::zone($domain), 'ns' => $ns])];
        } elseif ($r['aaaa']) {
            $r['notes'][] = ['warn', t('Er is ook een IPv6-adres (AAAA-record: {ip}). Let\'s Encrypt probeert IPv6 eerst: zorg dat poort 80 en 443 ook via IPv6 bij RzSense uitkomen, of haal het AAAA-record weg.', ['ip' => implode(', ', (array) $r['aaaa'])])];
        }
        if ($r['local'] && count(array_filter($r['local'], 'is_private_ip')) > 0) {
            $r['notes'][] = ['good', t('Op je eigen netwerk wijst {d} naar {ip} (DNS-rewrite): zo gebruik je thuis hetzelfde adres en kan RzSense zijn eigen certificaat controleren.', ['d' => $domain, 'ip' => implode(', ', $r['local'])])];
        }
        if (Https::viaProxy()) {
            $r['notes'][] = ['warn', t('Je opent RzSense nu via een reverse proxy. Dan hoort het certificaat meestal bij je proxy (SWAG doet Let\'s Encrypt zelf). Hier aanvragen werkt alleen als poort 80 en 443 van het domein rechtstreeks bij RzSense uitkomen.')];
        }
        save_setting('le_check', (string) json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $r;
    }

    /** @return list<string>|null openbare DNS via DNS-over-HTTPS (Cloudflare); null = niet op te vragen */
    public static function doh(string $name, string $type, string $server = 'https://1.1.1.1/dns-query'): ?array
    {
        $ch = curl_init($server . '?name=' . rawurlencode($name) . '&type=' . $type);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => ['Accept: application/dns-json'], CURLOPT_USERAGENT => 'RzSense/' . RZMON_VERSION]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $j = $code === 200 && is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($j)) {
            return null;
        }
        $want = ['A' => 1, 'AAAA' => 28, 'TXT' => 16, 'CNAME' => 5][$type] ?? 1;
        $out = [];
        foreach ((array) ($j['Answer'] ?? []) as $a) {
            $d = (string) ($a['data'] ?? '');
            if ((int) ($a['type'] ?? 0) !== $want) {
                continue;
            }
            if ($want === 16) {
                $out[] = str_replace('" "', '', trim($d, '"'));
            } elseif ($want === 5) {
                $out[] = strtolower(rtrim($d, '.'));
            } elseif (filter_var($d, FILTER_VALIDATE_IP)) {
                $out[] = $d;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ verzoek vanuit de webpagina

    /**
     * Opdracht geven: test (proefaanvraag bij de testserver), issue (aanvragen en koppelen), renew, force (nu vernieuwen),
     * remove (loskoppelen; terug naar het eigen certificaat). $opt (bij test en issue): method (http|dns), ns, port.
     * @param array<string, mixed> $opt
     * @return array<string, mixed>
     */
    public static function request(string $action, string $domain, string $email, string $by, array $opt = []): array
    {
        if (!in_array($action, self::ACTIONS, true) || $action === 'deploy') {
            return ['ok' => false, 'error' => t('Onbekende opdracht')];
        }
        $domain = strtolower(trim($domain));
        $email = trim($email);
        if ($action === 'remove' || $action === 'renew' || $action === 'force') {
            $domain = (string) (self::state()['domain'] ?? '');
            if ($domain === '') {
                return ['ok' => false, 'error' => t('Er is nog geen Let\'s Encrypt-certificaat gekoppeld')];
            }
        } elseif (!self::validDomain($domain)) {
            return ['ok' => false, 'error' => t('Geen geldige domeinnaam voor Let\'s Encrypt (een naam als rzsense.jouwdomein.nl; geen IP-adres en geen .local of .lan)')];
        }
        if ($email !== '' && !valid_email($email)) {
            return ['ok' => false, 'error' => t('Geen geldig e-mailadres')];
        }
        $via = self::via();
        if ($via === 'none') {
            return ['ok' => false, 'error' => t('Hier kan RzSense geen certificaat koppelen: geen installatie met install-rocky.sh (Apache) en geen container. Vraag het certificaat aan bij je reverse proxy of webserver.')];
        }
        if ($via === 'cli') {
            return ['ok' => false, 'error' => t('Hiervoor is de hulpdienst nodig (als root). Installeer die met: sudo bash {dir}/install/install-helper.sh, of voer op de server uit: {cmd}',
                ['dir' => realpath(SM_ROOT) ?: SM_ROOT, 'cmd' => self::cliCommand($action === 'force' ? 'renew --force' : $action, $domain)]), 'cli' => self::cliCommand($action, $domain)];
        }
        $cur = self::status();
        if ($cur && in_array($cur['state'] ?? '', ['running', 'queued'], true)) {
            return ['ok' => false, 'error' => t('Er loopt al een opdracht; wacht tot die klaar is')];
        }
        if (in_array($action, ['test', 'issue'], true) && $opt) {
            $method = in_array($opt['method'] ?? '', self::METHODS, true) ? (string) $opt['method'] : 'http';
            if ($method === 'acmedns' && !self::acmeDnsPublic()) {
                return ['ok' => false, 'error' => t('Meld RzSense eerst aan bij acme-dns (knop Aanmelden bij acme-dns)')];
            }
            $ns = strtolower(trim((string) ($opt['ns'] ?? '')));
            $port = (int) ($opt['port'] ?? 443);
            if ($method === 'dns' && $ns !== '' && !self::validDomain($ns)) {
                return ['ok' => false, 'error' => t('Geen geldige naam voor de DNS-server (bv. acme.jouwdomein.nl)')];
            }
            if ($method === 'dns' && $ns === $domain) {
                return ['ok' => false, 'error' => t('Kies voor de DNS-server een andere naam dan het domein zelf (bv. {ns})', ['ns' => self::defaultNs($domain)])];
            }
            if ($port < 1 || $port > 65535) {
                return ['ok' => false, 'error' => t('Geen geldige poort')];
            }
            save_setting('le_method', $method);
            save_setting('le_ns', $method === 'dns' ? ($ns ?: self::defaultNs($domain)) : $ns);
            save_setting('le_port', (string) $port);
        }
        if ($action !== 'remove') {
            save_setting('le_email', $email);
        }
        $h = Installer::HELPER_DIR;
        $req = ['nonce' => bin2hex(random_bytes(16)), 'action' => $action, 'domain' => $domain, 'email' => $email, 'by' => $by, 'at' => time()];
        self::writeStatus(['state' => 'queued', 'action' => $action, 'domain' => $domain, 'step' => 'queued', 'message' => t('Wacht op de start…'), 'pct' => 2, 'at' => time(), 'by' => $by]);
        @file_put_contents("$h/acme.log", '');
        $tmp = "$h/acme.request.tmp";
        if (file_put_contents($tmp, (string) json_encode($req)) === false || !rename($tmp, "$h/acme.request")) {
            return ['ok' => false, 'error' => t('Kan geen verzoek neerzetten in {dir}', ['dir' => $h])];
        }
        if ($via === 'direct') {
            // Container: zelf op de achtergrond (een aanvraag duurt tot een minuut)
            $php = is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php';
            exec(escapeshellarg($php) . ' ' . escapeshellarg(SM_ROOT . '/install/install.php') . ' --acme --helper >/dev/null 2>&1 &');
        }
        AgentCommands::audit($by, 'Let\'s Encrypt', "$action $domain");
        return ['ok' => true, 'pending' => true];
    }

    // ------------------------------------------------------------------ de opdracht zelf (root, of www-data in de container)

    /** Het verzoek van de webpagina uitvoeren (install.php --acme --helper) */
    public static function runRequest(): int
    {
        $file = Installer::HELPER_DIR . '/acme.request';
        $raw = @file_get_contents($file);
        @unlink($file);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($d) || !preg_match('/^[a-f0-9]{32}$/', (string) ($d['nonce'] ?? ''))) {
            return 0;
        }
        $action = in_array($d['action'] ?? '', self::ACTIONS, true) ? (string) $d['action'] : '';
        $by = mb_substr((string) preg_replace('/[^\w.@-]/u', '', (string) ($d['by'] ?? '')), 0, 64) ?: 'webinterface';
        if ($action === '') {
            return 0;
        }
        $r = self::run($action, (string) ($d['domain'] ?? ''), (string) ($d['email'] ?? ''), $by);
        return $r['ok'] ? 0 : 1;
    }

    /**
     * Uitvoeren: alle gegevens worden hier opnieuw gecontroleerd (het verzoek komt van de webserver).
     * @return array<string, mixed> ok, error, message
     */
    public static function run(string $action, string $domain, string $email, string $by): array
    {
        $domain = strtolower(trim($domain));
        $email = trim($email);
        $st = self::state();
        if (in_array($action, ['renew', 'force', 'remove', 'deploy'], true)) {
            $domain = (string) ($st['domain'] ?? '');
        }
        $ctx = ['action' => $action, 'domain' => $domain, 'by' => $by, 'started' => time()];
        $step = static function (string $s, string $msg, int $pct) use (&$ctx): void {
            self::writeStatus(['state' => 'running', 'step' => $s, 'message' => $msg, 'pct' => $pct, 'at' => time()] + $ctx);
            self::log($msg);
        };
        $fail = static function (string $msg, string $hint = '') use (&$ctx, $action, $by, $domain): array {
            self::writeStatus(['state' => 'error', 'message' => $msg, 'hint' => $hint, 'pct' => 100, 'at' => time()] + $ctx);
            self::log('✘ ' . $msg . ($hint !== '' ? " – $hint" : ''));
            if ($action !== 'test') {
                $s = self::state();
                $s['error'] = $msg . ($hint !== '' ? " ($hint)" : '');
                $s['error_at'] = time();
                self::saveState($s);
            }
            AgentCommands::audit($by, 'Let\'s Encrypt mislukt', "$action $domain: $msg");
            return ['ok' => false, 'error' => $msg, 'hint' => $hint];
        };

        if ($domain === '' || !self::validDomain($domain)) {
            return $action === 'deploy' && $domain === '' ? ['ok' => true, 'message' => 'niets te doen'] : $fail(t('Geen geldige domeinnaam'));
        }
        if ($email !== '' && !valid_email($email)) {
            return $fail(t('Geen geldig e-mailadres'));
        }
        $mode = self::mode();
        if ($mode === 'none') {
            return $fail(t('Geen installatie met install-rocky.sh (Apache) en geen container'));
        }
        if ($mode === 'apache' && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            return $fail(t('Dit moet als root (sudo)'));
        }

        if ($action === 'remove') {
            $step('unlink', t('Loskoppelen: terug naar het eigen certificaat'), 30);
            // 1.388.0: hangt de beheerpagina aan een eigen certificaat, dan blijft dat staan
            if (setting('cert_admin', '') === 'le') {
                save_setting('cert_admin', '');
            }
            $o = Certs::adminOverride();
            $u = is_array($o) ? self::deployFiles($o['domain'], $o['cert'], $o['key'], true) : self::undeploy();
            if (!$u['ok']) {
                return $fail($u['error']);
            }
            if (($cb = self::certbot()) !== null) {
                self::exec(array_merge([$cb, 'delete', '--cert-name', $domain, '--non-interactive'], self::dirArgs()), 120);
            }
            self::saveState([]);
            self::writeStatus(['state' => 'ok', 'message' => t('Losgekoppeld. Via {d} krijg je nu weer het eigen certificaat van RzSense.', ['d' => $domain]), 'pct' => 100, 'at' => time()] + $ctx);
            AgentCommands::audit($by, 'Let\'s Encrypt losgekoppeld', $domain);
            return ['ok' => true];
        }
        if ($action === 'deploy') {
            if (empty($st['active'])) {
                return ['ok' => true, 'message' => 'niet actief'];
            }
            $r = self::deploy($domain);
            return $r['ok'] ? $r : $fail($r['error']);
        }

        // 1. voorwaarden
        $step('check', t('Controleren'), 5);
        if ($mode === 'apache') {
            $main = (string) @file_get_contents(self::APACHE_MAIN);
            if (self::apacheVhost($main, $domain, 'c', 'k') === null) {
                return $fail(t('Geen https-blok (poort 443) in {f}', ['f' => self::APACHE_MAIN]), t('Voer install-rocky.sh opnieuw uit zonder --no-https'));
            }
        }
        $cb = self::certbot();
        if ($cb === null && $mode === 'apache' && is_executable('/usr/bin/dnf')) {
            $step('install', t('certbot installeren (dnf install certbot, uit EPEL)'), 10);
            $x = self::exec(['/usr/bin/dnf', '-y', 'install', 'certbot'], 300);
            if ($x['code'] !== 0) {
                self::exec(['/usr/bin/dnf', '-y', 'install', 'epel-release'], 300);
                self::exec(['/usr/bin/dnf', '-y', 'install', 'certbot'], 300);
            }
            $cb = self::certbot();
        }
        if ($cb === null) {
            return $fail(t('certbot is niet geïnstalleerd'), $mode === 'container' ? t('Gebruik een nieuwere image van RzSense') : 'sudo dnf -y install epel-release && sudo dnf -y install certbot');
        }

        // 2. http: geeft de webserver de controlebestanden? dns: start het DNS-servertje en test de delegatie van buiten
        $method = self::method();
        if (in_array($action, ['renew', 'force'], true) && in_array($st['method'] ?? '', self::METHODS, true)) {
            $method = (string) $st['method'];   // vernieuwen gaat zoals het certificaat aangevraagd is
        }
        $dnsProc = null;
        if ($method === 'http') {
            $step('webroot', t('Controleren of de webserver de controlebestanden van Let\'s Encrypt geeft'), 15);
            $w = self::webrootTest($domain);
            if (!$w['ok']) {
                return $fail($w['error'], $mode === 'apache' ? t('Voer install-rocky.sh opnieuw uit (de webserver krijgt dan /.well-known/acme-challenge/)') : t('Start de container opnieuw met een nieuwere image'));
            }
        } elseif ($method === 'acmedns') {
            $reg = self::acmeDnsPublic();
            if (!$reg) {
                return $fail(t('RzSense is nog niet aangemeld bij acme-dns'), t('Klik op Aanmelden bij acme-dns en zet daarna de CNAME'));
            }
            if ($action === 'test' || $action === 'issue') {
                $step('dns', t('Controleren of {z} naar {t} wijst (CNAME)', ['z' => AcmeDns::zone($domain), 't' => $reg['fulldomain']]), 15);
                $cn = self::doh(AcmeDns::zone($domain), 'CNAME');
                if ($cn !== null && !in_array(strtolower($reg['fulldomain']), $cn, true)) {
                    return $fail(t('De CNAME {z} wijst niet naar {t}', ['z' => AcmeDns::zone($domain), 't' => $reg['fulldomain']]),
                        t('Maak bij je DNS-beheer een CNAME-record met naam {n} en als doel {t}. Een nieuw record kan tot een uur duren.', ['n' => self::shortName(AcmeDns::zone($domain)), 't' => $reg['fulldomain']]));
                }
            }
        } elseif ($method === 'manual') {
            $step('dns', t('Met de hand: zo meteen verschijnt hier de code voor het TXT-record'), 15);
        } else {
            $ns = self::ns($domain);
            $step('dns', t('DNS-servertje starten voor {z} (poort {p})', ['z' => AcmeDns::zone($domain), 'p' => AcmeDns::port()]), 15);
            $d = self::dnsStart($domain, $ns);
            if (!$d['ok']) {
                return $fail($d['error'], t('Is poort {p} vrij? Kijk met: ss -ulnp | grep {p}', ['p' => AcmeDns::port()]));
            }
            $dnsProc = $d['proc'];
            if ($action === 'test' || $action === 'issue') {
                $step('dns', t('Testen of de DNS-vraag van buiten bij RzSense aankomt (NS-record en poort 53)'), 22);
                $t = self::dnsOutside($domain);
                if ($t === false) {
                    self::dnsStop($dnsProc);
                    return $fail(t('De DNS-vraag voor {z} komt niet bij RzSense aan', ['z' => AcmeDns::zone($domain)]),
                        t('Controleer het NS-record {z} → {ns}, het A-record van {ns} en of poort 53 (UDP en TCP) open staat en naar {p} gaat. Een nieuw NS-record kan tot een uur duren.', ['z' => AcmeDns::zone($domain), 'ns' => $ns, 'p' => AcmeDns::port()]));
                }
                self::log($t === true ? '✔ ' . t('De DNS-vraag komt van buiten bij RzSense aan') : t('Kon niet van buiten testen (geen DNS-over-HTTPS); Let\'s Encrypt test het zo zelf'));
            }
        }

        $files = self::certFiles($domain);
        $before = self::fileFp($files['cert']);
        $base = array_merge(['--non-interactive'], self::dirArgs());
        if ($action === 'test' || $action === 'issue') {
            $how = $method !== 'http' ? self::hookArgs($method) : ['--webroot', '-w', self::WEBROOT];
            // Andere methode dan het bestaande certificaat: opnieuw aanvragen (anders onthoudt certbot de oude manier)
            $again = $action === 'issue' && is_file($files['cert']) && ($st['method'] ?? 'http') !== $method ? ['--force-renewal'] : ['--keep-until-expiring'];
            $args = array_merge([$cb, 'certonly'], $base, $how, ['-d', $domain, '--cert-name', $domain, '--agree-tos', '--key-type', 'ecdsa'], $again,
                $email !== '' ? ['--email', $email, '--no-eff-email'] : ['--register-unsafely-without-email']);
            if ($action === 'test') {
                $args[] = '--dry-run';
            }
            $step('certbot', $action === 'test' ? t('Proefaanvraag bij de testserver van Let\'s Encrypt (er komt geen echt certificaat)') : t('Certificaat aanvragen bij Let\'s Encrypt voor {d}', ['d' => $domain]), 30);
        } else {
            if (!is_file($files['cert']) && $mode === 'container') {
                if ($dnsProc !== null) {
                    self::dnsStop($dnsProc);
                }
                return $fail(t('Geen certificaat gevonden in {f}', ['f' => $files['cert']]), t('Vraag het opnieuw aan'));
            }
            $args = array_merge([$cb, 'renew'], $base, ['--cert-name', $domain], $action === 'force' ? ['--force-renewal'] : []);
            $step('certbot', $action === 'force' ? t('Nu vernieuwen bij Let\'s Encrypt') : t('Vernieuwen (alleen als het binnen {n} dagen verloopt)', ['n' => self::RENEW_DAYS]), 30);
        }
        $x = self::exec($args, $method === 'manual' ? self::MANUAL_WAIT + 300 : 300, static function (): void {
            touch(Installer::HELPER_DIR . '/acme.status');
        });
        if ($dnsProc !== null) {
            self::dnsStop($dnsProc);
        }
        if ($x['code'] !== 0) {
            [$why, $hint] = self::explain($x['out'], $domain, $method);
            return $fail($why, $hint);
        }
        if ($action === 'test') {
            $msg = t('De proef is gelukt: Let\'s Encrypt kan {d} bereiken. Klik nu op Aanvragen en koppelen.', ['d' => $domain]);
            self::writeStatus(['state' => 'ok', 'message' => $msg, 'pct' => 100, 'at' => time()] + $ctx);
            self::log('✔ ' . $msg);
            return ['ok' => true, 'message' => $msg];
        }
        $after = self::fileFp($files['cert']);
        $changed = $after !== null && $after !== $before;

        // 3. koppelen (bij een nieuw certificaat, of als het nog niet gekoppeld was)
        $st = self::state();
        $wasOther = !empty($st['domain']) && $st['domain'] !== $domain;
        if ($changed || empty($st['active']) || $wasOther || $action === 'issue') {
            $step('deploy', $mode === 'apache' ? t('Koppelen aan Apache (test met apachectl configtest, dan herladen)') : t('Koppelen aan nginx (test met nginx -t, dan herladen)'), 75);
            $r = self::deploy($domain, $changed);   // nieuw certificaat: altijd herladen, ook als de instelling gelijk blijft
            if (!$r['ok']) {
                return $fail($r['error'], t('De vorige instelling is teruggezet: er is niets veranderd'));
            }
        }
        // Een ander domein dan eerst: het oude certificaat opruimen
        if ($wasOther && self::validDomain((string) $st['domain'])) {
            self::exec(array_merge([$cb, 'delete', '--cert-name', (string) $st['domain']], $base), 120);
        }

        // 4. controleren wat de webserver nu laat zien
        $step('verify', t('Controleren of {d} het nieuwe certificaat laat zien', ['d' => $domain]), 90);
        $seen = null;
        for ($i = 0; $i < 5; $i++) {
            $seen = Https::fetchCert('127.0.0.1', self::tlsPort(), $domain);
            if (!empty($seen['ok']) && $after !== null && str_replace(':', '', (string) $seen['fp']) === $after) {
                break;
            }
            sleep(1);
        }
        $info = $after !== null ? self::fileInfo($files['cert']) : null;
        $new = ['domain' => $domain, 'active' => true, 'to' => $info['to'] ?? null, 'fp' => $after, 'issuer' => $info['issuer'] ?? null,
            'issued_at' => ($action === 'issue' && ($changed || $wasOther)) || empty($st['issued_at']) ? time() : $st['issued_at'], 'renewed_at' => $changed ? time() : ($st['renewed_at'] ?? null),
            'checked_at' => time(), 'error' => null, 'error_at' => null, 'method' => $method];
        self::saveState($new);
        $shown = !empty($seen['ok']) && $after !== null && str_replace(':', '', (string) $seen['fp']) === $after;
        $msg = $changed ? t('Klaar: {d} heeft een certificaat van Let\'s Encrypt, geldig tot {to}.', ['d' => $domain, 'to' => isset($info['to']) ? date('d-m-Y', (int) $info['to']) : '?'])
            : t('Het certificaat is nog geldig tot {to}; vernieuwen was niet nodig.', ['to' => isset($info['to']) ? date('d-m-Y', (int) $info['to']) : '?']);
        if (!$shown) {
            $msg .= ' ' . t('Let op: de webserver liet bij de controle nog een ander certificaat zien ({err}).', ['err' => (string) ($seen['error'] ?? ($seen['issuer'] ?? '?'))]);
        }
        self::writeStatus(['state' => 'ok', 'message' => $msg, 'pct' => 100, 'at' => time(), 'changed' => $changed] + $ctx);
        self::log('✔ ' . $msg);
        if ($changed) {
            AgentCommands::audit($by, 'Let\'s Encrypt-certificaat ' . ($action === 'issue' ? 'gekoppeld' : 'vernieuwd'), $domain . (isset($info['to']) ? ' (tot ' . date('d-m-Y', (int) $info['to']) . ')' : ''));
        }
        // Het beheeradres meteen opnieuw controleren (Beheer van buiten)
        try {
            if (Https::adminHost() === $domain) {
                Https::check();
            }
        } catch (Throwable) {
        }
        return ['ok' => true, 'message' => $msg, 'changed' => $changed];
    }

    /** @return list<string> */
    private static function dirArgs(): array
    {
        if (self::mode() !== 'container') {
            return [];
        }
        return ['--config-dir', self::configDir(), '--work-dir', '/tmp/rzsense-certbot/work', '--logs-dir', '/tmp/rzsense-certbot/logs'];
    }

    /**
     * Zelf een controlebestand neerzetten en via http op de server zelf ophalen, met het domein als Host
     * @return array<string, mixed>
     */
    private static function webrootTest(string $domain): array
    {
        $dir = self::WEBROOT . '/.well-known/acme-challenge';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return ['ok' => false, 'error' => t('Kan de map {d} niet maken', ['d' => $dir])];
        }
        @chmod(self::WEBROOT, 0755);
        @chmod(self::WEBROOT . '/.well-known', 0755);
        @chmod($dir, 0755);
        $tok = 'rzsense-test-' . bin2hex(random_bytes(8));
        file_put_contents("$dir/$tok", $tok);
        @chmod("$dir/$tok", 0644);
        $ch = curl_init('http://127.0.0.1:' . self::httpPort() . '/.well-known/acme-challenge/' . $tok);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_HTTPHEADER => ['Host: ' . $domain], CURLOPT_FOLLOWLOCATION => false]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        @unlink("$dir/$tok");
        if ($code === 200 && trim((string) $body) === $tok) {
            return ['ok' => true];
        }
        return ['ok' => false, 'error' => t('De webserver geeft de controlebestanden niet (http://{d}/.well-known/acme-challenge/ gaf {code})', ['d' => $domain, 'code' => $code ?: t('geen antwoord')])];
    }

    /**
     * Uitleg bij een fout van certbot, in gewone taal
     * @return array{0: string, 1: string}
     */
    public static function explain(string $out, string $domain, string $method = 'http'): array
    {
        $o = strtolower($out);
        if (str_contains($o, 'unable to find manual-auth-hook command') || str_contains($o, 'hook command') && str_contains($o, 'not executable')) {
            // 1.393.2: certbot vond het programma van de hook niet (een fout in RzSense, geen instelling van jou)
            return [t('certbot kan de hook van RzSense niet starten'), t('Werk RzSense bij naar de nieuwste versie; daarin is dit opgelost.')];
        }
        if ($method === 'acmedns' || $method === 'manual') {
            $z = AcmeDns::zone($domain);
            if (str_contains($o, 'auth hook') || str_contains($o, 'manual-auth-hook') || str_contains($o, 'hook command')) {
                return $method === 'acmedns'
                    ? [t('De code kon niet bij acme-dns worden gezet'), t('Is de acme-dns-server bereikbaar? Meld je anders opnieuw aan, of kies Met de hand.')]
                    : [t('Het TXT-record verscheen niet op tijd in de openbare DNS'), t('Zet het TXT-record {z} met de getoonde code en probeer het opnieuw. Sommige DNS-beheerders hebben een paar minuten nodig.', ['z' => $z])];
            }
            if (str_contains($o, 'no txt record found') || str_contains($o, 'incorrect txt record') || str_contains($o, 'nxdomain looking up txt')) {
                return $method === 'acmedns'
                    ? [t('Let\'s Encrypt vond de code niet via de CNAME'), t('Wijst {z} met een CNAME naar de naam bij acme-dns? Staat er geen TXT-record op dezelfde naam?', ['z' => $z])]
                    : [t('Let\'s Encrypt vond het TXT-record niet (of een oude code)'), t('Klopt de naam {z} en de code? Haal oude TXT-records op die naam weg.', ['z' => $z])];
            }
        }
        if ($method === 'dns') {
            $z = AcmeDns::zone($domain);
            if (str_contains($o, 'nxdomain looking up txt')) {
                return [t('Het NS-record voor {z} ontbreekt (of is nog niet bekend)', ['z' => $z]), t('Maak bij je DNS-beheer een NS-record {z} → de naam van deze server. Een nieuw record kan tot een uur duren.', ['z' => $z])];
            }
            if (str_contains($o, 'servfail looking up txt') || str_contains($o, 'timeout') && str_contains($o, 'txt')) {
                return [t('Let\'s Encrypt krijgt geen antwoord van het DNS-servertje van RzSense'), t('Staat poort 53 (UDP en TCP) open en gaat hij naar poort {p}? Klopt het A-record van de DNS-server?', ['p' => AcmeDns::port()])];
            }
            if (str_contains($o, 'no txt record found') || str_contains($o, 'incorrect txt record')) {
                return [t('Let\'s Encrypt vond een ander TXT-record dan RzSense gaf'), t('Wijst het NS-record van {z} echt naar deze server? Staat er misschien ook een gewoon TXT-record voor {z}? Haal dat weg.', ['z' => $z])];
            }
        }
        if (str_contains($o, 'too many') || str_contains($o, 'ratelimit') || str_contains($o, 'rate limit')) {
            return [t('Let\'s Encrypt weigert tijdelijk: te veel aanvragen voor dit domein'), t('Wacht een uur (of tot een week bij 5 dezelfde certificaten). Gebruik intussen de proefaanvraag.')];
        }
        if (str_contains($o, 'nxdomain') || str_contains($o, 'no valid ip addresses') || str_contains($o, 'dns problem')) {
            return [t('{d} staat niet (goed) in de openbare DNS', ['d' => $domain]), t('Maak bij je domeinprovider een A-record naar je publieke IP-adres. Een nieuw record kan tot een uur duren.')];
        }
        if ($method === 'http' && str_contains($o, 'error getting validation data')) {
            // 1.393.1: Let's Encrypt bereikt poort 80, maar daar antwoordt iets anders dan RzSense (bv. een mailserver met webmail)
            return [t('Poort 80 van {d} komt niet bij RzSense uit', ['d' => $domain]), t('Draait er op dit IP-adres een ander programma op poort 80, zoals een mailserver? Kies dan een manier via DNS (met een CNAME of met de hand): daarvoor is poort 80 niet nodig.')];
        }
        if (str_contains($o, 'timeout during connect') || str_contains($o, 'connection refused') || str_contains($o, 'likely firewall problem')) {
            return [t('Let\'s Encrypt kan poort 80 van {d} niet bereiken', ['d' => $domain]), t('Zet in je router poort 80 (en 443) door naar RzSense, en open ze in de firewall van de server. Zie het stappenplan hieronder.')];
        }
        if (str_contains($o, 'unauthorized') || str_contains($o, 'invalid response') || str_contains($o, '404')) {
            return [t('Let\'s Encrypt kwam ergens anders uit dan bij RzSense'), t('Poort 80 van je publieke IP-adres gaat naar een ander apparaat (of een AAAA-record wijst naar iets anders). Controleer de port-forward in je router.')];
        }
        if (str_contains($o, 'caa record')) {
            return [t('Een CAA-record bij je domein staat Let\'s Encrypt niet toe'), t('Voeg bij je domeinprovider een CAA-record toe voor letsencrypt.org, of haal het weg.')];
        }
        if (str_contains($o, 'another instance of certbot')) {
            return [t('certbot draait al (een andere aanvraag of vernieuwing)'), t('Probeer het over een paar minuten opnieuw.')];
        }
        $last = '';
        foreach (array_reverse(explode("\n", trim($out))) as $l) {
            if (preg_match('/(error|detail|problem|fail)/i', $l)) {
                $last = trim($l);
                break;
            }
        }
        return [t('Aanvragen mislukt') . ($last !== '' ? ': ' . mb_substr($last, 0, 300) : ''), t('Zie het logboek hieronder.')];
    }

    // ------------------------------------------------------------------ Let's Encrypt via DNS

    /** De hook die certbot uitvoert (via een shell): install.php --acme-hook auth|cleanup [dns|acmedns|manual] */
    public static function hook(string $what, string $method = 'dns'): string
    {
        $php = is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php';
        return self::shellWord($php) . ' ' . self::shellWord((realpath(SM_ROOT) ?: SM_ROOT) . '/install/install.php') . ' --acme-hook ' . $what
            . ($method !== 'dns' ? ' ' . $method : '');
    }

    /**
     * 1.393.2: een pad voor de hook. Certbot controleert vooraf of het eerste woord een programma is, en neemt
     * aanhalingstekens daarbij letterlijk mee ("Unable to find manual-auth-hook command '/usr/local/bin/php'").
     * Een gewoon pad dus zonder aanhalingstekens; alleen met bijzondere tekens wel (dan zonder die controle, zie hookArgs).
     */
    private static function shellWord(string $path): string
    {
        return preg_match('#^[A-Za-z0-9_./+-]+$#', $path) ? $path : escapeshellarg($path);
    }

    /**
     * De opties voor certbot --manual met de hooks van RzSense
     * @return list<string>
     */
    private static function hookArgs(string $method): array
    {
        $auth = self::hook('auth', $method);
        $args = ['--manual', '--preferred-challenges', 'dns', '--manual-auth-hook', $auth, '--manual-cleanup-hook', self::hook('cleanup', $method)];
        if (str_starts_with($auth, "'")) {
            $args[] = '--disable-hook-validation';   // gequote pad: de controle van certbot zou het niet vinden
        }
        return $args;
    }

    /** De naam zoals je hem bij de meeste DNS-beheerders invult: zonder het hoofddomein (_acme-challenge.reserve) */
    public static function shortName(string $fqdn): string
    {
        $p = explode('.', strtolower($fqdn));
        return count($p) > 2 ? implode('.', array_slice($p, 0, -2)) : $fqdn;
    }

    // ------------------------------------------------------------------ via CNAME (acme-dns)

    /** @return array{server: string, fulldomain: string, at: int}|null de aanmelding bij acme-dns, zonder het wachtwoord */
    public static function acmeDnsPublic(): ?array
    {
        $j = json_decode(self::fresh('le_acmedns'), true);
        return is_array($j) && !empty($j['fulldomain']) && !empty($j['server'])
            ? ['server' => (string) $j['server'], 'fulldomain' => (string) $j['fulldomain'], 'at' => (int) ($j['at'] ?? 0)] : null;
    }

    /**
     * Eén keer aanmelden bij een acme-dns-server. Het wachtwoord komt in le_acmedns_secret (een geheim: nooit getoond,
     * gelogd of geëxporteerd); de naam waar de CNAME naar moet wijzen in le_acmedns.
     * @return array<string, mixed> ok, error, fulldomain
     */
    public static function acmeDnsRegister(string $server, string $by): array
    {
        $server = rtrim(trim($server), '/') ?: self::ACMEDNS_SERVER;
        if (!preg_match('~^https://[a-z0-9.\-]+(:\d{1,5})?(/[a-z0-9._\-/]*)?$~i', $server)) {
            return ['ok' => false, 'error' => t('Gebruik een https-adres voor de acme-dns-server, bv. {u}', ['u' => self::ACMEDNS_SERVER])];
        }
        $r = self::acmeDnsCall($server . '/register', [], []);
        $j = $r['json'];
        if ($r['code'] !== 201 && $r['code'] !== 200 || !is_array($j) || empty($j['username']) || empty($j['password']) || empty($j['fulldomain']) || empty($j['subdomain'])) {
            return ['ok' => false, 'error' => t('Aanmelden bij {s} mislukt ({e})', ['s' => $server, 'e' => $r['error'] ?: 'HTTP ' . $r['code']])];
        }
        $full = strtolower(rtrim((string) $j['fulldomain'], '.'));
        if (!self::validDomain($full)) {
            return ['ok' => false, 'error' => t('De acme-dns-server gaf een ongeldige naam terug')];
        }
        save_setting('le_acmedns_secret', (string) json_encode(['username' => (string) $j['username'], 'password' => (string) $j['password'], 'subdomain' => (string) $j['subdomain']]));
        save_setting('le_acmedns', (string) json_encode(['server' => $server, 'fulldomain' => $full, 'at' => time()]));
        AgentCommands::audit($by, 'Let\'s Encrypt', "aangemeld bij acme-dns ($server): $full");
        return ['ok' => true, 'fulldomain' => $full, 'server' => $server];
    }

    /** De controlecode bij acme-dns zetten (vanuit de hook van certbot) */
    public static function acmeDnsUpdate(string $value): bool
    {
        $pub = self::acmeDnsPublic();
        $sec = json_decode(self::fresh('le_acmedns_secret'), true);
        if (!$pub || !is_array($sec) || empty($sec['username']) || empty($sec['password']) || strlen($value) !== 43) {
            return false;
        }
        $r = self::acmeDnsCall($pub['server'] . '/update', ['X-Api-User: ' . $sec['username'], 'X-Api-Key: ' . $sec['password']],
            ['subdomain' => (string) $sec['subdomain'], 'txt' => $value]);
        return $r['code'] === 200;
    }

    /**
     * @param list<string> $headers
     * @param array<string, string> $body
     * @return array{code: int, json: mixed, error: string}
     */
    private static function acmeDnsCall(string $url, array $headers, array $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
            CURLOPT_POSTFIELDS => $body ? (string) json_encode($body) : '', CURLOPT_USERAGENT => 'RzSense/' . RZMON_VERSION, CURLOPT_FOLLOWLOCATION => false]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return ['code' => $code, 'json' => is_string($raw) ? json_decode($raw, true) : null, 'error' => $err];
    }

    // ------------------------------------------------------------------ met de hand (TXT)

    /** Bestand met de code die je met de hand als TXT-record zet (voor de kaart) */
    private static function manualFile(): string
    {
        return AcmeDns::DIR . '/manual.json';
    }

    /** @return array{zone: string, name: string, value: string, at: int, until: int}|null */
    public static function manualPending(): ?array
    {
        $j = json_decode((string) @file_get_contents(self::manualFile()), true);
        return is_array($j) && !empty($j['value']) && (int) ($j['until'] ?? 0) > time() ? $j : null;
    }

    /**
     * Hook bij "met de hand": de code klaarzetten voor de kaart, en wachten tot het TXT-record in de openbare DNS staat
     * (Cloudflare en Google, elke 15 seconden, hooguit MANUAL_WAIT). true = gevonden.
     */
    public static function manualWait(string $domain, string $value): bool
    {
        $zone = AcmeDns::zone($domain);
        @mkdir(AcmeDns::DIR, 0750, true);
        $until = time() + self::MANUAL_WAIT;
        file_put_contents(self::manualFile(), (string) json_encode(['zone' => $zone, 'name' => self::shortName($zone), 'value' => $value, 'at' => time(), 'until' => $until]));
        @chmod(self::manualFile(), 0640);
        if (($g = @filegroup(Installer::HELPER_DIR)) !== false) {
            @chgrp(self::manualFile(), $g);
        }
        self::log(t('Zet nu bij je DNS-beheer een TXT-record: naam {z}, waarde {v}', ['z' => $zone, 'v' => $value]));
        while (time() < $until) {
            foreach (['https://1.1.1.1/dns-query', 'https://dns.google/resolve'] as $srv) {
                if (in_array($value, self::doh($zone, 'TXT', $srv) ?? [], true)) {
                    self::log('✔ ' . t('Het TXT-record staat in de openbare DNS'));
                    sleep(20);   // nog even, zodat ook de servers van Let's Encrypt hem zien
                    return true;
                }
            }
            @touch(Installer::HELPER_DIR . '/acme.status');
            sleep(15);
        }
        self::log('✘ ' . t('Het TXT-record verscheen niet binnen {n} minuten', ['n' => (int) (self::MANUAL_WAIT / 60)]));
        return false;
    }

    public static function manualDone(): void
    {
        @unlink(self::manualFile());
    }

    /**
     * Het DNS-servertje starten (install/acme-dns.php) en wachten tot het antwoordt
     * @return array{ok: bool, error: string, proc: resource|null}
     */
    private static function dnsStart(string $domain, string $ns): array
    {
        @mkdir(AcmeDns::DIR, 0750, true);
        AcmeDns::removeToken($domain);   // oude codes van een afgebroken poging weg
        $php = is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php';
        $logf = AcmeDns::DIR . '/server.log';
        $p = @proc_open([$php, SM_ROOT . '/install/acme-dns.php', '--domain=' . $domain, '--ns=' . $ns, '--port=' . AcmeDns::port(), '--max=900'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logf, 'w'], 2 => ['file', $logf, 'a']], $pipes);
        if (!is_resource($p)) {
            return ['ok' => false, 'error' => t('Het DNS-servertje start niet'), 'proc' => null];
        }
        for ($i = 0; $i < 20; $i++) {
            usleep(250000);
            if (AcmeDns::ask($domain, AcmeDns::port()) !== null) {
                self::log(t('DNS-servertje draait op poort {p}', ['p' => AcmeDns::port()]));
                return ['ok' => true, 'error' => '', 'proc' => $p];
            }
            if (!proc_get_status($p)['running']) {
                break;
            }
        }
        $why = trim((string) @file_get_contents($logf));
        self::dnsStop($p);
        return ['ok' => false, 'error' => t('Het DNS-servertje antwoordt niet') . ($why !== '' ? ': ' . mb_substr($why, -200) : ''), 'proc' => null];
    }

    /** @param resource $p */
    private static function dnsStop($p): void
    {
        @touch(AcmeDns::DIR . '/stop');
        for ($i = 0; $i < 12 && proc_get_status($p)['running']; $i++) {
            usleep(250000);
        }
        if (proc_get_status($p)['running']) {
            proc_terminate($p);
        }
        proc_close($p);
        foreach (@file(AcmeDns::DIR . '/server.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
            if (str_contains($l, 'vraag') || str_contains($l, 'gestopt')) {
                self::log('  dns: ' . preg_replace('/^\[[0-9:]+\] /', '', $l));
            }
        }
    }

    /**
     * Komt een DNS-vraag van buiten (via de openbare DNS) bij het servertje aan? Met een eigen testcode, via Cloudflare
     * en Google. true = ja, false = nee, null = niet te testen (geen DNS-over-HTTPS bereikbaar).
     */
    private static function dnsOutside(string $domain): ?bool
    {
        $code = 'rzsense-test-' . bin2hex(random_bytes(6));
        AcmeDns::addToken($domain, $code);
        $reach = false;
        try {
            foreach (['https://1.1.1.1/dns-query', 'https://dns.google/resolve'] as $srv) {
                for ($i = 0; $i < 3; $i++) {
                    $t = self::doh(AcmeDns::zone($domain), 'TXT', $srv);
                    if ($t !== null) {
                        $reach = true;
                        if (in_array($code, $t, true)) {
                            return true;
                        }
                    }
                    sleep(2);
                }
            }
        } finally {
            AcmeDns::removeToken($domain, $code);
        }
        return $reach ? false : null;
    }

    // ------------------------------------------------------------------ koppelen aan de webserver

    /**
     * De virtuele host voor het domein, gemaakt uit het 443-blok van rzmon.conf (zodat hij dezelfde regels heeft):
     * ServerName wordt het domein, ServerAlias en het eigen certificaat gaan eruit. null = geen 443-blok.
     */
    public static function apacheVhost(string $main, string $domain, string $cert, string $key): ?string
    {
        if (!preg_match('~^[ \t]*<VirtualHost\s+[^>]*:443\s*>.*?^[ \t]*</VirtualHost>~msi', $main, $m)) {
            return null;
        }
        $out = [];
        foreach (explode("\n", $m[0]) as $l) {
            if (preg_match('/^\s*(ServerAlias|SSLCertificateChainFile)\b/i', $l) || preg_match('/^\s*#.*(self-signed|Let\'s Encrypt)/i', $l)) {
                continue;
            }
            if (preg_match('/^(\s*)ServerName\s/i', $l, $s)) {
                $l = $s[1] . 'ServerName ' . $domain;
            } elseif (preg_match('/^(\s*)SSLCertificateFile\s/i', $l, $s)) {
                $l = $s[1] . 'SSLCertificateFile    ' . $cert;
            } elseif (preg_match('/^(\s*)SSLCertificateKeyFile\s/i', $l, $s)) {
                $l = $s[1] . 'SSLCertificateKeyFile ' . $key;
            } elseif (preg_match('/^(\s*)(ErrorLog|CustomLog)(\s+)(\S*?)rzmon_ssl_/i', $l)) {
                $l = str_replace('rzmon_ssl_', 'rzmon_le_', $l);
            }
            $out[] = $l;
        }
        return "# RzSense – Let's Encrypt voor $domain (aangemaakt door RzSense; niet zelf wijzigen)\n"
            . "# Gemaakt uit het 443-blok van rzmon.conf. rzmon.conf blijft de standaard op poort 443 (agents op het IP-adres).\n"
            . "# Loskoppelen: Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → Let's Encrypt, of: sudo php install/install.php --acme remove\n"
            . implode("\n", $out) . "\n";
    }

    /** nginx-blok voor de container: https op de eigen poort met het Let's Encrypt-certificaat */
    public static function nginxConf(string $domain, int $port, string $cert, string $key, bool $ipv6): string
    {
        return "# RzSense – Let's Encrypt voor $domain (aangemaakt door RzSense; niet zelf wijzigen)\n"
            . "server {\n"
            . "    listen $port ssl;\n"
            . ($ipv6 ? "    listen [::]:$port ssl;\n" : '')
            . "    http2 on;\n"
            . "    server_name $domain;\n"
            . "    ssl_certificate     $cert;\n"
            . "    ssl_certificate_key $key;\n"
            . "    ssl_protocols TLSv1.2 TLSv1.3;\n"
            . "    ssl_session_cache shared:rzle:1m;\n"
            . "    include /tmp/rzsense-site.conf;\n"
            . "}\n";
    }

    /**
     * @param bool $reload ook herladen als de instelling niet verandert (nieuw certificaat in dezelfde bestanden)
     * @return array<string, mixed> ok, error
     */
    public static function deploy(string $domain, bool $reload = false): array
    {
        // 1.388.0: de beheerpagina kan een eigen certificaat hebben, of bewust geen (Instellingen → Certificaten)
        $o = Certs::adminOverride();
        if ($o === false) {
            return self::undeploy();
        }
        if (is_array($o)) {
            return self::deployFiles($o['domain'], $o['cert'], $o['key'], $reload);
        }
        $f = self::certFiles($domain);
        return self::deployFiles($domain, $f['cert'], $f['key'], $reload);
    }

    /**
     * 1.388.0: de virtuele host van de beheerpagina met deze certificaatbestanden (Let's Encrypt of een eigen certificaat)
     * @return array<string, mixed> ok, error
     */
    public static function deployFiles(string $domain, string $cert, string $key, bool $reload = false): array
    {
        if (!self::validDomain($domain)) {
            return ['ok' => false, 'error' => t('Geen geldige domeinnaam')];
        }
        $f = ['cert' => $cert, 'key' => $key];
        if (self::mode() === 'container') {
            if (!is_readable($f['cert']) || !is_readable($f['key'])) {
                return ['ok' => false, 'error' => t('Certificaat niet gevonden in {f}', ['f' => dirname($f['cert'])])];
            }
            return self::swap(self::NGINX_LE, self::nginxConf($domain, self::tlsPort(), $f['cert'], $f['key'], is_file('/proc/net/if_inet6')),
                ['nginx', '-t', '-q', '-e', '/dev/stderr', '-c', self::NGINX_MAIN], ['nginx', '-s', 'reload', '-e', '/dev/stderr', '-c', self::NGINX_MAIN], $reload);
        }
        if (!is_file($f['cert']) || !is_file($f['key'])) {
            return ['ok' => false, 'error' => t('Certificaat niet gevonden in {f}', ['f' => dirname($f['cert'])])];
        }
        $v = self::apacheVhost((string) @file_get_contents(self::APACHE_MAIN), $domain, $f['cert'], $f['key']);
        if ($v === null) {
            return ['ok' => false, 'error' => t('Geen https-blok (poort 443) in {f}', ['f' => self::APACHE_MAIN])];
        }
        $ctl = is_executable('/usr/sbin/apachectl') ? '/usr/sbin/apachectl' : 'apachectl';
        return self::swap(self::APACHE_LE, $v, [$ctl, 'configtest'], ['systemctl', 'reload', 'httpd'], $reload);
    }

    /**
     * Terug naar alleen het eigen certificaat
     * @return array<string, mixed>
     */
    public static function undeploy(): array
    {
        if (self::mode() === 'container') {
            return self::swap(self::NGINX_LE, null, ['nginx', '-t', '-q', '-e', '/dev/stderr', '-c', self::NGINX_MAIN], ['nginx', '-s', 'reload', '-e', '/dev/stderr', '-c', self::NGINX_MAIN]);
        }
        $ctl = is_executable('/usr/sbin/apachectl') ? '/usr/sbin/apachectl' : 'apachectl';
        return self::swap(self::APACHE_LE, null, [$ctl, 'configtest'], ['systemctl', 'reload', 'httpd']);
    }

    /**
     * Configuratiebestand vervangen (of weghalen bij null), testen en herladen. Gaat de test mis, dan de vorige terug.
     * @param list<string> $test
     * @param list<string> $reload
     * @param bool $always ook testen en herladen als het bestand gelijk blijft
     * @return array<string, mixed>
     */
    private static function swap(string $file, ?string $content, array $test, array $reload, bool $always = false): array
    {
        $old = is_file($file) ? (string) file_get_contents($file) : null;
        if ($content === $old && !$always) {
            return ['ok' => true, 'same' => true];
        }
        if ($content === $old) {
            // niets te schrijven: alleen testen en herladen
        } elseif ($content === null) {
            @unlink($file);
        } elseif (file_put_contents("$file.tmp", $content) === false || !@chmod("$file.tmp", 0644) || !rename("$file.tmp", $file)) {
            return ['ok' => false, 'error' => t('Kan {f} niet schrijven', ['f' => $file])];
        }
        $restore = static function () use ($file, $old): void {
            if ($old === null) {
                @unlink($file);
            } else {
                file_put_contents($file, $old);
            }
        };
        if (self::mode() === 'container' && !is_file(self::NGINX_MAIN)) {
            return ['ok' => true];   // nginx start nog (bij het opstarten van de container): hij leest het bestand zelf
        }
        $t = self::exec($test, 60);
        if ($t['code'] !== 0) {
            $restore();
            return ['ok' => false, 'error' => t('De webserver keurt de nieuwe instelling af: {err}', ['err' => mb_substr(trim($t['out']), -400)])];
        }
        $r = self::exec($reload, 60);
        if ($r['code'] !== 0) {
            $restore();
            self::exec($reload, 60);
            return ['ok' => false, 'error' => t('Herladen van de webserver mislukt: {err}', ['err' => mb_substr(trim($r['out']), -400)])];
        }
        self::log($content === null ? "$file weggehaald, webserver herladen" : "$file geschreven, webserver herladen");
        return ['ok' => true];
    }

    // ------------------------------------------------------------------ elke dag (cron)

    /** Container bij het opstarten (container/init.php): het nginx-blok terugzetten, nginx draait nog niet */
    public static function boot(): ?string
    {
        // 1.388.0: een eigen certificaat voor de beheerpagina (of bewust geen) gaat voor Let's Encrypt
        if (self::mode() === 'container') {
            try {
                $o = Certs::adminOverride();
            } catch (Throwable) {
                $o = null;
            }
            if ($o === false) {
                @unlink(self::NGINX_LE);
                return null;
            }
            // 1.389.1: is de poort bezet (bv. door een mailserver), dan geen https-blok: anders start nginx niet
            if ($o !== null && !self::portFree(self::tlsPort())) {
                @unlink(self::NGINX_LE);
                return 'https niet gekoppeld: poort ' . self::tlsPort() . ' is al in gebruik; kies een andere poort bij Instellingen → Certificaten (SSL/TLS) → Let\'s Encrypt';
            }
            if (is_array($o) && is_readable($o['cert']) && is_readable($o['key'])) {
                file_put_contents(self::NGINX_LE, self::nginxConf($o['domain'], self::tlsPort(), $o['cert'], $o['key'], is_file('/proc/net/if_inet6')));
                return 'Eigen certificaat: https op poort ' . self::tlsPort() . ' voor ' . $o['domain'];
            }
        }
        $st = self::state();
        if (empty($st['active']) || empty($st['domain'])) {
            return null;
        }
        $d = (string) $st['domain'];
        $f = self::certFiles($d);
        if (self::mode() !== 'container' || !self::validDomain($d)) {
            return null;
        }
        if (!is_readable($f['cert']) || !is_readable($f['key'])) {
            @unlink(self::NGINX_LE);
            return "Let's Encrypt niet gekoppeld: certificaat niet gevonden in " . dirname($f['cert']);
        }
        // 1.389.1: is de poort bezet (bv. door een mailserver), dan geen https-blok: anders start nginx niet
        if (!self::portFree(self::tlsPort())) {
            @unlink(self::NGINX_LE);
            return "Let's Encrypt niet gekoppeld: poort " . self::tlsPort() . ' is al in gebruik; kies een andere poort bij Instellingen → Certificaten (SSL/TLS) → Let\'s Encrypt';
        }
        // nginx draait nog niet: alleen het bestand neerzetten (nginx leest het zo meteen zelf)
        file_put_contents(self::NGINX_LE, self::nginxConf($d, self::tlsPort(), $f['cert'], $f['key'], is_file('/proc/net/if_inet6')));
        return "Let's Encrypt: https op poort " . self::tlsPort() . " voor $d";
    }

    /** Elke dag één keer vernieuwen vragen (certbot doet pas iets 30 dagen voor het verloopt) */
    public static function cron(): ?string
    {
        $st = self::state();
        if (empty($st['active']) || empty($st['domain']) || self::via() === 'cli' || self::via() === 'none') {
            return null;
        }
        if ((int) self::fresh('le_cron_at') > time() - 86400 || (int) date('G') < 3) {
            return null;
        }
        save_setting('le_cron_at', (string) time());
        // Met de hand: niet vanzelf vernieuwen (dat wacht op jou), maar melden vanaf 30 dagen vooraf, eens per week
        if (($st['method'] ?? '') === 'manual') {
            $to = (int) ($st['to'] ?? 0);
            if ($to > 0 && $to - time() < self::RENEW_DAYS * 86400 && (int) ($st['told'] ?? 0) < time() - 7 * 86400) {
                $st['told'] = time();
                self::saveState($st);
                Monitor::notifySystem('🔐 ' . t('Let\'s Encrypt: vernieuwen met de hand'), t('Het certificaat van {d} verloopt op {to}. Klik bij Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → Let\'s Encrypt op Nu vernieuwen en zet de code die RzSense toont als TXT-record.', ['d' => $st['domain'], 'to' => date('d-m-Y', $to)]), STATUS_WARN, 'problem');
                return "Let's Encrypt: met de hand vernieuwen gemeld voor {$st['domain']}";
            }
            return null;
        }
        $cur = self::status();
        if ($cur && in_array($cur['state'] ?? '', ['running', 'queued'], true)) {
            return null;
        }
        // Al lang een fout? Dan één melding (het beheeradres meldt zelf als het certificaat bijna verloopt)
        $to = (int) ($st['to'] ?? 0);
        if (!empty($st['error']) && $to > 0 && $to - time() < 14 * 86400 && (int) ($st['told'] ?? 0) < time() - 3 * 86400) {
            $st['told'] = time();
            self::saveState($st);
            Monitor::notifySystem('⚠️ ' . t('Let\'s Encrypt: vernieuwen lukt niet'), t('Het certificaat van {d} verloopt op {to} en vernieuwen mislukt: {err}', ['d' => $st['domain'], 'to' => date('d-m-Y', $to), 'err' => $st['error']]), STATUS_WARN, 'problem');
        }
        $r = self::request('renew', (string) $st['domain'], (string) setting('le_email', ''), 'RzMon');
        return $r['ok'] ? "Let's Encrypt: vernieuwen gevraagd voor {$st['domain']}" : "Let's Encrypt: {$r['error']}";
    }

    // ------------------------------------------------------------------ hulpjes

    /** @param array<string, mixed> $s */
    private static function writeStatus(array $s): void
    {
        $f = Installer::HELPER_DIR . '/acme.status';
        @file_put_contents("$f.tmp", (string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        @chmod("$f.tmp", 0660);
        if (($g = @filegroup(Installer::HELPER_DIR)) !== false) {
            @chgrp("$f.tmp", $g);
        }
        @rename("$f.tmp", $f);
    }

    private static function log(string $line): void
    {
        $f = Installer::HELPER_DIR . '/acme.log';
        @file_put_contents($f, '[' . date('H:i:s') . '] ' . $line . "\n", FILE_APPEND);
        @chmod($f, 0660);
        if (($g = @filegroup(Installer::HELPER_DIR)) !== false) {
            @chgrp($f, $g);
        }
    }

    /**
     * Een programma uitvoeren zonder shell; uitvoer naar het logboek
     * @param list<string> $cmd
     * @return array{code: int, out: string}
     */
    private static function exec(array $cmd, int $timeout, ?callable $tick = null): array
    {
        $p = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($p)) {
            self::log('✘ ' . basename($cmd[0]) . ': ' . t('kan niet starten'));
            return ['code' => 127, 'out' => ''];
        }
        stream_set_blocking($pipes[1], false);
        $out = '';
        $end = time() + $timeout;
        $last = time();
        while (true) {
            $chunk = (string) fread($pipes[1], 8192);
            if ($chunk !== '') {
                $out .= $chunk;
                foreach (explode("\n", rtrim($chunk)) as $l) {
                    if (trim($l) !== '') {
                        self::log('  ' . mb_substr($l, 0, 400));
                    }
                }
            }
            $s = proc_get_status($p);
            if (!$s['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                proc_close($p);
                return ['code' => (int) $s['exitcode'], 'out' => $out];
            }
            if (time() > $end) {
                proc_terminate($p);
                fclose($pipes[1]);
                proc_close($p);
                self::log('✘ ' . t('duurde te lang; gestopt'));
                return ['code' => 124, 'out' => $out . "\ntimeout"];
            }
            if ($tick && time() - $last >= 5) {
                $tick();
                $last = time();
            }
            usleep(200000);
        }
    }

    /** SHA-256 van het eerste certificaat in een PEM-bestand (hoofdletters, zonder dubbele punten) */
    private static function fileFp(string $file): ?string
    {
        $pem = is_readable($file) ? (string) file_get_contents($file) : '';
        $fp = $pem !== '' ? @openssl_x509_fingerprint($pem, 'sha256') : false;
        return is_string($fp) ? strtoupper($fp) : null;
    }

    /** @return array{to: int, issuer: string}|null */
    private static function fileInfo(string $file): ?array
    {
        $i = @openssl_x509_parse((string) @file_get_contents($file));
        if (!is_array($i)) {
            return null;
        }
        $iss = $i['issuer'] ?? [];
        return ['to' => (int) ($i['validTo_time_t'] ?? 0), 'issuer' => trim((string) ($iss['O'] ?? '') . ' ' . (string) ($iss['CN'] ?? ''))];
    }
}
