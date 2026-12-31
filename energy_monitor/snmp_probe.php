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

$snmpVersion = $version === '1' ? 0 : 1;
echo 'sockets extension: ' . (function_exists('socket_create') ? 'yes' : 'no') . PHP_EOL;
echo 'snmp extension: ' . (function_exists('snmpget') ? 'yes' : 'no') . PHP_EOL;
echo 'target: ' . $host . ':' . $port . ' version ' . $version . PHP_EOL;
echo 'community length: ' . strlen($community) . ' (case-sensitive)' . PHP_EOL;

$ping = stripos(PHP_OS, 'WIN') === 0
    ? 'ping -n 1 -w 2000 ' . escapeshellarg($host)
    : 'ping -c 1 -W 2 ' . escapeshellarg($host);
exec($ping, $pingLines, $pingCode);
echo 'ping: ' . ($pingCode === 0 ? 'reply' : 'no reply') . PHP_EOL;

$ok = false;
if (function_exists('snmpget')) {
    try {
        $value = snmp_extension_get($host, $port, $community, '1.3.6.1.2.1.1.1.0', 5.0, $snmpVersion === 0);
        echo 'snmp extension sysDescr: ' . $value . PHP_EOL;
        $ok = true;
    } catch (Throwable $e) {
        echo 'snmp extension: ' . $e->getMessage() . PHP_EOL;
    }
}

try {
    $value = snmp_raw_get($host, $port, $community, '1.3.6.1.2.1.1.1.0', 5.0, $snmpVersion);
    echo 'raw UDP sysDescr: ' . $value . PHP_EOL;
    $ok = true;
} catch (Throwable $e) {
    echo 'raw UDP: ' . $e->getMessage() . PHP_EOL;
}

if (!$ok) {
    fwrite(STDERR, "No SNMP reply. Confirm the community matches the MIB browser, including capital letters. If ping works and the MIB browser works on this PC, allow C:\\xampp\\php\\php.exe through Windows Firewall for UDP.\n");
    exit(2);
}
exit(0);
