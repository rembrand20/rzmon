<?php
declare(strict_types=1);

/**
 * RzSense bijwerken vanuit de webinterface (Instellingen → ⬆ RzSense bijwerken).
 *
 * - Eén keer per dag (of met "Nu controleren") het nieuwste versienummer en de changelog van GitHub halen.
 * - Bijwerken: de webpagina zet alleen /var/lib/rzmon/update.request neer; de hulpdienst (root) voert dan
 *   install/rzmon-update.sh uit (back-up, git pull, install-rocky.sh). Zie install/install-helper.sh.
 * - Automatisch bijwerken: elke dag op een vast tijdstip, als er een nieuwere versie is.
 */
final class Updater
{
    private const DIR = Installer::HELPER_DIR;
    private const CHECK_EVERY = 86400;

    /** GitHub-repository en branch van deze installatie (uit .git), anders de standaard. */
    public static function source(): array
    {
        $repo = 'rembrand20/rzmon';
        $branch = 'main';
        $git = SM_ROOT . '/.git';
        if (preg_match('#url\s*=\s*(?:https://github\.com/|git@github\.com:)([\w.-]+/[\w.-]+?)(?:\.git)?\s*$#mi', (string) @file_get_contents("$git/config"), $m)) {
            $repo = $m[1];
        }
        if (preg_match('#^ref: refs/heads/([\w./-]+)#', (string) @file_get_contents("$git/HEAD"), $m)) {
            $branch = $m[1];
        }
        return [$repo, $branch];
    }

    /** Versie en changelog op GitHub ophalen (hooguit één keer per dag, tenzij $force). */
    public static function check(bool $force = false): array
    {
        $cache = json_decode((string) setting('update_cache', ''), true) ?: [];
        $every = !empty($cache['waiting']) ? 600 : self::CHECK_EVERY;   // 1.369.1: wacht een versie op zijn agents: elke 10 minuten kijken
        if (!$force && ($cache['checked_at'] ?? 0) > time() - $every) {
            return $cache;
        }
        [$repo, $branch] = self::source();
        $base = "https://raw.githubusercontent.com/$repo/$branch";
        $version = self::fetch("$base/VERSION");
        $okAt = $cache['ok_at'] ?? (empty($cache['error']) ? ($cache['checked_at'] ?? null) : null);   // laatst gelukt (Verbindingen en taken)
        $cache = ['checked_at' => time(), 'latest' => null, 'notes' => [], 'error' => null, 'ok_at' => $okAt];
        if ($version === null || !preg_match('/^\d+\.\d+\.\d+$/', trim($version))) {
            $cache['error'] = t('Kan de nieuwste versie niet ophalen van {url}', ['url' => "github.com/$repo"]);
        } else {
            $cache['latest'] = trim($version);
            $cache['ok_at'] = time();
            // 1.369.1: de agents van een nieuwe versie bouwt en ondertekent GitHub een paar minuten later, in een eigen commit.
            // Tot die er is, de versie nog niet aanbieden: anders levert RzSense agents die niet bij zijn eigen versie horen.
            if (version_compare($cache['latest'], RZMON_VERSION, '>') && ($why = self::agentsPending($base)) !== null) {
                $cache['waiting'] = ['version' => $cache['latest'], 'why' => $why];
                $cache['latest'] = RZMON_VERSION;
            }
            $md = (string) self::fetch("$base/CHANGELOG.md");
            if (version_compare($cache['latest'], RZMON_VERSION, '>')) {
                $cache['notes'] = self::notes($md);
            }
            $cache['versions'] = self::versions($md);   // 1.90.0: om een andere (ook oudere) versie te kiezen
        }
        save_setting('update_cache', json_encode($cache, JSON_UNESCAPED_UNICODE));
        return $cache;
    }

    /**
     * 1.369.1: worden de agents van de nieuwste versie nog gebouwd of ondertekend? Dan de reden, anders null.
     * De GitHub Actions schrijven welke versie ze bouwden (agent-win/dist/VERSION) en ondertekenden (agent/SIGNED_VERSION).
     * Zonder zo'n bestand (oudere repository) wordt er niet gewacht.
     */
    private static function agentsPending(string $base): ?string
    {
        $pairs = [['agent/VERSION', 'agent/SIGNED_VERSION', t('de agent wordt nog ondertekend')],
            ['agent-win/VERSION', 'agent-win/dist/VERSION', t('de Go-agent wordt nog gebouwd en ondertekend')]];
        foreach ($pairs as [$src, $mark, $why]) {
            $have = self::fetch("$base/$mark");
            $want = $have === null ? null : self::fetch("$base/$src");
            if ($have !== null && $want !== null && preg_match('/^\d+\.\d+\.\d+$/', trim($want)) && version_compare(trim($have), trim($want), '<')) {
                return $why;
            }
        }
        return null;
    }

