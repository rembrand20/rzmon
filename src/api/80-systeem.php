<?php
declare(strict_types=1);

// Onderdeel van public/api.php (1.225.0): acties: commando's op agents, bijwerken, back-up, wachtwoord.
// Alleen via api.php: de variabelen hieronder (gebruiker, rechten, bevestigen …) komen daarvandaan.
/**
 * @var string $action
 * @var array<string, mixed> $user
 * @var callable(string): void $confirm
 * @var bool $isAdmin
 */
defined('RZ_API') || exit;

switch ($action) {
    // ---------------------------------------------------------------- 1.323.0: Aan de slag (wizard en checklist; alleen advies)
    case 'resources':   // 1.408.0: Instellingen → Systeem → Resources
        out(Resources::report());

    case 'onboard_get':
        out(Onboard::data());

    case 'onboard_save':
        $in = input();
        if (isset($in['profile'])) {
            $p = (string) $in['profile'];
            if (!in_array($p, Onboard::PROFILES, true)) {
                out(['error' => t('Onbekend profiel')], 422);
            }
            save_setting('onboard_profile', $p);
        }
        if (isset($in['done'])) {
            save_setting('onboard_done', !empty($in['done']) ? '1' : '0');
        }
        out(Onboard::data());

    // ---------------------------------------------------------------- 1.290.0: van buitenaf (aanvalsoppervlak)
    case 'exposure_overview':
        out(Exposure::overview());

    case 'exposure_save':
        $in = input();
        foreach (['exposure_on', 'exposure_shodan', 'exposure_self', 'exposure_auto', 'exposure_notify'] as $k) {
            if (isset($in[$k])) {
                save_setting($k, !empty($in[$k]) ? '1' : '0');
            }
        }
        if (isset($in['exposure_probe'])) {   // 1.300.0: meetpunt (0 = geen)
            $pid = (int) $in['exposure_probe'];
            if ($pid && !q("SELECT 1 FROM hosts WHERE id = ? AND mode = 'agent'", [$pid])->fetchColumn()) {
                out(['error' => t('Kies een server met een agent')], 422);
            }
            save_setting('exposure_probe', (string) $pid);
        }
        if (isset($in['exposure_hours'])) {
            $h = (int) $in['exposure_hours'];
            save_setting('exposure_hours', (string) (in_array($h, [1, 3, 6, 12, 24, 72, 168], true) ? $h : 24));
        }
        if (isset($in['exposure_ports'])) {
            $spec = mb_substr(trim((string) $in['exposure_ports']), 0, 500);
            if ($spec !== '' && !preg_match('/^[\d\s,;-]+$/', $spec)) {
                out(['error' => t('Poorten als getallen en reeksen, bijvoorbeeld 1-1024, 8000-8999')], 422);
            }
            save_setting('exposure_ports', $spec);
        }
        out(['ok' => true] + Exposure::overview());

    case 'exposure_target_add':
        $in = input();
        if ($err = Exposure::addTarget((string) ($in['value'] ?? ''), (string) ($in['note'] ?? ''), (string) $user['username'])) {
            out(['error' => $err], 422);
        }
        out(['ok' => true] + Exposure::overview());

    case 'exposure_target_delete':
        q('DELETE FROM exposure_targets WHERE id = ?', [(int) (input()['id'] ?? 0)]);
        out(['ok' => true] + Exposure::overview());

    case 'exposure_expected':
        $in = input();
        if ($err = Exposure::setExpected((string) ($in['ip'] ?? ''), (int) ($in['port'] ?? 0), !empty($in['on']), (string) $user['username'], (string) ($in['note'] ?? ''))) {
            out(['error' => $err], 422);
        }
        out(['ok' => true] + Exposure::overview());

    case 'exposure_run':
        session_write_close();
        out(['ok' => true, 'message' => Exposure::run()] + Exposure::overview());

    // ---------------------------------------------------------------- 1.286.0: reserve-RzSense
    case 'reserve_overview':
        out(Reserve::overview());

    case 'reserve_code':
        // Hoofdserver: koppelcode voor een reserve (een nieuwe code maakt een oude ongeldig)
        if (Reserve::role() === 'reserve') {
            out(['error' => t('Deze RzSense is zelf een Standby')], 422);
        }
        $confirm('RESERVE');
        // 1.371.0: wie koppelt, mag in elk geval op de reserve inloggen (anders sluit je jezelf buiten)
        if (!empty($user['id'])) {
            q('UPDATE users SET reserve_login = 1 WHERE id = ?', [(int) $user['id']]);
        }
        out(['code' => Reserve::newCode(), 'url' => public_url(), 'until' => date('c', time() + 3600)]);

    case 'reserve_pair':
        // Reserve: koppelen met de hoofdserver. Daarna wordt deze database elke 15 minuten overschreven.
        $confirm('RESERVE');
        session_write_close();
        $in = input();
        if ($err = Reserve::pair((string) ($in['url'] ?? ''), (string) ($in['code'] ?? ''))) {
            out(['error' => $err], 422);
        }
        out(['ok' => true] + Reserve::overview());

    case 'reserve_agent_url':
        // 1.287.0: het adres waarop de agents de reserve bereiken; 1.372.0: na hoeveel mislukte rapporten
        $in = input();
        if (($err = Reserve::setAgentUrl((string) ($in['url'] ?? ''), isset($in['url_ext']) ? (string) $in['url_ext'] : null)) || (isset($in['after']) && ($err = Reserve::setAgentAfter((int) $in['after'])))
            || (isset($in['takeover_min']) && ($err = Reserve::setTakeoverMin((int) $in['takeover_min'])))) {   // 1.393.0
            out(['error' => $err], 422);
        }
        out(['ok' => true]);

    case 'reserve_pub_save':
        // 1.431.0: de publieke adressen van je netwerk, voor een Standby buiten dat netwerk
        if (Reserve::role() !== 'primary') {
            out(['error' => t('Dit stel je in op de Active')], 422);
        }
        if ($err = ReservePub::save((string) (input()['pub'] ?? ''), $user['username'])) {
            out(['error' => $err], 422);
        }
        out(['ok' => true, 'pub' => ReservePub::view(), 'suggest' => ReservePub::suggest()]);

    case 'reserve_take':
        // 1.373.0: "Nu overnemen" (reserve) of "Overdragen aan de reserve" (hoofdserver), bv. voor gepland onderhoud
        $confirm('OVERNEMEN');
        session_write_close();
        if ($err = Reserve::takeNow()) {
            out(['error' => $err], 422);
        }
        AgentCommands::audit($user['username'], 'Reserve: werk overgedragen', Reserve::role() === 'primary' ? 'op de hoofdserver' : 'op de reserve');
        out(['ok' => true] + Reserve::overview());

    case 'reserve_give':
        // 1.373.0: "Teruggeven": de reserve geeft het werk terug aan de hoofdserver (met de geschiedenis)
        session_write_close();
        if ($err = Reserve::giveBack()) {
            out(['error' => $err], 422);
        }
        AgentCommands::audit($user['username'], 'Reserve: teruggeven', Reserve::role() === 'primary' ? 'op de hoofdserver' : 'op de reserve');
        out(['ok' => true] + Reserve::overview());

    case 'reserve_own_notify':
        // 1.371.0: op de reserve: e-mail en meldkanalen volgen de hoofdserver, of een eigen instelling
        if (Reserve::role() !== 'reserve') {
            out(['error' => t('Alleen op de Standby')], 422);
        }
        $on = !empty(input()['on']);
        save_setting('reserve_own_notify', $on ? '1' : '0');
        AgentCommands::audit($user['username'], 'Reserve: eigen e-mail en meldkanalen', $on ? 'aan' : 'uit (volgt de hoofdserver)');
        out(['ok' => true] + Reserve::overview());

    case 'reserve_follow':
        // 1.385.0: op de hoofdserver: de reserve werkt zich bij naar dezelfde versie, na een wachttijd
        if (Reserve::role() !== 'primary') {
            out(['error' => t('Alleen op de Active')], 422);
        }
        $in = input();
        $min = (int) ($in['min'] ?? Reserve::followMinutes());
        if (!in_array($min, Reserve::FOLLOW_MINUTES, true)) {
            out(['error' => t('Kies een geldige wachttijd')], 422);
        }
        save_setting('reserve_follow', !empty($in['on']) ? '1' : '0');
        save_setting('reserve_follow_min', (string) $min);
        AgentCommands::audit($user['username'], 'Reserve volgt de versie', !empty($in['on']) ? "aan, na $min min" : 'uit');
        out(['ok' => true, 'follow' => Reserve::followState()]);

    case 'reserve_cert_share':
        // 1.375.0: op de reserve: het certificaat van de hoofdserver gebruiken (standaard), of een eigen
        if (Reserve::role() !== 'reserve') {
            out(['error' => t('Alleen op de Standby')], 422);
        }
        $on = !empty(input()['on']);
        $msg = ReserveCert::setWanted($on);
        AgentCommands::audit($user['username'], 'Reserve: certificaat van de hoofdserver', $on ? 'aan' : 'uit (eigen certificaat)');
        out(['ok' => true, 'message' => $msg] + Reserve::overview());

    case 'reserve_unpair':
        $confirm('ONTKOPPELEN');
        Reserve::unpair();
        out(['ok' => true] + Reserve::overview());

    case 'reserve_now':
        // Hoofdserver: nu een kleine kopie maken; reserve: nu contact en ophalen
        session_write_close();
        $msg = Reserve::role() === 'primary' ? Reserve::build('snap') : (Reserve::standby() ? Reserve::reserveCron() : null);
        out(['ok' => true, 'message' => $msg] + Reserve::overview());

    // ---------------------------------------------------------- Commando's op agents
    // 1.252.0: voortgang van een lange taak (netwerkscan, poortscan) en stoppen
    case 'job_status':
    case 'job_stop':
        $jk = (string) ($action === 'job_stop' ? (input()['key'] ?? '') : ($_GET['key'] ?? ''));
        if (!preg_match('/^(netscan|portscan:\d{1,10})$/', $jk)) {
            out(['error' => t('Onbekende taak')], 422);
        }
        if ($action === 'job_stop') {
            if ($jk === 'netscan' && !$isAdmin) {
                out(['error' => t('Daar heb je geen rechten voor (je bent {role})', ['role' => mb_strtolower(t(ROLE_LABELS[$user['role']] ?? '?'))])], 403);
            }
            out(['ok' => Job::requestStop($jk)]);
        }
        out(['job' => Job::get($jk)]);

    case 'agent_commands':
        $hosts = q("SELECT id, name, commands FROM hosts WHERE mode = 'agent' ORDER BY name")->fetchAll();
        out([
            'global' => (string) setting('agent_commands', 'off'),
            'hosts' => array_map(fn($h) => ['id' => (int) $h['id'], 'name' => $h['name'], 'own' => $h['commands'], 'mode' => AgentCommands::modeFor($h)], $hosts),
            'log' => q("SELECT username, action, detail, ip, at AS created_at FROM host_actions WHERE module = 'admin' AND action LIKE '%ommando%' ORDER BY id DESC LIMIT 20")->fetchAll(),   // 1.235.0: uit het Logboek
        ]);

    case 'agent_commands_set':
        $in = input();
        $mode = (string) ($in['mode'] ?? '');
        $hostId = (int) ($in['host_id'] ?? 0);
        if ($hostId > 0) {
            $h = q("SELECT id, name, commands FROM hosts WHERE id = ? AND mode = 'agent'", [$hostId])->fetch();
            if (!$h) {
                out(['error' => t('Server niet gevonden')], 404);
            }
            if ($mode !== 'global' && !isset(AgentCommands::MODES[$mode])) {
                out(['error' => t('Ongeldige keuze')], 422);
            }
            $from = AgentCommands::modeFor($h);
            $to = AgentCommands::modeFor(['commands' => $mode === 'global' ? null : $mode]);
            if (AgentCommands::widens($from, $to)) {
                $confirm('TOESTAAN');
            }
            q('UPDATE hosts SET commands = ? WHERE id = ?', [$mode === 'global' ? null : $mode, $hostId]);
            AgentCommands::audit($user['username'], "commando's per server", "{$h['name']}: " . ($mode === 'global' ? 'algemene instelling' : AgentCommands::MODES[$mode]) . " (was: " . AgentCommands::MODES[$from] . ')');
        } else {
            if (!isset(AgentCommands::MODES[$mode])) {
                out(['error' => t('Ongeldige keuze')], 422);
            }
            $from = (string) setting('agent_commands', 'off');
            if (AgentCommands::widens($from, $mode)) {
                $confirm('TOESTAAN');
            }
            save_setting('agent_commands', $mode);
            AgentCommands::audit($user['username'], "commando's algemeen", AgentCommands::MODES[$mode] . ' (was: ' . (AgentCommands::MODES[$from] ?? $from) . ')');
        }
        out(['ok' => true]);

    // ---------------------------------------------------------- RzSense bijwerken
    case 'update_info':
        $cache = Updater::check(!empty($_GET['force']));
        out([
            'current' => RZMON_VERSION,
            'latest' => $cache['latest'] ?? null,
            'available' => !empty($cache['latest']) && version_compare($cache['latest'], RZMON_VERSION, '>'),
            'checked_at' => isset($cache['checked_at']) ? date('Y-m-d H:i:s', (int) $cache['checked_at']) : null,
            'error' => $cache['error'] ?? null,
            'waiting' => $cache['waiting'] ?? null,   // 1.369.1: een nieuwe versie wacht nog op zijn agents
            'notes' => $cache['notes'] ?? [],
            'versions' => $cache['versions'] ?? [],
            'pinned' => (string) setting('update_pinned', ''),
            'unavailable' => Updater::unavailable(),
            'status' => Updater::status(),
            'hold_old' => UpdateHold::oldAgents(),   // 1.205.0: deze agents kunnen niet wachten tijdens de update
            'hold_min' => UpdateHold::minutes(),
            'backup' => setting('update_backup', '1') === '1',
            'source' => implode('@', Updater::source()),
            'install_dir' => SM_ROOT,
            'container' => rz_container() ? Updater::containerCommands($cache['latest'] ?? null) : null,   // 1.281.0
            'agent_helper' => Updater::agentHelper(),   // 1.385.0: een container bijwerken via de agent op de host
            'reserve_follow' => Reserve::followState(),   // 1.385.0: de reserve volgt deze versie (alleen op de hoofdserver)
        ]);

    case 'update_start':
        $backup = !empty(input()['backup']);
        save_setting('update_backup', $backup ? '1' : '0');   // de schakelaar onthouden
        $ver = trim((string) (input()['version'] ?? ''));
        if ($ver !== '' && version_compare($ver, RZMON_VERSION, '<')) {
            $confirm('TERUGZETTEN');   // naar een oudere versie: eerst bevestigen
        }
        $r = Updater::request($backup, $user['username'], $ver !== '' ? $ver : null);
        $r === true ? out(['ok' => true]) : out(['error' => $r], 409);

    case 'update_status':
        UpdateHold::tick();   // 1.205.0: de agents weten het (of de tijd is om): de update kan beginnen
        out(['status' => Updater::status(), 'version' => RZMON_VERSION,
            'log' => is_readable(Installer::HELPER_DIR . '/update.log') ? mb_substr((string) file_get_contents(Installer::HELPER_DIR . '/update.log'), -6000) : '']);

    case 'db_rotate':
        $confirm('VERNIEUWEN');
        $h = Installer::HELPER_DIR;
        if (is_file("$h/helper.installed") && is_writable($h)) {
            // Via de hulpdienst (als root): verzoek neerzetten, het resultaat komt binnen een paar seconden
            @unlink("$h/rotate.result");
            $nonce = bin2hex(random_bytes(16));
            if (file_put_contents("$h/rotate.request", $nonce) === false) {
                out(['error' => t('Kan geen verzoek neerzetten in {dir}', ['dir' => $h])], 500);
            }
            $_SESSION['db_rotate'] = ['nonce' => $nonce, 'at' => time()];
            out(['ok' => true, 'pending' => true]);
        }
        if (Installer::configWritable() || is_writable(SM_CONFIG_FILE)) {
            session_write_close();
            $r = Installer::rotateDbPassword();
            out($r, $r['ok'] ? 200 : 422);
        }
        out(['error' => t('De RzSense-map is vergrendeld en de hulpdienst is niet geïnstalleerd'), 'need_helper' => true], 409);

    case 'db_rotate_status':
        $p = $_SESSION['db_rotate'] ?? null;
        $h = Installer::HELPER_DIR;
        if (!$p) {
            out(['error' => t('Geen wachtwoordwissel bezig')], 404);
        }
        $res = json_decode((string) @file_get_contents("$h/rotate.result"), true);
        if ($res && hash_equals($p['nonce'], (string) ($res['nonce'] ?? ''))) {
            // Eén keer tonen: resultaat meteen weg
            @unlink("$h/rotate.result");
            unset($_SESSION['db_rotate'], $res['nonce'], $res['at']);
            out($res, $res['ok'] ? 200 : 422);
        }
        if (time() - $p['at'] > 30) {
            unset($_SESSION['db_rotate']);
            @unlink("$h/rotate.request");
            out(['error' => t('De hulpdienst reageert niet. Controleer op de server: systemctl status rzmon-helper.path')], 504);
        }
        out(['pending' => true]);

    // ---------- Back-up en herstel (alleen beheerders) ----------
    case 'backup_info':
        $root = realpath(SM_ROOT);
        $unlock = (int) ($_SESSION['backup_unlock'] ?? 0) + 600 - time();
        $next = Backup::nextSlot();
        out([
            'problem' => Backup::problem(),
            'fix_cmd' => Backup::fixCommand(),
            'dir' => Backup::dir(),
            'dir_info' => Backup::dirInfo(Backup::dir()) + ['default' => Backup::dir() === Backup::DEFAULT_DIR, 'helper' => Installer::configHelper()],   // 1.280.0
            'encryption' => Backup::encryptionSupported(),
            'has_pass' => (string) setting('backup_pass', '') !== '',
            'own_access' => Backup::ownAccess(),   // 1.416.0: bij terugzetten blijft de eigen toegang staan
            'next' => $next ? date('Y-m-d H:i:s', $next) : null,
            'last_auto' => setting('backup_last_auto'),
            'last_error' => (string) setting('backup_last_error', ''),
            'unlocked' => max(0, $unlock),
            'max_upload' => Backup::MAX_UPLOAD,
            'list' => Backup::problem() === null ? Backup::list() : [],
            'cli_backup' => "sudo php $root/install/install.php --backup",
            'cli_restore' => "sudo php $root/install/install.php --restore /" . t('pad/naar') . '/rzmon-backup-….zip',
        ]);

    case 'backup_dir_test':   // 1.280.0: kan RzSense hier back-ups neerzetten?
        try {
            $d = Backup::cleanDir((string) (input()['dir'] ?? $_GET['dir'] ?? ''));
        } catch (InvalidArgumentException $e) {
            out(['ok' => false, 'error' => $e->getMessage()]);
        }
        $i = Backup::dirInfo($d !== '' ? $d : Backup::DEFAULT_DIR);
        $warn = [];
        if ($i['system']) {
            $warn[] = t('Deze map staat op de systeemschijf: een volle schijf houdt dan ook RzSense tegen');
        }
        if (!$i['exists']) {
            $warn[] = $i['network'] ? t('De map bestaat nog niet; de hulpdienst maakt hem aan (kan alleen als de NAS root toelaat, anders zelf aanmaken)') : t('De map bestaat nog niet; de hulpdienst maakt hem aan');
        } elseif (!$i['writable']) {
            $warn[] = t('RzSense mag hier (nog) niet schrijven; de hulpdienst zet de rechten. Bij NFS: geef op de NAS de webserver (of iedereen in de groep) schrijfrechten');
        }
        out(['ok' => true, 'info' => $i, 'warnings' => $warn]);

    case 'backup_dir_save':   // 1.280.0: back-upmap in config.php (via de hulpdienst: map klaarzetten, rechten, SELinux, verhuizen)
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            out(['error' => 'POST'], 405);
        }
        $in = input();
        try {
            $r = Setup::backupDirSave((string) ($in['dir'] ?? ''), !empty($in['move']));
        } catch (InvalidArgumentException $e) {
            out(['error' => $e->getMessage()], 422);
        }
        AgentCommands::audit($user['username'], 'Back-upmap', (string) ($in['dir'] ?? '') ?: Backup::DEFAULT_DIR);
        out($r);

    case 'backup_create':
        session_write_close();   // andere verzoeken van deze gebruiker niet blokkeren
        $r = Backup::create('manual', isset(input()['history']) ? (bool) input()['history'] : null);
        out($r, $r['ok'] ? 200 : 422);

    case 'backup_delete':
        if (!Backup::delete((string) (input()['file'] ?? ''))) {
            out(['error' => t('Back-up niet gevonden')], 404);
        }
        out(['ok' => true]);

    case 'backup_unlock':
        // Downloaden kan 10 minuten na het bevestigen (de zip bevat config.php met het databasewachtwoord)
        $confirm('DOWNLOADEN');
        $_SESSION['backup_unlock'] = time();
        out(['ok' => true, 'unlocked' => 600]);

    case 'backup_download':
        $path = Backup::path((string) ($_GET['file'] ?? ''));
        if ((int) ($_SESSION['backup_unlock'] ?? 0) < time() - 600) {
            out(['error' => t('Bevestig eerst met je wachtwoord')], 403);
        }
        if ($path === null) {
            out(['error' => t('Back-up niet gevonden')], 404);
        }
        session_write_close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;

    case 'backup_upload':
        // De zip komt in stukken van 1 MB (ruwe body), zie app.js
        session_write_close();
        $r = Backup::uploadChunk((string) ($_GET['id'] ?? ''), (int) ($_GET['offset'] ?? -1),
            (string) file_get_contents('php://input'), ($_GET['final'] ?? '') === '1');
        out($r, $r['ok'] ? 200 : 422);

    case 'backup_restore':
        $confirm('HERSTELLEN');
        $path = Backup::path((string) (input()['file'] ?? ''));
        if ($path === null) {
            out(['error' => t('Back-up niet gevonden')], 404);
        }
        session_write_close();
        $r = Backup::restore($path, trim((string) (input()['zip_pass'] ?? '')) ?: null, true, Backup::keepOnRestore(!empty(input()['take_access'])));
        out($r, $r['ok'] ? 200 : 422);

    case 'password':
        if ($user['id'] === 0) {
            out(['error' => t('Je bent automatisch ingelogd (lokaal netwerk). Log in met je eigen account om je wachtwoord te wijzigen.')], 422);
        }
        $in = input();
        $row = q('SELECT password_hash FROM users WHERE id = ?', [$user['id']])->fetch();
        if (!$row || !password_verify((string) ($in['current'] ?? ''), $row['password_hash'])) {
            out(['error' => t('Huidig wachtwoord onjuist')], 422);
        }
        if (strlen((string) ($in['new'] ?? '')) < 8) {
            out(['error' => t('Nieuw wachtwoord moet minimaal 8 tekens zijn')], 422);
        }
        // Andere sessies van dit account worden uitgelogd (pw_changed_at); deze blijft
        q('UPDATE users SET password_hash = ?, pw_changed_at = ?, pw_must_change = 0 WHERE id = ?', [hash_password((string) $in['new']), now(), $user['id']]);
        $_SESSION['auth_at'] = time();
        // Eigen wachtwoord gewijzigd: alle andere sessies en onthouden apparaten weg (dit apparaat blijft)
        session_logout('user', (int) $user['id']);
        out(['ok' => true, 'pwned' => Hibp::checkUser((int) $user['id'], (string) $in['new']) ?? 0]);
}
