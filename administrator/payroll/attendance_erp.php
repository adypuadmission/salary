<?php
/* ATTENDANCE DESK – everything comes from the ERP; HR only handles exceptions.
 *  1. Sync: biometric punches (ERP export) + approved leaves (ERP database / page / Excel) + holidays
 *  2. Resolve: mis-punches, unexplained absences, conflicts, staff requests – one click per day or in bulk
 *  3. Apply & calculate salary                                                              */
require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/erp_attendance.php';
require_perm('upload');
$u = me(); $ym = current_month(); $_SESSION['pr_month'] = $ym; $R = rules(); $LT = leave_types();
$run = row('SELECT status FROM ' . T('runs') . ' WHERE month=?', [$ym]); $locked = in_array($run['status'] ?? '', ['locked', 'paid']);
$meta = row('SELECT * FROM ' . T('att_meta') . ' WHERE month=?', [$ym]);
$dates = $meta ? json_decode($meta['dates'], true) : [];
$pFrom = $dates[0] ?? date('Y-m-25', strtotime($ym . '-01 -1 month')); $pTo = $dates ? end($dates) : date('Y-m-24', strtotime($ym . '-01'));
$back = function (string $extra = '') use ($ym) { redirect("attendance_erp.php?month=$ym$extra"); };
$isAjax = ($_POST['ajax'] ?? '') === '1';

