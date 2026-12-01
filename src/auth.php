<?php
declare(strict_types=1);

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    SessionStore::register();
    session_name('rzmonsid');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Strict',
        'secure' => Https::isHttps(),
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

/** Lijst met netwerken die als "lokaal" gelden voor inloggen zonder wachtwoord. */
function trusted_networks(): array
{
    return parse_list((string) setting('trusted_networks', ''));
}

/** Mag deze bezoeker zonder login binnen? */
function lan_login_allowed(): bool
{
    // 1.371.0: op een reserve nooit zonder account (alleen accounts met "mag inloggen op de reserve")
    return setting('lan_no_login', '0') === '1' && Https::internal() && !ReserveGuard::on();
}

function current_user(): ?array
{
    start_session();
    $user = $_SESSION['user'] ?? null;
    $lan = !empty($_SESSION['lan_auto']);

    // Automatische login vervalt zodra je niet meer vanaf het lokale netwerk komt
    // (bv. telefoon die van wifi naar 4G gaat) of de optie is uitgezet.
    if ($user && $lan && !lan_login_allowed()) {
        session_end();
        $_SESSION = ['csrf' => $_SESSION['csrf']];
        session_regenerate_id(true);
        $user = null;
        $lan = false;
    }

    if ($user && $lan) {
        // Rol op het LAN volgt direct de schakelaar "als beheerder inloggen"
        $user = $_SESSION['user'] = lan_user();
        // Uitgelogd vanuit "Ingelogde apparaten": opnieuw beginnen (zolang LAN-inloggen aan staat, volgt een nieuwe sessie)
        if (!session_alive($user)) {
            $_SESSION = ['csrf' => $_SESSION['csrf']];
            $user = null;
        }
    } elseif ($user) {
        // Eigen account: bestaan en rol elke keer uit de database (verwijderd of rol gewijzigd → direct merkbaar)
        $row = q('SELECT id, username, role, pw_changed_at, local_only FROM users WHERE id = ?', [$user['id']])->fetch();
        // Account dat alleen vanaf de interne netwerken mag (noodaccount): van buiten vervalt de sessie
        if ($row && (int) $row['local_only'] && !Https::internal()) {
            $row = false;
        }
        // Wachtwoord gewijzigd ná het inloggen in deze sessie (bv. via "wachtwoord vergeten") → uitloggen
        if ($row && $row['pw_changed_at'] !== null && strtotime($row['pw_changed_at']) > (int) ($_SESSION['auth_at'] ?? 0)) {
            $row = false;
        }
        $user = $row ? ['id' => (int) $row['id'], 'username' => $row['username'], 'role' => $row['role']] : null;
        // Van buiten je interne netwerken is 2FA verplicht (als dat aan staat): een sessie zonder 2FA vervalt dan
        if ($user && empty($_SESSION['mfa']) && Https::mfaRequired()) {
            $user = null;
        }
        // Ingelogd via "onthoud mij" en dat apparaat is intussen vergeten (bv. telefoon kwijt) → uitloggen
        if ($user && !empty($_SESSION['remember_id']) && !remember_touch()) {
            $user = null;
        }
        // Van buiten alleen op een eigen toegestaan apparaat (1.86.0)
        if ($user && !Stealth::userAllowed((int) $user['id'])) {
            $user = null;
        }
        // Uitgelogd vanuit "Ingelogde apparaten" (door jezelf of een beheerder, 1.79.0)
        if ($user && !session_alive($user)) {
            $user = null;
        }
        // 1.371.0: op de reserve alleen accounts met "mag inloggen op de reserve" (bv. na een kopie die het vinkje weghaalde)
        if ($user && !ReserveGuard::userAllowed((int) $user['id'])) {
            $user = null;
        }
        if ($user) {
            $_SESSION['user'] = $user;
        } else {
            session_end();
            $_SESSION = ['csrf' => $_SESSION['csrf']];
        }
    }

    // Onthouden apparaat: inloggen met de sleutel uit de cookie (ook op het LAN: dan je eigen account)
    if (!$user) {
        $user = remember_login();
        if ($user && !empty($user['id']) && !ReserveGuard::userAllowed((int) $user['id'])) {
            session_end();
            $_SESSION = ['csrf' => $_SESSION['csrf']];
            $user = null;   // 1.371.0: niet op de reserve (het apparaat blijft bewaard)
        }
    }

    // "Inloggen" gekozen op het LAN (?login=1): dan niet automatisch binnenlaten
    // In "Ingelogde apparaten" pas vanaf het tweede verzoek met dezelfde cookie (session_alive): een browser komt meteen
    // terug, een controle zonder cookies (curl van een agent, een HTTP-check op RzSense zelf) gaf anders elke minuut een nieuwe sessie
    if (!$user && lan_login_allowed() && empty($_SESSION['no_lan_auto'])) {
        session_regenerate_id(true);
        $_SESSION['lan_auto'] = true;
        $user = $_SESSION['user'] = lan_user();
    }
    return $user;
}

