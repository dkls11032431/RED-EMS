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
ems_ensure_plant($conn);
ems_enterprise_ensure($conn);
if (!sees_all_sites()) {
    header('Location: dashboard.php');
    exit;
}
if (empty($_SESSION['ems_csrf'])) {
    $_SESSION['ems_csrf'] = bin2hex(random_bytes(16));
}

$notice = '';
$error = '';
$categories = ['TRANSMITTER', 'NETWORK', 'POWER', 'OTHER'];
$versions = ['1', '2c', '3'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_admin()) {
        $error = 'Only an administrator can change SNMP devices.';
    } elseif (!hash_equals($_SESSION['ems_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $error = 'The form expired. Reload the page and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'delete') {
                $id = (int) ($_POST['id'] ?? 0);
                $conn->prepare('DELETE FROM snmp_oids WHERE device_id = ?')->execute([$id]);
                $conn->prepare('DELETE FROM snmp_thresholds WHERE device_id = ?')->execute([$id]);
                $conn->prepare('DELETE FROM snmp_devices WHERE id = ?')->execute([$id]);
                $notice = 'SNMP device removed. Stored readings and poll logs were kept.';
            } elseif ($action === 'poll' || $action === 'test') {
                $result = ems_device_poll($conn, (int) ($_POST['id'] ?? 0), true);
                $notice = $result['detail'];
                if (!$result['ok']) {
                    $error = $result['detail'];
                    $notice = '';
                }
            } elseif ($action === 'oids') {
                $id = (int) ($_POST['id'] ?? 0);
                $save = $conn->prepare('INSERT INTO snmp_oids (device_id, parameter_key, label, oid, unit_label, enabled) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE oid = VALUES(oid), enabled = VALUES(enabled)');
                foreach (ems_transmitter_parameters() as $key => [$label, $unit]) {
                    $oid = trim((string) ($_POST['oid'][$key] ?? ''));
                    if ($oid !== '' && !preg_match('/^(?:\d+\.)+\d+$/', $oid)) {
                        throw new RuntimeException($label . ' OID must be numeric, for example 1.3.6.1.2.1.1.1.0.');
                    }
                    $save->execute([$id, $key, $label, $oid, $unit, isset($_POST['use'][$key]) ? 1 : 0]);
                    $low = $_POST['low'][$key] ?? '';
                    $high = $_POST['high'][$key] ?? '';
                    if ($low === '' && $high === '') {
                        $conn->prepare('DELETE FROM snmp_thresholds WHERE device_id = ? AND parameter_key = ?')->execute([$id, $key]);
                    } else {
                        $conn->prepare('INSERT INTO snmp_thresholds (device_id, parameter_key, low_limit, high_limit, severity, enabled) VALUES (?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE low_limit = VALUES(low_limit), high_limit = VALUES(high_limit), severity = VALUES(severity)')
                            ->execute([$id, $key, $low === '' ? null : (float) $low, $high === '' ? null : (float) $high, $_POST['severity'][$key] ?? 'major']);
                    }
                }
                $notice = 'OIDs and thresholds saved. Blank OIDs are not polled.';
            } elseif ($action === 'save') {
                $id = (int) ($_POST['id'] ?? 0);
                $code = strtoupper(trim((string) ($_POST['device_code'] ?? '')));
                $name = trim((string) ($_POST['device_name'] ?? ''));
                $category = (string) ($_POST['category'] ?? 'OTHER');
                $ip = trim((string) ($_POST['ip_address'] ?? ''));
                $port = (int) ($_POST['snmp_port'] ?? 161);
                $version = (string) ($_POST['snmp_version'] ?? '2c');
                $interval = max(30, (int) ($_POST['poll_seconds'] ?? 60));
                if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code) || $name === '' || !in_array($category, $categories, true) || !in_array($version, $versions, true)) {
                    throw new RuntimeException('Device code, name, category, and SNMP version are required.');
                }
                if (!ems_snmp_target_allowed($ip)) {
                    throw new RuntimeException('Use a plant address (10/8, 172.16/12, 192.168/16, or loopback). Public addresses stay blocked unless EMS_SNMP_ALLOW_PUBLIC=1.');
                }
                if ($port < 1 || $port > 65535) {
                    throw new RuntimeException('SNMP port is invalid.');
                }
                $community = (string) ($_POST['community'] ?? '');
                $fields = [
                    $code, $name, $category, $ip, $port, $version, $interval,
                    trim((string) ($_POST['branch_name'] ?? '')),
                    ($_POST['asset_id'] ?? '') === '' ? null : (int) $_POST['asset_id'],
                    trim((string) ($_POST['description'] ?? '')),
                    isset($_POST['enabled']) ? 1 : 0,
                    trim((string) ($_POST['v3_user'] ?? '')),
                    (string) ($_POST['v3_auth_proto'] ?? ''),
                    (string) ($_POST['v3_priv_proto'] ?? ''),
                ];
                if ($id > 0) {
                    $current = $conn->prepare('SELECT community_enc, v3_auth_enc, v3_priv_enc FROM snmp_devices WHERE id = ?');
                    $current->execute([$id]);
                    $old = $current->fetch(PDO::FETCH_ASSOC) ?: [];
                    $communityEnc = $community === '' ? (string) ($old['community_enc'] ?? '') : ems_credential_encrypt($community);
                    $auth = (string) ($_POST['v3_auth'] ?? '');
                    $priv = (string) ($_POST['v3_priv'] ?? '');
                    $conn->prepare('UPDATE snmp_devices SET device_code=?, device_name=?, category=?, ip_address=?, snmp_port=?, snmp_version=?, poll_seconds=?, branch_name=?, asset_id=?, description=?, enabled=?, v3_user=?, v3_auth_proto=?, v3_priv_proto=?, community_enc=?, v3_auth_enc=?, v3_priv_enc=? WHERE id=?')
                        ->execute(array_merge($fields, [
                            $communityEnc,
                            $auth === '' ? (string) ($old['v3_auth_enc'] ?? '') : ems_credential_encrypt($auth),
                            $priv === '' ? (string) ($old['v3_priv_enc'] ?? '') : ems_credential_encrypt($priv),
                            $id,
                        ]));
                    $notice = 'SNMP device updated.';
                } else {
                    $conn->prepare('INSERT INTO snmp_devices (device_code, device_name, category, ip_address, snmp_port, snmp_version, poll_seconds, branch_name, asset_id, description, enabled, v3_user, v3_auth_proto, v3_priv_proto, community_enc, v3_auth_enc, v3_priv_enc, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                        ->execute(array_merge($fields, [
                            ems_credential_encrypt($community),
                            ems_credential_encrypt((string) ($_POST['v3_auth'] ?? '')),
                            ems_credential_encrypt((string) ($_POST['v3_priv'] ?? '')),
                        ]));
                    $newId = (int) $conn->lastInsertId();
                    $oid = $conn->prepare('INSERT INTO snmp_oids (device_id, parameter_key, label, oid, unit_label, enabled) VALUES (?, ?, ?, ?, ?, ?)');
                    foreach (ems_transmitter_parameters() as $key => [$label, $unit]) {
                        $standard = ems_standard_oids()[$key] ?? '';
                        $oid->execute([$newId, $key, $label, $standard, $unit, $standard === '' ? 0 : 1]);
                    }
                    $notice = 'SNMP device added. MIB-2 system description and uptime are enabled. Manufacturer OIDs stay empty until you enter them.';
                }
                ems_log_event($conn, (string) $_SESSION['user'], 'snmp device saved', 'device_code', $code);
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$assets = $conn->query('SELECT id, asset_code, name FROM equipment_assets ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$devices = $conn->query('SELECT id, device_code, device_name, category, ip_address, snmp_port, snmp_version, poll_seconds, branch_name, enabled, last_poll_at, last_ok_at, last_poll_ok, last_error FROM snmp_devices ORDER BY device_name')->fetchAll(PDO::FETCH_ASSOC);
$editId = (int) ($_GET['edit'] ?? 0);
$edit = null;
$oids = [];
$thresholds = [];
if ($editId > 0) {
    $stmt = $conn->prepare('SELECT * FROM snmp_devices WHERE id = ?');
    $stmt->execute([$editId]);
    $edit = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($edit) {
        $edit = ems_snmp_public_row($edit);
        $oidStmt = $conn->prepare('SELECT * FROM snmp_oids WHERE device_id = ?');
        $oidStmt->execute([$editId]);
        foreach ($oidStmt as $row) {
            $oids[$row['parameter_key']] = $row;
        }
        $th = $conn->prepare('SELECT * FROM snmp_thresholds WHERE device_id = ?');
        $th->execute([$editId]);
        foreach ($th as $row) {
            $thresholds[$row['parameter_key']] = $row;
        }
    }
}

include 'includes/header.php';
include 'includes/sidebar.php';
?>
<div class="content">
<h1 class="page-title">SNMP devices</h1>
<p class="page-lead">Credentials are encrypted and are not shown again. Polling is limited to plant networks and one poll per device at a time. A reading appears only after the agent returns it. For SNMPv1, save the same read community used in the MIB browser before Test. A timeout means this PC did not receive the reply.</p>
<?php if ($notice !== '') { ?><div class="alert alert-success"><?= htmlspecialchars($notice) ?></div><?php } ?>
<?php if ($error !== '') { ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php } ?>

<div class="table-card p-2 mb-3">
<table class="table table-sm mb-0">
<thead><tr><th>Device</th><th>Address</th><th>Version</th><th>Location</th><th>Polling</th><th>Last result</th><th></th></tr></thead>
<tbody>
<?php if ($devices === []) { ?><tr><td colspan="7">No SNMP devices are registered.</td></tr><?php } ?>
<?php foreach ($devices as $device) { ?>
<tr>
    <td><?= htmlspecialchars($device['device_name']) ?><div class="small text-muted"><?= htmlspecialchars($device['device_code'] . ' · ' . $device['category']) ?></div></td>
    <td><?= htmlspecialchars($device['ip_address'] . ':' . $device['snmp_port']) ?></td>
    <td>v<?= htmlspecialchars($device['snmp_version']) ?></td>
    <td><?= htmlspecialchars($device['branch_name']) ?></td>
    <td><?= (int) $device['enabled'] === 1 ? 'Every ' . (int) $device['poll_seconds'] . 's' : 'Stopped' ?></td>
    <td><?= $device['last_poll_at'] ? htmlspecialchars((string) $device['last_poll_at']) : 'Never polled' ?><?php if ((int) $device['last_poll_ok'] === 0 && $device['last_error'] !== '') { ?><div class="small text-danger"><?= htmlspecialchars($device['last_error']) ?></div><?php } ?></td>
    <td class="text-nowrap">
        <a class="btn btn-sm btn-outline-secondary" href="snmp_devices.php?edit=<?= (int) $device['id'] ?>">Edit</a>
        <?php if (is_admin()) { ?>
        <form method="post" class="d-inline">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ems_csrf']) ?>">
            <input type="hidden" name="id" value="<?= (int) $device['id'] ?>">
            <button class="btn btn-sm btn-outline-primary" name="action" value="test">Test</button>
            <button class="btn btn-sm btn-outline-danger" name="action" value="delete" onclick="return confirm('Remove this SNMP device?');">Delete</button>
        </form>
        <?php } ?>
    </td>
</tr>
<?php } ?>
</tbody>
</table>
</div>

<?php if (is_admin()) { ?>
<form method="post" class="panel mb-3">
    <h2><?= $edit ? 'Edit device' : 'Add SNMP device' ?></h2>
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ems_csrf']) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
    <div class="row g-2">
        <div class="col-md-3"><label class="form-label">Device code</label><input class="form-control" name="device_code" required value="<?= htmlspecialchars((string) ($edit['device_code'] ?? '')) ?>"></div>
        <div class="col-md-3"><label class="form-label">Name</label><input class="form-control" name="device_name" required value="<?= htmlspecialchars((string) ($edit['device_name'] ?? '')) ?>"></div>
        <div class="col-md-3"><label class="form-label">Category</label>
            <select class="form-select" name="category"><?php foreach ($categories as $category) { ?><option <?= ($edit['category'] ?? '') === $category ? 'selected' : '' ?>><?= $category ?></option><?php } ?></select>
        </div>
        <div class="col-md-3"><label class="form-label">Location</label><input class="form-control" name="branch_name" value="<?= htmlspecialchars((string) ($edit['branch_name'] ?? '')) ?>"></div>
        <div class="col-md-3"><label class="form-label">IP address</label><input class="form-control" name="ip_address" required value="<?= htmlspecialchars((string) ($edit['ip_address'] ?? '')) ?>"></div>
        <div class="col-md-2"><label class="form-label">Port</label><input class="form-control" name="snmp_port" value="<?= htmlspecialchars((string) ($edit['snmp_port'] ?? 161)) ?>"></div>
        <div class="col-md-2"><label class="form-label">Version</label>
            <select class="form-select" name="snmp_version"><?php foreach ($versions as $version) { ?><option value="<?= $version ?>" <?= ($edit['snmp_version'] ?? '2c') === $version ? 'selected' : '' ?>>v<?= $version ?></option><?php } ?></select>
        </div>
        <div class="col-md-2"><label class="form-label">Interval (s)</label><input class="form-control" name="poll_seconds" value="<?= htmlspecialchars((string) ($edit['poll_seconds'] ?? 60)) ?>"></div>
        <div class="col-md-3"><label class="form-label">Equipment</label>
            <select class="form-select" name="asset_id"><option value="">None</option><?php foreach ($assets as $asset) { ?><option value="<?= (int) $asset['id'] ?>" <?= (int) ($edit['asset_id'] ?? 0) === (int) $asset['id'] ? 'selected' : '' ?>><?= htmlspecialchars($asset['asset_code'] . ' · ' . $asset['name']) ?></option><?php } ?></select>
        </div>
        <div class="col-md-4"><label class="form-label">Community (v1/v2c)</label><input class="form-control" name="community" type="password" placeholder="<?= !empty($edit['has_community']) ? 'Stored. Leave blank to keep it.' : 'Required for v1/v2c' ?>" autocomplete="new-password"></div>
        <div class="col-md-4"><label class="form-label">v3 user</label><input class="form-control" name="v3_user" value="<?= htmlspecialchars((string) ($edit['v3_user'] ?? '')) ?>"></div>
        <div class="col-md-2"><label class="form-label">v3 auth</label><select class="form-select" name="v3_auth_proto"><option value="">None</option><?php foreach (['MD5', 'SHA'] as $proto) { ?><option <?= ($edit['v3_auth_proto'] ?? '') === $proto ? 'selected' : '' ?>><?= $proto ?></option><?php } ?></select></div>
        <div class="col-md-2"><label class="form-label">v3 privacy</label><select class="form-select" name="v3_priv_proto"><option value="">None</option><?php foreach (['DES', 'AES'] as $proto) { ?><option <?= ($edit['v3_priv_proto'] ?? '') === $proto ? 'selected' : '' ?>><?= $proto ?></option><?php } ?></select></div>
        <div class="col-md-3"><label class="form-label">v3 auth secret</label><input class="form-control" type="password" name="v3_auth" autocomplete="new-password" placeholder="Leave blank to keep"></div>
        <div class="col-md-3"><label class="form-label">v3 privacy secret</label><input class="form-control" type="password" name="v3_priv" autocomplete="new-password" placeholder="Leave blank to keep"></div>
        <div class="col-md-6"><label class="form-label">Description</label><input class="form-control" name="description" value="<?= htmlspecialchars((string) ($edit['description'] ?? '')) ?>"></div>
        <div class="col-md-2"><label class="form-label">Enabled</label><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="enabled" <?= !isset($edit['enabled']) || (int) $edit['enabled'] === 1 ? 'checked' : '' ?>></div></div>
        <div class="col-md-2"><label class="form-label">&nbsp;</label><button class="btn btn-primary w-100">Save</button></div>
    </div>
</form>
<?php } ?>

<?php if ($edit && is_admin()) { ?>
<form method="post" class="panel">
    <h2>OIDs and thresholds for <?= htmlspecialchars($edit['device_name']) ?></h2>
    <p class="text-muted">Manufacturer parameters stay blank until you enter that model’s OID. Only a stored poll is displayed on the transmitter page.</p>
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ems_csrf']) ?>">
    <input type="hidden" name="action" value="oids">
    <input type="hidden" name="id" value="<?= (int) $edit['id'] ?>">
    <div class="table-responsive">
    <table class="table table-sm">
    <thead><tr><th>Poll</th><th>Parameter</th><th>OID</th><th>Low</th><th>High</th><th>Severity</th></tr></thead>
    <tbody>
    <?php foreach (ems_transmitter_parameters() as $key => [$label, $unit]) {
        $row = $oids[$key] ?? ['oid' => ems_standard_oids()[$key] ?? '', 'enabled' => isset(ems_standard_oids()[$key]) ? 1 : 0];
        $rule = $thresholds[$key] ?? [];
    ?>
    <tr>
        <td><input type="checkbox" name="use[<?= htmlspecialchars($key) ?>]" <?= (int) ($row['enabled'] ?? 0) === 1 ? 'checked' : '' ?>></td>
        <td><?= htmlspecialchars($label) ?><?= $unit !== '' ? ' (' . htmlspecialchars($unit) . ')' : '' ?></td>
        <td><input class="form-control form-control-sm" name="oid[<?= htmlspecialchars($key) ?>]" value="<?= htmlspecialchars((string) ($row['oid'] ?? '')) ?>" placeholder="Not configured"></td>
        <td><input class="form-control form-control-sm" name="low[<?= htmlspecialchars($key) ?>]" value="<?= htmlspecialchars((string) ($rule['low_limit'] ?? '')) ?>"></td>
        <td><input class="form-control form-control-sm" name="high[<?= htmlspecialchars($key) ?>]" value="<?= htmlspecialchars((string) ($rule['high_limit'] ?? '')) ?>"></td>
        <td><select class="form-select form-select-sm" name="severity[<?= htmlspecialchars($key) ?>]"><?php foreach (['critical', 'major', 'minor', 'info'] as $severity) { ?><option <?= ($rule['severity'] ?? 'major') === $severity ? 'selected' : '' ?>><?= $severity ?></option><?php } ?></select></td>
    </tr>
    <?php } ?>
    </tbody>
    </table>
    </div>
    <button class="btn btn-primary">Save OIDs</button>
</form>
<?php } ?>
</div>
<?php include 'includes/footer.php'; ?>
