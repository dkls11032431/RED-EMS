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
require 'includes/bill_analytics.php';
if (!sees_all_sites()) {
    header('Location: consumption_report.php');
    exit;
}
bill_ensure($conn);
ems_ensure_plant($conn);
ems_enterprise_ensure($conn);

// Operations keep their own day-based window, separate from the monthly billing filters.
$period = (string) ($_GET['period'] ?? 'monthly');
[$from, $to] = ems_period_bounds($period, (string) ($_GET['from'] ?? ''), (string) ($_GET['to'] ?? ''));
$opsQuery = ['period' => $period, 'from' => $from, 'to' => $to];
$legacyRange = !empty($_GET['from']) && !isset($_GET['period']);
if ($legacyRange) {
    $from = (string) $_GET['from'];
    $to = (string) ($_GET['to'] ?? date('Y-m-d'));
    $opsQuery = ['period' => 'custom', 'from' => $from, 'to' => $to];
    $period = 'custom';
} else {
    unset($_GET['from'], $_GET['to']);
}
$data = bill_analytics_data($conn);

$siteIndex = [];
foreach ($data['sites'] as [$siteCompany, $siteState, $siteBranch]) {
    $siteIndex[strtoupper($siteBranch)] = [$siteCompany, $siteState, $siteBranch];
}
$data['runs'] = [];
$dgSummary = ['CTI' => ['runs' => 0, 'kwh' => 0], 'OFFICE' => ['runs' => 0, 'kwh' => 0]];
$monthlyRuns = [];
foreach ($conn->query('SELECT log_date, category, company, branch_name, kwh, running_hmm, consumption_litres, fuel_qty FROM dg_daily_log ORDER BY log_date') as $row) {
    $bucket = $row['category'] === 'OFFICE' ? 'OFFICE' : 'CTI';
    if ($row['log_date'] >= $from && $row['log_date'] <= $to) {
        $dgSummary[$bucket]['runs']++;
        $dgSummary[$bucket]['kwh'] += (float) $row['kwh'];
    }
    // running_hmm stores hours and minutes as H.MM.
    $hmm = (float) $row['running_hmm'];
    $hours = (int) floor($hmm + 0.00001);
    $minutes = $hours * 60 + max(0, (int) round(($hmm - $hours) * 100));
    [$runCompany, $runState, $runBranch] = $siteIndex[strtoupper($row['branch_name'])] ?? [$row['company'], '', $row['branch_name']];
    $runMonth = substr($row['log_date'], 0, 7);
    $runKey = $runMonth . '|' . $runBranch . '|' . $bucket;
    if (!isset($monthlyRuns[$runKey])) {
        $monthlyRuns[$runKey] = [$runMonth, $runCompany, $runState, $runBranch, $bucket, 0, 0.0, 0, 0.0, 0.0];
    }
    $monthlyRuns[$runKey][5]++;
    $monthlyRuns[$runKey][6] += (float) $row['kwh'];
    $monthlyRuns[$runKey][7] += $minutes;
    $monthlyRuns[$runKey][8] += (float) ($row['consumption_litres'] ?? 0);
    $monthlyRuns[$runKey][9] += (float) ($row['fuel_qty'] ?? 0);
}
$data['runs'] = array_values($monthlyRuns);

