<?php

session_start();

if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}

require 'config/db.php';
require 'includes/auth_helpers.php';
require 'includes/bill_analytics.php';

bill_ensure($conn);
$data = bill_analytics_data($conn);

include 'includes/header.php';
include 'includes/sidebar.php';
bill_analytics_assets($data);
?>
<div class="content bi">
    <div class="bi-hero">
        <div>
            <h1>Bill comparison</h1>
            <p id="subtitle">Compare energy cost, consumption and tariff across branches, broadcasters and transmitters.</p>
        </div>
        <div class="bi-actions">
            <?php if (sees_all_sites()) { ?><a class="bi-btn" href="master_report.php">Management summary</a><?php } ?>
            <button class="bi-btn" type="button" onclick="BI.exportTable('detail', 'Bill comparison', 'xls')">Export Excel</button>
            <button class="bi-btn solid" type="button" onclick="BI.printPage(false)">Print / PDF</button>
        </div>
    </div>
    <div class="bi-print" id="printNote"></div>
    <div class="bi-card bi-filters" id="biFilters"></div>
    <div id="empty"></div>
    <div id="board">
        <div class="bi-kpis" id="kpis"></div>
        <div class="bi-insights" id="insights"></div>

        <div class="bi-grid">
            <div class="bi-card s7">
                <div class="bi-head"><div><h2 id="trendTitle">Trend</h2><p class="hint">Selected period is highlighted. The dashed line is the same month last year.</p></div></div>
                <div class="bi-chart"><canvas id="trend"></canvas></div>
            </div>
            <div class="bi-card s5">
                <div class="bi-head"><div><h2>What moved the cost</h2><p class="hint">Splits the change into consumption, tariff and bills present in only one period.</p></div></div>
                <div class="bi-chart" id="bridgeBox"><canvas id="bridge"></canvas></div>
                <div class="bi-note" id="bridgeNone">No bills in the comparison period to explain a change.</div>
            </div>
        </div>

        <div class="bi-card mb-3">
            <div class="bi-frow">
                <div><div class="bi-label mb-1">Compare by</div><div class="bi-seg" id="dimSeg"></div></div>
                <div><div class="bi-label mb-1">Measure</div><div class="bi-seg" id="measureSeg"></div></div>
            </div>
        </div>

        <div class="bi-grid">
            <div class="bi-card s7">
                <div class="bi-head"><div><h2 id="rankTitle">Ranking</h2><p class="hint">Top 12. Where both periods have bills, only matching bills are plotted. Click a bar to filter.</p></div></div>
                <div class="bi-chart tall"><canvas id="rank"></canvas></div>
            </div>
            <div class="bi-card s5">
                <div class="bi-head"><div><h2 id="moveTitle">Biggest movers</h2><p class="hint">Like-for-like change against the comparison period.</p></div></div>
                <div class="bi-chart tall" id="moveBox"><canvas id="movers"></canvas></div>
                <div class="bi-note" id="moveNone">No matching bills in the comparison period.</div>
            </div>
        </div>

        <div class="bi-grid">
            <div class="bi-card s7">
                <div class="bi-head"><div><h2>Consumption against tariff</h2><p class="hint">Each bubble is one branch. Further right uses more per transmitter; higher pays more per unit. Bubble size is total cost.</p></div></div>
                <div class="bi-chart"><canvas id="scatter"></canvas></div>
            </div>
            <div class="bi-card s5">
                <div class="bi-head"><div><h2>Head to head</h2><p class="hint">Put any two side by side for the selected period.</p></div></div>
                <div class="bi-frow mb-3">
                    <div class="bi-field"><label for="hA">A</label><select id="hA"></select></div>
                    <div class="bi-field"><label for="hB">B</label><select id="hB"></select></div>
                </div>
                <div id="h2h"></div>
            </div>
        </div>

        <div class="bi-grid">
            <div class="bi-card s12">
                <div class="bi-head"><div><h2 id="heatTitle">Month matrix</h2><p class="hint">Darker cells are higher. Click a row name to filter.</p></div></div>
                <div class="bi-scroll" id="heat"></div>
            </div>
        </div>

        <div class="bi-grid">
            <div class="bi-card s7">
                <div class="bi-head">
                    <div><h2>Inside one site</h2><p class="hint">How the broadcasters at one branch share its consumption month by month.</p></div>
                    <select id="intra" aria-label="Branch"></select>
                </div>
                <div class="bi-chart"><canvas id="intraChart"></canvas></div>
            </div>
            <div class="bi-card s5">
                <div class="bi-head"><div><h2>Unusual consumption</h2><p class="hint">Transmitters whose latest month is 15% or more above their previous three-month average.</p></div></div>
                <div class="bi-scroll" style="max-height:300px"><ul class="bi-list" id="alerts"></ul></div>
            </div>
        </div>

        <div class="bi-grid">
            <div class="bi-card s12 report">
                <div class="bi-head">
                    <div><h2 id="detailTitle">Detail</h2><p class="hint">Previous and Difference use every bill in each period. Change % compares only transmitters billed in both periods. Click a heading to sort or a row to filter.</p></div>
                    <div class="bi-actions">
                        <input type="search" id="search" placeholder="Search" aria-label="Search table">
                        <button class="bi-btn" type="button" onclick="BI.exportTable('detail', 'Bill comparison', 'csv')">CSV</button>
                    </div>
                </div>
                <div class="bi-scroll" id="detail"></div>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
