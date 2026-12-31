<?php

session_start();
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}

require 'config/db.php';
require 'includes/auth_helpers.php';
require 'includes/plant_standards.php';
require 'includes/enterprise.php';
require 'includes/activity_log.php';
require __DIR__ . '/../datacollector/decode_frame.php';
require_all_sites();
ems_ensure_plant($conn);
ems_enterprise_ensure($conn);
if (empty($_SESSION['ems_csrf'])) {
    $_SESSION['ems_csrf'] = bin2hex(random_bytes(16));
}
$assetNotice = '';
$assetError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_admin() && hash_equals($_SESSION['ems_csrf'], (string) ($_POST['csrf'] ?? ''))) {
    try {
        if (($_POST['action'] ?? '') === 'maintenance') {
            $conn->prepare('INSERT INTO equipment_maintenance (asset_id, performed_on, technician, notes, created_at) VALUES (?, ?, ?, ?, NOW())')
                ->execute([(int) $_POST['asset_id'], $_POST['performed_on'] ?: date('Y-m-d'), trim((string) ($_POST['technician'] ?? '')), trim((string) ($_POST['notes'] ?? ''))]);
            $conn->prepare('UPDATE equipment_assets SET last_maintenance = ? WHERE id = ?')->execute([$_POST['performed_on'] ?: date('Y-m-d'), (int) $_POST['asset_id']]);
            $assetNotice = 'Maintenance recorded.';
        } else {
            $code = strtoupper(trim((string) ($_POST['asset_code'] ?? '')));
            $name = trim((string) ($_POST['name'] ?? ''));
            if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code) || $name === '') {
                throw new RuntimeException('Equipment code and name are required.');
            }
            $values = [
                $code, $name, trim((string) ($_POST['category'] ?? 'GENERAL')),
                trim((string) ($_POST['manufacturer'] ?? '')), trim((string) ($_POST['model'] ?? '')), trim((string) ($_POST['serial_no'] ?? '')),
                ($_POST['installed_on'] ?? '') ?: null, trim((string) ($_POST['branch_name'] ?? '')), trim((string) ($_POST['department'] ?? '')),
                in_array($_POST['status'] ?? '', ['operational', 'down', 'maintenance'], true) ? $_POST['status'] : 'operational',
                ($_POST['warranty_until'] ?? '') ?: null, ($_POST['next_maintenance'] ?? '') ?: null,
                ($_POST['meter_id'] ?? '') === '' ? null : (int) $_POST['meter_id'], trim((string) ($_POST['asset_notes'] ?? '')),
            ];
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $conn->prepare('UPDATE equipment_assets SET asset_code=?, name=?, category=?, manufacturer=?, model=?, serial_no=?, installed_on=?, branch_name=?, department=?, status=?, warranty_until=?, next_maintenance=?, meter_id=?, notes=? WHERE id=?')
                    ->execute(array_merge($values, [$id]));
            } else {
                $conn->prepare('INSERT INTO equipment_assets (asset_code, name, category, manufacturer, model, serial_no, installed_on, branch_name, department, status, warranty_until, next_maintenance, meter_id, notes, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                    ->execute($values);
            }
            ems_log_event($conn, (string) $_SESSION['user'], 'equipment saved', 'asset_code', $code);
            $assetNotice = 'Equipment saved.';
        }
    } catch (Throwable $e) {
        $assetError = $e->getMessage();
    }
}

$groups = filter_location_groups(ems_location_groups($conn));
$classes = [
    'UPS' => 'UPS',
    'DG' => 'Diesel generator',
    'PUMP' => 'Pumps and motors',
    'LIGHT' => 'Lighting',
    'AC' => 'Air conditioning',
    'WATER' => 'Water and fuel',
    'TX' => 'Transformer',
    'SOLAR' => 'Solar',
];

