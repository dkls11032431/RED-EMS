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
$period = (string) ($_GET['period'] ?? 'monthly');
[$from, $to] = ems_period_bounds($period, (string) ($_GET['from'] ?? ''), (string) ($_GET['to'] ?? ''));
$sla = ems_sla_report($conn, $from, $to);
$lines = [
    ['RED SURYAN EMS management summary'],
    ['Period', $period, $from, $to],
    ['Generated', date('Y-m-d H:i:s')],
    ['SLA compliance %', $sla['compliance'] === null ? '' : round($sla['compliance'], 1)],
    ['Meter availability %', $sla['availability'] === null ? '' : round($sla['availability'], 1)],
    ['MTTR minutes', $sla['mttr_minutes'] === null ? '' : round($sla['mttr_minutes'], 1)],
    ['MTBF hours', $sla['mtbf_hours'] === null ? '' : round($sla['mtbf_hours'], 1)],
    ['Breaches', $sla['breaches']],
    ['Open incidents', $sla['open']],
];
$bills = $conn->prepare('SELECT branch_name, bill_type, bill_month, bill_amount FROM eb_worksheets WHERE bill_month BETWEEN ? AND ? ORDER BY bill_month, branch_name');
$bills->execute([substr($from, 0, 7), substr($to, 0, 7)]);
if (($_GET['format'] ?? 'csv') === 'pdf' && is_file(__DIR__ . '/fpdf/fpdf.php')) {
    require __DIR__ . '/fpdf/fpdf.php';
    $pdf = new FPDF();
    $pdf->AddPage();
    $pdf->SetFont('Arial', '', 11);
    foreach ($lines as $line) {
        $pdf->Cell(0, 7, implode('  ', array_map('strval', $line)), 0, 1);
    }
    $pdf->Ln(4);
    $pdf->Cell(0, 7, 'Worksheets', 0, 1);
    foreach ($bills as $row) {
        $pdf->Cell(0, 6, $row['bill_month'] . '  ' . $row['branch_name'] . '  ' . $row['bill_type'] . '  ' . $row['bill_amount'], 0, 1);
    }
    $pdf->Output('D', 'management-' . $period . '.pdf');
    exit;
}
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="management-' . $period . '.csv"');
$out = fopen('php://output', 'w');
foreach ($lines as $line) {
    fputcsv($out, $line);
}
fputcsv($out, []);
fputcsv($out, ['Month', 'Location', 'Type', 'Amount']);
foreach ($bills as $row) {
    fputcsv($out, [$row['bill_month'], $row['branch_name'], $row['bill_type'], $row['bill_amount']]);
}
fclose($out);