/**
 * Wie je bent bij inloggen zonder wachtwoord op het lokale netwerk: standaard alleen lezen
 * (geen echt account), of de eerste beheerder als "op het LAN als beheerder inloggen" aan staat.
 */
function lan_user(): array
{
    if (setting('lan_as_admin', '0') === '1') {
        $u = q("SELECT id, username FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetch();
        if ($u) {
            return ['id' => (int) $u['id'], 'username' => $u['username'], 'role' => 'admin'];
        }
    }
    return ['id' => 0, 'username' => 'lokaal netwerk', 'role' => 'readonly'];
}

/** Heeft deze gebruiker minstens deze rol? */
function has_role(?array $user, string $min): bool
{
    return $user !== null && (ROLES[$user['role'] ?? ''] ?? 0) >= ROLES[$min];
}

function is_lan_session(): bool
{
    return !empty($_SESSION['lan_auto']);
}

/**
 * Eerste stap van inloggen.
 * @return string|false 'ok' (ingelogd), 'totp' (nu nog de code uit de authenticator-app), 'locked', 'need_2fa' (van buiten zonder 2FA),
 *                      'local_only' (account alleen voor de interne netwerken) of false
 */
function login(string $username, string $password, bool $remember = false): string|false
{
    start_session();
    $u = q('SELECT id, username, password_hash, totp_secret, role, locked_at, locked_until, local_only, hibp, pw_pwned, pw_pwned_at FROM users WHERE username = ?', [$username])->fetch();
    // 1.224.1: ook bij een onbekende naam een wachtwoord controleren, zodat de tijd niet verraadt welke namen bestaan
    $dummy = password_algo() === 'argon2id' ? '$argon2id$v=19$m=65536,t=4,p=1$eFlmVlp3ajdMejNFMGtLUQ$Wy3tQwEGB4vaso165SqIOfe7wTgsdhL/uu7wKY2WBJY'
        : '$2y$10$0IjxnWsq1E9mapltBUPRsukncwuqi3XyC40ho25urRmNpbYij5Qtu';   // een vast, onbruikbaar wachtwoord
    $okPw = password_verify($password, $u ? (string) $u['password_hash'] : $dummy);
    if (!$u || !$okPw) {
        Security::loginFailed($username, $u ? 'verkeerd wachtwoord' : 'onbekende gebruiker', (bool) $u);
        usleep(500000); // brute force afremmen
        return false;
    }
    // 1.143.0: wachtwoord klopt; nog met een oudere methode opgeslagen (bcrypt)? Dan ongemerkt omzetten naar Argon2id.
    // Mislukt dat om wat voor reden ook, dan gewoon doorgaan: inloggen gaat altijd voor.
    if (password_needs_rehash($u['password_hash'], password_algo())) {
        try {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password($password), $u['id']]);
        } catch (Throwable) {
        }
    }
    // 1.371.0: op de reserve alleen accounts met "mag inloggen op de reserve" (aangevinkt op de hoofdserver)
    if (!ReserveGuard::userAllowed((int) $u['id'])) {
        Security::loginFailed($username, 'geen toegang tot de reserve', true);
        return 'reserve';
    }
    // Van buiten op een toegestaan apparaat van iemand anders (1.86.0): dat apparaat geldt alleen voor zijn eigen gebruiker
    if (!Stealth::userAllowed((int) $u['id'])) {
        Security::loginFailed($username, 'apparaat niet toegestaan voor dit account', true);
        return 'device';
    }
    // Geblokkeerd na te veel mislukte pogingen: alleen nog vanaf het lokale netwerk (zo kan niemand van buiten je buitensluiten).
    // Pas bij een juist wachtwoord zeggen we dat, zodat een aanvaller er niets aan heeft.
    if (Security::accountLocked($u) && !Security::fromLan()) {
        return 'locked';
    }
    // Account alleen voor de interne netwerken (bv. een noodaccount zonder 2FA): van buiten weigeren, met een ℹ️ (Systeeminfo)
    if ((int) $u['local_only'] && !Https::internal()) {
        Security::loginFailed($username, 'alleen lokaal: inlogpoging van buiten', true);
        $ip = client_ip();
        Monitor::sysInfo('local_only', null, null, '🏠 ' . t('Inlogpoging van buiten op lokaal account: {user}', ['user' => $u['username']]),
            fn() => t('{user} mag alleen vanaf het interne netwerk inloggen. Vanaf {ip} werd van buiten geprobeerd in te loggen, met het juiste wachtwoord: wijzig het wachtwoord van dit account.',
                ['user' => $u['username'], 'ip' => $ip]), $ip);
        return 'local_only';
    }
    // Datalekken (Have I Been Pwned): staat dit wachtwoord in een lek? Dan na het inloggen eerst een nieuw kiezen.
    if (Hibp::forUser($u)) {
        if ($u['pw_pwned_at'] === null || strtotime((string) $u['pw_pwned_at']) < time() - 86400) {
            Hibp::checkUser((int) $u['id'], $password);
        }
        if ((int) q('SELECT pw_pwned FROM users WHERE id = ?', [$u['id']])->fetchColumn() > 0) {
            q('UPDATE users SET pw_must_change = 1 WHERE id = ?', [$u['id']]);
        }
    }
    // Van buiten je interne netwerken 2FA verplicht, maar dit account heeft geen 2FA: weigeren (ook hier pas na een juist wachtwoord)
    if (!$u['totp_secret'] && Https::mfaRequired()) {
        Security::loginFailed($username, '2FA verplicht van buiten het interne netwerk', true);
        return 'need_2fa';
    }
    if ($u['totp_secret']) {
        // Wachtwoord klopt; de sessie is pas geldig na de juiste code
        unset($_SESSION['user'], $_SESSION['lan_auto']);
        $_SESSION['pending_2fa'] = ['id' => (int) $u['id'], 'at' => time(), 'tries' => 0, 'remember' => $remember];
        return 'totp';
    }
    finish_login($u, $remember);
    return 'ok';
}

