<?php

session_start();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}
require 'config/db.php';
require 'includes/auth_helpers.php';
require 'includes/enterprise.php';
ems_enterprise_ensure($conn);

$sql = "SELECT * FROM snmp_devices WHERE category = 'TRANSMITTER'";
$params = [];
if (!sees_all_sites()) {
    [$clause, $params] = scope_branch_clause('branch_name');
    $sql .= $clause;
}
$sql .= ' ORDER BY device_name';
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

$online = 0;
$offline = 0;
$alarming = 0;
$failed = 0;
$lastOk = null;
foreach ($devices as &$device) {
    $device = ems_snmp_public_row($device);
    $fresh = $device['last_ok_at'] && (time() - strtotime((string) $device['last_ok_at'])) <= max(120, (int) $device['poll_seconds'] * 2);
    $device['online'] = $fresh && (int) $device['last_poll_ok'] === 1;
    if ($device['online']) {
        $online++;
    } else {
        $offline++;
    }
    if ((int) $device['last_poll_ok'] === 0) {
        $failed++;
    }
    if ($device['last_ok_at'] && ($lastOk === null || $device['last_ok_at'] > $lastOk)) {
        $lastOk = $device['last_ok_at'];
    }
    $count = $conn->prepare('SELECT COUNT(*) FROM snmp_alarms WHERE device_id = ? AND status = "active"');
    $count->execute([(int) $device['id']]);
    $device['alarms'] = (int) $count->fetchColumn();
    if ($device['alarms'] > 0) {
        $alarming++;
    }
}
unset($device);
$total = count($devices);
$availability = $total > 0 ? $online / $total * 100 : null;

include 'includes/header.php';
include 'includes/sidebar.php';
?>
<div class="content">
<h1 class="page-title">Transmitter monitoring</h1>
<p class="page-lead">FM transmitters registered as SNMP devices. A transmitter is online only after a successful poll inside twice its interval. Parameters without a configured OID are not shown.</p>
<div class="kpi-grid">
    <div class="panel"><h2>Transmitters</h2><div class="kpi-value"><?= $total ?></div></div>
    <div class="panel"><h2>Online</h2><div class="kpi-value"><?= $online ?></div></div>
    <div class="panel"><h2>Offline</h2><div class="kpi-value"><?= $offline ?></div></div>
    <div class="panel"><h2>Active alarms</h2><div class="kpi-value"><?= $alarming ?></div></div>
    <div class="panel"><h2>Poll failures</h2><div class="kpi-value"><?= $failed ?></div></div>
    <div class="panel"><h2>Availability</h2><div class="kpi-value"><?= $availability === null ? '—' : number_format($availability, 0) . '%' ?></div><div class="kpi-note">Last successful poll <?= $lastOk ? htmlspecialchars((string) $lastOk) : 'none' ?></div></div>
</div>
<?php if ($devices === []) { ?>
<div class="empty-state">No transmitter is registered. Add an SNMP device with category TRANSMITTER and the manufacturer’s OIDs.</div>
<?php } ?>
<div class="site-board">
<?php foreach ($devices as $device) { ?>
    <a class="site-tile <?= $device['online'] ? 'eb' : 'down' ?>" href="transmitter.php?id=<?= (int) $device['id'] ?>">
        <strong><?= htmlspecialchars($device['device_name']) ?></strong>
        <em><?= $device['online'] ? 'Online' : 'Offline' ?><?= $device['alarms'] > 0 ? ' · ' . $device['alarms'] . ' alarm' . ($device['alarms'] === 1 ? '' : 's') : '' ?></em>
        <span><?= htmlspecialchars(($device['branch_name'] !== '' ? $device['branch_name'] . ' · ' : '') . ($device['last_ok_at'] ?: 'No successful poll')) ?></span>
    </a>
<?php } ?>
</div>
</div>
<?php include 'includes/footer.php'; ?>