$sla = ems_sla_report($conn, $from, $to);
$equipmentCounts = $conn->query("SELECT status, COUNT(*) c FROM equipment_assets GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$transmitterCounts = $conn->query("SELECT SUM(category='TRANSMITTER') total, SUM(category='TRANSMITTER' AND last_poll_ok=1) online FROM snmp_devices")->fetch(PDO::FETCH_ASSOC);
$snmpAlarms = (int) $conn->query("SELECT COUNT(*) FROM snmp_alarms WHERE status='active'")->fetchColumn();
try {
    $activeAlarms = (int) $conn->query("SELECT COUNT(*) FROM alarms WHERE status='ACTIVE'")->fetchColumn();
} catch (Throwable $e) {
    $activeAlarms = 0;
}
$periodBill = $conn->prepare('SELECT COALESCE(SUM(bill_amount),0) FROM eb_worksheets WHERE bill_month BETWEEN ? AND ?');
$periodBill->execute([substr($from, 0, 7), substr($to, 0, 7)]);
$periodCost = (float) $periodBill->fetchColumn();
$maintenanceDue = (int) $conn->query("SELECT COUNT(*) FROM equipment_assets WHERE next_maintenance IS NOT NULL AND next_maintenance < CURDATE()")->fetchColumn();
$opsCards = [
    ['Equipment up', (int) ($equipmentCounts['operational'] ?? 0), (int) ($equipmentCounts['down'] ?? 0) . ' down · ' . (int) ($equipmentCounts['maintenance'] ?? 0) . ' in maintenance', '#16a34a'],
    ['SLA compliance', $sla['compliance'] === null ? '—' : number_format($sla['compliance'], 0) . '%', (int) $sla['breaches'] . ' breaches · ' . (int) $sla['open'] . ' open', '#2563eb'],
    ['Active energy alarms', $activeAlarms, 'Right now', '#dc2626'],
    ['Transmitters online', (int) ($transmitterCounts['online'] ?? 0), (int) ($transmitterCounts['total'] ?? 0) . ' registered · ' . $snmpAlarms . ' SNMP alarms', '#0ea5e9'],
    ['Overdue maintenance', $maintenanceDue, 'Past the next maintenance date', '#f59e0b'],
    ['Period expenditure', '₹' . number_format($periodCost, 0), 'Bills for ' . $from . ' to ' . $to, '#8b5cf6'],
    ['CTI diesel runs', number_format($dgSummary['CTI']['kwh'], 1) . ' kWh', (int) $dgSummary['CTI']['runs'] . ' saved runs', '#f08a00'],
    ['Office diesel runs', number_format($dgSummary['OFFICE']['kwh'], 1) . ' kWh', (int) $dgSummary['OFFICE']['runs'] . ' saved runs', '#f08a00'],
];

include 'includes/header.php';
include 'includes/sidebar.php';
bill_analytics_assets($data);
?>
<div class="content bi">
    <div class="bi-hero">
        <div>
            <h1>Management summary</h1>
            <p id="subtitle">Energy spend, billing coverage and revenue across KAL and SAFL.</p>
        </div>
        <div class="bi-actions">
            <a class="bi-btn" href="bill_analysis.php">Bill comparison</a>
            <a class="bi-btn" href="#reports">Reports</a>
            <a class="bi-btn" href="#operations">Operations</a>
            <button class="bi-btn solid" type="button" onclick="BI.printPage(false)">Print dashboard</button>
        </div>
    </div>
    <div class="bi-print" id="printNote"></div>
    <div class="bi-card bi-filters" id="biFilters"></div>
    <div id="empty"></div>
    <div id="board">
        <div class="bi-kpis" id="kpis"></div>
        <div class="bi-insights" id="insights"></div>

        <div class="bi-grid charts">
            <div class="bi-card s8">
                <div class="bi-head"><div><h2>Monthly energy spend</h2><p class="hint">Bars split spend by bill type. The line is the blended ₹ per unit.</p></div></div>
                <div class="bi-chart"><canvas id="trend"></canvas></div>
            </div>
            <div class="bi-card s4">
                <div class="bi-head"><div><h2>Spend mix</h2><p class="hint">Click a slice to filter.</p></div>
                    <div class="bi-seg" id="mixSeg"><button type="button" data-k="company">Company</button><button type="button" data-k="type">Bill type</button></div></div>
                <div class="bi-chart"><canvas id="mix"></canvas></div>
            </div>
        </div>
        <div class="bi-grid charts">
            <div class="bi-card s4">
                <div class="bi-head"><div><h2>Spend by state</h2><p class="hint">Top 8 states by spend.</p></div></div>
                <div class="bi-chart"><canvas id="states"></canvas></div>
            </div>
            <div class="bi-card s4">
                <div class="bi-head"><div><h2>Top broadcasters</h2><p class="hint">By debit note value.</p></div></div>
                <div class="bi-chart"><canvas id="bcasters"></canvas></div>
            </div>
            <div class="bi-card s4">
                <div class="bi-head"><div><h2>Needs attention</h2><p class="hint">Branches whose latest bill is 10% or more above their recent average.</p></div></div>
                <div class="bi-scroll" style="max-height:300px"><ul class="bi-list" id="alerts"></ul></div>
            </div>
        </div>

        <div class="bi-grid" id="reports">
            <div class="bi-card s12 report">
                <div class="bi-head">
                    <div><h2 id="rTitle">Reports</h2><p class="hint" id="rHint"></p></div>
                    <div class="bi-actions">
                        <input type="search" id="search" placeholder="Search report" aria-label="Search report">
                        <button class="bi-btn" type="button" id="xCsv">CSV</button>
                        <button class="bi-btn" type="button" id="xXls">Excel</button>
                        <button class="bi-btn primary" type="button" onclick="BI.printPage(true)">Print report / PDF</button>
                    </div>
                </div>
                <div class="bi-tabs" id="tabs"></div>
                <div class="bi-scroll" style="max-height:560px" id="report"></div>
                <p class="hint mt-2" id="rCount"></p>
            </div>
        </div>
    </div>

    <section class="bi-ops" id="operations">
        <h2 class="bi-section">Operations</h2>
        <form method="get" action="master_report.php#operations" class="bi-card bi-filters" id="opsForm">
            <div class="bi-frow">
                <div class="bi-field"><label for="opsPeriod">Operations period</label>
                    <select name="period" id="opsPeriod"><?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'yearly' => 'Yearly', 'custom' => 'Custom'] as $key => $label) { ?><option value="<?= $key ?>" <?= $period === $key ? 'selected' : '' ?>><?= $label ?></option><?php } ?></select>
                </div>
                <div class="bi-field"><label for="opsFrom">From</label><input type="date" name="from" id="opsFrom" value="<?= htmlspecialchars($from) ?>"></div>
                <div class="bi-field"><label for="opsTo">To</label><input type="date" name="to" id="opsTo" value="<?= htmlspecialchars($to) ?>"></div>
                <button class="bi-btn primary">Apply</button>
                <div class="bi-actions ms-auto">
                    <a class="bi-btn" href="dg_analytics.php">DG location comparison</a>
                    <a class="bi-btn" href="management_export.php?<?= htmlspecialchars(http_build_query($opsQuery + ['format' => 'csv'])) ?>">CSV</a>
                    <a class="bi-btn" href="management_export.php?<?= htmlspecialchars(http_build_query($opsQuery + ['format' => 'pdf'])) ?>">PDF</a>
                </div>
            </div>
            <p class="hint mt-2">Covers every location for these dates. The billing filters above do not apply here.</p>
        </form>
        <div class="bi-kpis" style="grid-template-columns:repeat(auto-fit,minmax(min(260px,100%),1fr))">
            <?php foreach ($opsCards as [$label, $value, $note, $color]) { ?>
            <div class="bi-kpi" style="--accent:<?= $color ?>"><div class="k"><?= $label ?></div><div class="v"><?= htmlspecialchars((string) $value) ?></div><div class="s"><?= htmlspecialchars($note) ?></div></div>
            <?php } ?>
        </div>
    </section>
