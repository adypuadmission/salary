<?php
/* Download / Upload Centre – every file the payroll uses or produces, in one place (Admin & HR Main). */
require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/sheet_export.php';
require_perm('data_centre');
$u = me(); $ym = current_month(); $_SESSION['pr_month'] = $ym;
$TABLES = ['employees', 'structure', 'attendance', 'runs', 'lines', 'rules', 'users', 'certificates', 'files', 'audit'];
$tag = date('M_Y', strtotime($ym . '-01'));

/* ------------------------------------------------------------ downloads */
$dl = $_GET['dl'] ?? '';
if ($dl !== '') {
    audit('download_' . $dl, $_GET['id'] ?? '', in_array($dl, ['paystatus', 'slips_json']) ? $ym : null);
    switch ($dl) {
        case 'file':                                                   // re-download an uploaded original
            $f = row('SELECT * FROM ' . T('files') . ' WHERE id=?', [(int)($_GET['id'] ?? 0)]);
            $path = $f ? realpath(__DIR__ . '/' . $f['stored']) : false;
            if (!$path || !str_starts_with($path, realpath(__DIR__ . '/data/uploads'))) { http_response_code(404); exit('File not found.'); }
            header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="' . basename($f['orig_name']) . '"');
            header('Content-Length: ' . filesize($path)); readfile($path); exit;
        case 'paystatus':
            $rows = array_map(fn($r) => [$r['emp_id'], $r['name'], $r['school'], (float)$r['net'], $r['ifsc'], $r['bank_ac'] ? 'XXXX' . substr($r['bank_ac'], -4) : '', $r['pay_status'], (string)$r['utr'], (string)$r['paid_on']],
                rows('SELECT l.*, e.name, e.ifsc, e.bank_ac FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id WHERE l.month=? ORDER BY l.school, l.emp_id', [$ym]));
            xlsx_download("Payment_Status_$tag.xlsx", ['Payment status' => ['header' => ['Emp ID', 'Name', 'School', 'Net', 'IFSC', 'A/c', 'Status', 'UTR', 'Paid on'], 'rows' => $rows, 'money' => [3], 'totals' => true, 'title' => 'Salary payment status – ' . month_label($ym)]]);
        case 'certs':
            $rows = array_map(fn($r) => [$r['ref_no'], $r['emp_id'], (string)$r['name'], month_label($r['month']), (string)$r['purpose'], (string)$r['addressed_to'], $r['issued_by'], $r['issued_at'], $r['verify_code']],
                rows('SELECT c.*, e.name FROM ' . T('certificates') . ' c LEFT JOIN ' . T('employees') . ' e ON e.emp_id=c.emp_id ORDER BY c.id'));
            xlsx_download('Salary_Certificates_Register.xlsx', ['Certificates' => ['header' => ['Ref No', 'Emp ID', 'Name', 'Salary month', 'Purpose', 'Addressed to', 'Issued by', 'Issued at', 'Verification code'], 'rows' => $rows]]);
        case 'audit':
            $rows = array_map(fn($r) => [$r['ts'], $r['user_id'], $r['action'], (string)$r['month'], (string)$r['details'], $r['ip']], rows('SELECT * FROM ' . T('audit') . ' ORDER BY id DESC'));
            xlsx_download('Payroll_Audit_Log_' . date('Ymd') . '.xlsx', ['Audit log' => ['header' => ['Time', 'User', 'Action', 'Month', 'Details', 'IP'], 'rows' => $rows]]);
        case 'rules':
            header('Content-Type: application/json'); header('Content-Disposition: attachment; filename="payroll_rules_' . date('Ymd') . '.json"');
            echo json_encode(['app' => 'adypu-payroll-rules', 'exported' => date('c'), 'rules' => rules()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE); exit;
        case 'backup':
            $out = ['app' => 'adypu-payroll', 'version' => 3, 'exported' => date('c'), 'by' => $u['emp_id'], 'tables' => []];
            foreach ($TABLES as $t) $out['tables'][$t] = $t === 'users' ? array_map(fn($r) => array_merge($r, ['password_hash' => $r['password_hash']]), rows('SELECT * FROM ' . T($t))) : rows('SELECT * FROM ' . T($t));
            header('Content-Type: application/json'); header('Content-Disposition: attachment; filename="payroll_backup_' . date('Ymd_His') . '.json"');
            echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
        case 'backup_xlsx':
            $sheets = [];
            foreach (array_diff($TABLES, ['users']) as $t) { $r = rows('SELECT * FROM ' . T($t)); if ($t === 'lines') $r = array_map(fn($x) => array_diff_key($x, ['data' => 1]), $r);
                $sheets[$t] = ['header' => $r ? array_keys($r[0]) : ['(empty)'], 'rows' => array_map('array_values', $r)]; }
            xlsx_download('Payroll_All_Data_' . date('Ymd') . '.xlsx', $sheets);
        case 'slips_json':                                             // data for the browser-side PDF/ZIP builder
            require_perm('payslips'); header('Content-Type: application/json');
            $school = $_GET['school'] ?? '';
            $ids = array_column(rows('SELECT emp_id FROM ' . T('lines') . ' WHERE month=? AND net<>0' . ($school !== '' ? ' AND school=?' : '') . ' ORDER BY school, emp_id', $school !== '' ? [$ym, $school] : [$ym]), 'emp_id');
            $run = row('SELECT status FROM ' . T('runs') . ' WHERE month=?', [$ym]); $mask = fn($s, $k = 4) => $s ? str_repeat('X', max(0, strlen($s) - $k)) . substr($s, -$k) : '';
            $out = ['logo' => 'data:image/png;base64,' . base64_encode((string)@file_get_contents(__DIR__ . '/' . $CFG['org']['logo'])), 'month' => month_label($ym), 'tag' => $tag,
                    'draft' => !in_array($run['status'] ?? '', ['locked', 'paid']), 'slips' => []];
            foreach ($ids as $id) { $d = slip_data($ym, $id); if (!$d) continue; $e = $d['emp']; $c = $d['calc'];
                $out['slips'][] = ['emp_id' => $e['emp_id'], 'name' => $e['name'], 'doj' => $e['doj'] ? date('d/m/Y', strtotime($e['doj'])) : '', 'school' => $e['school'], 'designation' => $e['designation'],
                    'pan' => $mask($e['pan']), 'pf_no' => $e['pf_no'], 'uan' => $e['uan'], 'bank' => $mask($e['bank_ac']), 'days' => $c['days'], 'paid' => $c['payable_days'], 'lop' => $c['lop_days'],
                    'earn' => array_values(array_filter(array_map(fn($k, $l) => [$l, (float)($c['earnings'][$k] ?? 0)], array_keys(EARNINGS + ['arrears' => 'Arrears', 'other_earnings' => 'Other Earnings']), EARNINGS + ['arrears' => 'Arrears', 'other_earnings' => 'Other Earnings']), fn($x) => $x[1] != 0 || in_array($x[0], ['Basic', 'Special Allowance', 'HRA', 'Arrears']))),
                    'ded' => array_values(array_filter(array_map(fn($k, $l) => [$l, (float)($c['deductions'][$k] ?? 0)], array_keys(DEDUCTIONS), DEDUCTIONS), fn($x) => $x[1] != 0 || in_array($x[0], ['Income Tax', 'Professional Tax', 'Provident Fund', 'ACCS membership fees deduction']))),
                    'gross' => $c['gross'], 'total_ded' => $c['total_ded'], 'net' => $c['net'], 'words' => amount_words($c['net'])]; }
            echo json_encode($out); exit;
    }
    redirect('datacentre.php');
}

/* ------------------------------------------------------------ uploads handled here: rules JSON, restore backup */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $f = $_FILES['file'] ?? null;
    try {
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Choose a file.');
        $j = json_decode((string)file_get_contents($f['tmp_name']), true);
        if (($_POST['act'] ?? '') === 'rules') {
            if (($j['app'] ?? '') !== 'adypu-payroll-rules' || !is_array($j['rules'] ?? null)) throw new RuntimeException('Not a payroll rules file.');
            $known = default_rules(); $n = 0; foreach ($j['rules'] as $k => $v) if (array_key_exists($k, $known)) { save_rule($k, $v); $n++; }
            archive_upload($f['tmp_name'], $f['name'], 'rules', null, $n); audit('rules_import', "$n rules from {$f['name']}"); flash("$n rules imported. Re-calculate any open month to apply them.");
        } elseif (($_POST['act'] ?? '') === 'restore') {
            if ($u['role'] !== 'admin') throw new RuntimeException('Only the admin can restore a backup.');
            if (trim($_POST['confirm'] ?? '') !== 'RESTORE') throw new RuntimeException('Type RESTORE to confirm.');
            if (($j['app'] ?? '') !== 'adypu-payroll' || !is_array($j['tables'] ?? null)) throw new RuntimeException('Not a payroll backup file.');
            // safety copy of the current data first
            $bdir = __DIR__ . '/data/backups'; if (!is_dir($bdir)) mkdir($bdir, 0775, true);
            $cur = ['app' => 'adypu-payroll', 'version' => 3, 'exported' => date('c'), 'by' => 'auto-before-restore', 'tables' => []];
            foreach ($TABLES as $t) $cur['tables'][$t] = rows('SELECT * FROM ' . T($t));
            file_put_contents("$bdir/auto_before_restore_" . date('Ymd_His') . '.json', json_encode($cur));
            archive_upload($f['tmp_name'], $f['name'], 'backup_restore', null);
            db()->beginTransaction(); $cnt = 0;
            foreach ($TABLES as $t) {
                if (!isset($j['tables'][$t]) || $t === 'files') continue;
                $cols = array_keys(rows('SELECT * FROM ' . T($t) . ' LIMIT 1')[0] ?? []) ?: null;
                q('DELETE FROM ' . T($t));
                foreach ($j['tables'][$t] as $r) {
                    $r = array_filter($r, fn($k) => preg_match('/^[a-z_0-9]+$/', (string)$k) && ($cols === null || in_array($k, $cols, true)), ARRAY_FILTER_USE_KEY);
                    if (!$r) continue; q('INSERT INTO ' . T($t) . ' (' . implode(',', array_keys($r)) . ') VALUES (' . rtrim(str_repeat('?,', count($r)), ',') . ')', array_values($r)); $cnt++;
                }
            }
            db()->commit(); audit('restore', "$cnt rows from {$f['name']} (previous data saved in data/backups)"); flash("Backup restored ($cnt rows). The previous data was saved automatically in data/backups.");
        }
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); flash(h($e->getMessage()), 'danger'); }
    redirect('datacentre.php');
}

