<?php
/* Public verification of a salary certificate by its code (shows minimum details only). */
require __DIR__ . '/inc/bootstrap.php';
$code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $_GET['code'] ?? ''));
$c = $code ? row('SELECT c.*, e.name, e.designation, e.school FROM ' . T('certificates') . ' c JOIN ' . T('employees') . ' e ON e.emp_id=c.emp_id WHERE c.verify_code=?', [$code]) : null;
page_head('Verify certificate', false); ?>
<div class="login-box-pr" style="max-width:520px"><div class="card card-top"><div class="card-body">
 <div class="text-center mb-3"><img src="<?= h($CFG['org']['logo']) ?>" style="max-width:240px"></div>
 <form class="input-group mb-3"><input name="code" class="form-control" placeholder="Verification code" value="<?= h($code) ?>"><div class="input-group-append"><button class="btn btn-plum">Verify</button></div></form>
 <?php if ($code && $c): $s = json_decode($c['snapshot'], true); ?>
  <div class="alert alert-success"><i class="fas fa-check-circle"></i> <b>Genuine certificate</b> issued by <?= h($CFG['org']['name']) ?>.</div>
  <table class="table table-sm"><tr><th>Ref. No.</th><td><?= h($c['ref_no']) ?></td></tr><tr><th>Issued on</th><td><?= h(date('d/m/Y', strtotime($c['issued_at']))) ?></td></tr>
  <tr><th>Employee</th><td><?= h($c['name']) ?> (<?= h($c['emp_id']) ?>)</td></tr><tr><th>Designation</th><td><?= h($c['designation']) ?>, <?= h($c['school']) ?></td></tr>
  <tr><th>Salary month</th><td><?= h(month_label($c['month'])) ?></td></tr><tr><th>Net monthly salary</th><td>₹<?= inr($s['calc']['net']) ?></td></tr></table>
 <?php elseif ($code): ?><div class="alert alert-danger"><i class="fas fa-times-circle"></i> No certificate found with this code.</div><?php endif; ?>
</div></div></div>
<?php page_foot();
