<?php
// Uitvoeren via cron, elke minuut:
// * * * * * www-data /usr/bin/php /var/www/rzmon/cron/run.php >/dev/null 2>&1
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Alleen via CLI\n");
}
require __DIR__ . '/../src/bootstrap.php';

/** 1.224.3: een fout in een stap van cron ook bewaren (Instellingen → Prestaties en fouten), niet alleen op STDERR: de crontab gooit die weg */
function cron_err(string $label, Throwable $e): void
{
    fwrite(STDERR, $label . ': ' . $e->getMessage() . "\n");
    try {
        SelfCheck::log('error', 'cron, ' . $label . ': ' . $e->getMessage(), $e->getFile(), $e->getLine());
    } catch (Throwable) {
    }
}

/** 1.410.0: de zware baan starten (cron/heavy.php), op de achtergrond; die houdt zelf bij of hij al loopt */
function cron_heavy(): void
{
    try {
        if (function_exists('exec') && is_file(SM_ROOT . '/cron/heavy.php')) {
            exec(escapeshellarg(Workers::php()) . ' ' . escapeshellarg(Workers::script('heavy')) . ' >/dev/null 2>&1 &');
        }
    } catch (Throwable $e) {
        cron_err('Zware baan', $e);
    }
}

if (!is_configured()) {
    exit("RzSense is nog niet ingesteld (open setup.php in je browser)\n");
}

// 1.398.1: een Standby die het werk deed: elke minuut contact met de Active, met een eigen slot, vóór de checks. Duurt een
// ronde met checks langer dan een minuut (checks naar een netwerk dat de Standby niet bereikt, lopen in time-outs), dan
// kwam dit contact eerder maar eens per 11 minuten, en duurde teruggeven bijna twee uur.
try {
    if (Reserve::active()) {
        $uidR = function_exists('posix_geteuid') ? posix_geteuid() : get_current_user();
        $lockR = @fopen(sys_get_temp_dir() . "/rzmon-$uidR-active.lock", 'c');
        if ($lockR !== false && flock($lockR, LOCK_EX | LOCK_NB)) {
            I18n::set(I18n::notifyLang());
            if (Reserve::activeCron()) {
                echo date('c') . " Reserve: hoofdserver is terug, weer stand-by\n";
                save_setting('cron_last_run', now());
                exit(0);
            }
            flock($lockR, LOCK_UN);
        }
    }
} catch (Throwable $e) {
    cron_err('Reserve', $e);
}

// 1.403.0: de hartslag van een Standby in stand-by: elke minuut, met een eigen slot, vóór de gewone ronde (die kan minuten
// duren door het ophalen van kopieën).
try {
    if (Reserve::standby()) {
        $uidB = function_exists('posix_geteuid') ? posix_geteuid() : get_current_user();
        $lockB = @fopen(sys_get_temp_dir() . "/rzmon-$uidB-beat.lock", 'c');
        if ($lockB !== false && flock($lockB, LOCK_EX | LOCK_NB)) {
            I18n::set(I18n::notifyLang());
            Reserve::standbyBeat();
            flock($lockB, LOCK_UN);
        }
    }
} catch (Throwable $e) {
    cron_err('Reserve', $e);
}

// Voorkom overlappende runs. Lockbestand per gebruiker: een handmatige run als root
// mag de cron van de webserver-gebruiker niet blokkeren (root-eigen lockbestand).
$uid = function_exists('posix_geteuid') ? posix_geteuid() : get_current_user();
$lockFile = sys_get_temp_dir() . "/rzmon-$uid.lock";
$lock = @fopen($lockFile, 'c');
if ($lock === false) {
    fwrite(STDERR, "Kan lockbestand $lockFile niet openen; ga door zonder overlapbeveiliging\n");
} elseif (!flock($lock, LOCK_EX | LOCK_NB)) {
    try {
        save_setting('cron_overlap_at', now());   // de vorige ronde duurde langer dan een minuut (systeemcheck)
    } catch (Throwable) {
    }
    exit("Vorige run is nog bezig\n");
}
$cronStart = microtime(true);

if ($err = Installer::ensureSchema()) {
    fwrite(STDERR, "$err\n");
}
// Geen gebruiker: berichten (checks, meldingen, back-ups, IDS) in de taal van meldingen
I18n::set(I18n::notifyLang());

// 1.286.0: een reserve-RzSense in stand-by doet niets anders dan bijhouden: geen checks, meldingen of rapporten
if (Reserve::standby()) {
    try {
        if ($msg = Reserve::reserveCron()) {
            echo date('c') . " $msg\n";
        }
    } catch (Throwable $e) {
        cron_err('Reserve', $e);
    }
    save_setting('cron_last_run', now());
    exit(0);
}

