<?php

/**
 * Command-line SNMP check. Run this on the XAMPP PC, not through Apache.
 * The community is read from the argument and is not written to a log.
 *
 * php snmp_probe.php 10.106.23.210 COMMUNITY 1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this check from the command line.');
}

$host = $argv[1] ?? '';
$community = $argv[2] ?? '';
$version = $argv[3] ?? '1';
$port = isset($argv[4]) ? (int) $argv[4] : 161;
if (!filter_var($host, FILTER_VALIDATE_IP) || $community === '' || !in_array($version, ['1', '2c'], true) || $port < 1 || $port > 65535) {
    fwrite(STDERR, "Usage: php snmp_probe.php ADDRESS COMMUNITY 1\n");
    exit(1);
}

require __DIR__ . '/includes/snmp_client.php';

echo 'sockets extension: ' . (function_exists('socket_create') ? 'yes' : 'no') . PHP_EOL;
echo 'snmp extension: ' . (function_exists('snmpget') ? 'yes' : 'no') . PHP_EOL;
echo 'target: ' . $host . ':' . $port . ' version ' . $version . PHP_EOL;

try {
    $value = snmp_v2c_get($host, $port, $community, '1.3.6.1.2.1.1.1.0', 5.0, $version === '1' ? 0 : 1);
    echo 'sysDescr: ' . $value . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(2);
}