/* ------------------------------------------------------------ page */
$run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]); $st = $run['status'] ?? null;
$locked = in_array($st, ['locked', 'paid']); $hasRun = (bool)$run;
$schools = array_column(rows('SELECT DISTINCT school FROM ' . T('lines') . ' WHERE month=? ORDER BY school', [$ym]), 'school');
page_head('Download / Upload Centre');
echo month_picker($ym, '<span class="ml-2">' . status_badge($st) . '</span>');
$item = function (string $href, string $ico, string $col, string $title, string $sub, bool $ok = true, string $why = '', bool $blank = false) {
    return "<div class='col-md-6 col-xl-4 mb-2'><" . ($ok ? "a href='" . h($href) . "'" . ($blank ? " target='_blank'" : '') : 'div') . " class='dc-item" . ($ok ? '' : ' off') . "'><i class='fas $ico' style='color:$col'></i><div><b>" . h($title) . '</b><span>' . h($ok ? $sub : $why) . '</span></div>' . ($ok ? "<i class='fas fa-download dc-go'></i></a>" : '</div>') . '</div>';
};
$notRun = 'Calculate ' . month_label($ym) . ' first'; $notLocked = 'Available after the month is locked';
?>
<ul class="nav nav-pills mb-3"><li class="nav-item"><a class="nav-link active" data-toggle="pill" href="#dcDown"><i class="fas fa-download"></i> Downloads</a></li>
 <li class="nav-item"><a class="nav-link" data-toggle="pill" href="#dcUp"><i class="fas fa-upload"></i> Uploads</a></li>
 <li class="nav-item"><a class="nav-link" data-toggle="pill" href="#dcHist"><i class="fas fa-history"></i> Uploaded files (<?= (int)val('SELECT COUNT(*) FROM ' . T('files')) ?>)</a></li>
 <li class="nav-item"><a class="nav-link" data-toggle="pill" href="#dcBak"><i class="fas fa-database"></i> Backup &amp; restore</a></li></ul>
