<?php
declare(strict_types=1);

/**
 * 1.425.0: certificaten die RzSense zelf bij RzPKI aanvroeg en niet meer gebruikt, ook in RzPKI intrekken, en bij mTLS
 * de intrekkingslijst (CRL) van RzPKI in de webserver gebruiken.
 *
 * Intrekken (alleen als de schakelaar aan staat, alleen op de Active, via de API van RzPKI met een token met "Mag eigen
 * certificaten intrekken"):
 *  - servercertificaat: zodra het hier verwijderd is (nergens meer gekoppeld), na 24 uur wachten, en alleen als de
 *    agents en de Standby het niet meer gebruiken (de vingerafdruk staat niet meer bij de eigen certificaten). Reden 4.
 *  - clientcertificaat van een agent: het vorige, zodra de agent laat zien dat hij het nieuwe gebruikt. Reden 4.
 *  - server verwijderd: zijn clientcertificaten. Reden 5.
 *  - al verlopen: niet intrekken (dat maakt de CRL alleen langer).
 * Eén per minuut, in een wachtrij (setting pki_revoke_q). Gaat het mis, dan later opnieuw; zonder het recht (403)
 * wacht de hele wachtrij een uur.
 *
 * CRL bij mTLS: elk half uur de CRL's van RzPKI ophalen (tussencertificaat en root, met controle van het certificaat
 * van RzPKI) en met openssl controleren tegen de bevestigde root. 1.425.1: de ingetrokken serienummers controleert
 * RzSense zelf (Pki::mtls), niet de webserver: de CRL van step-ca heeft een Issuing Distribution Point dat niet bij het
 * CRL-adres in de certificaten past, en dan weigerde nginx (OpenSSL: "different CRL scope") elk clientcertificaat.
 */
final class PkiRevoke
{
    /** Zo lang na het verwijderen van het servercertificaat wachten met intrekken */
    public const WAIT = 86400;
    /** Ten hoogste zoveel certificaten in de wachtrij en in het logboekje */
    private const MAX_Q = 200;
    private const MAX_LOG = 20;
    /** Zo vaak de CRL ophalen, en hoe lang hij nog minstens geldig moet zijn om hem te gebruiken */
    private const CRL_EVERY = 1800;

    public static function on(): bool
    {
        return setting('pki_revoke', '0') === '1';
    }

    /** Serienummer in één schrijfwijze (hex, kleine letters, zonder voorloopnullen), zoals RzPKI hem gebruikt */
    public static function serial(string $s): string
    {
        $s = strtolower(ltrim(trim($s), '0'));
        return preg_match('/^[0-9a-f]{1,80}$/', $s) ? $s : '';
    }

    /** Serienummer van een certificaat (PEM) */
    public static function serialOf(string $pem): string
    {
        return self::serial((string) ((@openssl_x509_parse($pem) ?: [])['serialNumberHex'] ?? ''));
    }

    // ------------------------------------------------------------------ de wachtrij

    /** @return list<array<string, mixed>> */
    public static function queue(): array
    {
        $q = json_decode((string) q("SELECT value FROM settings WHERE name = 'pki_revoke_q'")->fetchColumn(), true);
        return is_array($q) ? array_values(array_filter($q, 'is_array')) : [];
    }

