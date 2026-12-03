<?php
/* Step 3-4: upload Employee Master (+ salary structure) and Monthly Attendance from Excel. Preview → confirm → import. */
require __DIR__ . '/inc/bootstrap.php';
require_perm('upload');
$ym = current_month(); $_SESSION['pr_month'] = $ym;

if (isset($_GET['template'])) {
    $t = $_GET['template'] === 'master' ? 'master' : 'attendance';
    xlsx_download($t === 'master' ? 'ADYPU_Employee_Master_Salary_Structure.xlsx' : "ADYPU_Attendance_$ym.xlsx", template_sheets($t, $ym));
}
if (isset($_GET['sync']) && $CFG['erp_employee_sync_sql']) {
    try { $n = import_master(array_map(fn($r) => array_change_key_case($r) + ['emp_id' => ''], rows($CFG['erp_employee_sync_sql'])));
          audit('erp_sync', "$n employees synced from ERP tables"); flash("$n employees synced from ERP employee tables. Salary structure still comes from the master Excel."); }
    catch (Throwable $e) { flash('ERP sync failed: ' . h($e->getMessage()), 'danger'); }
    redirect('upload.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['do'] ?? '') === 'confirm' && !empty($_SESSION['pr_pending'])) {
        $p = $_SESSION['pr_pending']; unset($_SESSION['pr_pending']);
        $run = row('SELECT status FROM ' . T('runs') . ' WHERE month=?', [$p['month']]);
        if ($p['type'] !== 'master' && $run && in_array($run['status'], ['locked', 'paid'])) { flash('Payroll for this month is locked – attendance cannot be changed.', 'danger'); redirect('upload.php'); }
        if ($p['type'] === 'salary_sheet') { import_master($p['rows']); $n = import_attendance($p['att'], $p['month']); }
        else $n = $p['type'] === 'master' ? import_master($p['rows']) : import_attendance($p['rows'], $p['month']);
        audit('upload_' . $p['type'], "$n rows from {$p['file']}", $p['type'] === 'attendance' ? $p['month'] : null);
        flash("<b>$n rows imported</b> from " . h($p['file']) . ($p['type'] !== 'master' ? '. Next: <a href="process.php?month=' . h($p['month']) . '">Process payroll →</a>' : '.'));
        redirect('upload.php');
    }
    if (($_POST['do'] ?? '') === 'cancel') { unset($_SESSION['pr_pending']); redirect('upload.php'); }
    $type = in_array($_POST['type'], ['master', 'attendance', 'salary_sheet']) ? $_POST['type'] : 'attendance';
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) { flash('Please choose an .xlsx or .csv file.', 'danger'); redirect('upload.php'); }
    if (!in_array(strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)), ['xlsx', 'xlsm', 'csv'])) { flash('Only .xlsx, .xlsm or .csv files are accepted.', 'danger'); redirect('upload.php'); }
    try {
        if ($type === 'salary_sheet') {                   // macros in .xlsm are never executed – only cell values are read
            [$m, $a, $iss, $used] = read_adypu_salary_sheet($f['tmp_name'], $f['name']);
            archive_upload($f['tmp_name'], $f['name'], 'salary_sheet', $ym, count($m));
            $_SESSION['pr_pending'] = ['type' => 'salary_sheet', 'month' => $ym, 'rows' => $m, 'att' => $a, 'issues' => $iss, 'file' => $f['name'] . ' → ' . implode(', ', $used), 'total' => count($m)];
            redirect('upload.php');
        }
        $raw = xlsx_read($f['tmp_name'], null, $f['name']);
        [$mapped, $err] = map_rows($raw, $type === 'master' ? master_columns() : attendance_columns());
        if ($err) throw new RuntimeException(implode(' ', $err));
        [$clean, $issues] = check_rows($mapped, $type);
        archive_upload($f['tmp_name'], $f['name'], $type, $type === 'attendance' ? $ym : null, count($clean));
        $_SESSION['pr_pending'] = ['type' => $type, 'month' => $ym, 'rows' => $clean, 'issues' => $issues, 'file' => $f['name'], 'total' => count($mapped)];
    } catch (Throwable $e) { flash('Could not read file: ' . h($e->getMessage()), 'danger'); }
    redirect('upload.php');
}

