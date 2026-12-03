<?php
/* Payroll analytics dashboard: next-step guide, health score, live KPIs, insights and charts. */
require __DIR__ . '/inc/bootstrap.php';
$u = require_login();
if (!can('view_all')) redirect('my.php');
$ym = current_month(); $_SESSION['pr_month'] = $ym;
$school = $_GET['school'] ?? '';
$run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);
$prevYm = date('Y-m', strtotime($ym . '-01 -1 month'));

/* ---------- data */
$where = ' WHERE l.month=?' . ($school !== '' ? ' AND l.school=?' : ''); $par = fn($m) => $school !== '' ? [$m, $school] : [$m];
$lines = rows('SELECT l.*, e.name, e.designation, e.gender FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id' . $where, $par($ym));
$prev = []; foreach (rows('SELECT l.emp_id, l.net, l.gross FROM ' . T('lines') . ' l' . $where, $par($prevYm)) as $p) $prev[$p['emp_id']] = $p;
$K = ['n' => 0, 'gross' => 0, 'net' => 0, 'ded' => 0, 'tds' => 0, 'pf' => 0, 'pt' => 0, 'other' => 0, 'erpf' => 0, 'lop' => 0, 'lopAmt' => 0, 'lopStaff' => 0, 'clean' => 0, 'red' => 0, 'amber' => 0];
$comp = array_fill_keys(array_keys(EARNINGS), 0) + ['arrears' => 0, 'other_earnings' => 0];
$bySchool = []; $bands = ['< 25K' => 0, '25–50K' => 0, '50–75K' => 0, '75K–1L' => 0, '1–1.5L' => 0, '1.5–2L' => 0, '> 2L' => 0];
$flagCount = []; $movers = []; $gender = ['M' => 0, 'F' => 0, '?' => 0];
foreach ($lines as $l) {
    $c = json_decode($l['data'], true); $fl = json_decode($l['flags'], true) ?: [];
    foreach ($fl as $f) { $flagCount[$f[2]] = ($flagCount[$f[2]] ?? 0) + 1; $f[0] === 'danger' ? $K['red']++ : $K['amber']++; }
    if (!array_filter($fl, fn($f) => $f[0] === 'danger')) $K['clean']++;
    if (!$c) continue;
    $K['n']++; $K['gross'] += $c['gross']; $K['net'] += $c['net']; $K['ded'] += $c['total_ded'];
    $K['tds'] += $c['deductions']['tds']; $K['pf'] += $c['deductions']['pf']; $K['pt'] += $c['deductions']['pt'];
    $K['other'] += $c['deductions']['accs'] + $c['deductions']['other_deductions'] + ($c['deductions']['salary_adv'] ?? 0) + ($c['deductions']['short_ded'] ?? 0); $K['erpf'] += $c['employer_pf'] ?? 0;
    $K['lop'] += $c['lop_days']; $K['lopAmt'] += $c['lop_amount'] ?? 0; if ($c['lop_days'] > 0) $K['lopStaff']++;
    foreach ($comp as $k => $_) $comp[$k] += $c['earnings'][$k] ?? 0;
    $s = $l['school'] ?: '—'; $bySchool[$s] ??= ['n' => 0, 'gross' => 0, 'net' => 0, 'ded' => 0, 'lop' => 0];
    $bySchool[$s]['n']++; $bySchool[$s]['gross'] += $c['gross']; $bySchool[$s]['net'] += $c['net']; $bySchool[$s]['ded'] += $c['total_ded']; $bySchool[$s]['lop'] += $c['lop_days'];
    $n = $c['net']; $bands[$n < 25000 ? '< 25K' : ($n < 50000 ? '25–50K' : ($n < 75000 ? '50–75K' : ($n < 100000 ? '75K–1L' : ($n < 150000 ? '1–1.5L' : ($n < 200000 ? '1.5–2L' : '> 2L')))))]++;
    $gender[in_array($l['gender'], ['M', 'F']) ? $l['gender'] : '?']++;
    if (isset($prev[$l['emp_id']]) && $prev[$l['emp_id']]['net'] > 0) { $d = $c['net'] - $prev[$l['emp_id']]['net']; if (abs($d) >= 1) $movers[] = [$l['emp_id'], $l['name'], $prev[$l['emp_id']]['net'], $c['net'], $d]; }
}
uasort($bySchool, fn($a, $b) => $b['net'] <=> $a['net']);
usort($movers, fn($a, $b) => abs($b[4]) <=> abs($a[4])); $movers = array_slice($movers, 0, 6);
$prevTot = row('SELECT COUNT(*) n, SUM(gross) g, SUM(net) nt, SUM(deductions) d FROM ' . T('lines') . ' l' . $where, $par($prevYm));
$pct = fn($a, $b) => $b ? ($a - $b) / $b * 100 : null;
$trend = rows('SELECT l.month, COUNT(*) n, SUM(l.gross) g, SUM(l.net) nt, SUM(l.deductions) d FROM ' . T('lines') . ' l WHERE l.month<=? AND l.month>?' . ($school !== '' ? ' AND l.school=?' : '') . ' GROUP BY l.month ORDER BY l.month',
    $school !== '' ? [$ym, date('Y-m', strtotime($ym . '-01 -12 month')), $school] : [$ym, date('Y-m', strtotime($ym . '-01 -12 month'))]);
