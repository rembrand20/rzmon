<?php
declare(strict_types=1);

/**
 * 1.388.0: Certificaten (SSL/TLS) op één plek: wat RzSense gebruikt, een eigen certificaat toevoegen (PEM of PFX),
 * koppelen aan de beheerpagina of aan de agents, verwijderen, en een waarschuwing voordat een eigen certificaat verloopt.
 *
 * Bouwt op wat er al is, niets dubbel:
 *  - de beheerpagina (je domein): dezelfde virtuele host als Let's Encrypt (LetsEncrypt::deployFiles: Apache-blok of het
 *    nginx-blok in de container, met test en terugzetten). Instelling cert_admin: '' (automatisch: Let's Encrypt als die
 *    er is), 'le', 'own' (geen domeincertificaat: alleen het eigen certificaat van RzSense) of 'up:<id>';
 *  - de agents: het eigen certificaat op poort 443 (OwnCert). Een eigen certificaat gaat er in twee stappen in, net als
 *    vernieuwen: eerst krijgen de agents de nieuwe vingerafdruk, dan wisselt RzSense (OwnCert::prepareFrom). Instelling
 *    cert_agents: 'own' of 'up:<id>'. Het eigen certificaat van RzSense is de nooddeur: verwijderen kan niet, vernieuwen wel.
 *
 * Opslag: certificaat en keten in <dir>/<id>/fullchain.pem, de sleutel in <dir>/<id>/key.pem (0600). Op een gewone
 * installatie is <dir> /etc/pki/rzsense/custom en zet de hulpdienst (als root, via cert.request) de bestanden daar neer:
 * de webpagina schrijft ze eerst in een eigen map in de hulpmap en de hulpdienst controleert alles opnieuw. In de
 * container staan ze in het datavolume. De sleutel komt nooit in de database en nooit terug in de browser.
 */
final class Certs
{
    private const MAX_INPUT = 200000;
    private const WARN = [30, 14, 7, 1];

    /** Waar de eigen certificaten staan */
    public static function dir(): string
    {
        return (string) config('certs_dir', rz_container() ? Installer::HELPER_DIR . '/certs' : '/etc/pki/rzsense/custom');
    }

    /** Waar de webpagina een nieuw certificaat neerzet voor de hulpdienst (gewone installatie) */
    private static function inbox(): string
    {
        return (string) config('certs_inbox', Installer::HELPER_DIR . '/certs-in');
    }

    /** Hoe het hier gaat: direct (container of schrijfbaar), helper (hulpdienst als root), of alleen in de terminal */
    public static function via(): string
    {
        if (rz_container() || config('certs_dir')) {
            return 'direct';
        }
        return OwnCert::via() === 'helper' ? 'helper' : 'cli';
    }

    // ------------------------------------------------------------------ lezen en controleren