// 1.373.0: een hoofdserver die het werk heeft overgedragen aan de reserve (gepland onderhoud): geen checks of meldingen,
// alleen de reserve bijhouden en de geschiedenis inlezen
if (Reserve::handedOver()) {
    try {
        if ($msg = Reserve::primaryCron()) {
            echo date('c') . " $msg\n";
        }
    } catch (Throwable $e) {
        cron_err('Reserve', $e);
    }
    save_setting('cron_last_run', now());
    exit(0);
}

// 1.287.0: een reserve die het werk overnam: het contact met de hoofdserver staat nu bovenaan (1.398.1, eigen slot)

// 1.292.0: relays waar RzSense ophaalt (DMZ): een eigen proces dat bijna een minuut loopt (elke 15 s per relay, instelbaar)
try {
    if (RelayPull::any()) {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(SM_ROOT . '/cron/relay-pull.php') . ' >/dev/null 2>&1 &');
    }
} catch (Throwable $e) {
    cron_err('Relay', $e);
}
$force = in_array('--force', $argv, true);
Perf::lap('start');   // snelheidsmeter (1.119.0): de duur van elk onderdeel
$n = Monitor::runDue($force);
Perf::lap('checks');
Monitor::pollReceipts();
// 1.171.0: AI-advies: automatisch vragen bij nieuwe storingen; wat klaarstaat gaat naar cron/ai.php (eigen proces)
try {
    Ai::cron();
} catch (Throwable $e) {
    cron_err('AI', $e);
}
save_setting('cron_last_run', now());
if (setting('mqtt_enabled', '0') === '1') {
    $r = Mqtt::publishAll();
    Tasks::mqttResult($r['ok'], (string) ($r['error'] ?? ''));
    if (!$r['ok']) {
        fwrite(STDERR, "MQTT: {$r['error']}\n");
    }
    Perf::lap('mqtt');
}
// 1.212.0: vaste zoekacties op de logs: herstel en "geen treffers"
try {
    LogWatch::cron();
} catch (Throwable $e) {
    cron_err('Logs (vaste zoekacties)', $e);
}
try {
    WebCheck::cron();   // 1.299.0: elke site achter de proxy één keer per dag (A tot F)
} catch (Throwable $e) {
    cron_err('Webcheck', $e);
}
try {
    SecChannel::cron();   // 1.320.0: beveiligingskanaal: bevestigd in Pushover? anders elke 5 minuten opnieuw (hooguit een uur)
} catch (Throwable $e) {
    cron_err('Beveiligingskanaal', $e);
}
try {
    IsoAsk::cron();   // 1.295.0: vragen om te isoleren waarop niemand reageerde: na de wachttijd alsnog
} catch (Throwable $e) {
    cron_err('Isoleren', $e);
}
// Verlopen blokkades (inlogbeveiliging) opheffen, met een ℹ️-melding
try {
    Security::expire();
    SessionStore::purge();   // sessies die te lang stil waren (1.85.0)
} catch (Throwable $e) {
    cron_err('Blokkades', $e);
}
// Eén keer per uur opruimen (ook als de run van precies :00 is overgeslagen)
if (strtotime((string) setting('purge_at', '')) < time() - 3600) {
    // 1.224.3: elke stap apart: één fout (bv. een slot op een grote tabel) slaat de rest niet meer over
    foreach (['Monitor', 'NetScan', 'Perf', 'Incidents', 'Quality', 'Internet'] as $cls) {
        try {
            $cls::purge();
        } catch (Throwable $e) {
            cron_err("Opruimen ($cls)", $e);
        }
    }
    save_setting('purge_at', now());
    Perf::lap('opruimen');
}
echo date('c') . " $n check(s) uitgevoerd\n";