<div class="tab-content">
<div class="tab-pane fade show active" id="dcDown">
 <h6 class="dc-h">Templates to fill</h6><div class="row">
  <?= $item("upload.php?template=master", 'fa-id-card', '#7F1F5D', 'Employee master + gross (pre-filled)', 'All employees with current data – edit & upload back') ?>
  <?= $item("upload.php?template=attendance&month=$ym", 'fa-calendar-check', '#3c8dbc', 'Attendance template – ' . month_label($ym), 'All active staff pre-filled; change LOP / leave / deductions') ?>
  <?= $item("attendance_erp.php?month=$ym&dl=final", 'fa-fingerprint', '#00b39b', 'Final attendance & leave sheet', 'P / H / A / W / O per day, leave, LOP, payable days', (bool)val('SELECT 1 FROM ' . T('att_meta') . ' WHERE month=?', [$ym]), 'Fetch ERP attendance first') ?>
 </div>
 <h6 class="dc-h">Salary sheets – <?= h(month_label($ym)) ?></h6><div class="row">
  <?= $item("reports.php?type=salary_sheet&month=$ym", 'fa-table', '#1d6f42', 'ADYPU Salary Sheet (with formulas)', 'Teaching / Non-Teaching, columns A–AG, live formulas', $hasRun, $notRun) ?>
  <?= $item("reports.php?type=university&month=$ym", 'fa-university', '#7F1F5D', 'University-wide salary Excel', 'Summary + all employees + sheet per school', $hasRun, $notRun) ?>
  <?= $item("reports.php?type=department&month=$ym", 'fa-sitemap', '#3c8dbc', 'Department-wise summary', 'Head-count and totals per department', $hasRun, $notRun) ?>
 </div>
 <?php if ($schools): ?><div class="card card-body py-2 mb-2"><div class="d-flex flex-wrap align-items-center"><b class="mr-2 small">School-wise:</b>
  <?php foreach ($schools as $s) echo "<div class='btn-group btn-group-sm mr-2 mb-1'><span class='btn btn-light disabled'>" . h($s) . "</span><a class='btn btn-outline-success' title='Formula sheet' href='reports.php?type=salary_sheet&month=$ym&school=" . urlencode((string)$s) . "'><i class='fas fa-table'></i></a><a class='btn btn-outline-success' title='Register' href='reports.php?type=school&month=$ym&school=" . urlencode((string)$s) . "'><i class='fas fa-file-excel'></i></a><a class='btn btn-outline-danger dc-zip' title='Slips PDF zip' href='#' data-school='" . h($s) . "'><i class='fas fa-file-archive'></i></a></div>"; ?>
 </div></div><?php endif; ?>
 <h6 class="dc-h">Salary slips</h6><div class="row">
  <?php if ($hasRun): ?><div class="col-md-6 col-xl-4 mb-2"><a href="#" class="dc-item dc-zip" data-school=""><i class="fas fa-file-archive" style="color:#dc3545"></i><div><b>All salary slips – ZIP of PDFs</b><span>One PDF per employee, named EmpID_<?= h($tag) ?>.pdf<?= $locked ? '' : ' (DRAFT watermark)' ?></span></div><i class="fas fa-download dc-go"></i></a></div>
  <?php else: echo $item('#', 'fa-file-archive', '#dc3545', 'All salary slips – ZIP of PDFs', '', false, $notRun); endif; ?>
  <?= $item("payslip.php?month=$ym&all=1", 'fa-print', '#6c757d', 'All slips – one printable file', 'Print or Save as PDF from the browser', $hasRun, $notRun, true) ?>
 </div>
 <div id="dcProg" class="alert alert-info py-2" style="display:none"><i class="fas fa-cog fa-spin"></i> <span>Preparing…</span><div class="progress mt-1" style="height:6px"><div class="progress-bar bg-success" style="width:0"></div></div></div>
 <h6 class="dc-h">Statutory</h6><div class="row">
  <?= $item("reports.php?type=pf&month=$ym", 'fa-piggy-bank', '#6f42c1', 'PF ECR working', 'UAN-wise EPF/EPS wages & contributions', $hasRun, $notRun) ?>
  <?= $item("reports.php?type=pt_tds&month=$ym", 'fa-landmark', '#F89621', 'PT & TDS statement', 'For PT return and 24Q working', $hasRun, $notRun) ?>
 </div>
 <h6 class="dc-h">Bank payment</h6><div class="row">
  <?= $item("payment.php?file=xlsx&month=$ym", 'fa-file-excel', '#28a745', 'Bank upload file (.xlsx)', 'NEFT / RTGS / IFT bulk file', $locked, $notLocked) ?>
  <?= $item("payment.php?file=csv&month=$ym", 'fa-file-csv', '#28a745', 'Bank upload file (.csv)', 'Same data, CSV for net-banking portals', $locked, $notLocked) ?>
  <?= $item("advice.php?month=$ym", 'fa-file-signature', '#343a40', 'Payment advice letter to bank', 'Covering letter with total & count', $locked, $notLocked, true) ?>
  <?= $item("?dl=paystatus&month=$ym", 'fa-check-double', '#17a2b8', 'Payment status / UTR report', 'Paid, held, failed with UTR numbers', $hasRun, $notRun) ?>
 </div>
 <h6 class="dc-h">Registers &amp; logs</h6><div class="row">
  <?= $item('?dl=certs', 'fa-certificate', '#F89621', 'Salary certificates register', 'Every certificate issued with ref no. & code') ?>
  <?= $item('?dl=audit', 'fa-clipboard-list', '#6c757d', 'Audit log', 'Every action: who, what, when, from where') ?>
  <?= $item('?dl=rules', 'fa-sliders-h', '#7F1F5D', 'Payroll rules (.json)', 'Copy rules to another server / keep a record') ?>
 </div>
