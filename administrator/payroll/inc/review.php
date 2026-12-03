<?php
/* =====================================================================================================
 * PRE-RUN REVIEW  – the "check once, then confirm" window shown before the final salary sheet.
 *   preview_payroll()   dry run of the whole month (nothing is written), with optional HR edits overlaid
 *   review_checks()     pre-flight checks + readiness score
 *   variance_reasons()  plain-language reason for every change vs last month
 *   review_confirm()    saves edits (audited before → after), generates the final sheet, stamps a fingerprint
 *   review_status()     confirmed? and did any input change after confirmation (drift guard)?
 * ===================================================================================================== */

const REVIEW_FIELDS = [
    'lop_days' => 'LOP days', 'arrears' => 'Arrears', 'other_earnings' => 'Other earnings', 'salary_adv' => 'Salary advance',
    'short_ded' => 'Short / excess recovery', 'other_deductions' => 'Other deductions', 'tds_override' => 'TDS (manual)', 'pay_hold' => 'Hold payment',
];
const REVIEW_CHECKLIST = [
    'attendance' => 'Attendance & leaves cross-checked (ERP punches, mis-punches, CL / ML / OD)',
    'one_time'   => 'One-time items checked (arrears, advances, recoveries, manual TDS)',
    'people'     => 'New joiners, exits and salary-structure changes checked',
    'rules'      => 'This month\'s rules are right (PF cap, PT, TDS regime, holidays)',
];

/** Fingerprint of every input that can change a salary. Any change after confirmation is detected. */
function review_inputs_hash(string $ym): string {
    $strip = fn(array $rs) => array_map(function ($r) { unset($r['updated_at']); return array_map(fn($v) => is_numeric($v) ? (float)$v : $v, $r); }, $rs);
    $emps = $strip(rows('SELECT emp_id, name, school, department, doj, gender, pan, bank_ac, ifsc, tax_regime, pf_applicable, pt_applicable, status FROM ' . T('employees') . " WHERE status='Active' ORDER BY emp_id"));
    $st = $strip(rows('SELECT * FROM ' . T('structure') . ' ORDER BY emp_id'));
    $att = $strip(rows('SELECT * FROM ' . T('attendance') . ' WHERE month=? ORDER BY emp_id', [$ym]));
    $R = rules(); ksort($R);
    return hash('sha256', json_encode([$ym, $emps, $st, $att, $R]));
}
function fp_short(string $h): string { return strtoupper(substr($h, 0, 4) . '-' . substr($h, 4, 4) . '-' . substr($h, 8, 4)); }

function review_status(string $ym): array {
    $last = row('SELECT * FROM ' . T('confirms') . ' WHERE month=? ORDER BY id DESC LIMIT 1', [$ym]);
    $run = row('SELECT status FROM ' . T('runs') . ' WHERE month=?', [$ym]);
    $frozen = $run && in_array($run['status'], ['locked', 'paid'], true);
    $drift = $last && !$frozen && !hash_equals($last['fingerprint'], review_inputs_hash($ym));
    return ['last' => $last, 'confirmed' => (bool)$last, 'drift' => $drift, 'versions' => (int)val('SELECT COUNT(*) FROM ' . T('confirms') . ' WHERE month=?', [$ym])];
}

/** Put HR's edits on top of an attendance row (a missing row starts as full attendance). */
function review_overlay(?array $att, array $ed, string $ym, array $R): array {
    $days = (int)($att['days_in_month'] ?? 0) ?: days_in($ym, $R);
    $a = $att ?: ['days_in_month' => $days, 'present_days' => $days, 'paid_leaves' => 0, 'holidays' => 0, 'lop_days' => 0, 'pending_leaves' => 0, 'arrears' => 0,
                  'other_earnings' => 0, 'salary_adv' => 0, 'short_ded' => 0, 'other_deductions' => 0, 'accs' => 0, 'tds_override' => null, 'pay_hold' => 0, 'remarks' => 'Added in pre-run review'];
    foreach ($ed as $f => $v) {
        if (!isset(REVIEW_FIELDS[$f])) continue;
        if ($f === 'tds_override') { $a[$f] = ($v === '' || $v === null) ? null : max(0, round((float)$v)); continue; }
        if ($f === 'pay_hold') { $a[$f] = (int)!!$v; continue; }
        $v = max(0, round((float)$v, 2));
        if ($f === 'lop_days') {
            $v = min($v, $days); $old = (float)$a['lop_days']; $a['lop_days'] = $v;
            // keep Present + Leave + Holiday + LOP = days: the change in LOP comes out of / goes back to present days
            $a['present_days'] = max(0, (float)$a['present_days'] - ($v - $old));
            $a['pending_leaves'] = 0;
        } else $a[$f] = $v;
    }
    return $a;
}