    /** @param list<array<string, mixed>> $q */
    private static function saveQueue(array $q): void
    {
        save_setting('pki_revoke_q', $q ? (string) json_encode(array_slice($q, 0, self::MAX_Q), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '');
    }

    /**
     * Een certificaat in de wachtrij zetten (een tweede keer hetzelfde serienummer telt niet)
     * @param array<string, mixed> $extra pin (niet intrekken zolang hij bij de eigen certificaten hoort), host + wait_fp
     *        (pas als die agent dat certificaat gebruikt)
     */
    public static function add(string $serial, int $reason, string $what, int $until, int $notBefore, array $extra = []): void
    {
        $serial = self::serial($serial);
        if ($serial === '' || ($until > 0 && $until <= time()) || !in_array($reason, [4, 5], true)) {
            return;
        }
        $q = self::queue();
        foreach ($q as $i => $x) {
            if (($x['serial'] ?? '') === $serial) {
                if ($reason === 5 && (int) ($x['reason'] ?? 0) === 4) {
                    $q[$i]['reason'] = 5;   // server verwijderd: meteen, zonder op de agent te wachten
                    $q[$i]['nb'] = min((int) $x['nb'], $notBefore);
                    unset($q[$i]['wait_fp']);
                    self::saveQueue($q);
                }
                return;
            }
        }
        $q[] = ['serial' => $serial, 'reason' => $reason, 'what' => mb_substr($what, 0, 80), 'until' => $until, 'nb' => $notBefore, 'added' => time()]
            + array_intersect_key($extra, ['pin' => 1, 'host' => 1, 'wait_fp' => 1]);
        self::saveQueue($q);
    }

    /**
     * Certs::delete: een servercertificaat van RzPKI wordt hier verwijderd → over 24 uur intrekken
     * @param array<string, mixed> $row
     */
    public static function certDeleted(int $id, array $row): void
    {
        if ((string) ($row['created_by'] ?? '') !== 'RzPKI' || !str_starts_with((string) ($row['label'] ?? ''), 'RzPKI ')) {
            return;   // alleen wat RzSense zelf bij RzPKI aanvroeg
        }
        $sv = (array) (Pki::state()['server'] ?? []);
        $serial = (string) (((array) ($sv['serials'] ?? []))[(string) $id] ?? '');
        if ($serial === '' && ($f = Certs::files($id)) && ($pem = (string) @file_get_contents($f['cert'])) !== '') {
            $serial = self::serialOf($pem);   // van voor 1.425.0: uit het bestand
        }
        if ($serial === '') {
            return;
        }
        self::add($serial, 4, t('servercertificaat ({l})', ['l' => (string) $row['label']]), (int) strtotime((string) ($row['not_after'] ?? '')),
            time() + self::WAIT, ['pin' => (string) ($row['pin'] ?? '')]);
    }

    /**
     * Een agent kreeg een nieuw clientcertificaat: het vorige intrekken zodra hij het nieuwe gebruikt
     * @param array<string, mixed> $old het vorige 'issued'
     */
    public static function agentReplaced(int $hostId, array $old, string $newFp): void
    {
        if (empty($old['serial']) || ($old['fp'] ?? '') === $newFp) {
            return;
        }
        $name = (string) (q('SELECT name FROM hosts WHERE id = ?', [$hostId])->fetchColumn() ?: "#$hostId");
        self::add((string) $old['serial'], 4, t('clientcertificaat {h}', ['h' => $name]), (int) ($old['until'] ?? 0), time(), ['host' => $hostId, 'wait_fp' => $newFp]);
    }

    /** Een server wordt verwijderd: zijn clientcertificaten intrekken (vóór het verwijderen aanroepen) */
    public static function hostDeleted(int $hostId, string $name): void
    {
        $c = AgentData::get($hostId, 'pki_cert') ?? [];
        $list = array_filter((array) ($c['certs'] ?? []), 'is_array');
        if (is_array($c['issued'] ?? null)) {
            $list[] = $c['issued'];
        }
        foreach ($list as $x) {
            self::add((string) ($x['serial'] ?? ''), 5, t('clientcertificaat {h} (server verwijderd)', ['h' => $name]), (int) ($x['until'] ?? 0), time());
        }
    }

    /**
     * Mag dit certificaat nu weg? null = ja; anders hoe lang nog wachten (seconden)
     * @param array<string, mixed> $x
     */
    private static function blocked(array $x, int $now): ?int
    {
        if ((int) ($x['nb'] ?? 0) > $now) {
            return (int) $x['nb'] - $now;
        }
        $pin = (string) ($x['pin'] ?? '');
        if ($pin !== '' && (in_array($pin, AgentCrypto::ownPins(), true) || $pin === (string) setting('reserve_cert_pin', ''))) {
            return 3600;   // de agents of de Standby gebruiken het (weer of nog)
        }
        if (!empty($x['host']) && !empty($x['wait_fp'])) {
            $exists = q('SELECT 1 FROM hosts WHERE id = ?', [(int) $x['host']])->fetchColumn();
            if ($exists && (string) ((AgentData::get((int) $x['host'], 'pki') ?? [])['have'] ?? '') !== (string) $x['wait_fp']) {
                return 900;   // de agent gebruikt het nieuwe nog niet
            }
        }
        return null;
    }

    /**
     * Elke minuut (Pki::cron): één certificaat uit de wachtrij intrekken
     * @return string|null wat er gebeurde (voor het cronlog)
     */
    public static function cron(?int $now = null): ?string
    {
        $now ??= time();
        $q = self::queue();
        if (!$q) {
            return null;
        }
        // verlopen certificaten hoeven niet meer
        $keep = array_values(array_filter($q, static fn($x) => (int) ($x['until'] ?? 0) === 0 || (int) $x['until'] > $now));
        if (count($keep) !== count($q)) {
            self::saveQueue($q = $keep);
        }
        if (!$q || !self::on() || !Pki::on() || Reserve::role() === 'reserve' || (int) setting('pki_revoke_pause', '0') > $now) {
            return null;
        }
        foreach ($q as $i => $x) {
            if (self::blocked($x, $now) !== null) {
                continue;
            }
            $r = Pki::api('POST', '/api/v1/certs/' . $x['serial'] . '/revoke', ['reason' => (int) $x['reason']]);
            if ($r['error'] === '' || $r['code'] === 404) {
                array_splice($q, $i, 1);
                self::saveQueue($q);
                $st = $r['error'] !== '' ? 'skip' : ((string) ($r['data']['status'] ?? '') === 'expired' ? 'expired' : 'revoked');
                self::log(['serial' => $x['serial'], 'what' => $x['what'], 'reason' => (int) $x['reason'], 'st' => $st, 'at' => $now]);
                save_setting('pki_revoke_err', '');
                if ($st === 'revoked') {
                    self::crlSoon();
                }
                return "RzPKI: $st {$x['serial']} ({$x['what']})";
            }
            if ($r['code'] === 403 || $r['code'] === 401) {
                save_setting('pki_revoke_pause', (string) ($now + 3600));   // geen recht: de hele wachtrij wacht een uur
            } else {
                $q[$i]['nb'] = $now + 3600;
                $q[$i]['tries'] = (int) ($x['tries'] ?? 0) + 1;
                self::saveQueue($q);
            }
            save_setting('pki_revoke_err', mb_substr($r['error'], 0, 300));
            return 'RzPKI intrekken mislukt: ' . $r['error'];
        }
        return null;
    }

    /** @param array<string, mixed> $e */
    private static function log(array $e): void
    {
        $l = json_decode((string) setting('pki_revoke_log', ''), true);
        $l = is_array($l) ? $l : [];
        array_unshift($l, $e);
        save_setting('pki_revoke_log', (string) json_encode(array_slice($l, 0, self::MAX_LOG), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Voor de kaart RzPKI
     * @return array<string, mixed>
     */
    public static function overview(): array
    {
        $now = time();
        $l = json_decode((string) setting('pki_revoke_log', ''), true);
        return [
            'on' => self::on(),
            'queue' => array_map(static fn($x) => ['serial' => (string) $x['serial'], 'what' => (string) $x['what'], 'reason' => (int) $x['reason'],
                'wait' => self::blocked($x, $now) ?? 0, 'tries' => (int) ($x['tries'] ?? 0)], array_slice(self::queue(), 0, 30)),
            'count' => count(self::queue()),
            'log' => is_array($l) ? array_slice($l, 0, 10) : [],
            'err' => (string) setting('pki_revoke_err', ''),
            'pause' => max(0, (int) setting('pki_revoke_pause', '0') - $now),
            'crl' => self::crlInfo(),
        ];
    }

    // ------------------------------------------------------------------ de CRL voor mTLS

    /** @return array<string, mixed> */
    private static function crl(): array
    {
        $c = json_decode((string) q("SELECT value FROM settings WHERE name = 'pki_crl'")->fetchColumn(), true);
        return is_array($c) ? $c : [];
    }

    /** Na het intrekken: de CRL meteen opnieuw ophalen */
    public static function crlSoon(): void
    {
        $c = self::crl();
        if ($c) {
            $c['at'] = 0;
            save_setting('pki_crl', (string) json_encode($c, JSON_UNESCAPED_SLASHES));
        }
    }

    /** Is dit serienummer ingetrokken volgens de laatste goede CRL? (intrekken is blijvend: een oudere lijst is nooit te ruim) */
    public static function isRevoked(string $serial): bool
    {
        return $serial !== '' && in_array($serial, (array) (self::crl()['serials'] ?? []), true);
    }

    /** @return array<string, mixed>|null */
    public static function crlInfo(): ?array
    {
        $c = self::crl();
        if (!$c) {
            return null;
        }
        return ['at' => (int) ($c['ok_at'] ?? 0), 'next' => (int) ($c['next'] ?? 0), 'count' => count((array) ($c['serials'] ?? [])), 'err' => (string) ($c['err'] ?? ''),
            'used' => !empty($c['ok_at']) && (int) ($c['next'] ?? 0) > time()];
    }

    /**
     * Elke minuut (Pki::cron): bij mTLS elk half uur de CRL's ophalen
     * @return string|null
     */
    public static function crlCron(): ?string
    {
        if (!Pki::webWanted() || !Pki::on() || Reserve::role() === 'reserve') {
            return null;
        }
        $c = self::crl();
        if ((int) ($c['at'] ?? 0) > time() - self::CRL_EVERY) {
            return null;
        }
        $r = self::fetchCrl();
        $c['at'] = time();
        if (isset($r['error'])) {
            $c['err'] = (string) $r['error'];
        } else {
            $c = ['serials' => $r['serials'], 'next' => $r['next'], 'at' => time(), 'ok_at' => time(), 'err' => ''];
        }
        save_setting('pki_crl', (string) json_encode($c, JSON_UNESCAPED_SLASHES));
        return isset($r['error']) ? 'RzPKI CRL: ' . $r['error'] : null;
    }

    /**
     * De CRL van het tussencertificaat (de certificaten van RzPKI) en die van de root (het tussencertificaat zelf)
     * ophalen en controleren
     * @return array{serials: list<string>, next: int}|array{error: string}
     */
    public static function fetchCrl(): array
    {
        $fake = $GLOBALS['pki_crl_fake'] ?? null;   // tests
        $get = is_callable($fake) ? $fake : static fn(string $path): array => Pki::raw($path);
        $inter = trim((string) (Pki::state()['inter'] ?? ''));
        if ($inter === '') {
            return ['error' => t('Het tussencertificaat van RzPKI is nog niet bekend (Verbinding testen)')];
        }
        $serials = [];
        $next = PHP_INT_MAX;
        foreach (['/crl/ica.crl' => Pki::root() . "\n" . $inter, '/crl/root.crl' => Pki::root()] as $path => $ca) {
            $r = $get($path);
            if ($r['error'] !== '') {
                return ['error' => basename($path) . ': ' . $r['error']];
            }
            $chk = self::checkCrl((string) $r['body'], $ca);
            if (isset($chk['error'])) {
                return ['error' => basename($path) . ': ' . $chk['error']];
            }
            $serials = array_merge($serials, $chk['serials']);
            $next = min($next, $chk['next']);
        }
        return ['serials' => array_values(array_unique($serials)), 'next' => $next];
    }

    /**
     * Een CRL (DER of PEM) controleren met openssl: ondertekend door de CA, en hoe lang nog geldig
     * @return array{serials: list<string>, next: int}|array{error: string}
     */
    public static function checkCrl(string $body, string $ca): array
    {
        if ($body === '' || strlen($body) > 2_000_000) {
            return ['error' => t('lege of te grote CRL')];
        }
        $pem = str_contains($body, '-----BEGIN X509 CRL-----') ? $body
            : "-----BEGIN X509 CRL-----\n" . chunk_split(base64_encode($body), 64, "\n") . "-----END X509 CRL-----\n";
        $dir = sys_get_temp_dir();
        $fCrl = (string) tempnam($dir, 'rzcrl');
        $fCa = (string) tempnam($dir, 'rzca');
        try {
            file_put_contents($fCrl, $pem);
            file_put_contents($fCa, $ca);
            $p = @proc_open(['openssl', 'crl', '-in', $fCrl, '-CAfile', $fCa, '-noout', '-nextupdate', '-text'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($p)) {
                return ['error' => t('openssl niet gevonden')];
            }
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $rc = proc_close($p);
        } finally {
            @unlink($fCrl);
            @unlink($fCa);
        }
        if ($rc !== 0 || !str_contains($out . $err, 'verify OK')) {
            return ['error' => t('CRL niet ondertekend door RzPKI ({e})', ['e' => mb_substr(trim($err), 0, 120)])];
        }
        if (!preg_match('/nextUpdate=(.+)/', $out, $m) || ($next = strtotime(trim($m[1]))) === false) {
            return ['error' => t('CRL zonder einddatum')];
        }
        if ($next <= time()) {
            return ['error' => t('CRL is verlopen')];
        }
        // de ingetrokken serienummers (RzSense controleert ze zelf bij mTLS)
        preg_match_all('/Serial Number:\s*([0-9A-Fa-f:]+)/', $out, $mm);
        $serials = array_values(array_filter(array_map(static fn(string $x): string => self::serial(str_replace(':', '', $x)), $mm[1])));
        return ['serials' => $serials, 'next' => $next];
    }
}
