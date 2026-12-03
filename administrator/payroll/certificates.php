<?php
/* HR / Accounts: issue salary certificates (ref no. + online verification). */
require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/cert_view.php';
require_perm('certificates'); $u = me();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try { $id = issue_certificate(strtoupper(trim($_POST['emp_id'])), $_POST['month'] ?: null, trim($_POST['purpose']), trim($_POST['to']), $u['emp_id'], !empty($_POST['ytd'])); redirect("certificate.php?id=$id"); }
    catch (Throwable $e) { flash(h($e->getMessage()), 'danger'); redirect('certificates.php'); }
}
page_head('Salary Certificates');
$months = array_column(rows('SELECT month FROM ' . T('runs') . " WHERE status IN ('locked','paid') ORDER BY month DESC"), 'month');
?>
<div class="row"><div class="col-lg-4 mb-3"><form method="post" class="card card-top"><?= csrf_field() ?><div class="card-header">Issue a certificate</div><div class="card-body">
 <div class="form-group"><label>Employee ID</label><input name="emp_id" class="form-control" list="emps" required><datalist id="emps"><?php foreach (rows('SELECT emp_id, name FROM ' . T('employees') . " WHERE status='Active'") as $e) echo '<option value="' . h($e['emp_id']) . '">' . h($e['name']) . '</option>'; ?></datalist></div>
 <div class="form-group"><label>Salary month</label><select name="month" class="form-control"><option value="">Latest finalized month</option><?php foreach ($months as $m) echo "<option value='$m'>" . month_label($m) . '</option>'; ?></select></div>
 <div class="form-group"><label>Purpose</label><input name="purpose" class="form-control" placeholder="e.g. Home loan / Visa / Credit card"></div>
 <div class="form-group"><label>Addressed to (optional)</label><textarea name="to" rows="2" class="form-control" placeholder="The Manager, XYZ Bank, Pune"></textarea></div>
 <div class="custom-control custom-checkbox mb-3"><input type="checkbox" class="custom-control-input" id="ytd" name="ytd" value="1"><label class="custom-control-label" for="ytd">Include salary paid so far this financial year</label></div>
 <button class="btn btn-plum btn-block"><i class="fas fa-certificate"></i> Generate certificate</button></div></form></div>
<div class="col-lg-8"><div class="card card-top"><div class="card-header">Issued certificates</div><div class="card-body"><table class="table table-sm pr-dt"><thead><tr><th>Ref no.</th><th>Emp</th><th>Month</th><th>Purpose</th><th>Issued</th><th>By</th><th></th></tr></thead><tbody>
<?php foreach (rows('SELECT c.*, e.name FROM ' . T('certificates') . ' c LEFT JOIN ' . T('employees') . ' e ON e.emp_id=c.emp_id ORDER BY c.id DESC') as $c) echo '<tr><td>' . h($c['ref_no']) . '</td><td>' . h($c['emp_id'] . ' – ' . $c['name']) . '</td><td>' . h(month_label($c['month'])) . '</td><td>' . h($c['purpose']) . '</td><td>' . h(date('d/m/Y', strtotime($c['issued_at']))) . '</td><td>' . h($c['issued_by']) . "</td><td><a target='_blank' href='certificate.php?id={$c['id']}' class='btn btn-sm py-0 btn-outline-secondary'><i class='fas fa-eye'></i></a></td></tr>"; ?>
</tbody></table></div></div></div></div>
<?php page_foot();
