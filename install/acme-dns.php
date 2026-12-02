<?php
declare(strict_types=1);

// Het DNS-servertje voor Let's Encrypt via DNS (zie src/AcmeDns.php). Start LetsEncrypt zelf, tijdens een aanvraag of
// vernieuwing, en stopt daarna (of na --max seconden). Alleen voor de naam _acme-challenge.<domein>.
//   php install/acme-dns.php --domain=<domein> --ns=<naam van deze server> [--port=8053] [--max=900]
if (PHP_SAPI !== 'cli') {
    exit("Alleen via CLI\n");
}
require __DIR__ . '/../src/bootstrap.php';

$o = getopt('', ['domain:', 'ns:', 'port:', 'max:']);
$domain = strtolower((string) ($o['domain'] ?? ''));
$ns = strtolower((string) ($o['ns'] ?? ''));
$port = (int) ($o['port'] ?? AcmeDns::port());
$max = max(10, min(3600, (int) ($o['max'] ?? 900)));
if (!LetsEncrypt::validDomain($domain) || !LetsEncrypt::validDomain($ns) || $port < 1 || $port > 65535) {
    fwrite(STDERR, "Gebruik: php install/acme-dns.php --domain=<domein> --ns=<naam> [--port=8053] [--max=900]\n");
    exit(2);
}
exit(AcmeDns::serve($domain, $ns, $port, time() + $max, static function (string $m): void {
    fwrite(STDOUT, '[' . date('H:i:s') . "] $m\n");
}));
