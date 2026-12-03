<?php
/* Employee self-service: own salary slips (finalized months), YTD, and self-service salary certificate. */
require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/cert_view.php';
require_once __DIR__ . '/inc/erp_attendance.php';
$u = require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'request') {   // staff: report a mis-punch / on-duty day
    csrf_check(); $d = $_POST['d'] ?? ''; $code = in_array($_POST['code'] ?? '', ['MP', 'OD'], true) ? $_POST['code'] : 'MP';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $d > date('Y-m-d') || $d < date('Y-m-d', strtotime('-60 days'))) { flash('Choose a date in the last 60 days.', 'danger'); redirect('my.php'); }
    $cyc = (int)date('j', strtotime($d)) >= 25 ? date('Y-m', strtotime(date('Y-m-01', strtotime($d)) . ' +1 month')) : substr($d, 0, 7);
    q('DELETE FROM ' . T('att_exc') . " WHERE emp_id=? AND d=? AND status='requested'", [$u['emp_id'], $d]);
    q('INSERT INTO ' . T('att_exc') . " (month, emp_id, d, code, reason, status, requested_by, created_at) VALUES (?,?,?,?,?,'requested',?,?)", [$cyc, $u['emp_id'], $d, $code, mb_substr(trim($_POST['reason'] ?? ''), 0, 250), $u['emp_id'], date('Y-m-d H:i:s')]);
    audit('att_request', "$d $code", $cyc); flash('Request sent to HR for ' . date('d M Y', strtotime($d)) . '.'); redirect('my.php');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try { $id = issue_certificate($u['emp_id'], $_POST['month'] ?: null, trim($_POST['purpose']), trim($_POST['to']), $u['emp_id'], !empty($_POST['ytd'])); redirect("certificate.php?id=$id"); }
    catch (Throwable $e) { flash(h($e->getMessage()), 'danger'); redirect('my.php'); }
}
$e = row('SELECT * FROM ' . T('employees') . ' WHERE emp_id=?', [$u['emp_id']]);
$slips = rows('SELECT l.*, r.status FROM ' . T('lines') . ' l JOIN ' . T('runs') . " r ON r.month=l.month WHERE l.emp_id=? AND r.status IN ('locked','paid') ORDER BY l.month DESC", [$u['emp_id']]);
page_head('My Salary');
if (!$e) { echo '<div class="alert alert-info">Your employee record (' . h($u['emp_id']) . ') is not in payroll yet.</div>'; page_foot(); exit; }
$last = $slips[0] ?? null; $lc = $last ? json_decode($last['data'], true) : null;
?>
<div class="row">
 <div class="col-md-4 mb-3"><div class="kpi"><i class="fas fa-user ic"></i><div class="lbl"><?= h($e['emp_id']) ?></div><div class="val" style="font-size:18px"><?= h($e['name']) ?></div><div class="sub"><?= h($e['designation']) ?> · <?= h($e['school']) ?></div></div></div>
 <div class="col-md-4 mb-3"><div class="kpi" style="--c:#28a745"><i class="fas fa-wallet ic"></i><div class="lbl">Last net salary <?= $last ? '(' . h(month_label($last['month'])) . ')' : '' ?></div><div class="val">₹<?= inr($last['net'] ?? 0, 0) ?></div><div class="sub"><?= $last ? 'Gross ₹' . inr($last['gross'], 0) . ' · Tax ₹' . inr($lc['deductions']['tds'], 0) : '' ?></div></div></div>
 <div class="col-md-4 mb-3"><div class="kpi" style="--c:#F89621"><i class="fas fa-chart-line ic"></i><div class="lbl">This FY so far</div>
  <?php $fy = (int)date('Y') - ((int)date('n') < 4 ? 1 : 0); $y = row('SELECT SUM(net) n, SUM(gross) g FROM ' . T('lines') . ' l JOIN ' . T('runs') . " r ON r.month=l.month WHERE l.emp_id=? AND l.month>=? AND r.status IN ('locked','paid')", [$u['emp_id'], "$fy-04"]); ?>
  <div class="val">₹<?= inr($y['n'] ?? 0, 0) ?></div><div class="sub">Gross ₹<?= inr($y['g'] ?? 0, 0) ?> since April <?= $fy ?></div></div></div>