function equipment_class(string $name): string
{
    $n = strtoupper($name);
    if (strpos($n, 'UPS') !== false) {
        return 'UPS';
    }
    if (preg_match('/PUMP|MOTOR/', $n)) {
        return 'PUMP';
    }
    if (preg_match('/LIGHT|LUMIN/', $n)) {
        return 'LIGHT';
    }
    if (preg_match('/WATER|FUEL TANK|DIESEL TANK|LEVEL/', $n)) {
        return 'WATER';
    }
    if (preg_match('/\bDG\b|DIESEL|GENERATOR/', $n)) {
        return 'DG';
    }
    if (preg_match('/\bAC\b|AHU|HVAC|CHILLER|CONDITION/', $n)) {
        return 'AC';
    }
    if (preg_match('/TRANSFORM|TXR|\bTX\b/', $n)) {
        return 'TX';
    }
    if (strpos($n, 'SOLAR') !== false || preg_match('/\bPV\b/', $n)) {
        return 'SOLAR';
    }
    return '';
}

$meters = [];
foreach ($groups['locations'] as $group) {
    foreach ($group['meters'] as $meter) {
        $class = equipment_class((string) $meter['meter_name']);
        if ($class === '' && stripos((string) $meter['meter_name'], 'DG') !== false) {
            $class = 'DG';
        }
        $meters[] = [
            'class' => $class,
            'meter_id' => (int) $meter['meter_id'],
            'meter_name' => $meter['meter_name'],
            'location' => $group['location'],
        ];
    }
}