/**
 * Tweede stap: de 6-cijferige code. Na 5 foute codes of 5 minuten opnieuw beginnen.
 * @return true|string true, of een foutmelding
 */
function login_totp(string $code): true|string
{
    start_session();
    $p = $_SESSION['pending_2fa'] ?? null;
    if (!$p || $p['at'] < time() - 300 || $p['tries'] >= 5) {
        unset($_SESSION['pending_2fa']);
        return t('Log opnieuw in met je wachtwoord');
    }
    $u = q('SELECT id, username, role, totp_secret, totp_last_step FROM users WHERE id = ?', [$p['id']])->fetch();
    if (!$u || !$u['totp_secret']) {
        unset($_SESSION['pending_2fa']);
        return t('Log opnieuw in met je wachtwoord');
    }
    $step = Totp::verify($u['totp_secret'], $code, $u['totp_last_step'] !== null ? (int) $u['totp_last_step'] : null);
    if ($step === null) {
        Security::loginFailed((string) $u['username'], 'verkeerde 2FA-code', true);
        $_SESSION['pending_2fa']['tries']++;
        usleep(500000);
        return t('Onjuiste code') . ($_SESSION['pending_2fa']['tries'] >= 5 ? ' — ' . t('log opnieuw in met je wachtwoord') : '');
    }
    q('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $u['id']]);
    finish_login($u, !empty($p['remember']), 'wachtwoord en 2FA');
    return true;
}

function finish_login(array $u, bool $remember = false, string $how = 'wachtwoord'): void
{
    Security::loginOk($u, $how);
    session_regenerate_id(true);
    unset($_SESSION['pending_2fa'], $_SESSION['lan_auto'], $_SESSION['no_lan_auto'], $_SESSION['remember_id']);
    $_SESSION['user'] = ['id' => (int) $u['id'], 'username' => $u['username'], 'role' => $u['role'] ?? 'admin'];
    $_SESSION['auth_at'] = time();
    $_SESSION['pw_at'] = time();   // 1.206.0: net je wachtwoord (of passkey) gebruikt: bevestigen met een vinkje mag
    $_SESSION['mfa'] = $how !== 'wachtwoord';   // ingelogd met 2FA of een passkey (telt van buiten je interne netwerken)
    q('UPDATE users SET last_login = ? WHERE id = ?', [now(), $u['id']]);
    if ($remember) {
        remember_create((int) $u['id']);
    }
    $method = match ($how) { 'wachtwoord' => 'password', 'passkey' => 'passkey', default => '2fa' };
    session_track($_SESSION['user'], $method);
    // 1.279.0: bij een toegestaan apparaat onthouden hoe er is ingelogd (wachtwoord, 2FA of passkey)
    $dev = Stealth::device();
    if ($dev !== null && (int) $dev['user_id'] === (int) $u['id']) {
        q('UPDATE trusted_devices SET last_how = ?, last_login = ? WHERE id = ?', [$method, now(), (int) $dev['id']]);
    }
}

// ------------------------------------------------------------------ onthoud mij op dit apparaat

const REMEMBER_COOKIE = 'rzmon_remember';

/** Cookie zetten (of met null weghalen). Lax: ook geldig als je een link uit een melding opent. */
function remember_cookie(?string $value): void
{
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
    setcookie(REMEMBER_COOKIE, $value ?? '', [
        'expires' => $value !== null ? time() + REMEMBER_DAYS * 86400 : time() - 3600,
        'path' => $path,
        'httponly' => true,
        'secure' => Https::isHttps(),
        'samesite' => 'Lax',
    ]);
    if ($value === null) {
        unset($_COOKIE[REMEMBER_COOKIE]);
    }
}

/** Nieuw onthouden apparaat: willekeurige sleutel; in de database alleen de hash. */
function remember_create(int $userId): void
{
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    q('INSERT INTO remember_tokens (user_id, selector, token_hash, device, ip, last_used, mfa) VALUES (?, ?, ?, ?, ?, ?, ?)', [
        $userId, $selector, hash('sha256', $validator), device_name(), mb_substr(client_ip(), 0, 45), now(), !empty($_SESSION['mfa']) ? 1 : 0,
    ]);
    $_SESSION['remember_id'] = (int) db()->lastInsertId();
    $_SESSION['remember_value'] = "$selector:$validator";
    $_SESSION['remember_touch'] = time();
    remember_cookie("$selector:$validator");
}

/**
 * Inloggen met de cookie. De sleutel wordt daarbij vervangen. Een oude sleutel die opnieuw
 * opduikt (gestolen cookie?) maakt het apparaat ongeldig. Geen 2FA nodig: dit apparaat is vertrouwd. Van buiten je interne
 * netwerken (als 2FA daar verplicht is) alleen een apparaat dat destijds met 2FA is onthouden.
 */
/** Waarom een onthouden apparaat niet automatisch binnenkwam (voor een uitleg op het inlogscherm, 1.85.1) */
function remember_refused(?string $why = null): ?string
{
    static $r = null;
    if ($why !== null) {
        $r = $why;
    }
    return $r;
}

function remember_login(): ?array
{
    $c = (string) ($_COOKIE[REMEMBER_COOKIE] ?? '');
    if (!preg_match('/^([0-9a-f]{24}):([0-9a-f]{64})$/', $c, $m)) {
        if ($c !== '') {
            remember_cookie(null);
        }
        return null;
    }
    $t = q('SELECT r.*, u.username, u.role, u.locked_at, u.locked_until, u.local_only FROM remember_tokens r JOIN users u ON u.id = r.user_id WHERE r.selector = ?', [$m[1]])->fetch();
    if ($t && (int) $t['local_only'] && !Https::internal()) {
        remember_refused('local_only');
        return null;   // account alleen voor de interne netwerken: van buiten niet automatisch inloggen (het apparaat blijft bewaard)
    }
    if ($t && Security::accountLocked($t) && !Security::fromLan()) {
        remember_refused('locked');
        return null;   // account geblokkeerd: niet automatisch inloggen (het apparaat blijft bewaard voor na het deblokkeren)
    }
    if ($t && !Stealth::userAllowed((int) $t['user_id'])) {
        return null;   // van buiten op een apparaat dat niet voor dit account is toegestaan (het onthouden apparaat blijft)
    }
    if ($t && !(int) $t['mfa'] && Https::mfaRequired()) {
        remember_refused('mfa');
        return null;   // van buiten alleen een apparaat dat met 2FA is onthouden; het apparaat blijft bewaard voor thuis
    }
    if (!$t || strtotime($t['last_used']) < time() - REMEMBER_DAYS * 86400) {
        if ($t) {
            q('DELETE FROM remember_tokens WHERE id = ?', [$t['id']]);
        }
        remember_refused($t ? 'expired' : 'unknown');
        remember_cookie(null);
        return null;
    }
    $hash = hash('sha256', $m[2]);
    $fresh = hash_equals($t['token_hash'], $hash);
    // De vorige sleutel blijft geldig tot de nieuwe één keer terug is gezien (1.85.1): een telefoon die het antwoord met de
    // nieuwe cookie miste (browser 's nachts in slaap, verbinding weg), wordt zo niet meer als gestolen cookie gezien
    $prev = !$fresh && $t['prev_hash'] && hash_equals($t['prev_hash'], $hash);
    if (!$fresh && !$prev) {
        // Een sleutel die al vervangen én bevestigd is: waarschijnlijk een gekopieerde cookie → apparaat vergeten
        q('DELETE FROM remember_tokens WHERE id = ?', [$t['id']]);
        remember_cookie(null);
        remember_refused('reused');
        Security::unauthorized('login', t('Oude sleutel van een onthouden apparaat gebruikt; dat apparaat is vergeten'),
            [t('gebruiker') => $t['username'], t('apparaat') => $t['device'] ?: '?']);
        return null;
    }
    session_regenerate_id(true);
    unset($_SESSION['lan_auto'], $_SESSION['no_lan_auto']);
    $_SESSION['auth_at'] = time();
    $_SESSION['remember_id'] = (int) $t['id'];
    $_SESSION['remember_touch'] = time();
    $_SESSION['mfa'] = (int) $t['mfa'] === 1;
    $value = $c;   // de cookie zoals hij binnenkwam
    if ($fresh && !$t['prev_hash'] && (!$t['rotated_at'] || strtotime((string) $t['rotated_at']) < time() - 86400)) {
        // Hooguit één keer per dag een nieuwe sleutel; de huidige blijft geldig tot de nieuwe terugkomt
        $validator = bin2hex(random_bytes(32));
        q('UPDATE remember_tokens SET token_hash = ?, prev_hash = ?, rotated_at = ? WHERE id = ?', [hash('sha256', $validator), $t['token_hash'], now(), $t['id']]);
        $value = "{$m[1]}:$validator";
    } elseif ($fresh && $t['prev_hash']) {
        q('UPDATE remember_tokens SET prev_hash = NULL WHERE id = ?', [$t['id']]);   // de nieuwe sleutel is aangekomen
    } elseif ($prev && strtotime((string) $t['rotated_at']) < time() - 60) {
        // De nieuwe cookie is nooit aangekomen: nog een keer een nieuwe (de vorige blijft geldig tot die terugkomt).
        // Binnen 60 s is het een gelijktijdig verzoek; dat krijgt de nieuwe via het andere antwoord.
        $validator = bin2hex(random_bytes(32));
        q('UPDATE remember_tokens SET token_hash = ?, rotated_at = ? WHERE id = ?', [hash('sha256', $validator), now(), $t['id']]);
        $value = "{$m[1]}:$validator";
    }
    q('UPDATE remember_tokens SET last_used = ?, ip = ? WHERE id = ?', [now(), mb_substr(client_ip(), 0, 45), $t['id']]);
    $_SESSION['remember_value'] = $value;
    remember_cookie($value);   // ook bij dezelfde sleutel: weer 30 dagen geldig
    q('UPDATE users SET last_login = ? WHERE id = ?', [now(), $t['user_id']]);
    Security::loginOk(['username' => $t['username']], 'onthouden apparaat');
    $_SESSION['user'] = ['id' => (int) $t['user_id'], 'username' => $t['username'], 'role' => $t['role']];
    session_track($_SESSION['user'], 'remember');
    return $_SESSION['user'];
}

/**
 * Tijdens een sessie: bestaat het apparaat nog (niet "vergeten")? Elke 10 minuten ook
 * "laatst gebruikt" en de vervaldatum van de cookie bijwerken (30 dagen vanaf nu).
 */
function remember_touch(): bool
{
    $id = (int) $_SESSION['remember_id'];
    if (!q('SELECT 1 FROM remember_tokens WHERE id = ?', [$id])->fetchColumn()) {
        unset($_SESSION['remember_id'], $_SESSION['remember_value']);
        remember_cookie(null);
        return false;
    }
    if (time() - (int) ($_SESSION['remember_touch'] ?? 0) > 600) {
        q('UPDATE remember_tokens SET last_used = ?, ip = ? WHERE id = ?', [now(), mb_substr(client_ip(), 0, 45), $id]);
        $_SESSION['remember_touch'] = time();
        if (!empty($_SESSION['remember_value'])) {
            remember_cookie($_SESSION['remember_value']);
        }
    }
    return true;
}

/** Leesbare naam voor het apparaat, uit de User-Agent: "Safari op iPhone". */
function device_name(): string
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $os = match (true) {
        str_contains($ua, 'iPhone') => 'iPhone',
        str_contains($ua, 'iPad') => 'iPad',
        str_contains($ua, 'Android') => 'Android',
        str_contains($ua, 'Windows') => 'Windows',
        str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
        str_contains($ua, 'CrOS') => 'Chromebook',
        str_contains($ua, 'Linux') => 'Linux',
        default => t('onbekend systeem'),
    };
    $browser = match (true) {
        str_contains($ua, 'Edg/') => 'Edge',
        str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
        str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
        str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS') => 'Firefox',
        str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
        str_contains($ua, 'Safari/') => 'Safari',
        default => 'Browser',
    };
    return t('{browser} op {os}', ['browser' => $browser, 'os' => $os]);
}

