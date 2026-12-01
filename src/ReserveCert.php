<?php
declare(strict_types=1);

/**
 * 1.375.0: één gedeeld eigen certificaat voor de hoofdserver en de reserve. De hoofdserver maakt zijn eigen certificaat
 * (OwnCert) met ook de namen en IP-adressen van de reserve, en geeft certificaat en sleutel versleuteld mee in het
 * antwoord op de hello van de reserve. De reserve zet ze in zijn webserver (Apache, of nginx in de container). Agents
 * controleren alleen de vingerafdruk van de sleutel: met dezelfde sleutel werkt https://<IP van de reserve> voor hen
 * meteen, zonder reverse proxy en zonder Let's Encrypt.
 *
 * - Standaard aan; op de reserve uit te zetten (reserve_cert_share = 0). Let's Encrypt voor een eigen naam kan op de
 *   reserve daarnaast gewoon (dat is een apart blok in de webserver; het eigen certificaat blijft voor het IP-adres).
 * - De hoofdserver bewaart een kopie van het certificaat in gebruik (SHARE) die de webgebruiker kan lezen; die schrijft
 *   OwnCert::install (als root via de hulpdienst, of direct in de container). Ontbreekt die of horen de namen van de
 *   reserve er niet in, dan vraagt de hoofdserver zelf een nieuw certificaat (klaarzetten → wisselen) of alleen de kopie.
 * - De sleutel staat zo op twee machines. Dat voegt weinig toe: de reserve heeft al een volledige kopie van de database,
 *   met de sleutels van alle agents.
 */
final class ReserveCert
{
    /** Hoofdserver: kopie van het certificaat in gebruik, voor de reserve */
    private const SHARE = 'shared-cert.json';
    /** Reserve: wat de hoofdserver stuurde, voor de webserver */
    public const INCOMING = 'from-primary.json';
    /** Zo vaak (seconden) ten hoogste certificaat en sleutel naar de reserve */
    private const SEND_EVERY = 600;
    private const MAX_NAMES = 24;

    // ------------------------------------------------------------------ allebei

    /** Reserve: het certificaat van de hoofdserver gebruiken? (standaard ja) */
    public static function wanted(): bool
    {
        return setting('reserve_cert_share', '1') !== '0';
    }

    /**
     * De SAN's van een certificaat (kleine letters, zonder DNS:/IP Address:)
     * @return list<string>
     */
    public static function sans(string $pem): array
    {
        $x = $pem !== '' ? openssl_x509_parse($pem) : false;
        $out = [];
        foreach (explode(',', (string) ($x['extensions']['subjectAltName'] ?? '')) as $p) {
            $p = trim((string) preg_replace('/^(DNS|IP Address|IP):/i', '', trim($p)));
            if ($p !== '') {
                $out[] = strtolower($p);
            }
        }
        return $out;
    }

    /** Horen certificaat en sleutel bij elkaar? Geeft de vingerafdruk, of null */
    public static function check(string $crt, string $key): ?string
    {
        if ($crt === '' || $key === '' || !@openssl_x509_check_private_key($crt, $key)) {
            return null;
        }
        $x = openssl_x509_parse($crt);
        if (!$x || (int) ($x['validTo_time_t'] ?? 0) < time()) {
            return null;
        }
        return OwnCert::spkiPin($crt);
    }