    /**
     * Een geüpload certificaat lezen en controleren.
     * @param array<string, mixed> $in pem (certificaat en eventueel keten en sleutel), key, pfx (base64), pass
     * @return array{leaf: string, chain: list<string>, key: string, info: array<string, mixed>, warn: list<string>}
     */
    public static function parse(array $in): array
    {
        $pem = (string) ($in['pem'] ?? '');
        $keyIn = (string) ($in['key'] ?? '');
        $pfx = (string) ($in['pfx'] ?? '');
        $pass = (string) ($in['pass'] ?? '');
        if (strlen($pem) + strlen($keyIn) + strlen($pfx) > self::MAX_INPUT) {
            throw new InvalidArgumentException(t('Te groot: hooguit 200 kB'));
        }
        $certs = [];
        $key = null;
        if ($pfx !== '') {
            $bin = base64_decode($pfx, true);
            $p12 = [];
            if ($bin === false || !openssl_pkcs12_read($bin, $p12, $pass)) {
                throw new InvalidArgumentException(t('Het PFX-bestand kan niet gelezen worden (verkeerd wachtwoord?)'));
            }
            $certs[] = (string) $p12['cert'];
            foreach ((array) ($p12['extracerts'] ?? []) as $x) {
                $certs[] = (string) $x;
            }
            $key = openssl_pkey_get_private((string) $p12['pkey']);
        } else {
            preg_match_all('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', $pem . "\n" . $keyIn, $m);
            $certs = $m[0];
            if (preg_match('/-----BEGIN (?:RSA |EC |ENCRYPTED )?PRIVATE KEY-----[A-Za-z0-9+\/=\s:,-]+-----END (?:RSA |EC |ENCRYPTED )?PRIVATE KEY-----/', $keyIn . "\n" . $pem, $k)) {
                $key = openssl_pkey_get_private($k[0], $pass !== '' ? $pass : null);
                if ($key === false) {
                    throw new InvalidArgumentException(t('De sleutel kan niet gelezen worden (versleuteld? vul dan het wachtwoord in)'));
                }
            }
        }
        if (!$certs) {
            throw new InvalidArgumentException(t('Geen certificaat gevonden (PEM: -----BEGIN CERTIFICATE-----)'));
        }
        if (!$key) {
            throw new InvalidArgumentException(t('Geen sleutel gevonden: de privésleutel hoort erbij (PEM: begint met BEGIN PRIVATE KEY)'));
        }
        // Het certificaat dat bij de sleutel hoort; de rest is de keten
        $leaf = null;
        $chain = [];
        foreach ($certs as $c) {
            $x = openssl_x509_read($c);
            if ($x === false) {
                throw new InvalidArgumentException(t('Een certificaat kan niet gelezen worden'));
            }
            openssl_x509_export($x, $out);
            if ($leaf === null && openssl_x509_check_private_key($x, $key)) {
                $leaf = $out;
            } else {
                $chain[] = $out;
            }
        }
        if ($leaf === null) {
            throw new InvalidArgumentException(t('De sleutel hoort niet bij het certificaat'));
        }
        $info = self::info($leaf);
        if ($info['ca']) {
            throw new InvalidArgumentException(t('Dit is een CA-certificaat, geen certificaat voor een server'));
        }
        if ($info['to'] <= time()) {
            throw new InvalidArgumentException(t('Dit certificaat is verlopen (op {d})', ['d' => date('d-m-Y', $info['to'])]));
        }
        $det = openssl_pkey_get_details($key) ?: [];
        if (($det['type'] ?? -1) === OPENSSL_KEYTYPE_RSA && (int) ($det['bits'] ?? 0) < 2048) {
            throw new InvalidArgumentException(t('De RSA-sleutel is te kort ({n} bits; minstens 2048)', ['n' => (int) ($det['bits'] ?? 0)]));
        }
        openssl_pkey_export($key, $keyPem);   // zonder wachtwoord: de webserver moet hem kunnen lezen
        $warn = [];
        if ($info['from'] > time() + 3600) {
            $warn[] = t('Pas geldig vanaf {d}', ['d' => date('d-m-Y H:i', $info['from'])]);
        }
        if (!$info['self'] && !$chain) {
            $warn[] = t('Er zit geen tussencertificaat (keten) bij: sommige browsers en agents vertrouwen het dan niet');
        }
        if (!$info['names']) {
            $warn[] = t('Er staan geen namen in het certificaat (subjectAltName)');
        }
        return ['leaf' => $leaf, 'chain' => $chain, 'key' => (string) $keyPem, 'info' => $info, 'warn' => $warn];
    }