$ids = array_column($meters, 'meter_id');
$last = [];
if ($ids !== []) {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("
        SELECT meter_id, MAX(reading_time) AS reading_time
        FROM meter_readings
        WHERE meter_id IN ($placeholders)
        GROUP BY meter_id
    ");
    $stmt->execute($ids);
    $last = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

include 'includes/header.php';
include 'includes/sidebar.php';
?>
<div class="content">
    <h1 class="page-title">Equipment monitoring</h1>
    <p class="page-lead">The register below is the equipment master. The meter panels stay tied to live samples and appear only when a meter name matches that class.</p>
    <?php if ($assetNotice !== '') { ?><div class="alert alert-success"><?= htmlspecialchars($assetNotice) ?></div><?php } ?>
    <?php if ($assetError !== '') { ?><div class="alert alert-danger"><?= htmlspecialchars($assetError) ?></div><?php } ?>
    <?php
    $assetFilter = trim((string) ($_GET['q'] ?? ''));
    $assetSql = 'SELECT * FROM equipment_assets WHERE 1=1';
    $assetParams = [];
    if (!sees_all_sites()) {
        [$clause, $scope] = scope_branch_clause('branch_name');
        $assetSql .= $clause;
        $assetParams = $scope;
    }
    if ($assetFilter !== '') {
        $assetSql .= ' AND (name LIKE ? OR asset_code LIKE ? OR branch_name LIKE ?)';
        $assetParams[] = '%' . $assetFilter . '%';
        $assetParams[] = '%' . $assetFilter . '%';
        $assetParams[] = '%' . $assetFilter . '%';
    }
    $assetSql .= ' ORDER BY name LIMIT 200';
    $assetStmt = $conn->prepare($assetSql);
    $assetStmt->execute($assetParams);
    $assetRows = $assetStmt->fetchAll(PDO::FETCH_ASSOC);
    $openAsset = null;
    if ((int) ($_GET['asset'] ?? 0) > 0) {
        foreach ($assetRows as $candidate) {
            if ((int) $candidate['id'] === (int) $_GET['asset']) {
                $openAsset = $candidate;
            }
        }
    }
    ?>
    <form method="get" class="row g-2 mb-3"><div class="col-md-4"><input class="form-control" name="q" value="<?= htmlspecialchars($assetFilter) ?>" placeholder="Search code, name, location"></div><div class="col-md-2"><button class="btn btn-outline-secondary">Search</button></div></form>
    <div class="table-card p-2 mb-3">
    <table class="table table-sm mb-0">
    <thead><tr><th>Code</th><th>Name</th><th>Category</th><th>Location</th><th>Department</th><th>Status</th><th>Warranty</th><th>Next maintenance</th></tr></thead>
    <tbody>
    <?php if ($assetRows === []) { ?><tr><td colspan="8">No equipment master records yet.</td></tr><?php } ?>
    <?php foreach ($assetRows as $asset) { ?>
    <tr>
        <td><a href="equipment.php?asset=<?= (int) $asset['id'] ?>"><?= htmlspecialchars($asset['asset_code']) ?></a></td>
        <td><?= htmlspecialchars($asset['name']) ?></td>
        <td><?= htmlspecialchars($asset['category']) ?></td>
        <td><?= htmlspecialchars($asset['branch_name']) ?></td>
        <td><?= htmlspecialchars($asset['department']) ?></td>
        <td><?= htmlspecialchars($asset['status']) ?></td>
        <td><?= htmlspecialchars((string) $asset['warranty_until']) ?></td>
        <td><?= htmlspecialchars((string) $asset['next_maintenance']) ?></td>
    </tr>
    <?php } ?>
    </tbody>
    </table>
    </div>
    <?php if ($openAsset) {
        $history = $conn->prepare('SELECT * FROM equipment_maintenance WHERE asset_id = ? ORDER BY performed_on DESC');
        $history->execute([(int) $openAsset['id']]);
        $historyRows = $history->fetchAll(PDO::FETCH_ASSOC);
        $linked = $conn->prepare('SELECT id, device_name FROM snmp_devices WHERE asset_id = ?');
        $linked->execute([(int) $openAsset['id']]);
        $linkedDevices = $linked->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="panel mb-3">
        <h2><?= htmlspecialchars($openAsset['name']) ?></h2>
        <p><?= htmlspecialchars($openAsset['manufacturer'] . ' ' . $openAsset['model']) ?> · Serial <?= htmlspecialchars($openAsset['serial_no']) ?> · Installed <?= htmlspecialchars((string) $openAsset['installed_on']) ?></p>
        <?php if ($linkedDevices === []) { ?><p class="text-muted">No SNMP device is linked.</p><?php } ?>
        <?php foreach ($linkedDevices as $linkedDevice) { ?><p><a href="snmp_devices.php?edit=<?= (int) $linkedDevice['id'] ?>"><?= htmlspecialchars($linkedDevice['device_name']) ?></a></p><?php } ?>
        <h3>Maintenance history</h3>
        <?php if ($historyRows === []) { ?><p class="text-muted">No maintenance is recorded.</p><?php } ?>
        <ul><?php foreach ($historyRows as $item) { ?><li><?= htmlspecialchars($item['performed_on'] . ' · ' . $item['technician'] . ' · ' . $item['notes']) ?></li><?php } ?></ul>
        <?php if (is_admin()) { ?>
        <form method="post" class="row g-2">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ems_csrf']) ?>">
            <input type="hidden" name="action" value="maintenance">
            <input type="hidden" name="asset_id" value="<?= (int) $openAsset['id'] ?>">
            <div class="col-md-3"><input class="form-control" type="date" name="performed_on" value="<?= htmlspecialchars(date('Y-m-d')) ?>"></div>
            <div class="col-md-3"><input class="form-control" name="technician" placeholder="Technician"></div>
            <div class="col-md-4"><input class="form-control" name="notes" placeholder="Work done"></div>
            <div class="col-md-2"><button class="btn btn-primary">Record</button></div>
        </form>
        <?php } ?>
    </div>
    <?php } ?>
    <?php if (is_admin()) { ?>
    <form method="post" class="panel mb-3">
        <h2>Add or update equipment</h2>
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ems_csrf']) ?>">
        <input type="hidden" name="id" value="<?= (int) ($openAsset['id'] ?? 0) ?>">
        <div class="row g-2">
            <div class="col-md-2"><input class="form-control" name="asset_code" placeholder="Code" required value="<?= htmlspecialchars((string) ($openAsset['asset_code'] ?? '')) ?>"></div>
            <div class="col-md-3"><input class="form-control" name="name" placeholder="Name" required value="<?= htmlspecialchars((string) ($openAsset['name'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" name="category" placeholder="Category" value="<?= htmlspecialchars((string) ($openAsset['category'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" name="manufacturer" placeholder="Manufacturer" value="<?= htmlspecialchars((string) ($openAsset['manufacturer'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" name="model" placeholder="Model" value="<?= htmlspecialchars((string) ($openAsset['model'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" name="serial_no" placeholder="Serial" value="<?= htmlspecialchars((string) ($openAsset['serial_no'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" name="branch_name" placeholder="Location" value="<?= htmlspecialchars((string) ($openAsset['branch_name'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" name="department" placeholder="Department" value="<?= htmlspecialchars((string) ($openAsset['department'] ?? '')) ?>"></div>
            <div class="col-md-2"><select class="form-select" name="status"><?php foreach (['operational', 'down', 'maintenance'] as $status) { ?><option <?= ($openAsset['status'] ?? '') === $status ? 'selected' : '' ?>><?= $status ?></option><?php } ?></select></div>
            <div class="col-md-2"><input class="form-control" type="date" name="installed_on" value="<?= htmlspecialchars((string) ($openAsset['installed_on'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" type="date" name="warranty_until" value="<?= htmlspecialchars((string) ($openAsset['warranty_until'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" type="date" name="next_maintenance" value="<?= htmlspecialchars((string) ($openAsset['next_maintenance'] ?? '')) ?>"></div>
            <div class="col-md-2"><input class="form-control" name="meter_id" placeholder="Meter id" value="<?= htmlspecialchars((string) ($openAsset['meter_id'] ?? '')) ?>"></div>
            <div class="col-md-4"><input class="form-control" name="asset_notes" placeholder="Notes" value="<?= htmlspecialchars((string) ($openAsset['notes'] ?? '')) ?>"></div>
            <div class="col-md-2"><button class="btn btn-primary">Save equipment</button></div>
        </div>
    </form>
    <?php } ?>

    <div class="equip-grid">
    <?php foreach ($classes as $key => $title) {
        $rows = array_values(array_filter($meters, function ($meter) use ($key) {
            return $meter['class'] === $key;
        }));
    ?>
        <section class="panel">
            <h2><?= htmlspecialchars($title) ?></h2>
            <?php if ($rows === []) { ?>
            <div class="empty-state">No <?= htmlspecialchars($title) ?> meter is registered for your locations. A meter appears here when its name contains the equipment type.</div>
            <?php } else { ?>
            <table class="table table-sm mb-0">
                <thead><tr><th>Location</th><th>Meter</th><th>Last sample</th><th>Link</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row) {
                    $when = $last[$row['meter_id']] ?? null;
                    $age = $when ? (time() - strtotime((string) $when)) / 60 : null;
                    $state = $when === null ? 'No data' : ($age <= 5 ? 'Live' : 'Stale');
                ?>
                <tr>
                    <td><?= htmlspecialchars($row['location']) ?></td>
                    <td><?= htmlspecialchars($row['meter_name']) ?></td>
                    <td><?= $when ? htmlspecialchars((string) $when) : '—' ?> <span class="status-pill <?= $state === 'Live' ? 'status-live' : ($state === 'Stale' ? 'status-stale' : 'status-offline') ?>"><?= $state ?></span></td>
                    <td><a href="dashboard.php?meter_id=<?= (int) $row['meter_id'] ?>">Open</a></td>
                </tr>
                <?php } ?>
                </tbody>
            </table>
            <?php } ?>
        </section>
    <?php } ?>
    </div>
</div>
<?php include 'includes/footer.php'; ?>
