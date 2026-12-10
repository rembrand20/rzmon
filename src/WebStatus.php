<?php
declare(strict_types=1);

/**
 * Terminalcommando "--web": hoe is RzSense hier bereikbaar (poorten, https, certificaat, doorsturen)?
 * En de https-poort instellen, ook als het https-blok bij het opstarten niet is aangezet.
 *
 *   php install/install.php --web                 (in de container: docker exec rzsense php install/install.php --web)
 *   php install/install.php --web poort 9444      (of: standaard)
 */
final class WebStatus
{
    /** Luistert er iets op deze poort van deze machine? */
    public static function listening(int $port): bool
    {
        foreach (['127.0.0.1', '[::1]'] as $h) {
            $c = @stream_socket_client("tcp://$h:$port", $en, $es, 1);
            if ($c) {
                fclose($c);
                return true;
            }
        }
        return false;
    }

    /** De poort in het https-blok van nginx (container), of 0 als er geen blok is */
    public static function blockPort(): int
    {
        $f = LetsEncrypt::NGINX_LE;
        if (!is_file($f)) {
            return 0;
        }
        return preg_match('/^\s*listen\s+(\d+)\s/m', (string) @file_get_contents($f), $m) ? (int) $m[1] : 0;
    }

    /**
     * Alles over de bereikbaarheid, als gegevens (de tekst maakt text()).
     * @return array<string, mixed>
     */
    public static function report(): array
    {
        $mode = LetsEncrypt::mode();
        $tls = LetsEncrypt::tlsPort();
        $setPort = (int) setting('le_tls_port', '0');
        $st = LetsEncrypt::state();
        $cert = null;
        $domain = (string) ($st['domain'] ?? '');
        $o = null;
        try {
            $o = Certs::adminOverride();
        } catch (Throwable) {
        }
        if (is_array($o)) {
            $cert = ['soort' => 'eigen certificaat', 'domain' => $o['domain'], 'file' => $o['cert']];
        } elseif ($o === false) {
            $cert = ['soort' => 'bewust geen (alleen het eigen certificaat van de nooddeur)', 'domain' => '', 'file' => ''];
        } elseif (!empty($st['active']) && $domain !== '') {
            $cert = ['soort' => "Let's Encrypt", 'domain' => $domain, 'file' => LetsEncrypt::certFiles($domain)['cert']];
        }
        if ($cert && $cert['file'] !== '') {
            $i = @openssl_x509_parse((string) @file_get_contents($cert['file']));
            $cert['found'] = is_array($i);
            $cert['to'] = is_array($i) ? (int) ($i['validTo_time_t'] ?? 0) : 0;
        }
        $block = $mode === 'container' ? self::blockPort() : 0;
        $why = '';
        if ($mode === 'container' && $block === 0) {
            $why = match (true) {
                $cert === null && self::listening($tls) => "er is geen certificaat gekoppeld, en poort $tls is bezet door een ander programma: kies een andere met --web poort",
                $cert === null => 'er is geen certificaat gekoppeld (Let\'s Encrypt of een eigen certificaat)',
                $o === false => 'de beheerpagina gebruikt bewust geen certificaat (Certificaten → Beheerpagina)',
                empty($cert['found']) => 'het certificaat is niet gevonden in ' . dirname((string) $cert['file']),
                self::listening($tls) => "poort $tls is al in gebruik door een ander programma: kies een andere met --web poort",
                default => 'het https-blok is na het opstarten weggehaald; zet het terug met: --web poort ' . $tls,
            };
        }
        $role = Reserve::role();
        $admin = Https::adminUrl();
        $adminHost = Https::adminHost();
        $primary = (string) setting('reserve_primary_url', '');
        $primaryAdmin = (string) setting('reserve_primary_admin', '');
        $ips = static function (string $host): array {
            if ($host === '') {
                return [];
            }
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                return [$host];
            }
            $l = @gethostbynamel($host);
            return is_array($l) ? $l : [];
        };
        $adminIps = $ips($adminHost);
        $primaryIps = array_values(array_unique(array_merge($ips(Https::adminHost($primary)), $ips(Https::adminHost($primaryAdmin)))));
        $on = setting('https_only', '0') === '1' && $adminHost !== '';
        $foreign = Https::foreignAdmin();
        $toPrimary = $role === 'reserve' && $adminIps && array_intersect($adminIps, $primaryIps);
        return [
            'mode' => $mode,
            'web' => ['port' => LetsEncrypt::httpPort(), 'up' => self::listening(LetsEncrypt::httpPort())],
            'door' => ['port' => OwnCert::port(), 'up' => self::listening(OwnCert::port())],
            'tls' => ['port' => $tls, 'up' => self::listening($tls), 'block' => $block,
                'from' => $setPort > 1023 ? 'ingesteld' : (getenv('RZMON_TLS_PORT') ? 'RZMON_TLS_PORT' : 'standaard')],
            'cert' => $cert,
            'why' => $why,
            'role' => $role,
            'admin' => $admin,
            'admin_ips' => $adminIps,
            'https_only' => setting('https_only', '0') === '1',
            'login_block' => setting('http_login_block', '0') === '1',
            'foreign' => $foreign,
            'primary' => $primary,
            'primary_admin' => $primaryAdmin,
            'primary_ips' => $primaryIps,
            'redirect' => $on && !$foreign ? $admin : '',
            'to_primary' => (bool) $toPrimary,
            'trusted' => (string) setting('trusted_networks', ''),
        ];
    }

    /** @param array<string, mixed> $r */
    public static function text(array $r): string
    {
        $ok = static fn(bool $b): string => $b ? '✔ luistert' : '✘ luistert NIET';
        $out = "RzSense: bereikbaarheid op deze server\n";
        $out .= 'Soort installatie: ' . ($r['mode'] === 'container' ? 'container' : ($r['mode'] === 'apache' ? 'Apache (install-rocky.sh)' : 'onbekend')) . "\n\n";
        $out .= "Poorten\n";
        $out .= sprintf("  web (http)           %-6d %s\n", $r['web']['port'], $ok($r['web']['up']));
        $out .= sprintf("  nooddeur (https)     %-6d %s   (eigen certificaat; zonder doorsturen alleen vanuit je interne netwerken)\n", $r['door']['port'], $ok($r['door']['up']));
        if ($r['mode'] === 'container') {
            // Geen https-blok en toch iets op de poort: dat is niet RzSense (bv. een mailserver als Axigen op 9443)
            $tlsState = $r['tls']['up'] && !$r['tls']['block'] ? '✘ bezet door een ander programma (niet RzSense)' : $ok($r['tls']['up']);
            $out .= sprintf("  https (certificaat)  %-6d %s   (poort: %s)\n", $r['tls']['port'], $tlsState, $r['tls']['from']);
            if ($r['tls']['block'] && $r['tls']['block'] !== $r['tls']['port']) {
                $out .= "  ⚠ het https-blok van nginx staat op poort {$r['tls']['block']}, niet op {$r['tls']['port']}\n";
            }
            if ($r['why'] !== '') {
                $out .= "  ⚠ https met certificaat staat uit: {$r['why']}\n";
            }
        }
        $out .= "\nCertificaat\n";
        $c = $r['cert'];
        if (!$c) {
            $out .= "  geen (Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS))\n";
        } else {
            $out .= "  {$c['soort']}" . ($c['domain'] !== '' ? " voor {$c['domain']}" : '') . "\n";
            if ($c['file'] !== '') {
                $out .= empty($c['found']) ? '  ✘ niet gevonden: ' . $c['file'] . "\n"
                    : '  geldig tot ' . date('d-m-Y', (int) $c['to']) . ((int) $c['to'] < time() ? '  ✘ VERLOPEN' : '') . "\n";
            }
        }
        $out .= "\nBeheeradres en doorsturen\n";
        $out .= '  rol:                 ' . ($r['role'] === 'reserve' ? 'Standby (reserve)' : ($r['role'] === 'primary' ? 'hoofdserver' : 'losse server')) . "\n";
        $out .= '  beheeradres:         ' . ($r['admin'] !== '' ? $r['admin'] . ($r['admin_ips'] ? '  (' . implode(', ', $r['admin_ips']) . ')' : '') : '(niet ingesteld)') . "\n";
        $out .= '  alleen via https:    ' . ($r['https_only'] ? 'aan' : 'uit') . "\n";
        if ($r['role'] === 'reserve') {
            $out .= '  hoofdserver:         ' . ($r['primary'] !== '' ? $r['primary'] : '?') . ($r['primary_ips'] ? '  (' . implode(', ', $r['primary_ips']) . ')' : '') . "\n";
            if ($r['primary_admin'] !== '') {
                $out .= "  beheeradres hoofd:   {$r['primary_admin']}\n";
            }
        }
        if ($r['redirect'] === '') {
            $out .= "  ✔ RzSense stuurt niet door: open hem op elk adres van deze server\n";
        } else {
            $out .= "  → http (poort {$r['web']['port']}) stuurt door naar {$r['redirect']}\n";
            $out .= "  → https van buiten je interne netwerken ook (alleen via {$r['admin']} niet)\n";
            if ($r['to_primary']) {
                $out .= "  ⚠ dat adres wijst naar de hoofdserver, niet naar deze Standby. Daarom kom je steeds op de hoofdserver uit.\n";
                $out .= "    Oplossing: --web adres https://<naam van deze Standby>:<poort>   (of: --web adres leeg)\n";
            }
        }
        $cmd = $r['mode'] === 'container' ? 'docker (of podman) exec rzsense php install/install.php' : 'sudo php ' . (realpath(SM_ROOT) ?: SM_ROOT) . '/install/install.php';
        $out .= "\nCommando's ($cmd …)\n";
        $out .= "  --web poort <nummer>|standaard   https-poort kiezen en meteen aanzetten\n";
        $out .= "  --web adres <url>|leeg           beheeradres van deze server instellen (leeg: niet doorsturen)\n";
        return $out;
    }

    /**
     * https-poort instellen en het https-blok (opnieuw) aanzetten
     * @return array{ok: bool, message: string}
     */
    public static function setPort(string $arg): array
    {
        if (LetsEncrypt::mode() !== 'container') {
            return ['ok' => false, 'message' => 'Alleen in de container: bij een gewone installatie gebruikt Apache poort 443'];
        }
        $port = in_array(strtolower($arg), ['standaard', 'default', '0'], true) ? 0 : (int) $arg;
        if ($port === 0 && !in_array(strtolower($arg), ['standaard', 'default', '0'], true)) {
            return ['ok' => false, 'message' => 'Gebruik: --web poort <nummer>|standaard'];
        }
        // Er luistert nu niets op de oude poort zonder https-blok: dan mag dezelfde poort opnieuw (setTlsPort ziet hem als vrij)
        $r = LetsEncrypt::setTlsPort($port, 'terminal');
        if (!$r['ok']) {
            return ['ok' => false, 'message' => (string) $r['error']];
        }
        $p = (int) $r['port'];
        if (self::blockPort() !== $p) {
            // Geen https-blok (bv. niet aangezet bij het opstarten): het certificaat opnieuw koppelen
            $a = Certs::applyAdmin('terminal');
            if (!$a['ok']) {
                return ['ok' => false, 'message' => "Poort $p is ingesteld, maar https aanzetten lukte niet: " . (string) ($a['error'] ?? 'onbekend')];
            }
        }
        for ($i = 0; $i < 10 && !self::listening($p); $i++) {
            usleep(300000);
        }
        if (!self::listening($p)) {
            return ['ok' => false, 'message' => "Poort $p is ingesteld, maar RzSense luistert er nog niet op. Kijk met --web wat er ontbreekt (meestal het certificaat)."];
        }
        return ['ok' => true, 'message' => "✔ https met certificaat op poort $p staat aan. Zet de poort ook open in de firewall (en bij je provider)."];
    }

    /**
     * Beheeradres van deze server instellen (of leeg: niet meer doorsturen)
     * @return array{ok: bool, message: string}
     */
    public static function setAdmin(string $arg): array
    {
        $u = rtrim(trim($arg), '/');
        if (in_array(strtolower($u), ['leeg', 'uit', 'geen', ''], true)) {
            save_setting('admin_url', '');
            save_setting('https_only', '0');
            save_setting('http_login_block', '0');
            AgentCommands::audit('terminal', 'Beheeradres', 'leeg; https_only = 0, http_login_block = 0');
            return ['ok' => true, 'message' => '✔ Beheeradres leeg: RzSense stuurt niet meer door. Stel later het eigen adres in bij Instellingen → Toegang tot RzSense.'];
        }
        $host = (string) parse_url($u, PHP_URL_HOST);
        if (!preg_match('#^https://#i', $u) || $host === '' || parse_url($u, PHP_URL_PATH) || parse_url($u, PHP_URL_QUERY)) {
            return ['ok' => false, 'message' => 'Geef een adres als https://rzsense.jouwdomein.nl:9444 (met https://, zonder pad), of: leeg'];
        }
        save_setting('admin_url', $u);
        AgentCommands::audit('terminal', 'Beheeradres', $u);
        return ['ok' => true, 'message' => "✔ Beheeradres: $u" . (setting('https_only', '0') === '1' ? ' (http stuurt hierheen door)' : '')];
    }
}
