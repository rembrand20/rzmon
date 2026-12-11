<?php
declare(strict_types=1);

/** Gedeelde installatie-logica voor install/install.php (CLI) en public/setup.php. */
final class Installer
{
    public const CONFIG_DEFAULTS = [
        'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'rzmon', 'user' => 'rzmon', 'pass' => ''],
        'timezone' => 'Europe/Amsterdam',
        'ping_bin' => '/bin/ping',
        'base_url' => '',
        'external_url' => '',   // 1.128.0: adres van RzSense van buiten (statuspagina)
        'php' => ['memory_limit' => '', 'max_execution_time' => '', 'display_errors' => '0'],
    ];

    /** Tabellen aanmaken of bijwerken (veilig om vaker uit te voeren). */
    public static function runSchema(?PDO $pdo = null): void
    {
        $pdo ??= db();
        // Bij een update blijven bestaande instellingen precies zoals ze waren (IDS aan, modus, meldingen…):
        // het schema en de migraties mogen alleen ontbrekende instellingen toevoegen
        try {
            $before = $pdo->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException) {
            $before = [];   // nieuwe installatie: de tabel bestaat nog niet
        }
        $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(SM_ROOT . '/install/schema.sql'));
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            $pdo->exec($stmt);
        }
        self::migrate($pdo);
        $restore = $pdo->prepare('UPDATE settings SET value = ? WHERE name = ?');
        $after = $pdo->query('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($before as $name => $value) {
            // 1.224.3: geen toestand die cron of een pagina intussen zelf bijwerkt (tijdstippen, caches, tellers): die terugzetten
            // gooide hun nieuwe waarde weg. Instellingen van de gebruiker blijven zoals ze waren.
            if (preg_match('/(_at|_cache|_rolled|_day|_sent|_hist|_durations|_seen|_last_run)$|^(cron_|stats_|trends_)/', (string) $name)) {
                continue;
            }
            if ($name !== 'db_version' && array_key_exists($name, $after) && $after[$name] !== $value) {
                $restore->execute([$value, $name]);
            }
        }
        $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
            ->execute(['db_version', RZMON_VERSION]);
    }

    /**
     * Database bijwerken als die bij een oudere RzSense-versie hoort (na git pull / update).
     * Veilig om vaak aan te roepen: kost één query als alles al klopt.
     * @return string|null foutmelding, of null als alles in orde is
     */
    public static function ensureSchema(): ?string
    {
        try {
            $current = db()->query("SELECT value FROM settings WHERE name = 'db_version'")->fetchColumn();
        } catch (Throwable) {
            $current = false;   // bv. settings-tabel bestaat nog niet
        }
        if ($current === RZMON_VERSION) {
            return null;
        }
        // 1.221.1: één proces tegelijk (agents, cron en de pagina kunnen tegelijk binnenkomen); daarna opnieuw kijken
        $locked = false;
        try {
            $locked = (int) db()->query("SELECT GET_LOCK('rzmon_schema', 30)")->fetchColumn() === 1;
            if (!$locked) {
                return null;   // 1.224.3: een ander proces is al 30 s bezig: niet tegelijk ook bijwerken, de volgende keer weer kijken
            }
            if (db()->query("SELECT value FROM settings WHERE name = 'db_version'")->fetchColumn() === RZMON_VERSION) {
                db()->query("SELECT RELEASE_LOCK('rzmon_schema')");
                return null;   // een ander proces was al klaar
            }
        } catch (Throwable) {
            // geen lock mogelijk (bv. geen rechten): dan gewoon bijwerken zoals voorheen
        }
        try {
            self::runSchema();
            self::infoUpdated($current);
            if ($current !== false) {
                AgentUpdateWindow::start(0);   // 1.399.0: RzSense zelf bijgewerkt: 10 minuten geen "onbekend" van agents die even niet konden rapporteren
            }
            return null;
        } catch (Throwable $e) {
            return t('Database bijwerken naar {v} mislukt', ['v' => RZMON_VERSION]) . ': ' . $e->getMessage();
        } finally {
            if ($locked) {
                try {
                    db()->query("SELECT RELEASE_LOCK('rzmon_schema')");
                } catch (Throwable) {
                }
            }
        }
    }

    /** Info-melding "RzSense bijgewerkt" (niet bij een nieuwe installatie); één keer, ook als meerdere processen tegelijk bijwerken */
    private static function infoUpdated(string|false $from): void
    {
        if ($from === false || $from === '' || !Installer::userCount()) {
            return;
        }
        try {
            // 1 = nieuw, 2 = gewijzigd, 0 = een ander proces was eerst
            $n = q("INSERT INTO settings (name, value) VALUES ('info_version', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)", [RZMON_VERSION])->rowCount();
            // 1.205.0: waren de agents gewaarschuwd, dan volgt de samenvatting (met de agents) zodra ze terug zijn
            if ($n > 0 && !UpdateHold::finished((string) $from)) {
                Monitor::infoSystem(fn() => t('RzSense bijgewerkt van {from} naar {to}', ['from' => $from, 'to' => RZMON_VERSION]));
            }
        } catch (Throwable) {
            // een melding mag het bijwerken nooit tegenhouden
        }
    }

    /** 1.217.0: extra indexen op bestaande tabellen: [tabel, naam, kolommen] */
    private const INDEXES = [
        ['ids_incidents', 'idx_idsi_status', 'status, created_at'],
        // 1.224.3: opruimen en dagtotalen op tijd (anders elk uur de hele tabel doorlopen, met sloten)
        ['results', 'idx_results_time', 'created_at'],
        ['status_changes', 'idx_sc_time', 'created_at'],
    ];

    /** Kolommen van latere versies; werkt op MariaDB én MySQL (geen ADD COLUMN IF NOT EXISTS). */
    private const COLUMNS = [
        ['hosts', 'parent_id', 'INT UNSIGNED NULL AFTER mode'],
        ['hosts', 'maintenance_until', 'DATETIME NULL'],
        ['hosts', 'maintenance_reason', 'VARCHAR(200) NULL'],
        ['checks', 'maintenance_until', 'DATETIME NULL'],
        ['checks', 'maintenance_reason', 'VARCHAR(200) NULL'],
        ['checks', 'suppressed_by', 'INT UNSIGNED NULL'],
        ['alerts', 'webhook_ok', 'TINYINT(1) NULL'],
        ['alerts', 'kind', "VARCHAR(16) NOT NULL DEFAULT 'notify'"],
        ['checks', 'problem_since', 'DATETIME NULL'],
        ['checks', 'acked_at', 'DATETIME NULL'],
        ['checks', 'acked_by', 'VARCHAR(64) NULL'],
        ['checks', 'ack_comment', 'VARCHAR(200) NULL'],
        ['checks', 'pushover_receipt', 'VARCHAR(40) NULL'],
        ['vuln_ignore', 'until', 'DATE NULL'],
        ['incidents', 'ip', 'VARCHAR(45) NULL'],     // 1.144.0: om IDS-meldingen samen te voegen
        ['incidents', 'kind', 'VARCHAR(30) NULL'],   // 1.141.0: geaccepteerd tot (daarna telt de kwetsbaarheid weer mee)
        ['hosts', 'agent_ip', 'VARCHAR(45) NULL'],
        ['hosts', 'agent_version', 'VARCHAR(20) NULL'],
        ['users', 'totp_secret', 'VARCHAR(64) NULL'],
        ['users', 'totp_last_step', 'BIGINT NULL'],
        ['users', 'last_login', 'DATETIME NULL'],
        ['checks', 'verify_ssl', 'TINYINT(1) NOT NULL DEFAULT 1'],
        ['alerts', 'email_ok', 'TINYINT(1) NULL'],
        ['checks', 'metric', 'VARCHAR(16) NULL'],   // container: status | cpu | mem | disk
        ['checks', 'options', 'TEXT NULL'],  // JSON, bv. service: diepere controle en extra test (1.247.3: TEXT, was VARCHAR(500))
        ['checks', 'maintenance_auto', 'TINYINT(1) NOT NULL DEFAULT 0'],  // onderhoud automatisch gezet na herhaalde meldingen
        ['users', 'role', "VARCHAR(10) NOT NULL DEFAULT 'admin'"],   // admin | user | readonly (bestaande accounts: admin)
        ['results', 'vals', 'VARCHAR(255) NULL'],          // container: CPU, RAM en disk van één meting (JSON)
        ['checks', 'notify', 'VARCHAR(1000) NULL'],        // eigen meldregels (JSON), anders de algemene
        ['checks', 'status_since', 'DATETIME NULL'],       // sinds wanneer de huidige status geldt (voor "na X minuten")
        ['checks', 'flapping_since', 'DATETIME NULL'],     // anti-flapping: check wisselt steeds van status
        ['checks', 'flap_notified', 'VARCHAR(20) NULL'],   // statussen die tijdens het flapperen al gemeld zijn
        ['checks', 'command', 'TEXT NULL'],                // commando-check: JSON met cmd, expect, match, timeout, fail
        ['alerts', 'host_id', 'INT UNSIGNED NULL'],        // logins/sudo: van welke server (er hoort geen check bij)
        ['alerts', 'detail', 'TEXT NULL'],                 // logins/sudo: wie, wat, IP (JSON)
        ['hosts', 'commands', 'VARCHAR(10) NULL'],        // commando's op deze agent: off/nobody/root, NULL = algemene instelling
        ['checks', 'quiet', 'VARCHAR(1000) NULL'],         // stille uren voor deze check (JSON: mode global/own/never), anders algemeen
        ['checks', 'quiet_held', 'TINYINT NULL'],          // meldingen tegengehouden door stille uren: status die de gebruiker het laatst kreeg
        ['checks', 'flap_ended_at', 'DATETIME NULL'],      // weer stabiel: wisselingen van daarvoor tellen niet meer mee
        ['trusted_devices', 'last_how', 'VARCHAR(20) NULL'],     // 1.279.0: hoe er het laatst is ingelogd op dit apparaat (password, 2fa, passkey)
        ['trusted_devices', 'last_login', 'DATETIME NULL'],      // 1.279.0: wanneer
        ['checks', 'flap_last_start', 'DATETIME NULL'],    // 1.278.0: begin van het laatste flappen (voor "flapte vandaag")
        ['checks', 'flap_changes', 'SMALLINT UNSIGNED NULL'],   // 1.278.0: aantal wisselingen tijdens het laatste flappen
        // Omgekeerde status: slaagt de check, dan deze status (NULL = normaal); mislukt hij, dan reverse_fail
        ['checks', 'reverse_ok', 'TINYINT NULL'],
        ['checks', 'reverse_fail', 'TINYINT NULL'],
        // IDS: bestanden bewaken (extra paden per server, JSON) en wat de agent daarvan meldt
        ['hosts', 'ids_fim', 'TEXT NULL'],
        ['hosts', 'agent_tick', 'SMALLINT UNSIGNED NULL'],   // hoe vaak de agent rapporteert (s); NULL = algemene instelling
        ['hosts', 'realtime', 'TINYINT(1) NOT NULL DEFAULT 0'],   // realtime-watcher aan (logins, services, bestanden direct)
        ['hosts', 'snmp', 'TEXT NULL'],   // SNMP: versie, poort, community of v3-gebruiker (JSON); NULL = uit
        // Melden na N mislukte checks: hoe vaak achter elkaar dezelfde status, en per check een eigen N (NULL = algemeen)
        ['checks', 'status_streak', 'INT UNSIGNED NOT NULL DEFAULT 0'],
        ['checks', 'notify_fails', 'SMALLINT UNSIGNED NULL'],
        // 1.185.0: status pas na N controles achter elkaar (NULL = algemeen), en de telling van de status die nog bevestigd moet worden
        ['checks', 'confirm_fails', 'SMALLINT UNSIGNED NULL'],
        ['checks', 'confirm_ok', 'SMALLINT UNSIGNED NULL'],
        ['checks', 'pend_status', 'TINYINT NULL'],
        ['checks', 'pend_count', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0'],
        // 1.188.0: waar de tellerstand van een apparaat vandaan komt (unifi, snmp of agent)
        ['net_counters', 'src', "VARCHAR(8) NOT NULL DEFAULT 'unifi'"],
        // 1.189.0: stille uren per server (profiel of nooit) en "Nu stil" bij een server of check
        ['hosts', 'quiet', 'VARCHAR(20) NULL'],
        ['hosts', 'quiet_until', 'DATETIME NULL'],
        ['checks', 'quiet_until', 'DATETIME NULL'],
        // Info-meldingen: per server uit te zetten voor agent-updates (1 = volgt de algemene info-regel)
        ['hosts', 'info_agent', 'TINYINT(1) NOT NULL DEFAULT 1'],
        ['hosts', 'os', 'VARCHAR(10) NULL'],   // 1.313.0: windows of linux (uit het rapport van de agent)
        ['hosts', 'go_want', 'TINYINT(1) NOT NULL DEFAULT 0'],   // 1.344.0: de Go-agent mag het werk overnemen (per server)
        // Info-check: geeft alleen info-meldingen, telt nooit als storing
        ['checks', 'info_only', 'TINYINT(1) NOT NULL DEFAULT 0'],
        // 1.334.0: Zelf instellen: mag RzSense deze check zelf aanpassen, wanneer deed hij dat het laatst, en sinds wanneer niet meer
        ['checks', 'self_tune', 'TINYINT(1) NOT NULL DEFAULT 1'],
        ['checks', 'self_tuned_at', 'DATETIME NULL'],
        ['checks', 'self_off_at', 'DATETIME NULL'],
        ['change_log', 'auto', 'TINYINT(1) NOT NULL DEFAULT 0'],   // een aanpassing van RzSense zelf (terugdraaien = die check zelf instellen)
        // Kwetsbaarheden: pakketten bijwerken via de agent (opdracht als JSON, en de uitkomst)
        ['hosts', 'vuln_upgrade_req', 'TEXT NULL'],
        ['hosts', 'vuln_upgrade_status', 'TEXT NULL'],
        // API-sleutels: rechten (read, ids_read, ids_block, checks), alleen vanaf (IP's/netwerken), geldig tot
        ['api_keys', 'rights', "VARCHAR(60) NOT NULL DEFAULT 'read'"],
        ['api_keys', 'allow_from', 'VARCHAR(500) NULL'],
        ['api_keys', 'expires_at', 'DATETIME NULL'],
        ['api_keys', 'created_by', 'VARCHAR(100) NULL'],
        ['ids_state', 'fim_epoch', 'INT UNSIGNED NULL'],     // verandert bij een nieuwe basismeting: agent stuurt dan alles opnieuw
        ['ids_state', 'fim_count', 'INT UNSIGNED NULL'],
        ['ids_state', 'fim_cand', 'VARCHAR(1000) NULL'],     // voorstellen die op de server bestaan (/usr/local/bin, /var/www…)
        ['users', 'email', 'VARCHAR(190) NULL'],
        ['users', 'reserve_login', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['hosts', 'agent_poll', 'DATETIME NULL'],
        ['hosts', 'go_no', 'DATETIME NULL'],           // 1.406.0: de gebruiker koos voor deze server de bash-agent (niet automatisch overstappen)
        ['hosts', 'go_since', 'DATETIME NULL'],         // 1.381.0: sinds wanneer de Go-agent het werk doet (de bedenktijd begint hier)
        ['hosts', 'go_solo', 'DATETIME NULL'],          // 1.381.0: sinds wanneer de Go-agent zelfstandig is (geen bash-agent meer)
        ['hosts', 'go_cleanup_req', 'DATETIME NULL'],   // 1.381.0: opruimen van de bash-agent gevraagd (de knop)   // 1.378.0: wanneer de Go-agent het laatst snel vroeg of er iets klaarstond   // 1.371.0: mag inloggen op de reserve-RzSense         // voor "wachtwoord vergeten"
        ['users', 'pw_changed_at', 'DATETIME NULL'],     // sessies van vóór dit moment worden uitgelogd
        ['users', 'lang', 'VARCHAR(5) NULL'],            // taal van de interface (nl/en); NULL = die van de browser
        // Agent bijwerken vanuit RzSense: gevraagd (knop), naar de agent gestuurd, uitkomst, en hoe de agent dat kan
        ['hosts', 'agent_update_req', 'DATETIME NULL'],
        ['hosts', 'agent_update_sent', 'DATETIME NULL'],
        ['hosts', 'agent_update_status', 'VARCHAR(255) NULL'],
        ['hosts', 'agent_update_via', 'VARCHAR(16) NULL'],   // systemd | direct | off | ha | none (null = oude agent)
        // Tellers op de tabs: wanneer de gebruiker het Dashboard en de Meldingen voor het laatst zag
        ['users', 'seen_dashboard', 'DATETIME NULL'],
        ['users', 'seen_alerts', 'DATETIME NULL'],
        // Versleuteling per agent: NULL = algemene instelling, of on / required / off; en of het laatste rapport versleuteld was
        ['hosts', 'enc', 'VARCHAR(10) NULL'],
        ['hosts', 'enc_seen', 'TINYINT NULL'],
        ['alerts', 'ip', 'VARCHAR(45) NULL'],   // geweigerde verbinding of login: vanaf welk IP (voor ⛔ blokkeren)
        // Inlogbeveiliging: account geblokkeerd na te veel mislukte pogingen (tot locked_until, NULL = tot een beheerder deblokkeert)
        ['users', 'locked_at', 'DATETIME NULL'],
        ['users', 'locked_until', 'DATETIME NULL'],
        ['users', 'locked_ip', 'VARCHAR(45) NULL'],
        ['security_fails', 'user', 'VARCHAR(64) NULL'],
        ['rz_blocks', 'until', 'DATETIME NULL'],                     // automatische blokkade: tot wanneer (NULL = blijvend)
        ['rz_blocks', 'auto', 'TINYINT(1) NOT NULL DEFAULT 0'],      // door de inlogbeveiliging gezet
        // Beveiligde verbinding (1.64.0): een eigen sleutel per agent (kenmerk = AgentCrypto::keyId), de vorige nog 24 uur geldig
        ['hosts', 'agent_key', 'VARCHAR(64) NULL'],
        ['hosts', 'agent_key_id', 'CHAR(16) NULL'],
        ['hosts', 'agent_key_at', 'DATETIME NULL'],                  // wanneer de huidige sleutel is gemaakt (vernieuwen na X dagen)
        ['hosts', 'agent_key_seen', 'TINYINT NULL'],                 // 1 = de agent gebruikt zijn eigen sleutel (dan geldt een token alleen niet meer)
        ['hosts', 'agent_key_old', 'VARCHAR(64) NULL'],
        ['hosts', 'agent_key_old_id', 'CHAR(16) NULL'],
        ['hosts', 'agent_key_old_until', 'DATETIME NULL'],
        ['hosts', 'pair_key', 'VARCHAR(64) NULL'],                   // koppelcode (afgeleide sleutel), eenmalig en kort geldig
        ['hosts', 'pair_until', 'DATETIME NULL'],
        ['hosts', 'agent_ips', 'VARCHAR(255) NULL'],                 // toegestane IP-adressen van de agent (spatie-gescheiden)
        ['hosts', 'agent_ip_new', 'VARCHAR(45) NULL'],               // geweigerd: nieuw IP-adres, wacht op toestemming
        ['hosts', 'agent_ip_new_at', 'DATETIME NULL'],
        // Per server (1.65.0): certificaat vastzetten en vast IP-adres; NULL = algemene instelling, of on / off
        ['hosts', 'pin_mode', 'VARCHAR(3) NULL'],
        ['hosts', 'ip_lock', 'VARCHAR(3) NULL'],
        // 1.68.0: onthouden apparaat dat met 2FA is aangemaakt (van buiten je interne netwerken alleen dan geldig)
        ['remember_tokens', 'mfa', 'TINYINT(1) NOT NULL DEFAULT 0'],
        // 1.69.0: per account alleen vanaf de interne netwerken (noodaccount), datalek-controle (nieuwe accounts: aan),
        // en het resultaat van de wachtwoordcontrole (aantal keer gelekt; verplicht een nieuw kiezen)
        ['users', 'local_only', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['users', 'hibp', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['users', 'pw_pwned', 'INT UNSIGNED NULL'],
        ['users', 'pw_pwned_at', 'DATETIME NULL'],
        ['users', 'pw_must_change', 'TINYINT(1) NOT NULL DEFAULT 0'],
        // 1.327.0: Toegang aanvragen (knop op de 403-pagina van de proxy): de gegevens van het apparaat en of de aanvrager zelf vroeg
        ['device_requests', 'hostname', 'VARCHAR(255) NULL'],
        ['device_requests', 'info', 'TEXT NULL'],
        ['device_requests', 'asked', 'TINYINT(1) NOT NULL DEFAULT 0'],
        // 1.70.0: welke vingerafdruk van het certificaat deze agent het laatst kreeg (versleuteld), en wanneer
        ['hosts', 'agent_pin_sent', 'VARCHAR(64) NULL'],
        ['hosts', 'agent_pin_sent_at', 'DATETIME NULL'],
        // 1.71.0: voorkeuren per gebruiker (JSON): bij openen alles dicht of slim, filters per pagina, opgeslagen filters
        ['users', 'prefs', 'MEDIUMTEXT NULL'],
        // 1.72.0: adres van RzSense zoals de agent het gebruikt (en zijn reserve-adres), een gevraagde overstap met de
        // uitkomst, hoe hij verbond (http, https, https via de proxy), sinds wanneer via het reserve-adres, en per
        // server "alleen via https" (NULL = algemene instelling, of on / off)
        ['hosts', 'agent_url', 'VARCHAR(255) NULL'],
        ['hosts', 'agent_url_fb', 'VARCHAR(255) NULL'],
        ['hosts', 'agent_url_want', 'VARCHAR(255) NULL'],
        ['hosts', 'agent_url_want_fb', 'VARCHAR(255) NULL'],
        ['hosts', 'agent_url_status', 'VARCHAR(255) NULL'],
        ['hosts', 'agent_url_at', 'DATETIME NULL'],
        ['hosts', 'agent_conn', 'VARCHAR(8) NULL'],
        ['hosts', 'agent_fb_at', 'DATETIME NULL'],
        ['hosts', 'agent_fb_notified', 'DATETIME NULL'],
        ['ids_state', 'decoy_state', 'VARCHAR(100) NULL'],
        ['ids_state', 'kev_at', 'DATETIME NULL'],              // 1.82.0: laatste controle open poorten + KEV
        ['ids_incidents', 'cc', 'CHAR(2) NULL'],                // 1.82.0: land van het IP
        ['ids_blocks', 'cc', 'CHAR(2) NULL'],   // 1.81.0: waarom de honeypot-poort hier niet werkt (bv. in gebruik)   // 1.78.0: wanneer de samengevatte ⚠️-melding over het reserve-adres ging
        ['ids_blocks', 'decoy_user', 'VARCHAR(64) NULL'],   // 1.83.0: geblokkeerd om deze honeypot-naam
        ['users', 'locked_reason', 'VARCHAR(200) NULL'],     // 1.83.0: waarom het account geblokkeerd is
        // 1.88.0: server isoleren (tot wanneer, door wie, welk IP van de beheerder mag erbij, stand bij de agent)
        ['hosts', 'isolate_until', 'DATETIME NULL'],
        ['hosts', 'isolate_by', 'VARCHAR(64) NULL'],
        ['hosts', 'isolate_allow', 'VARCHAR(255) NULL'],
        ['hosts', 'isolate_state', 'VARCHAR(255) NULL'],
        ['hosts', 'isolate_reason', 'VARCHAR(255) NULL'],   // 1.172.0: waarom (incident, regel of keten), voor de banner
        ['hosts', 'isolate_at', 'DATETIME NULL'],           // 1.172.0: sinds wanneer
        ['checks', 'template_item_id', 'INT UNSIGNED NULL'],     // uit welk sjabloon deze check komt (1.94.0)
        ['checks', 'tpl_override', 'TINYINT(1) NOT NULL DEFAULT 0'],   // per server aangepast: gaat niet meer mee met het sjabloon
        ['hosts', 'discover_ignore', 'TEXT NULL'],
        ['checks', 'run_ms', 'INT UNSIGNED NULL'],              // hoe lang de laatste uitvoering duurde (1.96.0)
        ['hosts', 'agent_busy', 'DATETIME NULL'],              // 1.137.0: agent meldt "bezig" sinds (hartslag tijdens een lange run)
        ['checks', 'proc_start', 'INT UNSIGNED NULL'],           // proces-check: start van het oudste proces (herstart zien, 1.98.0)
        ['hosts', 'certscan_req', 'INT UNSIGNED NOT NULL DEFAULT 0'],   // "🔄 Opnieuw zoeken" naar certificaten (1.98.0)
        ['hosts', 'agent_beats', 'VARCHAR(400) NULL'],           // laatste contactmomenten van de agent (unix-tijden, 1.99.0)
        ['hosts', 'agent_url_pin', 'VARCHAR(200) NULL'],   // 1.78.0: hoe de agent zijn adres controleert ("-" of sha256//…)
        ['hosts', 'agent_url_fb_pin', 'VARCHAR(200) NULL'],
        ['hosts', 'agent_https', 'VARCHAR(3) NULL'],
        ['checks', 'hb_token', 'CHAR(32) NULL'],      // geheime URL van een heartbeat-check (1.77.0)
        ['hosts', 'kind', 'VARCHAR(16) NULL'],        // soort apparaat, zelf gekozen (1.75.0); NULL = herkend
        ['hosts', 'kind_auto', 'VARCHAR(16) NULL'],   // soort apparaat, herkend via de agent of SNMP
        ['net_devices', 'blocked', 'TEXT NULL'],
        ['hosts', 'pve_cluster', 'VARCHAR(64) NULL'],   // Proxmox: losse nodes samen als cluster aangemerkt (1.105.0)      // geweerd van het netwerk (1.104.0): wanneer, tot wanneer, via wat
        // 1.107.0: slimme drempels (Smart). Bestaande checks blijven handmatig; daarna wordt de standaard 'auto' (zie migrate)
        ['checks', 'thresh_mode', "VARCHAR(8) NOT NULL DEFAULT 'manual'"],
        ['checks', 'guard_threshold', 'DOUBLE NULL'],     // vangnet: vanaf hier altijd CRITICAL
        ['checks', 'smart_sens', 'VARCHAR(6) NULL'],      // gevoeligheid; NULL = de standaard
        ['check_smart', 'auto_at', 'DATETIME NULL'],   // 1.156.0: wanneer RzSense deze check zelf naar slim omzette (één keer)
        ['checks', 'heal', 'VARCHAR(80) NULL'],           // zelf herstellen: restart, of cmd:<naam> uit heal.d op de server
        ['checks', 'heal_state', 'VARCHAR(40) NULL'],     // herstelcommando: req:/sent:/done:<unix-tijd>
        ['hosts', 'watchdog', 'TINYINT(1) NOT NULL DEFAULT 0'],   // 🐕 deze agent bewaakt RzSense
        ['hosts', 'watchdog_min', 'SMALLINT UNSIGNED NULL'],      // na hoeveel minuten melden (NULL = 5)
        // 1.108.0: slim, deel 2
        ['checks', 'escalated', 'TINYINT UNSIGNED NOT NULL DEFAULT 0'],   // escalatie: al een stap hoger gemeld voor deze storing
        ['checks', 'anom_streak', 'TINYINT UNSIGNED NOT NULL DEFAULT 0'], // afwijking: zoveel metingen achter elkaar
        // 1.110.0: endpoint-bewaking per server aan/uit, en wat de sensoren melden (auditd, inotify, containers)
        ['hosts', 'edr_on', 'TINYINT(1) NOT NULL DEFAULT 1'],
        ['hosts', 'edr_info', 'TEXT NULL'],
        ['hosts', 'edr_at', 'DATETIME NULL'],
        ['hosts', 'edr_learn_from', 'DATETIME NULL'],
        ['edr_events', 'own', 'VARCHAR(10) NULL'],
        ['ids_incidents', 'mode', 'CHAR(1) NULL'],
        // 1.149.0: aanvalskaart: poort, protocol, dienst en richting (i = inkomend, o = uitgaand); NULL = afgeleid bij het lezen
        ['ids_incidents', 'dport', 'SMALLINT UNSIGNED NULL'],
        ['ids_incidents', 'proto', 'VARCHAR(8) NULL'],
        ['ids_incidents', 'service', 'VARCHAR(30) NULL'],
        ['ids_incidents', 'dir', 'CHAR(1) NULL'],
        // 1.131.0: trend van een disk (procent per dag), hooguit eens per half uur opnieuw berekend
        ['checks', 'trend_per_day', 'DOUBLE NULL'],
        ['checks', 'trend_at', 'DATETIME NULL'],
        // 1.169.0: eigen groep van een server (bv. Thuis, Kantoor), voor Monitoring → Beschikbaarheid; NULL = geen
        ['hosts', 'grp', 'VARCHAR(60) NULL'],
        // 1.171.0: AI-advies: openstaande diagnose voor de agent (id <tab> soort <tab> doel), en een herstelactie uit een advies
        ['hosts', 'ai_diag', 'VARCHAR(255) NULL'],
        ['checks', 'ai_exec', 'VARCHAR(80) NULL'],
        ['checks', 'ai_exec_at', 'DATETIME NULL'],
        // 1.173.0: AI-advies: kosten, opmerking (bv. via Ollama), feedback (hielp / loste het op) en het oordeel bij een IDS-beoordeling
        ['ai_advice', 'cost', 'DECIMAL(12,6) NULL'],
        ['ai_advice', 'note', 'VARCHAR(255) NULL'],
        ['ai_advice', 'rating', 'TINYINT NULL'],
        ['ai_advice', 'solved', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['ai_advice', 'fb_by', 'VARCHAR(64) NULL'],
        ['ai_advice', 'fb_at', 'DATETIME NULL'],
        ['ai_advice', 'verdict', 'VARCHAR(12) NULL'],
        ['hosts', 'truenas_fw', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['hosts', 'ransom_paths', 'TEXT NULL'],                            // 1.228.0: ransomware: bewaakte mappen (JSON)
        ['hosts', 'ransom_snap', 'TINYINT(1) NOT NULL DEFAULT 1'],         // snapshot bij een sterk signaal
        ['hosts', 'ransom_kill', 'TINYINT(1) NOT NULL DEFAULT 0'],         // schrijvende processen stoppen (standaard uit)
        ['hosts', 'ransom_canary', 'TINYINT(1) NOT NULL DEFAULT 1'],       // lokaasbestanden   // 1.174.0: IDS mag op deze TrueNAS blokkeren (standaard uit)
        ['hosts', 'appctl', 'TINYINT(1) NOT NULL DEFAULT 1'],             // 1.229.0: programma's bijhouden (agent 1.91.0)
        ['hosts', 'appctl_kill', 'TINYINT(1) NOT NULL DEFAULT 0'],        // geblokkeerde programma's stoppen (standaard uit)
        ['hosts', 'appctl_since', 'DATETIME NULL'],                       // eerste rapport: begin van de leerperiode
        ['hosts', 'ioc_req', 'TEXT NULL'],                                // 1.229.0: openstaande jacht voor de agent (JSON)
        ['hosts', 'patch_mode', "VARCHAR(8) NOT NULL DEFAULT 'manual'"],   // 1.230.0: updates: manual | window | auto
        ['hosts', 'patch_scope', "VARCHAR(8) NOT NULL DEFAULT 'security'"],   // security | all
        ['hosts', 'patch_snap', 'TINYINT(1) NOT NULL DEFAULT 1'],         // eerst een snapshot
        ['hosts', 'patch_time', "CHAR(5) NOT NULL DEFAULT '03:30'"],      // tijd bij auto
        ['hosts', 'patch_last', 'DATETIME NULL'],                         // laatst (automatisch) gevraagd
        ['hosts', 'patch_ha_req', 'TEXT NULL'],                           // openstaande opdracht voor Home Assistant (JSON)
        ['incidents', 'nis2', 'TINYINT(1) NOT NULL DEFAULT 0'],           // 1.232.0: significant incident (NIS2-meldplicht)
        ['incidents', 'nis2_at', 'DATETIME NULL'],                        // sinds wanneer bekend (begin van de termijnen)
        ['incidents', 'nis2_warn', 'DATETIME NULL'],                      // vroegtijdige waarschuwing verstuurd (24 uur)
        ['incidents', 'nis2_notify', 'DATETIME NULL'],                    // incidentmelding verstuurd (72 uur)
        ['incidents', 'nis2_final', 'DATETIME NULL'],                     // eindverslag verstuurd (een maand)
        ['checks', 'cstate', 'VARCHAR(10) NULL'],
        ['checks', 'path_sum', 'VARCHAR(255) NULL'],   // 1.177.0: pad-check in het kort (bolletjes per hop, ms, Mbit/s) voor de tegels
        ['hosts', 'logs_interval', 'SMALLINT UNSIGNED NULL'],   // 1.210.0: logs versturen elke … minuten (leeg = de algemene instelling)
        ['alerts', 'seen_at', 'DATETIME NULL'],         // 1.208.0: open storing bekeken (de golf op de meldingenpagina stopt voor iedereen)
        ['alerts', 'seen_by', 'VARCHAR(100) NULL'],
        ['alerts', 'log_watch', 'VARCHAR(24) NULL'],
        ['hosts', 'logscan_req', 'INT UNSIGNED NOT NULL DEFAULT 0'],   // 1.213.0: "🔄 Opnieuw zoeken" naar logs op de server    // 1.212.0: melding van een vaste zoekactie op de logs ("zoekactie:server")
        ['hosts', 'log_dirs', "VARCHAR(1000) NOT NULL DEFAULT ''"],   // 1.251.0: extra logmappen voor deze server (agent: alleen binnen LOG_DIRS_MAX)
        ['hosts', 'logbrowse_req', 'INT UNSIGNED NOT NULL DEFAULT 0'],   // 1.251.0: map doorbladeren (teller)
        ['hosts', 'logbrowse_path', "VARCHAR(300) NOT NULL DEFAULT ''"],
        ['hosts', 'proxy_role', 'TINYINT(1) NOT NULL DEFAULT 0'],   // 1.254.0: deze server is de reverse proxy (agent 1.97.0)
        ['proxy_sites', 'waf', "ENUM('inherit','detect','off') NOT NULL DEFAULT 'inherit'"],   // 1.255.0: WAF per site (standaard = de slider)
        ['proxy_sites', 'source', "ENUM('user','ai') NOT NULL DEFAULT 'user'"],   // 1.256.0: zelf ingesteld of door het AI-advies
        ['proxy_sites', 'devices', 'TINYINT(1) NOT NULL DEFAULT 0'],   // 1.274.0: toegestane apparaten mogen er van buiten bij
        ['proxy_sites', 'ai_reason', "VARCHAR(300) NOT NULL DEFAULT ''"],
        ['proxy_sites', 'waf_except', "VARCHAR(1000) NOT NULL DEFAULT ''"],   // 1.255.0: regels die voor deze site normaal zijn
        ['hosts', 'iperf_ok', 'TINYINT(1) NOT NULL DEFAULT 1'],
        ['weblog_state', 'kind', 'VARCHAR(16) NULL'],       // 1.222.0: soort reverse proxy (swag, npm, nginx; agent 1.86.0)
        ['weblog_state', 'ctr', 'VARCHAR(64) NULL'],        // 1.222.0: container van de proxy
        ['weblog_state', 'full', 'TINYINT(1) NOT NULL DEFAULT 0'],   // 1.222.0: de log heeft de site en de dienst
        ['ids_incidents', 'wpath', 'VARCHAR(1500) NULL'],
        ['ids_incidents', 'tri_v', 'VARCHAR(10) NULL'],     // 1.223.0: oordeel (benign, suspect, real)
        ['ids_incidents', 'tri_src', 'CHAR(1) NULL'],       // u = jij, r = regel, h = eerder oordeel, a = AI
        ['ids_incidents', 'tri_why', 'VARCHAR(255) NULL'],
        ['ids_incidents', 'tri_fp', 'CHAR(16) NULL'],
        ['ids_incidents', 'tri_at', 'DATETIME NULL'],
        // 1.282.0: relays (RzSense Relay in een ander netwerk) en netwerken
        ['hosts', 'relay_on', 'TINYINT(1) NOT NULL DEFAULT 0'],          // deze server is een relay (de relay-container meldt zich zo)
        ['hosts', 'relay_url', 'VARCHAR(255) NULL'],                     // adres waarop de agents achter de relay hem bereiken
        ['hosts', 'relay_port', 'SMALLINT UNSIGNED NULL'],               // poort van de relay (leeg = 8444)
        ['hosts', 'relay_via', 'INT UNSIGNED NULL'],                     // deze agent kwam het laatst binnen via deze relay
        ['hosts', 'relay_via_at', 'DATETIME NULL'],
        ['hosts', 'relay_direct_url', 'VARCHAR(255) NULL'],              // adres van vóór de overstap naar een relay (om terug te gaan)
        ['hosts', 'net_id', 'INT UNSIGNED NULL'],                        // netwerk (relay_networks); leeg = vanzelf op IP-adres
        ['alerts', 'chat_ok', 'TINYINT(1) NULL'],                        // 1.284.0: Discord/Slack/Teams (null = niet gebruikt)
        ['hosts', 'relay_of', 'INT UNSIGNED NULL'],                      // 1.283.0: losse relay-agent op deze server (hosts.id van die server)
        ['relay_networks', 'relay_checks', 'TINYINT(1) NOT NULL DEFAULT 0'],   // 1.289.0: ping, TCP en HTTP van dit netwerk door de relay
        ['agent_gaps', 'reason', 'VARCHAR(300) NULL'],                       // 1.291.0: waarom de agent stil was (uit het eerste rapport erna)
        // 1.292.0: RzSense haalt op bij de relay (DMZ): de relay belt nooit zelf naar RzSense
        ['hosts', 'relay_pull', 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['hosts', 'relay_pull_url', 'VARCHAR(255) NULL'],                // waar RzSense ophaalt, bv. https://10.0.5.10:8445
        ['hosts', 'relay_pull_key', 'CHAR(64) NULL'],                    // gedeelde sleutel (HMAC) tussen RzSense en de relay
        ['hosts', 'relay_pull_every', 'SMALLINT UNSIGNED NULL'],         // seconden tussen twee keer ophalen (leeg = 15)
        ['hosts', 'relay_pull_pin', 'VARCHAR(60) NULL'],                 // vingerafdruk van het certificaat van de relay
        ['hosts', 'relay_pull_at', 'DATETIME NULL'],                     // laatst gelukt
        ['hosts', 'relay_pull_try', 'DATETIME NULL'],                    // laatst geprobeerd
        ['hosts', 'relay_pull_err', 'VARCHAR(255) NULL'],
        ['hosts', 'relay_kind', 'VARCHAR(10) NULL'],
        ['hosts', 'agent_conf', 'TEXT NULL'],                            // 1.401.0: instellingen van de agent vanuit RzSense (AgentConf)
        ['checks', 'ack_status', 'TINYINT NULL'],                         // 1.420.0: status bij het bevestigen (erger = bevestiging vervalt)
        ['webpush_subs', 'what', "VARCHAR(8) NOT NULL DEFAULT 'all'"],   // 1.301.0: wat dit apparaat krijgt (all, crit, ids)                     // 1.283.0: container of agent   // 1.222.0: pad van een webaanval (sites en diensten, JSON)   // 1.177.0: mag doorvoertest (iperf3) ontvangen   // 1.176.0: containerstatus running/failed/stopped/paused (voor het label)
    ];

    private static function migrate(PDO $pdo): void
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $st->execute(['users', 'lang']);
        $hadLang = (int) $st->fetchColumn() > 0;
        foreach (self::COLUMNS as [$table, $column, $definition]) {
            $st->execute([$table, $column]);
            if (!(int) $st->fetchColumn()) {
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
            }
        }
        // 1.217.0: indexen die later nodig bleken (bv. open IDS-incidenten snel vinden)
        foreach (self::INDEXES as [$table, $name, $cols]) {
            $ix = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
            $ix->execute([$table, $name]);
            if (!(int) $ix->fetchColumn()) {
                $pdo->exec("ALTER TABLE `$table` ADD INDEX `$name` ($cols)");
            }
        }
        if (!$hadLang) {
            $pdo->exec("UPDATE users SET lang = 'nl'");   // users.lang net toegevoegd: bestaande accounts blijven Nederlands
        }
        // 1.247.3: checks.options was VARCHAR(500); de opgeslagen uitkomst van bv. e-mailbeveiliging past daar niet altijd in
        $len = $pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checks' AND COLUMN_NAME = 'options'")->fetchColumn();
        if ($len !== false && $len !== null && (int) $len < 65535) {
            $pdo->exec('ALTER TABLE checks MODIFY COLUMN options TEXT NULL');
        }
        // 1.273.0: proxy_sites.rate kent ook 'app' (ruim, voor apps met een mobiele app)
        $enum = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'proxy_sites' AND COLUMN_NAME = 'rate'")->fetchColumn();
        if (is_string($enum) && !str_contains($enum, "'app'")) {
            $pdo->exec("ALTER TABLE proxy_sites MODIFY COLUMN rate ENUM('off','normal','strict','app') NOT NULL DEFAULT 'normal'");
        }
        // 1.107.0: nieuwe checks (elke manier van toevoegen) beginnen op 'auto': bij de eerste run de standaard drempelmodus
        $pdo->exec("ALTER TABLE checks ALTER COLUMN thresh_mode SET DEFAULT 'auto'");
        self::mergeContainerChecks($pdo);
        Whitelist::migrate($pdo);
        NotifyRules::migrate($pdo);
        self::moveAccessLog($pdo);
        self::swagToWeb($pdo);
        self::redactWebPaths($pdo);
        self::closeAgentSelf($pdo);
        self::dropRzSelf($pdo);
        self::redactCmdSecrets($pdo);
        Triage::migrate($pdo);   // 1.223.0: eerdere AI-oordelen bij de incidenten
        AgentAudit::migrateServiceChecks($pdo);
        self::auditToActionLog($pdo);
    }

    /** 1.235.0: het oude actielogboek (audit_log) in het gewone Logboek (host_actions, onderdeel "admin") en de tabel weg */
    private static function auditToActionLog(PDO $pdo): void
    {
        if (!$pdo->query("SHOW TABLES LIKE 'audit_log'")->fetchColumn()) {
            return;
        }
        $pdo->exec("INSERT INTO host_actions (host_id, at, source, module, action, detail, ok, username, ip)
                    SELECT NULL, created_at, 'user', 'admin', LEFT(action, 80), LEFT(COALESCE(detail, ''), 1000), NULL, LEFT(username, 64), COALESCE(ip, '') FROM audit_log");
        $pdo->exec('DROP TABLE audit_log');
    }

    /**
     * 1.222.1: tokens en wachtwoorden in adressen uit de weblogs weglakken in wat al bewaard is (incidenten, blokkades,
     * meldingen, aanvallen per site). Alleen rijen waar nog een onbedekte waarde staat; daarna doet het niets meer.
     */
    private static function redactWebPaths(PDO $pdo): void
    {
        $re = "[?&;](" . str_replace(['(?:', '[a-z_]*'], ['(', '[a-z_]*'], Inspect::SECRET_PARAMS) . ")=[^*&;# ]";
        $jobs = [['ids_incidents', 'id', ['title', 'detail'], "type IN ('web_attack', 'web_payload')"], ['ids_blocks', 'id', ['reason'], '1'],
            ['rz_blocks', 'id', ['reason'], '1'], ['block_log', 'id', ['reason'], '1'], ['alerts', 'id', ['title', 'message'], "kind = 'ids'"]];
        foreach ($jobs as [$t, $pk, $cols, $where]) {
            $cond = implode(' OR ', array_map(static fn($c) => "`$c` REGEXP ?", $cols));
            $st = $pdo->prepare("SELECT `$pk`, `" . implode('`, `', $cols) . "` FROM `$t` WHERE ($where) AND ($cond) LIMIT 5000");
            $st->execute(array_fill(0, count($cols), $re));
            $up = $pdo->prepare("UPDATE `$t` SET " . implode(', ', array_map(static fn($c) => "`$c` = ?", $cols)) . " WHERE `$pk` = ?");
            foreach ($st->fetchAll() as $r) {
                $up->execute([...array_map(static fn($c) => Inspect::redact((string) $r[$c]), $cols), $r[$pk]]);
            }
        }
        $st = $pdo->prepare('SELECT host_id, hour, site, ip, top FROM web_sites WHERE top REGEXP ?');
        $st->execute([$re]);
        $up = $pdo->prepare('UPDATE web_sites SET top = ? WHERE host_id = ? AND hour = ? AND site = ? AND ip = ?');
        foreach ($st->fetchAll() as $r) {
            $up->execute([Inspect::redact((string) $r['top']), $r['host_id'], $r['hour'], $r['site'], $r['ip']]);
        }
    }

    /** 1.222.2: open incidenten over de agent zelf (zijn curl naar RzSense, met het eigen kenmerk) afhandelen; vóór het weglakken */
    private static function closeAgentSelf(PDO $pdo): void
    {
        $rows = $pdo->query("SELECT i.id, i.title, i.detail, h.id AS hid, h.agent_key_id, h.agent_token FROM ids_incidents i JOIN hosts h ON h.id = i.host_id
                             WHERE i.status = 'open' AND i.detail LIKE '%X-Agent-%' LIMIT 2000")->fetchAll();
        $up = $pdo->prepare("UPDATE ids_incidents SET status = 'done', handled_by = 'RzSense', handled_at = NOW() WHERE id = ?");
        foreach ($rows as $r) {
            if (Edr::isAgentCurl(['id' => $r['hid'], 'agent_key_id' => $r['agent_key_id'], 'agent_token' => $r['agent_token']], $r['title'] . ' ' . $r['detail'])) {
                $up->execute([$r['id']]);
            }
        }
    }

    /**
     * 1.394.3: valse incidenten over RzSense zelf weghalen (het waren geen aanvallen): de opstart van de RzSense-container
     * (sed op /tmp/rzsense-le.conf, Sigma "Webshell Remote Command Execution") en de update-test van de Go-agent
     * (/usr/local/bin/.rzsense-new version, "Verborgen programma gestart"). Een nog wachtende opdracht om zo'n proces te
     * stoppen vervalt. Het bewijs gaat mee weg (ON DELETE CASCADE).
     */
    private static function dropRzSelf(PDO $pdo): void
    {
        $rows = $pdo->query("SELECT id, host_id, detail FROM ids_incidents WHERE type = 'edr' AND (
                (dkey LIKE 'rz-hidden-exec|/usr/local/bin/.rzsense-new<%' AND detail LIKE '%/usr/local/bin/.rzsense-new version%')
                OR (dkey LIKE 'c0d3734d-330f-4a03-aae2-65dacc6a8222|%' AND detail LIKE '%/tmp/rzsense-le.conf%')) LIMIT 5000")->fetchAll();
        $kill = $pdo->prepare('DELETE FROM ids_kills WHERE host_id = ? AND pid = ? AND done_at IS NULL');
        $del = $pdo->prepare('DELETE FROM ids_incidents WHERE id = ?');
        foreach ($rows as $r) {
            preg_match_all('/\b(?:proces|process) (\d+)\b/i', (string) $r['detail'], $m);
            foreach (array_unique($m[1]) as $pid) {
                $kill->execute([$r['host_id'], (int) $pid]);
            }
            $del->execute([$r['id']]);
        }
    }

    /**
     * 1.222.2: geheimen in bewaarde commando's weglakken (headers zoals X-Agent-Token en Authorization, -u gebruiker:wachtwoord):
     * gebeurtenissen van de endpoint-bewaking, incidenten en AI-verzoeken. Alleen rijen waar nog iets onbedekt staat.
     */
    private static function redactCmdSecrets(PDO $pdo): void
    {
        $re = '(X-Agent-(Token|Key|Auth)|Authorization|X-Api-Key|X-Auth-Token|Cookie)[[:space:]]*:[[:space:]]*(Bearer[[:space:]]+|Basic[[:space:]]+)?[^*[:space:]]'
            . '|(-u|--user)[[:space:]]+[^:[:space:]]+:[^*[:space:]]';
        foreach ([['edr_events', ['data']], ['ids_incidents', ['title', 'detail']], ['ai_advice', ['answer', 'diag']]] as [$t, $cols]) {
            $cond = implode(' OR ', array_map(static fn($c) => "`$c` REGEXP ?", $cols));
            $st = $pdo->prepare("SELECT id, `" . implode('`, `', $cols) . "` FROM `$t` WHERE $cond LIMIT 20000");
            $st->execute(array_fill(0, count($cols), $re));
            $up = $pdo->prepare("UPDATE `$t` SET " . implode(', ', array_map(static fn($c) => "`$c` = ?", $cols)) . ' WHERE id = ?');
            foreach ($st->fetchAll() as $r) {
                $up->execute([...array_map(static fn($c) => $r[$c] === null ? null : Inspect::redactCmd((string) $r[$c]), $cols), $r['id']]);
            }
        }
    }

    /**
     * 1.221.3: incidenten en blokkades uit de nginx-log heten "Web:" in plaats van "SWAG:" (het is de log van elke reverse
     * proxy, niet alleen SWAG). Bestaande titels en redenen omzetten; doet daarna niets meer.
     */
    private static function swagToWeb(PDO $pdo): void
    {
        $pdo->exec("UPDATE ids_incidents SET title = CONCAT('Web: ', SUBSTRING(title, 7)) WHERE type = 'web_attack' AND title LIKE 'SWAG: %'");
        foreach (['ids_blocks', 'rz_blocks', 'block_log'] as $t) {
            $pdo->exec("UPDATE `$t` SET reason = CONCAT('Web: ', SUBSTRING(reason, 7)) WHERE reason LIKE 'SWAG: %'");
        }
    }

    /** 1.38.0: logins en sudo van de pagina Meldingen (alerts) naar IDS → Toegang (access_log). Eenmalig; daarna leeg. */
    private static function moveAccessLog(PDO $pdo): void
    {
        $pdo->exec("INSERT INTO access_log (host_id, kind, type, title, message, detail, created_at)
                    SELECT a.host_id, a.kind, COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.detail, '$.type')), ''), a.title, a.message, a.detail, a.created_at
                    FROM alerts a JOIN hosts h ON h.id = a.host_id WHERE a.kind IN ('auth', 'authfail')");
        $pdo->exec("DELETE FROM alerts WHERE kind IN ('auth', 'authfail')");
    }

    /**
     * Sinds 1.23.0 is er één check per container (status + de gekozen CPU/RAM/disk). Oude losse checks
     * (metric status/cpu/mem/disk) worden per container samengevoegd. De drempels gaan mee, en de
     * geschiedenis van de losse metingen komt per minuut in results.vals van de overgebleven check.
     */
    private static function mergeContainerChecks(PDO $pdo): void
    {
        $rows = $pdo->query("SELECT * FROM checks WHERE type = 'container' AND metric IS NOT NULL
                             ORDER BY host_id, target, FIELD(metric, 'status', 'cpu', 'mem', 'disk'), id")->fetchAll(PDO::FETCH_ASSOC);
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['host_id'] . '|' . $r['target']][] = $r;
        }
        foreach ($groups as $g) {
            $find = $pdo->prepare("SELECT * FROM checks WHERE type = 'container' AND metric IS NULL AND host_id = ? AND target = ? ORDER BY id LIMIT 1");
            $find->execute([$g[0]['host_id'], $g[0]['target']]);
            $keep = $find->fetch(PDO::FETCH_ASSOC) ?: array_shift($g);
            $opts = json_decode((string) $keep['options'], true) ?: [];
            $res = $opts['res'] ?? [];
            $metricOf = static fn(array $c) => in_array($c['metric'], ['cpu', 'mem', 'disk'], true) ? $c['metric'] : null;
            $thr = static fn(array $c) => [$c['warn_threshold'] !== null ? (float) $c['warn_threshold'] : null, $c['crit_threshold'] !== null ? (float) $c['crit_threshold'] : null];

            // Eigen geschiedenis van de check die blijft
            if ($m = $metricOf($keep)) {
                $res[$m] = $thr($keep);
                $pdo->prepare("UPDATE results SET vals = JSON_OBJECT(?, value) WHERE check_id = ? AND value IS NOT NULL")->execute([$m, $keep['id']]);
            } elseif (($keep['metric'] ?? null) === 'status') {
                $pdo->prepare('UPDATE results SET value = NULL WHERE check_id = ?')->execute([$keep['id']]);   // was het aantal herstarts
            }
            $maint = [$keep['maintenance_until'], $keep['maintenance_reason']];
            foreach ($g as $o) {
                if ($m = $metricOf($o)) {
                    $res[$m] = $thr($o);
                    // Metingen per minuut koppelen aan de metingen van de check die blijft
                    $pdo->exec('CREATE TEMPORARY TABLE rz_merge (b BIGINT PRIMARY KEY, v DOUBLE NULL)');
                    $pdo->prepare('INSERT INTO rz_merge SELECT FLOOR(UNIX_TIMESTAMP(created_at) / 60), AVG(value) FROM results
                                   WHERE check_id = ? AND value IS NOT NULL GROUP BY 1')->execute([$o['id']]);
                    // $m komt uit de vaste lijst cpu/mem/disk (MariaDB wil een vast JSON-pad)
                    $pdo->prepare("UPDATE results s JOIN rz_merge t ON t.b = FLOOR(UNIX_TIMESTAMP(s.created_at) / 60)
                                   SET s.vals = JSON_SET(COALESCE(s.vals, '{}'), '$.$m', t.v) WHERE s.check_id = ?")->execute([$keep['id']]);
                    $pdo->exec('DROP TEMPORARY TABLE rz_merge');
                }
                if ($o['maintenance_until'] !== null && ($maint[0] === null || $o['maintenance_until'] > $maint[0])) {
                    $maint = [$o['maintenance_until'], $o['maintenance_reason']];
                }
                $pdo->prepare('UPDATE alerts SET check_id = ? WHERE check_id = ?')->execute([$keep['id'], $o['id']]);
                $pdo->prepare('DELETE FROM checks WHERE id = ?')->execute([$o['id']]);
            }
            // Waarde voor de minigrafiek: CPU, anders RAM, anders disk
            $pdo->prepare("UPDATE results SET value = COALESCE(JSON_EXTRACT(vals, '$.cpu'), JSON_EXTRACT(vals, '$.mem'), JSON_EXTRACT(vals, '$.disk')) + 0
                           WHERE check_id = ? AND vals IS NOT NULL")->execute([$keep['id']]);
            $name = str_starts_with((string) $keep['name'], '📦') ? '📦 ' . $keep['target'] : $keep['name'];
            $opts['res'] = (object) $res;
            $pdo->prepare('UPDATE checks SET metric = NULL, options = ?, name = ?, warn_threshold = NULL, crit_threshold = NULL,
                           maintenance_until = ?, maintenance_reason = ? WHERE id = ?')
                ->execute([json_encode($opts), mb_substr($name, 0, 100), $maint[0], $maint[1], $keep['id']]);
        }
    }

    public static function userCount(): int
    {
        return (int) q('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    public static function saveUser(string $username, string $password, ?string $role = null): void
    {
        if (!preg_match('/^[\w.@-]{2,64}$/u', $username)) {
            throw new InvalidArgumentException('Gebruikersnaam: 2-64 tekens, letters/cijfers/._@-');
        }
        if (strlen($password) < 8) {
            throw new InvalidArgumentException(t('Wachtwoord moet minimaal 8 tekens zijn'));
        }
        // Nieuw account: datalek-controle standaard aan (bestaande accounts houden hun instelling)
        q('INSERT INTO users (username, password_hash, role, hibp) VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), pw_pwned_at = NULL, pw_must_change = 0', [
            $username, hash_password($password), in_array($role, array_keys(ROLES), true) ? $role : 'admin',
        ]);
    }

    /** Eerste host (de monitor-server zelf) met standaard checks. */
    public static function seedLocalHost(): void
    {
        if (q('SELECT COUNT(*) FROM hosts')->fetchColumn()) {
            return;
        }
        q("INSERT INTO hosts (name, address, mode) VALUES (?, '127.0.0.1', 'local')", [gethostname() ?: 'Monitor']);
        $hid = (int) db()->lastInsertId();
        q("INSERT INTO checks (host_id, type, target, name, warn_threshold, crit_threshold) VALUES
            (?, 'disk', '/', 'Disk /', 80, 90),
            (?, 'service', 'mariadb', 'MariaDB', NULL, NULL),
            (?, 'cpu', '', 'CPU', 85, 95),
            (?, 'ram', '', 'RAM', 85, 95)", [$hid, $hid, $hid, $hid]);
    }

    /** Verbinding testen zonder de globale db() te gebruiken. */
    public static function connect(array $db, bool $withDatabase = true): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], (int) ($db['port'] ?? 3306));
        if ($withDatabase) {
            $dsn .= ';dbname=' . $db['name'];
        }
        return new PDO($dsn, $db['user'], $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }

    /** Database + gebruiker aanmaken met een beheerdersaccount (bv. root). */
    public static function createDatabase(array $db, string $adminUser, string $adminPass, ?PDO $admin = null): void
    {
        if (!preg_match('/^\w{1,64}$/', $db['name']) || !preg_match('/^[\w.-]{1,80}$/', $db['user'])) {
            throw new InvalidArgumentException(t('Databasenaam/gebruiker mag alleen letters, cijfers en _ bevatten'));
        }
        $pdo = $admin ?? self::connect(['host' => $db['host'], 'port' => $db['port'] ?? 3306, 'user' => $adminUser, 'pass' => $adminPass], false);
        $host = in_array($db['host'], ['127.0.0.1', 'localhost', '::1'], true) ? 'localhost' : '%';
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec(sprintf("CREATE USER IF NOT EXISTS '%s'@'%s' IDENTIFIED BY %s", $db['user'], $host, $pdo->quote($db['pass'])));
        $pdo->exec(sprintf("ALTER USER '%s'@'%s' IDENTIFIED BY %s", $db['user'], $host, $pdo->quote($db['pass'])));
        $pdo->exec("GRANT ALL PRIVILEGES ON `{$db['name']}`.* TO '{$db['user']}'@'$host'");
        if ($host === 'localhost') {
            // Ook via TCP (127.0.0.1) laten werken
            $pdo->exec(sprintf("CREATE USER IF NOT EXISTS '%s'@'127.0.0.1' IDENTIFIED BY %s", $db['user'], $pdo->quote($db['pass'])));
            $pdo->exec(sprintf("ALTER USER '%s'@'127.0.0.1' IDENTIFIED BY %s", $db['user'], $pdo->quote($db['pass'])));
            $pdo->exec("GRANT ALL PRIVILEGES ON `{$db['name']}`.* TO '{$db['user']}'@'127.0.0.1'");
        }
        $pdo->exec('FLUSH PRIVILEGES');
    }

    public static function configWritable(): bool
    {
        // writeConfig() schrijft via een tijdelijk bestand + rename, dus de map moet schrijfbaar zijn
        return is_writable(dirname(SM_CONFIG_FILE));
    }

    public static function renderConfig(array $cfg): string
    {
        return "<?php\n// Gegenereerd door RzSense setup op " . date('Y-m-d H:i:s') . "\nreturn " . var_export($cfg, true) . ";\n";
    }

    /** Schrijft config.php; geeft false terug als dat niet mag (dan handmatig plaatsen). */
    public static function writeConfig(array $cfg): bool
    {
        if (!self::configWritable()) {
            return false;
        }
        $tmp = SM_CONFIG_FILE . '.tmp';
        if (file_put_contents($tmp, self::renderConfig($cfg), LOCK_EX) === false) {
            return false;
        }
        @chmod($tmp, 0640);
        $ok = rename($tmp, SM_CONFIG_FILE);
        if ($ok && function_exists('opcache_invalidate')) {
            @opcache_invalidate(SM_CONFIG_FILE, true);
        }
        return $ok;
    }

    // ------------------------------------------------------------------ 1.168.0: config.php opslaan via de hulpdienst

    /** Kan de hulpdienst config.php voor ons opslaan? (install/install-helper.sh, rzmon-config.path) */
    public static function configHelper(): bool
    {
        if (rz_container()) {
            return false;   // 1.281.0
        }
        return is_file(self::HELPER_DIR . '/config.installed') && is_writable(self::HELPER_DIR);
    }

    /**
     * De wijzigingen controleren: alleen bekende velden, elk met een vaste vorm. Wordt twee keer gedaan: door de
     * webpagina en opnieuw door de hulpdienst (root), zodat een verzoek nooit iets anders in config.php kan zetten.
     * @return array<string, mixed>
     */
    public static function cleanConfigChanges(array $in): array
    {
        $out = [];
        foreach ($in as $k => $v) {
            switch ($k) {
                case 'timezone':
                    if (!is_string($v) || !in_array($v, timezone_identifiers_list(), true)) {
                        throw new InvalidArgumentException('timezone');
                    }
                    $out[$k] = $v;
                    break;
                case 'ping_bin':
                    if (!is_string($v) || !preg_match('#^/[\w./-]{1,200}$#', $v)) {
                        throw new InvalidArgumentException('ping_bin');
                    }
                    $out[$k] = $v;
                    break;
                case 'base_url':
                case 'external_url':
                    if (!is_string($v) || ($v !== '' && (!filter_var($v, FILTER_VALIDATE_URL) || !preg_match('#^https?://[^\s\'"\\\\]{1,250}$#i', $v)))) {
                        throw new InvalidArgumentException($k);
                    }
                    $out[$k] = $v;
                    break;
                case 'php':
                    $p = (array) $v;
                    $mem = (string) ($p['memory_limit'] ?? '');
                    $met = (string) ($p['max_execution_time'] ?? '');
                    $de = (string) ($p['display_errors'] ?? '0');
                    if (($mem !== '' && !preg_match('/^(-1|\d{1,6}[KMG]?)$/i', $mem)) || ($met !== '' && !preg_match('/^\d{1,6}$/', $met)) || !in_array($de, ['0', '1'], true)) {
                        throw new InvalidArgumentException('php');
                    }
                    $out[$k] = ['memory_limit' => $mem, 'max_execution_time' => $met, 'display_errors' => $de];
                    break;
                case 'db':
                    $d = (array) $v;
                    $host = (string) ($d['host'] ?? '');
                    $port = (int) ($d['port'] ?? 3306);
                    $name = (string) ($d['name'] ?? '');
                    $user = (string) ($d['user'] ?? '');
                    $pass = (string) ($d['pass'] ?? '');
                    if (!preg_match('/^[A-Za-z0-9._:\[\]-]{1,255}$/', $host) || $port < 1 || $port > 65535
                        || !preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $name) || !preg_match('/^[A-Za-z0-9_.@$-]{1,80}$/', $user)
                        || strlen($pass) > 200 || str_contains($pass, "\0")) {
                        throw new InvalidArgumentException('db');
                    }
                    $out[$k] = ['host' => $host, 'port' => $port, 'name' => $name, 'user' => $user, 'pass' => $pass];
                    break;
                case 'backup_dir':   // 1.280.0: '' = de standaardmap
                    if (!is_string($v)) {
                        throw new InvalidArgumentException('backup_dir');
                    }
                    $out[$k] = Backup::cleanDir($v);
                    break;
                case 'backup_move':   // 1.280.0: geen instelling: bestaande back-ups meeverhuizen
                    $out[$k] = (bool) $v;
                    break;
                default:
                    throw new InvalidArgumentException((string) $k);
            }
        }
        return $out;
    }

    /** Webpagina: het verzoek voor de hulpdienst neerzetten. Geeft het kenmerk (nonce) terug om het resultaat op te halen. */
    public static function requestConfig(array $changes): ?string
    {
        if (!self::configHelper()) {
            return null;
        }
        $nonce = bin2hex(random_bytes(16));
        $file = self::HELPER_DIR . '/config.request';
        @unlink(self::HELPER_DIR . '/config.result');
        if (file_put_contents($file . '.tmp', json_encode(['nonce' => $nonce, 'at' => time(), 'changes' => self::cleanConfigChanges($changes)]), LOCK_EX) === false) {
            return null;
        }
        @chmod($file . '.tmp', 0660);
        return rename($file . '.tmp', $file) ? $nonce : null;
    }

    /**
     * Hulpdienst (root): het verzoek uitvoeren. Controleert alles opnieuw, test bij een databasewijziging eerst de
     * verbinding, maakt een reservekopie van config.php en schrijft het nieuwe bestand met dezelfde eigenaar en rechten.
     * @return array{ok: bool, error: ?string, nonce: string, backup?: string, note?: string}
     */
    public static function applyConfigRequest(): array
    {
        $req = self::HELPER_DIR . '/config.request';
        $raw = (string) @file_get_contents($req);
        @unlink($req);
        $j = json_decode($raw, true);
        $nonce = is_array($j) ? substr(preg_replace('/[^a-f0-9]/', '', (string) ($j['nonce'] ?? '')), 0, 64) : '';
        if ($nonce === '' || !is_array($j['changes'] ?? null) || (int) ($j['at'] ?? 0) < time() - 600) {
            return ['ok' => false, 'error' => 'ongeldig of verlopen verzoek', 'nonce' => $nonce];
        }
        try {
            $changes = self::cleanConfigChanges($j['changes']);
            // 1.280.0: back-upmap: klaarzetten (aanmaken, rechten, SELinux), bij een netwerkschijf de koppeling onthouden
            $note = [];
            $move = !empty($changes['backup_move']);
            unset($changes['backup_move']);
            $oldDir = Backup::dir();
            $newDir = null;
            if (array_key_exists('backup_dir', $changes)) {
                $newDir = $changes['backup_dir'] !== '' ? $changes['backup_dir'] : Backup::DEFAULT_DIR;
                $m = Backup::mountOf($newDir);
                if ($m['network'] && $m['mount'] === '/') {
                    throw new RuntimeException('netwerkschijf niet gekoppeld');
                }
                $changes['backup_mount'] = $m['network'] ? $m['mount'] : '';
                $note = Backup::prepareDir($newDir);
            }
            $cfg = self::mergedConfig($changes);
            if (isset($changes['db'])) {
                self::connect($cfg['db']);   // eerst testen: een database die niet werkt, komt er niet in
            }
            $file = SM_CONFIG_FILE;
            $backup = '';
            if (is_file($file)) {
                @mkdir(self::HELPER_DIR . '/backups', 0770, true);
                $backup = self::HELPER_DIR . '/backups/config-' . date('Ymd-His') . '.php';
                if (!copy($file, $backup)) {
                    throw new RuntimeException('reservekopie lukt niet');
                }
                @chmod($backup, 0600);
                $old = glob(self::HELPER_DIR . '/backups/config-*.php') ?: [];
                sort($old);
                foreach (array_slice($old, 0, max(0, count($old) - 10)) as $o) {
                    @unlink($o);   // de laatste 10 bewaren
                }
            }
            $st = is_file($file) ? stat($file) : false;
            $tmp = $file . '.helper.tmp';
            if (file_put_contents($tmp, self::renderConfig($cfg), LOCK_EX) === false) {
                throw new RuntimeException('schrijven lukt niet');
            }
            $lint = [];
            $rc = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1', $lint, $rc);
            if ($rc !== 0) {
                @unlink($tmp);
                throw new RuntimeException('nieuwe config.php klopt niet');
            }
            @chmod($tmp, $st ? ($st['mode'] & 0777) : 0640);
            if ($st) {
                @chown($tmp, (int) $st['uid']);
                @chgrp($tmp, (int) $st['gid']);
            }
            if (!rename($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException('vervangen lukt niet');
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }
            if ($newDir !== null && $move) {
                $note[] = t('{n} back-ups verhuisd', ['n' => Backup::moveAll($oldDir, $newDir)]);
            }
            return ['ok' => true, 'error' => null, 'nonce' => $nonce, 'backup' => $backup, 'note' => implode(' · ', $note)];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'nonce' => $nonce];
        }
    }

    // ------------------------------------------------------------------ databasewachtwoord vernieuwen

    /** Map voor de hulpdienst (zie install/install-helper.sh): verzoek en resultaat van de wissel. */
    public const HELPER_DIR = '/var/lib/rzmon';

    /**
     * Nieuw databasewachtwoord: in de database, config.php en (als root) /root/rzmon-install.txt.
     * Daarna wordt de verbinding getest; lukt dat niet, dan gaat alles terug naar het oude wachtwoord.
     * Als root (terminal of hulpdienst) worden álle accounts van de databasegebruiker bijgewerkt
     * (bv. 'rzmon'@'localhost' en 'rzmon'@'127.0.0.1'), zodat het oude wachtwoord nergens meer werkt.
     * @return array{ok: bool, password: ?string, warnings: list<string>, error: ?string}
     */
    public static function rotateDbPassword(): array
    {
        $cfg = $GLOBALS['sm_config'];
        $db = $cfg['db'];
        $old = (string) $db['pass'];
        $new = self::randomPassword(32);
        $warnings = [];
        if (!is_writable(SM_CONFIG_FILE) && !self::configWritable()) {
            return ['ok' => false, 'password' => null, 'warnings' => [], 'error' => t('config.php kan niet worden opgeslagen (map vergrendeld). Gebruik de hulpdienst of de terminal (als root).')];
        }

        // Als root: met het MariaDB-beheeraccount (unix_socket, geen wachtwoord) alle accounts bijwerken
        $admin = self::rootPdo();
        $setPassword = static function (string $pass) use ($admin, $db): void {
            if ($admin) {
                $hosts = $admin->prepare('SELECT Host FROM mysql.user WHERE User = ?');
                $hosts->execute([$db['user']]);
                foreach ($hosts->fetchAll(PDO::FETCH_COLUMN) as $h) {
                    $admin->exec(sprintf('ALTER USER %s@%s IDENTIFIED BY %s', $admin->quote($db['user']), $admin->quote($h), $admin->quote($pass)));
                }
                $admin->exec('FLUSH PRIVILEGES');
            } else {
                // Zonder beheerrechten: alleen het account waarmee RzSense verbinding maakt
                self::connect($db)->exec('ALTER USER CURRENT_USER() IDENTIFIED BY ' . self::connect($db)->quote($pass));
            }
        };

        try {
            $setPassword($new);
        } catch (PDOException $e) {
            return ['ok' => false, 'password' => null, 'warnings' => [], 'error' => t('De database weigert de wijziging') . ': ' . $e->getMessage()];
        }

        // config.php bijwerken met dezelfde eigenaar, groep en rechten als het origineel
        $stat = @stat(SM_CONFIG_FILE);
        $cfg['db']['pass'] = $new;
        $tmp = SM_CONFIG_FILE . '.tmp';
        if (self::configWritable()) {
            // Via een tijdelijk bestand + rename: nooit een half geschreven config.php
            $written = file_put_contents($tmp, self::renderConfig($cfg), LOCK_EX) !== false;
            if ($written && $stat) {
                @chmod($tmp, $stat['mode'] & 0777);
                @chown($tmp, $stat['uid']);
                @chgrp($tmp, $stat['gid']);
            }
            $written = $written && @rename($tmp, SM_CONFIG_FILE);
        } else {
            $written = file_put_contents(SM_CONFIG_FILE, self::renderConfig($cfg), LOCK_EX) !== false;
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(SM_CONFIG_FILE, true);
        }

        // Werkt het nieuwe wachtwoord? Anders alles terug.
        $works = false;
        try {
            self::connect(['pass' => $new] + $db)->query('SELECT 1');
            $works = true;
        } catch (PDOException) {
        }
        if (!$written || !$works) {
            @unlink($tmp);
            try {
                $admin ? $setPassword($old) : self::connect(['pass' => $new] + $db)->exec('ALTER USER CURRENT_USER() IDENTIFIED BY ' . self::connect(['pass' => $new] + $db)->quote($old));
            } catch (PDOException) {
            }
            if ($written) {
                $cfg['db']['pass'] = $old;
                file_put_contents(SM_CONFIG_FILE, self::renderConfig($cfg), LOCK_EX);
            }
            return ['ok' => false, 'password' => null, 'warnings' => [],
                'error' => !$written ? t('config.php kon niet worden opgeslagen; het oude wachtwoord is teruggezet') : t('Verbinden met het nieuwe wachtwoord mislukte; het oude wachtwoord is teruggezet')];
        }
        $GLOBALS['sm_config']['db']['pass'] = $new;

        // Werkt het oude wachtwoord nog via een ander account (zonder beheerrechten niet bij te werken)?
        if (!$admin) {
            foreach (['localhost', '127.0.0.1'] as $h) {
                try {
                    self::connect(['host' => $h, 'pass' => $old] + $db);
                    $warnings[] = t('Het oude wachtwoord werkt nog voor {account}. Vernieuw via de hulpdienst of de terminal (als root), dan worden alle accounts bijgewerkt.', ['account' => "{$db['user']}@$h"]);
                } catch (PDOException) {
                }
            }
        }
        // Installatieoverzicht van install-rocky.sh bijwerken (alleen als root leesbaar)
        $summary = '/root/rzmon-install.txt';
        if (is_writable($summary)) {
            $txt = (string) file_get_contents($summary);
            file_put_contents($summary, preg_replace('/^(DB-wachtwoord\s*:\s*).*$/m', '${1}' . $new, $txt));
        }
        return ['ok' => true, 'password' => $new, 'warnings' => $warnings, 'error' => null];
    }

    /** Als root: het MariaDB-beheeraccount via de socket (unix_socket, geen wachtwoord), anders null. */
    public static function rootPdo(): ?PDO
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }
        try {
            return new PDO('mysql:host=localhost', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        } catch (PDOException) {
            return null;
        }
    }

    /** Willekeurig wachtwoord van letters en cijfers (werkt overal, zonder aanhalingstekens-gedoe). */
    public static function randomPassword(int $length): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }

    public static function mergedConfig(array $changes): array
    {
        return array_replace_recursive(self::CONFIG_DEFAULTS, $GLOBALS['sm_config'] ?? [], $changes);
    }
}
