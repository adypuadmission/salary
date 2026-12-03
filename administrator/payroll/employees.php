<?php
/* Employee master + monthly salary structure: list, and quick single-employee correction. */
require __DIR__ . '/inc/bootstrap.php';
require_perm('view_all');
$cols = master_columns();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && can('upload')) {
    csrf_check(); $r = ['emp_id' => strtoupper(trim($_POST['emp_id']))];
    foreach ($cols as $f => $_) if ($f !== 'emp_id' && isset($_POST[$f])) $r[$f] = $_POST[$f];
    [$clean, $iss] = check_rows([$r], 'master');
    if ($clean) { import_master($clean); audit('employee_edit', $r['emp_id'] . ' updated manually'); flash('Saved ' . h($r['emp_id']) . ($iss ? ' – check: ' . h(implode('; ', array_column($iss, 3))) : ''), $iss ? 'warning' : 'success'); }
    else flash(h(implode('; ', array_column($iss, 3))), 'danger');
    redirect('employees.php');
}

page_head('Employees & Salary Structure');
if (isset($_GET['edit']) && can('upload')) {
    $id = $_GET['edit'];
    $e = row('SELECT e.*, s.gross_monthly, s.basic, s.special, s.hra, s.hostel, s.cea, s.lta, s.mobile AS mobile_r, s.other_allow, s.pf_fixed, s.tds_fixed, s.old_regime_deductions FROM ' . T('employees') . ' e LEFT JOIN ' . T('structure') . ' s ON s.emp_id=e.emp_id WHERE e.emp_id=?', [$id]) ?? ['emp_id' => ''];
    echo '<form method="post" class="card card-top mb-4"><div class="card-header">' . ($e['emp_id'] ? 'Edit ' . h($e['emp_id']) : 'Add employee') . '</div><div class="card-body"><div class="form-row">' . csrf_field();
    foreach ($cols as $f => $a) { $v = $e[$f] ?? ''; if ($f === 'doj' && $v) $v = date('d/m/Y', strtotime($v)); if (in_array($f, ['pf_applicable', 'pt_applicable'])) $v = ($e[$f] ?? 1) ? 'Y' : 'N';
        echo "<div class='form-group col-md-3 col-6'><label class='small mb-0'>" . h($a[0]) . "</label><input name='$f' class='form-control form-control-sm' value='" . h($v) . "'" . ($f === 'emp_id' && $e['emp_id'] ? ' readonly' : '') . '></div>'; }
    echo '</div><button class="btn btn-plum"><i class="fas fa-save"></i> Save</button> <a href="employees.php" class="btn btn-link">Cancel</a></div></form>';
}
$list = rows('SELECT e.*, s.gross_monthly, s.basic, s.special, s.hra, s.hostel, s.cea, s.lta, s.mobile, s.other_allow, s.pf_fixed, s.tds_fixed FROM ' . T('employees') . ' e LEFT JOIN ' . T('structure') . ' s ON s.emp_id=e.emp_id ORDER BY e.status, e.school, e.emp_id');
?>
<div class="mb-2"><?php if (can('upload')): ?><a href="?edit=" class="btn btn-sm btn-plum"><i class="fas fa-user-plus"></i> Add employee</a> <a href="upload.php" class="btn btn-sm btn-outline-secondary"><i class="fas fa-file-upload"></i> Bulk upload / update</a><?php endif; ?></div>
<div class="card card-top"><div class="card-body">
<table class="table table-sm table-striped pr-dt" style="width:100%"><thead><tr><th>Emp ID</th><th>Name</th><th>School</th><th>Designation</th><th>DOJ</th><th>Status</th><th>Category</th><th class="money">Monthly Gross</th><th>Regime</th><th>Bank / IFSC</th><th>PAN</th><th></th></tr></thead><tbody>
<?php $RR = rules(); foreach ($list as $e): $g = monthly_gross($e, $RR); ?>
<tr><td><?= h($e['emp_id']) ?></td><td><?= h($e['name']) ?></td><td><?= h($e['school']) ?></td><td><?= h($e['designation']) ?></td><td><?= $e['doj'] ? date('d/m/Y', strtotime($e['doj'])) : '' ?></td>
 <td><span class="badge badge-<?= $e['status'] === 'Active' ? 'success' : 'secondary' ?>"><?= h($e['status']) ?></span></td>
 <td class="small"><?= h($e['staff_category']) ?></td><td class="money font-weight-bold"><?= inr($g, 0) ?></td><td><?= h(strtoupper($e['tax_regime'])) ?></td>
 <td class="small"><?= $e['bank_ac'] ? h('XXXX' . substr($e['bank_ac'], -4)) . ' / ' . h($e['ifsc']) : '<span class="flag flag-danger">missing</span>' ?></td>
 <td class="small"><?= $e['pan'] ? h(substr($e['pan'], 0, 2) . 'XXXXX' . substr($e['pan'], -3)) : '<span class="flag flag-warning">missing</span>' ?></td>
 <td><?php if (can('upload')): ?><a href="?edit=<?= urlencode($e['emp_id']) ?>" class="btn btn-xs btn-sm py-0 btn-outline-primary"><i class="fas fa-edit"></i></a><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php page_foot();