// ------------------------------------------------------------------ ingelogde sessies (1.79.0)
// Elke sessie staat in user_sessions, zodat je (en een beheerder) ze kunt zien en uitloggen. Uitloggen werkt bij het
// volgende verzoek van dat apparaat: de regel is dan weg. Een onthouden apparaat wordt bij uitloggen ook vergeten.

/** Hoe lang een sessie zonder verzoek actief telt (zo lang bewaart PHP de sessie ook) */
/** Keuzes voor "Uitloggen na … zonder activiteit" (minuten, 1.85.0) */
const SESSION_IDLE = [30, 120, 480, 1440];

/** Na hoeveel seconden zonder activiteit een sessie vervalt ("onthoud mij" logt daarna vanzelf weer in) */
function session_ttl(): int
{
    static $ttl = null;
    if ($ttl === null) {
        try {
            $m = (int) setting('session_idle_minutes', '120');
        } catch (Throwable) {
            $m = 120;   // nog geen database (setup)
        }
        $ttl = 60 * (in_array($m, SESSION_IDLE, true) ? $m : 120);
    }
    return $ttl;
}

/** Deze sessie vastleggen. how: password, 2fa, remember, lan, of existing (al ingelogd vóór 1.79.0) */
function session_track(array $user, string $how): void
{
    session_end();   // een vorige sessie in dezelfde browser (bv. LAN, daarna met je account)
    $key = bin2hex(random_bytes(32));
    q('INSERT INTO user_sessions (sid_hash, user_id, username, how, remember_id, device, ip, created_at, last_seen) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
        hash('sha256', $key), !empty($user['id']) ? (int) $user['id'] : null, mb_substr((string) $user['username'], 0, 64), $how,
        !empty($_SESSION['remember_id']) ? (int) $_SESSION['remember_id'] : null, device_name(), mb_substr(client_ip(), 0, 45), now(), now(),
    ]);
    $_SESSION['sess_row'] = (int) db()->lastInsertId();
    $_SESSION['sess_key'] = $key;
    $_SESSION['sess_touch'] = time();
}

