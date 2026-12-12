<?php
// Gebruik: php install/install.php <gebruikersnaam>
//         php install/install.php --upgrade   (alleen database bijwerken)
//         php install/install.php --reset-2fa <gebruikersnaam>   (telefoon kwijt: 2FA uitzetten)
//         php install/install.php --reset-password <gebruikersnaam>   (wachtwoord kwijt en geen mail)
//         sudo php install/install.php --rotate-db-password     (nieuw databasewachtwoord, overal opgeslagen)
//         sudo php install/install.php --backup [--zonder-historie] [--snel]   (back-up maken; --snel = bij een update, zonder geschiedenis en logs)
//         sudo php install/install.php --list-backups
//         sudo php install/install.php --unblock-all   (alle blokkades opheffen, bv. als je jezelf buitensloot)
//         sudo php install/install.php --unlock <gebruikersnaam>   (account deblokkeren na te veel mislukte logins)
//         sudo php install/install.php --reserve-login <gebruikersnaam> [--off]   (noodgeval, op een reserve: dit account
//              hier laten inloggen, ook zonder het vinkje op de hoofdserver; blijft staan bij een kopie)
//         sudo php install/install.php --https-off   (beheer weer via http: "alleen https" en "inloggen via http weigeren" uit)
//         sudo php install/install.php --renew-cert   (eigen certificaat van RzSense op poort 443 vernieuwen, 2 jaar geldig;
//                                                      met vastgezette agents eerst klaarzetten, --activate wisselt, --now meteen)
//         sudo php install/install.php --acme test|issue <domein> [e-mail]   (Let's Encrypt: proefaanvraag, of aanvragen en koppelen)
//         sudo php install/install.php --acme renew [--force] | remove | deploy | status   (vernieuwen, loskoppelen, opnieuw koppelen)
//         (Let's Encrypt via DNS: de methode en de naam van de DNS-server komen uit de instellingen; --acme-hook is voor certbot)
//         sudo php install/install.php --restore <zip> [--with-config] [--met-toegang] [--password=…]
//              (database terugzetten; met --with-config, of op een nieuwe server zonder config.php,
//               ook config.php plus de databasegebruiker)
// Tip: alles kan ook via de browser op /setup.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Alleen via CLI\n");
}
require __DIR__ . '/../src/bootstrap.php';

/** Wachtwoord vragen zonder het te tonen. */
function ask_hidden(string $prompt): string
{
    echo $prompt;
    system('stty -echo 2>/dev/null');
    $v = trim((string) fgets(STDIN));
    system('stty echo 2>/dev/null');
    echo "\n";
    return $v;
}