    /** Een bestand dat de webgebruiker kan lezen, ook als root het schrijft (groep van de map) */
    private static function writePrivate(string $file, string $data): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return false;
        }
        $old = umask(077);
        $ok = @file_put_contents("$file.tmp", $data) !== false;
        umask($old);
        if ($ok && function_exists('posix_geteuid') && posix_geteuid() === 0 && ($grp = @filegroup($dir)) !== false) {
            @chgrp("$file.tmp", $grp);
            @chmod("$file.tmp", 0640);
        }
        return $ok && @rename("$file.tmp", $file);
    }

    // ------------------------------------------------------------------ hoofdserver

    /**
     * De namen van de reserve voor in het eigen certificaat (leeg als de reserve geen gedeeld certificaat wil)
     * @return list<string>
     */
    public static function reserveNames(): array
    {
        if (Reserve::role() !== 'primary' || setting('reserve_cert_share', '') !== '1') {
            return [];
        }
        $n = json_decode((string) setting('reserve_cert_names', '[]'), true);
        return is_array($n) ? array_values(array_filter(array_map('strval', $n), [OwnCert::class, 'validName'])) : [];
    }

    /** Na OwnCert::install op de hoofdserver: kopie voor de reserve bijwerken */
    public static function writeShare(string $crt, string $key): void
    {
        if (Reserve::role() !== 'primary' || ($pin = self::check($crt, $key)) === null) {
            return;
        }
        self::writePrivate(Reserve::dir() . '/' . self::SHARE, (string) json_encode(['crt' => $crt, 'key' => $key, 'pin' => $pin, 'at' => time()]));
    }

    /**
     * Alleen de kopie maken van het certificaat in gebruik (zonder nieuw certificaat): als root via de hulpdienst, of
     * direct als de sleutel leesbaar is (container).
     * @return array{ok: bool, error: ?string}
     */
    public static function exportShare(): array
    {
        $p = OwnCert::paths();
        $crt = $p ? (string) @file_get_contents($p['cert']) : '';
        $key = $p ? (string) @file_get_contents($p['key']) : '';
        $pin = self::check($crt, $key);
        if ($pin === null) {
            return ['ok' => false, 'error' => t('Certificaat of sleutel niet te lezen (als root uitvoeren)')];
        }
        self::writeShare($crt, $key);
        return ['ok' => true, 'error' => null];
    }

    /**
     * De kopie, als die bij het certificaat in gebruik hoort
     * @return array{crt: string, key: string, pin: string}|null
     */
    private static function share(): ?array
    {
        $s = json_decode((string) @file_get_contents(Reserve::dir() . '/' . self::SHARE), true);
        if (!is_array($s) || empty($s['pin']) || !in_array((string) $s['pin'], AgentCrypto::ownPins(), true)) {
            return null;
        }
        return ['crt' => (string) $s['crt'], 'key' => (string) $s['key'], 'pin' => (string) $s['pin']];
    }

    /**
     * Hello van de reserve: wat hij meldt bewaren, en (zo nodig) certificaat en sleutel meegeven.
     * @param array<string, mixed> $in
     * @return array{crt: string, key: string}|null
     */
    public static function onHello(array $in): ?array
    {
        $c = $in['cert'] ?? null;
        if (!is_array($c)) {
            return null;   // oudere reserve
        }
        $names = array_slice(array_values(array_unique(array_filter(array_map(static fn($n) => strtolower((string) $n), (array) ($c['names'] ?? [])),
            [OwnCert::class, 'validName']))), 0, self::MAX_NAMES);
        save_setting('reserve_cert_share', !empty($c['share']) ? '1' : '0');
        save_setting('reserve_cert_names', (string) json_encode($names));
        save_setting('reserve_door', AgentCrypto::validUrl(rtrim((string) ($c['door'] ?? ''), '/')) ? rtrim((string) $c['door'], '/') : '');
        $pin = preg_match('#^[A-Za-z0-9+/=]{40,64}$#', (string) ($c['pin'] ?? '')) ? (string) $c['pin'] : '';
        if ($pin !== (string) setting('reserve_cert_pin', '')) {
            save_setting('reserve_cert_pin', $pin);
            // Ander certificaat op de reserve: het adres voor de agents opnieuw bekijken (anders pas na een uur)
            foreach (array_unique([self::agentUrlRaw(), (string) setting('reserve_door', '')]) as $u) {
                if ($u !== '' && str_starts_with($u, 'https://')) {
                    AgentCrypto::urlTrust($u, true);
                }
            }
        }
        if (empty($c['share'])) {
            return null;
        }
        $s = self::share();
        if ($s === null || $s['pin'] === $pin || (int) setting('reserve_cert_sent', '0') > time() - self::SEND_EVERY) {
            return null;
        }
        save_setting('reserve_cert_sent', (string) time());
        return ['crt' => $s['crt'], 'key' => $s['key']];
    }

    private static function agentUrlRaw(): string
    {
        return rtrim((string) (setting('reserve_agent_url', '') ?: setting('reserve_url', '')), '/');
    }

    /**
     * Het adres van de reserve voor de agents: het ingestelde adres; anders het adres dat de reserve meldt als dat te
     * controleren is (http, geldig certificaat of het gedeelde); anders de nooddeur van de reserve (https op zijn
     * IP-adres) met het gedeelde certificaat. Zo werkt het ook zonder reverse proxy.
     */
    public static function agentUrl(): string
    {
        $set = rtrim((string) setting('reserve_agent_url', ''), '/');
        if ($set !== '') {
            return $set;
        }
        $url = rtrim((string) setting('reserve_url', ''), '/');
        $door = (string) setting('reserve_door', '');
        if ($door === '' || ($url !== '' && AgentCrypto::validUrl($url) && str_starts_with($url, 'https://') && AgentCrypto::urlSpec($url) !== null)) {
            return $url;
        }
        return self::shared() ? $door : $url;
    }

    /** Gebruikt de reserve hetzelfde certificaat als deze hoofdserver? */
    public static function shared(): bool
    {
        $pin = (string) setting('reserve_cert_pin', '');
        return $pin !== '' && in_array($pin, AgentCrypto::ownPins(), true);
    }

    /**
     * Hoofdserver, elke 10 minuten (Reserve::primaryCron): ontbreken de namen van de reserve in het certificaat, of de
     * kopie voor de reserve? Dan zelf regelen (direct of via de hulpdienst), of één keer melden met het commando.
     */
    public static function primaryCron(): ?string
    {
        if (Reserve::role() !== 'primary' || setting('reserve_cert_share', '') !== '1' || OwnCert::next() !== null
            || strtotime((string) setting('reserve_seen', '')) < time() - 86400 || (int) setting('reserve_cert_check', '0') > time() - 600) {
            return null;
        }
        save_setting('reserve_cert_check', (string) time());
        $need = self::need();
        save_setting('reserve_cert_need', $need ?? '');
        if ($need === null || (int) setting('reserve_cert_asked', '0') > time() - 86400) {
            return null;
        }
        save_setting('reserve_cert_asked', (string) time());
        $what = $need === 'share' ? 'share' : (OwnCert::pinnedAgents() ? 'prepare' : 'renew');
        $via = OwnCert::via();
        if ($via === 'direct') {
            $r = $what === 'share' ? self::exportShare() : ($what === 'prepare' ? OwnCert::prepare('RzSense') : OwnCert::renew('RzSense'));
            return $r['ok'] ? t('Gedeeld certificaat voor de reserve: {w}', ['w' => $what]) : t('Gedeeld certificaat voor de reserve mislukt: {e}', ['e' => (string) $r['error']]);
        }
        if ($via === 'helper') {
            @file_put_contents(Installer::HELPER_DIR . '/cert.request', json_encode(['nonce' => bin2hex(random_bytes(16)), 'by' => 'RzSense', 'action' => $what]));
            return t('Gedeeld certificaat voor de reserve: gevraagd aan de hulpdienst ({w})', ['w' => $what]);
        }
        $cmd = OwnCert::cliCommand() . ($what === 'share' ? ' --share' : '');
        Monitor::sysInfo('cert', null, null, '🔐 ' . t('Certificaat delen met de reserve'),
            fn() => t('De reserve kan hetzelfde certificaat gebruiken als deze server, zodat agents hem ook zonder reverse proxy vertrouwen. Voer daarvoor op de server uit: {cmd}', ['cmd' => $cmd]));
        return null;
    }

    /** null = in orde; 'names' = nieuw certificaat nodig (namen van de reserve ontbreken); 'share' = alleen de kopie */
    public static function need(): ?string
    {
        $cur = OwnCert::current();
        if (empty($cur['pem'])) {
            return null;   // geen https op deze server: niets te delen
        }
        $have = self::sans((string) $cur['pem']);
        if (array_diff(self::reserveNames(), $have)) {
            return 'names';
        }
        return self::share() === null ? 'share' : null;
    }

    /** @return array<string, mixed> voor de kaart Reserve-RzSense op de hoofdserver */
    public static function primaryInfo(): array
    {
        $need = (string) setting('reserve_cert_need', '');
        return ['share' => setting('reserve_cert_share', '') === '1', 'known' => setting('reserve_cert_share', '') !== '', 'shared' => self::shared(),
            'names' => self::reserveNames(), 'need' => $need, 'pending' => OwnCert::next() !== null,
            'cli' => OwnCert::via() === 'cli' && $need !== '' ? OwnCert::cliCommand() . ($need === 'share' ? ' --share' : '') : '',
            'door' => (string) setting('reserve_door', ''), 'agent_url' => self::agentUrl()];
    }

    // ------------------------------------------------------------------ reserve

    /** @return array<string, mixed> wat de reserve in zijn hello meldt */
    public static function hello(): array
    {
        $cur = OwnCert::current();
        return ['share' => self::wanted(), 'names' => OwnCert::baseNames(), 'pin' => (string) ($cur['pin'] ?? ''), 'door' => self::door()];
    }

    /** De nooddeur van deze server (https op het IP-adres), of '' als het IP-adres niet bekend is */
    private static function door(): string
    {
        $d = rtrim(Https::door(), '/');
        return AgentCrypto::validUrl($d) ? $d : '';
    }

    /**
     * Reserve: het antwoord op de hello.
     * @param array<string, mixed> $m
     */
    public static function onReply(array $m): ?string
    {
        $c = $m['cert'] ?? null;
        if (!self::wanted() || !is_array($c)) {
            return null;
        }
        $crt = (string) ($c['crt'] ?? '');
        $key = (string) ($c['key'] ?? '');
        $pin = self::check($crt, $key);
        if ($pin === null) {
            self::state('error', t('De hoofdserver stuurde een certificaat dat niet bij de sleutel hoort'));
            return null;
        }
        if (!self::writePrivate(Reserve::dir() . '/' . self::INCOMING, (string) json_encode(['crt' => $crt, 'key' => $key, 'pin' => $pin, 'at' => time()]))) {
            self::state('error', t('Kan {f} niet schrijven', ['f' => Reserve::dir() . '/' . self::INCOMING]));
            return null;
        }
        return self::apply('shared');
    }

    /** Op de reserve: het certificaat van de hoofdserver gaan gebruiken (shared), of weer een eigen maken (own) */
    public static function apply(string $what): ?string
    {
        $via = OwnCert::via();
        if ($via === 'direct') {
            $r = $what === 'shared' ? OwnCert::installShared('RzSense') : OwnCert::renew('RzSense');
            self::state($r['ok'] ? ($what === 'shared' ? 'ok' : 'off') : 'error', $r['ok'] ? '' : (string) $r['error']);
            return $r['ok'] ? ($what === 'shared' ? t('Reserve: certificaat van de hoofdserver in gebruik') : t('Reserve: weer een eigen certificaat')) : t('Reserve: certificaat wisselen mislukt: {e}', ['e' => (string) $r['error']]);
        }
        if ($via === 'helper') {
            @file_put_contents(Installer::HELPER_DIR . '/cert.request', json_encode(['nonce' => bin2hex(random_bytes(16)), 'by' => 'RzSense', 'action' => $what === 'shared' ? 'shared' : 'renew']));
            self::state('wait', '');
            return t('Reserve: certificaat wisselen gevraagd aan de hulpdienst');
        }
        self::state('cli', '', OwnCert::cliCommand() . ($what === 'shared' ? ' --shared' : ' --now'));
        return null;
    }

    private static function state(string $state, string $error, string $cli = ''): void
    {
        save_setting('reserve_cert_state', (string) json_encode(['state' => $state, 'error' => mb_substr($error, 0, 300), 'cli' => $cli, 'at' => time()]));
    }

    /**
     * Het certificaat dat de hoofdserver stuurde
     * @return array{crt: string, key: string, pin: string}|null
     */
    public static function incoming(): ?array
    {
        $s = json_decode((string) @file_get_contents(Reserve::dir() . '/' . self::INCOMING), true);
        if (!is_array($s) || self::check((string) ($s['crt'] ?? ''), (string) ($s['key'] ?? '')) === null) {
            return null;
        }
        return ['crt' => (string) $s['crt'], 'key' => (string) $s['key'], 'pin' => (string) $s['pin']];
    }

    /** @return array<string, mixed> voor de kaart op de reserve */
    public static function reserveInfo(): array
    {
        $st = json_decode((string) setting('reserve_cert_state', ''), true) ?: [];
        $in = self::incoming();
        $cur = (string) (OwnCert::current()['pin'] ?? '');
        return ['share' => self::wanted(), 'same' => $in !== null && $cur !== '' && $cur === $in['pin'], 'received' => $in !== null,
            'state' => (string) ($st['state'] ?? ''), 'error' => (string) ($st['error'] ?? ''), 'cli' => (string) ($st['cli'] ?? ''), 'door' => self::door()];
    }

    /** Reserve: aan- of uitzetten (knop op de kaart) */
    public static function setWanted(bool $on): ?string
    {
        save_setting('reserve_cert_share', $on ? '1' : '0');
        save_setting('reserve_cert_state', '');
        if ($on) {
            return self::incoming() !== null ? self::apply('shared') : null;   // anders bij de volgende hello
        }
        @unlink(Reserve::dir() . '/' . self::INCOMING);
        $p = OwnCert::paths();
        return $p && is_file($p['cert'] . '.shared') ? self::apply('own') : null;
    }
}