$health = $lines ? round($K['clean'] / count($lines) * 100) : 0;

/* ---------- next step guide */
$nEmp = (int)val('SELECT COUNT(*) FROM ' . T('employees') . " WHERE status='Active'");
$nAtt = (int)val('SELECT COUNT(*) FROM ' . T('attendance') . ' WHERE month=?', [$ym]);
$st = $run['status'] ?? null; $lvl = ['calculated' => 1, 'hr_verified' => 2, 'approved' => 3, 'locked' => 4, 'paid' => 5][$st] ?? 0;
$steps = [['Employees', $nEmp > 0], ['Attendance', $nAtt >= $nEmp && $nEmp], ['Calculate', $lvl >= 1], ['Validate', $lvl >= 1 && $K['red'] == 0 || $lvl >= 2], ['HR verify', $lvl >= 2], ['Accounts approve', $lvl >= 3], ['Lock', $lvl >= 4], ['Bank & slips', $lvl >= 5]];
$next = match (true) {
    $nEmp === 0 => ['Upload the Employee Master & salary structure', 'Download the template, fill it once, upload it.', 'upload.php', 'fa-id-card', 'HR'],
    $nAtt < $nEmp => ["Fetch attendance from ERP for " . month_label($ym), "$nAtt of $nEmp employees have attendance. One click reads the ERP biometric attendance; review absences, then apply.", "attendance_erp.php?month=$ym", 'fa-fingerprint', 'HR'],
    $lvl === 0 => ['Review & generate the final salary sheet', 'All inputs are ready. The review window shows every salary before anything is saved – check once, edit if needed, confirm.', "process.php?month=$ym&review=1", 'fa-search-dollar', 'HR / Accounts'],
    $lvl === 1 && ($RSx = review_status($ym)) && (!$RSx['confirmed'] || $RSx['drift']) => [$RSx['drift'] ? 'Data changed – review again' : 'Review & confirm the calculation', $RSx['drift'] ? 'Attendance, structure or rules changed after confirmation. Re-check and confirm before HR verification.' : 'Open the review window, check once and confirm. HR verification unlocks after that.', "process.php?month=$ym&review=1", 'fa-search-dollar', 'HR'],
    $lvl === 1 && $K['red'] > 0 => ["Resolve {$K['red']} validation error(s)", 'Fix the data and re-calculate, or add an HR note on each one.', "process.php?month=$ym", 'fa-exclamation-triangle', 'HR'],
    $lvl === 1 => ['HR verification', 'Review the register and verify it for Accounts.', "process.php?month=$ym", 'fa-user-check', 'HR'],
    $lvl === 2 => ['Accounts approval', 'Check totals, TDS and PF, then approve.', "process.php?month=$ym", 'fa-stamp', 'Accounts'],
    $lvl === 3 => ['Finalize & lock payroll', 'Locking freezes the month and releases the bank file and slips.', "process.php?month=$ym", 'fa-lock', 'Accounts'],
    $lvl === 4 => ['Release payment', 'Download the bank file, upload it in net-banking, then record UTRs.', "payment.php?month=$ym", 'fa-university', 'Accounts'],
    default => ['Payroll closed and paid', 'Slips are visible to employees. Statutory Excel files are ready in Reports.', "reports.php?month=$ym", 'fa-check-circle', 'Done'],
};

