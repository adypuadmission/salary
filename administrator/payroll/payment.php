<?php
/* Accounts: bank bulk-payment file (NEFT/RTGS/IFT), payment advice, and reconciliation (UTR upload / mark paid).
 * The module never moves money itself – Accounts uploads the file in the university's bank portal and records the result here. */
require __DIR__ . '/inc/bootstrap.php';
require_perm('payment');
$u = me(); $ym = current_month(); $_SESSION['pr_month'] = $ym; $R = rules();
$run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);
$ready = $run && in_array($run['status'], ['locked', 'paid'], true);

function bank_rows(string $ym, array $R): array {
    $ok = []; $held = []; $mon = strtoupper(date('M', strtotime($ym . '-01'))); $yr = date('Y', strtotime($ym . '-01'));
    foreach (rows('SELECT l.*, e.name, e.bank_ac, e.ifsc, e.email, e.bank_name FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id WHERE l.month=? AND l.net>0 ORDER BY l.school, l.emp_id', [$ym]) as $l) {
        $ifsc = strtoupper((string)$l['ifsc']);
        if ($l['pay_status'] === 'hold') { $held[] = $l + ['why' => 'On hold by HR / Accounts']; continue; }
        if (!$l['bank_ac'] || !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) { $held[] = $l + ['why' => 'Bank account / IFSC missing']; continue; }
        $type = $R['debit_bank_ifsc_prefix'] && str_starts_with($ifsc, $R['debit_bank_ifsc_prefix']) ? 'IFT' : ((float)$l['net'] >= (float)$R['rtgs_threshold'] ? 'RTGS' : 'NEFT');
        $ok[] = ['type' => $type, 'debit' => $R['debit_account'], 'name' => mb_strtoupper(preg_replace('/[^A-Za-z .]/', '', $l['name'])), 'ac' => (string)$l['bank_ac'], 'ifsc' => $ifsc,
                 'amt' => round((float)$l['net'], 2), 'narr' => str_replace(['{MON}', '{YEAR}'], [$mon, $yr], $R['narration']), 'emp' => $l['emp_id'], 'email' => (string)$l['email'], 'status' => $l['pay_status'], 'utr' => $l['utr']];
    }
    return [$ok, $held];
}
[$ok, $held] = $ready ? bank_rows($ym, $R) : [[], []];