</div>

<div class="tab-pane fade" id="dcUp"><div class="row">
 <?php
 $up = function (string $action, string $type, string $ico, string $title, string $sub, string $accept, bool $month = true, bool $ok = true, string $why = '') use ($ym) {
     echo "<div class='col-lg-6 mb-3'><form method='post' action='$action' enctype='multipart/form-data' class='card card-top h-100'>" . csrf_field() . ($type ? "<input type='hidden' name='type' value='$type'>" : '') .
         "<div class='card-header'><i class='fas $ico'></i> " . h($title) . "</div><div class='card-body'><p class='small-muted'>" . h($sub) . '</p>';
     if (!$ok) { echo "<div class='alert alert-secondary py-2 mb-0'>" . h($why) . '</div></div></form></div>'; return; }
     if ($month) echo "<div class='form-group'><select name='month' class='form-control form-control-sm'>" . month_options($ym) . '</select></div>';
     echo $action === 'payment.php' ? "<input type='hidden' name='act' value='utr'><input type='hidden' name='month' value='$ym'>" : '';
     echo "<label class='dropzone-lite d-block py-3'><i class='fas fa-cloud-upload-alt'></i> <span class='dz-label'>Choose $accept file</span><input type='file' name='file' class='d-none' accept='$accept' required></label>" .
         "<button class='btn btn-plum btn-sm mt-2'><i class='fas fa-upload'></i> Upload</button></div></form></div>";
 };
 echo "<div class='col-lg-6 mb-3'><a href='attendance_erp.php?month=$ym' class='card card-top h-100 text-dark' style='border-top-color:#00b39b;text-decoration:none'><div class='card-header'><i class='fas fa-fingerprint' style='color:#00b39b'></i> ERP biometric attendance</div><div class='card-body'><p class='small-muted'>Fetch from ERP in one click, or upload the Employee_Attendance .xls downloaded from the ERP. Review absences and leave, then apply.</p><span class='btn btn-sm text-white' style='background:#00b39b'><i class='fas fa-arrow-right'></i> Open ERP Attendance</span></div></a></div>";
 $up('upload.php', 'salary_sheet', 'fa-bolt', 'ADYPU salary sheet (.xlsm / .xlsx)', 'Your existing monthly sheet – employees, gross, days and deductions in one go. Preview before import.', '.xlsm,.xlsx');
 $up('upload.php', 'master', 'fa-id-card', 'Employee master + gross', 'Joiners, exits, revisions, bank / PAN updates. Only the rows in the file change.', '.xlsx,.csv', false);
 $up('upload.php', 'attendance', 'fa-calendar-check', 'Monthly attendance & deductions', 'Present days / LOP, arrears, advance, ACCS, TDS.', '.xlsx,.csv');
 $up('payment.php', '', 'fa-university', 'Bank response (Emp ID, UTR, Status)', 'Marks salaries paid / failed for ' . month_label($ym) . '.', '.xlsx,.csv', false, $locked, $notLocked . ' (' . month_label($ym) . ')');
 ?>
 <div class="col-lg-6 mb-3"><form method="post" enctype="multipart/form-data" class="card card-top h-100"><?= csrf_field() ?><input type="hidden" name="act" value="rules">
  <div class="card-header"><i class="fas fa-sliders-h"></i> Payroll rules (.json)</div><div class="card-body"><p class="small-muted">Load rules exported from another server or an earlier date.</p>
  <label class="dropzone-lite d-block py-3"><i class="fas fa-cloud-upload-alt"></i> <span class="dz-label">Choose .json file</span><input type="file" name="file" class="d-none" accept=".json" required></label>
  <button class="btn btn-plum btn-sm mt-2"><i class="fas fa-upload"></i> Import rules</button></div></form></div>