/* ---------- auto insights */
$ins = [];
if ($K['n']) {
    if ($prevTot && $prevTot['nt'] > 0) { $p = $pct($K['net'], $prevTot['nt']); $ins[] = ['fa-chart-line', sprintf('Net payroll is <b>%s %.1f%%</b> vs %s (₹%s → ₹%s).', $p >= 0 ? 'up' : 'down', abs($p), date('M', strtotime($prevYm . '-01')), inr($prevTot['nt'], 0), inr($K['net'], 0))]; }
    if ($bySchool) { $top = array_key_first($bySchool); $ins[] = ['fa-university', sprintf('<b>%s</b> accounts for <b>%.0f%%</b> of net payroll (%d staff).', h($top), $bySchool[$top]['net'] / $K['net'] * 100, $bySchool[$top]['n'])]; }
    $ins[] = ['fa-hand-holding-usd', sprintf('Staff take home <b>%.1f%%</b> of gross; TDS is %.1f%%, PF %.1f%%.', $K['net'] / $K['gross'] * 100, $K['tds'] / $K['gross'] * 100, $K['pf'] / $K['gross'] * 100)];
    $ins[] = ['fa-calendar-minus', $K['lopStaff'] ? sprintf('<b>%d</b> employee(s) had LOP (%s days), saving <b>₹%s</b>.', $K['lopStaff'], 0 + $K['lop'], inr($K['lopAmt'], 0)) : 'No loss-of-pay this month – full attendance across all staff.'];
    $ins[] = ['fa-building', sprintf('Cost to university = gross ₹%s + employer PF ₹%s = <b>₹%s</b>.', inr($K['gross'], 0), inr($K['erpf'], 0), inr($K['gross'] + $K['erpf'], 0))];
    if ($movers) $ins[] = ['fa-random', sprintf('Biggest change: <b>%s</b> (%s₹%s vs last month).', h($movers[0][1]), $movers[0][4] > 0 ? '+' : '−', inr(abs($movers[0][4]), 0))];
}

page_head('Payroll Dashboard');
$schools = array_column(rows('SELECT DISTINCT school FROM ' . T('employees') . " WHERE school<>'' ORDER BY school"), 'school');
$sOpt = '<select name="school" class="form-control form-control-sm mr-2" onchange="this.form.submit()"><option value="">All schools (university-wide)</option>';
foreach ($schools as $s) $sOpt .= '<option' . ($s === $school ? ' selected' : '') . '>' . h($s) . '</option>'; $sOpt .= '</select>';
echo str_replace('</form>', $sOpt . status_badge($st) . '</form>', month_picker($ym));
?>
<!-- NEXT STEP + PROGRESS -->
<div class="next-card mb-3"><div class="d-flex align-items-center flex-wrap">
  <div class="next-ico"><i class="fas <?= $next[3] ?>"></i></div>
  <div class="flex-grow-1 px-3"><div class="next-lbl">NEXT STEP · <?= h($next[4]) ?></div><div class="next-ttl"><?= h($next[0]) ?></div><div class="next-sub"><?= h($next[1]) ?></div></div>
  <a href="<?= h($next[2]) ?>" class="btn btn-light btn-lg font-weight-bold mt-2 mt-md-0">Go <i class="fas fa-arrow-right"></i></a></div>
  <div class="prog mt-3"><?php foreach ($steps as $i => [$nm, $ok]) echo "<div class='pstep " . ($ok ? 'ok' : '') . "'><span>" . ($ok ? '<i class="fas fa-check"></i>' : $i + 1) . '</span>' . h($nm) . '</div>'; ?></div>
</div>

