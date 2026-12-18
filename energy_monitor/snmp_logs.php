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
if (!sees_all_sites()) {
    header('Location: dashboard.php');
    exit;
}
$deviceId = (int) ($_GET['device'] ?? 0);
$sql = 'SELECT l.polled_at, l.ok, l.detail, d.device_name, d.branch_name FROM snmp_poll_logs l INNER JOIN snmp_devices d ON d.id = l.device_id';
$params = [];
if ($deviceId > 0) {
    $sql .= ' WHERE l.device_id = ?';
    $params[] = $deviceId;
}
$sql .= ' ORDER BY l.id DESC LIMIT 200';
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$devices = $conn->query('SELECT id, device_name FROM snmp_devices ORDER BY device_name')->fetchAll(PDO::FETCH_ASSOC);
include 'includes/header.php';
include 'includes/sidebar.php';
?>
<div class="content">
<h1 class="page-title">SNMP polling logs</h1>
<p class="page-lead">The last 200 poll attempts. Logs older than 90 days are removed. Readings older than 180 days are removed.</p>
<form method="get" class="row g-2 mb-3">
    <div class="col-md-4">
        <select class="form-select" name="device" onchange="this.form.submit()">
            <option value="0">All devices</option>
            <?php foreach ($devices as $device) { ?>
            <option value="<?= (int) $device['id'] ?>" <?= $deviceId === (int) $device['id'] ? 'selected' : '' ?>><?= htmlspecialchars($device['device_name']) ?></option>
            <?php } ?>
        </select>
    </div>
</form>
<div class="table-card p-2">
<table class="table table-sm mb-0">
<thead><tr><th>Time</th><th>Device</th><th>Location</th><th>Result</th><th>Detail</th></tr></thead>
<tbody>
<?php if ($rows === []) { ?><tr><td colspan="5">No polls have been run.</td></tr><?php } ?>
<?php foreach ($rows as $row) { ?>
<tr>
    <td><?= htmlspecialchars((string) $row['polled_at']) ?></td>
    <td><?= htmlspecialchars($row['device_name']) ?></td>
    <td><?= htmlspecialchars($row['branch_name']) ?></td>
    <td><?= (int) $row['ok'] === 1 ? 'OK' : 'Failed' ?></td>
    <td><?= htmlspecialchars($row['detail']) ?></td>
</tr>
<?php } ?>
</tbody>
</table>
</div>
</div>
<?php include 'includes/footer.php'; ?>