const B = window.BI, $ = B.$, M = B.MEASURES;
let dim = B.st.f.branch ? 'broadcaster' : 'branch', measure = 'cost', hA = '', hB = '', intra = '';
const dims = ['branch', 'state', 'company', 'broadcaster', 'transmitter', 'type'];

function seg(id, items, cur, pick) {
    $(id).innerHTML = items.map(([k, t]) => `<button type="button" data-k="${k}" class="${k === cur ? 'on' : ''}">${t}</button>`).join('');
    $(id).querySelectorAll('button').forEach(b => b.onclick = () => { pick(b.dataset.k); B.refresh(); });
}
const signed = v => (v > 0 ? '+' : '') + B.inrS(v);

function compareRows(cur, base) {
    const c = B.group(cur, r => r[dim]), b = B.group(base, r => r[dim]);
    return [...c].map(([k, list]) => {
        const bl = b.get(k) || [], a = B.agg(list), p = B.pair(list, bl);
        return { k, name: B.dimText(dim, k), a, base: bl.length ? B.agg(bl) : null, p };
    });
}

function render() {
    const range = (k, t) => `<div class="bi-field" style="flex:0 1 105px;min-width:100px"><label for="r_${k}">${t}</label><input type="number" min="0" step="any" id="r_${k}" data-range="${k}" placeholder="Any" value="${B.esc(B.st[k])}"></div>`;
    B.renderFilters(['company', 'type', 'state', 'branch', 'broadcaster', 'transmitter'], range('min', 'Min bill ₹') + range('max', 'Max bill ₹'));
    $('printNote').textContent = B.describe();
    const { cur, base, all } = B.slice();
    $('board').style.display = cur.length ? '' : 'none';
    $('empty').innerHTML = cur.length ? '' : B.emptyState();
    $('subtitle').textContent = B.rangeLabel(B.st.from, B.st.to) + ' compared with ' + B.rangeLabel(...B.baseRange()) + ' · click any chart to drill in';
    if (!cur.length) return;

    const a = B.agg(cur), p = B.pair(cur, base), tm = B.trendMonths();
    const vs = p.has ? 'like-for-like' : 'no comparison data';
    const K = (label, k, fmt, color, sub) => B.kpi(label, fmt(a[k]), B.delta(B.change(p, k)), sub || vs, color, B.series(all, tm, k));
    $('kpis').innerHTML = [
        K('Energy cost', 'cost', B.inrS, '#2563eb'),
        K('Units consumed', 'units', B.short, '#0ea5e9'),
        K('Average ₹ per unit', 'rate', v => B.inr(v, 2), '#f59e0b'),
        K('Units / transmitter / month', 'perTx', B.num, '#14b8a6'),
        K('Common area share', 'commonPct', v => B.num(v, 1) + '%', '#ec4899'),
        B.kpi('Coverage', a.bills + ' bills', '', `${a.branches} branch${a.branches === 1 ? '' : 'es'} · ${a.months} of ${B.len()} months`, '#8b5cf6', B.series(all, tm, 'bills')),
    ].join('');

    // Insights
    const br = B.bridge(cur, base), ins = [];
    if (base.length) {
        const drivers = [['consumption', br.vol], ['tariff', br.rate], ['bills present in only one period', br.cover]].sort((x, y) => Math.abs(y[1]) - Math.abs(x[1]));
        ins.push(B.insight('Main driver', `Cost moved <b>${signed(br.end - br.start)}</b>. The largest part is <b>${drivers[0][0]}</b> at ${signed(drivers[0][1])}.`, br.end > br.start ? '#dc2626' : '#059669'));
    } else ins.push(B.insight('Main driver', `There are no bills for ${B.rangeLabel(...B.baseRange())}. Try another comparison period.`));
    const byBranch = [...B.group(cur, r => r.branch)].map(([k, l]) => ({ k, a: B.agg(l) })).sort((x, y) => y.a.cost - x.a.cost);
    if (byBranch.length > 1) {
        const top = byBranch.slice(0, 3), share = top.reduce((s, x) => s + x.a.cost, 0) / (a.cost || 1) * 100;
        ins.push(B.insight('Concentration', `<b>${top.map(x => B.esc(x.k)).join(', ')}</b> account for <b>${B.num(share, 0)}%</b> of cost across ${byBranch.length} branches.`));
        const rated = byBranch.filter(x => x.a.rate !== null).sort((x, y) => y.a.rate - x.a.rate);
        if (rated.length > 1) {
            const hi = rated[0], lo = rated[rated.length - 1];
            ins.push(B.insight('Tariff spread', `<b>${B.esc(hi.k)}</b> pays the most at ${B.inr(hi.a.rate, 2)}/unit. <b>${B.esc(lo.k)}</b> pays the least at ${B.inr(lo.a.rate, 2)}.`, '#f59e0b'));
        }
    } else {
        const tx = [...B.group(cur, r => r.broadcaster + ' · ' + r.transmitter)].map(([k, l]) => ({ k, a: B.agg(l) })).sort((x, y) => y.a.own - x.a.own);
        ins.push(B.insight('Largest consumer', `<b>${B.esc(tx[0].k)}</b> uses <b>${B.num(a.own ? tx[0].a.own / a.own * 100 : 0, 0)}%</b> of the metered units.`));
    }
    const odd = B.anomalies(all, r => r.key).filter(x => x.du >= 15);
    ins.push(B.insight('Watch list', odd.length ? `<b>${odd.length}</b> transmitter${odd.length === 1 ? '' : 's'} jumped 15% or more. Largest: ${B.esc(odd[0].row.broadcaster)} at ${B.esc(odd[0].row.branch)} (+${B.num(odd[0].du, 0)}%).` : 'No transmitter is 15% or more above its recent average.', odd.length ? '#dc2626' : '#059669'));
    $('insights').innerHTML = ins.join('');

    seg('dimSeg', dims.map(d => [d, B.DIMS[d]]), dim, d => { dim = d; hA = hB = ''; });
    seg('measureSeg', Object.entries(M).map(([k, m]) => [k, m.label]), measure, k => measure = k);
    const m = M[measure];

    // Trend
    const end = B.mIdx(B.st.to), months = B.range(B.mStr(Math.min(B.mIdx(B.st.from), end - 11)), B.st.to);
    const byM = B.group(all, r => r.month), val = mo => byM.has(mo) ? m.get(B.agg(byM.get(mo))) : null;
    $('trendTitle').textContent = m.label + ' by month';
    B.chart('trend', { type: 'bar', data: { labels: months.map(B.mLabel), datasets: [
        { type: 'line', label: 'Same month last year', data: months.map(mo => val(B.mStr(B.mIdx(mo) - 12))), borderColor: '#f59e0b', backgroundColor: '#f59e0b', borderDash: [5, 4], borderWidth: 2, pointRadius: 3, tension: .3 },
        { label: m.label, data: months.map(val), backgroundColor: months.map(mo => mo >= B.st.from ? '#2563eb' : (B.dark() ? '#3b5278' : '#bfdbfe')), borderRadius: 6, maxBarThickness: 38 },
    ] }, options: { interaction: { mode: 'index', intersect: false }, scales: { x: B.cat(), y: B.axis(m.short, { beginAtZero: !!m.sum }) },
        plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: c => c.dataset.label + ': ' + m.fmt(c.raw) } } } } },
        i => { B.st.from = B.st.to = months[i]; B.st.preset = ''; B.refresh(); });

    // Bridge
    $('bridgeBox').style.display = base.length ? '' : 'none';
    $('bridgeNone').style.display = base.length ? 'none' : '';
    if (base.length) {
        const steps = [['Comparison', br.start, 1], ['Consumption', br.vol], ['Tariff', br.rate], ['Coverage', br.cover], ['Current', br.end, 1]];
        let run = 0;
        const bars = steps.map(([, v, total]) => { if (total) { run = v; return [0, v]; } const s = run; run += v; return [s, run]; });
        B.chart('bridge', { type: 'bar', data: { labels: steps.map(s => s[0]), datasets: [{ data: bars, borderRadius: 5, borderSkipped: false, maxBarThickness: 54,
            backgroundColor: steps.map(([, v, t]) => t ? '#64748b' : v > 0 ? '#ef4444' : '#10b981') }] },
            options: { scales: { x: B.cat(), y: B.axis(B.inrS) }, plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => steps[c.dataIndex][2] ? B.inr(steps[c.dataIndex][1]) : signed(steps[c.dataIndex][1]) } } } } });
    }

    // Ranking and movers
    const cmp = compareRows(cur, base);
    const ranked = cmp.filter(r => m.get(r.a) !== null).sort((x, y) => m.get(y.a) - m.get(x.a)).slice(0, 12);
    $('rankTitle').textContent = m.label + ' by ' + B.DIMS[dim].toLowerCase();
    B.chart('rank', { type: 'bar', data: { labels: ranked.map(r => r.name), datasets: [
        { label: B.rangeLabel(B.st.from, B.st.to), data: ranked.map(r => m.get(r.p.has ? r.p.c : r.a)), backgroundColor: '#2563eb', borderRadius: 5, maxBarThickness: 18 },
        { label: B.rangeLabel(...B.baseRange()), data: ranked.map(r => r.p.has ? m.get(r.p.b) : null), backgroundColor: (B.dark() ? '#475569' : '#cbd5e1'), borderRadius: 5, maxBarThickness: 18 },
    ] }, options: { indexAxis: 'y', interaction: { mode: 'index', axis: 'y', intersect: false }, scales: { x: B.axis(m.short), y: B.cat({ ticks: { autoSkip: false } }) },
        plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: c => c.dataset.label + ': ' + m.fmt(c.raw) } } } } }, i => B.setFilter(dim, ranked[i].k));

    const moved = cmp.map(r => ({ r, d: B.change(r.p, measure) })).filter(x => x.d !== null).sort((x, y) => y.d - x.d);
    const movers = moved.length > 10 ? moved.slice(0, 5).concat(moved.slice(-5)) : moved;
    $('moveBox').style.display = movers.length ? '' : 'none';
    $('moveNone').style.display = movers.length ? 'none' : '';
    if (movers.length) B.chart('movers', { type: 'bar', data: { labels: movers.map(x => x.r.name), datasets: [{ data: movers.map(x => x.d), backgroundColor: movers.map(x => x.d > 0 ? '#ef4444' : '#10b981'), borderRadius: 5, maxBarThickness: 20 }] },
        options: { indexAxis: 'y', interaction: { mode: 'index', axis: 'y', intersect: false }, scales: { x: B.axis(v => v + '%'), y: B.cat({ ticks: { autoSkip: false } }) }, plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => (c.raw > 0 ? '+' : '') + B.num(c.raw, 1) + '%' } } } } }, i => B.setFilter(dim, movers[i].r.k));

    // Scatter
    const maxC = Math.max(1, ...byBranch.map(x => x.a.cost));
    const coOf = Object.fromEntries(cur.map(r => [r.branch, r.company]));
    const sets = ['KAL', 'SAFL'].map(co => ({ label: co, backgroundColor: B.CO_COLOR[co] + 'aa', borderColor: B.CO_COLOR[co],
        data: byBranch.filter(x => coOf[x.k] === co && x.a.rate !== null).map(x => ({ x: x.a.perTx, y: x.a.rate, r: 5 + 15 * Math.sqrt(x.a.cost / maxC), k: x.k, c: x.a.cost })) })).filter(s => s.data.length);
    B.chart('scatter', { type: 'bubble', data: { datasets: sets }, options: { layout: { padding: 12 },
        scales: { x: B.axis(B.short, { title: { display: true, text: 'Units per transmitter per month' } }), y: B.axis(v => '₹' + v, { title: { display: true, text: '₹ per unit' } }) },
        plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: c => `${c.raw.k}: ${B.num(c.raw.x)} units, ${B.inr(c.raw.y, 2)}/unit, ${B.inrS(c.raw.c)}` } } } } },
        (i, s) => B.setFilter('branch', sets[s].data[i].k));

    // Head to head: ignore the filter on this dimension so a filtered branch can still be compared.
    const pool = B.slice(dim).cur, hg = B.group(pool, r => r[dim]);
    const hKeys = [...hg].map(([k, l]) => [k, B.agg(l)]).sort((x, y) => y[1].cost - x[1].cost);
    const hMap = new Map(hKeys);
    if (!hMap.has(hA)) hA = hMap.has(B.st.f[dim]) ? B.st.f[dim] : (hKeys[0] || [''])[0];
    if (!hMap.has(hB)) hB = (hKeys.find(x => x[0] !== hA) || [''])[0];
    const opts = sel => hKeys.map(([k]) => `<option value="${B.esc(k)}" ${k === sel ? 'selected' : ''}>${B.esc(B.dimText(dim, k))}</option>`).join('');
    $('hA').innerHTML = opts(hA); $('hB').innerHTML = opts(hB);
    $('hA').onchange = e => { hA = e.target.value; render(); };
    $('hB').onchange = e => { hB = e.target.value; render(); };
    if (hMap.has(hA) && hMap.has(hB)) {
        const x = hMap.get(hA), y = hMap.get(hB);
        const lines = [['Energy cost', 'cost', B.inr], ['Total units', 'units', B.num], ['₹ per unit', 'rate', v => B.inr(v, 2), 1], ['Units / tx / month', 'perTx', B.num, 1], ['Cost / tx / month', 'costPerTx', B.inr, 1], ['Common area', 'commonPct', v => B.num(v, 1) + '%', 1], ['Branches', 'branches', B.num]];
        $('h2h').innerHTML = '<div class="bi-h2h">' + lines.map(([t, k, f, eff]) => `<div class="a ${eff && x[k] < y[k] ? 'win' : ''}">${f(x[k])}</div><div class="m">${t}</div><div class="b ${eff && y[k] < x[k] ? 'win' : ''}">${f(y[k])}</div>`).join('') + '</div><p class="hint mt-3">Underlined is the more efficient side.</p>';
    } else $('h2h').innerHTML = '<div class="bi-note">Pick another “Compare by” option to find two items.</div>';

    // Heat matrix
    const hm = B.range(B.st.from, B.st.to).slice(-12), top = ranked.slice(0, 10), g = B.group(cur, r => r[dim]);
    const grid = top.map(r => { const gm = B.group(g.get(r.k), x => x.month); return hm.map(mo => gm.has(mo) ? m.get(B.agg(gm.get(mo))) : null); });
    const flat = grid.flat().filter(v => v !== null), lo = Math.min(...flat), hi = Math.max(...flat);
    $('heatTitle').textContent = m.label + ' matrix: ' + B.DIMS[dim].toLowerCase() + ' by month';
    $('heat').innerHTML = `<table class="bi-table bi-heat"><thead><tr><th>${B.DIMS[dim]}</th>${hm.map(mo => `<th class="n">${B.mLabel(mo)}</th>`).join('')}</tr></thead><tbody>` +
        top.map((r, i) => `<tr><td><a href="#" data-k="${B.esc(r.k)}">${B.esc(r.name)}</a></td>${grid[i].map(v => { if (v === null) return '<td class="n" style="color:#cbd5e1">–</td>'; const t = hi > lo ? (v - lo) / (hi - lo) : .5; return `<td class="h" style="background:rgba(37,99,235,${(.08 + t * .85).toFixed(2)});color:${t > .5 ? '#fff' : '#142033'}">${m.short(v)}</td>`; }).join('')}</tr>`).join('') + '</tbody></table>';
    $('heat').querySelectorAll('a').forEach(l => l.onclick = e => { e.preventDefault(); B.setFilter(dim, l.dataset.k); });

    // Intra-site
    if (!byBranch.some(x => x.k === intra)) intra = byBranch[0].k;
    $('intra').innerHTML = byBranch.map(x => `<option ${x.k === intra ? 'selected' : ''} value="${B.esc(x.k)}">${B.esc(x.k)}</option>`).join('');
    $('intra').onchange = e => { intra = e.target.value; render(); };
    const site = all.filter(r => r.branch === intra && tm.includes(r.month));
    const im = tm.filter(mo => site.some(r => r.month === mo));
    const tot = Object.fromEntries(im.map(mo => [mo, site.filter(r => r.month === mo).reduce((s, r) => s + r.own, 0)]));
    const tx = [...B.group(site, r => r.broadcaster + ' · ' + r.transmitter)];
    B.chart('intraChart', { type: 'bar', data: { labels: im.map(B.mLabel), datasets: tx.map(([k, l], i) => {
        const u = im.map(mo => l.filter(r => r.month === mo).reduce((s, r) => s + r.own, 0));
        return { label: k, u, data: u.map((v, j) => tot[im[j]] ? v / tot[im[j]] * 100 : 0), backgroundColor: B.COLORS[i % B.COLORS.length], maxBarThickness: 60 };
    }) }, options: { scales: { x: B.cat({ stacked: true }), y: B.axis(v => v + '%', { stacked: true, max: 100 }) },
        plugins: { legend: { position: 'bottom', labels: { font: { size: 10 } } }, tooltip: { callbacks: { label: c => `${c.dataset.label}: ${B.num(c.raw, 1)}% (${B.num(c.dataset.u[c.dataIndex])} units)` } } } } });

    $('alerts').innerHTML = odd.length ? odd.slice(0, 20).map(x => `<li data-b="${B.esc(x.row.branch)}"><div><b>${B.esc(x.row.broadcaster)}</b> · ${B.esc(x.row.branch)}<small>${B.esc(x.row.transmitter)} · ${B.mLabel(x.m)}: ${B.num(x.c.units)} vs ${B.num(x.avgU)} avg</small></div>${B.delta(x.du)}</li>`).join('')
        : '<div class="bi-note">Nothing unusual. This check needs at least three months of bills.</div>';
    $('alerts').querySelectorAll('li').forEach(li => li.onclick = () => { if (B.st.f.branch !== li.dataset.b) B.setFilter('branch', li.dataset.b); });

    // Detail
    const row = (name, x, pr, k, was) => ({ k, name, cost: x.cost, prev: was ? was.cost : null, moved: was ? x.cost - was.cost : null, invoice: x.invoice, share: a.cost ? x.cost / a.cost * 100 : 0, dCost: B.change(pr, 'cost'), units: x.units, dUnits: B.change(pr, 'units'),
        rate: x.rate, dRate: B.change(pr, 'rate'), perTx: x.perTx, commonPct: x.commonPct, diff: x.diff, deposit: x.deposit, refund: x.refund, debit: x.debit, bills: x.bills });
    $('detailTitle').textContent = B.DIMS[dim] + ' comparison';
    const cols = [{ k: 'name', t: B.DIMS[dim] }, { k: 'bills', t: 'Bills', f: 'num' }, { k: 'prev', t: 'Previous', f: 'inr' }, { k: 'cost', t: 'Energy cost', f: 'inr' }, { k: 'moved', t: 'Difference', f: 'inr' }, { k: 'share', t: 'Share', f: 'bar' }, { k: 'dCost', t: 'Cost chg', f: 'delta' },
        { k: 'units', t: 'Units', f: 'num' }, { k: 'dUnits', t: 'Units chg', f: 'delta' }, { k: 'rate', t: '₹/unit', f: 'inr2' }, { k: 'dRate', t: 'Rate chg', f: 'delta' },
        { k: 'perTx', t: 'Units/tx/mo', f: 'num' }, { k: 'commonPct', t: 'Common', f: 'pct' }];
    if (cur.some(r => r.s.corr)) cols.push({ k: 'diff', t: 'Correction', f: 'inr' });
    if (a.deposit) cols.push({ k: 'deposit', t: 'Deposit', f: 'inr' });
    if (a.refund) cols.push({ k: 'refund', t: 'ASD refund', f: 'inr' });
    cols.push({ k: 'debit', t: 'Debit note', f: 'inr' }, { k: 'invoice', t: 'Mgmt invoice', f: 'inr' });
    B.table('detail', cols, cmp.map(r => row(r.name, r.a, r.p, r.k, r.base)), { sort: 'cost', total: row('Total', a, p, '', base.length ? B.agg(base) : null), search: () => $('search').value, pick: r => B.setFilter(dim, r.k) });
    $('search').oninput = () => B.tableState.detail.draw();
}
B.start(render);
})();
</script>
<?php include 'includes/footer.php'; ?>
