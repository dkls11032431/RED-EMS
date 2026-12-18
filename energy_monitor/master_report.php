<?php

session_start();

if(!isset($_SESSION['user']))
{
    header("Location: login.php");
    exit;
}

require 'config/db.php';
require 'includes/auth_helpers.php';
require 'includes/plant_standards.php';
require 'includes/enterprise.php';
ems_ensure_plant($conn);
ems_enterprise_ensure($conn);
if (!sees_all_sites()) {
    header('Location: consumption_report.php');
    exit;
}

try {
$totalBill = $conn->query("
    SELECT
        SUM(bill_amount) total_cost,
        SUM(common_units) total_units
    FROM eb_worksheets
")->fetch();
} catch (Throwable $e) {
$totalBill = ['total_cost' => 0, 'total_units' => 0];
}

$period = (string) ($_GET['period'] ?? 'monthly');
[$from, $to] = ems_period_bounds($period, (string) ($_GET['from'] ?? ''), (string) ($_GET['to'] ?? ''));
if (!empty($_GET['from']) && $period !== 'custom' && !isset($_GET['period'])) {
    $from = $_GET['from'];
    $to = $_GET['to'] ?? date('Y-m-d');
}
$companyData = $conn->prepare("
    SELECT company, SUM(bill_amount) total_cost
    FROM eb_worksheets
    WHERE bill_date IS NULL OR bill_date BETWEEN ? AND ?
    GROUP BY company
");
$companyData->execute([$from, $to]);

$companies = [];
$costs = [];

foreach($companyData as $row)
{
    $companies[] = $row['company'];
    $costs[] = $row['total_cost'];
}

$typeData = $conn->prepare("
    SELECT bill_type, SUM(bill_amount) total_cost
    FROM eb_worksheets
    WHERE bill_date IS NULL OR bill_date BETWEEN ? AND ?
    GROUP BY bill_type
");
$typeData->execute([$from, $to]);

$types = [];
$typeCosts = [];

foreach($typeData as $row)
{
    $types[] = $row['bill_type'];
    $typeCosts[] = $row['total_cost'];
}

/*
 | TODO: this query is fetched but nothing renders it yet.
 | Was this meant to be a third chart (units per state)?
 | Left the query here but not wired to any output until confirmed.
*/
$stateStmt = $conn->prepare("
    SELECT state_name, SUM(common_units) units
    FROM eb_worksheets
    WHERE bill_date IS NULL OR bill_date BETWEEN ? AND ?
    GROUP BY state_name
");
$stateStmt->execute([$from, $to]);
$stateData = $stateStmt->fetchAll(PDO::FETCH_ASSOC);

$dgSummary = ['CTI' => ['runs' => 0, 'kwh' => 0], 'OFFICE' => ['runs' => 0, 'kwh' => 0]];
try {
    $dgStmt = $conn->prepare("
        SELECT category, COUNT(*) runs, COALESCE(SUM(kwh), 0) kwh
        FROM dg_daily_log
        WHERE log_date BETWEEN ? AND ?
        GROUP BY category
    ");
    $dgStmt->execute([$from, $to]);
    foreach ($dgStmt as $row) {
        $key = $row['category'] === 'OFFICE' ? 'OFFICE' : 'CTI';
        $dgSummary[$key] = ['runs' => (int) $row['runs'], 'kwh' => (float) $row['kwh']];
    }
} catch (Throwable $e) {
    $dgSummary = ['CTI' => ['runs' => 0, 'kwh' => 0], 'OFFICE' => ['runs' => 0, 'kwh' => 0]];
}

include 'includes/header.php';
include 'includes/sidebar.php';

?>

<div class="content">

<h1 class="page-title">Management summary</h1>
<p class="page-lead">Saved EB and DG worksheets by company and bill type, plus CTI and Office diesel runs. South states are KAL. Other states are SAFL. BECIL and NON BECIL stay separate.</p>
<?php
$sla = ems_sla_report($conn, $from, $to);
$equipmentCounts = $conn->query("SELECT status, COUNT(*) c FROM equipment_assets GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$transmitterCounts = $conn->query("SELECT SUM(category='TRANSMITTER') total, SUM(category='TRANSMITTER' AND last_poll_ok=1) online FROM snmp_devices")->fetch(PDO::FETCH_ASSOC);
$snmpAlarms = (int) $conn->query("SELECT COUNT(*) FROM snmp_alarms WHERE status='active'")->fetchColumn();
$activeAlarms = 0;
try {
    $activeAlarms = (int) $conn->query("SELECT COUNT(*) FROM alarms WHERE status='ACTIVE'")->fetchColumn();
} catch (Throwable $e) {
    $activeAlarms = 0;
}
$periodBill = $conn->prepare('SELECT COALESCE(SUM(bill_amount),0) FROM eb_worksheets WHERE bill_month BETWEEN ? AND ?');
$periodBill->execute([substr($from, 0, 7), substr($to, 0, 7)]);
$periodCost = (float) $periodBill->fetchColumn();
$maintenanceDue = (int) $conn->query("SELECT COUNT(*) FROM equipment_assets WHERE next_maintenance IS NOT NULL AND next_maintenance < CURDATE()")->fetchColumn();
?>
<form method="get" class="panel mb-3">
    <div class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label">Period</label>
            <select class="form-select" name="period"><?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'yearly' => 'Yearly', 'custom' => 'Custom'] as $key => $label) { ?><option value="<?= $key ?>" <?= $period === $key ? 'selected' : '' ?>><?= $label ?></option><?php } ?></select>
        </div>
        <div class="col-md-3"><label class="form-label">From</label><input type="date" name="from" value="<?= htmlspecialchars($from) ?>" class="form-control"></div>
        <div class="col-md-3"><label class="form-label">To</label><input type="date" name="to" value="<?= htmlspecialchars($to) ?>" class="form-control"></div>
        <div class="col-md-3"><button class="btn btn-primary">Apply</button></div>
    </div>
    <div class="mt-2">
        <a class="btn btn-outline-secondary btn-sm" href="management_export.php?<?= htmlspecialchars(http_build_query(['period' => $period, 'from' => $from, 'to' => $to, 'format' => 'csv'])) ?>">CSV</a>
        <a class="btn btn-outline-secondary btn-sm" href="management_export.php?<?= htmlspecialchars(http_build_query(['period' => $period, 'from' => $from, 'to' => $to, 'format' => 'pdf'])) ?>">PDF</a>
    </div>
</form>
<div class="kpi-grid">
    <div class="panel"><h2>Equipment up</h2><div class="kpi-value"><?= (int) ($equipmentCounts['operational'] ?? 0) ?></div><div class="kpi-note"><?= (int) ($equipmentCounts['down'] ?? 0) ?> down · <?= (int) ($equipmentCounts['maintenance'] ?? 0) ?> in maintenance</div></div>
    <div class="panel"><h2>SLA compliance</h2><div class="kpi-value"><?= $sla['compliance'] === null ? '—' : number_format($sla['compliance'], 0) . '%' ?></div><div class="kpi-note"><?= (int) $sla['breaches'] ?> breaches · <?= (int) $sla['open'] ?> open</div></div>
    <div class="panel"><h2>Active energy alarms</h2><div class="kpi-value"><?= $activeAlarms ?></div></div>
    <div class="panel"><h2>Transmitters online</h2><div class="kpi-value"><?= (int) ($transmitterCounts['online'] ?? 0) ?></div><div class="kpi-note"><?= (int) ($transmitterCounts['total'] ?? 0) ?> registered · <?= $snmpAlarms ?> SNMP alarms</div></div>
    <div class="panel"><h2>Period expenditure</h2><div class="kpi-value"><?= number_format($periodCost, 0) ?></div><div class="kpi-note"><?= htmlspecialchars($from) ?> to <?= htmlspecialchars($to) ?></div></div>
    <div class="panel"><h2>Overdue maintenance</h2><div class="kpi-value"><?= $maintenanceDue ?></div></div>
</div>

<div class="kpi-grid">
    <div class="panel">
        <h2>Worksheet cost</h2>
        <div class="kpi-value">₹ <?= number_format((float) ($totalBill['total_cost'] ?? 0), 0) ?></div>
        <div class="kpi-note">All saved worksheets</div>
    </div>
    <div class="panel">
        <h2>Common units</h2>
        <div class="kpi-value"><?= number_format((float) ($totalBill['total_units'] ?? 0), 0) ?><span class="kpi-unit">kWh</span></div>
        <div class="kpi-note">All saved worksheets</div>
    </div>
    <div class="panel">
        <h2>CTI diesel runs</h2>
        <div class="kpi-value"><?= number_format($dgSummary['CTI']['kwh'], 1) ?><span class="kpi-unit">kWh</span></div>
        <div class="kpi-note"><?= (int) $dgSummary['CTI']['runs'] ?> saved runs in the date window</div>
    </div>
    <div class="panel">
        <h2>Office diesel runs</h2>
        <div class="kpi-value"><?= number_format($dgSummary['OFFICE']['kwh'], 1) ?><span class="kpi-unit">kWh</span></div>
        <div class="kpi-note"><?= (int) $dgSummary['OFFICE']['runs'] ?> saved runs in the date window</div>
    </div>
</div>

<div class="chart-split">
    <div class="panel">
        <h2>KAL and SAFL cost</h2>
        <?php if ($companies === []) { ?>
        <div class="empty-state">No worksheet amounts in this window.</div>
        <?php } else { ?>
        <canvas id="companyChart" height="160"></canvas>
        <?php } ?>
    </div>
    <div class="panel">
        <h2>BECIL, NON BECIL and DG</h2>
        <?php if ($types === []) { ?>
        <div class="empty-state">No bill types in this window.</div>
        <?php } else { ?>
        <canvas id="typeChart" height="160"></canvas>
        <?php } ?>
    </div>
</div>

<div class="panel">
    <h2>Units by state</h2>
    <?php if ($stateData === []) { ?>
    <div class="empty-state">No state totals in this window.</div>
    <?php } else { ?>
    <div class="table-responsive">
    <table class="table table-sm mb-0">
        <thead><tr><th>State</th><th class="text-end">Common units</th></tr></thead>
        <tbody>
        <?php foreach ($stateData as $row) { ?>
        <tr>
            <td><?= htmlspecialchars((string) $row['state_name']) ?></td>
            <td class="text-end"><?= number_format((float) $row['units'], 2) ?></td>
        </tr>
        <?php } ?>
        </tbody>
    </table>
    </div>
    <?php } ?>
    <p class="small text-muted mb-0 mt-2"><a href="dg_analytics.php">DG location comparison</a> · <a href="bill_analysis.php">Bill comparison</a></p>
</div>

</div>

<script>

const ctx = document.getElementById('companyChart');

if (ctx) new Chart(ctx, {
    type: 'pie',
    data: {
        labels: <?= json_encode($companies); ?>,
        datasets: [{
            label: 'Cost',
            data: <?= json_encode($costs); ?>,
            backgroundColor: [
                '#0d6efd',
                '#198754',
                '#ffc107',
                '#dc3545'
            ]
        }]
    },
    options: {
        responsive: true,
        plugins: {
            legend: {
                position: 'bottom'
            }
        }
    }
});

const typeCanvas = document.getElementById('typeChart');
if (typeCanvas) new Chart(
typeCanvas,
{
    type: 'doughnut',
    data: {
        labels: <?= json_encode($types); ?>,
        datasets: [{
            data: <?= json_encode($typeCosts); ?>
        }]
    }
});

</script>

<?php include 'includes/footer.php'; ?>