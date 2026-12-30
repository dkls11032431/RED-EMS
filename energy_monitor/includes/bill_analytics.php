<?php

require_once __DIR__ . '/bill_catalog.php';

/**
 * Every worksheet line the signed-in user may see, packed for the interactive dashboards.
 * Access is enforced here, before any row reaches the browser.
 */
function bill_analytics_data(PDO $conn): array
{
    [$clause, $params] = scope_branch_clause('w.branch_name');

    $stmt = $conn->prepare("SELECT w.* FROM eb_worksheets w WHERE 1=1 $clause ORDER BY w.bill_month, w.id");
    $stmt->execute($params);
    $sheets = [];
    $index = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $index[(int) $row['id']] = count($sheets);
        $sheets[] = [
            $row['bill_month'], $row['company'], $row['state_name'], $row['branch_name'],
            $row['bill_type'], $row['category'], (float) $row['bill_amount'],
            (float) $row['security_deposit'], (string) ($row['correction_month'] ?? ''),
            (float) ($row['fuel_litres'] ?? 0), (float) ($row['runtime_hours'] ?? 0),
            (string) ($row['bill_date'] ?? ''), !empty($row['bill_pdf']) ? 1 : 0,
            (string) ($row['utility_name'] ?? ''), (string) ($row['dg_capacity'] ?? ''),
            (float) ($row['security_refund'] ?? 0),
        ];
    }

    $stmt = $conn->prepare("
        SELECT l.* FROM eb_worksheet_lines l
        INNER JOIN eb_worksheets w ON w.id = l.worksheet_id
        WHERE 1=1 $clause
        ORDER BY w.bill_month, w.id, l.line_no
    ");
    $stmt->execute($params);
    $lines = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $cost = (float) $row['proportionate_amount'];
        $lines[] = [
            $index[(int) $row['worksheet_id']], $row['broadcaster'], $row['transmitter'],
            (float) $row['units'], (float) $row['common_area_units'], (float) $row['total_units'],
            $cost, (float) $row['management_charges'], (float) $row['gst_amount'],
            (float) $row['correction_before'], (float) $row['correction_after'], (float) $row['correction_diff'],
            (float) $row['deposit_share'],
            $row['debit_note'] === null ? $cost : (float) $row['debit_note'],
            bill_line_key((string) $row['broadcaster'], (string) $row['transmitter']),
            (float) ($row['refund_share'] ?? 0),
        ];
    }

    [$siteClause, $siteParams] = scope_branch_clause('branch_name');
    $stmt = $conn->prepare("SELECT company, state_name, branch_name FROM bill_sites WHERE 1=1 $siteClause ORDER BY branch_name");
    $stmt->execute($siteParams);
    $sites = array_map('array_values', $stmt->fetchAll(PDO::FETCH_NUM));

    $initial = [];
    foreach (['company', 'type', 'state', 'branch', 'category', 'broadcaster', 'transmitter', 'month', 'from_month', 'to_month', 'compare', 'report', 'min', 'max'] as $key) {
        if (isset($_GET[$key]) && is_string($_GET[$key]) && $_GET[$key] !== '') {
            $initial[$key] = $_GET[$key];
        }
    }
    foreach (['company', 'type'] as $key) {
        if (isset($initial[$key])) {
            $initial[$key] = strtoupper($initial[$key]);
        }
    }
    // Older management summary links used from/to dates.
    foreach (['from' => 'from_month', 'to' => 'to_month'] as $old => $new) {
        if (!isset($initial[$new]) && isset($_GET[$old]) && is_string($_GET[$old])) {
            $initial[$new] = substr($_GET[$old], 0, 7);
        }
    }

    return ['sheets' => $sheets, 'lines' => $lines, 'sites' => $sites, 'initial' => (object) $initial];
}

