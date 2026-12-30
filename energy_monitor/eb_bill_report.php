<?php

session_start();

if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}

require 'config/db.php';
require 'includes/auth_helpers.php';
require 'includes/bill_catalog.php';

bill_ensure($conn);

$company = strtoupper($_GET['company'] ?? '');
$type = strtoupper($_GET['type'] ?? '');
$branch = $_GET['branch'] ?? '';

$sql = "SELECT w.*, (
    SELECT SUM(COALESCE(l.debit_note, l.proportionate_amount))
    FROM eb_worksheet_lines l WHERE l.worksheet_id = w.id
) AS net_amount FROM eb_worksheets w WHERE w.bill_type IN ('BECIL', 'NON_BECIL', 'DG')";
$params = [];
if (in_array($company, ['KAL', 'SAFL'], true)) {
    $sql .= ' AND w.company = ?';
    $params[] = $company;
}
if (in_array($type, ['BECIL', 'NON_BECIL', 'DG'], true)) {
    $sql .= ' AND w.bill_type = ?';
    $params[] = $type;
}
if (!sees_all_sites()) {
    if ($branch !== '' && !user_can_branch($branch)) {
        $branch = '';
    }
    if ($branch === '') {
        [$clause, $scope] = scope_branch_clause('w.branch_name');
        $sql .= $clause;
        $params = array_merge($params, $scope);
    }
}
if ($branch !== '') {
    $sql .= ' AND w.branch_name = ?';
    $params[] = $branch;
}
$sql .= ' ORDER BY w.bill_month DESC, w.branch_name';
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include 'includes/header.php';
include 'includes/sidebar.php';
?>

<div class="content">

<h2>Energy worksheets</h2>
<p class="text-muted">EB and DG worksheets share this report. DG operations runtime stays in the operations log. Saved worksheets are not removed.</p>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-3">
        <label class="form-label">Bill type</label>
        <select name="type" class="form-select">
            <option value="">All</option>
            <option value="BECIL" <?= $type === 'BECIL' ? 'selected' : '' ?>>BECIL</option>
            <option value="NON_BECIL" <?= $type === 'NON_BECIL' ? 'selected' : '' ?>>Non-BECIL</option>
            <option value="DG" <?= $type === 'DG' ? 'selected' : '' ?>>DG worksheet</option>
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label">Company</label>
        <select name="company" class="form-select">
            <option value="">All</option>
            <option value="KAL" <?= $company === 'KAL' ? 'selected' : '' ?>>KAL (South)</option>
            <option value="SAFL" <?= $company === 'SAFL' ? 'selected' : '' ?>>SAFL (North)</option>
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label">Branch</label>
        <input type="text" name="branch" value="<?= htmlspecialchars($branch) ?>" class="form-control">
    </div>
    <div class="col-md-2">
        <label class="form-label">&nbsp;</label>
        <button class="btn btn-primary form-control">Search</button>
    </div>
</form>

<table class="table table-bordered table-striped bg-white">
    <thead>
        <tr>
            <th>Month</th>
            <th>Type</th>
            <th>Company</th>
            <th>State</th>
            <th>Branch</th>
            <th>Broadcasters</th>
            <th>Common units</th>
            <th>Bill amount</th>
            <th>Security deposit</th>
            <th>Interest on ASD</th>
            <th>Net bill amount</th>
            <th>Correction for</th>
            <th></th>
        </tr>
    </thead>
    <tbody>
    <?php if ($rows === []) { ?>
    <tr><td colspan="13">No EB worksheets saved yet.</td></tr>
    <?php } ?>
    <?php foreach ($rows as $row) {
        $open = 'bill_entry.php?' . http_build_query([
            'type' => $row['bill_type'],
            'company' => $row['company'],
            'state' => $row['state_name'],
            'branch' => $row['branch_name'],
            'month' => $row['bill_month'],
        ]);
    ?>
    <tr>
        <td><?= htmlspecialchars($row['bill_month']) ?></td>
        <td><?= htmlspecialchars($row['bill_type']) ?></td>
        <td><?= htmlspecialchars($row['company']) ?></td>
        <td><?= htmlspecialchars($row['state_name']) ?></td>
        <td><?= htmlspecialchars($row['branch_name']) ?></td>
        <td><?= (int) $row['broadcaster_count'] ?></td>
        <td class="text-end"><?= number_format((float) $row['common_units'], 2) ?></td>
        <td class="text-end"><?= bill_inr($row['bill_amount']) ?></td>
        <td class="text-end"><?= (float) ($row['security_deposit'] ?? 0) > 0 ? bill_inr($row['security_deposit']) : '–' ?></td>
        <td class="text-end"><?= (float) ($row['security_refund'] ?? 0) > 0 ? bill_inr(-1 * (float) $row['security_refund']) : '–' ?></td>
        <td class="text-end"><?= bill_inr($row['net_amount'] !== null ? $row['net_amount'] : ((float) $row['bill_amount'] + (float) ($row['security_deposit'] ?? 0) - (float) ($row['security_refund'] ?? 0))) ?></td>
        <td><?= htmlspecialchars((string) ($row['correction_month'] ?? '') ?: '–') ?></td>
        <td><a href="<?= htmlspecialchars($open) ?>">Open</a></td>
    </tr>
    <?php } ?>
    </tbody>
</table>

<p><a href="bill_analysis.php?type=BECIL">Open the management comparison</a></p>

</div>

<?php include 'includes/footer.php'; ?>
