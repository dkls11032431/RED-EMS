<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Run this from the scheduler, not from the web.\n";
    exit;
}

require __DIR__ . '/config/db.php';
require __DIR__ . '/includes/enterprise.php';
ems_enterprise_ensure($conn);
$devices = $conn->query('SELECT id FROM snmp_devices WHERE enabled = 1')->fetchAll(PDO::FETCH_COLUMN);
foreach ($devices as $id) {
    $result = ems_device_poll($conn, (int) $id, false);
    echo $id . ' ' . ($result['ok'] ? 'ok' : 'fail') . ' ' . $result['detail'] . "\n";
}