/** Why did net pay change vs last month? Short, plain reasons. */
function variance_reasons(?array $c, ?array $pc, ?array $emp, string $ym): array {
    if (!$c) return [];
    if (!$pc) return [!empty($emp['doj']) && substr($emp['doj'], 0, 7) === $ym ? 'New joiner this month' : 'No salary last month'];
    $r = []; $m = fn($v) => '₹' . inr($v, 0);
    if ((float)$c['full_gross'] != (float)($pc['full_gross'] ?? 0)) $r[] = 'Salary structure ' . $m($pc['full_gross'] ?? 0) . ' → ' . $m($c['full_gross']);
    if ((float)$c['lop_days'] != (float)($pc['lop_days'] ?? 0)) $r[] = 'LOP ' . (0 + ($pc['lop_days'] ?? 0)) . ' → ' . (0 + $c['lop_days']) . ' days';
    foreach (['arrears' => 'Arrears', 'other_earnings' => 'Other earnings'] as $k => $l) {
        $a = (float)($c['earnings'][$k] ?? 0); $b = (float)($pc['earnings'][$k] ?? 0);
        if ($a != $b) $r[] = $a && !$b ? "$l " . $m($a) . ' added' : (!$a ? "Last month's $l " . $m($b) . ' not repeated' : "$l " . $m($b) . ' → ' . $m($a));
    }
    foreach (['tds' => 'TDS', 'pf' => 'PF', 'pt' => 'PT', 'salary_adv' => 'Advance recovery', 'short_ded' => 'Short recovery', 'other_deductions' => 'Other deductions', 'accs' => 'ACCS'] as $k => $l) {
        $a = (float)($c['deductions'][$k] ?? 0); $b = (float)($pc['deductions'][$k] ?? 0);
        if (abs($a - $b) >= 1) $r[] = "$l " . $m($b) . ' → ' . $m($a);
    }
    if (!$r && (int)$c['days'] !== (int)($pc['days'] ?? 0) && $c['lop_days'] > 0) $r[] = "Month has {$c['days']} days (last month " . ($pc['days'] ?? '?') . ')';
    return $r ?: ['No change in inputs'];
}

