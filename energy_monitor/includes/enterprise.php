<?php

require_once __DIR__ . '/snmp_client.php';

function ems_enterprise_ensure(PDO $conn): void
{
    $conn->exec("
        CREATE TABLE IF NOT EXISTS equipment_assets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            asset_code VARCHAR(40) NOT NULL,
            name VARCHAR(120) NOT NULL,
            category VARCHAR(40) NOT NULL,
            manufacturer VARCHAR(80) NOT NULL DEFAULT '',
            model VARCHAR(80) NOT NULL DEFAULT '',
            serial_no VARCHAR(80) NOT NULL DEFAULT '',
            installed_on DATE NULL,
            branch_name VARCHAR(80) NOT NULL DEFAULT '',
            department VARCHAR(80) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'operational',
            warranty_until DATE NULL,
            last_maintenance DATE NULL,
            next_maintenance DATE NULL,
            meter_id INT NULL,
            notes VARCHAR(500) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_asset (asset_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->exec("
        CREATE TABLE IF NOT EXISTS equipment_maintenance (
            id INT AUTO_INCREMENT PRIMARY KEY,
            asset_id INT NOT NULL,
            performed_on DATE NOT NULL,
            technician VARCHAR(80) NOT NULL DEFAULT '',
            notes VARCHAR(500) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            KEY idx_asset (asset_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->exec("
        CREATE TABLE IF NOT EXISTS snmp_devices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            device_code VARCHAR(40) NOT NULL,
            device_name VARCHAR(120) NOT NULL,
            category VARCHAR(40) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            snmp_port INT NOT NULL DEFAULT 161,
            snmp_version VARCHAR(8) NOT NULL DEFAULT '2c',
            community_enc VARCHAR(512) NOT NULL DEFAULT '',
            v3_user VARCHAR(80) NOT NULL DEFAULT '',
            v3_auth_proto VARCHAR(16) NOT NULL DEFAULT '',
            v3_auth_enc VARCHAR(512) NOT NULL DEFAULT '',
            v3_priv_proto VARCHAR(16) NOT NULL DEFAULT '',
            v3_priv_enc VARCHAR(512) NOT NULL DEFAULT '',
            poll_seconds INT NOT NULL DEFAULT 60,
            branch_name VARCHAR(80) NOT NULL DEFAULT '',
            asset_id INT NULL,
            description VARCHAR(500) NOT NULL DEFAULT '',
            enabled TINYINT NOT NULL DEFAULT 1,
            last_poll_at DATETIME NULL,
            last_ok_at DATETIME NULL,
            last_poll_ok TINYINT NULL,
            last_error VARCHAR(255) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_snmp (device_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->exec("
        CREATE TABLE IF NOT EXISTS snmp_oids (
            id INT AUTO_INCREMENT PRIMARY KEY,
            device_id INT NOT NULL,
            parameter_key VARCHAR(40) NOT NULL,
            label VARCHAR(80) NOT NULL,
            oid VARCHAR(128) NOT NULL DEFAULT '',
            unit_label VARCHAR(16) NOT NULL DEFAULT '',
            enabled TINYINT NOT NULL DEFAULT 1,
            UNIQUE KEY uniq_oid (device_id, parameter_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->exec("
        CREATE TABLE IF NOT EXISTS snmp_readings (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            device_id INT NOT NULL,
            parameter_key VARCHAR(40) NOT NULL,
            value_text VARCHAR(255) NOT NULL,
            polled_at DATETIME NOT NULL,
            KEY idx_hist (device_id, parameter_key, polled_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->exec("
        CREATE TABLE IF NOT EXISTS snmp_poll_logs (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            device_id INT NOT NULL,
            ok TINYINT NOT NULL,
            detail VARCHAR(255) NOT NULL,
            polled_at DATETIME NOT NULL,
            KEY idx_log (device_id, polled_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->exec("
        CREATE TABLE IF NOT EXISTS snmp_thresholds (
            id INT AUTO_INCREMENT PRIMARY KEY,
            device_id INT NOT NULL,
            parameter_key VARCHAR(40) NOT NULL,
            low_limit DECIMAL(14,3) NULL,
            high_limit DECIMAL(14,3) NULL,
            severity VARCHAR(16) NOT NULL DEFAULT 'major',
            enabled TINYINT NOT NULL DEFAULT 1,
            UNIQUE KEY uniq_th (device_id, parameter_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->exec("
        CREATE TABLE IF NOT EXISTS snmp_alarms (
            id INT AUTO_INCREMENT PRIMARY KEY,
            device_id INT NOT NULL,
            parameter_key VARCHAR(40) NOT NULL,
            severity VARCHAR(16) NOT NULL,
            message VARCHAR(255) NOT NULL,
            actual_value VARCHAR(80) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            raised_at DATETIME NOT NULL,
            ack_at DATETIME NULL,
            ack_by VARCHAR(80) NOT NULL DEFAULT '',
            resolved_at DATETIME NULL,
            resolved_by VARCHAR(80) NOT NULL DEFAULT '',
            assigned_to VARCHAR(80) NOT NULL DEFAULT '',
            notes VARCHAR(500) NOT NULL DEFAULT '',
            KEY idx_alarm (device_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->exec("DELETE FROM snmp_readings WHERE polled_at < DATE_SUB(NOW(), INTERVAL 180 DAY)");
    $conn->exec("DELETE FROM snmp_poll_logs WHERE polled_at < DATE_SUB(NOW(), INTERVAL 90 DAY)");
}

function ems_transmitter_parameters(): array
{
    return [
        'on_off' => ['Transmitter on/off', ''],
        'forward_power' => ['Forward RF power', 'W'],
        'reflected_power' => ['Reflected RF power', 'W'],
        'vswr' => ['VSWR', ''],
        'frequency' => ['Frequency', 'MHz'],
        'temperature' => ['Temperature', 'C'],
        'voltage' => ['Voltage', 'V'],
        'current' => ['Current', 'A'],
        'exciter' => ['Exciter status', ''],
        'pa_status' => ['Power amplifier status', ''],
        'pa_temp' => ['PA module temperature', 'C'],
        'fan' => ['Fan status', ''],
        'cooling' => ['Cooling system', ''],
        'door' => ['Door status', ''],
        'fault' => ['Fault status', ''],
        'alarm' => ['Alarm status', ''],
        'sys_descr' => ['System description', ''],
        'sys_uptime' => ['System uptime', 'ticks'],
    ];
}

function ems_standard_oids(): array
{
    return [
        'sys_descr' => '1.3.6.1.2.1.1.1.0',
        'sys_uptime' => '1.3.6.1.2.1.1.3.0',
    ];
}

function ems_credential_key(): string
{
    $env = getenv('EMS_CREDENTIAL_KEY');
    if (is_string($env) && strlen($env) >= 16) {
        return hash('sha256', $env, true);
    }
    $path = dirname(__DIR__) . '/config/credential.key';
    if (!is_file($path)) {
        file_put_contents($path, random_bytes(32));
        @chmod($path, 0600);
    }
    $raw = (string) file_get_contents($path);
    return hash('sha256', $raw, true);
}

function ems_credential_encrypt(string $plain): string
{
    if ($plain === '') {
        return '';
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', ems_credential_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        throw new RuntimeException('Credential encryption failed.');
    }
    return base64_encode($iv . $tag . $cipher);
}

function ems_credential_decrypt(string $stored): string
{
    if ($stored === '') {
        return '';
    }
    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) < 28) {
        return '';
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', ems_credential_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? '' : $plain;
}

function ems_snmp_target_allowed(string $host): bool
{
    if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return false;
    }
    $cidrs = [
        ['127.0.0.0', 8],
        ['10.0.0.0', 8],
        ['172.16.0.0', 12],
        ['192.168.0.0', 16],
    ];
    if (getenv('EMS_SNMP_ALLOW_PUBLIC') === '1') {
        $blocked = [
            ['0.0.0.0', 8],
            ['169.254.0.0', 16],
            ['224.0.0.0', 4],
            ['240.0.0.0', 4],
        ];
        foreach ($blocked as [$base, $bits]) {
            if (ems_ipv4_in_cidr($host, $base, $bits)) {
                return false;
            }
        }
        return true;
    }
    foreach ($cidrs as [$base, $bits]) {
        if (ems_ipv4_in_cidr($host, $base, $bits)) {
            return true;
        }
    }
    return false;
}

function ems_ipv4_in_cidr(string $host, string $base, int $bits): bool
{
    $ip = unpack('N', inet_pton($host));
    $net = unpack('N', inet_pton($base));
    if ($ip === false || $net === false) {
        return false;
    }
    $mask = $bits <= 0 ? 0 : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
    return (($ip[1] & $mask) === ($net[1] & $mask));
}

function ems_snmp_public_row(array $row): array
{
    $row['has_community'] = ($row['community_enc'] ?? '') !== '';
    unset($row['community_enc'], $row['v3_auth_enc'], $row['v3_priv_enc']);
    return $row;
}

function ems_device_poll(PDO $conn, int $deviceId, bool $force = false): array
{
    $stmt = $conn->prepare('SELECT * FROM snmp_devices WHERE id = ?');
    $stmt->execute([$deviceId]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$device) {
        return ['ok' => false, 'detail' => 'Device not found.'];
    }
    if ((int) $device['enabled'] !== 1 && !$force) {
        return ['ok' => false, 'detail' => 'Polling is stopped for this device.'];
    }
    if (!$force && $device['last_poll_at']) {
        $elapsed = time() - strtotime((string) $device['last_poll_at']);
        if ($elapsed < (int) $device['poll_seconds']) {
            return ['ok' => (int) $device['last_poll_ok'] === 1, 'detail' => 'Polled recently. Next poll after the interval.'];
        }
    }
    $lock = $conn->query("SELECT GET_LOCK('ems_snmp_" . (int) $deviceId . "', 0)")->fetchColumn();
    if ((string) $lock !== '1') {
        return ['ok' => false, 'detail' => 'A poll is already running for this device.'];
    }
    $detail = '';
    $ok = false;
    try {
        if (!ems_snmp_target_allowed((string) $device['ip_address'])) {
            throw new RuntimeException('That address is outside the approved plant networks. Set EMS_SNMP_ALLOW_PUBLIC=1 only for an approved public range.');
        }
        if ($device['snmp_version'] === '3') {
            throw new RuntimeException('SNMPv3 is stored, but this server has no net-snmp PHP extension, so a v3 session was not opened.');
        }
        $community = ems_credential_decrypt((string) $device['community_enc']);
        if ($community === '') {
            throw new RuntimeException('No community string is stored.');
        }
        $oids = $conn->prepare('SELECT parameter_key, oid FROM snmp_oids WHERE device_id = ? AND enabled = 1 AND oid <> ""');
        $oids->execute([$deviceId]);
        $rows = $oids->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            throw new RuntimeException('No OIDs are configured. Standard MIB-2 OIDs can be added for a connectivity test.');
        }
        $stored = 0;
        $errors = [];
        $insert = $conn->prepare('INSERT INTO snmp_readings (device_id, parameter_key, value_text, polled_at) VALUES (?, ?, ?, NOW())');
        foreach ($rows as $row) {
            try {
                $snmpVersion = $device['snmp_version'] === '1' ? 0 : 1;
                $value = snmp_v2c_get((string) $device['ip_address'], (int) $device['snmp_port'], $community, (string) $row['oid'], 2.0, $snmpVersion);
                $insert->execute([$deviceId, $row['parameter_key'], substr($value, 0, 255)]);
                ems_snmp_threshold($conn, $device, (string) $row['parameter_key'], $value);
                $stored++;
            } catch (Throwable $e) {
                $errors[] = $row['parameter_key'] . ': ' . $e->getMessage();
            }
        }
        if ($stored === 0) {
            throw new RuntimeException($errors[0] ?? 'No OID returned a value.');
        }
        $ok = true;
        $detail = $stored . ' OID value' . ($stored === 1 ? '' : 's') . ' stored.';
        if ($errors !== []) {
            $detail .= ' ' . count($errors) . ' OID(s) failed.';
        }
        $conn->prepare('UPDATE snmp_alarms SET status = "resolved", resolved_at = NOW(), resolved_by = "poll" WHERE device_id = ? AND parameter_key = "link" AND status <> "resolved"')
            ->execute([$deviceId]);
    } catch (Throwable $e) {
        $detail = $e->getMessage();
        $open = $conn->prepare('SELECT id FROM snmp_alarms WHERE device_id = ? AND parameter_key = "link" AND status <> "resolved" LIMIT 1');
        $open->execute([$deviceId]);
        if (!$open->fetchColumn()) {
            $conn->prepare('INSERT INTO snmp_alarms (device_id, parameter_key, severity, message, status, raised_at) VALUES (?, "link", "critical", ?, "active", NOW())')
                ->execute([$deviceId, substr('SNMP polling failure: ' . $detail, 0, 255)]);
        }
    }
    $conn->prepare('UPDATE snmp_devices SET last_poll_at = NOW(), last_poll_ok = ?, last_ok_at = IF(? = 1, NOW(), last_ok_at), last_error = ? WHERE id = ?')
        ->execute([$ok ? 1 : 0, $ok ? 1 : 0, substr($detail, 0, 255), $deviceId]);
    $conn->prepare('INSERT INTO snmp_poll_logs (device_id, ok, detail, polled_at) VALUES (?, ?, ?, NOW())')
        ->execute([$deviceId, $ok ? 1 : 0, substr($detail, 0, 255)]);
    $conn->query("SELECT RELEASE_LOCK('ems_snmp_" . (int) $deviceId . "')");
    return ['ok' => $ok, 'detail' => $detail];
}

function ems_snmp_threshold(PDO $conn, array $device, string $key, string $value): void
{
    if (!is_numeric($value)) {
        return;
    }
    $stmt = $conn->prepare('SELECT * FROM snmp_thresholds WHERE device_id = ? AND parameter_key = ? AND enabled = 1');
    $stmt->execute([(int) $device['id'], $key]);
    $rule = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$rule) {
        return;
    }
    $number = (float) $value;
    $breach = ($rule['low_limit'] !== null && $number < (float) $rule['low_limit'])
        || ($rule['high_limit'] !== null && $number > (float) $rule['high_limit']);
    $open = $conn->prepare('SELECT id FROM snmp_alarms WHERE device_id = ? AND parameter_key = ? AND status <> "resolved" LIMIT 1');
    $open->execute([(int) $device['id'], $key]);
    $existing = $open->fetchColumn();
    if ($breach && !$existing) {
        $conn->prepare('INSERT INTO snmp_alarms (device_id, parameter_key, severity, message, actual_value, status, raised_at) VALUES (?, ?, ?, ?, ?, "active", NOW())')
            ->execute([
                (int) $device['id'],
                $key,
                $rule['severity'],
                $device['device_name'] . ' ' . $key . ' is outside its configured limit',
                substr($value, 0, 80),
            ]);
    }
    if (!$breach && $existing) {
        $conn->prepare('UPDATE snmp_alarms SET status = "resolved", resolved_at = NOW(), resolved_by = "poll" WHERE id = ?')->execute([(int) $existing]);
    }
}

function ems_period_bounds(string $period, string $from = '', string $to = ''): array
{
    $today = date('Y-m-d');
    if ($period === 'daily') {
        return [$today, $today];
    }
    if ($period === 'weekly') {
        return [date('Y-m-d', strtotime('monday this week')), $today];
    }
    if ($period === 'quarterly') {
        $quarter = intdiv((int) date('n') - 1, 3) * 3 + 1;
        return [date('Y-' . str_pad((string) $quarter, 2, '0', STR_PAD_LEFT) . '-01'), $today];
    }
    if ($period === 'yearly') {
        return [date('Y-01-01'), $today];
    }
    if ($period === 'custom' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        return [$from, $to];
    }
    return [date('Y-m-01'), $today];
}

function ems_table_exists(PDO $conn, string $table): bool
{
    try {
        $conn->query('SELECT 1 FROM `' . str_replace('`', '', $table) . '` LIMIT 1');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function ems_sla_report(PDO $conn, string $from, string $to, string $branch = ''): array
{
    $report = [
        'incidents' => 0,
        'open' => 0,
        'mttr_minutes' => null,
        'mtbf_hours' => null,
        'response_minutes' => null,
        'breaches' => 0,
        'compliance' => null,
        'availability' => null,
        'uptime_minutes' => null,
        'downtime_minutes' => null,
        'by_location' => [],
        'note' => '',
    ];
    $windowMinutes = max(1, (strtotime($to . ' 23:59:59') - strtotime($from . ' 00:00:00')) / 60);
    if (!ems_table_exists($conn, 'incidents')) {
        $report['note'] = 'The incidents table is not on this database, so MTTR and SLA breaches are not calculated.';
    } else {
        $sql = 'SELECT * FROM incidents WHERE opened_at BETWEEN ? AND ?';
        $params = [$from . ' 00:00:00', $to . ' 23:59:59'];
        if ($branch !== '') {
            $sql .= ' AND site_name = ?';
            $params[] = $branch;
        }
        $rows = $conn->prepare($sql);
        $rows->execute($params);
        $list = $rows->fetchAll(PDO::FETCH_ASSOC);
        $resolveLimit = 1440;
        $repairs = [];
        $down = 0;
        $locations = [];
        foreach ($list as $row) {
            $report['incidents']++;
            $site = (string) ($row['site_name'] ?? 'Unassigned');
            $locations[$site]['count'] = ($locations[$site]['count'] ?? 0) + 1;
            if (empty($row['resolved_at']) || strtoupper((string) ($row['status'] ?? '')) === 'OPEN') {
                $report['open']++;
            }
            if (!empty($row['resolved_at']) && !empty($row['opened_at'])) {
                $minutes = (strtotime((string) $row['resolved_at']) - strtotime((string) $row['opened_at'])) / 60;
                if ($minutes >= 0) {
                    $repairs[] = $minutes;
                    $down += $minutes;
                    if ($minutes > $resolveLimit) {
                        $report['breaches']++;
                        $locations[$site]['breaches'] = ($locations[$site]['breaches'] ?? 0) + 1;
                    }
                }
            }
        }
        if ($repairs !== []) {
            $report['mttr_minutes'] = array_sum($repairs) / count($repairs);
            $report['response_minutes'] = $report['mttr_minutes'];
            $report['compliance'] = (count($repairs) - $report['breaches']) / count($repairs) * 100;
        } elseif ($report['incidents'] === 0) {
            $report['compliance'] = 100;
        }
        $report['downtime_minutes'] = $down;
        $report['uptime_minutes'] = max(0, $windowMinutes - $down);
        if ($report['incidents'] > 0) {
            $report['mtbf_hours'] = ($windowMinutes / 60) / $report['incidents'];
        }
        $report['by_location'] = $locations;
        $report['note'] = 'Resolution SLA is 24 hours from the stored incident open and resolve times. Response time uses the same interval because incidents have no separate response timestamp.';
    }
    try {
        $meters = (int) $conn->query('SELECT COUNT(*) FROM meter_master')->fetchColumn();
        $liveCount = (int) $conn->query('SELECT COUNT(DISTINCT meter_id) FROM meter_readings WHERE reading_time >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)')->fetchColumn();
        if ($meters > 0) {
            $report['availability'] = $liveCount / $meters * 100;
        }
    } catch (Throwable $e) {
        $report['availability'] = null;
    }
    return $report;
}