function erp_leaves_from_db(string $from, string $to): array {
    global $CFG; if (!$CFG['erp_leave_sql']) return ['skipped' => true];
    $pdo = db(); if (!empty($CFG['erp_db']['host'])) { $d = $CFG['erp_db']; $pdo = new PDO("mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
    $st = $pdo->prepare($CFG['erp_leave_sql']); $st->execute([':from' => $from, ':to' => $to]);
    return leaves_import(array_map(fn($r) => array_change_key_case($r), $st->fetchAll()), 'erp_db', $from, $to);
}
function set_exc(string $ym, string $emp, string $d, string $code, string $reason, string $by): void {
    q('DELETE FROM ' . T('att_exc') . " WHERE month=? AND emp_id=? AND d=? AND status='approved'", [$ym, $emp, $d]);
    if ($code !== 'CLEAR') q('INSERT INTO ' . T('att_exc') . " (month, emp_id, d, code, reason, status, requested_by, decided_by, created_at, decided_at) VALUES (?,?,?,?,?,'approved',?,?,?,?)",
        [$ym, $emp, $d, $code, mb_substr($reason, 0, 250), $by, $by, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
}

/* ------------------------------------------------------------------ downloads */
if (isset($_GET['dl']) && $meta) {
    $tag = date('M_Y', strtotime($ym . '-01'));
    if ($_GET['dl'] === 'final') {
        $types = array_keys($LT);
        $hdr = array_merge(['Emp Code', 'Name', 'In payroll'], array_map(fn($d) => date('d D', strtotime($d)), $dates), ['Present'], array_map(fn($t) => $t, $types), ['Paid leave', 'Late marks', 'LOP days', 'Payable days', 'Note']);
        $inM = array_flip(array_column(rows('SELECT emp_id FROM ' . T('employees')), 'emp_id')); $rws = [];
        foreach (rows('SELECT * FROM ' . T('att_days') . ' WHERE month=? ORDER BY emp_id', [$ym]) as $a) { $c = json_decode($a['summary'], true); $s = $c['sum'];
            $rws[] = array_merge([$a['emp_id'], $a['name'], isset($inM[$a['emp_id']]) ? 'Yes' : 'No'], array_map(fn($x) => $x[0], $c['codes']), [(float)$s['P']],
                array_map(fn($t) => (float)($s['leave'][$t] ?? 0), $types), [(float)$s['paid_leave'], (int)$s['late'], (float)$s['lop_total'], (float)$s['payable'], (string)$a['note']]); }
        $exc = array_map(fn($x) => [$x['emp_id'], date('d/m/Y', strtotime($x['d'])), $x['code'], (string)$x['reason'], $x['status'], (string)$x['requested_by'], (string)$x['decided_by'], (string)$x['decided_at']],
            rows('SELECT * FROM ' . T('att_exc') . ' WHERE month=? ORDER BY emp_id, d', [$ym]));
        $lvs = array_map(fn($l) => [$l['emp_id'], date('d/m/Y', strtotime($l['from_date'])), date('d/m/Y', strtotime($l['to_date'])), $l['leave_type'], $l['half_day'] ? 'Half' : 'Full', $l['status'], $l['source'], (string)$l['ref']],
            rows('SELECT * FROM ' . T('leaves') . ' WHERE to_date>=? AND from_date<=? ORDER BY emp_id, from_date', [$pFrom, $pTo]));
        xlsx_download("Final_Attendance_Leave_$tag.xlsx", [
            'Final attendance' => ['header' => $hdr, 'rows' => $rws, 'title' => 'Final attendance & leave – ' . date('d/m/Y', strtotime($pFrom)) . ' to ' . date('d/m/Y', strtotime($pTo)) . '  (P present · H half · M mis-punch · A absent · W off · HO holiday · NJ not joined · CL/ML/OD/CO leave · MP mis-punch approved · LOP)'],
            'Leaves from ERP' => ['header' => ['Emp Code', 'From', 'To', 'Type', 'Full/Half', 'Status', 'Source', 'Ref'], 'rows' => $lvs],
            'HR exceptions' => ['header' => ['Emp Code', 'Date', 'Decision', 'Reason', 'Status', 'Requested by', 'Decided by', 'Decided at'], 'rows' => $exc]]);
    }
    if ($_GET['dl'] === 'missing') {
        $cols = master_columns(); $rws = [];
        foreach (rows('SELECT a.emp_id, a.name FROM ' . T('att_days') . ' a LEFT JOIN ' . T('employees') . ' e ON e.emp_id=a.emp_id WHERE a.month=? AND e.emp_id IS NULL ORDER BY a.emp_id', [$ym]) as $a)
            $rws[] = array_map(fn($f) => ['emp_id' => $a['emp_id'], 'name' => $a['name'], 'status' => 'Active', 'tax_regime' => 'new', 'pf_applicable' => 'Y', 'pt_applicable' => 'Y', 'att_exempt' => 'N'][$f] ?? '', array_keys($cols));
        xlsx_download("New_Employees_from_ERP_$tag.xlsx", ['Employee_Master' => ['header' => array_values(array_map(fn($a) => $a[0], $cols)), 'rows' => $rws, 'title' => 'Fill Gross, School, DOJ, M/F, bank details – then upload in Upload Excel → Employee master']]);
    }
    if ($_GET['dl'] === 'leave_template')
        xlsx_download('Leave_Register_Template.xlsx', ['Leaves' => ['header' => ['Emp ID', 'Leave Type', 'From Date', 'To Date', 'Half Day (Y/N)', 'Status', 'Reason'], 'rows' => [['SE1808', 'CL', date('d/m/Y', strtotime($pFrom . ' +3 day')), date('d/m/Y', strtotime($pFrom . ' +3 day')), 'N', 'Approved', 'example row – delete']]]]);
    $back();
}

/* ------------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $act = $_POST['act'] ?? ''; $msg = ''; $type = 'success';
    try {
        if ($locked && $act !== 'noop') throw new RuntimeException(month_label($ym) . ' is locked – attendance cannot change.');
        switch ($act) {
            case 'ingest': case 'upload':                      // biometric punches
                if ($act === 'upload') { $f = $_FILES['file'] ?? null; if (!$f || $f['error']) throw new RuntimeException('Choose the ERP attendance .xls file.');
                    $html = (string)file_get_contents($f['tmp_name']); $src = $f['name']; archive_upload($f['tmp_name'], $f['name'], 'erp_attendance', $ym); }
                else { $html = (string)($_POST['html'] ?? ''); $src = 'ERP sync ' . date('d/m H:i'); $tmp = tempnam(sys_get_temp_dir(), 'att'); file_put_contents($tmp, $html); archive_upload($tmp, "ERP_Attendance_$ym.xls", 'erp_attendance', $ym); unlink($tmp); }
                $p = erp_att_parse($html); $exp = date('Y-m', strtotime(end($p['dates'])));
                if ($exp !== $ym) throw new RuntimeException('This file covers ' . date('d/m/Y', strtotime($p['dates'][0])) . ' – ' . date('d/m/Y', strtotime(end($p['dates']))) . ' (payroll month ' . month_label($exp) . '), not ' . month_label($ym) . '.');
                $r = erp_att_store($ym, $p, $src); $pFrom = $r['from']; $pTo = $r['to'];
                $lv = $CFG['erp_leave_sql'] ? erp_leaves_from_db($pFrom, $pTo) : null; if ($lv) erp_att_recalc($ym);
                audit('erp_sync', "{$r['employees']} staff; leaves " . ($lv['imported'] ?? 'n/a'), $ym);
                $msg = "<b>{$r['employees']} staff</b> synced (" . date('d M', strtotime($r['from'])) . ' – ' . date('d M', strtotime($r['to'])) . ')' . ($lv ? " · <b>{$lv['imported']} leaves</b> from ERP" : '') .
                       ($r['auto'] ? ' · holidays found: <b>' . implode(', ', array_map(fn($d) => date('d M', strtotime($d)), $r['auto'])) . '</b>' : '') . '.'; break;
            case 'leaves_db': $r = erp_leaves_from_db($pFrom, $pTo); if (!empty($r['skipped'])) throw new RuntimeException('ERP leave query is not set yet (config.php → erp_leave_sql).');
                erp_att_recalc($ym); audit('leaves_sync', "{$r['imported']} leaves from ERP DB", $ym); $msg = "<b>{$r['imported']} leaves</b> read from the ERP." . ($r['unknown_types'] ? ' Unknown leave types: ' . h(implode(', ', array_keys($r['unknown_types']))) : ''); break;
            case 'leaves_html': $r = leaves_import(html_table_rows((string)$_POST['html']), 'erp_page', $pFrom, $pTo); erp_att_recalc($ym);
                audit('leaves_sync', "{$r['imported']} leaves from ERP page", $ym); $msg = "<b>{$r['imported']} leaves</b> read from the ERP leave page."; break;
            case 'leaves_file': $f = $_FILES['file'] ?? null; if (!$f || $f['error']) throw new RuntimeException('Choose the leave register file.');
                archive_upload($f['tmp_name'], $f['name'], 'leave_register', $ym);
                $raw = in_array(strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)), ['xls', 'htm', 'html']) ? html_table_rows((string)file_get_contents($f['tmp_name'])) : xlsx_read($f['tmp_name'], null, $f['name']);
                $r = leaves_import($raw, 'excel'); erp_att_recalc($ym); audit('leaves_upload', "{$r['imported']} leaves", $ym);
                $msg = "<b>{$r['imported']} leaves</b> imported." . ($r['unknown_types'] ? ' Unknown types (add them in Rules → leave types): <b>' . h(implode(', ', array_keys($r['unknown_types']))) . '</b>' : '') . ($r['bad_rows'] ? ' Rows skipped: ' . implode(', ', array_slice($r['bad_rows'], 0, 10)) : ''); break;
            case 'exc':                                         // one day, from the grid pop-up
                $code = strtoupper(trim($_POST['code'] ?? '')); $d = $_POST['d'] ?? ''; $emp = strtoupper($_POST['emp'] ?? '');
                if (!in_array($d, $dates, true)) throw new RuntimeException('Date outside this period.');
                if ($code !== 'CLEAR' && !isset(EXC_CODES[$code]) && !isset($LT[preg_replace('#/2$#', '', $code)])) throw new RuntimeException('Unknown code.');
                set_exc($ym, $emp, $d, $code, trim($_POST['reason'] ?? ''), $u['emp_id']); erp_att_recalc($ym);
                audit('att_exception', "$emp " . date('d/m', strtotime($d)) . " → $code " . trim($_POST['reason'] ?? ''), $ym);
                if ($isAjax) { header('Content-Type: application/json'); echo json_encode(['ok' => 1]); exit; }
                $msg = 'Saved.'; break;
            case 'bulk':                                        // fix many in one click
                $what = $_POST['what'] ?? ''; $n = 0; $emps = array_filter(array_map('trim', explode(',', $_POST['emps'] ?? '')));
                $inM = array_flip(array_column(rows('SELECT emp_id FROM ' . T('employees')), 'emp_id'));
                foreach (rows('SELECT emp_id, summary FROM ' . T('att_days') . ' WHERE month=?', [$ym]) as $a) {
                    if (!isset($inM[$a['emp_id']]) || ($emps && !in_array($a['emp_id'], $emps, true))) continue;
                    $c = json_decode($a['summary'], true);
                    foreach ($c['codes'] as $j => [$cd]) {
                        if ($what === 'mis' && $cd === 'M') { set_exc($ym, $a['emp_id'], $dates[$j], 'MP', 'bulk: mis-punch accepted', $u['emp_id']); $n++; }
                        if ($what === 'absent_lop' && in_array($cd, ['A', 'A?'])) { set_exc($ym, $a['emp_id'], $dates[$j], 'LOP', 'bulk: confirmed LOP', $u['emp_id']); $n++; }
                    }
                }
                erp_att_recalc($ym); audit('att_bulk', "$what: $n days", $ym); $msg = "$n day(s) updated."; break;
            case 'request':                                     // approve / reject a staff request
                $x = row('SELECT * FROM ' . T('att_exc') . " WHERE id=? AND status='requested'", [(int)$_POST['id']]); if (!$x) throw new RuntimeException('Request not found.');
                if (($_POST['decision'] ?? '') === 'approve') { set_exc($x['month'], $x['emp_id'], $x['d'], $x['code'], 'staff request: ' . $x['reason'], $u['emp_id']); q('DELETE FROM ' . T('att_exc') . ' WHERE id=?', [$x['id']]); }
                else q('UPDATE ' . T('att_exc') . " SET status='rejected', decided_by=?, decided_at=? WHERE id=?", [$u['emp_id'], date('Y-m-d H:i:s'), $x['id']]);
                erp_att_recalc($ym); audit('att_request_' . $_POST['decision'], "{$x['emp_id']} {$x['d']} {$x['code']}", $ym); $msg = 'Request ' . h($_POST['decision']) . 'd.'; break;
            case 'exempt':
                foreach ((array)($_POST['ex'] ?? []) as $id => $v) q('UPDATE ' . T('employees') . ' SET att_exempt=? WHERE emp_id=?', [(int)$v, $id]);
                erp_att_recalc($ym); audit('att_exempt', implode(',', array_keys((array)($_POST['ex'] ?? []))), $ym); $msg = 'Biometric-exempt list updated.'; break;
            case 'holiday':
                $hol = array_values(array_filter((array)($_POST['hol'] ?? []), fn($d) => in_array($d, $dates, true)));
                q('UPDATE ' . T('att_meta') . ' SET holidays=? WHERE month=?', [json_encode($hol), $ym]);
                save_rule('holidays', array_values(array_unique(array_merge(array_diff($R['holidays'], $dates), $hol)))); erp_att_recalc($ym);
                audit('holidays', implode(',', $hol), $ym); $msg = 'Holidays updated.'; break;
            case 'rules':
                if (!can('rules_hr')) throw new RuntimeException('Only HR can change attendance rules.');
                save_rule('full_day_hours', max(0, (float)$_POST['full_day_hours'])); save_rule('half_day_hours', max(0, (float)$_POST['half_day_hours']));
                save_rule('single_punch', in_array($_POST['single_punch'], ['present', 'half', 'absent']) ? $_POST['single_punch'] : 'present');
                save_rule('weekly_off', array_map('intval', (array)($_POST['weekly_off'] ?? []))); save_rule('late_after', preg_match('/^\d{1,2}:\d{2}$/', trim($_POST['late_after'] ?? '')) ? trim($_POST['late_after']) : '');
                save_rule('lates_per_halfday', max(0, (int)$_POST['lates_per_halfday']));
                erp_att_recalc($ym); audit('rules_update', 'attendance rules'); $msg = 'Rules saved and re-applied.'; break;
            case 'apply':
                if (!$meta) throw new RuntimeException('Sync attendance first.');
                $r = erp_att_apply($ym); audit('attendance_apply', "{$r['applied']} employees", $ym);
                if (!empty($_POST['calc']) && can('process')) {
                    flash("Final attendance applied for <b>{$r['applied']}</b> staff. Check the calculation window, change anything that is wrong, then confirm to generate the final salary sheet.");
                    redirect("process.php?month=$ym&review=1"); }
                $msg = "Final attendance applied for <b>{$r['applied']}</b> staff."; break;
        }
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); if ($isAjax) { http_response_code(400); echo json_encode(['error' => $e->getMessage()]); exit; } $msg = h($e->getMessage()); $type = 'danger'; }
    if ($msg) flash($msg, $type);
    $back(isset($_POST['flt']) ? '&flt=' . urlencode($_POST['flt']) : '');
}

/* ------------------------------------------------------------------ data for the page */
$emp = []; foreach (rows('SELECT emp_id, name, doj, att_exempt FROM ' . T('employees') . " WHERE status='Active'") as $e) $emp[$e['emp_id']] = $e;
$all = $meta ? rows('SELECT * FROM ' . T('att_days') . ' WHERE month=? ORDER BY emp_id', [$ym]) : [];
$hol = $meta ? (json_decode($meta['holidays'], true) ?: []) : [];
$K = ['mis' => 0, 'unexpl' => 0, 'conflict' => 0, 'pending' => 0, 'notmaster' => 0, 'ok' => 0, 'zero' => 0, 'joiner' => 0]; $tot = ['lop' => 0, 'leave' => 0, 'late' => 0];
$byType = []; $list = []; $flt = $_GET['flt'] ?? 'attention';
foreach ($all as $a) { $c = json_decode($a['summary'], true); $s = $c['sum']; $inM = isset($emp[$a['emp_id']]); $tags = ['all'];
    if (!$inM) { $K['notmaster']++; $tags[] = 'notmaster'; }
    else { if ($s['mis'] > 0) { $K['mis']++; $tags[] = 'mis'; } if ($s['unexpl'] > 0) { $K['unexpl']++; $tags[] = 'unexpl'; } if ($s['conflict'] > 0) { $K['conflict']++; $tags[] = 'conflict'; }
        if ($s['pending'] > 0) { $K['pending']++; $tags[] = 'pending'; } if ($s['P'] == 0 && !$s['exempt'] && !$s['leave'] && $s['N'] < count($dates)) { $K['zero']++; $tags[] = 'zero'; }
        if ($s['N'] > 0) { $K['joiner']++; $tags[] = 'joiner'; } if (array_intersect($tags, ['mis', 'unexpl', 'conflict', 'pending'])) $tags[] = 'attention'; else { $K['ok']++; $tags[] = 'ok'; }
        $tot['lop'] += $s['lop_total']; $tot['leave'] += $s['paid_leave']; $tot['late'] += $s['late']; foreach ($s['leave'] as $t => $q) $byType[$t] = ($byType[$t] ?? 0) + $q; }
    if (in_array($flt, $tags)) $list[] = [$a, $c, $inM]; }
$inPay = count($all) - $K['notmaster']; $att = $inPay - $K['ok'];
$requests = rows('SELECT x.*, e.name FROM ' . T('att_exc') . ' x LEFT JOIN ' . T('employees') . " e ON e.emp_id=x.emp_id WHERE x.status='requested' ORDER BY x.created_at");
$lvCount = (int)val('SELECT COUNT(*) FROM ' . T('leaves') . ' WHERE to_date>=? AND from_date<=?', [$pFrom, $pTo]);
$stage = !$meta ? 1 : ($meta['applied_at'] && $att == 0 ? 3 : 2);
$url = str_replace(['{M}', '{Y}'], [(int)substr($ym, 5, 2), (int)substr($ym, 0, 4)], $CFG['erp_attendance_url']);
$lurl = $CFG['erp_leave_url'] ? str_replace(['{FROM}', '{TO}'], [$pFrom, $pTo], $CFG['erp_leave_url']) : '';
page_head('Attendance Desk');
?>
<div class="desk-hero">
 <div class="d-flex flex-wrap align-items-center">
  <div class="mr-auto"><div class="dh-k">ATTENDANCE DESK · <?= h(month_label($ym)) ?></div><div class="dh-t">Everything from the ERP. You only fix what went wrong.</div>
   <div class="dh-s">Punches <?= date('d M', strtotime($pFrom)) ?> – <?= date('d M Y', strtotime($pTo)) ?> · ERP month <?= (int)substr($ym, 5, 2) ?>/<?= substr($ym, 0, 4) ?> <?= $locked ? '· <b>locked</b>' : '' ?></div></div>
  <form method="get" class="mr-3"><select name="month" class="form-control form-control-sm" onchange="this.form.submit()"><?= month_options($ym) ?></select></form>
  <button id="syncBtn" class="btn btn-light btn-lg font-weight-bold" <?= $locked ? 'disabled' : '' ?>><i class="fas fa-sync"></i> Sync from ERP</button>
 </div>
 <div id="syncMsg" class="small mt-2"></div>
 <div class="stages mt-3">
  <?php foreach ([1 => ['fa-cloud-download-alt', 'Sync from ERP', $meta ? 'Punches ' . date('d M H:i', strtotime($meta['fetched_at'])) . " · $lvCount leaves" : 'not yet'], 2 => ['fa-tools', 'Fix exceptions', $meta ? ($att ? "$att staff need attention" : 'all clear') : '—'], 3 => ['fa-rupee-sign', 'Apply & review', $meta && $meta['applied_at'] ? 'applied ' . date('d M H:i', strtotime($meta['applied_at'])) : 'final step']] as $n => [$ic, $t, $sub])
      echo "<div class='stg " . ($stage > $n ? 'done' : ($stage === $n ? 'now' : '')) . "'><span>" . ($stage > $n ? '<i class="fas fa-check"></i>' : $n) . "</span><div><b><i class='fas $ic'></i> $t</b><small>" . h($sub) . '</small></div></div>'; ?>
 </div>
</div>

<?php if (!$meta): ?>
<div class="row mt-3"><div class="col-lg-6"><div class="card card-top"><div class="card-body"><h6><b>No ERP data yet for <?= h(month_label($ym)) ?></b></h6>
 <p class="small-muted">Click <b>Sync from ERP</b> above (works when payroll is opened inside the ERP). Or upload the Employee Attendance .xls downloaded from <i>Employee Attendance → Monthly Attendance &amp; Leaves</i>:</p>
 <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="act" value="upload"><input type="hidden" name="month" value="<?= $ym ?>">
 <div class="input-group"><div class="custom-file"><input type="file" name="file" class="custom-file-input" id="attf" accept=".xls,.html,.htm" required><label class="custom-file-label" for="attf">Employee_Attendance_<?= date('F_Y', strtotime($ym . '-01')) ?>.xls</label></div><div class="input-group-append"><button class="btn btn-plum">Upload</button></div></div></form>
</div></div></div></div>
<?php else: ?>

<div class="row mt-3">
<?php foreach ([['attention', 'Need attention', $att, 'fa-bell', '#dc3545', 'click to fix'], ['mis', 'Mis-punches', $K['mis'], 'fa-fingerprint', '#3c66c7', 'single punch / forgot out'], ['unexpl', 'Absent, no leave', $K['unexpl'], 'fa-user-times', '#b32020', 'leave or LOP?'],
    ['conflict', 'Punched on leave day', $K['conflict'], 'fa-exchange-alt', '#F89621', 'leave cancelled?'], ['ok', 'All clear', $K['ok'], 'fa-check-circle', '#28a745', 'nothing to do'], ['notmaster', 'Not in payroll', $K['notmaster'], 'fa-user-plus', '#6c757d', 'add to master']] as [$k, $l, $n, $ic, $col, $sub])
    echo "<div class='col-6 col-md-4 col-xl-2 mb-3'><a href='?month=$ym&flt=$k' class='text-dark'><div class='kpi' style='--c:$col;" . ($flt === $k ? "outline:3px solid $col;" : '') . "'><i class='fas $ic ic'></i><div class='lbl'>" . h($l) . "</div><div class='val'>$n</div><div class='sub'>$sub</div></div></a></div>"; ?>
</div>

<div class="row">
 <div class="col-xl-8 mb-3">
  <div class="card card-top"><div class="card-header d-flex flex-wrap align-items-center">
   <span class="mr-3"><b><?= ['attention' => 'Need attention', 'mis' => 'Mis-punches', 'unexpl' => 'Absent without leave', 'conflict' => 'Punched on an approved-leave day', 'ok' => 'All clear', 'notmaster' => 'Not in payroll master', 'all' => 'All staff', 'zero' => 'No punches at all', 'joiner' => 'Joined this period', 'pending' => 'Leave pending approval in ERP'][$flt] ?? 'Staff' ?></b> (<?= count($list) ?>)</span>
   <?php if (in_array($flt, ['attention', 'mis', 'all']) && $K['mis'] && !$locked): ?><form method="post" class="mr-2"><?= csrf_field() ?><input type="hidden" name="act" value="bulk"><input type="hidden" name="what" value="mis"><input type="hidden" name="month" value="<?= $ym ?>"><input type="hidden" name="flt" value="<?= h($flt) ?>">
    <button class="btn btn-sm btn-outline-primary"><i class="fas fa-magic"></i> Accept all mis-punches as present</button></form><?php endif; ?>
   <?php if (in_array($flt, ['attention', 'unexpl']) && $K['unexpl'] && !$locked): ?><form method="post" class="mr-2" data-confirm="Mark every remaining unexplained absence as LOP?"><?= csrf_field() ?><input type="hidden" name="act" value="bulk"><input type="hidden" name="what" value="absent_lop"><input type="hidden" name="month" value="<?= $ym ?>"><input type="hidden" name="flt" value="<?= h($flt) ?>">
    <button class="btn btn-sm btn-outline-danger"><i class="fas fa-user-times"></i> Confirm remaining absences as LOP</button></form><?php endif; ?>
   <input id="attSearch" class="form-control form-control-sm ml-auto" style="width:190px" placeholder="Search code / name">
  </div>
  <div class="small px-3 pt-2 legend2"><span class="dc p">P</span>present <span class="dc h">H</span>half <span class="dc m">M</span>mis-punch <span class="dc a">A</span>absent <span class="dc l">CL</span>leave <span class="dc w">W</span>off <span class="dc o">HO</span>holiday <span class="dc n">NJ</span>not joined · <b>click any day to change it</b></div>
  <div class="card-body p-0" style="max-height:64vh;overflow:auto">
  <table class="table table-sm att-grid mb-0"><thead><tr><th class="stk">Emp</th><th class="stk2">Name</th>
   <?php foreach ($dates as $d) echo "<th class='dh" . (in_array((int)date('w', strtotime($d)), $R['weekly_off']) ? ' wo' : '') . (in_array($d, $hol, true) ? ' ho' : '') . "' title='" . date('D d M', strtotime($d)) . "'>" . date('d', strtotime($d)) . '<br><small>' . substr(date('D', strtotime($d)), 0, 2) . '</small></th>'; ?>
   <th>Pres.</th><th>Leave</th><th>LOP</th><th class="paycol">Pay days</th><th></th></tr></thead><tbody>
  <?php foreach ($list as [$a, $c, $inM]): $s = $c['sum']; $cells = json_decode($a['cells'], true); $id = h($a['emp_id']); $lv = implode(' ', array_map(fn($k, $v) => "$k " . (0 + $v), array_keys($s['leave']), $s['leave'])); ?>
  <tr data-q="<?= h(strtolower($a['emp_id'] . ' ' . $a['name'])) ?>"><td class="stk"><b><?= $id ?></b></td><td class="stk2 small"><?= h($a['name']) ?>
    <?= !$inM ? ' <span class="badge badge-warning">not in payroll</span>' : '' ?><?= $s['exempt'] ? ' <span class="badge badge-info">exempt</span>' : '' ?><?= $s['N'] && $inM ? ' <span class="badge badge-success">joined ' . h(date('d M', strtotime($emp[$a['emp_id']]['doj']))) . '</span>' : '' ?></td>
   <?php foreach ($c['codes'] as $j => [$code, $cls]) echo "<td class='dc $cls" . ($inM && !$locked ? ' ed' : '') . "' data-e='$id' data-d='{$dates[$j]}' title='" . date('D d M', strtotime($dates[$j])) . ' · ' . h(str_replace('|', ' · worked ', $cells[$j] ?? '')) . "'>" . h($code) . '</td>'; ?>
   <td><?= 0 + $s['P'] ?></td><td class="small"><?= h($lv) ?></td><td class="font-weight-bold <?= $s['lop_total'] ? 'text-danger' : 'text-success' ?>"><?= 0 + $s['lop_total'] ?></td><td class="paycol font-weight-bold"><?= 0 + $s['payable'] ?></td>
   <td><?= !$inM ? '' : ($c['sum']['needs'] ? '<i class="fas fa-exclamation-circle text-danger" title="needs attention"></i>' : '<i class="fas fa-check-circle text-success"></i>') ?></td></tr>
  <?php endforeach; if (!$list) echo '<tr><td colspan="99" class="p-4 text-center"><i class="fas fa-check-circle fa-2x text-success"></i><div class="mt-2">' . ($flt === 'attention' ? '<b>Nothing needs attention.</b> Apply to payroll below.' : 'Nobody in this view.') . '</div></td></tr>'; ?>
  </tbody></table></div>
  <div class="card-footer d-flex flex-wrap align-items-center">
   <form method="post" class="mr-2" data-confirm="Write the final attendance into payroll and open the salary review for <?= h(month_label($ym)) ?>?"><?= csrf_field() ?><input type="hidden" name="act" value="apply"><input type="hidden" name="calc" value="1"><input type="hidden" name="month" value="<?= $ym ?>">
    <button class="btn btn-success btn-lg" <?= $locked ? 'disabled' : '' ?>><i class="fas fa-search-dollar"></i> Apply &amp; review salary</button></form>
   <span class="small <?= $att ? 'text-danger' : 'text-success' ?> mr-auto"><?= $att ? "$att staff still need attention – unresolved absences become LOP." : '<i class="fas fa-check"></i> All exceptions resolved.' ?></span>
   <a href="?month=<?= $ym ?>&dl=final" class="btn btn-outline-success btn-sm"><i class="fas fa-file-excel"></i> Final attendance &amp; leave sheet</a>
  </div></div>
 </div>

 <div class="col-xl-4">
  <div class="card card-top mb-3"><div class="card-header"><i class="fas fa-calendar-check text-success"></i> Leaves from ERP <span class="badge badge-light"><?= $lvCount ?></span></div><div class="card-body">
   <div class="mb-2"><?php foreach ($byType as $t => $q) echo "<span class='lvchip'><b>$t</b> " . (0 + $q) . ' d</span> '; if (!$byType) echo '<span class="small-muted">No leave days in this period yet.</span>'; ?></div>
   <?php if ($CFG['erp_leave_sql']): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="act" value="leaves_db"><input type="hidden" name="month" value="<?= $ym ?>"><button class="btn btn-sm btn-success" <?= $locked ? 'disabled' : '' ?>><i class="fas fa-database"></i> Read leaves from ERP</button></form>
   <?php else: ?><div class="alert alert-light border small py-2 mb-2"><i class="fas fa-plug"></i> <b>Automatic leave link:</b> ask the ERP developer to fill <code>erp_leave_sql</code> in config.php (Users &amp; Audit → <i>ERP leave table finder</i> shows the tables). Until then, use a leave register:</div><?php endif; ?>
   <?php if ($lurl): ?><button id="leaveFetch" class="btn btn-sm btn-outline-success" <?= $locked ? 'disabled' : '' ?>><i class="fas fa-sync"></i> Fetch ERP leave page</button><?php endif; ?>
   <form method="post" enctype="multipart/form-data" class="mt-2"><?= csrf_field() ?><input type="hidden" name="act" value="leaves_file"><input type="hidden" name="month" value="<?= $ym ?>">
    <div class="input-group input-group-sm"><div class="custom-file"><input type="file" name="file" class="custom-file-input" id="lvf" accept=".xlsx,.csv,.xls" required><label class="custom-file-label" for="lvf">Leave register (.xlsx / ERP .xls)</label></div><div class="input-group-append"><button class="btn btn-outline-secondary" <?= $locked ? 'disabled' : '' ?>>Import</button></div></div></form>
   <a class="small" href="?month=<?= $ym ?>&dl=leave_template">Download leave register template</a>
  </div></div>

  <div class="card card-top mb-3"><div class="card-header"><i class="fas fa-inbox text-primary"></i> Staff requests <span class="badge badge-<?= $requests ? 'danger' : 'light' ?>"><?= count($requests) ?></span></div><div class="card-body p-2">
   <?php foreach ($requests as $x) echo "<div class='req'><div><b>" . h($x['emp_id']) . '</b> ' . h($x['name']) . '<br><span class="small">' . date('D d M', strtotime($x['d'])) . ' · <b>' . h(EXC_CODES[$x['code']][0] ?? ($LT[$x['code']]['name'] ?? $x['code'])) . '</b> · ' . h($x['reason']) . "</span></div><form method='post' class='ml-auto text-nowrap'>" . csrf_field() .
     "<input type='hidden' name='act' value='request'><input type='hidden' name='month' value='$ym'><input type='hidden' name='id' value='{$x['id']}'><button name='decision' value='approve' class='btn btn-sm btn-success'><i class='fas fa-check'></i></button> <button name='decision' value='reject' class='btn btn-sm btn-outline-danger'><i class='fas fa-times'></i></button></form></div>";
   if (!$requests) echo '<div class="small-muted p-2">No pending mis-punch / on-duty requests. Staff can send them from <i>My Salary</i>.</div>'; ?>
  </div></div>

  <form method="post" class="card card-top mb-3"><?= csrf_field() ?><input type="hidden" name="act" value="holiday"><input type="hidden" name="month" value="<?= $ym ?>">
   <div class="card-header"><i class="fas fa-umbrella-beach text-warning"></i> Holidays (auto-found, tick to change)</div><div class="card-body p-2">
   <?php foreach ($dates as $d) { if (in_array((int)date('w', strtotime($d)), $R['weekly_off'])) continue; $on = in_array($d, $hol, true);
     echo "<label class='hol-chip" . ($on ? ' on' : '') . "'><input type='checkbox' name='hol[]' value='$d'" . ($on ? ' checked' : '') . " onchange='this.parentNode.classList.toggle(\"on\",this.checked)'> " . date('d M', strtotime($d)) . '</label>'; } ?>
   <div><button class="btn btn-sm btn-outline-warning mt-1" <?= $locked ? 'disabled' : '' ?>>Save holidays</button></div></div></form>

  <details class="card card-top mb-3"><summary class="card-header" style="cursor:pointer"><i class="fas fa-sliders-h"></i> Rules (HR) – full / half day, mis-punch, late marks</summary>
   <form method="post" class="card-body"><?= csrf_field() ?><input type="hidden" name="act" value="rules"><input type="hidden" name="month" value="<?= $ym ?>"><fieldset <?= can('rules_hr') ? '' : 'disabled' ?>><div class="form-row">
    <div class="col-6 form-group"><label class="small mb-0">Full day ≥ hours</label><input name="full_day_hours" type="number" step="0.25" class="form-control form-control-sm" value="<?= h($R['full_day_hours']) ?>"></div>
    <div class="col-6 form-group"><label class="small mb-0">Half day ≥ hours</label><input name="half_day_hours" type="number" step="0.25" class="form-control form-control-sm" value="<?= h($R['half_day_hours']) ?>"></div>
    <div class="col-6 form-group"><label class="small mb-0">Mis-punch counts as</label><select name="single_punch" class="form-control form-control-sm"><?php foreach (['present' => 'Present', 'half' => 'Half day', 'absent' => 'Absent'] as $k => $l) echo "<option value='$k'" . ($R['single_punch'] === $k ? ' selected' : '') . ">$l</option>"; ?></select></div>
    <div class="col-3 form-group"><label class="small mb-0">Late after</label><input name="late_after" class="form-control form-control-sm" placeholder="09:45" value="<?= h($R['late_after']) ?>"></div>
    <div class="col-3 form-group"><label class="small mb-0">Lates = ½ day</label><input name="lates_per_halfday" type="number" class="form-control form-control-sm" value="<?= h($R['lates_per_halfday']) ?>"></div>
    <div class="col-12 form-group"><label class="small mb-0">Weekly off</label><div><?php foreach ([1 => 'Mo', 2 => 'Tu', 3 => 'We', 4 => 'Th', 5 => 'Fr', 6 => 'Sa', 0 => 'Su'] as $k => $l) echo "<label class='mr-2 small'><input type='checkbox' name='weekly_off[]' value='$k'" . (in_array($k, $R['weekly_off']) ? ' checked' : '') . "> $l</label>"; ?></div></div>
   </div><button class="btn btn-sm btn-outline-primary">Save &amp; re-apply</button></fieldset></form></details>

  <?php $ex = array_filter($list ?: [], fn($x) => $x[2]); if (in_array($flt, ['zero'])): ?>
  <form method="post" class="card card-top mb-3"><?= csrf_field() ?><input type="hidden" name="act" value="exempt"><input type="hidden" name="month" value="<?= $ym ?>"><div class="card-header">Biometric-exempt (VC, Registrar, Deans…)</div><div class="card-body p-2">
   <?php foreach ($ex as [$a]) echo "<label class='d-block small'><input type='hidden' name='ex[" . h($a['emp_id']) . "]' value='0'><input type='checkbox' name='ex[" . h($a['emp_id']) . "]' value='1'" . ($emp[$a['emp_id']]['att_exempt'] ? ' checked' : '') . '> ' . h($a['emp_id'] . ' – ' . $a['name']) . '</label>'; ?>
   <button class="btn btn-sm btn-plum mt-2">Save exempt list</button></div></form>
  <?php else: ?><a href="?month=<?= $ym ?>&flt=zero" class="small d-block mb-2"><i class="fas fa-user-slash"></i> <?= $K['zero'] ?> staff with no punches at all → mark biometric-exempt</a><?php endif; ?>
  <?php if ($K['notmaster']): ?><a href="?month=<?= $ym ?>&dl=missing" class="small d-block mb-2"><i class="fas fa-user-plus"></i> <?= $K['notmaster'] ?> ERP staff not in payroll → download as master template</a><?php endif; ?>
  <form method="post" enctype="multipart/form-data" class="small"><?= csrf_field() ?><input type="hidden" name="act" value="upload"><input type="hidden" name="month" value="<?= $ym ?>"><label class="mb-0">Or upload ERP attendance .xls:</label> <input type="file" name="file" accept=".xls,.htm,.html" onchange="this.form.submit()" <?= $locked ? 'disabled' : '' ?>></form>
 </div>
</div>

<!-- day pop-up -->
<div id="dayPop" class="daypop"><div class="dp-h"><b id="dpT"></b><a href="#" id="dpX">&times;</a></div><div class="dp-raw small-muted" id="dpR"></div>
 <div class="dp-g"><?php foreach (EXC_CODES as $k => [$l, $cl]) echo "<button data-c='$k' class='dpb $cl'>" . h($k) . '<small>' . h($l) . '</small></button>';
   foreach ($LT as $k => $l) echo "<button data-c='$k' class='dpb " . ($l['paid'] ? 'l' : 'a') . "'>" . h($k) . '<small>' . h($l['name']) . '</small></button>';
   foreach (['CL', 'ML'] as $k) if (isset($LT[$k])) echo "<button data-c='$k/2' class='dpb l'>½ $k<small>half-day $k</small></button>"; ?>
   <button data-c="CLEAR" class="dpb w">↺<small>back to ERP data</small></button></div>
 <input id="dpReason" class="form-control form-control-sm mt-2" placeholder="Reason (optional) – e.g. machine down, official visit"></div>
<?php endif;
page_foot('var ERP_URL=' . json_encode($url) . ', LEAVE_URL=' . json_encode($lurl) . ', CSRF=' . json_encode(csrf()) . ', MONTH=' . json_encode($ym) . ', FLT=' . json_encode($flt) . ';' . <<<'JS'
function post(data){var fd=new FormData(); fd.append('_csrf',CSRF); fd.append('month',MONTH); for(var k in data) fd.append(k,data[k]); return fetch('attendance_erp.php?month='+MONTH,{method:'POST',body:fd,credentials:'same-origin'});}
$('#syncBtn').on('click',function(){var b=$(this).prop('disabled',true), m=$('#syncMsg').html('<i class="fas fa-spinner fa-spin"></i> Reading biometric attendance from the ERP…');
  fetch(ERP_URL,{credentials:'same-origin'}).then(function(r){if(!r.ok) throw new Error('ERP answered '+r.status); return r.text();}).then(function(t){
    if(t.indexOf('<tbody')<0) throw new Error('The ERP did not return the attendance table – is the ERP logged in in this browser?');
    m.html('<i class="fas fa-spinner fa-spin"></i> '+Math.round(t.length/1024)+' KB received – matching leaves, holidays, joiners…'); return post({act:'ingest',html:t});
  }).then(function(){ if(!LEAVE_URL) return; return fetch(LEAVE_URL,{credentials:'same-origin'}).then(function(r){return r.text()}).then(function(t){return post({act:'leaves_html',html:t})}); })
    .then(function(){location.href='attendance_erp.php?month='+MONTH+'&flt=attention';})
    .catch(function(e){b.prop('disabled',false); m.html('<span class="text-warning"><i class="fas fa-exclamation-triangle"></i> '+e.message+'</span> – open payroll from inside the ERP, or upload the ERP attendance .xls.');});
});
$('#leaveFetch').on('click',function(){var b=$(this).prop('disabled',true); fetch(LEAVE_URL,{credentials:'same-origin'}).then(function(r){return r.text()}).then(function(t){return post({act:'leaves_html',html:t})}).then(function(){location.reload()});});
var pop=$('#dayPop'), cur=null;
$('.att-grid').on('click','td.ed',function(e){cur=$(this); var r=this.getBoundingClientRect(); $('#dpT').text(cur.data('e')+' · '+cur.attr('title').split(' · ')[0]); $('#dpR').text(cur.attr('title').split(' · ').slice(1).join(' · ')||'no punch');
  pop.css({top:Math.min(window.innerHeight-330,r.bottom+6)+window.scrollY, left:Math.min(window.innerWidth-440,Math.max(8,r.left-180))}).addClass('on'); $('#dpReason').val('');});
$('#dpX').on('click',function(e){e.preventDefault(); pop.removeClass('on');});
$('.dpb').on('click',function(){var b=$(this); pop.find('.dpb').prop('disabled',true); post({act:'exc',ajax:1,emp:cur.data('e'),d:cur.data('d'),code:b.data('c'),reason:$('#dpReason').val()})
  .then(function(r){return r.json()}).then(function(j){ if(j.error){alert(j.error); pop.find('.dpb').prop('disabled',false); return;} sessionStorage.setItem('attScroll',$('.att-grid').parent().scrollTop()); location.reload(); });});
$(function(){var s=sessionStorage.getItem('attScroll'); if(s){$('.att-grid').parent().scrollTop(+s); sessionStorage.removeItem('attScroll');}});
$('#attSearch').on('input',function(){var q=this.value.toLowerCase(); $('.att-grid tbody tr').each(function(){$(this).toggle(!q||($(this).data('q')||'').indexOf(q)>=0);});});
$('.custom-file-input').on('change',function(){$(this).next('.custom-file-label').text(this.files[0]?this.files[0].name:'');});
JS);