/** Dry run of the whole month. Nothing is written. $edits = [emp_id => [field => value]] */
function preview_payroll(string $ym, array $edits = []): array {
    $R = rules(); $prevYm = date('Y-m', strtotime($ym . '-01 -1 month'));
    $emps = rows('SELECT * FROM ' . T('employees') . " WHERE status='Active' ORDER BY school, emp_id");
    $sts = []; foreach (rows('SELECT * FROM ' . T('structure')) as $s) $sts[$s['emp_id']] = $s;
    $atts = []; foreach (rows('SELECT * FROM ' . T('attendance') . ' WHERE month=?', [$ym]) as $a) $atts[$a['emp_id']] = $a;
    $prev = []; foreach (rows('SELECT emp_id, net, data FROM ' . T('lines') . ' WHERE month=?', [$prevYm]) as $p) $prev[$p['emp_id']] = ['net' => (float)$p['net'], 'c' => json_decode($p['data'], true)];
    $fyStart = (substr($ym, 5, 2) >= '04' ? substr($ym, 0, 4) : (string)((int)substr($ym, 0, 4) - 1)) . '-04';
    $prior = []; foreach (rows('SELECT emp_id, month, gross, data FROM ' . T('lines') . ' WHERE month>=? AND month<?', [$fyStart, $ym]) as $p) {
        $d = json_decode($p['data'], true); $prior[$p['emp_id']][$p['month']] = ['gross' => (float)$p['gross'], 'tds' => (float)($d['deductions']['tds'] ?? 0)]; }
    $GLOBALS['__pr_ym'] = $ym;
    $out = []; $T = ['n' => 0, 'gross' => 0, 'ded' => 0, 'net' => 0, 'pf' => 0, 'pt' => 0, 'tds' => 0, 'erpf' => 0, 'lop' => 0, 'lop_amt' => 0, 'hold_n' => 0, 'hold_amt' => 0, 'red' => 0, 'amber' => 0, 'one_time' => 0, 'recover' => 0];
    $bySchool = []; $bankSeen = [];
    foreach ($emps as $e) {
        $id = $e['emp_id']; $st = $sts[$id] ?? null; $orig = $atts[$id] ?? null;
        $att = isset($edits[$id]) ? review_overlay($orig, $edits[$id], $ym, $R) : $orig;
        $c = $st ? compute_salary($e, $st, $att, $ym, $R, $prior[$id] ?? []) : null;
        $fl = validate_line($e, $st, $att, $c, isset($prev[$id]) ? ['net' => $prev[$id]['net']] : null, $R);
        $ac = preg_replace('/\D/', '', (string)$e['bank_ac']); if ($ac !== '') $bankSeen[$ac][] = $id;
        $hold = (int)($att['pay_hold'] ?? 0);
        if ($hold) $fl[] = ['warning', 'ON_HOLD', 'Payment on hold – excluded from the bank file until released'];
        $pn = $prev[$id]['net'] ?? null; $net = $c['net'] ?? 0;
        $out[$id] = [
            'id' => $id, 'name' => $e['name'], 'school' => (string)$e['school'], 'dept' => (string)$e['department'], 'desig' => (string)$e['designation'], 'cat' => (string)($e['staff_category'] ?? ''),
            'has_att' => (bool)$orig, 'days' => $c['days'] ?? 0, 'paid_days' => $c['payable_days'] ?? 0, 'lop_days' => (float)($att['lop_days'] ?? 0),
            'present' => (float)($att['present_days'] ?? 0), 'leave' => (float)($att['paid_leaves'] ?? 0), 'off' => (float)($att['holidays'] ?? 0),
            'full_gross' => $c['full_gross'] ?? 0, 'gross' => $c['gross'] ?? 0, 'lop_amt' => $c['lop_amount'] ?? 0,
            'arrears' => (float)($att['arrears'] ?? 0), 'other_earnings' => (float)($att['other_earnings'] ?? 0), 'salary_adv' => (float)($att['salary_adv'] ?? 0),
            'short_ded' => (float)($att['short_ded'] ?? 0), 'other_deductions' => (float)($att['other_deductions'] ?? 0), 'accs' => (float)($att['accs'] ?? 0),
            'tds_override' => isset($att['tds_override']) && $att['tds_override'] !== null && $att['tds_override'] !== '' ? (float)$att['tds_override'] : null,
            'tds' => $c['deductions']['tds'] ?? 0, 'tds_src' => $c['tds_calc']['source'] ?? '', 'pf' => $c['deductions']['pf'] ?? 0, 'pt' => $c['deductions']['pt'] ?? 0,
            'ded' => $c['total_ded'] ?? 0, 'net' => $net, 'prev_net' => $pn, 'delta' => $pn !== null ? $net - $pn : null,
            'delta_pct' => $pn ? round(($net - $pn) / $pn * 100, 1) : null, 'why' => variance_reasons($c, $prev[$id]['c'] ?? null, $e, $ym),
            'flags' => $fl, 'hold' => $hold, 'remarks' => (string)($att['remarks'] ?? ''), 'edited' => isset($edits[$id]),
            'new' => !empty($e['doj']) && substr($e['doj'], 0, 7) === $ym,
        ];
        foreach ($fl as $f) $f[0] === 'danger' ? $T['red']++ : ($f[1] === 'ON_HOLD' ? null : $T['amber']++);
        if ($c) {
            $T['n']++; $T['gross'] += $c['gross']; $T['ded'] += $c['total_ded']; $T['net'] += $c['net']; $T['pf'] += $c['deductions']['pf']; $T['pt'] += $c['deductions']['pt'];
            $T['tds'] += $c['deductions']['tds']; $T['erpf'] += $c['employer_pf']; $T['lop'] += $c['lop_days']; $T['lop_amt'] += $c['lop_amount'];
            $T['one_time'] += $c['earnings']['arrears'] + $c['earnings']['other_earnings'];
            $T['recover'] += $c['deductions']['salary_adv'] + $c['deductions']['short_ded'] + $c['deductions']['other_deductions'] + $c['deductions']['accs'];
            if ($hold) { $T['hold_n']++; $T['hold_amt'] += $c['net']; }
            $s = $e['school'] ?: '—'; $bySchool[$s]['n'] = ($bySchool[$s]['n'] ?? 0) + 1; $bySchool[$s]['net'] = ($bySchool[$s]['net'] ?? 0) + $c['net'];
            $bySchool[$s]['prev'] = ($bySchool[$s]['prev'] ?? 0) + ($pn ?? 0);
        }
    }
    $dups = array_values(array_filter($bankSeen, fn($ids) => count($ids) > 1));
    uasort($bySchool, fn($a, $b) => $b['net'] <=> $a['net']);
    $prevT = row('SELECT COUNT(*) n, SUM(gross) gross, SUM(deductions) ded, SUM(net) net FROM ' . T('lines') . ' WHERE month=? AND net>0', [$prevYm]);
    return ['month' => $ym, 'label' => month_label($ym), 'prev_label' => month_label($prevYm), 'rows' => array_values($out), 'totals' => $T,
            'prev' => $prevT && $prevT['n'] ? array_map('floatval', $prevT) : null, 'schools' => $bySchool, 'dup_bank' => $dups,
            'orphans' => array_values(array_diff(array_keys($atts), array_column($emps, 'emp_id')))];
}