</div>
<div class="row"><div class="col-lg-7 mb-3"><div class="card card-top"><div class="card-header">My salary slips</div><div class="card-body p-0"><table class="table table-sm mb-0"><thead><tr><th>Month</th><th class="money">Gross</th><th class="money">Deductions</th><th class="money">Net</th><th>Paid</th><th></th></tr></thead><tbody>
<?php foreach ($slips as $s) echo '<tr><td>' . h(month_label($s['month'])) . "</td><td class='money'>" . inr($s['gross']) . "</td><td class='money'>" . inr($s['deductions']) . "</td><td class='money font-weight-bold'>" . inr($s['net']) . '</td><td>' . ($s['pay_status'] === 'paid' ? '<span class="badge badge-success">' . h($s['paid_on']) . '</span>' : '<span class="badge badge-secondary">processing</span>') . "</td><td><a target='_blank' class='btn btn-sm py-0 btn-outline-primary' href='payslip.php?month={$s['month']}&emp=" . urlencode($u['emp_id']) . "'><i class='fas fa-download'></i> Slip</a></td></tr>";
if (!$slips) echo '<tr><td colspan="6" class="text-muted p-3">No finalized salary slips yet.</td></tr>'; ?></tbody></table></div></div></div>
<div class="col-lg-5 mb-3"><form method="post" class="card card-top mb-3"><?= csrf_field() ?><input type="hidden" name="act" value="request"><div class="card-header"><i class="fas fa-fingerprint"></i> Report a mis-punch / on-duty day</div><div class="card-body">
 <div class="form-row"><div class="col-5 form-group"><label class="small mb-0">Date</label><input type="date" name="d" class="form-control form-control-sm" max="<?= date('Y-m-d') ?>" required></div>
 <div class="col-7 form-group"><label class="small mb-0">What happened</label><select name="code" class="form-control form-control-sm"><option value="MP">Forgot to punch / machine problem</option><option value="OD">On official duty outside campus</option></select></div></div>
 <input name="reason" class="form-control form-control-sm mb-2" placeholder="Short reason" required><button class="btn btn-sm btn-plum">Send to HR</button>
 <?php foreach (rows('SELECT * FROM ' . T('att_exc') . " WHERE requested_by=? AND emp_id=? ORDER BY id DESC LIMIT 4", [$u['emp_id'], $u['emp_id']]) as $x) echo "<div class='small mt-1'>" . date('d M', strtotime($x['d'])) . ' · ' . h($x['code']) . " · <span class='badge badge-" . ($x['status'] === 'requested' ? 'warning' : ($x['status'] === 'rejected' ? 'danger' : 'success')) . "'>" . h($x['status'] === 'requested' ? 'waiting' : $x['status']) . '</span></div>'; ?>
</div></form>
<form method="post" class="card card-top"><?= csrf_field() ?><div class="card-header"><i class="fas fa-certificate"></i> Get my salary certificate</div><div class="card-body">
 <div class="form-group"><label>Based on month</label><select name="month" class="form-control"><option value="">Latest</option><?php foreach ($slips as $s) echo "<option value='{$s['month']}'>" . month_label($s['month']) . '</option>'; ?></select></div>
 <div class="form-group"><label>Purpose</label><input name="purpose" class="form-control" placeholder="e.g. Home loan"></div>
 <div class="form-group"><label>Addressed to (optional)</label><textarea name="to" class="form-control" rows="2"></textarea></div>
 <div class="custom-control custom-checkbox mb-3"><input type="checkbox" class="custom-control-input" id="ytd" name="ytd" value="1"><label class="custom-control-label" for="ytd">Include salary paid so far this financial year</label></div>
 <button class="btn btn-plum btn-block" <?= $slips ? '' : 'disabled' ?>>Generate certificate</button>
 <?php foreach (rows('SELECT * FROM ' . T('certificates') . ' WHERE emp_id=? ORDER BY id DESC LIMIT 5', [$u['emp_id']]) as $c) echo "<div class='small mt-2'><a target='_blank' href='certificate.php?id={$c['id']}'>" . h($c['ref_no']) . '</a> · ' . h($c['purpose']) . '</div>'; ?>
</div></form></div></div>
<?php page_foot();