/** Bestaat deze sessie nog (niet uitgelogd)? Hooguit eens per minuut "laatst actief" en het IP bijwerken. */
function session_alive(array $user): bool
{
    if (empty($_SESSION['sess_row'])) {
        // Automatisch op het LAN (nu terug met de cookie), of al ingelogd vóór 1.79.0: nu ook in de lijst
        session_track($user, !empty($_SESSION['lan_auto']) ? 'lan' : 'existing');
        return true;
    }
    $r = q('SELECT sid_hash, last_seen FROM user_sessions WHERE id = ?', [(int) $_SESSION['sess_row']])->fetch();
    if (!$r || !hash_equals((string) $r['sid_hash'], hash('sha256', (string) ($_SESSION['sess_key'] ?? '')))) {
        unset($_SESSION['sess_row'], $_SESSION['sess_key']);
        return false;
    }
    // Te lang stil (ook als PHP de sessie nog niet heeft opgeruimd): verlopen, zoals de lijst het ook toont
    if (strtotime((string) $r['last_seen']) < time() - session_ttl()) {
        session_end();
        return false;
    }
    if (time() - (int) ($_SESSION['sess_touch'] ?? 0) > 60) {
        q('UPDATE user_sessions SET last_seen = ?, ip = ?, remember_id = COALESCE(?, remember_id) WHERE id = ?',
            [now(), mb_substr(client_ip(), 0, 45), !empty($_SESSION['remember_id']) ? (int) $_SESSION['remember_id'] : null, (int) $_SESSION['sess_row']]);
        $_SESSION['sess_touch'] = time();
    }
    return true;
}