/** Pre-flight checks with a readiness score. status: ok | warn | fail | info */
function review_checks(string $ym, array $P): array {
    $R = rules(); $cnt = function (array $codes) use ($P) { $n = []; foreach ($P['rows'] as $r) foreach ($r['flags'] as $f) if (in_array($f[1], $codes, true)) { $n[$r['id']] = 1; } return count($n); };
    $meta = row('SELECT * FROM ' . T('att_meta') . ' WHERE month=?', [$ym]);
    $needs = 0; foreach (rows('SELECT summary FROM ' . T('att_days') . ' WHERE month=?', [$ym]) as $a) { $s = json_decode($a['summary'], true); if (!empty($s['sum']['needs'])) $needs++; }
    $pendReq = (int)val('SELECT COUNT(*) FROM ' . T('att_exc') . " WHERE month=? AND status='requested'", [$ym]);
    $lastExc = val('SELECT MAX(COALESCE(decided_at, created_at)) FROM ' . T('att_exc') . ' WHERE month=?', [$ym]);
    $c = [];
    $c[] = $meta ? ['ok', 'ERP attendance synced', 'Punches & leaves read on ' . date('d M, H:i', strtotime($meta['fetched_at'])), 'attendance_erp.php']
                 : ((int)val('SELECT COUNT(*) FROM ' . T('attendance') . ' WHERE month=?', [$ym]) ? ['info', 'Attendance from Excel upload', 'ERP sync not used this month', 'upload.php'] : ['fail', 'No attendance yet', 'Sync from ERP or upload attendance', 'attendance_erp.php']);
    if ($meta) {
        $stale = !$meta['applied_at'] || $meta['applied_at'] < $meta['fetched_at'] || ($lastExc && $meta['applied_at'] < $lastExc);
        $c[] = $stale ? ['warn', 'Attendance not re-applied', 'Changes were made on the Attendance Desk after the last apply', 'attendance_erp.php'] : ['ok', 'Final attendance applied', 'Applied ' . date('d M, H:i', strtotime($meta['applied_at'])), 'attendance_erp.php'];
        $c[] = $needs ? ['warn', "$needs staff with open attendance exceptions", 'Unexplained absences are counted as LOP', 'attendance_erp.php?flt=attention'] : ['ok', 'No open attendance exceptions', 'Every absence is explained', 'attendance_erp.php'];
    }
    $c[] = $pendReq ? ['warn', "$pendReq staff request(s) waiting", 'Mis-punch / on-duty requests not yet decided', 'attendance_erp.php'] : ['ok', 'No pending staff requests', 'All mis-punch requests decided', 'attendance_erp.php'];
    foreach ([[['NO_STRUCTURE'], 'without salary structure', 'fail', 'employees.php'], [['NO_ATTENDANCE'], 'without attendance (paid full month)', 'fail', 'attendance_erp.php'],
              [['NEG_NET', 'NEG_SPECIAL'], 'with zero / negative pay', 'fail', ''], [['NO_BANK', 'BAD_IFSC'], 'with missing bank / IFSC (will be held)', 'fail', 'employees.php'],
              [['NO_PAN'], 'without valid PAN', 'warn', 'employees.php'], [['VARIANCE'], 'with net change above ' . $R['variance_alert_pct'] . '%', 'warn', ''],
              [['PENDING_LEAVE'], 'with leave pending approval', 'warn', 'attendance_erp.php'], [['DAYS_MISMATCH'], 'with day-count mismatch', 'warn', '']] as [$codes, $txt, $lvl, $lnk]) {
        $n = $cnt($codes); $c[] = $n ? [$lvl, "$n staff $txt", implode(', ', $codes), $lnk] : ['ok', 'No staff ' . preg_replace('/ \(.*\)$/', '', $txt), 'Checked', $lnk];
    }
    $c[] = $P['dup_bank'] ? ['fail', count($P['dup_bank']) . ' bank account(s) shared by 2+ staff', implode(' · ', array_map(fn($g) => implode(' & ', $g), $P['dup_bank'])), 'employees.php'] : ['ok', 'No duplicate bank accounts', 'Every account is unique', ''];
    if ($P['orphans']) $c[] = ['warn', count($P['orphans']) . ' attendance row(s) with no employee master', implode(', ', array_slice($P['orphans'], 0, 8)), 'employees.php'];
    $new = count(array_filter($P['rows'], fn($r) => $r['new'])); if ($new) $c[] = ['info', "$new new joiner(s) this month", 'Pay starts from date of joining', ''];
    if ($P['totals']['hold_n']) $c[] = ['info', $P['totals']['hold_n'] . ' payment(s) on hold', '₹' . inr($P['totals']['hold_amt'], 0) . ' kept out of the bank file', ''];
    // rules changed since last month's run
    $prevRun = row('SELECT rules_snapshot FROM ' . T('runs') . ' WHERE month=?', [date('Y-m', strtotime($ym . '-01 -1 month'))]);
    if ($prevRun && $prevRun['rules_snapshot']) {
        $old = json_decode($prevRun['rules_snapshot'], true) ?: []; $chg = [];
        foreach ($R as $k => $v) if (array_key_exists($k, $old) && json_encode($old[$k]) !== json_encode($v)) $chg[] = $k;
        $c[] = $chg ? ['info', count($chg) . ' rule(s) changed since last month', implode(', ', array_slice($chg, 0, 6)), 'rules.php'] : ['ok', 'Rules same as last month', 'No rule changes', 'rules.php'];
    }
    $fail = count(array_filter($c, fn($x) => $x[0] === 'fail')); $warn = count(array_filter($c, fn($x) => $x[0] === 'warn'));
    return ['items' => array_map(fn($x) => ['s' => $x[0], 't' => $x[1], 'd' => $x[2], 'link' => $x[3]], $c), 'score' => max(0, 100 - 15 * $fail - 5 * $warn), 'fail' => $fail, 'warn' => $warn];
}

