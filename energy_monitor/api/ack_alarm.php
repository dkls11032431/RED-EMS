<?php

session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not logged in']);
    exit;
}

require '../config/db.php';
require '../includes/auth_helpers.php';

$id = isset($_POST['id']) ? (int) $_POST['id'] : 0;

if (!$id) {
    echo json_encode(['ok' => false, 'error' => 'Missing alarm id']);
    exit;
}

$found = $conn->prepare('SELECT * FROM alarms WHERE id = ?');
$found->execute([$id]);
$alarm = $found->fetch(PDO::FETCH_ASSOC);
if (!$alarm) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Alarm not found']);
    exit;
}
if (!sees_all_sites()) {
    $branch = (string) ($alarm['branch_name'] ?? $alarm['site_name'] ?? '');
    $meter = (int) ($alarm['meter_id'] ?? 0);
    if ($branch !== '' && !user_can_branch($branch)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Outside your locations']);
        exit;
    }
    if ($branch === '' && $meter > 0 && !meter_belongs_to_user($conn, $meter)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Outside your locations']);
        exit;
    }
}
$stmt = $conn->prepare("
    UPDATE alarms
    SET status = 'ACKNOWLEDGED'
    WHERE id = ?
");
$stmt->execute([$id]);

echo json_encode(['ok' => true]);