</div></div>

<div class="tab-pane fade" id="dcHist"><div class="card card-top"><div class="card-body">
 <p class="small-muted">Every file uploaded to payroll is kept on the server exactly as it was received, so it can be checked or downloaded again later.</p>
 <table class="table table-sm pr-dt" style="width:100%"><thead><tr><th>When</th><th>By</th><th>Type</th><th>Month</th><th>File</th><th class="text-right">Rows</th><th class="text-right">Size</th><th></th></tr></thead><tbody>
 <?php foreach (rows('SELECT * FROM ' . T('files') . ' ORDER BY id DESC LIMIT 1000') as $f) echo '<tr><td class="small">' . h($f['ts']) . '</td><td>' . h($f['user_id']) . '</td><td><span class="badge badge-light">' . h(str_replace('_', ' ', $f['type'])) . '</span></td><td>' . h($f['month'] ? month_label($f['month']) : '') .
   '</td><td>' . h($f['orig_name']) . "</td><td class='text-right'>" . (int)$f['rows_n'] . "</td><td class='text-right small'>" . round($f['size'] / 1024, 1) . " KB</td><td><a class='btn btn-sm py-0 btn-outline-primary' href='?dl=file&id={$f['id']}'><i class='fas fa-download'></i></a></td></tr>"; ?>
 </tbody></table></div></div></div>

