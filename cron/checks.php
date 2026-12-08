<?php
declare(strict_types=1);

/**
 * 1.410.0: een deel van de checks van deze cron-ronde, gestart door cron/run.php (zie src/Workers.php).
 * Gebruik: php cron/checks.php 12,13,40  (check-id's, in deze volgorde). Verstuurt zelf geen meldingen: die gaan via de
 * wachtrij in de database, en de planner verstuurt ze als alle processen klaar zijn.
 */
if (PHP_SAPI !== 'cli') {
    exit("Alleen via CLI\n");
}
require __DIR__ . '/../src/bootstrap.php';

if (!is_configured()) {
    exit(1);
}
$ids = array_map('intval', explode(',', (string) ($argv[1] ?? '')));
if (function_exists('proc_nice')) {
    @proc_nice(2);   // de webserver en de agentrapporten gaan voor
}
try {
    I18n::set(I18n::notifyLang());
    I18n::forNotify(static fn() => Monitor::runIds($ids));
} catch (Throwable $e) {
    SelfCheck::log('error', 'checks-proces: ' . $e->getMessage(), $e->getFile(), $e->getLine());
    exit(1);
}