<?php if (!$K['n']): ?><div class="alert alert-info">No salary data for <?= h(month_label($ym)) ?><?= $school ? ' / ' . h($school) : '' ?> yet. Follow the next step above.</div><?php else: ?>
<!-- KPIs -->
<div class="row">
<?php
$kp = [['Net payable', $K['net'], 'fa-wallet', '#28a745', $pct($K['net'], $prevTot['nt'] ?? 0)], ['Gross salary', $K['gross'], 'fa-rupee-sign', '#7F1F5D', $pct($K['gross'], $prevTot['g'] ?? 0)],
       ['Deductions', $K['ded'], 'fa-minus-circle', '#dc3545', $pct($K['ded'], $prevTot['d'] ?? 0)], ['Employees paid', $K['n'], 'fa-users', '#3c8dbc', $pct($K['n'], $prevTot['n'] ?? 0)],
       ['Avg net / employee', $K['net'] / $K['n'], 'fa-user-tag', '#F89621', null], ['Cost to university', $K['gross'] + $K['erpf'], 'fa-building', '#6f42c1', null]];
foreach ($kp as [$l, $v, $ic, $c, $ch]) {
    $money = $l !== 'Employees paid';
    echo "<div class='col-6 col-md-4 col-xl-2 mb-3'><div class='kpi' style='--c:$c'><i class='fas $ic ic'></i><div class='lbl'>" . h($l) . "</div><div class='val'>" . ($money ? '₹' : '') . "<span class='countup' data-v='" . round($v) . "'>0</span></div>" .
        ($ch !== null ? "<div class='sub " . ($ch >= 0 ? 'up' : 'down') . "'><i class='fas fa-caret-" . ($ch >= 0 ? 'up' : 'down') . "'></i> " . sprintf('%.1f%%', abs($ch)) . ' vs last month</div>' : "<div class='sub'>&nbsp;</div>") . '</div></div>';
} ?>
</div>

<div class="row">
 <!-- health -->
 <div class="col-lg-3 col-md-5 mb-3"><div class="card card-top h-100"><div class="card-header">Payroll health</div><div class="card-body text-center">
   <div class="gauge" style="--p:<?= $health ?>;--gc:<?= $health >= 95 ? '#28a745' : ($health >= 80 ? '#F89621' : '#dc3545') ?>"><span><?= $health ?>%</span></div>
   <div class="small-muted mt-2"><?= $K['clean'] ?> of <?= count($lines) ?> records error-free</div>
   <div class="mt-2 text-left"><?php if (!$flagCount) echo '<div class="flag" style="background:#d4edda;color:#155724">✓ All checks passed</div>';
     arsort($flagCount); foreach (array_slice($flagCount, 0, 5, true) as $m => $c) echo "<div class='d-flex justify-content-between small border-bottom py-1'><span>" . h(mb_strimwidth($m, 0, 38, '…')) . "</span><b>$c</b></div>"; ?></div>
   <a href="process.php?month=<?= $ym ?>" class="btn btn-sm btn-outline-secondary mt-2">Open validation</a></div></div></div>
 <!-- insights -->
 <div class="col-lg-5 col-md-7 mb-3"><div class="card card-top h-100"><div class="card-header"><i class="fas fa-lightbulb text-warning"></i> Insights (auto-generated)</div><div class="card-body">
   <?php foreach ($ins as [$ic, $t]) echo "<div class='insight'><i class='fas $ic'></i><div>$t</div></div>"; ?></div></div></div>
 <!-- money split -->
 <div class="col-lg-4 mb-3"><div class="card card-top h-100"><div class="card-header">Where the gross goes</div><div class="card-body"><canvas id="cSplit" height="210"></canvas></div></div></div>
</div>

<div class="row">
 <div class="col-lg-7 mb-3"><div class="card card-top h-100"><div class="card-header">12-month trend<?= $school ? ' – ' . h($school) : '' ?></div><div class="card-body"><canvas id="cTrend" height="120"></canvas></div></div></div>
 <div class="col-lg-5 mb-3"><div class="card card-top h-100"><div class="card-header">School-wise net &amp; deductions</div><div class="card-body"><canvas id="cSchool" height="<?= max(150, count($bySchool) * 34) ?>"></canvas></div></div></div>