/** Deze sessie uit de lijst halen (uitloggen, of de sessie vervalt) */
function session_end(): void
{
    if (!empty($_SESSION['sess_row'])) {
        q('DELETE FROM user_sessions WHERE id = ? AND sid_hash = ?', [(int) $_SESSION['sess_row'], hash('sha256', (string) ($_SESSION['sess_key'] ?? ''))]);
    }
    unset($_SESSION['sess_row'], $_SESSION['sess_key'], $_SESSION['sess_touch']);
}

/** Id van de sessie van dit verzoek (0 = geen) */
function session_current(): int
{
    return (int) ($_SESSION['sess_row'] ?? 0);
}

/**
 * Ingelogde apparaten: actieve sessies, en onthouden apparaten die nu geen actieve sessie hebben (die loggen bij
 * het volgende bezoek vanzelf in). $userId null = van iedereen.
 * @return list<array> kind (session|device), id, user_id, username, how, device, ip, internal, since, last, remembered, current
 */
function session_list(?int $userId): array
{
    $nets = trusted_networks();
    $out = [];
    $active = [];
    $rows = q('SELECT id, user_id, username, how, remember_id, device, ip, created_at, last_seen FROM user_sessions WHERE last_seen > ?'
        . ($userId !== null ? ' AND user_id = ?' : '') . ' ORDER BY last_seen DESC',
        array_merge([date('Y-m-d H:i:s', time() - session_ttl())], $userId !== null ? [$userId] : []))->fetchAll();
    $tokens = [];
    foreach (q('SELECT r.id, r.user_id, u.username, r.device, r.ip, r.created_at, r.last_used, r.mfa FROM remember_tokens r JOIN users u ON u.id = r.user_id'
        . ($userId !== null ? ' WHERE r.user_id = ?' : '') . ' ORDER BY r.last_used DESC', $userId !== null ? [$userId] : [])->fetchAll() as $t) {
        $tokens[(int) $t['id']] = $t;
    }
    foreach ($rows as $r) {
        $rid = (int) $r['remember_id'];
        $remembered = $rid && isset($tokens[$rid]);
        if ($remembered) {
            $active[$rid] = true;
        }
        $out[] = ['kind' => 'session', 'id' => (int) $r['id'], 'user_id' => $r['user_id'] !== null ? (int) $r['user_id'] : null, 'username' => $r['username'],
            'how' => $r['how'], 'device' => $r['device'], 'ip' => $r['ip'], 'internal' => $r['ip'] !== '' && ip_in_list($r['ip'], $nets),
            'since' => $r['created_at'], 'last' => $r['last_seen'], 'remembered' => $remembered, 'current' => (int) $r['id'] === session_current()];
    }
    foreach ($tokens as $id => $t) {
        if (!isset($active[$id])) {
            $out[] = ['kind' => 'device', 'id' => $id, 'user_id' => (int) $t['user_id'], 'username' => $t['username'], 'how' => 'remember',
                'device' => $t['device'], 'ip' => $t['ip'], 'internal' => $t['ip'] !== '' && ip_in_list($t['ip'], $nets),
                'since' => $t['created_at'], 'last' => $t['last_used'], 'remembered' => true, 'current' => false];
        }
    }
    return $out;
}

