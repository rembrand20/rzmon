<?php
declare(strict_types=1);

/**
 * 1.410.0: de zware baan van de planner. Werk dat lang kan duren en niet elke minuut op tijd hoeft: back-up, van buitenaf,
 * de snelheidstests, datalekken, kwetsbaarheden, end-of-life en de netwerkscan. cron/run.php start dit elke minuut op de
 * achtergrond; loopt de vorige nog, dan stopt deze meteen. Zo houdt een lange kwetsbaarhedenscan of back-up de checks,
 * meldingen en incidenten niet meer op. Met een lagere voorrang (nice), zodat de webserver en de agentrapporten voorgaan.
 * De duur per onderdeel staat op Instellingen → Systeem → Resources als "zwaar: …".
 */
if (PHP_SAPI !== 'cli') {
    exit("Alleen via CLI\n");
}
require __DIR__ . '/../src/bootstrap.php';

if (!is_configured()) {
    exit(0);
}
$uid = function_exists('posix_geteuid') ? posix_geteuid() : get_current_user();
$lock = @fopen(sys_get_temp_dir() . "/rzmon-heavy-$uid.lock", 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);   // de vorige loopt nog
}
if (function_exists('proc_nice')) {
    @proc_nice(10);
}
try {
    if (Reserve::standby() || Reserve::handedOver()) {
        exit(0);   // de Standby, of de Active die het werk heeft overgedragen: niets zwaars doen
    }
} catch (Throwable) {
}
I18n::set(I18n::notifyLang());
save_setting('cron_heavy_at', now());

/** @param callable(): (string|int|bool|null) $fn */
function heavy_step(string $label, string $lap, callable $fn): void
{
    try {
        $msg = $fn();
        if (is_string($msg) && $msg !== '') {
            echo date('c') . " $msg\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, $label . ': ' . $e->getMessage() . "\n");
        try {
            SelfCheck::log('error', 'cron, ' . $label . ': ' . $e->getMessage(), $e->getFile(), $e->getLine());
        } catch (Throwable) {
        }
    }
    Perf::lap('zwaar:' . $lap);
}

Perf::lap('start');
heavy_step('Back-up', 'backup', static fn() => Backup::runScheduled());
heavy_step('Van buitenaf', 'buitenaf', static fn() => Exposure::cron());
heavy_step('Snelheidstest', 'internet', static fn() => Internet::cron());   // 1.157.0, standaard 4× per dag
heavy_step('Netwerksnelheid', 'netwerksnelheid', static fn() => NetSpeed::cron());   // 1.328.0
heavy_step('Datalekken', 'datalekken', static fn() => Hibp::cron());
heavy_step('Kwetsbaarheden', 'kwetsbaarheden', static fn() => Vulns::cron());
heavy_step('End-of-life', 'eol', static function (): null {
    Eol::daily();
    return null;
});
heavy_step('Netwerkscan', 'netwerkscan', static fn() => NetScan::cron());   // 1.103.0
