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
if (empty($_SESSION['ems_csrf'])) {
    $_SESSION['ems_csrf'] = bin2hex(random_bytes(16));
}

$id = (int) ($_GET['id'] ?? 0);
$stmt = $conn->prepare('SELECT * FROM snmp_devices WHERE id = ? AND category = "TRANSMITTER"');
$stmt->execute([$id]);
$device = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$device || (!sees_all_sites() && !user_can_branch((string) $device['branch_name']))) {
    header('Location: transmitters.php');
    exit;
}
$device = ems_snmp_public_row($device);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && sees_all_sites() && hash_equals($_SESSION['ems_csrf'], (string) ($_POST['csrf'] ?? ''))) {
    $alarmId = (int) ($_POST['alarm_id'] ?? 0);
    $decision = (string) ($_POST['decision'] ?? '');
    if ($decision === 'ack') {
        $conn->prepare('UPDATE snmp_alarms SET status = "acknowledged", ack_at = NOW(), ack_by = ? WHERE id = ? AND device_id = ? AND status = "active"')
            ->execute([$_SESSION['user'], $alarmId, $id]);
    } elseif ($decision === 'resolve') {
        $conn->prepare('UPDATE snmp_alarms SET status = "resolved", resolved_at = NOW(), resolved_by = ?, notes = ? WHERE id = ? AND device_id = ?')
            ->execute([$_SESSION['user'], trim((string) ($_POST['notes'] ?? '')), $alarmId, $id]);
    } elseif ($decision === 'assign') {
        $conn->prepare('UPDATE snmp_alarms SET assigned_to = ? WHERE id = ? AND device_id = ?')
            ->execute([trim((string) ($_POST['assigned_to'] ?? '')), $alarmId, $id]);
    }
    header('Location: transmitter.php?id=' . $id . '&range=' . urlencode((string) ($_GET['range'] ?? '24h')));
    exit;
}

$range = (string) ($_GET['range'] ?? '24h');
$ranges = ['1h' => '-1 hour', '6h' => '-6 hours', '24h' => '-24 hours', '7d' => '-7 days', '30d' => '-30 days'];
if (isset($ranges[$range])) {
    $from = date('Y-m-d H:i:s', strtotime($ranges[$range]));
    $to = date('Y-m-d H:i:s');
} else {
    $range = 'custom';
    $from = ($_GET['from'] ?? date('Y-m-d')) . ' 00:00:00';
    $to = ($_GET['to'] ?? date('Y-m-d')) . ' 23:59:59';
}

$latest = $conn->prepare('SELECT r.parameter_key, r.value_text, r.polled_at, o.label, o.unit_label FROM snmp_readings r INNER JOIN snmp_oids o ON o.device_id = r.device_id AND o.parameter_key = r.parameter_key WHERE r.device_id = ? AND r.id IN (SELECT MAX(id) FROM snmp_readings WHERE device_id = ? GROUP BY parameter_key)');
$latest->execute([$id, $id]);
$current = $latest->fetchAll(PDO::FETCH_ASSOC);

$history = $conn->prepare('SELECT parameter_key, value_text, polled_at FROM snmp_readings WHERE device_id = ? AND polled_at BETWEEN ? AND ? AND parameter_key IN ("forward_power","reflected_power","temperature","voltage","current","vswr") ORDER BY polled_at');
$history->execute([$id, $from, $to]);
$series = [];
foreach ($history as $row) {
    if (!is_numeric($row['value_text'])) {
        continue;
    }
    $series[$row['parameter_key']][] = ['t' => $row['polled_at'], 'v' => (float) $row['value_text']];
}