/**
 * Uitloggen: sessies en onthouden apparaten weghalen, behalve de sessie (en het onthouden apparaat) van dit verzoek.
 * $where: 'user' (alles van $id), 'session' (één sessie, $id) of 'all' (iedereen). @return aantal
 */
function session_logout(string $where, int $id = 0): int
{
    $me = session_current();
    $myToken = (int) ($_SESSION['remember_id'] ?? 0);
    if ($where === 'session') {
        $tok = (int) q('SELECT remember_id FROM user_sessions WHERE id = ?', [$id])->fetchColumn();
        $n = q('DELETE FROM user_sessions WHERE id = ? AND id <> ?', [$id, $me])->rowCount();
        if ($n && $tok && $tok !== $myToken) {
            q('DELETE FROM remember_tokens WHERE id = ?', [$tok]);
        }
        return $n;
    }
    $cond = $where === 'user' ? 'user_id = ?' : '1 = 1';
    $args = $where === 'user' ? [$id] : [];
    $n = q("DELETE FROM user_sessions WHERE $cond AND id <> ?", array_merge($args, [$me]))->rowCount();
    $n += q("DELETE FROM remember_tokens WHERE $cond AND id <> ?", array_merge($args, [$myToken]))->rowCount();
    return $n;
}

function logout(): void
{
    start_session();
    session_end();
    // Uitloggen = ook dit apparaat niet meer onthouden
    if (!empty($_SESSION['remember_id'])) {
        q('DELETE FROM remember_tokens WHERE id = ?', [(int) $_SESSION['remember_id']]);
    }
    remember_cookie(null);
    $_SESSION = [];
    session_destroy();
}

/** Moet deze gebruiker eerst een nieuw wachtwoord kiezen (het huidige staat in een datalek)? */
function must_change_password(?array $user): bool
{
    if (!$user || empty($user['id']) || is_lan_session()) {
        return false;
    }
    return (bool) q('SELECT pw_must_change FROM users WHERE id = ?', [$user['id']])->fetchColumn();
}

function csrf_token(): string
{
    start_session();
    return $_SESSION['csrf'];
}
