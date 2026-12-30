<?php

require __DIR__ . '/includes/bill_catalog.php';

assert(bill_company_for_state('TAMILNADU') === 'KAL');
assert(bill_company_for_state('KERALA') === 'KAL');
assert(bill_company_for_state('ANDHRA PRADESH') === 'KAL');
assert(bill_company_for_state('KARNATAKA') === 'KAL');
assert(bill_company_for_state('GUJRAT') === 'SAFL');
assert(bill_company_for_state('UP & RAJASTHAN') === 'SAFL');
assert(bill_company_for_state('WEST BENGAL') === 'SAFL');
assert(bill_company_for_state('NORTH EAST') === 'SAFL');

$shares = bill_split_units(1074, 4);
assert(count($shares) === 4);
assert(abs(array_sum($shares) - 1074) < 0.001);

$lines = bill_apportion(246846, 1074, [6487, 6264, 4431, 2910], 2250, 18);
assert(count($lines) === 4);
$proportion = 0.0;
$common = 0.0;
$units = 0.0;
foreach ($lines as $line) {
    $proportion += $line['proportionate'];
    $common += $line['common'];
    $units += $line['units'];
    assert(abs($line['invoice'] - (2250 + 405)) < 0.001);
    assert(abs($line['total'] - ($line['units'] + $line['common'])) < 0.001);
}
assert(abs($proportion - 246846) < 0.001);
assert(abs($common - 1074) < 0.001);
assert(abs($units - 20092) < 0.001);
assert(abs($lines[0]['units'] - 6487) < 0.001);

$sites = [];
foreach (bill_master_rows() as $row) {
    $sites[$row[0] . '|' . $row[1]] = bill_company_for_state($row[0]);
}
foreach (['GUJRAT|SURAT', 'MAHARASTRA|PUNE', 'UP & RAJASTHAN|VARANASI', 'BIHAR|PATNA', 'NORTH|LEH', 'TAMILNADU|TRICHY', 'KERALA|KOZHIKODE', 'ANDHRA PRADESH|Vizag'] as $key) {
    assert(isset($sites[$key]), $key);
}
assert($sites['TAMILNADU|TRICHY'] === 'KAL');
assert($sites['UP & RAJASTHAN|VARANASI'] === 'SAFL');
assert(bill_legal_name('ENIL - MIRCHI') === 'M/s. Entertainment Network (Radio Mirchi)');
assert(bill_legal_name('RED FM') === 'M/s. South Asia (Red FM)');

// Kanpur, September 2026: August amounts redistributed between six broadcasters.
$kanpur = array_map(function ($amount) { return ['proportionate' => $amount]; }, [100138, 136813, 99771, 67583, 80878, 91248]);
$before = [120546, 155599, 1141, 82932, 103365, 98402];
$after = [100326, 129499, 95216, 69021, 86027, 81896];
$adjusted = bill_adjust($kanpur, $before, $after, 0);
assert(array_column($adjusted, 'difference') == [-20220, -26100, 94075, -13911, -17338, -16506]);
assert(array_column($adjusted, 'debit') == [79918, 110713, 193846, 53672, 63540, 74742]);
assert(array_sum(array_column($adjusted, 'debit')) == 576431);

$withDeposit = bill_adjust($kanpur, null, null, 1000);
assert($withDeposit[0]['deposit'] == 166.67 && $withDeposit[5]['deposit'] == 166.66);
assert(abs(array_sum(array_column($withDeposit, 'deposit')) - 1000) < 0.001);
assert(abs(array_sum(array_column($withDeposit, 'debit')) - 577431) < 0.001);
assert($withDeposit[0]['difference'] == 0);

// Bangalore, April 2026: Interest on ASD is a security deposit refund, split equally.
$bangalore = array_map(function ($amount) { return ['proportionate' => $amount]; }, [125037, 144812, 130717, 87602, 68575, 108755, 72319, 168467]);
$refunded = bill_adjust($bangalore, null, null, 0, 162966);
assert(abs(array_sum(array_column($refunded, 'refund')) - 162966) < 0.001);
assert(abs(array_sum(array_column($refunded, 'interest')) + 162966) < 0.001);
assert(abs(array_sum(array_column($refunded, 'proportionate')) - 906284) < 0.001);
assert(abs(array_sum(array_column($refunded, 'debit')) - (906284 - 162966)) < 0.001);
assert($refunded[0]['interest'] < 0);
assert(abs($refunded[0]['debit'] - ($refunded[0]['proportionate'] + $refunded[0]['interest'])) < 0.001);

echo "bill_apportion_test: ok\n";