</div>
<script>
(function () {
const B = window.BI, $ = B.$;
let mix = 'company';
B.st.report = B.init.report || 'month';
B.st.keep = ['period', 'from', 'to'];
['opsFrom', 'opsTo'].forEach(id => $(id).onchange = () => { $('opsPeriod').value = 'custom'; });
$('opsForm').onsubmit = e => {
    // Carry the billing filters across the reload.
    B.syncUrl();
    const q = new URLSearchParams(location.search);
    B.st.keep.forEach(k => q.delete(k));
    q.forEach((v, k) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; e.target.appendChild(i); });
};
const runs = B.D.runs.map(r => ({ month: r[0], company: r[1], state: r[2], branch: r[3], kind: r[4] === 'OFFICE' ? 'Office' : 'CTI', runs: r[5], kwh: r[6], hours: r[7] / 60, fuel: r[8], filled: r[9] }));
function scopedRuns() {
    const f = B.st.f;
    return runs.filter(r => B.within(r, B.st.from, B.st.to) && ['company', 'state', 'branch'].every(k => !f[k] || r[k] === f[k]));
}
const runRates = r => Object.assign(r, { lph: r.hours ? r.fuel / r.hours : null, upl: r.fuel ? r.kwh / r.fuel : null });

const C = (k, t, f) => ({ k, t, f });
const core = [C('bills', 'Bills', 'num'), C('eb', 'EB cost', 'inr'), C('dg', 'DG cost', 'inr'), C('cost', 'Total cost', 'inr'), C('dCost', 'Cost chg', 'delta'),
    C('units', 'Units', 'num'), C('common', 'Common units', 'num'), C('rate', '₹/unit', 'inr2'), C('deposit', 'Deposit', 'inr'), C('debit', 'Debit note', 'inr'), C('mgmt', 'Mgmt fees', 'inr'), C('gst', 'GST', 'inr')];
const sum = (list, keys, label, name) => { const t = { [label]: name || 'Total' }; keys.forEach(k => t[k] = list.reduce((s, r) => s + (r[k] || 0), 0)); return t; };
const open = { k: 'open', t: '', f: 'html', html: r => `<a href="${B.esc(B.sheetLink(r.s))}">Open</a>` };

function scopeSites() {
    const f = B.st.f;
    return B.D.sites.filter(([co, s, b]) => (!f.company || co === f.company) && (!f.state || s === f.state) && (!f.branch || b === f.branch));
}
function coverage(cur) {
    const sites = scopeSites();
    const billed = new Set(cur.filter(r => r.month === B.st.to).map(r => r.branch));
    const done = sites.filter(s => billed.has(s[2])).length;
    return { sites, billed, done, pct: sites.length ? done / sites.length * 100 : 0 };
}

function grouped(dim, d) {
    const c = B.group(d.cur, r => r[dim]), b = B.group(d.base, r => r[dim]);
    const rows = [...c].map(([k, l]) => Object.assign(B.agg(l), { k, name: B.dimText(dim, k), state: l[0].state, company: l[0].company, dCost: B.change(B.pair(l, b.get(k) || []), 'cost') }));
    const total = list => {
        const keys = new Set(list.map(r => r.k)), cl = d.cur.filter(r => keys.has(r[dim]));
        return Object.assign(B.agg(cl), { name: 'Total', dCost: B.change(B.pair(cl, d.base.filter(r => keys.has(r[dim]))), 'cost') });
    };
    return { rows, total, pick: r => B.setFilter(dim, r.k) };
}
const perSheet = cur => [...B.group(cur, r => r.s.i)].map(([i, l]) => Object.assign(B.agg(l), { s: B.sheets[i], month: B.sheets[i].month, branch: B.sheets[i].branch, company: B.sheets[i].company, state: B.sheets[i].state, type: B.TYPE[B.sheets[i].type] || B.sheets[i].type, category: B.sheets[i].category }));

const REPORTS = {
    month: { t: 'Monthly', h: 'Month-by-month spend. Change is against the month before.', build: d => {
        const g = B.group(d.all, r => r.month);
        const rows = [...B.group(d.cur, r => r.month)].map(([m, l]) => Object.assign(B.agg(l), { month: m, name: B.mLabel(m), dCost: (() => {
            const prev = g.get(B.mStr(B.mIdx(m) - 1)) || [], keys = new Set(l.map(r => r.key)), pk = new Set(prev.map(r => r.key));
            return B.pct(B.agg(l.filter(r => pk.has(r.key))).cost, B.agg(prev.filter(r => keys.has(r.key))).cost);
        })() }));
        return { cols: [C('month', 'Month'), C('branches', 'Branches', 'num'), ...core], rows, sort: 'month', total: list => { const t = sum(list, ['bills', 'eb', 'dg', 'cost', 'units', 'common', 'deposit', 'debit', 'mgmt', 'gst'], 'month'); t.rate = t.units ? t.cost / t.units : null; return t; } };
    } },
    company: { t: 'Company', h: 'KAL and SAFL side by side.', build: d => Object.assign(grouped('company', d), { cols: [C('name', 'Company'), C('branches', 'Branches', 'num'), ...core], sort: 'cost' }) },
    state: { t: 'State', h: 'Spend and tariff by state. Click a row to drill in.', build: d => Object.assign(grouped('state', d), { cols: [C('name', 'State'), C('company', 'Company'), C('branches', 'Branches', 'num'), ...core], sort: 'cost' }) },
    branch: { t: 'Branch', h: 'Spend and tariff by branch. Click a row to drill in.', build: d => Object.assign(grouped('branch', d), { cols: [C('name', 'Branch'), C('state', 'State'), ...core], sort: 'cost' }) },
    broadcaster: { t: 'Broadcaster', h: 'What each broadcaster owes across all branches.', build: d => Object.assign(grouped('broadcaster', d), { cols: [C('name', 'Broadcaster'), C('branches', 'Branches', 'num'), C('units', 'Units', 'num'), C('cost', 'Energy cost', 'inr'), C('dCost', 'Cost chg', 'delta'), C('diff', 'Correction', 'inr'), C('deposit', 'Deposit', 'inr'), C('debit', 'Debit note', 'inr'), C('mgmt', 'Mgmt fees', 'inr'), C('gst', 'GST', 'inr'), C('invoice', 'Invoice', 'inr')], sort: 'debit' }) },
    transmitter: { t: 'Transmitter', h: 'Average consumption per transmitter model, so models with different counts compare fairly.', build: d => Object.assign(grouped('transmitter', d), { cols: [C('name', 'Transmitter'), C('branches', 'Branches', 'num'), C('n', 'Tx-months', 'num'), C('own', 'Metered units', 'num'), C('perTx', 'Units/tx/mo', 'num'), C('costPerTx', 'Cost/tx/mo', 'inr'), C('cost', 'Energy cost', 'inr')], sort: 'perTx' }) },
    register: { t: 'Bill register', h: 'Every saved worksheet in the period.', build: d => ({
        cols: [C('month', 'Month'), C('branch', 'Branch'), C('company', 'Company'), C('type', 'Type'), C('category', 'Cat'), C('utility', 'Received from'), C('units', 'Units', 'num'), C('cost', 'Energy cost', 'inr'), C('rate', '₹/unit', 'inr2'), C('deposit', 'Deposit', 'inr'), C('refund', 'ASD refund', 'inr'), C('debit', 'Debit note', 'inr'), C('pdf', 'PDF'), open],
        rows: perSheet(d.cur).map(r => Object.assign(r, { utility: r.s.utility, pdf: r.s.pdf ? 'Attached' : 'Missing' })), sort: 'month',
        total: list => { const t = sum(list, ['units', 'cost', 'deposit', 'refund', 'debit'], 'month'); t.rate = t.units ? t.cost / t.units : null; return t; } }) },
    adjust: { t: 'Corrections & deposits', h: 'Previous-month corrections, additional security deposits, and security deposit refunds, per broadcaster.', build: d => ({
        cols: [C('month', 'Month'), C('branch', 'Branch'), C('broadcaster', 'Broadcaster'), C('corr', 'Corrected month'), C('before', 'Original', 'inr'), C('after', 'Corrected', 'inr'), C('diff', 'Difference', 'inr'), C('deposit', 'Deposit share', 'inr2'), C('refund', 'ASD refund', 'inr2'), C('cost', 'Proportionate', 'inr'), C('debit', 'Debit note', 'inr'), open],
        rows: d.cur.filter(r => r.s.corr || r.deposit || r.refund).map(r => Object.assign({}, r, { corr: r.s.corr || '–' })), sort: 'month', empty: 'No corrections, security deposits, or security deposit refunds in this period.',
        total: list => sum(list, ['before', 'after', 'diff', 'deposit', 'refund', 'cost', 'debit'], 'month') }) },
    missing: { t: 'Missing bills', h: 'Branches with no worksheet for the last month of the period.', build: d => {
        const cov = coverage(d.cur), last = {};
        d.all.forEach(r => { if (r.month <= B.st.to && (!last[r.branch] || r.month > last[r.branch].month)) last[r.branch] = r.s; });
        return { cols: [C('branch', 'Branch'), C('state', 'State'), C('company', 'Company'), C('last', 'Last bill'), C('gap', 'Months behind', 'num'), Object.assign({}, open, { html: r => `<a href="${B.esc(B.sheetLink(r.s))}">Enter bill</a>` })],
            rows: cov.sites.filter(s => !cov.billed.has(s[2])).map(([company, state, branch]) => ({ company, state, branch, last: last[branch] ? last[branch].month : 'Never', gap: last[branch] ? B.mIdx(B.st.to) - B.mIdx(last[branch].month) : null,
                s: { company, state, branch, month: B.st.to, type: [B.st.f.type, last[branch] && last[branch].type].find(t => t && t !== 'DG') || 'BECIL' } })), sort: 'gap', empty: 'Every branch has a bill for this month.' };
    } },
    runs: { t: 'Diesel runs', h: 'CTI and Office runs from DG operations. Follows the period, company, state and branch filters.', build: () => ({
        cols: [C('month', 'Month'), C('branch', 'Branch'), C('company', 'Company'), C('kind', 'DG'), C('runs', 'Runs', 'num'), C('hours', 'Runtime (h)', 'num1'), C('kwh', 'kWh', 'num1'), C('fuel', 'Diesel used (L)', 'num1'), C('filled', 'Diesel filled (L)', 'num1'), C('lph', 'L/hour', 'num2'), C('upl', 'kWh/L', 'num2'),
            { k: 'open', t: '', f: 'html', html: r => `<a href="${B.esc('dg_analytics.php?' + new URLSearchParams({ branch: r.branch, category: r.kind.toUpperCase(), from: r.month + '-01', to: r.month + '-' + new Date(Number(r.month.slice(0, 4)), Number(r.month.slice(5)), 0).getDate() }))}">Open</a>` }],
        rows: scopedRuns().map(r => runRates(Object.assign({}, r))), sort: 'month', empty: 'No diesel runs logged in this period.',
        total: list => runRates(sum(list, ['runs', 'hours', 'kwh', 'fuel', 'filled'], 'month')) }) },
    dg: { t: 'DG worksheets', h: 'Fuel use and running cost from DG worksheets saved earlier.', build: d => ({
        cols: [C('month', 'Month'), C('branch', 'Branch'), C('capacity', 'Capacity'), C('runtime', 'Runtime (h)', 'num1'), C('fuel', 'Fuel (L)', 'num1'), C('lph', 'L/hour', 'num2'), C('units', 'Units', 'num'), C('upl', 'Units/L', 'num2'), C('cost', 'Cost', 'inr'), C('cph', '₹/hour', 'inr'), open],
        rows: perSheet(d.cur.filter(r => r.type === 'DG')).map(r => Object.assign(r, { capacity: r.s.capacity, runtime: r.s.runtime, fuel: r.s.fuel, lph: r.s.runtime ? r.s.fuel / r.s.runtime : null, upl: r.s.fuel ? r.units / r.s.fuel : null, cph: r.s.runtime ? r.cost / r.s.runtime : null })),
        sort: 'month', empty: 'No DG bills in this period.',
        total: list => { const t = sum(list, ['runtime', 'fuel', 'units', 'cost'], 'month'); t.lph = t.runtime ? t.fuel / t.runtime : null; t.upl = t.fuel ? t.units / t.fuel : null; t.cph = t.runtime ? t.cost / t.runtime : null; return t; } }) },
};
if (!B.sheets.some(s => s.type === 'DG')) delete REPORTS.dg;
if (!REPORTS[B.st.report]) B.st.report = 'month';

function report(d) {
    const R = REPORTS[B.st.report], spec = R.build(d);
    $('tabs').innerHTML = Object.entries(REPORTS).map(([k, r]) => `<button type="button" data-k="${k}" class="${k === B.st.report ? 'on' : ''}">${r.t}</button>`).join('');
    $('tabs').querySelectorAll('button').forEach(b => b.onclick = () => { B.st.report = b.dataset.k; $('search').value = ''; delete B.tableState.report; B.syncUrl(); report(d); });
    $('rTitle').textContent = R.t + ' report · ' + B.rangeLabel(B.st.from, B.st.to);
    $('rHint').textContent = R.h;
    B.table('report', spec.cols, spec.rows, { sort: spec.sort, total: spec.total, pick: spec.pick, empty: spec.empty, search: () => $('search').value, after: n => $('rCount').textContent = n + ' row' + (n === 1 ? '' : 's') });
    $('search').oninput = () => B.tableState.report.draw();
    $('xCsv').onclick = () => B.exportTable('report', R.t + ' report', 'csv');
    $('xXls').onclick = () => B.exportTable('report', R.t + ' report', 'xls');
}

function drawMix(cur) {
    $('mixSeg').querySelectorAll('button').forEach(b => { b.classList.toggle('on', b.dataset.k === mix); b.onclick = () => { mix = b.dataset.k; drawMix(cur); }; });
    const parts = [...B.group(cur, r => r[mix])].map(([k, l]) => [k, B.agg(l).cost]);
    const total = parts.reduce((s, p) => s + p[1], 0) || 1, pal = mix === 'company' ? B.CO_COLOR : B.TYPE_COLOR;
    B.chart('mix', { type: 'doughnut', data: { labels: parts.map(p => B.dimText(mix, p[0]) + ' · ' + B.num(p[1] / total * 100, 0) + '%'), datasets: [{ data: parts.map(p => p[1]), backgroundColor: parts.map(p => pal[p[0]] || '#94a3b8'), borderWidth: 3, borderColor: B.dark() ? '#1a2432' : '#fff' }] },
        options: { cutout: '68%', plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: c => ' ' + B.inr(c.raw) } } } } }, i => B.setFilter(mix, parts[i][0]));
}