</div>

<div class="row">
 <div class="col-lg-4 mb-3"><div class="card card-top h-100"><div class="card-header">Net salary bands (staff count)</div><div class="card-body"><canvas id="cBands" height="190"></canvas></div></div></div>
 <div class="col-lg-4 mb-3"><div class="card card-top h-100"><div class="card-header">Earnings composition</div><div class="card-body"><canvas id="cComp" height="190"></canvas></div></div></div>
 <div class="col-lg-4 mb-3"><div class="card card-top h-100"><div class="card-header">Biggest changes vs <?= date('M', strtotime($prevYm . '-01')) ?></div><div class="card-body p-0">
  <table class="table table-sm mb-0"><?php foreach ($movers as [$id, $nm, $a, $b, $d]) echo '<tr><td><b>' . h($nm) . '</b><div class="small-muted">' . h($id) . "</div></td><td class='money small-muted'>" . inr($a, 0) . ' → ' . inr($b, 0) . "</td><td class='money " . ($d >= 0 ? 'text-success' : 'text-danger') . "'><b>" . ($d >= 0 ? '+' : '−') . inr(abs($d), 0) . '</b></td></tr>';
   if (!$movers) echo '<tr><td class="p-3 text-muted">No previous month to compare.</td></tr>'; ?></table></div></div></div>
</div>

<div class="card card-top mb-3"><div class="card-header d-flex justify-content-between"><span>School-wise summary</span><a href="reports.php?type=university&month=<?= $ym ?>" class="btn btn-sm btn-success py-0"><i class="fas fa-file-excel"></i> University Excel</a></div><div class="card-body p-0">
 <table class="table table-sm table-hover mb-0"><thead><tr><th>School</th><th class="text-right">Staff</th><th class="money">Gross</th><th class="money">Deductions</th><th class="money">Net</th><th style="width:22%">Share of net</th><th class="text-right">LOP days</th><th></th></tr></thead><tbody>
 <?php foreach ($bySchool as $s => $v) echo '<tr><td>' . h($s) . "</td><td class='text-right'>{$v['n']}</td><td class='money'>" . inr($v['gross'], 0) . "</td><td class='money'>" . inr($v['ded'], 0) . "</td><td class='money font-weight-bold'>" . inr($v['net'], 0) .
   "</td><td><div class='progress' style='height:8px'><div class='progress-bar' style='width:" . round($v['net'] / $K['net'] * 100, 1) . "%;background:#7F1F5D'></div></div><span class='small-muted'>" . round($v['net'] / $K['net'] * 100, 1) . "%</span></td><td class='text-right'>" . (0 + $v['lop']) .
   "</td><td class='text-right'><a class='btn btn-sm btn-outline-success py-0' href='reports.php?type=school&month=$ym&school=" . urlencode($s) . "'><i class='fas fa-file-excel'></i></a> <a class='btn btn-sm btn-outline-primary py-0' href='?month=$ym&school=" . urlencode($s) . "'><i class='fas fa-filter'></i></a></td></tr>"; ?>
 </tbody></table></div></div>
<?php
$C = ['plum' => '#7F1F5D', 'mus' => '#F89621', 'grn' => '#28a745', 'red' => '#dc3545', 'blu' => '#3c8dbc', 'pur' => '#6f42c1', 'tea' => '#17a2b8', 'gry' => '#adb5bd'];
$compL = []; $compV = []; foreach ($comp as $k => $v) if ($v > 0) { $compL[] = EARNINGS[$k] ?? ucfirst(str_replace('_', ' ', $k)); $compV[] = round($v); }
$js = 'var PR=' . json_encode([
    'split' => ['l' => ['Net to staff', 'Income tax (TDS)', 'Provident Fund', 'Professional Tax', 'Other deductions'], 'v' => array_map('round', [$K['net'], $K['tds'], $K['pf'], $K['pt'], $K['other']])],
    'trend' => ['l' => array_map(fn($t) => date('M y', strtotime($t['month'] . '-01')), $trend), 'g' => array_map(fn($t) => round($t['g']), $trend), 'n' => array_map(fn($t) => round($t['nt']), $trend), 'c' => array_map(fn($t) => (int)$t['n'], $trend)],
    'school' => ['l' => array_keys($bySchool), 'n' => array_map(fn($v) => round($v['net']), array_values($bySchool)), 'd' => array_map(fn($v) => round($v['ded']), array_values($bySchool))],
    'bands' => ['l' => array_keys($bands), 'v' => array_values($bands)], 'comp' => ['l' => $compL, 'v' => $compV], 'C' => $C]) . ';';