<div class="tab-pane fade" id="dcBak"><div class="row">
 <div class="col-lg-6 mb-3"><div class="card card-top h-100"><div class="card-header"><i class="fas fa-download"></i> Download a full backup</div><div class="card-body">
  <p class="small-muted">Everything in payroll: employees, gross, attendance, every month's calculation, rules, roles, certificates, uploaded-file list and audit log.</p>
  <a href="?dl=backup" class="btn btn-success btn-sm"><i class="fas fa-file-code"></i> Full backup (.json – can be restored)</a>
  <a href="?dl=backup_xlsx" class="btn btn-outline-success btn-sm"><i class="fas fa-file-excel"></i> All data as Excel (for viewing)</a>
  <p class="small-muted mt-2 mb-0">Tip: download a backup after each month is paid, and keep it with the bank file.</p></div></div></div>
 <div class="col-lg-6 mb-3"><form method="post" enctype="multipart/form-data" class="card card-top h-100" style="border-top-color:#dc3545"><?= csrf_field() ?><input type="hidden" name="act" value="restore">
  <div class="card-header text-danger"><i class="fas fa-undo"></i> Restore from a backup <?= $u['role'] === 'admin' ? '' : '<span class="badge badge-secondary">admin only</span>' ?></div><div class="card-body">
  <p class="small-muted">Replaces ALL payroll data with the backup file. The current data is first saved automatically on the server (data/backups).</p>
  <fieldset <?= $u['role'] === 'admin' ? '' : 'disabled' ?>><label class="dropzone-lite d-block py-3"><i class="fas fa-cloud-upload-alt"></i> <span class="dz-label">Choose backup .json</span><input type="file" name="file" class="d-none" accept=".json" required></label>
  <div class="input-group input-group-sm mt-2"><input name="confirm" class="form-control" placeholder="Type RESTORE to confirm" required><div class="input-group-append"><button class="btn btn-danger">Restore</button></div></div></fieldset>
 </div></form></div>