if (($argv[1] ?? '') === '--restore') {
    $file = (string) ($argv[2] ?? '');
    if (!is_file($file)) {
        exit("Gebruik: php install/install.php --restore <back-up.zip> [--with-config] [--met-toegang] [--password=…]\n");
    }
    if (!class_exists('ZipArchive')) {
        exit("De PHP-extensie zip ontbreekt: " . Backup::fixCommand() . "\n");
    }
    $password = null;
    foreach ($argv as $a) {
        if (str_starts_with($a, '--password=')) {
            $password = substr($a, 11);
        }
    }
    $wasConfigured = is_configured();
    $withConfig = in_array('--with-config', $argv, true) || !$wasConfigured;
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

    if ($withConfig) {
        // config.php uit de zip: eerst naar een tijdelijk bestand, dan controleren en plaatsen
        $tmp = tempnam(sys_get_temp_dir(), 'rzmon-cfg');
        $r = Backup::extract($file, 'config.php', $tmp, $password);
        if (!$r['ok'] && !empty($r['need_password']) && $password === null) {
            $password = ask_hidden('Wachtwoord van de zip: ');
            $r = Backup::extract($file, 'config.php', $tmp, $password);
        }
        if (!$r['ok']) {
            @unlink($tmp);
            exit("config.php terugzetten mislukt: {$r['error']}\n");
        }
        $cfg = Backup::readConfig($tmp);
        @unlink($tmp);
        if ($cfg === null) {
            exit("config.php in de back-up is ongeldig of bevat code; niet teruggezet.\n");
        }
        if (!$isRoot) {
            exit("config.php terugzetten kan alleen als root (sudo).\n");
        }
        // Database en gebruiker (met het wachtwoord uit de back-up) aanmaken of bijwerken
        $admin = Installer::rootPdo();
        if ($admin) {
            try {
                Installer::createDatabase($cfg['db'], '', '', $admin);
                echo "Database '{$cfg['db']['name']}' en gebruiker '{$cfg['db']['user']}' klaargezet.\n";
            } catch (Throwable $e) {
                exit("Database klaarzetten mislukt: {$e->getMessage()}\n");
            }
        }
        $stat = @stat(SM_CONFIG_FILE);
        if (file_put_contents(SM_CONFIG_FILE . '.tmp', Installer::renderConfig($cfg), LOCK_EX) === false) {
            exit("Kan config.php niet schrijven.\n");
        }
        chmod(SM_CONFIG_FILE . '.tmp', $stat ? $stat['mode'] & 0777 : 0640);
        $grp = $stat['gid'] ?? null;
        if ($grp === null) {
            foreach (['apache', 'www-data', 'nginx', 'http'] as $g) {
                if ($info = posix_getgrnam($g)) {
                    $grp = $info['gid'];
                    break;
                }
            }
        }
        if ($grp !== null) {
            chgrp(SM_CONFIG_FILE . '.tmp', $grp);
        }
        rename(SM_CONFIG_FILE . '.tmp', SM_CONFIG_FILE);
        $GLOBALS['sm_config'] = $cfg;
        echo "config.php teruggezet.\n";
    }
    if (!is_configured()) {
        exit("config.php ontbreekt.\n");
    }
    try {
        db()->query('SELECT 1 FROM settings LIMIT 1');
        $safety = true;
    } catch (Throwable) {
        $safety = false;   // lege database: geen veiligheidsback-up nodig
    }
    // 1.416.0: op een ingerichte server blijft de eigen toegang staan, tenzij --met-toegang (bij een verhuizing)
    $keep = $safety ? Backup::keepOnRestore(in_array('--met-toegang', $argv, true)) : ['backup\\_%'];
    echo "Database terugzetten" . ($safety ? ' (eerst een veiligheidsback-up)' : '') . "...\n";
    if (count($keep) > 1) {
        echo "De toegang van deze server (beheeradres, certificaten, https, Let's Encrypt, lokale netwerken, Standby) blijft staan; overnemen uit de back-up: --met-toegang\n";
    }
    $r = Backup::restore($file, $password, $safety, $keep);
    if (!$r['ok'] && !empty($r['need_password']) && $password === null) {
        $r = Backup::restore($file, ask_hidden('Wachtwoord van de zip: '), $safety, $keep);
    }
    if (!$r['ok']) {
        exit("Mislukt: {$r['error']}\n");
    }
    echo "Klaar! De database is teruggezet" . ($r['safety'] ? ". Veiligheidsback-up van daarvoor: {$r['safety']}" : '') . ".\n";
    exit(0);
}

if (!is_configured()) {
    exit("config.php ontbreekt. Kopieer config.sample.php naar config.php of gebruik setup.php in de browser.\n");
}