page_foot($js . <<<'JS'
var inr=function(v){return '₹'+Math.round(v).toLocaleString('en-IN')}, short=function(v){return v>=1e7?(v/1e7).toFixed(2)+' Cr':v>=1e5?(v/1e5).toFixed(1)+' L':v>=1e3?(v/1e3).toFixed(0)+'K':v};
Chart.defaults.global.defaultFontFamily='"Source Sans Pro",Arial'; Chart.defaults.global.legend.labels.boxWidth=12;
var tipMoney={callbacks:{label:function(t,d){var ds=d.datasets[t.datasetIndex];return (ds.label||d.labels[t.index])+': '+inr(ds.data[t.index])}}};
var C=PR.C;
new Chart(cSplit,{type:'doughnut',data:{labels:PR.split.l,datasets:[{data:PR.split.v,backgroundColor:[C.grn,C.mus,C.pur,C.tea,C.gry],borderWidth:2}]},options:{cutoutPercentage:62,legend:{position:'right'},tooltips:tipMoney}});
new Chart(cTrend,{type:'bar',data:{labels:PR.trend.l,datasets:[
  {type:'line',label:'Employees',data:PR.trend.c,yAxisID:'y2',borderColor:C.mus,backgroundColor:'transparent',pointBackgroundColor:C.mus,lineTension:.3},
  {label:'Gross',data:PR.trend.g,backgroundColor:'rgba(127,31,93,.25)',borderColor:C.plum,borderWidth:1},
  {label:'Net',data:PR.trend.n,backgroundColor:C.plum}]},
  options:{tooltips:{mode:'index',intersect:false,callbacks:{label:function(t,d){var ds=d.datasets[t.datasetIndex];return ds.label+': '+(ds.yAxisID?ds.data[t.index]:inr(ds.data[t.index]))}}},
  scales:{yAxes:[{ticks:{beginAtZero:true,callback:short}},{id:'y2',position:'right',gridLines:{display:false},ticks:{beginAtZero:true,precision:0}}]}}});
new Chart(cSchool,{type:'horizontalBar',data:{labels:PR.school.l,datasets:[{label:'Net',data:PR.school.n,backgroundColor:C.plum},{label:'Deductions',data:PR.school.d,backgroundColor:C.mus}]},
  options:{tooltips:tipMoney,scales:{xAxes:[{stacked:true,ticks:{callback:short}}],yAxes:[{stacked:true}]}}});
new Chart(cBands,{type:'bar',data:{labels:PR.bands.l,datasets:[{label:'Employees',data:PR.bands.v,backgroundColor:C.tea}]},options:{legend:{display:false},scales:{yAxes:[{ticks:{beginAtZero:true,precision:0}}]}}});
new Chart(cComp,{type:'pie',data:{labels:PR.comp.l,datasets:[{data:PR.comp.v,backgroundColor:[C.plum,C.mus,C.blu,C.tea,C.pur,C.grn,C.red,C.gry,'#20c997','#e83e8c']}]},options:{legend:{position:'right'},tooltips:tipMoney}});
$('.countup').each(function(){var el=$(this),to=+el.data('v'),t0=null;function f(ts){t0=t0||ts;var p=Math.min(1,(ts-t0)/900);el.text(Math.round(to*(1-Math.pow(1-p,3))).toLocaleString('en-IN'));if(p<1)requestAnimationFrame(f)}requestAnimationFrame(f)});
JS);
endif;
if (!$K['n']) page_foot();
