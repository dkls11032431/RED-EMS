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

$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $from = date('Y-m-01');
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $to = date('Y-m-d');
}
$branch = sees_all_sites() ? trim((string) ($_GET['branch'] ?? '')) : (user_branches()[0] ?? '');
if ($branch !== '' && !sees_all_sites() && !user_can_branch($branch)) {
    $branch = user_branches()[0] ?? '';
}
$category = trim((string) ($_GET['category'] ?? ''));
$status = trim((string) ($_GET['status'] ?? ''));
$report = ems_sla_report($conn, $from, $to, $branch);

$assetSql = 'SELECT * FROM equipment_assets WHERE 1=1';
$assetParams = [];
if ($branch !== '') {
    $assetSql .= ' AND branch_name = ?';
    $assetParams[] = $branch;
}
if ($category !== '') {
    $assetSql .= ' AND category = ?';
    $assetParams[] = $category;
}
if (in_array($status, ['operational', 'down', 'maintenance'], true)) {
    $assetSql .= ' AND status = ?';
    $assetParams[] = $status;
}
if (!sees_all_sites()) {
    [$clause, $scope] = scope_branch_clause('branch_name');
    $assetSql .= $clause;
    $assetParams = array_merge($assetParams, $scope);
}
$assetSql .= ' ORDER BY branch_name, name';
$assets = $conn->prepare($assetSql);
$assets->execute($assetParams);
$assetRows = $assets->fetchAll(PDO::FETCH_ASSOC);
$categories = $conn->query('SELECT DISTINCT category FROM equipment_assets ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);

include 'includes/header.php';
include 'includes/sidebar.php';
?>
<div class="content">
<h1 class="page-title">SLA monitoring</h1>
<p class="page-lead"><?= htmlspecialchars($report['note']) ?> Availability is the share of meters that stored a sample in the last five minutes.</p>
<form method="get" class="row g-2 mb-3">
    <div class="col-md-2"><label class="form-label">From</label><input class="form-control" type="date" name="from" value="<?= htmlspecialchars($from) ?>"></div>
    <div class="col-md-2"><label class="form-label">To</label><input class="form-control" type="date" name="to" value="<?= htmlspecialchars($to) ?>"></div>
    <div class="col-md-2"><label class="form-label">Location</label><input class="form-control" name="branch" value="<?= htmlspecialchars($branch) ?>"></div>
    <div class="col-md-2"><label class="form-label">Category</label>
        <select class="form-select" name="category"><option value="">All</option><?php foreach ($categories as $item) { ?><option <?= $category === $item ? 'selected' : '' ?>><?= htmlspecialchars($item) ?></option><?php } ?></select>
    </div>
    <div class="col-md-2"><label class="form-label">Status</label>
        <select class="form-select" name="status"><option value="">All</option><?php foreach (['operational', 'down', 'maintenance'] as $item) { ?><option <?= $status === $item ? 'selected' : '' ?>><?= $item ?></option><?php } ?></select>
    </div>
    <div class="col-md-2"><label class="form-label">&nbsp;</label><button class="btn btn-primary w-100">Apply</button></div>
</form>
<div class="kpi-grid">
    <div class="panel"><h2>SLA compliance</h2><div class="kpi-value"><?= $report['compliance'] === null ? '—' : number_format($report['compliance'], 0) . '%' ?></div></div>
    <div class="panel"><h2>Meter availability</h2><div class="kpi-value"><?= $report['availability'] === null ? '—' : number_format($report['availability'], 0) . '%' ?></div></div>
    <div class="panel"><h2>MTTR</h2><div class="kpi-value"><?= $report['mttr_minutes'] === null ? '—' : number_format($report['mttr_minutes'], 0) ?></div><div class="kpi-note">minutes</div></div>
    <div class="panel"><h2>MTBF</h2><div class="kpi-value"><?= $report['mtbf_hours'] === null ? '—' : number_format($report['mtbf_hours'], 1) ?></div><div class="kpi-note">hours between incidents</div></div>
    <div class="panel"><h2>Response / resolution</h2><div class="kpi-value"><?= $report['response_minutes'] === null ? '—' : number_format($report['response_minutes'], 0) ?></div><div class="kpi-note">same stored interval, minutes</div></div>
    <div class="panel"><h2>SLA breaches</h2><div class="kpi-value"><?= (int) $report['breaches'] ?></div><div class="kpi-note"><?= (int) $report['open'] ?> still open · downtime <?= $report['downtime_minutes'] === null ? '—' : number_format($report['downtime_minutes'], 0) ?> min</div></div>
</div>

<h2>Location performance</h2>
<div class="table-card p-2 mb-3">
<table class="table table-sm mb-0">
<thead><tr><th>Location</th><th class="text-end">Incidents</th><th class="text-end">Breaches</th></tr></thead>
<tbody>
<?php if ($report['by_location'] === []) { ?><tr><td colspan="3">No incidents in this period.</td></tr><?php } ?>
<?php foreach ($report['by_location'] as $site => $stats) { ?>
<tr><td><?= htmlspecialchars((string) $site) ?></td><td class="text-end"><?= (int) $stats['count'] ?></td><td class="text-end"><?= (int) ($stats['breaches'] ?? 0) ?></td></tr>
<?php } ?>
</tbody>
</table>
</div>

<h2>Equipment</h2>
<div class="table-card p-2">
<table class="table table-sm mb-0">
<thead><tr><th>Code</th><th>Name</th><th>Category</th><th>Location</th><th>Department</th><th>Status</th><th>Next maintenance</th></tr></thead>
<tbody>
<?php if ($assetRows === []) { ?><tr><td colspan="7">No equipment master records match this filter. Meter-class monitoring remains on the equipment page.</td></tr><?php } ?>
<?php foreach ($assetRows as $asset) { ?>
<tr>
    <td><?= htmlspecialchars($asset['asset_code']) ?></td>
    <td><a href="equipment.php?asset=<?= (int) $asset['id'] ?>"><?= htmlspecialchars($asset['name']) ?></a></td>
    <td><?= htmlspecialchars($asset['category']) ?></td>
    <td><?= htmlspecialchars($asset['branch_name']) ?></td>
    <td><?= htmlspecialchars($asset['department']) ?></td>
    <td><?= htmlspecialchars($asset['status']) ?></td>
    <td><?= htmlspecialchars((string) $asset['next_maintenance']) ?></td>
</tr>
<?php } ?>
</tbody>
</table>
</div>
</div>
<?php include 'includes/footer.php'; ?>