// Automatische back-up (Instellingen → Back-up). Eerst het lock van deze run vrijgeven:
// een grote back-up mag de checks van de volgende minuut niet ophouden.
if ($lock !== false) {
    flock($lock, LOCK_UN);
}
// 1.224.3: het tweede deel (back-up, internet, dreigingsinformatie, kwetsbaarheden, analyse, incidenten, slimme drempels)
// heeft een eigen slot: loopt de vorige ronde daar nog, dan niet nog eens tegelijk (dubbele incidenten, dubbel werk)
// 1.432.2: de kopieën voor de Standby vóór dat slot, met een eigen slot: liep het tweede deel steeds uit (de vorige ronde
// nog bezig), dan werd ook de kopie elke minuut overgeslagen en bleef de Standby op een oude kopie staan
$resLock = Reserve::role() === 'primary' ? @fopen(sys_get_temp_dir() . "/rzmon-reserve-$uid.lock", 'c') : false;
if ($resLock !== false) {
    if (flock($resLock, LOCK_EX | LOCK_NB)) {
        try {
            if ($msg = Reserve::primaryCron()) {
                echo date('c') . " $msg\n";
            }
        } catch (Throwable $e) {
            cron_err('Reserve', $e);
        }
        flock($resLock, LOCK_UN);
    } else {
        save_setting('reserve_build_busy', now());   // de kopie van een vorige ronde loopt nog
    }
}
$tail = @fopen(sys_get_temp_dir() . "/rzmon-tail-$uid.lock", 'c');
if ($tail !== false && !flock($tail, LOCK_EX | LOCK_NB)) {
    save_setting('cron_overlap_at', now());
    echo date('c') . " het tweede deel van de vorige ronde loopt nog; nu overgeslagen\n";
    exit(0);
}
Perf::lap('blokkades');
// 1.410.0: de zware baan (back-up, van buitenaf, snelheidstests, datalekken, kwetsbaarheden, end-of-life, netwerkscan)
// draait in een eigen proces met een eigen slot (cron/heavy.php): die houdt de rest van de ronde niet meer op
cron_heavy();
// 1.286.0: kopieën voor de reserve-RzSense (elke 15 minuten klein, 's nachts volledig): sinds 1.432.2 hierboven, met een eigen slot
Perf::lap('backup');
// Dagelijks kijken of er een nieuwe versie is; eventueel automatisch bijwerken (Instellingen → RzSense bijwerken)
if ($msg = Updater::cron()) {
    echo date('c') . " $msg\n";
}
// 1.205.0: update aangekondigd aan de agents: starten, samenvatting na afloop, of vrijgeven als het misging
try {
    if ($msg = UpdateHold::cron()) {
        echo date('c') . " $msg\n";
    }
} catch (Throwable $e) {
    cron_err('Update-aankondiging', $e);
}
// Certificaat van het beheeradres: dagelijks (Instellingen → Toegang tot RzSense → Beheer van buiten)
try {
    if ($msg = Https::cron()) {
        echo date('c') . " $msg\n";
    }
} catch (Throwable $e) {
    cron_err('Certificaat', $e);
}
// Agents via hun reserve-adres: één samengevatte melding na 5 minuten; klaargezet certificaat wisselen (1.78.0)
try {
    if ($msg = AgentCrypto::fallbackCron()) {
        echo date('c') . " $msg\n";
    }
    if ($msg = Certs::cron()) {   // 1.388.0: eigen certificaten: waarschuwen voordat ze verlopen
        echo date('c') . " $msg\n";
    }
    if ($msg = Certs::cleanupStep()) {   // 1.424.0: opruimlijst, één per minuut (de hulpdienst doet één verzoek tegelijk)
        echo date('c') . " $msg\n";
    }
    if ($msg = OwnCert::cron()) {
        echo date('c') . " $msg\n";
    }
    if ($msg = Pki::cron()) {   // 1.421.0: RzPKI: servercertificaat, clientcertificaten van agents, webserver (mTLS)
        echo date('c') . " $msg\n";
    }
    if ($msg = LetsEncrypt::cron()) {   // 1.358.0: Let's Encrypt elke dag laten vernieuwen (certbot doet pas iets 30 dagen vooraf)
        echo date('c') . " $msg\n";
    }
    if ($msg = IdsPush::cron()) {   // 1.275.0: dagelijkse samenvatting van het IDS
        echo date('c') . " $msg\n";
    }
    if ($msg = MaintQuiet::cron()) {   // 1.417.0: onderhoud voorbij: wat er stil gehouden is
        echo date('c') . " $msg\n";
    }
    if ($msg = Reports::cron()) {   // 1.180.0: alle rapporten (IDS-, AI-weekoverzicht, maandrapport, maandoverzicht …)
        echo date('c') . " $msg\n";
    }
    Perf::lap('certificaten');
    if ($msg = IpIntel::cron()) {
        echo date('c') . " $msg\n";
    }
    Perf::lap('blocklists');
    // 1.112.0: dreigingsinformatie (AbuseIPDB, GreyNoise, Shodan, abuse.ch, Tor): lijsten en de wachtrij
    if ($msg = ThreatIntel::cron()) {
        echo date('c') . " $msg\n";
    }
    Perf::lap('dreigingsinfo');
    // 1.113.0: DNS-controle via AdGuard (verdachte domeinen, DNS-tunnel, verzonnen domeinen)
    if ($msg = DnsWatch::cron()) {
        echo date('c') . " $msg\n";
    }
    if ($n = DnsWatch::nrdCron()) {   // 1.231.0: nieuw geregistreerde domeinen (RDAP, standaard uit)
        echo date('c') . " DNS: $n nieuw geregistreerde domeinen\n";
    }
    Sudo::cron();   // 1.231.0: verlopen tijdelijk sudo afsluiten
    if ($msg = Nis2::cron()) {   // 1.232.0: NIS2-meldtermijnen
        echo date('c') . " $msg\n";
    }
    Perf::lap('dns');
    if ($msg = Ioc::cron()) {   // 1.229.0: bewaakte sporen (elke 10 minuten)
        echo date('c') . " $msg\n";
    }
    if ($msg = Patch::cron()) {   // 1.230.0: updates in het onderhoudsvenster of elke dag
        echo date('c') . " $msg\n";
    }
} catch (Throwable $e) {
    cron_err('Agents/certificaat', $e);
}
// 1.186.0: netwerkverkeer per apparaat (UniFi), elke 5 minuten
try {
    if ($msg = NetTraffic::cron()) {
        echo date('c') . " $msg\n";
    }
} catch (Throwable $e) {
    cron_err('Verkeer', $e);
}
Perf::lap('verkeer');
// Analyse (1.106.0): dagtotalen elk uur bijwerken, en het maandrapport op de 1e van de maand
try {
    // 1.155.0: slimme analyses (elke 15 minuten), kritieke CVE's melden, de score per dag
    try {
        if ($msg = Insights::cron()) {
            echo date('c') . " $msg\n";
        }
    } catch (Throwable $e) {
        cron_err('Analyse en advies', $e);
    }
    if ($msg = Analytics::cron()) {
        echo date('c') . " $msg\n";
    }
    // 1.224.0: Trends (dagwaarden elk uur, de analyse en meldingen één keer per dag)
    try {
        if ($msg = Trends::cron()) {
            echo date('c') . " $msg\n";
        }
    } catch (Throwable $e) {
        cron_err('Trends', $e);
    }
} catch (Throwable $e) {
    cron_err('Analyse', $e);
}
Perf::lap('analyse');
// Incidenten (1.142.0): één lijst uit monitoring, IDS en kwetsbaarheden bijwerken
try {
    Incidents::sync();
} catch (Throwable $e) {
    cron_err('Incidenten', $e);
}
Perf::lap('incidenten');
// Slimme drempels (1.107.0): elke nacht vanaf 4:00 opnieuw leren, een paar checks per minuut
try {
    Smart::cron();
} catch (Throwable $e) {
    cron_err('Slimme drempels', $e);
}
// Ochtendsamenvatting (1.335.0): één keer per dag op het ingestelde tijdstip
try {
    if (Brief::cron()) {
        echo date('c') . " ochtendsamenvatting gemaakt\n";
    }
} catch (Throwable $e) {
    cron_err('Ochtendsamenvatting', $e);
}
// Slimme voorstellen (1.108.0): één keer per nacht vanaf 4:30
try {
    if ($n = Advice::cron()) {
        echo date('c') . " $n nieuwe slimme voorstellen\n";
    }
} catch (Throwable $e) {
    cron_err('Slimme voorstellen', $e);
}
Perf::lap('slim');
// 1.408.0: 's nachts de vrije ruimte in grote tabellen teruggeven aan de schijf (hooguit drie tabellen, vijf minuten)
try {
    if ($opt = Perf::autoOptimize()) {
        echo date('c') . ' database opgeschoond: ' . implode(', ', array_column($opt, 'name')) . "\n";
    }
} catch (Throwable $e) {
    cron_err('Database opschonen', $e);
}
// Achtergrondtaken die te lang niet lukken: één melding, en een ✅ als het weer lukt (Instellingen → Systeem → Verbindingen en taken)
try {
    if ($msg = Tasks::watch()) {
        echo date('c') . " $msg\n";
    }
} catch (Throwable $e) {
    cron_err('Taken', $e);
}
Perf::lap('taken');
// 1.408.0: draait de planner met opcache? (voor Instellingen → Systeem → Resources; alleen opslaan als het verandert)
$cronOpc = function_exists('opcache_get_status') && is_array($opc = @opcache_get_status(false)) && !empty($opc['opcache_enabled']) ? '1' : '0';
if (setting('cron_opcache', '') !== $cronOpc) {
    save_setting('cron_opcache', $cronOpc);
}
// Gezondheid van RzSense zelf (1.96.0): dagelijks de grootte van de database, en hoe lang deze ronde duurde
try {
    SelfCheck::daily();
    SelfCheck::cronDone(microtime(true) - $cronStart);
} catch (Throwable $e) {
    cron_err('Systeemcheck', $e);
}
// Slim interval (1.108.0): checks met een probleem tussendoor opnieuw, tot vlak voor de volgende cron-minuut
if (!$force) {
    try {
        Monitor::runFastLoop($cronStart + 50);
    } catch (Throwable $e) {
        cron_err('Slim interval', $e);
    }
}
