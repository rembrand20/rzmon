<?php
declare(strict_types=1);

/**
 * 1.371.0: een reserve-RzSense is alleen-lezen. Alles staat ingesteld vanuit de hoofdserver en komt elke 15 minuten mee
 * met de kopie. Wat wél op de reserve kan:
 *   - wat van de reserve zelf is: https en Let's Encrypt, beheeradres, toegang van buiten, back-ups, updates, de reserve;
 *   - e-mail en meldkanalen, als je op de reserve kiest voor een eigen instelling (anders volgen ze de hoofdserver);
 *   - storingen bevestigen en onderhoud, en je eigen sessies en apparaten;
 *   - als de reserve het werk doet: ook bedienen (IDS-incidenten afhandelen, IP's blokkeren).
 * Inloggen op de reserve mag alleen met een account waarbij op de hoofdserver "Mag inloggen op de reserve" aan staat.
 */
final class ReserveGuard
{
    /** Altijd toegestaan op de reserve (POST) */
    private const ALWAYS = [
        // je eigen sessie, apparaten, passkeys, taal en voorkeuren
        'logout', 'lang_set', 'prefs_save', 'pw_forced', 'devices', 'device_forget', 'sessions', 'my_access', 'device_trust', 'device_revoke', 'device_rename',
        'passkey_reg_options', 'passkey_reg_finish', 'passkey_delete', 'passkey_rename', 'session_logout', 'sessions_logout_user', 'my_logins', 'sec_active',
        'webpush_key', 'webpush_subscribe', 'webpush_unsubscribe', 'webpush_devices', 'webpush_test', 'webpush_delete', 'webpush_what',
        // de reserve zelf
        'reserve_overview', 'reserve_pair', 'reserve_unpair', 'reserve_now', 'reserve_own_notify', 'reserve_cert_share', 'reserve_take', 'reserve_give',
        // eigen instellingen van de reserve
        'https_check', 'https_info', 'https_save', 'le_check', 'le_info', 'le_request', 'le_status', 'le_tls_port', 'le_acmedns_register', 'certs_overview', 'cert_upload', 'cert_bind', 'cert_delete', 'stealth_info', 'stealth_save', 'access_info', 'access_save',
        'backup_create', 'backup_delete', 'backup_dir_save', 'backup_dir_test', 'backup_download', 'backup_info', 'backup_restore', 'backup_unlock', 'backup_upload',
        'update_info', 'update_start', 'update_status',
        // instellingen opslaan: alleen de eigen (zie settingOk)
        'settings_save',
        // testmeldingen
        'email_test', 'pushover_test', 'ntfy_test', 'chat_test', 'webhook_test',
        // bevestigen en onderhoud
        'ack', 'ack_host', 'unack', 'alert_seen', 'maintenance_set',
    ];
    /** Alleen als de reserve het werk doet: bedienen. Wat je doet gaat bij het teruggeven mee naar de hoofdserver. */
    private const ACTIVE = ['ids_block', 'ids_unblock', 'block_add', 'block_lift', 'incident_set', 'iso_ask_decide'];
    /** Instellingen van e-mail en meldkanalen (LIKE-patronen) */
    public const NOTIFY_SETTINGS = ['email\_%', 'smtp\_%', 'mail\_%', 'pushover\_%', 'ntfy\_%', 'chat\_%', 'ha\_webhook\_%', 'webpush\_enabled', 'webpush\_fallback'];
    /** Kaarten in de instellingen die op de reserve wijzigbaar zijn (de meldkanalen alleen met een eigen instelling) */
    public const LOCAL_CARDS = ['reserve', 'https', 'letsencrypt', 'certs', 'access', 'outside', 'backup', 'update'];
    public const NOTIFY_CARDS = ['email', 'pushover', 'ntfy', 'webpush', 'webhook', 'chat'];

    /** Is dit een gekoppelde reserve (stand-by of actief)? */
    public static function on(): bool
    {
        return Reserve::role() === 'reserve' && Reserve::paired();
    }

    /** Heeft de reserve eigen e-mail en meldkanalen (in plaats van die van de hoofdserver)? */
    public static function ownNotify(): bool
    {
        return setting('reserve_own_notify', '0') === '1';
    }

    /** Mag deze actie (POST) op de reserve? */
    public static function allows(string $action): bool
    {
        if (!self::on() || in_array($action, self::ALWAYS, true)) {
            return true;
        }
        return Reserve::active() && in_array($action, self::ACTIVE, true);
    }

    /** Aan het begin van een API-verzoek dat iets verandert: op de reserve weigeren wat daar niet mag */
    public static function gate(string $action): void
    {
        if (!self::allows($action)) {
            out(['error' => t('Alleen-lezen: dit is de reserve. Stel dit in op de hoofdserver ({url}); het komt dan vanzelf mee.',
                ['url' => (string) setting('reserve_primary_url', '')]), 'reserve_ro' => true], 403);
        }
    }

    /** Mag deze instelling op de reserve opgeslagen worden? */
    public static function settingOk(string $name): bool
    {
        if (!self::on()) {
            return true;
        }
        $pats = array_merge(Reserve::LOCAL_SETTINGS, self::ownNotify() ? self::NOTIFY_SETTINGS : []);
        foreach ($pats as $p) {
            // LIKE: \_ = een gewone _, _ = één teken, % = alles
            if (preg_match('/^' . strtr(preg_quote($p, '/'), ['\\\\_' => '_', '_' => '.', '%' => '.*']) . '$/', $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mag dit account op de reserve inloggen? Op de hoofdserver aangevinkt (komt mee met de kopie), of hier met het
     * noodcommando toegestaan (tools/reserve-access.php, blijft bij een kopie staan).
     */
    public static function userAllowed(int $userId): bool
    {
        if (!self::on()) {
            return true;
        }
        $u = q('SELECT username, reserve_login FROM users WHERE id = ?', [$userId])->fetch();
        if (!$u) {
            return false;
        }
        return (int) $u['reserve_login'] === 1 || in_array((string) $u['username'], self::localLogins(), true);
    }

    /** @return list<string> accounts die met het noodcommando op deze reserve mogen inloggen */
    public static function localLogins(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) setting('reserve_local_logins', '')))));
    }

    /** Noodcommando op de reserve: een account hier toestaan (of weer weghalen) */
    public static function grantLocal(string $username, bool $on): ?string
    {
        if (!(int) q('SELECT COUNT(*) FROM users WHERE username = ?', [$username])->fetchColumn()) {
            return t('Gebruiker niet gevonden');
        }
        $list = array_values(array_diff(self::localLogins(), [$username]));
        if ($on) {
            $list[] = $username;
        }
        save_setting('reserve_local_logins', implode(',', $list));
        return null;
    }
}