function bill_analytics_assets(array $data): void
{
    ?>
<style>
.bi { --brand:#2563eb; --brand-ink:#1d4ed8; --brand2:#0ea5e9; --soft:#f1f5f9; --tint:#e8effd; --up:#dc2626; --down:#059669;
    background:var(--paper); min-height:calc(100vh - 58px); color:var(--ink); font-variant-numeric:tabular-nums; }
html.theme-dark .bi { --brand:#3b82f6; --brand-ink:#93c5fd; --soft:#223044; --tint:#1e3a5f; color-scheme:dark; }
.bi-hero { background:radial-gradient(520px 200px at 8% 0%,rgba(225,29,46,.38),transparent 70%),linear-gradient(120deg,#0e1c2d 0%,#163556 60%,#1e4f8a 100%); color:#fff; border-radius:18px; padding:22px 26px; display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:16px; box-shadow:0 12px 30px rgba(15,39,68,.22); }
.bi-hero h1 { font-family:'IBM Plex Sans Condensed',sans-serif; font-size:1.7rem; font-weight:700; margin:0; color:#fff; }
.bi-hero p { margin:4px 0 0; color:#cbd5e1; font-size:.9rem; }
.bi-actions { display:flex; gap:8px; flex-wrap:wrap; }
.bi-btn { border:1px solid var(--line); background:var(--card); color:var(--ink); border-radius:10px; padding:7px 13px; font-size:.83rem; font-weight:600; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:6px; white-space:nowrap; }
.bi-btn:hover { border-color:var(--brand); color:var(--brand-ink); }
.bi-btn.primary { background:var(--brand); border-color:var(--brand); color:#fff; }
.bi-hero .bi-btn { background:rgba(255,255,255,.12); border-color:rgba(255,255,255,.28); color:#fff; }
.bi-hero .bi-btn.solid { background:#fff; color:#0f2744; }
.bi-card { background:var(--card); border:1px solid var(--line); border-radius:16px; padding:18px; box-shadow:0 2px 10px rgba(15,29,58,.04); min-width:0; }
.bi-card h2 { font-size:.98rem; font-weight:700; margin:0; color:var(--ink); }
.bi-card .hint { color:var(--muted); font-size:.78rem; margin:2px 0 0; }
.bi-head { display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap; margin-bottom:12px; }
.bi-filters { margin-bottom:16px; padding:14px 16px; }
.bi-frow { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; }
.bi-frow + .bi-frow { margin-top:12px; }
.bi-field { display:flex; flex-direction:column; gap:3px; flex:1 1 140px; min-width:120px; }
.bi-field label, .bi-label { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--muted); margin:0; }
.bi select, .bi input[type=month], .bi input[type=search], .bi input[type=number], .bi input[type=date] { border:1px solid var(--line); border-radius:9px; padding:6px 9px; font-size:.84rem; background:var(--card); color:var(--ink); max-width:100%; min-width:0; }
.bi select:focus, .bi input:focus { outline:2px solid var(--tint); border-color:var(--brand); }
.bi-seg { display:inline-flex; background:var(--soft); border-radius:10px; padding:3px; flex-wrap:wrap; gap:2px; }
.bi-seg button { border:0; background:transparent; padding:5px 11px; border-radius:8px; font-size:.8rem; font-weight:600; color:var(--muted); cursor:pointer; }
.bi-seg button.on { background:var(--card); color:var(--brand-ink); box-shadow:0 1px 4px rgba(15,29,58,.14); }
.bi-chips { display:flex; flex-wrap:wrap; gap:6px; margin-top:10px; }
.bi-chips:empty { display:none; }
.bi-chip { background:var(--tint); color:var(--brand-ink); border:0; border-radius:999px; padding:3px 11px; font-size:.78rem; font-weight:600; cursor:pointer; }
.bi-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(185px,1fr)); gap:14px; margin-bottom:16px; }
.bi-kpi { background:var(--card); border:1px solid var(--line); border-radius:16px; padding:15px 16px 10px; position:relative; overflow:hidden; box-shadow:0 2px 10px rgba(15,29,58,.04); }
.bi-kpi::before { content:''; position:absolute; inset:0 0 auto 0; height:4px; background:var(--accent,var(--brand)); }
.bi-kpi .k { color:var(--muted); font-size:.76rem; font-weight:650; }
.bi-kpi .v { font-size:1.6rem; font-weight:750; letter-spacing:-.02em; margin:4px 0 2px; white-space:nowrap; }
.bi-kpi .s { color:var(--muted); font-size:.74rem; }
.bi-kpi svg { display:block; width:100%; height:34px; margin-top:6px; }
.bi-delta { display:inline-block; font-size:.74rem; font-weight:700; padding:1px 7px; border-radius:999px; white-space:nowrap; }
.bi-delta.bad { background:#fef2f2; color:#b91c1c; }
.bi-delta.good { background:#ecfdf5; color:#047857; }
.bi-delta.flat { background:#f1f5f9; color:#64748b; }
.bi-grid { display:grid; grid-template-columns:repeat(12,minmax(0,1fr)); gap:16px; margin-bottom:16px; }
.s12 { grid-column:span 12; } .s8 { grid-column:span 8; } .s7 { grid-column:span 7; } .s6 { grid-column:span 6; } .s5 { grid-column:span 5; } .s4 { grid-column:span 4; }
.bi-chart { position:relative; height:300px; }
.bi-chart.tall { height:360px; }
.bi-insights { display:grid; grid-template-columns:repeat(auto-fit,minmax(230px,1fr)); gap:12px; margin-bottom:16px; }
.bi-insight { background:var(--card); border:1px solid var(--line); border-left:4px solid var(--accent,var(--brand)); border-radius:12px; padding:11px 14px; font-size:.84rem; line-height:1.45; }
.bi-insight b.t { display:block; font-size:.7rem; text-transform:uppercase; letter-spacing:.06em; color:var(--muted); margin-bottom:2px; }
.bi-scroll { overflow:auto; max-height:460px; }
.bi-table { width:100%; border-collapse:separate; border-spacing:0; font-size:.82rem; }
.bi-table th { position:sticky; top:0; background:var(--soft); color:var(--muted); font-size:.7rem; text-transform:uppercase; letter-spacing:.04em; font-weight:700; padding:9px 8px; border-bottom:1px solid var(--line); white-space:nowrap; cursor:pointer; user-select:none; z-index:1; }
.bi-table td { padding:8px 8px; border-bottom:1px solid var(--line); white-space:nowrap; }
.bi-table tbody tr:hover td { background:var(--soft); }
.bi-table tr.click { cursor:pointer; }
.bi-table .n { text-align:right; }
.bi-table tfoot td { font-weight:750; background:var(--soft); position:sticky; bottom:0; border-top:2px solid var(--line); }
.bi-table a { color:var(--brand-ink); text-decoration:none; font-weight:600; }
.bi-bar { height:6px; border-radius:4px; background:var(--soft); min-width:70px; overflow:hidden; }
.bi-bar i { display:block; height:100%; background:linear-gradient(90deg,var(--brand),var(--brand2)); border-radius:4px; }
.bi-heat td.h { text-align:right; border:2px solid var(--card); border-radius:6px; font-weight:600; }
.bi-empty { text-align:center; padding:50px 20px; color:var(--muted); }
.bi-empty h2 { color:var(--ink); margin-bottom:6px; font-size:1.1rem; }
.bi-note { color:var(--muted); font-size:.84rem; padding:30px 10px; text-align:center; }
.bi-list { list-style:none; margin:0; padding:0; }
.bi-list li { display:flex; justify-content:space-between; gap:10px; align-items:center; padding:9px 4px; border-bottom:1px solid var(--line); font-size:.84rem; cursor:pointer; }
.bi-list li:hover { background:var(--soft); }
.bi-list small { display:block; color:var(--muted); }
.bi-h2h { display:grid; grid-template-columns:1fr auto 1fr; gap:8px 12px; align-items:center; font-size:.84rem; }
.bi-h2h .m { text-align:center; color:var(--muted); font-size:.76rem; }
.bi-h2h .a { text-align:right; font-weight:650; color:#1d4ed8; }
.bi-h2h .b { font-weight:650; color:#0e7490; }
.bi-h2h .win { text-decoration:underline; text-underline-offset:3px; }
.bi-tabs { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:12px; }
.bi-tabs button { border:1px solid var(--line); background:var(--card); border-radius:999px; padding:6px 13px; font-size:.8rem; font-weight:600; color:var(--muted); cursor:pointer; }
.bi-tabs button.on { background:var(--brand); border-color:var(--brand); color:#fff; }
.bi-print { display:none; }
.bi-section { font-family:'IBM Plex Sans Condensed',sans-serif; font-size:1.3rem; font-weight:700; margin:26px 0 12px; }
html.theme-dark .bi-h2h .a { color:#93c5fd; }
html.theme-dark .bi-h2h .b { color:#67e8f9; }
html.theme-dark .bi-heat td.h { color:#fff !important; }
@media (max-width:1200px) { .s8,.s7,.s6,.s5,.s4 { grid-column:span 12; } }
@media (max-width:600px) { .bi-hero { padding:18px; } .bi-kpis { grid-template-columns:1fr 1fr; gap:10px; } .bi-kpi .v { font-size:1.2rem; } }
@media print {
    @page { size:A4 landscape; margin:10mm; }
    .sidebar, .appbar, .bi-filters, .bi-actions, .bi-seg, .bi-tabs, .no-print { display:none !important; }
    .bi, html.theme-dark .bi { --ink:#142033; --muted:#5c6b7a; --line:#d5dde6; --card:#fff; --soft:#f1f5f9; --brand-ink:#1d4ed8; }
    html.theme-dark .bi-heat td.h { color:#142033 !important; }
    .bi { margin:0 !important; padding:0 !important; background:#fff; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
    .bi-card, .bi-kpi { break-inside:avoid; box-shadow:none; }
    .bi-card.report { break-inside:auto; }
    .bi-scroll { max-height:none; overflow:visible; }
    .bi-table th, .bi-table tfoot td { position:static; }
    .bi-table { font-size:9px; } .bi-table td, .bi-table th { padding:4px 5px; white-space:normal; }
    .bi-print { display:block; margin-bottom:10px; font-size:12px; }
    .bi.only-report .bi-kpis, .bi.only-report .bi-insights, .bi.only-report .bi-grid.charts, .bi.only-report .bi-ops { display:none; }
}
</style>
<script>
window.BI_DATA = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
(function () {
const D = window.BI_DATA;
const TYPE = { BECIL: 'EB BECIL', NON_BECIL: 'EB Non-BECIL', DG: 'DG' };
const COLORS = ['#2563eb', '#0ea5e9', '#14b8a6', '#f59e0b', '#ec4899', '#8b5cf6', '#84cc16', '#f97316', '#64748b', '#06b6d4'];
const TYPE_COLOR = { BECIL: '#16a34a', NON_BECIL: '#0ea5e9', DG: '#f08a00' };
const CO_COLOR = { KAL: '#2563eb', SAFL: '#0ea5e9' };
const sheets = D.sheets.map((s, i) => ({ i, month: s[0], company: s[1], state: s[2], branch: s[3], type: s[4], category: s[5], bill: s[6], deposit: s[7], corr: s[8], fuel: s[9], runtime: s[10], date: s[11], pdf: s[12], utility: s[13], capacity: s[14], refund: s[15] || 0 }));
const rows = D.lines.map(l => {
    const s = sheets[l[0]];
    return { s, month: s.month, company: s.company, state: s.state, branch: s.branch, type: s.type, category: s.category,
        broadcaster: l[1], transmitter: l[2] || 'Unspecified', own: l[3], common: l[4], units: l[5], cost: l[6], mgmt: l[7], gst: l[8],
        before: l[9], after: l[10], diff: l[11], deposit: l[12], debit: l[13], refund: l[15] || 0,
        key: s.branch + '|' + s.type + '|' + l[14] };
});

const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const $ = id => document.getElementById(id);
const num = (v, d = 0) => (v === null || v === undefined || !isFinite(v)) ? '–' : Number(v).toLocaleString('en-IN', { minimumFractionDigits: d, maximumFractionDigits: d });
const inr = (v, d = 0) => (v === null || !isFinite(v)) ? '–' : (v < 0 ? '-' : '') + '₹' + num(Math.abs(v), d);
const short = v => {
    if (v === null || !isFinite(v)) return '–';
    const a = Math.abs(v), sign = v < 0 ? '-' : '';
    if (a >= 1e7) return sign + (a / 1e7).toFixed(2) + ' Cr';
    if (a >= 1e5) return sign + (a / 1e5).toFixed(2) + ' L';
    if (a >= 1e4) return sign + (a / 1e3).toFixed(1) + 'K';
    return sign + num(a);
};
const inrS = v => (v === null || !isFinite(v)) ? '–' : (v < 0 ? '-₹' : '₹') + short(Math.abs(v));

const mIdx = m => { const [y, mo] = m.split('-').map(Number); return y * 12 + mo - 1; };
const mStr = i => Math.floor(i / 12) + '-' + String(i % 12 + 1).padStart(2, '0');
const validM = m => /^\d{4}-(0[1-9]|1[0-2])$/.test(m || '');
const MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const mLabel = m => MON[Number(m.slice(5)) - 1] + ' ' + m.slice(0, 4);
const range = (a, b) => { const out = []; for (let i = mIdx(a); i <= mIdx(b); i++) out.push(mStr(i)); return out; };
const rangeLabel = (a, b) => a === b ? mLabel(a) : mLabel(a) + ' – ' + mLabel(b);

const allMonths = [...new Set(sheets.map(s => s.month))].sort();
const now = new Date();
const latest = allMonths.length ? allMonths[allMonths.length - 1] : now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0');
const earliest = allMonths[0] || latest;

const PRESETS = {
    m1: ['Latest month', () => [latest, latest]],
    m3: ['3 months', () => [mStr(mIdx(latest) - 2), latest]],
    m6: ['6 months', () => [mStr(mIdx(latest) - 5), latest]],
    m12: ['12 months', () => [mStr(mIdx(latest) - 11), latest]],
    fy: ['FY to date', () => { const y = Number(latest.slice(0, 4)) - (Number(latest.slice(5)) < 4 ? 1 : 0); return [y + '-04', latest]; }],
    all: ['All', () => [earliest, latest]],
};
const DIMS = { company: 'Company', type: 'Bill type', state: 'State', branch: 'Branch', category: 'Category', broadcaster: 'Broadcaster', transmitter: 'Transmitter' };
const dimText = (dim, v) => dim === 'type' ? (TYPE[v] || v) : dim === 'category' ? 'Category ' + v : v;

const init = D.initial || {};
function amt(v) { return v === undefined || v === null || String(v).trim() === '' || !isFinite(Number(v)) ? '' : String(Number(v)); }
const st = { f: {}, from: '', to: '', compare: init.compare === 'yoy' ? 'yoy' : 'prev', preset: 'm6', min: amt(init.min), max: amt(init.max) };
Object.keys(DIMS).forEach(k => { st.f[k] = init[k] || ''; });
[st.from, st.to] = PRESETS.m6[1]();
if (validM(init.month)) { st.from = st.to = init.month; st.preset = ''; }
if (validM(init.from_month) || validM(init.to_month)) {
    st.from = validM(init.from_month) ? init.from_month : earliest;
    st.to = validM(init.to_month) ? init.to_month : latest;
    st.preset = '';
}
if (st.from > st.to) [st.from, st.to] = [st.to, st.from];

// The amount range applies to the whole worksheet, as the earlier comparison page did.
const inAmount = r => (st.min === '' || r.s.bill >= Number(st.min)) && (st.max === '' || r.s.bill <= Number(st.max));
const match = (r, skip) => inAmount(r) && Object.keys(st.f).every(k => k === skip || !st.f[k] || r[k] === st.f[k]);
const len = () => mIdx(st.to) - mIdx(st.from) + 1;
const shift = () => st.compare === 'yoy' ? 12 : len();
const baseRange = () => [mStr(mIdx(st.from) - shift()), mStr(mIdx(st.to) - shift())];
const within = (r, a, b) => r.month >= a && r.month <= b;
function slice(skip) {
    const [bf, bt] = baseRange();
    const cur = [], base = [], all = [];
    for (const r of rows) {
        if (!match(r, skip)) continue;
        all.push(r);
        if (within(r, st.from, st.to)) cur.push(r);
        if (within(r, bf, bt)) base.push(r);
    }
    return { cur, base, all };
}

function agg(list) {
    const a = { cost: 0, units: 0, own: 0, common: 0, mgmt: 0, gst: 0, before: 0, after: 0, diff: 0, deposit: 0, refund: 0, debit: 0, eb: 0, dg: 0, n: list.length };
    const bills = new Set(), branches = new Set(), months = new Set();
    for (const r of list) {
        for (const k of ['cost', 'units', 'own', 'common', 'mgmt', 'gst', 'before', 'after', 'diff', 'deposit', 'refund', 'debit']) a[k] += r[k];
        if (r.type === 'DG') a.dg += r.cost; else a.eb += r.cost;
        bills.add(r.s.i); branches.add(r.branch); months.add(r.month);
    }
    a.billSet = bills; a.bills = bills.size; a.branches = branches.size; a.months = months.size;
    a.rate = a.units > 0 ? a.cost / a.units : null;
    a.commonPct = a.units > 0 ? a.common / a.units * 100 : null;
    a.perTx = a.n ? a.own / a.n : null;
    a.costPerTx = a.n ? a.cost / a.n : null;
    a.invoice = a.mgmt + a.gst;
    return a;
}
function group(list, fn) {
    const m = new Map();
    for (const r of list) { const k = fn(r); if (!m.has(k)) m.set(k, []); m.get(k).push(r); }
    return m;
}

const MEASURES = {
    cost: { label: 'Energy cost', get: a => a.cost, fmt: v => inr(v), short: inrS, sum: true },
    units: { label: 'Units', get: a => a.units, fmt: v => num(v), short, sum: true },
    rate: { label: '₹ per unit', get: a => a.rate, fmt: v => inr(v, 2), short: v => inr(v, 2) },
    perTx: { label: 'Units / transmitter / month', get: a => a.perTx, fmt: v => num(v), short },
    commonPct: { label: 'Common area %', get: a => a.commonPct, fmt: v => v === null ? '–' : num(v, 1) + '%', short: v => v === null ? '–' : num(v, 1) + '%' },
    debit: { label: 'Debit note', get: a => a.debit, fmt: v => inr(v), short: inrS, sum: true },
};

// Like-for-like: only transmitters billed in both the period and the matching comparison month.
function pair(cur, base) {
    const sh = shift(), idx = new Map();
    for (const r of base) idx.set(r.key + '|' + (mIdx(r.month) + sh), r);
    const c = [], b = [], added = [], used = new Set();
    for (const r of cur) {
        const k = r.key + '|' + mIdx(r.month), o = idx.get(k);
        if (o && !used.has(k)) { c.push(r); b.push(o); used.add(k); } else added.push(r);
    }
    const dropped = base.filter(r => !used.has(r.key + '|' + (mIdx(r.month) + sh)));
    return { c: agg(c), b: agg(b), added: agg(added), dropped: agg(dropped), has: c.length > 0 };
}
const pct = (c, b) => (c === null || b === null || b === undefined || Math.abs(b) < 1e-9) ? null : (c - b) / Math.abs(b) * 100;
const change = (p, k) => p.has ? pct(p.c[k], p.b[k]) : null;
function delta(v, goodUp) {
    if (v === null || !isFinite(v)) return '<span class="bi-delta flat" title="No matching bills in the comparison period">n/a</span>';
    const flat = Math.abs(v) < 0.5;
    const cls = flat ? 'flat' : ((v > 0) !== !!goodUp ? 'bad' : 'good');
    return `<span class="bi-delta ${cls}">${flat ? '•' : v > 0 ? '▲' : '▼'} ${num(Math.abs(v), 1)}%</span>`;
}
function spark(vals, color) {
    const pts = vals.map((v, i) => [i, v]).filter(p => p[1] !== null && isFinite(p[1]));
    if (pts.length < 2) return '';
    const ys = pts.map(p => p[1]), lo = Math.min(...ys), hi = Math.max(...ys), span = hi - lo || 1;
    const xy = pts.map(([i, v]) => [i / (vals.length - 1) * 100, 30 - (v - lo) / span * 26]);
    const d = xy.map((p, i) => (i ? 'L' : 'M') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join(' ');
    return `<svg viewBox="0 0 100 34" preserveAspectRatio="none"><path d="${d} L${xy[xy.length - 1][0]} 34 L${xy[0][0]} 34Z" fill="${color}" opacity=".1"/><path d="${d}" fill="none" stroke="${color}" stroke-width="2" vector-effect="non-scaling-stroke"/></svg>`;
}
const kpi = (label, value, d, sub, color, series) => `<div class="bi-kpi" style="--accent:${color}"><div class="k">${label}</div><div class="v">${value}</div><div class="s">${d} ${sub}</div>${spark(series || [], color)}</div>`;
const insight = (t, body, color) => `<div class="bi-insight" style="--accent:${color || '#2563eb'}"><b class="t">${t}</b>${body}</div>`;

// Cost bridge. Volume and rate effects are worked out per matched transmitter so they add up exactly.
function bridge(cur, base) {
    const sh = shift(), idx = new Map(base.map(r => [r.key + '|' + (mIdx(r.month) + sh), r]));
    let vol = 0, rate = 0, cover = 0, start = 0, end = 0;
    for (const r of base) { start += r.cost; cover -= r.cost; }
    for (const r of cur) {
        end += r.cost;
        const k = r.key + '|' + mIdx(r.month), o = idx.get(k);
        if (!o) { cover += r.cost; continue; }
        idx.delete(k); cover += o.cost;
        if (o.units > 0 && r.units > 0) {
            const v = (r.units - o.units) * (o.cost / o.units);
            vol += v; rate += (r.cost - o.cost) - v;
        } else vol += r.cost - o.cost;
    }
    return { start, vol, rate, cover, end };
}

// Latest billed month in the period against the average of up to three earlier billed months.
function anomalies(all, keyFn) {
    const out = [];
    for (const [k, list] of group(all.filter(r => r.month <= st.to), keyFn)) {
        const byM = [...group(list, r => r.month)].sort((a, b) => a[0] < b[0] ? -1 : 1);
        const [m, last] = byM[byM.length - 1];
        if (m < st.from || byM.length < 3) continue;
        const hist = byM.slice(-4, -1).map(x => agg(x[1]));
        const c = agg(last), avgU = hist.reduce((s, h) => s + h.units, 0) / hist.length, avgC = hist.reduce((s, h) => s + h.cost, 0) / hist.length;
        const du = pct(c.units, avgU);
        if (du !== null) out.push({ k, m, c, avgU, avgC, du, dc: pct(c.cost, avgC), row: last[0] });
    }
    return out.sort((a, b) => b.du - a.du);
}

const charts = {};
const dark = () => document.documentElement.classList.contains('theme-dark');
const gridColor = () => dark() ? '#2c3a4d' : '#eef1f6';
if (window.Chart) {
    Chart.defaults.font.family = "'IBM Plex Sans', 'Segoe UI', Arial, sans-serif";
    new MutationObserver(() => onChange()).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    Chart.defaults.plugins.legend.labels.usePointStyle = true;
    Chart.defaults.plugins.legend.labels.boxWidth = 8;
    Chart.defaults.plugins.tooltip.backgroundColor = '#0f1d3a';
    Chart.defaults.plugins.tooltip.padding = 10;
    Chart.defaults.plugins.tooltip.cornerRadius = 8;
    Chart.defaults.maintainAspectRatio = false;
    Chart.defaults.animation.duration = 350;
}
function chart(id, cfg, onPick) {
    const el = $(id);
    if (!el) return;
    if (charts[id]) { charts[id].destroy(); delete charts[id]; }
    if (!window.Chart) { el.parentElement.innerHTML = '<div class="bi-note">Charts need an internet connection to load. The tables below still work.</div>'; return; }
    Chart.defaults.color = dark() ? '#9aa8b8' : '#64748b';
    cfg.options = cfg.options || {};
    if (onPick) {
        cfg.options.onClick = (e, els) => { if (els.length) setTimeout(() => onPick(els[0].index, els[0].datasetIndex), 0); };
        cfg.options.onHover = (e, els) => { e.native.target.style.cursor = els.length ? 'pointer' : 'default'; };
    }
    charts[id] = new Chart(el, cfg);
}
const axis = (fmt, extra) => Object.assign({ grid: { color: gridColor() }, border: { display: false }, ticks: { callback: v => fmt(v), maxTicksLimit: 6 } }, extra || {});
const cat = extra => Object.assign({ grid: { display: false }, border: { display: false } }, extra || {});

let onChange = () => {};
function options(dim) {
    const set = new Set();
    for (const r of rows) {
        // Cascade: each list only offers values that exist under the filters before it.
        let ok = true;
        for (const k of Object.keys(DIMS)) { if (k === dim) break; if (st.f[k] && r[k] !== st.f[k]) { ok = false; break; } }
        if (ok) set.add(r[dim]);
    }
    if (st.f[dim]) set.add(st.f[dim]);
    return [...set].sort();
}
function setFilter(dim, v) {
    st.f[dim] = st.f[dim] === v ? '' : v;
    const order = Object.keys(DIMS);
    for (const k of order.slice(order.indexOf(dim) + 1)) {
        if (st.f[k] && !rows.some(r => r[k] === st.f[k] && order.slice(0, order.indexOf(k)).every(p => !st.f[p] || r[p] === st.f[p]))) st.f[k] = '';
    }
    refresh();
}
function syncUrl() {
    const q = new URLSearchParams();
    Object.entries(st.f).forEach(([k, v]) => { if (v) q.set(k, v); });
    q.set('from_month', st.from); q.set('to_month', st.to);
    if (st.compare !== 'prev') q.set('compare', st.compare);
    if (st.report) q.set('report', st.report);
    ['min', 'max'].forEach(k => { if (st[k] !== '') q.set(k, st[k]); });
    const old = new URLSearchParams(location.search);
    (st.keep || []).forEach(k => { if (old.has(k)) q.set(k, old.get(k)); });
    history.replaceState(null, '', '?' + q.toString() + location.hash);
}
function describe() {
    const parts = [rangeLabel(st.from, st.to), 'compared with ' + rangeLabel(...baseRange())];
    Object.entries(st.f).forEach(([k, v]) => { if (v) parts.push(DIMS[k] + ': ' + dimText(k, v)); });
    if (st.min !== '') parts.push('Bill at least ' + inr(Number(st.min)));
    if (st.max !== '') parts.push('Bill at most ' + inr(Number(st.max)));
    return parts.join(' · ');
}
function renderFilters(dims, extra) {
    const el = $('biFilters');
    el.innerHTML = `<div class="bi-frow">
      <div><div class="bi-label mb-1">Period</div><div class="bi-seg">${Object.entries(PRESETS).map(([k, p]) => `<button type="button" data-preset="${k}" class="${st.preset === k ? 'on' : ''}">${p[0]}</button>`).join('')}</div></div>
      <div class="bi-field" style="flex:0 1 140px"><label for="biFrom">From</label><input type="month" id="biFrom" value="${st.from}"></div>
      <div class="bi-field" style="flex:0 1 140px"><label for="biTo">To</label><input type="month" id="biTo" value="${st.to}"></div>
      <div class="bi-field" style="flex:0 1 180px"><label for="biCmp">Compare with</label><select id="biCmp"><option value="prev">Previous period</option><option value="yoy">Same period last year</option></select></div>
      ${extra || ''}
      <button type="button" class="bi-btn ms-auto" id="biReset">Reset filters</button>
    </div>
    <div class="bi-frow">${dims.map(d => `<div class="bi-field"><label for="f_${d}">${DIMS[d]}</label><select id="f_${d}" data-dim="${d}"><option value="">All</option>${options(d).map(v => `<option value="${esc(v)}" ${st.f[d] === v ? 'selected' : ''}>${esc(dimText(d, v))}</option>`).join('')}</select></div>`).join('')}</div>
    <div class="bi-chips">${Object.entries(st.f).filter(e => e[1]).map(([k, v]) => `<button type="button" class="bi-chip" data-clear="${k}">${DIMS[k]}: ${esc(dimText(k, v))} ✕</button>`).join('')}${['min', 'max'].filter(k => st[k] !== '').map(k => `<button type="button" class="bi-chip" data-amt="${k}">Bill ${k === 'min' ? '≥' : '≤'} ${inr(Number(st[k]))} ✕</button>`).join('')}</div>`;
    el.querySelectorAll('[data-amt]').forEach(b => b.onclick = () => { st[b.dataset.amt] = ''; refresh(); });
    el.querySelectorAll('[data-range]').forEach(i => i.onchange = () => { st[i.dataset.range] = amt(i.value); refresh(); });
    $('biCmp').value = st.compare;
    el.querySelectorAll('[data-preset]').forEach(b => b.onclick = () => { st.preset = b.dataset.preset; [st.from, st.to] = PRESETS[st.preset][1](); refresh(); });
    el.querySelectorAll('[data-dim]').forEach(s => s.onchange = () => setFilter(s.dataset.dim, s.value));
    el.querySelectorAll('[data-clear]').forEach(b => b.onclick = () => setFilter(b.dataset.clear, ''));
    const dates = () => { if (!validM($('biFrom').value) || !validM($('biTo').value)) return; [st.from, st.to] = [$('biFrom').value, $('biTo').value].sort(); st.preset = ''; refresh(); };
    $('biFrom').onchange = dates; $('biTo').onchange = dates;
    $('biCmp').onchange = e => { st.compare = e.target.value; refresh(); };
    $('biReset').onclick = () => { st.min = st.max = ''; Object.keys(st.f).forEach(k => st.f[k] = ''); st.preset = 'm6'; [st.from, st.to] = PRESETS.m6[1](); st.compare = 'prev'; refresh(); };
}
function refresh() { syncUrl(); onChange(); }

// Sortable table. cols: {k, t, f: 'inr'|'inr2'|'num'|'num1'|'pct'|'delta'|'text'|'bar'|'html', get}
const FMT = { inr: v => inr(v), inr2: v => inr(v, 2), num: v => num(v), num1: v => num(v, 1), num2: v => num(v, 2), pct: v => v === null || v === undefined ? '–' : num(v, 1) + '%', delta: v => delta(v), text: v => esc(v) };
const tableState = {};
function table(id, cols, data, opt = {}) {
    const ts = tableState[id] || (tableState[id] = { k: opt.sort || null, dir: opt.dir || -1 });
    const draw = () => {
        let list = data.slice();
        const q = (opt.search ? opt.search() : '').trim().toLowerCase();
        if (q) list = list.filter(r => cols.some(c => String(r[c.k] ?? '').toLowerCase().includes(q)));
        if (ts.k) list.sort((a, b) => {
            const x = a[ts.k], y = b[ts.k];
            if (x === null || x === undefined) return 1; if (y === null || y === undefined) return -1;
            return (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y))) * ts.dir;
        });
        ts.list = list;
        const max = {};
        cols.filter(c => c.f === 'bar').forEach(c => max[c.k] = Math.max(1e-9, ...list.map(r => r[c.k] || 0)));
        const isN = c => c.f && c.f !== 'text' && c.f !== 'html';
        const cell = (c, r, foot) => {
            if (c.f === 'html') return foot ? '' : c.html(r);
            if (c.f === 'bar') return foot ? (r[c.k] === undefined ? '' : num(r[c.k], 1) + '%') : `<div style="display:flex;gap:8px;align-items:center;justify-content:flex-end"><div class="bi-bar"><i style="width:${Math.max(0, r[c.k] / max[c.k] * 100)}%"></i></div><span style="min-width:44px">${num(r[c.k], 1)}%</span></div>`;
            if (foot && r[c.k] === undefined) return '';
            return FMT[c.f || 'text'](r[c.k]);
        };
        const shown = opt.limit ? list.slice(0, opt.limit) : list;
        const foot = opt.total && list.length ? (typeof opt.total === 'function' ? opt.total(list) : opt.total) : null;
        $(id).innerHTML = list.length ? `<table class="bi-table"><thead><tr>${cols.map(c => `<th data-k="${c.k}" class="${isN(c) ? 'n' : ''}">${esc(c.t)}${ts.k === c.k ? (ts.dir > 0 ? ' ↑' : ' ↓') : ''}</th>`).join('')}</tr></thead>
          <tbody>${shown.map((r, i) => `<tr data-i="${i}" class="${opt.pick ? 'click' : ''}">${cols.map(c => `<td class="${isN(c) ? 'n' : ''}">${cell(c, r)}</td>`).join('')}</tr>`).join('')}</tbody>
          ${foot ? `<tfoot><tr>${cols.map(c => `<td class="${isN(c) ? 'n' : ''}">${cell(c, foot, true)}</td>`).join('')}</tr></tfoot>` : ''}</table>`
            : `<div class="bi-note">${esc(opt.empty || 'Nothing to show for these filters.')}</div>`;
        $(id).querySelectorAll('th').forEach(th => th.onclick = () => { const k = th.dataset.k; ts.dir = ts.k === k ? -ts.dir : -1; ts.k = k; draw(); });
        if (opt.pick) $(id).querySelectorAll('tbody tr').forEach(tr => tr.onclick = e => { if (e.target.tagName !== 'A') opt.pick(shown[tr.dataset.i]); });
        ts.cols = cols.filter(c => c.f !== 'html'); ts.foot = foot;
        if (opt.after) opt.after(list.length);
    };
    ts.draw = draw; draw();
}
function download(name, type, body) {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([body], { type }));
    a.download = name; document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}
function exportTable(id, title, kind) {
    const ts = tableState[id]; if (!ts) return;
    const val = (c, r) => { const v = r[c.k]; if (v === null || v === undefined) return ''; return typeof v === 'number' ? Math.round(v * 100) / 100 : (/^[=+\-@]/.test(v) ? "'" + v : v); };
    const head = ts.cols.map(c => c.t + (['pct', 'delta', 'bar'].includes(c.f) ? ' (%)' : ''));
    const body = ts.list.concat(ts.foot ? [ts.foot] : []).map(r => ts.cols.map(c => val(c, r)));
    const file = title.toLowerCase().replace(/[^a-z0-9]+/g, '-') + '_' + st.from + '_' + st.to;
    if (kind === 'csv') {
        download(file + '.csv', 'text/csv;charset=utf-8', '\ufeff' + [head, ...body].map(r => r.map(v => '"' + String(v).replace(/"/g, '""') + '"').join(',')).join('\r\n'));
    } else {
        const tr = (r, t) => '<tr>' + r.map(v => `<${t}>${esc(v)}</${t}>`).join('') + '</tr>';
        download(file + '.xls', 'application/vnd.ms-excel', `<html><head><meta charset="utf-8"></head><body><table border="1"><tr><th colspan="${head.length}">${esc(title)}</th></tr><tr><td colspan="${head.length}">${esc(describe())}</td></tr>${tr(head, 'th')}${body.map(r => tr(r, 'td')).join('')}</table></body></html>`);
    }
}
function printPage(onlyReport) {
    const root = document.querySelector('.bi');
    root.classList.toggle('only-report', !!onlyReport);
    window.print();
    root.classList.remove('only-report');
}
// DG worksheets are kept for reporting; diesel entry now lives in DG operations.
const sheetLink = s => s.type === 'DG' ? 'eb_bill_report.php?' + new URLSearchParams({ type: 'DG', company: s.company, branch: s.branch }) : 'bill_entry.php?' + new URLSearchParams({ type: s.type, company: s.company, state: s.state, branch: s.branch, month: s.month });
function trendMonths() { const end = mIdx(st.to); return range(mStr(Math.min(mIdx(st.from), end - 5)), st.to); }
function series(all, months, k) { const g = group(all, r => r.month); return months.map(m => g.has(m) ? agg(g.get(m))[k] : null); }
function emptyState() {
    return rows.length
        ? '<div class="bi-card bi-empty"><h2>No bills match these filters</h2><p>Widen the period or clear a filter.</p><button class="bi-btn primary" onclick="document.getElementById(\'biReset\').click()">Reset filters</button></div>'
        : '<div class="bi-card bi-empty"><h2>No bills saved yet</h2><p>This dashboard fills in as soon as the first EB worksheet is saved.</p><a class="bi-btn primary" href="bill_entry.php">Enter a bill</a></div>';
}

window.BI = { dark, D, TYPE, COLORS, TYPE_COLOR, CO_COLOR, DIMS, MEASURES, rows, sheets, st, init, esc, $, num, inr, short, inrS, mIdx, mStr, mLabel, range, rangeLabel,
    dimText, slice, agg, group, pair, pct, change, delta, kpi, insight, bridge, anomalies, chart, charts, axis, cat, baseRange, len, shift, setFilter, describe,
    renderFilters, refresh, syncUrl, table, tableState, exportTable, printPage, sheetLink, trendMonths, series, emptyState, within,
    start: fn => { onChange = fn; fn(); } };
})();
</script>
<?php
}