function render() {
    B.renderFilters(['company', 'type', 'state', 'branch', 'category', 'broadcaster']);
    $('printNote').textContent = B.describe();
    $('subtitle').textContent = B.rangeLabel(B.st.from, B.st.to) + ' compared with ' + B.rangeLabel(...B.baseRange());
    const d = B.slice(), cur = d.cur;
    $('board').style.display = cur.length ? '' : 'none';
    $('empty').innerHTML = cur.length ? '' : B.emptyState();
    if (!cur.length) return;
    const a = B.agg(cur), p = B.pair(cur, d.base), tm = B.trendMonths(), cov = coverage(cur), diesel = scopedRuns();
    const S = k => B.series(d.all, tm, k), dl = (k, up) => B.delta(B.change(p, k), up);
    $('kpis').innerHTML = [
        B.kpi('Total energy spend', B.inrS(a.cost), dl('cost'), `${a.bills} bills`, '#2563eb', S('cost')),
        ...(REPORTS.dg ? [
            B.kpi('EB spend', B.inrS(a.eb), dl('eb'), B.num(a.cost ? a.eb / a.cost * 100 : 0, 0) + '% of spend', '#16a34a', S('eb')),
            B.kpi('DG spend', B.inrS(a.dg), dl('dg'), B.num(a.cost ? a.dg / a.cost * 100 : 0, 0) + '% of spend', '#f08a00', S('dg')),
        ] : [
            B.kpi('Common area units', B.short(a.common), dl('common'), B.num(a.commonPct, 1) + '% of units', '#16a34a', S('common')),
            B.kpi('Diesel generation', B.short(diesel.reduce((s, r) => s + r.kwh, 0)) + ' kWh', '', diesel.reduce((s, r) => s + r.runs, 0) + ' logged runs', '#f08a00'),
        ]),
        B.kpi('Units consumed', B.short(a.units), dl('units'), B.inr(a.rate, 2) + ' per unit', '#0ea5e9', S('units')),
        B.kpi('Management fees', B.inrS(a.mgmt), dl('mgmt', true), '+ ' + B.inrS(a.gst) + ' GST', '#8b5cf6', S('mgmt')),
        B.kpi('Billing coverage', B.num(cov.pct, 0) + '%', '', `${cov.done} of ${cov.sites.length} branches in ${B.mLabel(B.st.to)}`, '#14b8a6', S('branches')),
    ].join('');

    const ins = [];
    const dc = B.change(p, 'cost'), du = B.change(p, 'units'), dr = B.change(p, 'rate');
    const word = v => (v >= 0 ? 'up ' : 'down ') + B.num(Math.abs(v), 1) + '%';
    ins.push(B.insight('Spend movement', dc === null ? `No matching bills in ${B.rangeLabel(...B.baseRange())} to compare with.` : `Like-for-like spend is <b>${word(dc)}</b>. Consumption is ${word(du || 0)} and tariff is ${word(dr || 0)}.`, dc > 0 ? '#dc2626' : '#059669'));
    const top = [...B.group(cur, r => r.branch)].map(([k, l]) => [k, B.agg(l)]).sort((x, y) => y[1].cost - x[1].cost)[0];
    ins.push(B.insight('Highest spend', `<b>${B.esc(top[0])}</b> at ${B.inrS(top[1].cost)}, ${B.num(a.cost ? top[1].cost / a.cost * 100 : 0, 1)}% of the total.`));
    const dgHeavy = [...B.group(cur, r => r.branch)].map(([k, l]) => [k, B.agg(l)]).filter(x => x[1].dg > 0).sort((x, y) => y[1].dg / y[1].cost - x[1].dg / x[1].cost)[0];
    if (dgHeavy) ins.push(B.insight('DG dependence', `<b>${B.esc(dgHeavy[0])}</b> relies most on diesel: ${B.num(dgHeavy[1].dg / dgHeavy[1].cost * 100, 0)}% of its spend.`, '#f08a00'));
    const corrected = cur.filter(r => r.diff > 0).reduce((s, r) => s + r.diff, 0);
    ins.push(B.insight('Adjustments', `${B.inrS(a.deposit)} in security deposits, ${B.inrS(a.refund)} refunded as Interest on ASD, and ${B.inrS(corrected)} moved by corrections. Debit notes total <b>${B.inrS(a.debit)}</b>.`, '#0ea5e9'));
    const noPdf = [...a.billSet].filter(i => !B.sheets[i].pdf).length;
    ins.push(B.insight('Pending', `<b>${cov.sites.length - cov.done}</b> branches have no bill for ${B.mLabel(B.st.to)}. ${noPdf} of ${a.bills} bills have no PDF attached.`, '#f59e0b'));
    $('insights').innerHTML = ins.join('');

    const types = Object.keys(B.TYPE).filter(t => d.all.some(r => r.type === t));
    B.chart('trend', { type: 'bar', data: { labels: tm.map(B.mLabel), datasets: [
        { type: 'line', label: '₹ per unit', data: S('rate'), yAxisID: 'y1', borderColor: '#2563eb', backgroundColor: '#2563eb', tension: .3, borderWidth: 2.5, spanGaps: true },
        ...types.map(t => ({ label: B.TYPE[t], data: B.series(d.all.filter(r => r.type === t), tm, 'cost'), backgroundColor: B.TYPE_COLOR[t], stack: 's', borderRadius: 4, maxBarThickness: 46 })),
    ] }, options: { interaction: { mode: 'index', intersect: false },
        scales: { x: B.cat({ stacked: true }), y: B.axis(B.inrS, { stacked: true }), y1: B.axis(v => '₹' + v, { position: 'right', grid: { display: false }, suggestedMin: 0 }) },
        plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: c => c.dataset.label + ': ' + B.inr(c.raw, c.dataset.yAxisID === 'y1' ? 2 : 0) } } } } });
    drawMix(cur);

    const sts = [...B.group(cur, r => r.state)].map(([k, l]) => [k, B.agg(l)]).sort((x, y) => y[1].cost - x[1].cost).slice(0, 8);
    B.chart('states', { type: 'bar', data: { labels: sts.map(s => s[0]), datasets: [
        { label: 'EB', data: sts.map(s => s[1].eb), backgroundColor: '#16a34a', borderRadius: 4, maxBarThickness: 20 },
        ...(REPORTS.dg ? [{ label: 'DG', data: sts.map(s => s[1].dg), backgroundColor: '#f08a00', borderRadius: 4, maxBarThickness: 20 }] : [])] },
        options: { indexAxis: 'y', interaction: { mode: 'index', axis: 'y', intersect: false }, scales: { x: B.axis(B.inrS, { stacked: true, ticks: { callback: B.inrS, maxTicksLimit: 4 } }), y: B.cat({ stacked: true }) }, plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: c => c.dataset.label + ': ' + B.inr(c.raw) } } } } }, i => B.setFilter('state', sts[i][0]));

    const bc = [...B.group(cur, r => r.broadcaster)].map(([k, l]) => [k, B.agg(l).debit]).sort((x, y) => y[1] - x[1]).slice(0, 8);
    B.chart('bcasters', { type: 'bar', data: { labels: bc.map(s => s[0]), datasets: [{ data: bc.map(s => s[1]), backgroundColor: '#3b82f6', borderRadius: 5, maxBarThickness: 20 }] },
        options: { indexAxis: 'y', interaction: { mode: 'index', axis: 'y', intersect: false }, scales: { x: B.axis(B.inrS, { ticks: { callback: B.inrS, maxTicksLimit: 4 } }), y: B.cat() }, plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => B.inr(c.raw) } } } } }, i => B.setFilter('broadcaster', bc[i][0]));

    const odd = B.anomalies(d.all, r => r.branch + '|' + r.type).filter(x => x.dc !== null && x.dc >= 10).sort((x, y) => y.dc - x.dc);
    $('alerts').innerHTML = odd.length ? odd.slice(0, 15).map((x, i) => `<li data-i="${i}"><div><b>${B.esc(x.row.branch)}</b> · ${B.esc(B.TYPE[x.row.type] || x.row.type)}<small>${B.mLabel(x.m)}: ${B.inrS(x.c.cost)} vs ${B.inrS(x.avgC)} avg · units ${x.du >= 0 ? '+' : ''}${B.num(x.du, 0)}%</small></div>${B.delta(x.dc)}</li>`).join('')
        : '<div class="bi-note">No branch is 10% above its recent average.</div>';
    $('alerts').querySelectorAll('li').forEach(li => li.onclick = () => location.href = B.sheetLink(odd[li.dataset.i].row.s));
    report(d);
}
B.start(render);
})();
</script>
<?php include 'includes/footer.php'; ?>