$alarms = $conn->prepare('SELECT * FROM snmp_alarms WHERE device_id = ? ORDER BY id DESC LIMIT 50');
$alarms->execute([$id]);
$alarmRows = $alarms->fetchAll(PDO::FETCH_ASSOC);
$logs = $conn->prepare('SELECT * FROM snmp_poll_logs WHERE device_id = ? ORDER BY id DESC LIMIT 20');
$logs->execute([$id]);
$logRows = $logs->fetchAll(PDO::FETCH_ASSOC);
$asset = null;
if (!empty($device['asset_id'])) {
    $assetStmt = $conn->prepare('SELECT asset_code, name, manufacturer, model FROM equipment_assets WHERE id = ?');
    $assetStmt->execute([(int) $device['asset_id']]);
    $asset = $assetStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

include 'includes/header.php';
include 'includes/sidebar.php';
?>
<div class="content">
<h1 class="page-title"><?= htmlspecialchars($device['device_name']) ?></h1>
<p class="page-lead"><?= htmlspecialchars($device['device_code']) ?> · <?= htmlspecialchars($device['branch_name'] ?: 'No location') ?> · <?= htmlspecialchars($device['ip_address']) ?> · SNMPv<?= htmlspecialchars($device['snmp_version']) ?> · every <?= (int) $device['poll_seconds'] ?>s<?php if ($asset) { ?> · <?= htmlspecialchars($asset['manufacturer'] . ' ' . $asset['model']) ?><?php } ?></p>
<p class="text-muted">Last successful poll: <?= $device['last_ok_at'] ? htmlspecialchars((string) $device['last_ok_at']) : 'none' ?>. <?= htmlspecialchars((string) $device['description']) ?></p>

<form method="get" class="row g-2 mb-3">
    <input type="hidden" name="id" value="<?= $id ?>">
    <div class="col-md-3">
        <select class="form-select" name="range">
            <?php foreach (['1h' => 'Last 1 hour', '6h' => 'Last 6 hours', '24h' => 'Last 24 hours', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'custom' => 'Custom'] as $key => $label) { ?>
            <option value="<?= $key ?>" <?= $range === $key ? 'selected' : '' ?>><?= $label ?></option>
            <?php } ?>
        </select>
    </div>
    <div class="col-md-3"><input class="form-control" type="date" name="from" value="<?= htmlspecialchars(substr($from, 0, 10)) ?>"></div>
    <div class="col-md-3"><input class="form-control" type="date" name="to" value="<?= htmlspecialchars(substr($to, 0, 10)) ?>"></div>
    <div class="col-md-2"><button class="btn btn-primary">Apply</button></div>
</form>

<h2>Current readings</h2>
<?php if ($current === []) { ?>
<div class="empty-state">No SNMP value has been stored for this transmitter. Configure the manufacturer OIDs and run a test poll. Nothing on this page is estimated.</div>
<?php } else { ?>
<div class="param-grid">
<?php foreach ($current as $row) { ?>
    <div class="panel">
        <div class="param-name"><?= htmlspecialchars($row['label']) ?></div>
        <div class="metric-value"><?= htmlspecialchars($row['value_text']) ?><?= $row['unit_label'] !== '' ? ' ' . htmlspecialchars($row['unit_label']) : '' ?></div>
        <div class="kpi-note"><?= htmlspecialchars((string) $row['polled_at']) ?></div>
    </div>
<?php } ?>
</div>
<?php } ?>

<?php if ($series !== []) { ?>
<div class="panel mb-3"><h2>History</h2><canvas id="txChart" height="90"></canvas></div>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
const series = <?= json_encode($series, JSON_UNESCAPED_UNICODE) ?>;
const labels = [];
const sets = [];
const colours = ['#1f4b7a', '#b42318', '#b58105', '#157a3a', '#6d28d9', '#c2410c'];
let index = 0;
Object.keys(series).forEach(function (key) {
    series[key].forEach(function (point) {
        if (labels.indexOf(point.t) === -1) labels.push(point.t);
    });
});
labels.sort();
Object.keys(series).forEach(function (key) {
    const map = {};
    series[key].forEach(function (point) { map[point.t] = point.v; });
    sets.push({ label: key, data: labels.map(function (label) { return map[label] ?? null; }), borderColor: colours[index++ % colours.length], spanGaps: true });
});
new Chart(document.getElementById('txChart'), { type: 'line', data: { labels: labels, datasets: sets } });
</script>
<?php } ?>

<h2>Alarms</h2>
<div class="table-card p-2 mb-3">
<table class="table table-sm mb-0">
<thead><tr><th>Raised</th><th>Severity</th><th>Message</th><th>Value</th><th>Status</th><th>Assigned</th><th></th></tr></thead>
<tbody>
<?php if ($alarmRows === []) { ?><tr><td colspan="7">No transmitter alarms.</td></tr><?php } ?>
<?php foreach ($alarmRows as $alarm) { ?>
<tr>
    <td><?= htmlspecialchars((string) $alarm['raised_at']) ?></td>
    <td><?= htmlspecialchars($alarm['severity']) ?></td>
    <td><?= htmlspecialchars($alarm['message']) ?></td>
    <td><?= htmlspecialchars($alarm['actual_value']) ?></td>
    <td><?= htmlspecialchars($alarm['status']) ?><?= $alarm['ack_at'] ? ' · ack ' . htmlspecialchars((string) $alarm['ack_at']) : '' ?></td>
    <td><?= htmlspecialchars($alarm['assigned_to']) ?></td>
    <td>
        <?php if (sees_all_sites() && $alarm['status'] !== 'resolved') { ?>
        <form method="post" class="d-flex gap-1">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ems_csrf']) ?>">
            <input type="hidden" name="alarm_id" value="<?= (int) $alarm['id'] ?>">
            <input class="form-control form-control-sm" name="assigned_to" placeholder="Technician">
            <button class="btn btn-sm btn-outline-secondary" name="decision" value="assign">Assign</button>
            <button class="btn btn-sm btn-outline-primary" name="decision" value="ack">Ack</button>
            <button class="btn btn-sm btn-outline-success" name="decision" value="resolve">Resolve</button>
        </form>
        <?php } ?>
    </td>
</tr>
<?php } ?>
</tbody>
</table>
</div>

<h2>Communication history</h2>
<div class="table-card p-2">
<table class="table table-sm mb-0">
<thead><tr><th>Time</th><th>Result</th><th>Detail</th></tr></thead>
<tbody>
<?php if ($logRows === []) { ?><tr><td colspan="3">No poll has been recorded.</td></tr><?php } ?>
<?php foreach ($logRows as $log) { ?>
<tr><td><?= htmlspecialchars((string) $log['polled_at']) ?></td><td><?= (int) $log['ok'] === 1 ? 'OK' : 'Failed' ?></td><td><?= htmlspecialchars($log['detail']) ?></td></tr>
<?php } ?>
</tbody>
</table>
</div>
</div>
<?php include 'includes/footer.php'; ?>
