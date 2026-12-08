<?php

declare(strict_types=1);

/**
 * 1.405.0: een korte stand per onderdeel voor de tegels in het groepsoverzicht van Instellingen ("3 kanalen aan",
 * "laatste back-up {ago}"). Alleen tellen en instellingen lezen: goedkoop, en een fout in één onderdeel laat de andere staan.
 * Per sleutel: t (tekst; {ago} vult de browser met `at`), on (true = aan, false = uit, null = geen schakelaar), at.
 */
final class SetTiles
{
    /** @return array<string, array{t: string, on: ?bool, at?: string}> */
    public static function all(): array
    {
        $out = [];
        foreach (self::parts() as $key => $fn) {
            try {
                $r = $fn();
                if ($r !== null) {
                    $out[$key] = $r;
                }
            } catch (Throwable) {
                // tabel of klasse nog niet bijgewerkt: dan alleen de omschrijving
            }
        }
        return $out;
    }

    /** @return array{t: string, on: ?bool} */
    private static function onOff(string $key, string $onText = '', string $default = '0'): array
    {
        $on = setting($key, $default) === '1';
        return ['t' => $on ? ($onText !== '' ? $onText : t('aan')) : t('uit'), 'on' => $on];
    }

    /** @param list<mixed> $args */
    private static function n(string $sql, array $args = []): int
    {
        return (int) q($sql, $args)->fetchColumn();
    }