page_head('Upload Excel');
$p = $_SESSION['pr_pending'] ?? null;
if ($p): $red = count(array_filter($p['issues'], fn($i) => $i[2] === 'danger')); ?>
<div class="card card-top mb-4"><div class="card-header"><i class="fas fa-search"></i> Preview: <?= h($p['file']) ?> — <?= ['master' => 'Employee master & salary structure', 'attendance' => 'Attendance for ' . h(month_label($p['month'])), 'salary_sheet' => 'ADYPU salary sheet → employees + gross + attendance for ' . h(month_label($p['month']))][$p['type']] ?></div>
 <div class="card-body">
  <p><b><?= count($p['rows']) ?></b> of <?= $p['total'] ?> rows ready to import · <span class="text-danger"><?= $red ?> errors</span> · <span class="text-warning"><?= count($p['issues']) - $red ?> warnings</span></p>
  <?php if ($p['issues']): ?><table class="table table-sm pr-dt"><thead><tr><th>Excel row</th><th>Emp ID</th><th>Issue</th></tr></thead><tbody>
   <?php foreach ($p['issues'] as [$ln, $id, $t, $m]) echo "<tr><td>$ln</td><td>" . h($id) . "</td><td><span class='flag flag-$t'>" . h($m) . '</span></td></tr>'; ?></tbody></table><?php endif; ?>
  <?php $show = $p['rows'];
   if ($p['type'] === 'salary_sheet') { $am = []; foreach ($p['att'] as $a) $am[$a['emp_id']] = $a;
     $show = array_map(fn($r) => ['emp_id' => $r['emp_id'], 'M/F' => $r['gender'] ?? '', 'name' => $r['name'] ?? '', 'school' => $r['school'] ?? '', 'category' => $r['staff_category'] ?? '', 'doj' => $r['doj'] ?? '',
       'gross' => $r['gross_monthly'] ?? '', 'total_days' => $am[$r['emp_id']]['days_in_month'] ?? '', 'present_days' => $am[$r['emp_id']]['payable_days'] ?? '', 'arrears' => $am[$r['emp_id']]['arrears'] ?? '',
       'TDS' => $am[$r['emp_id']]['tds_override'] ?? '', 'adv+ACCS+other' => num($am[$r['emp_id']]['salary_adv'] ?? 0) + num($am[$r['emp_id']]['short_ded'] ?? 0) + num($am[$r['emp_id']]['accs'] ?? 0) + num($am[$r['emp_id']]['other_deductions'] ?? 0),
       'IFSC' => $r['ifsc'] ?? '', 'A/c' => isset($r['bank_ac']) && $r['bank_ac'] !== '' ? 'XXXX' . substr($r['bank_ac'], -4) : ''], $show); }
   foreach ($show as &$r) if (!empty($r['doj'])) $r['doj'] = ($d = excel_date($r['doj'])) ? date('d/m/Y', strtotime($d)) : $r['doj']; unset($r); ?>
  <div class="table-responsive"><table class="table table-sm table-bordered mt-2" style="font-size:12px"><thead><tr><?php foreach (array_keys($show[0] ?? []) as $k) echo '<th>' . h($k) . '</th>'; ?></tr></thead><tbody>
   <?php foreach (array_slice($show, 0, 10) as $r) { echo '<tr>'; foreach ($r as $v) echo '<td>' . h($v) . '</td>'; echo '</tr>'; } ?></tbody></table></div>
  <?php if (count($p['rows']) > 10) echo '<p class="small-muted">showing first 10 of ' . count($p['rows']) . ' rows…</p>'; ?>
  <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="do" value="confirm"><button class="btn btn-success" <?= $p['rows'] ? '' : 'disabled' ?>><i class="fas fa-check"></i> Import <?= count($p['rows']) ?> rows</button></form>
  <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="do" value="cancel"><button class="btn btn-outline-secondary">Cancel</button></form>
 </div></div>
<?php endif; ?>

<div class="card card-top mb-3" style="border-top-color:#F89621"><div class="card-body">
 <form method="post" enctype="multipart/form-data" class="row align-items-center"><?= csrf_field() ?><input type="hidden" name="type" value="salary_sheet">
  <div class="col-lg-4"><h6 class="mb-1"><i class="fas fa-bolt text-warning"></i> <b>Fastest: upload your existing ADYPU salary sheet</b></h6>
   <div class="small-muted">The same monthly file Accounts already prepares (Teaching / Non-Teaching sheets, .xlsm or .xlsx). Emp Code, name, DOJ, IFSC, A/c, designation, school, total &amp; present days, gross, arrears, TDS, advance, ACCS and other deductions are read in one go. Macros are never run.</div></div>
  <div class="col-lg-3"><label class="small font-weight-bold mb-0">For month</label><select name="month" class="form-control form-control-sm"><?= month_options($ym) ?></select></div>
  <div class="col-lg-3"><label class="dropzone-lite d-block py-2 mb-0"><i class="fas fa-file-excel" style="color:#1d6f42"></i> <span class="dz-label">Choose salary sheet</span><input type="file" name="file" accept=".xlsm,.xlsx" class="d-none" required></label></div>
  <div class="col-lg-2"><button class="btn btn-mustard btn-block"><i class="fas fa-upload"></i> Read sheet</button></div>
 </form></div></div>
<div class="row">
 <?php foreach ([['master', 'fa-id-card', 'Employee Master + Salary Structure', 'Upload once, and again only when someone joins, leaves, or gets a revision. The template is pre-filled with current data.'],
                 ['attendance', 'fa-calendar-check', 'Monthly Attendance & Leaves', 'Every month: present days, approved leaves, LOP, arrears, recoveries, optional TDS. Pre-filled with all active staff.']] as [$t, $ic, $ttl, $hint]): ?>
 <div class="col-lg-6 mb-3"><div class="card card-top h-100"><div class="card-header"><i class="fas <?= $ic ?>"></i> <?= $ttl ?></div><div class="card-body">
   <p class="text-muted"><?= $hint ?></p>
   <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="type" value="<?= $t ?>">
    <?php if ($t === 'attendance') echo "<div class='form-group'><label class='font-weight-bold'>For month</label><select name='month' class='form-control'>" . month_options($ym) . '</select></div>'; ?>
    <label class="dropzone-lite d-block"><i class="fas fa-cloud-upload-alt fa-2x" style="color:#7F1F5D"></i><div class="dz-label mt-2">Drop .xlsx / .csv here or click to choose</div>
     <input type="file" name="file" accept=".xlsx,.xlsm,.csv" class="d-none" required></label>
    <div class="mt-3 d-flex justify-content-between">
     <a class="btn btn-outline-success btn-sm" href="?template=<?= $t ?>&month=<?= $ym ?>"><i class="fas fa-download"></i> Download template</a>
     <button class="btn btn-plum"><i class="fas fa-upload"></i> Upload &amp; preview</button></div>
   </form>
   <?php if ($t === 'master' && $CFG['erp_employee_sync_sql']): ?><hr><a href="?sync=1" class="btn btn-sm btn-outline-primary"><i class="fas fa-sync"></i> Sync employee details from ERP tables</a><?php endif; ?>
 </div></div></div>
 <?php endforeach; ?>
</div>
<?php page_foot();