/** What changed since last month (people & structure). */
function review_changes(string $ym, array $P): array {
    $prevYm = date('Y-m', strtotime($ym . '-01 -1 month'));
    $prevIds = array_column(rows('SELECT emp_id FROM ' . T('lines') . ' WHERE month=?', [$prevYm]), 'emp_id');
    $now = array_column($P['rows'], 'id'); $out = ['joiners' => [], 'leavers' => [], 'structure' => []];
    if (!$prevIds) return $out;
    foreach ($P['rows'] as $r) if (!in_array($r['id'], $prevIds, true)) $out['joiners'][] = $r['id'] . ' ' . $r['name'];
    foreach (array_diff($prevIds, $now) as $id) $out['leavers'][] = $id . ' ' . (val('SELECT name FROM ' . T('employees') . ' WHERE emp_id=?', [$id]) ?? '');
    foreach ($P['rows'] as $r) foreach ($r['why'] as $w) if (str_starts_with($w, 'Salary structure')) $out['structure'][] = $r['id'] . ' ' . $r['name'] . ': ' . substr($w, 17);
    return $out;
}

/** Everything the pop-up needs, in one array. */
function review_payload(string $ym, array $edits = []): array {
    $P = preview_payroll($ym, $edits); $S = review_status($ym);
    $run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]); $R = rules();
    $meta = row('SELECT fetched_at, applied_at, source FROM ' . T('att_meta') . ' WHERE month=?', [$ym]);
    return $P + ['checks' => review_checks($ym, $P), 'changes' => review_changes($ym, $P), 'run' => $run ? ['status' => $run['status'], 'calculated_at' => $run['calculated_at'], 'calculated_by' => $run['calculated_by']] : null,
        'status' => ['confirmed' => $S['confirmed'], 'drift' => $S['drift'], 'versions' => $S['versions'], 'last' => $S['last'] ? ['by' => $S['last']['user_id'], 'at' => $S['last']['ts'], 'fp' => fp_short($S['last']['fingerprint']), 'edits' => count(json_decode($S['last']['edits'], true) ?: [])] : null],
        'rules' => ['Days basis' => $R['days_basis'] === 'fixed30' ? 'Fixed 30 days' : 'Calendar days', 'Structure' => $R['structure_mode'] === 'formula' ? 'ADYPU formula (Basic 50%, HRA 50% of Basic …)' : 'Fixed components',
                    'PF' => $R['pf_enabled'] ? $R['pf_rate'] . '% of Basic, cap ₹' . inr($R['pf_cap_amount'], 0) : 'Off', 'Professional Tax' => $R['pt_enabled'] ? 'Maharashtra slab' . (!empty($R['pt_february_on']) ? ', ₹300 in February' : '') : 'Off',
                    'TDS' => $R['tds_mode'] === 'auto' ? 'Auto FY projection (' . $R['fy_label'] . ')' : 'Manual / Excel', 'Weekly off' => implode(' & ', array_map(fn($d) => ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][$d], (array)($R['weekly_off'] ?? [0, 6]))),
                    'Variance alert' => $R['variance_alert_pct'] . '%'],
        'sources' => ['Attendance' => $meta ? 'ERP · synced ' . date('d M H:i', strtotime($meta['fetched_at'])) . ($meta['applied_at'] ? ' · applied ' . date('d M H:i', strtotime($meta['applied_at'])) : ' · not applied') : 'Excel upload',
                      'Leaves (ERP)' => (int)val('SELECT COUNT(*) FROM ' . T('leaves') . " WHERE status='Approved' AND from_date<=? AND to_date>=?", [date('Y-m-t', strtotime($ym . '-01')), date('Y-m-01', strtotime($ym . '-01 -1 month'))]) . ' approved leave records',
                      'HR corrections' => (int)val('SELECT COUNT(*) FROM ' . T('att_exc') . " WHERE month=? AND status='approved'", [$ym]) . ' day corrections',
                      'Fingerprint now' => fp_short(review_inputs_hash($ym))],
        'checklist' => REVIEW_CHECKLIST, 'fields' => REVIEW_FIELDS];
}