    /** @return array<string, callable(): ?array{t: string, on: ?bool, at?: string}> */
    private static function parts(): array
    {
        return [
            // Checks en meldingen
            'templates' => static fn() => ['t' => (($n = self::n('SELECT COUNT(*) FROM check_templates')) === 1 ? t('1 sjabloon') : t('{n} sjablonen', ['n' => $n])), 'on' => null],
            'advice' => static function () {
                $open = self::n("SELECT COUNT(*) FROM advice WHERE state = 'open'");
                $win = self::n('SELECT COUNT(*) FROM maint_windows');
                return ['t' => implode(' · ', array_filter([$open ? t('{n} voorstellen open', ['n' => $open]) : t('geen voorstellen open'),
                    $win ? ($win === 1 ? t('1 onderhoudsvenster') : t('{n} onderhoudsvensters', ['n' => $win])) : ''])), 'on' => null];
            },
            'forecast' => static fn() => ['t' => t('{n} dagen vooruit', ['n' => (int) setting('disk_forecast_days', '14')]), 'on' => null],
            'logs' => static function () {
                if (setting('logs_on', '0') !== '1') {
                    return ['t' => t('uit'), 'on' => false];
                }
                return ['t' => t('aan · {n} bronnen', ['n' => self::n('SELECT COUNT(*) FROM log_sources WHERE enabled = 1')]), 'on' => true];
            },
            'channels' => static function () {
                $n = count(array_filter([
                    setting('pushover_enabled', '0') === '1' && setting('pushover_user', '') !== '',
                    Ntfy::enabled(), WebPush::enabled(),
                    setting('email_enabled', '0') === '1' && setting('smtp_host', '') !== '',
                    setting('ha_webhook_enabled', '0') === '1' && setting('ha_webhook_url', '') !== '',
                ]));
                return ['t' => $n === 0 ? t('geen kanaal aan') : ($n === 1 ? t('1 kanaal aan') : t('{n} kanalen aan', ['n' => $n])), 'on' => $n > 0];
            },
            'rules' => static fn() => ['t' => setting('esc_on', '0') === '1' ? t('escaleren aan') : t('escaleren uit'), 'on' => null],
            'less' => static function () {
                $p = self::n('SELECT COUNT(*) FROM quiet_profiles');
                $c = max(1, (int) setting('confirm_fails', '1'));   // leeg of 0 = meteen
                return ['t' => implode(' · ', array_filter([$c === 1 ? t('meteen melden') : t('melden na {n} controles op rij', ['n' => $c]),
                    $p ? ($p === 1 ? t('1 stil profiel') : t('{n} stille profielen', ['n' => $p])) : ''])), 'on' => null];
            },
            'reports' => static fn() => setting('morning_on', '0') === '1'
                ? ['t' => t('ochtendrapport om {t}', ['t' => (string) setting('morning_time', '07:30')]), 'on' => true]
                : ['t' => t('ochtendrapport uit'), 'on' => false],
            // Netwerk
            'netscan' => static function () {
                if (setting('net_scan', '0') !== '1') {
                    return ['t' => t('uit'), 'on' => false];
                }
                return ['t' => t('aan · {n} apparaten', ['n' => self::n('SELECT COUNT(*) FROM net_devices')]), 'on' => true];
            },
            'internet' => static function () {
                $r = q('SELECT at, down, up FROM inet_speed WHERE err IS NULL AND down IS NOT NULL ORDER BY at DESC LIMIT 1')->fetch();
                return $r ? ['t' => t('{d}/{u} Mbit/s · {ago}', ['d' => (int) round((float) $r['down']), 'u' => (int) round((float) $r['up'])]), 'on' => null, 'at' => (string) $r['at']]
                    : ['t' => t('nog geen snelheidstest'), 'on' => null];
            },
            'unifi' => static fn() => setting('unifi_url', '') !== '' ? ['t' => t('gekoppeld'), 'on' => true] : ['t' => t('niet gekoppeld'), 'on' => false],
            'adguard' => static function () {
                $n = count(array_filter(preg_split('/[\s,]+/', (string) setting('adguard_urls', '')) ?: []));
                return $n ? ['t' => $n === 1 ? t('gekoppeld') : t('{n} servers gekoppeld', ['n' => $n]), 'on' => true] : ['t' => t('niet gekoppeld'), 'on' => false];
            },
            'snmp' => static function () {
                $n = self::n("SELECT COUNT(*) FROM checks WHERE type = 'snmp'");
                return ['t' => $n ? ($n === 1 ? t('1 SNMP-controle') : t('{n} SNMP-controles', ['n' => $n])) : t('nog niets via SNMP'), 'on' => null];
            },
            // Bescherming
            'ids' => static function () {
                $n = self::n('SELECT COUNT(*) FROM ids_blocks WHERE removed_at IS NULL AND (until IS NULL OR until > NOW())');
                return ['t' => $n ? ($n === 1 ? t('1 IP-adres geblokkeerd') : t('{n} IP-adressen geblokkeerd', ['n' => $n])) : t('niets geblokkeerd'), 'on' => null];
            },
            'ids_servers' => static fn() => self::count(['ids_webshell', 'ids_persist', 'ids_harden']),
            'ids_attack' => static fn() => self::count(['weblog_swag', 'weblog_ha', 'weblog_vw']),
            'ids_dns' => static fn() => self::count(['dns_on', 'suricata_on', 'dnsbl_on']),
            'ids_ti' => static fn() => self::onOff('ti_on'),
            'ids_edr' => static fn() => self::onOff('edr_on'),
            'ids_ransom' => static fn() => self::onOff('ransom_on'),
            'ids_apps' => static fn() => self::onOff('appctl_on'),
            // Web en e-mail
            'proxy' => static function () {
                if (setting('proxy_on', '0') !== '1') {
                    return ['t' => t('uit'), 'on' => false];
                }
                return ['t' => t('aan · {n} sites', ['n' => self::n('SELECT COUNT(*) FROM proxy_sites WHERE enabled = 1')]), 'on' => true];
            },
            'exposure' => static function () {
                $n = self::n('SELECT COUNT(*) FROM exposure_targets WHERE enabled = 1');
                return ['t' => $n ? ($n === 1 ? t('1 adres bewaakt') : t('{n} adressen bewaakt', ['n' => $n])) : t('nog geen adressen'), 'on' => $n > 0];
            },
            'mailsec' => static fn() => self::onOff('mailsec_on'),
            'hibp' => static function () {
                $n = self::n('SELECT COUNT(*) FROM hibp_emails');
                return ['t' => $n ? ($n === 1 ? t('1 e-mailadres') : t('{n} e-mailadressen', ['n' => $n])) : t('nog geen e-mailadressen'), 'on' => $n > 0];
            },
            // Kwetsbaarheden
            'vulns' => static function () {
                $n = self::n('SELECT COUNT(DISTINCT cve) FROM vuln_findings');
                return ['t' => $n ? ($n === 1 ? t('1 open CVE') : t('{n} open CVE\'s', ['n' => $n])) : t('geen open CVE\'s'), 'on' => null];
            },
            'patch' => static fn() => self::onOff('patch_on'),
            // Agents
            'agentdef' => static function () {
                $n = self::n("SELECT COUNT(*) FROM hosts WHERE mode = 'agent' AND enabled = 1");
                return ['t' => ($n === 1 ? t('1 agent') : t('{n} agents', ['n' => $n])) . ' · ' . (setting('agent_auto_update', '0') === '1' ? t('automatisch bijwerken') : t('met de hand bijwerken')), 'on' => null];
            },
            'relays' => static function () {
                $n = self::n('SELECT COUNT(*) FROM relay_networks');
                return ['t' => $n ? ($n === 1 ? t('1 netwerk') : t('{n} netwerken', ['n' => $n])) : t('geen relays'), 'on' => null];
            },
            'sudo' => static function () {
                if (setting('sudo_on', '0') !== '1') {
                    return ['t' => t('uit'), 'on' => false];
                }
                $n = self::n("SELECT COUNT(*) FROM sudo_grants WHERE state = 'active' AND until > NOW()");
                return ['t' => $n ? t('aan · {n} nu actief', ['n' => $n]) : t('aan · niemand actief'), 'on' => true];
            },
            // Toegang
            'access' => static function () {
                $lock = setting('login_lock_account', '1') === '1' || setting('login_lock_ip', '1') === '1';
                return ['t' => $lock ? t('blokkeren na {n} pogingen', ['n' => (int) setting('login_lock_fails', '3')]) : t('blokkeren uit'), 'on' => $lock];
            },
            'certs' => static function () {
                $r = q("SELECT COUNT(*) n, MIN(not_after) first FROM certs WHERE state = 'active'")->fetch();
                $n = (int) ($r['n'] ?? 0);
                if ($n === 0) {
                    return ['t' => t('geen eigen certificaten'), 'on' => null];
                }
                $days = (int) floor(((int) strtotime((string) $r['first']) - time()) / 86400);
                return ['t' => t('{n} actief · eerste verloopt over {d} dagen', ['n' => $n, 'd' => $days]), 'on' => null];
            },
            'https' => static function () {
                $url = (string) setting('admin_url', '');
                return $url === '' ? ['t' => t('nog geen adres'), 'on' => null]
                    : ['t' => (string) parse_url($url, PHP_URL_HOST), 'on' => str_starts_with($url, 'https://')];
            },
            'users' => static function () {
                $n = self::n('SELECT COUNT(*) FROM users');
                $f = self::n("SELECT COUNT(*) FROM users WHERE totp_secret IS NOT NULL AND totp_secret <> ''");
                return ['t' => ($n === 1 ? t('1 gebruiker') : t('{n} gebruikers', ['n' => $n])) . ' · ' . t('{f} met 2FA', ['f' => $f]), 'on' => null];
            },
            // Koppelingen
            'mqtt' => static fn() => setting('mqtt_enabled', '0') === '1'
                ? ['t' => t('aan · {h}', ['h' => (string) setting('mqtt_host', '')]), 'on' => true] : ['t' => t('uit'), 'on' => false],
            'ai' => static fn() => setting('ai_on', '0') === '1'
                ? ['t' => t('aan · {p}', ['p' => ucfirst((string) setting('ai_provider', ''))]), 'on' => true] : ['t' => t('uit'), 'on' => false],
            'api' => static function () {
                $n = self::n('SELECT COUNT(*) FROM api_keys');
                return ['t' => $n === 1 ? t('1 API-sleutel') : t('{n} API-sleutels', ['n' => $n]), 'on' => null];
            },
            'statuspage' => static fn() => self::onOff('status_on'),
            // Systeem
            'update' => static function () {
                $cache = json_decode((string) setting('update_cache', ''), true) ?: [];
                $newer = !empty($cache['latest']) && version_compare((string) $cache['latest'], RZMON_VERSION, '>');
                return ['t' => $newer ? t('{v} staat klaar', ['v' => $cache['latest']]) : t('{v} · bijgewerkt', ['v' => RZMON_VERSION]), 'on' => null];
            },
            'backup' => static function () {
                $last = (string) (Backup::list()[0]['at'] ?? '');
                $auto = setting('backup_freq', 'off') !== 'off';
                if ($last === '') {
                    return ['t' => $auto ? t('automatisch · nog geen back-up') : t('nog geen back-up'), 'on' => $auto];
                }
                return ['t' => ($auto ? t('automatisch') : t('niet automatisch')) . ' · ' . t('laatste {ago}'), 'on' => $auto, 'at' => $last];
            },
            'reserve' => static function () {
                $role = Reserve::role();
                if ($role === '' || !Reserve::paired()) {
                    return ['t' => t('geen Standby gekoppeld'), 'on' => false];
                }
                if ($role === 'reserve') {
                    return ['t' => Reserve::active() ? t('deze Standby doet nu het werk') : t('Standby · paraat'), 'on' => true];
                }
                $last = (string) (q("SELECT MAX(at) FROM reserve_beats WHERE side = 'in'")->fetchColumn() ?: '');
                return $last !== '' ? ['t' => t('Standby meldde zich {ago}'), 'on' => true, 'at' => $last] : ['t' => t('Standby gekoppeld'), 'on' => true];
            },
            'db' => static function () {
                $b = (int) q('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
                return ['t' => t('database {n} MB', ['n' => (int) round($b / 1048576)]) . ' · ' . t('{d} dagen bewaard', ['d' => (int) setting('retention_days', '30')]), 'on' => null];
            },
            'resources' => static function () {   // 1.408.0
                $st = SelfStatus::get();
                $p = static fn($x) => is_array($x) && isset($x['pct']) ? (int) round((float) $x['pct']) . '%' : '–';
                return ['t' => t('CPU {c} · geheugen {m} · schijf {d}', ['c' => $p($st['cpu']), 'm' => $p($st['mem']), 'd' => $p($st['disk'])]), 'on' => null];
            },
            'actlog' => static function () {
                $n = self::n('SELECT COUNT(*) FROM change_log WHERE at >= ?', [date('Y-m-d 00:00:00')]);
                return ['t' => $n === 1 ? t('1 wijziging vandaag') : t('{n} wijzigingen vandaag', ['n' => $n]), 'on' => null];
            },
        ];
    }

    /**
     * Hoeveel van deze schakelaars aan staan
     * @param list<string> $keys
     * @return array{t: string, on: bool}
     */
    private static function count(array $keys): array
    {
        $n = count(array_filter($keys, static fn(string $k): bool => setting($k, '0') === '1'));
        return ['t' => $n === 0 ? t('uit') : t('{n} van {t} aan', ['n' => $n, 't' => count($keys)]), 'on' => $n > 0];
    }
}