</div></div>
</div>
<?php
foreach (extra_assets('pdfmake') as $js) $GLOBALS['__extra_js'][] = $js;
page_foot("var DC_MONTH=" . json_encode($ym) . ";" . <<<'JS'
$('.dc-zip').on('click', function (e) {
  e.preventDefault(); var school = $(this).data('school') || '', box = $('#dcProg').show(), bar = box.find('.progress-bar'), txt = box.find('span');
  if (typeof pdfMake === 'undefined' || typeof JSZip === 'undefined') { txt.text('PDF library not loaded – use "All slips – one printable file" instead.'); return; }
  txt.text('Fetching salary data…'); bar.css('width', '2%');
  $.getJSON('datacentre.php', {dl: 'slips_json', month: DC_MONTH, school: school}).done(function (d) {
    if (!d.slips.length) { txt.text('No slips for this selection.'); return; }
    var zip = new JSZip(), i = 0, f2 = function (n) { return Number(n).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    function doc(s) {
      var n = Math.max(s.earn.length, s.ded.length) + 1, body = [[{text: 'EARNINGS', bold: true}, {text: 'Amount Rs.', bold: true, alignment: 'right'}, {text: 'DEDUCTIONS', bold: true}, {text: 'Amount Rs.', bold: true, alignment: 'right'}]];
      for (var k = 0; k < n; k++) { var a = s.earn[k] || ['', null], b = s.ded[k] || ['', null];
        body.push([{text: a[0], bold: true}, {text: a[1] === null ? '' : f2(a[1]), alignment: 'right'}, {text: b[0], bold: true}, {text: b[1] === null ? '' : f2(b[1]), alignment: 'right'}]); }
      body.push([{text: 'Gross salary', bold: true}, {text: f2(s.gross), alignment: 'right'}, {text: 'Gross deductions', bold: true}, {text: f2(s.total_ded), alignment: 'right'}]);
      var kv = function (k, v, k2, v2) { return [{text: k, bold: true}, ':', {text: String(v), alignment: 'right'}, {text: k2, bold: true}, ':', String(v2)]; };
      return {pageSize: 'A4', pageMargins: [36, 30, 36, 30], defaultStyle: {fontSize: 9},
        background: d.draft ? function () { return {text: 'DRAFT – NOT APPROVED', color: '#f2c7c7', fontSize: 50, bold: true, angle: -25, absolutePosition: {x: 60, y: 380}}; } : null,
        content: [ d.logo.length > 40 ? {image: d.logo, width: 210, alignment: 'center', margin: [0, 0, 0, 14]} : {},
          {layout: 'noBorders', table: {widths: ['*', 8, 'auto', 70, 8, 'auto'], body: [kv('Salary slip for the month of', d.month, 'PAN Number', s.pan), kv('Employee ID', s.emp_id, 'PF Number', s.pf_no || ''),
            kv('Employee Name', s.name, 'UAN No.', s.uan || ''), kv('Date of Joining', s.doj, 'Bank A/c No.', s.bank), kv('Department', s.school || '', 'Total Days', s.days), kv('Designation', s.designation || '', 'Payable Days', s.paid)]}, margin: [0, 0, 0, 12]},
          {table: {widths: ['*', 80, '*', 80], body: body}, margin: [0, 0, 0, 10]},
          {table: {widths: [90, '*'], body: [[{text: 'Net salary :', bold: true}, {text: f2(s.net), bold: true}], [{text: 'In Words :', bold: true}, s.words]]}, margin: [0, 0, 0, 10]},
          {table: {widths: [110, 60], body: [[{text: 'Days in Month :', bold: true}, String(s.days)], [{text: 'Absent Days :', bold: true}, String(s.lop)], [{text: 'Days Paid :', bold: true}, String(s.paid)]]}},
          {text: 'This is a system generated payslip, does not require any signature', bold: true, alignment: 'center', margin: [0, 14, 0, 0]}]};
    }
    (function next() {
      if (i >= d.slips.length) { txt.text('Compressing…'); zip.generateAsync({type: 'blob'}).then(function (blob) {
          var a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'Salary_Slips_' + d.tag + (school ? '_' + school.replace(/\W+/g, '_') : '') + '.zip'; document.body.appendChild(a); a.click(); a.remove();
          txt.html('<i class="fas fa-check text-success"></i> ' + d.slips.length + ' PDF slips downloaded.'); bar.css('width', '100%'); box.find('.fa-spin').remove(); }); return; }
      var s = d.slips[i]; txt.text('Creating PDF ' + (i + 1) + ' of ' + d.slips.length + ' – ' + s.name);
      pdfMake.createPdf(doc(s)).getBlob(function (b) { zip.file(s.emp_id + '_' + d.tag + '.pdf', b); i++; bar.css('width', Math.round(i / d.slips.length * 95) + '%'); setTimeout(next, 0); });
    })();
  }).fail(function () { txt.text('Could not load slip data.'); });
});
JS);