if (isset($_GET['file']) && $ready) {
    $dueAmt = array_sum(array_map(fn($r) => $r['status'] !== 'paid' ? $r['amt'] : 0, $ok));
    audit('bank_file', count(array_filter($ok, fn($r) => $r['status'] !== 'paid')) . ' txns, ₹' . inr($dueAmt, 0) . ' (' . $_GET['file'] . ')' . (!empty($_GET['ack']) ? ' – pre-payment check confirmed' : ''), $ym);
    $hdr = ['Sr No', 'Txn Type', 'Debit Account No', 'Beneficiary Name', 'Beneficiary Account No', 'IFSC', 'Amount', 'Narration', 'Emp ID', 'Beneficiary Email'];
    $due = array_values(array_filter($ok, fn($r) => $r['status'] !== 'paid'));
    $data = []; foreach ($due as $i => $r) $data[] = [$i + 1, $r['type'], $r['debit'], $r['name'], $r['ac'], $r['ifsc'], $r['amt'], $r['narr'], $r['emp'], $r['email']];
    $fn = 'ADYPU_Salary_Bank_' . date('M_Y', strtotime($ym . '-01'));
    if ($_GET['file'] === 'csv') {
        header('Content-Type: text/csv'); header("Content-Disposition: attachment; filename=\"$fn.csv\"");
        $o = fopen('php://output', 'w'); fputcsv($o, $hdr, ',', '"', '\\'); foreach ($data as $d) fputcsv($o, $d, ',', '"', '\\'); exit;
    }
    xlsx_download("$fn.xlsx", ['Bank Upload' => ['header' => $hdr, 'rows' => $data, 'money' => [6], 'totals' => true]]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_check(); $now = date('Y-m-d');
    try {
        if (($_POST['act'] ?? '') === 'utr') {
            $f = $_FILES['file'] ?? null; if (!$f || $f['error']) throw new RuntimeException('Choose the bank response file.');
            $n = 0; $bad = []; archive_upload($f['tmp_name'], $f['name'], 'bank_response', $ym);
            foreach (xlsx_read($f['tmp_name'], null, $f['name']) as $r) {
                $id = strtoupper(trim((string)($r['emp_id'] ?? $r['employee_id'] ?? $r['emp_code'] ?? ''))); $utr = trim((string)($r['utr'] ?? $r['utr_no'] ?? $r['reference'] ?? $r['ref_no'] ?? ''));
                $st = strtolower(trim((string)($r['status'] ?? 'success'))); if (!$id) continue;
                $paid = in_array($st, ['success', 'paid', 'processed', 'completed', 's'], true);
                $c = q('UPDATE ' . T('lines') . ' SET pay_status=?, utr=?, paid_on=? WHERE month=? AND emp_id=?', [$paid ? 'paid' : 'failed', $utr, $paid ? $now : null, $ym, $id])->rowCount();
                $c ? $n++ : $bad[] = $id;
            }
            audit('utr_upload', "$n rows" . ($bad ? '; unknown: ' . implode(',', $bad) : ''), $ym); flash("$n payment results recorded." . ($bad ? ' Unknown Emp IDs: ' . h(implode(', ', $bad)) : ''));
        } elseif (($_POST['act'] ?? '') === 'release') {
            $id = (string)($_POST['emp_id'] ?? ''); $why = trim((string)($_POST['reason'] ?? ''));
            if ($why === '') throw new RuntimeException('Give a reason for releasing the hold.');
            $c = q('UPDATE ' . T('lines') . " SET pay_status='pending' WHERE month=? AND emp_id=? AND pay_status='hold'", [$ym, $id])->rowCount();
            q('UPDATE ' . T('attendance') . ' SET pay_hold=0 WHERE month=? AND emp_id=?', [$ym, $id]);
            if ($c) { audit('hold_release', "$id – $why", $ym); flash('Hold released for ' . h($id) . '. Their salary is now in the next bank file.'); }
        } elseif (($_POST['act'] ?? '') === 'mark_all') {
            $ref = trim($_POST['ref'] ?? ''); if (strlen($ref) < 4) throw new RuntimeException('Enter the bank batch / file reference number.');
            $ids = array_column($ok, 'emp');
            foreach ($ids as $id) q('UPDATE ' . T('lines') . " SET pay_status='paid', utr=COALESCE(NULLIF(utr,''), ?), paid_on=? WHERE month=? AND emp_id=? AND pay_status NOT IN ('paid','hold')", [$ref, $now, $ym, $id]);
            audit('mark_paid', count($ids) . " employees, batch $ref", $ym); flash('Marked ' . count($ids) . " salaries as paid (batch " . h($ref) . ').');
        }
        $pending = (int)val('SELECT COUNT(*) FROM ' . T('lines') . " WHERE month=? AND net>0 AND pay_status NOT IN ('paid','hold')", [$ym]);
        if ($pending === 0) { q('UPDATE ' . T('runs') . " SET status='paid', paid_by=?, paid_at=?, payment_ref=? WHERE month=?", [$u['emp_id'], date('Y-m-d H:i:s'), $_POST['ref'] ?? 'UTR file', $ym]); flash('All salaries paid – ' . month_label($ym) . ' closed. Slips are now visible to employees.' . ((int)val('SELECT COUNT(*) FROM ' . T('lines') . " WHERE month=? AND pay_status='hold'", [$ym]) ? ' Held salaries stay on hold until released.' : '')); }
    } catch (Throwable $e) { flash(h($e->getMessage()), 'danger'); }
    redirect("payment.php?month=$ym");
}

page_head('Bank Payment');
echo month_picker($ym, '<span class="ml-2">' . status_badge($run['status'] ?? null) . '</span>');
if (!$ready) { echo '<div class="alert alert-info">The bank file is generated only after payroll is <b>HR-verified, Accounts-approved and locked</b> (Process Payroll page). This prevents paying from an unapproved sheet.</div>'; page_foot(); exit; }
if (!$R['debit_account']) echo '<div class="alert alert-warning py-2">Set the university debit account number in <a href="rules.php">Rules → Bank payment file</a>.</div>';
$tot = array_sum(array_column($ok, 'amt')); $byType = []; foreach ($ok as $r) { $byType[$r['type']]['n'] = ($byType[$r['type']]['n'] ?? 0) + 1; $byType[$r['type']]['a'] = ($byType[$r['type']]['a'] ?? 0) + $r['amt']; }
$paidN = count(array_filter($ok, fn($r) => $r['status'] === 'paid'));
?>
<div class="row">
 <div class="col-md-3 mb-3"><div class="kpi" style="--c:#28a745"><i class="fas fa-rupee-sign ic"></i><div class="lbl">Total to transfer</div><div class="val">₹<?= inr($tot, 0) ?></div><div class="sub"><?= count($ok) ?> beneficiaries</div></div></div>
 <?php foreach ($byType as $t => $v) echo "<div class='col-md-2 mb-3'><div class='kpi' style='--c:#3c8dbc'><div class='lbl'>$t</div><div class='val' style='font-size:19px'>₹" . inr($v['a'], 0) . "</div><div class='sub'>{$v['n']} txns</div></div></div>"; ?>
 <div class="col-md-3 mb-3"><div class="kpi" style="--c:<?= $held ? '#dc3545' : '#6c757d' ?>"><i class="fas fa-hand-paper ic"></i><div class="lbl">Held (on hold / bank details)</div><div class="val"><?= count($held) ?></div><div class="sub">Paid: <?= $paidN ?> / <?= count($ok) ?></div></div></div>
</div>
<?php
$regNet = (float)val('SELECT SUM(net) FROM ' . T('lines') . ' WHERE month=? AND net>0', [$ym]);
$dueRows = array_filter($ok, fn($r) => $r['status'] !== 'paid'); $dueAmt = array_sum(array_column($dueRows, 'amt'));
$paidAmt = array_sum(array_map(fn($r) => $r['status'] === 'paid' ? $r['amt'] : 0, $ok)); $heldAmt = array_sum(array_map(fn($l) => (float)$l['net'], $held));
$recon = abs($regNet - ($dueAmt + $paidAmt + $heldAmt)) < 1; $RS = review_status($ym); $last = $RS['last'];
$sealOk = $last && abs((float)(json_decode($last['totals'], true)['net'] ?? -1) - $regNet) < 1;
$tick = fn($ok, $t, $d) => "<div class='rv-chk s-" . ($ok ? 'ok' : 'fail') . "'><i class='fas " . ($ok ? 'fa-check-circle' : 'fa-times-circle') . "'></i><div><b>$t</b><div class='d'>$d</div></div></div>";
?>
<link rel="stylesheet" href="assets/review.css">
<div class="card card-top mb-3"><div class="card-body d-flex flex-wrap align-items-center">
 <button type="button" class="btn btn-review btn-lg mr-2" data-toggle="modal" data-target="#payCheck" <?= $dueRows ? '' : 'disabled' ?>><i class="fas fa-shield-alt"></i> Pre-payment check &amp; bank file</button>
 <a href="advice.php?month=<?= $ym ?>" target="_blank" class="btn btn-outline-dark"><i class="fas fa-file-signature"></i> Payment advice letter to bank</a>
 <span class="small-muted ml-3"><?= $dueRows ? count($dueRows) . ' payment(s) due · ₹' . inr($dueAmt, 0) : 'Nothing due – all paid or on hold.' ?></span>
 <p class="small-muted mt-2 mb-0 w-100">Upload the file in the bank's corporate net-banking (bulk payments). Column order can be matched to your bank's format in <code>payment.php → bank_rows()</code>.</p>
</div></div>
<div class="modal fade" id="payCheck" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content" style="border-radius:16px;overflow:hidden">
 <div class="rv-head" style="padding:14px 20px"><div class="rv-head-l"><div class="rv-eyebrow"><i class="fas fa-university"></i> Pre-payment check</div><h3 style="font-size:20px">Bank file · <span class="rv-mon"><?= h(month_label($ym)) ?></span></h3><div class="rv-sub">The bank file must match the approved salary sheet to the rupee.</div></div><button type="button" class="rv-x" data-dismiss="modal">&times;</button></div>
 <div class="modal-body" style="background:#f6f4f7">
  <div class="rv-sum" style="grid-template-columns:repeat(4,1fr)">
   <div class="rv-k" style="--c:#7F1F5D"><div class="l">Approved register</div><div class="v" style="font-size:18px">₹<?= inr($regNet, 0) ?></div><div class="s"><?= count($ok) + count($held) ?> staff</div></div>
   <div class="rv-k" style="--c:#28a745"><div class="l">In this bank file</div><div class="v" style="font-size:18px">₹<?= inr($dueAmt, 0) ?></div><div class="s"><?= count($dueRows) ?> transfers</div></div>
   <div class="rv-k" style="--c:#3c8dbc"><div class="l">Already paid</div><div class="v" style="font-size:18px">₹<?= inr($paidAmt, 0) ?></div><div class="s"><?= $paidN ?> staff</div></div>
   <div class="rv-k" style="--c:#dc3545"><div class="l">Held back</div><div class="v" style="font-size:18px">₹<?= inr($heldAmt, 0) ?></div><div class="s"><?= count($held) ?> staff</div></div>
  </div>
  <div class="rv-card mt-2">
   <?= $tick($recon, 'Register = bank file + paid + held', '₹' . inr($regNet, 0) . ' = ₹' . inr($dueAmt, 0) . ' + ₹' . inr($paidAmt, 0) . ' + ₹' . inr($heldAmt, 0)) ?>
   <?= $tick(in_array($run['status'], ['locked', 'paid'], true), 'Payroll locked after HR verify &amp; Accounts approval', 'Verified ' . h($run['verified_by'] ?? '—') . ' · Approved ' . h($run['approved_by'] ?? '—') . ' · Locked ' . h($run['locked_by'] ?? '—')) ?>
   <?= $tick((bool)$sealOk, 'Register matches the reviewed &amp; confirmed sheet', $last ? 'Confirmed by ' . h($last['user_id']) . ' · net ₹' . inr(json_decode($last['totals'], true)['net'] ?? 0, 0) . ' · ' . fp_short($last['fingerprint']) : 'No review confirmation on record') ?>
   <?= $tick(count(array_unique(array_column($dueRows, 'ac'))) === count($dueRows), 'No account appears twice in the file', count($dueRows) . ' unique beneficiary accounts') ?>
   <?= $tick((bool)$R['debit_account'], 'Debit account set', $R['debit_account'] ? 'XXXX' . h(substr($R['debit_account'], -4)) : 'Set it in Rules → Bank payment file') ?>
  </div>
  <?php if ($byType): ?><div class="small mb-2"><?php foreach ($byType as $t => $v) echo "<span class='rv-pill'>$t · {$v['n']} · ₹" . inr($v['a'], 0) . '</span> '; ?> <span class="text-muted">(split includes already-paid rows)</span></div><?php endif; ?>
  <label class="rv-tick"><input type="checkbox" id="payAck"><span>I have checked the totals and the debit account. I will upload this file in the bank's net-banking myself.</span></label>
 </div>
 <div class="rv-foot"><div class="rv-note">Downloading is recorded in the audit trail.</div>
  <a href="?file=csv&ack=1&month=<?= $ym ?>" class="btn btn-outline-success btn-rv2 pay-dl disabled"><i class="fas fa-file-csv"></i> .csv</a>
  <a href="?file=xlsx&ack=1&month=<?= $ym ?>" class="btn-rv go pay-dl disabled" style="text-decoration:none"><i class="fas fa-file-excel"></i> Download bank file (.xlsx)</a></div>
</div></div></div>
<div class="row">
 <div class="col-md-6 mb-3"><form method="post" enctype="multipart/form-data" class="card card-top h-100"><?= csrf_field() ?><input type="hidden" name="act" value="utr"><input type="hidden" name="month" value="<?= $ym ?>">
  <div class="card-header">Reconcile: upload bank response (Emp ID, UTR, Status)</div><div class="card-body">
  <label class="dropzone-lite d-block"><i class="fas fa-cloud-upload-alt"></i> <span class="dz-label">Choose .xlsx / .csv</span><input type="file" name="file" class="d-none" accept=".xlsx,.csv" required></label>
  <button class="btn btn-plum mt-2">Record payment status</button></div></form></div>
 <div class="col-md-6 mb-3"><form method="post" class="card card-top h-100" data-confirm="Confirm the bank has processed this batch successfully?"><?= csrf_field() ?><input type="hidden" name="act" value="mark_all"><input type="hidden" name="month" value="<?= $ym ?>">
  <div class="card-header">Or mark whole batch paid</div><div class="card-body"><input name="ref" class="form-control mb-2" placeholder="Bank batch / file reference no." required>
  <button class="btn btn-success"><i class="fas fa-check-double"></i> Mark <?= count($ok) - $paidN ?> as paid</button></div></form></div>
</div>
<?php if ($held): ?>
<div class="card card-top mb-3 rv-held"><div class="card-header"><i class="fas fa-hand-paper text-warning"></i> Held back from the bank file (<?= count($held) ?>) · ₹<?= inr($heldAmt, 0) ?></div><div class="card-body p-0">
<table class="table table-sm mb-0"><thead><tr><th>Emp ID</th><th>Name</th><th>Why held</th><th>A/c</th><th>IFSC</th><th class="money">Net</th><th>Action</th></tr></thead><tbody>
<?php foreach ($held as $l) { $isHold = $l['pay_status'] === 'hold';
    echo '<tr><td>' . h($l['emp_id']) . '</td><td>' . h($l['name']) . "</td><td><span class='badge badge-" . ($isHold ? 'warning' : 'danger') . "'>" . h($l['why']) . '</span></td><td>' . ($l['bank_ac'] ? 'XXXX' . h(substr($l['bank_ac'], -4)) : '<span class="text-danger">missing</span>') . '</td><td>' . ($l['ifsc'] ? h($l['ifsc']) : '<span class="text-danger">missing</span>') . "</td><td class='money'>" . inr($l['net']) . '</td><td>' .
    ($isHold ? "<form method='post' class='form-inline flex-nowrap'>" . csrf_field() . "<input type='hidden' name='act' value='release'><input type='hidden' name='month' value='$ym'><input type='hidden' name='emp_id' value='" . h($l['emp_id']) . "'><input name='reason' class='form-control form-control-sm' style='width:170px' placeholder='Reason for release' required><button class='btn btn-sm btn-success ml-1'><i class='fas fa-unlock'></i> Release</button></form>" : "<a href='employees.php' class='btn btn-sm btn-outline-danger'>Update bank details</a>") . '</td></tr>'; } ?>
</tbody></table></div></div>
<?php endif; ?>
<div class="card card-top"><div class="card-body"><table class="table table-sm pr-dt" style="width:100%"><thead><tr><th>Emp ID</th><th>Name</th><th>A/c</th><th>IFSC</th><th>Type</th><th class="money">Amount</th><th>Status</th><th>UTR</th></tr></thead><tbody>
<?php foreach ($ok as $r) echo '<tr><td>' . h($r['emp']) . '</td><td>' . h($r['name']) . '</td><td>XXXX' . h(substr($r['ac'], -4)) . '</td><td>' . h($r['ifsc']) . "</td><td>{$r['type']}</td><td class='money'>" . inr($r['amt']) . "</td><td><span class='badge badge-" . ($r['status'] === 'paid' ? 'success' : ($r['status'] === 'failed' ? 'danger' : 'secondary')) . "'>" . h($r['status']) . '</span></td><td>' . h($r['utr']) . '</td></tr>';
?>
</tbody></table></div></div>
<?php page_foot("$('#payAck').on('change',function(){ $('.pay-dl').toggleClass('disabled', !this.checked); }); $('.pay-dl').on('click',function(){ if($(this).hasClass('disabled')) return false; setTimeout(function(){ $('#payCheck').modal('hide'); }, 400); });");