    /**
     * Wat er in een certificaat staat
     * @return array{subject: string, issuer: string, names: list<string>, from: int, to: int, sha256: string, pin: string, self: bool, ca: bool}
     */
    public static function info(string $pem): array
    {
        $x = openssl_x509_parse($pem) ?: [];
        $names = [];
        foreach (explode(',', (string) ($x['extensions']['subjectAltName'] ?? '')) as $s) {
            $s = trim($s);
            if (preg_match('/^(DNS|IP Address):(.+)$/i', $s, $m)) {
                $names[] = strtolower(trim($m[2]));
            }
        }
        $cn = (string) ($x['subject']['CN'] ?? '');
        if (!$names && $cn !== '') {
            $names[] = strtolower($cn);
        }
        $issuer = (string) ($x['issuer']['O'] ?? $x['issuer']['CN'] ?? '');
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $pem));
        return ['subject' => $cn, 'issuer' => $issuer, 'names' => array_values(array_unique($names)), 'from' => (int) ($x['validFrom_time_t'] ?? 0),
            'to' => (int) ($x['validTo_time_t'] ?? 0), 'sha256' => hash('sha256', (string) $der), 'pin' => (string) OwnCert::spkiPin($pem),
            'self' => ($x['subject'] ?? null) == ($x['issuer'] ?? null), 'ca' => str_contains(strtoupper((string) ($x['extensions']['basicConstraints'] ?? '')), 'CA:TRUE')];
    }

    /**
     * Past een naam (domein) op het certificaat, ook met een wildcard?
     * @param list<string> $names
     */
    public static function covers(array $names, string $host): bool
    {
        $host = strtolower(trim($host, '.'));
        foreach ($names as $n) {
            if ($n === $host || (str_starts_with($n, '*.') && substr_count($host, '.') === substr_count($n, '.') && str_ends_with($host, substr($n, 1)))) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ toevoegen en verwijderen

    /**
     * Een eigen certificaat toevoegen
     * @param array<string, mixed> $in
     * @return array<string, mixed> ok, id, warn, pending (de hulpdienst zet het neer)
     */
    public static function upload(array $in, string $by): array
    {
        $p = self::parse($in);
        $label = mb_substr(trim((string) ($in['label'] ?? '')), 0, 100) ?: ($p['info']['subject'] ?: ($p['info']['names'][0] ?? t('Eigen certificaat')));
        $via = self::via();
        if ($via === 'cli') {
            throw new InvalidArgumentException(t('Hiervoor is de hulpdienst nodig (als root). Installeer die met: sudo bash {dir}/install/install-helper.sh', ['dir' => realpath(SM_ROOT) ?: SM_ROOT]));
        }
        $i = $p['info'];
        q('INSERT INTO certs (label, subject, names, issuer, not_before, not_after, sha256, pin, self_signed, state, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $label, mb_substr($i['subject'], 0, 255), json_encode($i['names'], JSON_UNESCAPED_SLASHES), mb_substr($i['issuer'], 0, 255),
            date('Y-m-d H:i:s', $i['from']), date('Y-m-d H:i:s', $i['to']), $i['sha256'], $i['pin'], $i['self'] ? 1 : 0, $via === 'direct' ? 'ready' : 'staged', now(), mb_substr($by, 0, 64)]);
        $id = (int) db()->lastInsertId();
        $full = $p['leaf'] . implode('', $p['chain']);
        if ($via === 'direct') {
            $err = self::writeFiles(self::dir() . "/$id", $full, $p['key']);
            if ($err !== null) {
                q('DELETE FROM certs WHERE id = ?', [$id]);
                throw new InvalidArgumentException($err);
            }
        } else {
            $err = self::writeFiles(self::inbox() . "/$id", $full, $p['key']);
            if ($err !== null || !self::ask('cert_install', $by, ['id' => $id])) {
                q('DELETE FROM certs WHERE id = ?', [$id]);
                self::rmFiles(self::inbox() . "/$id");
                throw new InvalidArgumentException($err ?? t('Kan geen verzoek neerzetten in {dir}', ['dir' => Installer::HELPER_DIR]));
            }
        }
        AgentCommands::audit($by, 'Eigen certificaat toegevoegd', $label . ' (' . implode(', ', array_slice($i['names'], 0, 5)) . ')');
        return ['ok' => true, 'id' => $id, 'warn' => $p['warn'], 'pending' => $via === 'helper'];
    }

    /** Bestanden schrijven: de sleutel alleen voor de eigenaar. @return string|null fout */
    private static function writeFiles(string $dir, string $full, string $key): ?string
    {
        $old = umask(077);
        try {
            if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
                return t('Kan {f} niet maken', ['f' => $dir]);
            }
            if (@file_put_contents("$dir/key.pem", $key) === false || @file_put_contents("$dir/fullchain.pem", $full) === false) {
                return t('Kan {f} niet schrijven', ['f' => $dir]);
            }
            @chmod("$dir/key.pem", 0600);
            @chmod("$dir/fullchain.pem", 0644);
            @chmod($dir, 0755);   // de map: de webserver moet het certificaat kunnen lezen (de sleutel blijft 0600)
            return null;
        } finally {
            umask($old);
        }
    }

    private static function rmFiles(string $dir): void
    {
        foreach (['key.pem', 'fullchain.pem'] as $f) {
            @unlink("$dir/$f");
        }
        @rmdir($dir);
    }

    /**
     * De bestanden van een eigen certificaat
     * @return array{cert: string, key: string}|null
     */
    public static function files(int $id): ?array
    {
        $d = self::dir() . "/$id";
        return is_file("$d/fullchain.pem") ? ['cert' => "$d/fullchain.pem", 'key' => "$d/key.pem"] : null;
    }

    /** @return array<string, mixed>|null */
    public static function row(int $id): ?array
    {
        $r = q('SELECT * FROM certs WHERE id = ?', [$id])->fetch();
        return $r ?: null;
    }

    /**
     * Waar is dit certificaat aan gekoppeld?
     * @return list<string> admin, agents
     */
    public static function usedBy(int $id): array
    {
        $out = [];
        if (setting('cert_admin', '') === "up:$id") {
            $out[] = 'admin';
        }
        if (setting('cert_agents', 'own') === "up:$id" || (int) (OwnCert::next()['custom'] ?? 0) === $id) {
            $out[] = 'agents';
        }
        return $out;
    }

    /**
     * Verwijderen: alleen als het nergens aan gekoppeld is
     * @return array<string, mixed>
     */
    public static function delete(int $id, string $by): array
    {
        $r = self::row($id);
        if (!$r) {
            return ['ok' => false, 'error' => t('Dit certificaat bestaat niet (meer)')];
        }
        if (self::usedBy($id)) {
            return ['ok' => false, 'error' => t('Dit certificaat is nog gekoppeld. Kies eerst een ander certificaat bij Koppelingen.')];
        }
        PkiRevoke::certDeleted($id, $r);   // 1.425.0: van RzPKI? Dan over 24 uur ook daar intrekken (als dat aan staat)
        if (self::via() === 'helper') {
            if (!self::ask('cert_delete', $by, ['id' => $id])) {
                return ['ok' => false, 'error' => t('Kan geen verzoek neerzetten in {dir}', ['dir' => Installer::HELPER_DIR])];
            }
            q("UPDATE certs SET state = 'deleting' WHERE id = ?", [$id]);
            return ['ok' => true, 'pending' => true];
        }
        self::rmFiles(self::dir() . "/$id");
        q('DELETE FROM certs WHERE id = ?', [$id]);
        AgentCommands::audit($by, 'Eigen certificaat verwijderd', (string) $r['label']);
        return ['ok' => true];
    }

    /**
     * 1.424.0: certificaten die nergens aan gekoppeld zijn. Niet: wat de hulpdienst nog neerzet of verwijdert, en het
     * servercertificaat van RzPKI dat nog gekoppeld moet worden.
     * @return list<array{id: int, label: string}>
     */
    public static function unused(): array
    {
        $keep = (int) (((array) (Pki::state()['server'] ?? []))['cert'] ?? 0);
        $out = [];
        foreach (q('SELECT id, label, state FROM certs ORDER BY id')->fetchAll() as $r) {
            $id = (int) $r['id'];
            if ($id !== $keep && !in_array((string) $r['state'], ['staged', 'deleting'], true) && !self::usedBy($id)) {
                $out[] = ['id' => $id, 'label' => (string) $r['label']];
            }
        }
        return $out;
    }

    /** Is de hulpdienst nog bezig met een verzoek? (hij doet er één tegelijk) */
    public static function helperBusy(): bool
    {
        return self::via() === 'helper' && is_file(Installer::HELPER_DIR . '/cert.request');
    }

    /**
     * 1.424.0: alle ongebruikte certificaten opruimen. Zonder hulpdienst meteen; met hulpdienst één voor één (cleanupStep,
     * elke minuut), omdat de hulpdienst één verzoek tegelijk doet.
     * @return array{ok: bool, n: int, pending: bool}
     */
    public static function cleanup(string $by): array
    {
        $ids = array_column(self::unused(), 'id');
        AgentCommands::audit($by, 'Ongebruikte certificaten opruimen', count($ids) . ' certificaten');
        if (self::via() === 'helper') {
            save_setting('certs_cleanup', (string) json_encode(['ids' => $ids, 'by' => $by]));
            self::cleanupStep();
            return ['ok' => true, 'n' => count($ids), 'pending' => $ids !== []];
        }
        $n = 0;
        foreach ($ids as $id) {
            $n += !empty(self::delete((int) $id, $by)['ok']) ? 1 : 0;
        }
        return ['ok' => true, 'n' => $n, 'pending' => false];
    }

    /** Elke minuut: het volgende certificaat van de opruimlijst (alleen als het nog steeds ongebruikt is) */
    public static function cleanupStep(): ?string
    {
        $c = json_decode((string) setting('certs_cleanup', ''), true);
        if (!is_array($c) || empty($c['ids']) || self::helperBusy()) {
            return null;
        }
        $ids = array_values(array_map('intval', (array) $c['ids']));
        $id = array_shift($ids);
        save_setting('certs_cleanup', $ids ? (string) json_encode(['ids' => $ids, 'by' => $c['by'] ?? '']) : '');
        if (!in_array($id, array_column(self::unused(), 'id'), true)) {
            return null;   // intussen gekoppeld of al weg
        }
        $r = self::delete($id, (string) ($c['by'] ?? 'RzSense'));
        return !empty($r['ok']) ? "Certificaten: ongebruikt certificaat #$id opgeruimd" . ($ids ? ' (nog ' . count($ids) . ')' : '') : null;
    }

    // ------------------------------------------------------------------ koppelen

    /** De domeinnaam van de beheerpagina: die van Let's Encrypt, anders het beheeradres */
    public static function adminDomain(): string
    {
        $le = (string) (LetsEncrypt::state()['domain'] ?? '');
        if ($le !== '') {
            return $le;
        }
        if (Https::foreignAdmin()) {
            return '';   // 1.389.2: reserve met het beheeradres van de hoofdserver
        }
        $h = strtolower((string) parse_url((string) setting('admin_url', ''), PHP_URL_HOST));
        return LetsEncrypt::validDomain($h) ? $h : '';
    }

    /**
     * Koppelen: de beheerpagina of de agents aan een certificaat
     * @return array<string, mixed>
     */
    public static function bind(string $what, string $to, string $by): array
    {
        if ($what === 'admin') {
            if (!in_array($to, ['', 'le', 'own'], true) && !preg_match('/^up:\d+$/', $to)) {
                return ['ok' => false, 'error' => t('Onbekende keuze')];
            }
            if ($to === 'le' && empty(LetsEncrypt::state()['active'])) {
                return ['ok' => false, 'error' => t('Er is nog geen Let\'s Encrypt-certificaat')];
            }
            if (str_starts_with($to, 'up:')) {
                $r = self::row((int) substr($to, 3));
                $dom = self::adminDomain();
                if (!$r || $r['state'] !== 'ready') {
                    return ['ok' => false, 'error' => t('Dit certificaat is (nog) niet klaar')];
                }
                if ($dom === '') {
                    return ['ok' => false, 'error' => t('Vul eerst het beheeradres in (Toegang tot RzSense → Beheer van buiten): daar hoort de domeinnaam bij')];
                }
                if (!self::covers((array) json_decode((string) $r['names'], true), $dom)) {
                    return ['ok' => false, 'error' => t('Dit certificaat is niet voor {d}', ['d' => $dom])];
                }
            }
        } elseif ($what === 'agents') {
            if ($to !== 'own' && !preg_match('/^up:\d+$/', $to)) {
                return ['ok' => false, 'error' => t('Onbekende keuze')];
            }
            if (str_starts_with($to, 'up:') && (($r = self::row((int) substr($to, 3))) === null || $r['state'] !== 'ready')) {
                return ['ok' => false, 'error' => t('Dit certificaat is (nog) niet klaar')];
            }
        } else {
            return ['ok' => false, 'error' => t('Onbekende koppeling')];
        }
        $prev = setting($what === 'admin' ? 'cert_admin' : 'cert_agents', $what === 'admin' ? '' : 'own');
        save_setting($what === 'admin' ? 'cert_admin' : 'cert_agents', $to);
        AgentCommands::audit($by, 'Certificaat koppelen', ($what === 'admin' ? 'beheerpagina' : 'agents') . ": $prev → $to");
        if (self::via() === 'helper') {
            return self::ask($what === 'admin' ? 'cert_admin' : 'cert_agents', $by, ['prev' => $prev]) ? ['ok' => true, 'pending' => true]
                : ['ok' => false, 'error' => t('Kan geen verzoek neerzetten in {dir}', ['dir' => Installer::HELPER_DIR])];
        }
        if (self::via() === 'cli') {
            return ['ok' => true, 'cli' => OwnCert::cliCommand() . ' --apply-certs'];
        }
        $r = $what === 'admin' ? self::applyAdmin($by) : self::applyAgents($by);
        if (empty($r['ok'])) {
            save_setting($what === 'admin' ? 'cert_admin' : 'cert_agents', $prev);   // mislukt: de vorige keuze blijft
        }
        return $r;
    }

    /**
     * Voor LetsEncrypt::deploy: welk certificaat de virtuele host van de beheerpagina krijgt.
     * @return array{cert: string, key: string, domain: string}|false|null null = Let's Encrypt (zoals altijd), false = geen
     */
    public static function adminOverride(): array|false|null
    {
        $to = (string) setting('cert_admin', '');
        if ($to === 'own') {
            return false;
        }
        if (str_starts_with($to, 'up:') && ($f = self::files((int) substr($to, 3))) !== null && ($d = self::adminDomain()) !== '') {
            return $f + ['domain' => $d];
        }
        return null;
    }

    /**
     * De keuze voor de beheerpagina toepassen (als root, of in de container)
     * @return array<string, mixed>
     */
    public static function applyAdmin(string $by): array
    {
        $o = self::adminOverride();
        $r = match (true) {
            $o === false => LetsEncrypt::undeploy(),
            is_array($o) => LetsEncrypt::deployFiles($o['domain'], $o['cert'], $o['key'], true),
            !empty(LetsEncrypt::state()['active']) => LetsEncrypt::deploy((string) LetsEncrypt::state()['domain'], true),
            default => LetsEncrypt::undeploy(),
        };
        self::done('admin', $r, $by);
        return $r;
    }

    /**
     * De keuze voor de agents toepassen: in twee stappen (eerst de vingerafdruk naar de agents), zoals vernieuwen
     * @return array<string, mixed>
     */
    public static function applyAgents(string $by): array
    {
        $to = (string) setting('cert_agents', 'own');
        $cur = OwnCert::current();
        if (str_starts_with($to, 'up:')) {
            $id = (int) substr($to, 3);
            $f = self::files($id);
            if ($f === null) {
                $r = ['ok' => false, 'error' => t('De bestanden van dit certificaat zijn niet te vinden')];
            } elseif (!empty($cur['pem']) && OwnCert::spkiPin((string) $cur['pem']) === (string) (self::row($id)['pin'] ?? '-')) {
                $r = ['ok' => true, 'same' => true];   // al in gebruik
            } else {
                $r = OwnCert::prepareFrom((string) file_get_contents($f['cert']), (string) file_get_contents($f['key']), $id, $by);
            }
        } elseif (is_file((string) (OwnCert::paths()['cert'] ?? '') . '.custom')) {
            $r = OwnCert::pinnedAgents() ? OwnCert::prepare($by) : OwnCert::renew($by);   // terug naar een eigen certificaat van RzSense
        } else {
            $r = ['ok' => true, 'same' => true];
        }
        if (($r['ok'] ?? false) && !empty($r['prepared']) && !OwnCert::pinnedAgents()) {
            $r = OwnCert::activate($by);   // geen agents met een vastgezet certificaat: meteen wisselen
        }
        self::done('agents', $r, $by);
        return $r;
    }

    /** @param array<string, mixed> $r */
    private static function done(string $what, array $r, string $by): void
    {
        save_setting('certs_last', (string) json_encode(['what' => $what, 'ok' => (bool) ($r['ok'] ?? false), 'error' => (string) ($r['error'] ?? ''),
            'prepared' => !empty($r['prepared']), 'at' => time(), 'by' => $by], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Een verzoek aan de hulpdienst (via cert.request, dezelfde dienst als vernieuwen)
     * @param array<string, mixed> $extra
     */
    private static function ask(string $action, string $by, array $extra): bool
    {
        $h = Installer::HELPER_DIR;
        save_setting('certs_last', (string) json_encode(['what' => $action, 'pending' => true, 'at' => time(), 'by' => $by]));
        $tmp = "$h/cert.request.tmp";
        return @file_put_contents($tmp, (string) json_encode(['nonce' => bin2hex(random_bytes(16)), 'by' => $by, 'action' => $action] + $extra)) !== false
            && @rename($tmp, "$h/cert.request");
    }

    // ------------------------------------------------------------------ de hulpdienst (als root)

    /**
     * Het verzoek van de hulpdienst uitvoeren (install.php --renew-cert --helper, acties cert_*)
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    public static function helper(string $action, array $d, string $by): array
    {
        return match ($action) {
            'cert_install' => self::helperInstall((int) ($d['id'] ?? 0), $by),
            'cert_delete' => self::helperDelete((int) ($d['id'] ?? 0), $by),
            'cert_admin', 'cert_agents' => self::helperApply($action, (string) ($d['prev'] ?? ''), $by),
            default => ['ok' => false, 'error' => t('Onbekende opdracht')],
        };
    }

    /**
     * Een koppeling toepassen (als root); mislukt het, dan de vorige keuze terug
     * @return array<string, mixed>
     */
    private static function helperApply(string $action, string $prev, string $by): array
    {
        $r = $action === 'cert_admin' ? self::applyAdmin($by) : self::applyAgents($by);
        $valid = $action === 'cert_admin' ? in_array($prev, ['', 'le', 'own'], true) || preg_match('/^up:\d+$/', $prev) : $prev === 'own' || preg_match('/^up:\d+$/', $prev);
        if (empty($r['ok']) && $valid) {
            save_setting($action, $prev);
        }
        return $r;
    }

    /**
     * Het neergezette certificaat opnieuw controleren en naar de vaste plek zetten (alleen root kan daar schrijven)
     * @return array<string, mixed>
     */
    public static function helperInstall(int $id, string $by): array
    {
        $r = self::row($id);
        $in = self::inbox() . "/$id";
        $res = ['ok' => false, 'error' => t('Dit certificaat bestaat niet (meer)')];
        if ($r && $r['state'] === 'staged' && is_file("$in/fullchain.pem") && !is_link("$in/fullchain.pem") && !is_link("$in/key.pem")) {
            try {
                $p = self::parse(['pem' => (string) file_get_contents("$in/fullchain.pem"), 'key' => (string) file_get_contents("$in/key.pem")]);
                if ($p['info']['sha256'] !== $r['sha256']) {
                    throw new InvalidArgumentException(t('Het certificaat is onderweg veranderd'));
                }
                $err = self::writeFiles(self::dir() . "/$id", $p['leaf'] . implode('', $p['chain']), $p['key']);
                if ($err !== null) {
                    throw new InvalidArgumentException($err);
                }
                q("UPDATE certs SET state = 'ready', error = NULL WHERE id = ?", [$id]);
                $res = ['ok' => true];
            } catch (Throwable $e) {
                q("UPDATE certs SET state = 'error', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 255), $id]);
                $res = ['ok' => false, 'error' => $e->getMessage()];
            }
        }
        self::rmFiles($in);
        self::done('install', $res, $by);
        return $res;
    }

    /** @return array<string, mixed> */
    public static function helperDelete(int $id, string $by): array
    {
        $r = self::row($id);
        if (!$r || self::usedBy($id)) {
            $res = ['ok' => false, 'error' => t('Dit certificaat is nog gekoppeld')];
            if ($r) {
                q("UPDATE certs SET state = 'ready' WHERE id = ? AND state = 'deleting'", [$id]);
            }
        } else {
            self::rmFiles(self::dir() . "/$id");
            q('DELETE FROM certs WHERE id = ?', [$id]);
            AgentCommands::audit($by, 'Eigen certificaat verwijderd', (string) $r['label']);
            $res = ['ok' => true];
        }
        self::done('delete', $res, $by);
        return $res;
    }

    // ------------------------------------------------------------------ overzicht en waarschuwingen

    /** @return array<string, mixed> */
    public static function overview(): array
    {
        $own = OwnCert::current();
        $ownCustom = is_file((string) (OwnCert::paths()['cert'] ?? '-') . '.custom');
        $le = LetsEncrypt::state();
        $leInfo = !empty($le['active']) && !empty($le['domain']) && is_readable(LetsEncrypt::certFiles((string) $le['domain'])['cert'])
            ? self::info((string) file_get_contents(LetsEncrypt::certFiles((string) $le['domain'])['cert'])) : null;
        $ups = [];
        foreach (q('SELECT * FROM certs ORDER BY created_at DESC')->fetchAll() as $r) {
            $ups[] = ['id' => (int) $r['id'], 'label' => (string) $r['label'], 'names' => (array) json_decode((string) $r['names'], true), 'issuer' => (string) $r['issuer'],
                'to' => (string) $r['not_after'], 'from' => (string) $r['not_before'], 'sha256' => (string) $r['sha256'], 'self' => (bool) $r['self_signed'],
                'state' => (string) $r['state'], 'error' => (string) ($r['error'] ?? ''), 'used' => self::usedBy((int) $r['id']), 'by' => (string) $r['created_by']];
        }
        return [
            'own' => ['names' => $own['names'] ?? [], 'to' => isset($own['to']) ? date('Y-m-d H:i:s', (int) $own['to']) : null, 'fp' => (string) ($own['fp'] ?? ''),
                'custom' => $ownCustom, 'next' => OwnCert::next(), 'pinned' => count(OwnCert::pinnedAgents())],
            'le' => $le && !empty($le['active']) ? ['domain' => (string) $le['domain'], 'to' => $leInfo ? date('Y-m-d H:i:s', $leInfo['to']) : null,
                'issuer' => $leInfo['issuer'] ?? "Let's Encrypt"] : null,
            'uploads' => $ups, 'admin' => (string) setting('cert_admin', ''), 'agents' => (string) setting('cert_agents', 'own'),
            'admin_domain' => self::adminDomain(), 'via' => self::via(), 'last' => json_decode((string) setting('certs_last', ''), true) ?: null,
            'reserve' => Reserve::role() !== '' ? ReserveCert::primaryInfo() : null,
            'pq' => Https::pq(),   // 1.391.0: post-quantum sleuteluitwisseling
            'cleanup' => count((array) ((json_decode((string) setting('certs_cleanup', ''), true) ?: [])['ids'] ?? [])),   // 1.424.0: nog op te ruimen
            'pki' => self::pkiInfo(),
            'more' => self::usage(),   // 1.427.0
        ];
    }

    /**
     * 1.427.0: wie welk certificaat echt gebruikt: per agent de route (via het IP-adres = poort 443, via je proxy = een
     * publiek certificaat, http, relay), de Standby, de root van RzPKI en de clientcertificaten (mTLS)
     * @return array<string, mixed>
     */
    public static function usage(): array
    {
        $routes = [];
        foreach (q("SELECT name, agent_url, relay_on FROM hosts WHERE mode = 'agent' AND enabled = 1 ORDER BY name")->fetchAll() as $h) {
            $via = (int) ($h['relay_on'] ?? 0) === 1 ? 'relay' : Pki::via((string) ($h['agent_url'] ?? ''));
            $routes[] = ['name' => (string) $h['name'], 'via' => in_array($via, ['own', 'ca', 'http', 'relay'], true) ? $via : 'other'];
        }
        $role = Reserve::role();
        $standby = $role === 'primary' ? ['role' => 'primary', 'share' => !empty(ReserveCert::primaryInfo()['share'])]
            : ($role === 'reserve' ? ['role' => 'reserve', 'share' => ReserveCert::shared()] : null);
        $pki = Pki::on() ? Pki::overview() : null;
        $mtls = null;
        if ($pki && ($pki['mtls'] ?? 'off') !== 'off') {
            $with = array_values(array_filter((array) $pki['agents'], static fn($a) => !empty($a['cert']['installed'])));
            $mtls = ['mode' => (string) $pki['mtls'], 'total' => count((array) $pki['agents']), 'with' => count($with),
                'ok' => count(array_filter((array) $pki['agents'], static fn($a) => ($a['mtls'] ?? '') === 'ok')),
                'first' => $with ? min(array_map(static fn($a) => (int) $a['cert']['until'], $with)) : 0];
        }
        return ['routes' => $routes, 'standby' => $standby, 'root' => $pki['root'] ?? null, 'agent_ca' => $pki ? !empty($pki['agent_ca']) : false, 'mtls' => $mtls];
    }

    /**
     * 1.426.0: staat het certificaat van RzPKI op poort 443 (agents en nooddeur)? Dan id, label, tot wanneer, wanneer RzSense
     * het zelf vernieuwt en vanaf wanneer hij terugvalt op het zelfgemaakte certificaat; anders null
     * @return array<string, mixed>|null
     */
    public static function pkiInfo(): ?array
    {
        $row = Pki::agentsRow();
        if (!$row) {
            return null;
        }
        $from = (int) strtotime((string) $row['not_before']);
        $to = (int) strtotime((string) $row['not_after']);
        $sv = (array) (Pki::state()['server'] ?? []);
        return ['id' => (int) $row['id'], 'label' => (string) $row['label'], 'to' => (string) $row['not_after'], 'issuer' => (string) $row['issuer'],
            'renew_at' => $from + (int) (($to - $from) * Pki::RENEW), 'fallback_at' => $to - Pki::FALLBACK_DAYS * 86400,
            'auto' => setting('pki_server', '0') === '1', 'req' => !empty($sv['req']), 'err' => (string) ($sv['err'] ?? '')];
    }

    /** Elke dag: een waarschuwing voordat een eigen certificaat verloopt (30, 14, 7 en 1 dag ervoor; één keer per stap) */
    public static function cron(): ?string
    {
        if (setting('certs_warn_day', '') === date('Y-m-d')) {
            return null;
        }
        save_setting('certs_warn_day', date('Y-m-d'));
        $n = 0;
        foreach (q("SELECT * FROM certs WHERE state = 'ready'")->fetchAll() as $r) {
            $days = (int) floor((strtotime((string) $r['not_after']) - time()) / 86400);
            $step = null;
            foreach (self::WARN as $w) {
                if ($days <= $w) {
                    $step = $w;
                }
            }
            if ($step === null || ((int) $r['warned'] !== 0 && (int) $r['warned'] <= $step)) {
                continue;
            }
            q('UPDATE certs SET warned = ? WHERE id = ?', [$step, $r['id']]);
            $used = self::usedBy((int) $r['id']);
            $title = '🔐 ' . t('Eigen certificaat verloopt: {l}', ['l' => $r['label']]);
            $msg = $days < 0 ? t('{l} is verlopen.', ['l' => $r['label']]) : t('{l} verloopt over {n} dagen ({d}).', ['l' => $r['label'], 'n' => $days, 'd' => date('d-m-Y', (int) strtotime((string) $r['not_after']))]);
            $pkiRow = (string) $r['created_by'] === 'RzPKI' && str_starts_with((string) $r['label'], 'RzPKI ');
            $msg .= ' ' . ($used && $pkiRow ? t('RzSense vraagt zelf een nieuw aan bij RzPKI. Lukt dat niet, dan gaat RzSense {n} dagen voor het einde terug naar zijn zelfgemaakte certificaat, zodat de agents verbonden blijven. Kijk bij Instellingen → Toegang tot RzSense → RzPKI waarom vernieuwen niet lukt.', ['n' => Pki::FALLBACK_DAYS])
                : ($used ? t('Het is in gebruik ({u}). Voeg een nieuw certificaat toe en koppel dat bij Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS).', ['u' => implode(', ', $used)])
                : t('Het is nergens aan gekoppeld; je kunt het verwijderen.')));
            if ($used) {
                Monitor::notifySystem($title, $msg, STATUS_WARN, 'system');
            } else {
                Monitor::sysInfo('cert', null, null, $title, static fn() => $msg);
            }
            $n++;
        }
        return $n ? "Certificaten: $n waarschuwing(en)" : null;
    }
}