/** Save the edits (audited), generate the final salary sheet, stamp the confirmation. */
function review_confirm(string $ym, array $edits, array $ticks, string $note, array $u): array {
    $run = row('SELECT status FROM ' . T('runs') . ' WHERE month=?', [$ym]);
    if ($run && in_array($run['status'], ['locked', 'paid'], true)) throw new RuntimeException(month_label($ym) . ' is locked.');
    foreach (REVIEW_CHECKLIST as $k => $t) if (empty($ticks[$k])) throw new RuntimeException('Please tick: ' . $t);
    $R = rules(); $log = [];
    db()->beginTransaction();
    foreach ($edits as $id => $ed) {
        $why = mb_substr(trim((string)($ed['_why'] ?? '')), 0, 120); unset($ed['_why']);
        if (!row('SELECT 1 FROM ' . T('employees') . ' WHERE emp_id=?', [$id])) continue;
        $before = row('SELECT * FROM ' . T('attendance') . ' WHERE month=? AND emp_id=?', [$ym, $id]);
        $after = review_overlay($before, $ed, $ym, $R); $diff = [];
        foreach (array_merge(array_keys(REVIEW_FIELDS), ['present_days']) as $f) {
            $b = $before[$f] ?? ($f === 'tds_override' ? null : 0); $a = $after[$f] ?? null;
            if ((string)($b === null ? '' : 0 + $b) !== (string)($a === null ? '' : 0 + $a)) $diff[$f] = [$b === null ? null : 0 + $b, $a === null ? null : 0 + $a];
        }
        if (!$diff) continue;
        $cols = ['days_in_month', 'present_days', 'paid_leaves', 'holidays', 'lop_days', 'pending_leaves', 'arrears', 'other_earnings', 'salary_adv', 'short_ded', 'other_deductions', 'accs', 'tds_override', 'pay_hold'];
        $vals = array_map(fn($c) => $after[$c] ?? ($c === 'tds_override' ? null : 0), $cols);
        if ($before) q('UPDATE ' . T('attendance') . ' SET ' . implode('=?, ', $cols) . '=? WHERE month=? AND emp_id=?', array_merge($vals, [$ym, $id]));
        else q('INSERT INTO ' . T('attendance') . ' (' . implode(', ', $cols) . ', remarks, month, emp_id) VALUES (' . str_repeat('?,', count($cols)) . '?,?,?)', array_merge($vals, [$after['remarks'], $ym, $id]));
        $log[$id] = ['diff' => $diff, 'why' => $why];
        audit('review_edit', "$id: " . implode('; ', array_map(fn($f, $d) => (REVIEW_FIELDS[$f] ?? $f) . ' ' . ($d[0] ?? 'auto') . ' → ' . ($d[1] ?? 'auto'), array_keys($diff), $diff)) . ($why ? " ($why)" : ''), $ym);
    }
    db()->commit();
    $t = run_payroll($ym, $u['emp_id']);
    $fp = review_inputs_hash($ym);
    q('INSERT INTO ' . T('confirms') . ' (month, ts, user_id, fingerprint, edits, checklist, note, totals) VALUES (?,?,?,?,?,?,?,?)',
      [$ym, date('Y-m-d H:i:s'), $u['emp_id'], $fp, json_encode($log), json_encode(array_keys(array_filter($ticks))), mb_substr($note, 0, 250), json_encode($t)]);
    audit('review_confirm', count($log) . ' change(s), ' . $t['employees'] . ' salaries, net ₹' . inr($t['net'], 0) . ', fingerprint ' . fp_short($fp) . ($note ? " – $note" : ''), $ym);
    return $t + ['fingerprint' => fp_short($fp), 'changes' => count($log), 'log' => $log];
}
