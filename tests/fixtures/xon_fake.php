<?php
// Nagemaakte XposedOrNot voor de PHP-tests (1.387.0): php -S 127.0.0.1:<poort> tests/fixtures/xon_fake.php
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if ($p === '/v1/breaches') {
    echo json_encode(['status' => 'success', 'exposedBreaches' => [
        ['breachID' => 'Adobe', 'breachedDate' => '2013-10-01T00:00:00+00:00', 'addedDate' => '2023-11-08T06:30:03+00:00', 'domain' => 'adobe.com',
            'exposedData' => ['Usernames', 'Passwords', 'Email addresses'], 'exposedRecords' => 152403035, 'verified' => true, 'sensitive' => false,
            'exposureDescription' => 'Adobe <b>lek</b>'],
        ['breachID' => 'MCBans', 'breachedDate' => '2016-10-01T00:00:00+00:00', 'domain' => 'mcbans.com', 'exposedData' => ['Email addresses', 'IP addresses'],
            'exposedRecords' => 120485, 'verified' => true],
        ['breachID' => 'linkedin', 'breachedDate' => '2012-05-05T00:00:00+00:00', 'domain' => 'linkedin.com', 'exposedData' => ['Passwords'], 'exposedRecords' => 1],
    ]]);
    exit;
}
if (str_starts_with($p, '/v1/check-email/')) {
    $e = rawurldecode(substr($p, 16));
    if ($e === 'lek@voorbeeld.test') {
        echo json_encode(['breaches' => [['Adobe', 'MCBans', 'linkedin', 'rare<naam>']]]);
    } elseif ($e === 'traag@voorbeeld.test') {
        http_response_code(429);
        echo '{}';
    } else {
        echo json_encode(['Error' => 'Not found', 'email' => null]);
    }
    exit;
}
http_response_code(404);
echo '{}';