    private static function fetch(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_USERAGENT => 'RzMon/' . RZMON_VERSION]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return is_string($body) && $code === 200 ? $body : null;
    }

    /** Alle versies uit de changelog (nieuwste eerst, hooguit 80): [['version' => …, 'date' => …], …] */
    private static function versions(string $md): array
    {
        preg_match_all('/^## (\d+\.\d+\.\d+)\s*(?:[–-]\s*(\S+))?/mu', $md, $m, PREG_SET_ORDER);
        return array_slice(array_map(static fn($x) => ['version' => $x[1], 'date' => $x[2] ?? ''], $m), 0, 80);
    }

    /** Changelog-secties van versies nieuwer dan deze (hooguit 15, nieuwste eerst). */
    private static function notes(string $md): array
    {
        $out = [];
        foreach (preg_split('/^## /m', $md) as $sec) {
            if (!preg_match('/^(\d+\.\d+\.\d+)\s*(?:[–-]\s*(\S+))?\s*\n(.*)$/su', $sec, $m) || !version_compare($m[1], RZMON_VERSION, '>')) {
                continue;
            }
            $out[] = ['version' => $m[1], 'date' => $m[2], 'text' => mb_substr(trim($m[3]), 0, 4000)];
            if (count($out) >= 15) {
                break;
            }
        }
        return $out;
    }

    /** null = bijwerken vanuit RzSense kan; anders de reden. */
    /**
     * 1.385.0: een container werkt zichzelf niet bij, maar de agent op de host kan het: hij vindt de container, ziet het
     * datavolume en zet hier update.agent neer (elke ronde). Daarin staat hoe de container draait (quadlet, compose).
     * @return array{agent: string, how: string, image: string, at: int}|null null = geen agent die het kan
     */
    public static function agentHelper(): ?array
    {
        if (!rz_container()) {
            return null;
        }
        $f = self::DIR . '/update.agent';
        $at = (int) @filemtime($f);
        if ($at < time() - 900) {
            return null;   // geen agent (meer) die dit volume ziet
        }
        $j = json_decode((string) @file_get_contents($f), true);
        if (!is_array($j) || !in_array($j['how'] ?? '', ['quadlet', 'compose'], true)) {
            return null;   // de agent ziet de container, maar kan hem niet opnieuw starten (zonder quadlet of compose)
        }
        return ['agent' => mb_substr((string) ($j['agent'] ?? ''), 0, 40), 'how' => (string) $j['how'], 'image' => mb_substr((string) ($j['image'] ?? ''), 0, 120), 'at' => $at];
    }

    /** 1.385.0: hoe deze installatie bijgewerkt wordt: git (hulpdienst), agent (container via de agent), of handmatig */
    public static function how(): string
    {
        return rz_container() ? (self::agentHelper() !== null ? 'agent' : 'manual') : (self::unavailable() === null ? 'git' : 'manual');
    }

    public static function unavailable(): ?string
    {
        if (rz_container()) {
            if (self::agentHelper() !== null) {
                return is_writable(self::DIR) ? null : t('RzSense kan niet schrijven in {dir}', ['dir' => self::DIR]);   // 1.385.0: via de agent
            }
            // 1.427.2: zeggen waarom de agent op deze server het niet doet (geen agent, te lang stil, of geen quadlet/compose)
            $f = self::DIR . '/update.agent';
            $at = (int) @filemtime($f);
            if ($at > 0 && $at >= time() - 900) {
                return t('RzSense draait als container zonder quadlet of compose: de agent op deze server kan hem niet opnieuw starten');
            }
            if ($at > 0) {
                return t('de agent op deze server heeft zich sinds {t} niet meer gemeld voor het bijwerken van de container (werk de agent bij)', ['t' => date('d-m H:i', $at)]);
            }
            return t('RzSense draait als container: bijwerken doe je met een nieuwe image');   // 1.281.0
        }
        if (!is_dir(SM_ROOT . '/.git')) {
            return t('RzSense is niet met install-rocky.sh (git) geïnstalleerd; werk handmatig bij');
        }
        if (!is_file(self::DIR . '/update.installed')) {
            return t('De hulpdienst voor bijwerken is nog niet geïnstalleerd');
        }
        if (!is_writable(self::DIR)) {
            return t('RzSense kan niet schrijven in {dir}', ['dir' => self::DIR]);
        }
        return null;
    }

    /** Voortgang van de laatste update (uit update.status), of null. */
    public static function status(): ?array
    {
        // 1.205.0: aangekondigd, de agents worden nog gewaarschuwd
        if ($hold = UpdateHold::status()) {
            return $hold;
        }
        $st = json_decode((string) @file_get_contents(self::DIR . '/update.status'), true);
        if (is_file(self::DIR . '/update.request')) {
            // Verzoek staat klaar; de hulpdienst heeft het nog niet opgepakt
            $at = (int) @filemtime(self::DIR . '/update.request');
            return ['state' => 'queued', 'step' => 'queued', 'message' => t('Wachten op de hulpdienst…'), 'at' => $at,
                'stuck' => $at < time() - 120];
        }
        // 1.206.1: net een update gevraagd, maar de hulpdienst heeft nog geen nieuwe stand geschreven (hij pakte het verzoek
        // net op, of het verzoek kwam nooit aan). Dan nooit de stand van de vórige update tonen: die zei "klaar", en het
        // venster herlaadde dan de pagina zonder dat er iets bijgewerkt was.
        $req = json_decode((string) setting('update_requested', ''), true);
        $reqAt = is_array($req) ? (int) ($req['at'] ?? 0) : 0;
        if ($reqAt > time() - 1800 && (!is_array($st) || (int) ($st['started'] ?? $st['at'] ?? 0) < $reqAt - 5)) {
            $err = json_decode((string) setting('update_request_error', ''), true);
            if (is_array($err) && (int) ($err['at'] ?? 0) >= $reqAt - 5) {
                return ['state' => 'error', 'step' => 'queued', 'message' => (string) ($err['msg'] ?? ''), 'at' => (int) $err['at']];
            }
            $hold = UpdateHold::get();
            $since = $hold && !empty($hold['started']) ? (int) $hold['started'] : $reqAt;
            return ['state' => 'queued', 'step' => 'queued', 'message' => t('Wachten op de hulpdienst…'), 'at' => $since,
                'stuck' => $since < time() - 120, 'waiting' => true];
        }
        if (!is_array($st)) {
            return null;
        }
        // Loopt hij nog? Het script (vanaf 1.56.1, "hb") raakt het statusbestand elke 10 seconden aan. Zonder dat
        // teken van leven (afgebroken, server herstart) blijft de status anders altijd "bezig".
        if ($st['state'] === 'running') {
            $age = time() - (int) @filemtime(self::DIR . '/update.status');
            if ($age > (!empty($st['hb']) ? 90 : 1200)) {
                $st['state'] = 'error';
                $st['stale'] = true;
                $st['message'] = t('De update geeft al {n} minuten geen teken van leven (afgebroken?). Kijk in het logboek; RzSense zelf werkt gewoon door.', ['n' => max(1, intdiv($age, 60))]);
            }
        }
        return $st;
    }

    public static function running(): bool
    {
        $st = self::status();
        // 1.206.1: de hulpdienst pakte een verzoek niet op (hangt al 2 minuten): opnieuw proberen mag
        if ($st && !empty($st['waiting']) && !empty($st['stuck'])) {
            return false;
        }
        // Een update die al een half uur "bezig" is, is waarschijnlijk afgebroken
        return $st && in_array($st['state'], ['queued', 'running'], true) && ($st['state'] === 'queued' || (int) $st['at'] > time() - 1800);
    }

    /** Update aanvragen. @return true|string */
    public static function request(bool $backup, string $by, ?string $version = null): true|string
    {
        // Een bepaalde versie (1.90.0; leeg = de nieuwste): alleen een versie uit de changelog van GitHub
        if ($version !== null && $version !== '') {
            $known = array_column((array) (self::check()['versions'] ?? []), 'version');
            // 1.397.1: de lijst wordt maar eens per dag opgehaald. Een versie die net uit is (bv. de Standby die de Active volgt)
            // staat er dan nog niet in: eerst opnieuw kijken, hooguit eens per 5 minuten.
            if (preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $version) && !in_array($version, $known, true)
                && (int) (self::check()['checked_at'] ?? 0) < time() - 300) {
                $known = array_column((array) (self::check(true)['versions'] ?? []), 'version');
            }
            if (!preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $version) || !in_array($version, $known, true)) {
                return t('Onbekende versie: {v}', ['v' => mb_substr($version, 0, 20)]);
            }
            if ($version === RZMON_VERSION) {
                return t('Deze versie is al geïnstalleerd');
            }
        }
        if ($why = self::unavailable()) {
            return $why;
        }
        if (self::running()) {
            return t('Er loopt al een update');
        }
        if (!is_writable(self::DIR)) {
            return t('Kan geen verzoek neerzetten in {dir}', ['dir' => self::DIR]);
        }
        // 1.385.0: een container via de agent heeft altijd een versienummer nodig (de image met dat nummer)
        if (rz_container() && ($version === null || $version === '')) {
            $version = (string) (self::check()['latest'] ?? '');
            if (!preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $version) || $version === RZMON_VERSION) {
                return t('Er is geen nieuwere versie');
            }
        }
        // 1.205.0: eerst de agents waarschuwen; het verzoek gaat naar de hulpdienst zodra ze het weten (UpdateHold::tick)
        UpdateHold::announce(['backup' => $backup, 'by' => $by, 'at' => time()] + ($version ? ['version' => $version] : []),
            RZMON_VERSION, $version ?: ((string) (self::check()['latest'] ?? '') ?: null));
        save_setting('update_requested', json_encode(['from' => RZMON_VERSION, 'to' => $version ?: null, 'by' => $by, 'at' => time()]));
        // Bewust een andere versie dan de nieuwste: automatisch bijwerken pauzeert tot je weer naar de nieuwste gaat
        $latest = (string) (self::check()['latest'] ?? '');
        save_setting('update_pinned', $version && $version !== $latest ? $version : '');
        return true;
    }

    /** Het verzoek voor de hulpdienst neerzetten (na de aankondiging aan de agents). @return true|string */
    public static function writeRequest(array $req): true|string
    {
        $tmp = self::DIR . '/update.request.tmp';
        if (file_put_contents($tmp, json_encode($req)) === false || !rename($tmp, self::DIR . '/update.request')) {
            return t('Kan geen verzoek neerzetten in {dir}', ['dir' => self::DIR]);
        }
        return true;
    }

    /** Vanuit cron (elke minuut): dagelijks controleren, en eventueel automatisch bijwerken. */
    /** 1.281.0: de commando's om de container bij te werken (Podman met quadlets, of compose) */
    public static function containerCommands(?string $version): array
    {
        $img = (string) (getenv('RZMON_IMAGE') ?: 'ghcr.io/rembrand20/rzsense');
        $tag = $version !== null && preg_match('/^\d+\.\d+\.\d+$/', $version) ? $version : 'latest';
        return ['image' => "$img:$tag",
            'podman' => "sudo podman pull $img:$tag && sudo systemctl restart rzsense",
            'compose' => 'podman compose pull rzsense && podman compose up -d rzsense'];
    }

    public static function cron(): ?string
    {
        $cache = self::check();
        if (rz_container()) {
            return null;   // 1.281.0: een container werkt zichzelf niet bij (melding in de app; zie update_info)
        }
        if (setting('update_auto', '0') !== '1' || setting('update_pinned', '') !== '' || empty($cache['latest']) || !version_compare($cache['latest'], RZMON_VERSION, '>')) {
            return null;
        }
        $time = (string) setting('update_time', '04:00');
        $due = strtotime(date('Y-m-d') . ' ' . (preg_match('/^\d{2}:\d{2}$/', $time) ? $time : '04:00'));
        // Eén poging per dag, in het eerste uur na het ingestelde tijdstip
        if (time() < $due || time() > $due + 3600 || setting('update_auto_day', '') === date('Y-m-d')) {
            return null;
        }
        save_setting('update_auto_day', date('Y-m-d'));
        $r = self::request(setting('update_backup', '1') === '1', 'automatisch');
        return $r === true ? t('Automatische update naar {v} gestart', ['v' => $cache['latest']]) : t('Automatische update niet gestart') . ": $r";
    }
}