$upgrade = in_array('--upgrade', $argv, true);
if (($argv[1] ?? '') === '--rotate-db-password') {
    // Nieuw databasewachtwoord (als root: alle accounts + /root/rzmon-install.txt).
    // --helper: aangeroepen door de hulpdienst na de knop in RzSense (zie install/install-helper.sh).
    $helper = in_array('--helper', $argv, true);
    $nonce = '';
    if ($helper) {
        $req = Installer::HELPER_DIR . '/rotate.request';
        $nonce = substr(preg_replace('/[^a-f0-9]/', '', (string) @file_get_contents($req)), 0, 64);
        @unlink($req);
        if ($nonce === '') {
            exit(0);
        }
    }
    $r = Installer::rotateDbPassword();
    if ($helper) {
        // Resultaat voor de webpagina: alleen leesbaar voor root en de webserver, wordt na het tonen verwijderd
        $file = Installer::HELPER_DIR . '/rotate.result';
        $grp = @filegroup(Installer::HELPER_DIR);
        file_put_contents($file, json_encode($r + ['nonce' => $nonce, 'at' => time()]));
        @chmod($file, 0640);
        if ($grp !== false) {
            @chgrp($file, $grp);
        }
        exit($r['ok'] ? 0 : 1);
    }
    if (!$r['ok']) {
        fwrite(STDERR, "Mislukt: {$r['error']}\n");
        exit(1);
    }
    echo "Nieuw databasewachtwoord (wordt maar één keer getoond):\n\n    {$r['password']}\n\n";
    echo "Opgeslagen in config.php" . (is_writable('/root/rzmon-install.txt') ? ' en /root/rzmon-install.txt' : '') . ". RzSense werkt gewoon door.\n";
    foreach ($r['warnings'] as $w) {
        echo "Let op: $w\n";
    }
    exit(0);
}
if (($argv[1] ?? '') === '--apply-config') {
    // 1.168.0: config.php opslaan voor de webpagina (hulpdienst rzmon-config, zie install/install-helper.sh).
    // Alleen de vaste instellingen uit het verzoek; alles wordt hier opnieuw gecontroleerd.
    if (!in_array('--helper', $argv, true) || !is_file(Installer::HELPER_DIR . '/config.request')) {
        exit(0);
    }
    $r = Installer::applyConfigRequest();
    $file = Installer::HELPER_DIR . '/config.result';
    $grp = @filegroup(Installer::HELPER_DIR);
    file_put_contents($file, json_encode(['ok' => $r['ok'], 'error' => $r['error'], 'nonce' => $r['nonce'], 'note' => $r['note'] ?? '', 'at' => time()]));
    @chmod($file, 0640);
    if ($grp !== false) {
        @chgrp($file, $grp);
    }
    exit($r['ok'] ? 0 : 1);
}
if (($argv[1] ?? '') === '--backup') {
    Installer::ensureSchema();
    $snel = in_array('--snel', $argv, true);   // 1.221.0: snelle back-up voor een update
    $upd = $snel || in_array('--update', $argv, true);   // 1.280.0: ook een volledige back-up voor een update telt als update (wordt opgeruimd)
    $r = Backup::create($upd ? 'update' : 'manual', in_array('--zonder-historie', $argv, true) || $snel ? false : null, $snel);
    if (!$r['ok']) {
        fwrite(STDERR, "Mislukt: {$r['error']}\n");
        exit(1);
    }
    printf("Back-up gemaakt: %s/%s (%.1f MB)%s\n", Backup::dir(), $r['file'], $r['size'] / 1048576,
        (string) setting('backup_pass', '') === '' ? "\nLet op: niet versleuteld (geen back-upwachtwoord ingesteld)" : '');
    exit(0);
}
if (($argv[1] ?? '') === '--list-backups') {
    if ($p = Backup::problem()) {
        exit("$p\n");
    }
    foreach (Backup::list() as $b) {
        printf("%s  %s  %7.1f MB  %-13s %s%s\n", $b['at'], $b['file'], $b['size'] / 1048576, $b['type_label'],
            $b['encrypted'] ? '🔒' : '  ', $b['history'] ? '' : ' (zonder historie)');
    }
    exit(0);
}
if (($argv[1] ?? '') === '--reset-password') {
    // Wachtwoord kwijt en "wachtwoord vergeten" werkt niet (bv. de enige beheerder, geen SMTP)
    Installer::ensureSchema();
    $name = (string) ($argv[2] ?? '');
    $id = q('SELECT id FROM users WHERE username = ?', [$name])->fetchColumn();
    if (!$id) {
        exit("Gebruiker '$name' niet gevonden. Gebruik: php install/install.php --reset-password <gebruikersnaam>\n");
    }
    $pass = ask_hidden("Nieuw wachtwoord voor '$name' (min. 8 tekens): ");
    if (mb_strlen($pass) < 8) {
        exit("Te kort; er is niets gewijzigd.\n");
    }
    if (ask_hidden('Nog een keer: ') !== $pass) {
        exit("De wachtwoorden zijn niet gelijk; er is niets gewijzigd.\n");
    }
    q('UPDATE users SET password_hash = ?, pw_changed_at = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), now(), $id]);
    q('DELETE FROM remember_tokens WHERE user_id = ?', [$id]);
    PasswordReset::log((int) $id, $name, 'wachtwoord hersteld via de terminal');
    exit("Wachtwoord van '$name' gewijzigd. Onthouden apparaten en open sessies zijn uitgelogd.\n");
}
if (($argv[1] ?? '') === '--reserve-login') {   // 1.371.0
    Installer::ensureSchema();
    $name = (string) ($argv[2] ?? '');
    if (Reserve::role() !== 'reserve') {
        exit("Deze RzSense is geen reserve: daar regel je het met het vinkje bij het account.\n");
    }
    $off = in_array('--off', $argv, true);
    if ($err = ReserveGuard::grantLocal($name, !$off)) {
        exit("$err: '$name'. Gebruik: php install/install.php --reserve-login <gebruikersnaam> [--off]\n");
    }
    AgentCommands::audit('terminal', 'Reserve: inloggen toegestaan (noodcommando)', "$name = " . ($off ? 'uit' : 'aan'));
    exit($off ? "$name mag hier niet meer inloggen (tenzij het vinkje op de hoofdserver aan staat).\n" : "$name mag nu op deze reserve inloggen.\n");
}
if (($argv[1] ?? '') === '--unlock') {
    Installer::ensureSchema();
    $name = (string) ($argv[2] ?? '');
    $id = q('SELECT id FROM users WHERE username = ?', [$name])->fetchColumn();
    if (!$id) {
        exit("Gebruiker '$name' niet gevonden. Gebruik: php install/install.php --unlock <gebruikersnaam>\n");
    }
    Security::unlockUser((int) $id, 'terminal');
    exit("Account '$name' is gedeblokkeerd.\n");
}
if (($argv[1] ?? '') === '--unblock-all') {
    Installer::ensureSchema();
    $ids = q('SELECT id FROM rz_blocks')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $bid) {
        Security::unblock((int) $bid, 'terminal');   // elk met een ℹ️-melding
    }
    $n = count($ids);
    exit($n ? "$n blokkade(s) opgeheven (Instellingen → ⛔ Blokkades).\n" : "Er stond niets op de blokkadelijst.\n");
}
if (($argv[1] ?? '') === '--https-off') {
    // Noodcommando: buitengesloten door "Beheer alleen via https" (bv. certificaat verlopen)
    Installer::ensureSchema();
    save_setting('https_only', '0');
    save_setting('http_login_block', '0');
    AgentCommands::audit('terminal', 'Beheer via https', 'https_only = 0, http_login_block = 0');
    exit("\"Beheer alleen via https\" en \"Inloggen via http weigeren\" staan uit. Open RzSense via http://<IP-adres van deze server>/.\n"
        . "Heeft je browser HSTS onthouden voor het beheeradres? Gebruik dan het IP-adres, of wis de HSTS-gegevens van die site in je browser.\n");
}
if (($argv[1] ?? '') === '--renew-cert') {
    // Eigen (self-signed) certificaat vernieuwen. --helper: aangeroepen door de hulpdienst na de knop in RzSense.
    Installer::ensureSchema();
    I18n::set(I18n::notifyLang());
    $helper = in_array('--helper', $argv, true);
    $by = 'terminal';
    $nonce = '';
    // Wat te doen (1.78.0): renew (meteen), prepare (klaarzetten; de agents krijgen eerst de vingerafdruk) of activate
    $what = in_array('--activate', $argv, true) ? 'activate' : (in_array('--now', $argv, true) || !OwnCert::pinnedAgents() ? 'renew' : 'prepare');
    // 1.375.0: --share (hoofdserver: alleen de kopie voor de reserve), --shared (reserve: het certificaat van de hoofdserver)
    $what = in_array('--share', $argv, true) ? 'share' : (in_array('--shared', $argv, true) ? 'shared' : $what);
    if ($helper) {
        $req = Installer::HELPER_DIR . '/cert.request';
        $d = json_decode((string) @file_get_contents($req), true) ?: [];
        @unlink($req);
        $nonce = preg_replace('/[^a-f0-9]/', '', (string) ($d['nonce'] ?? ''));
        if ($nonce === '') {
            exit(0);
        }
        $by = mb_substr((string) preg_replace('/[^\w.@-]/u', '', (string) ($d['by'] ?? '')), 0, 64) ?: 'webinterface';
        $what = in_array($d['action'] ?? '', ['renew', 'prepare', 'activate', 'share', 'shared'], true) ? $d['action'] : 'renew';
        // 1.388.0: eigen certificaten (Instellingen → Certificaten): neerzetten, verwijderen, koppelen
        if (in_array($d['action'] ?? '', ['cert_install', 'cert_delete', 'cert_admin', 'cert_agents', 'pki_web'], true)) {
            $r = $d['action'] === 'pki_web' ? Pki::helperWeb($by) : Certs::helper((string) $d['action'], $d, $by);   // 1.421.0: RzPKI (mTLS) in Apache
            $file = Installer::HELPER_DIR . '/cert.result';
            file_put_contents($file, json_encode($r + ['nonce' => $nonce]));
            @chmod($file, 0640);
            if (($grp = @filegroup(Installer::HELPER_DIR)) !== false) {
                @chgrp($file, $grp);
            }
            exit(!empty($r['ok']) ? 0 : 1);
        }
    }
    if (in_array('--pki-web', $argv, true)) {   // 1.421.0: RzPKI (mTLS) in de webserver zetten, in de terminal
        $r = Pki::helperWeb($by);
        exit($r['ok'] ? "Webserver: ok\n" : "Webserver: {$r['error']}\n");
    }
    if (in_array('--apply-certs', $argv, true)) {   // 1.388.0: de koppelingen van Certificaten toepassen in de terminal
        $a = Certs::applyAdmin($by);
        $g = Certs::applyAgents($by);
        exit(($a['ok'] ? "Beheerpagina: ok\n" : "Beheerpagina: {$a['error']}\n") . ($g['ok'] ? "Agents: ok\n" : "Agents: {$g['error']}\n"));
    }
    $r = match ($what) {
        'activate' => OwnCert::activate($by),
        'prepare' => OwnCert::prepare($by),
        'share' => ReserveCert::exportShare(),
        'shared' => OwnCert::installShared($by),
        default => OwnCert::renew($by),
    };
    if ($what === 'shared' || ($what === 'renew' && Reserve::role() === 'reserve')) {
        save_setting('reserve_cert_state', (string) json_encode(['state' => $r['ok'] ? ($what === 'shared' ? 'ok' : 'off') : 'error', 'error' => (string) ($r['error'] ?? ''), 'cli' => '', 'at' => time()]));
    }
    if ($helper) {
        $file = Installer::HELPER_DIR . '/cert.result';
        file_put_contents($file, json_encode($r + ['nonce' => $nonce]));
        @chmod($file, 0640);
        if (($grp = @filegroup(Installer::HELPER_DIR)) !== false) {
            @chgrp($file, $grp);
        }
        exit($r['ok'] ? 0 : 1);
    }
    if (!$r['ok']) {
        fwrite(STDERR, "Mislukt: {$r['error']}\n");
        exit(1);
    }
    if (!empty($r['prepared'])) {
        exit('Nieuw certificaat klaargezet (geldig tot ' . date('d-m-Y', $r['to']) . ') voor: ' . implode(', ', $r['names']) . ".\n"
            . "De agents krijgen eerst de nieuwe vingerafdruk. RzSense meldt wanneer ze die allemaal hebben (uiterlijk " . date('d-m-Y', $r['deadline']) . ");\n"
            . "wissel dan met: sudo php install/install.php --renew-cert --activate  (meteen wisselen: --now)\n");
    }
    exit('Nieuw certificaat, geldig tot ' . date('d-m-Y', $r['to']) . ' voor: ' . implode(', ', $r['names']) . ".\n"
        . "Agents met een vastgezet certificaat krijgen de nieuwe vingerafdruk vanzelf. Je browser vraagt bij https://<IP> opnieuw om \"toch doorgaan\".\n");
}
if (($argv[1] ?? '') === '--acme-hook') {
    // Let's Encrypt via DNS: aangeroepen door certbot (--manual-auth-hook / --manual-cleanup-hook). Zet of haalt de
    // controlecode voor het DNS-servertje (src/AcmeDns.php); dat geeft hem aan Let's Encrypt. Geen database nodig.
    // Met "acmedns" zet hij de code via de API van acme-dns (CNAME), met "manual" wacht hij tot jij het TXT-record zet.
    $dom = strtolower((string) getenv('CERTBOT_DOMAIN'));
    $val = (string) getenv('CERTBOT_VALIDATION');
    if (!LetsEncrypt::validDomain($dom)) {
        fwrite(STDERR, "CERTBOT_DOMAIN ontbreekt of is ongeldig\n");
        exit(1);
    }
    $how = (string) ($argv[3] ?? 'dns');   // 1.390.0: dns (eigen servertje), acmedns (CNAME) of manual (TXT met de hand)
    if ($how === 'acmedns' || $how === 'manual') {
        if (($argv[2] ?? '') === 'cleanup') {
            if ($how === 'manual') {
                LetsEncrypt::manualDone();
            }
            exit(0);
        }
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $val)) {
            fwrite(STDERR, "Ongeldige controlecode\n");
            exit(1);
        }
        if ($how === 'manual') {
            exit(LetsEncrypt::manualWait($dom, $val) ? 0 : 1);
        }
        if (!LetsEncrypt::acmeDnsUpdate($val)) {
            fwrite(STDERR, "De code kon niet bij acme-dns worden gezet\n");
            exit(1);
        }
        // Wachten tot hij via de CNAME in de openbare DNS te zien is (hooguit 2 minuten; niet te testen = toch door)
        for ($i = 0; $i < 12; $i++) {
            $t = LetsEncrypt::doh(AcmeDns::zone($dom), 'TXT');
            if ($t === null || in_array($val, $t, true)) {
                exit(0);
            }
            sleep(10);
        }
        exit(0);   // Let's Encrypt kijkt zelf; die vraagt rechtstreeks bij acme-dns
    }
    if (($argv[2] ?? '') === 'cleanup') {
        AcmeDns::removeToken($dom, $val);
        exit(0);
    }
    if (!AcmeDns::addToken($dom, $val)) {
        fwrite(STDERR, "Ongeldige controlecode\n");
        exit(1);
    }
    // Geeft het servertje hem al? (het leest het bestand bij elke vraag)
    for ($i = 0; $i < 10; $i++) {
        if (in_array($val, AcmeDns::ask($dom, AcmeDns::port()) ?? [], true)) {
            exit(0);
        }
        sleep(1);
    }
    fwrite(STDERR, 'Het DNS-servertje op poort ' . AcmeDns::port() . " geeft de controlecode niet\n");
    exit(1);
}
if (($argv[1] ?? '') === '--web') {
    // Bereikbaarheid: poorten, https, certificaat en doorsturen. In de container: docker exec rzsense php install/install.php --web
    Installer::ensureSchema();
    $what = strtolower((string) ($argv[2] ?? ''));
    if ($what === '' || $what === 'status') {
        exit(WebStatus::text(WebStatus::report()));
    }
    if (in_array($what, ['poort', 'port', 'adres', 'url', 'intern', 'lan-beheerder', 'lan-zonder-login'], true)) {
        $arg = (string) ($argv[3] ?? '');
        $r = match ($what) {
            'poort', 'port' => WebStatus::setPort($arg),
            'intern' => WebStatus::setInternal($arg),
            'lan-beheerder', 'lan-zonder-login' => WebStatus::setLan($what, $arg),
            default => WebStatus::setAdmin($arg),
        };
        if (!$r['ok']) {
            fwrite(STDERR, $r['message'] . "\n");
            exit(1);
        }
        exit($r['message'] . "\n");
    }
    fwrite(STDERR, "Gebruik: php install/install.php --web [status] | --web poort <nummer>|standaard | --web adres <https://…>|leeg | --web intern <ip>|-<ip> | --web lan-beheerder aan|uit | --web lan-zonder-login aan|uit\n");
    exit(1);
}
if (($argv[1] ?? '') === '--acme') {
    // Let's Encrypt. --helper: aangeroepen door de hulpdienst (of in de container op de achtergrond) na de knop in RzSense.
    Installer::ensureSchema();
    I18n::set(I18n::notifyLang());
    if (in_array('--helper', $argv, true)) {
        exit(LetsEncrypt::runRequest());
    }
    $what = (string) ($argv[2] ?? '');
    if ($what === 'status') {
        $st = LetsEncrypt::state();
        exit($st ? json_encode($st, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n" : "Geen Let's Encrypt-certificaat gekoppeld.\n");
    }
    if ($what === 'renew' && in_array('--force', $argv, true)) {
        $what = 'force';
    }
    if (!in_array($what, ['test', 'issue', 'renew', 'force', 'remove', 'deploy'], true)) {
        exit("Gebruik: sudo php install/install.php --acme test|issue <domein> [e-mail] | renew [--force] | remove | deploy | status\n");
    }
    $r = LetsEncrypt::run($what, (string) ($argv[3] ?? ''), (string) ($argv[4] ?? ''), 'terminal');
    if (!$r['ok']) {
        fwrite(STDERR, "Mislukt: {$r['error']}" . (!empty($r['hint']) ? "\n{$r['hint']}" : '') . "\n");
        exit(1);
    }
    exit(($r['message'] ?? 'Klaar') . "\n");
}
if (($argv[1] ?? '') === '--reset-2fa') {
    Installer::ensureSchema();
    $name = (string) ($argv[2] ?? '');
    $n = q('UPDATE users SET totp_secret = NULL, totp_last_step = NULL WHERE username = ?', [$name])->rowCount();
    exit($n ? "Tweestapsverificatie van '$name' is uitgezet. Log in met alleen het wachtwoord.\n" : "Gebruiker '$name' niet gevonden (of 2FA stond al uit).\n");
}
$user = $argv[1] ?? 'admin';

echo "Database schema laden...\n";
Installer::runSchema();
if ($upgrade) {
    exit("Database bijgewerkt.\n");
}

echo "Wachtwoord voor '$user': ";
system('stty -echo 2>/dev/null');
$pass = trim((string) fgets(STDIN));
system('stty echo 2>/dev/null');
echo "\n";

try {
    Installer::saveUser($user, $pass);
} catch (InvalidArgumentException $e) {
    exit($e->getMessage() . "\n");
}
Installer::seedLocalHost();

echo "Klaar! Log in als '$user'.\n";
