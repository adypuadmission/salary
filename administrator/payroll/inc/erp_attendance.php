<?php
/* ERP biometric attendance (Employee Attendance → Monthly Attendance & Leaves → Excel)
 * The export is an HTML table: Sr. No | Employee Name | Employee Code | one column per date (25th → 24th).
 * A day cell is either "--" (no punch) or "09:35AM : 05:38PM<br>8 : 3" (in : out, hours : minutes worked). */

/** Parse the export → ['dates' => ['2026-09-25', …], 'rows' => [['code','name',[cells…]], …]] */
function erp_att_parse(string $html): array {
    $l = strtolower($html);
    $th = strpos($l, '<thead'); $te = strpos($l, '</thead'); $tb = strpos($l, '<tbody');
    if ($th === false || $tb === false) throw new RuntimeException('This is not the ERP "Monthly Employee Attendance" export (no attendance table found).');
    $cell = fn($c) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', '|', $c)), ENT_QUOTES, 'UTF-8')));
    preg_match_all('#<t[dh][^>]*>(.*?)</t[dh]>#si', substr($html, $th, $te - $th), $m);
    $hdr = array_map($cell, $m[1]); $dates = []; $first = null;
    foreach ($hdr as $i => $h) if (preg_match('#(\d{2})/(\d{2})/(\d{4})#', $h, $d)) { $first ??= $i; $dates[] = "$d[3]-$d[2]-$d[1]"; }
    if (!$dates) throw new RuntimeException('No date columns found in the attendance export.');
    $ci = null; foreach ($hdr as $i => $h) if (stripos($h, 'code') !== false) $ci = $i;
    $ni = null; foreach ($hdr as $i => $h) if (stripos($h, 'name') !== false) $ni = $i;
    preg_match_all('#<tr[^>]*>(.*?)</tr>#si', substr($html, $tb), $trs); $rows = [];
    foreach ($trs[1] as $tr) {
        preg_match_all('#<td[^>]*>(.*?)</td>#si', $tr, $td); $c = array_map($cell, $td[1]);
        if (count($c) < $first + count($dates)) continue;
        $code = strtoupper(trim($c[$ci ?? 2])); if ($code === '') continue;
        $rows[] = [$code, preg_replace('/\s+/', ' ', $c[$ni ?? 1]), array_slice($c, $first, count($dates))];
    }
    return ['dates' => $dates, 'rows' => $rows];
}

/** Hours worked from a cell ("in : out|h : m") → float hours, 0 for single punch, null for no punch. */
function erp_att_hours(string $c): ?float {
    if (!preg_match('/(\d{1,2}):(\d{2})\s*([AP]M)\s*:\s*(\d{1,2}):(\d{2})\s*([AP]M)/i', $c, $t)) return null;
    if (preg_match('/\|\s*(\d+)\s*:\s*(\d+)/', $c, $hm)) return (int)$hm[1] + (int)$hm[2] / 60;
    $mins = fn($h, $m, $ap) => ((int)$h % 12 + (strtoupper($ap) === 'PM' ? 12 : 0)) * 60 + (int)$m;
    return max(0, ($mins($t[4], $t[5], $t[6]) - $mins($t[1], $t[2], $t[3])) / 60);
}

/** Weekdays where almost nobody punched → likely holidays. */
function erp_att_detect_holidays(array $p, array $R): array {
    $n = count($p['rows']); $out = [];
    if (!$n) return [];
    foreach ($p['dates'] as $j => $d) {
        if (in_array((int)date('w', strtotime($d)), $R['weekly_off'])) continue;
        $present = 0; foreach ($p['rows'] as $r) if (erp_att_hours($r[2][$j] ?? '') !== null) $present++;
        if ($present / $n * 100 < $R['holiday_detect_pct']) $out[] = $d;
    }
    return $out;
}
function erp_att_intime(string $c): ?int { return preg_match('/(\d{1,2}):(\d{2})\s*([AP]M)/i', $c, $t) ? ((int)$t[1] % 12 + (strtoupper($t[3]) === 'PM' ? 12 : 0)) * 60 + (int)$t[2] : null; }
function leave_types(): array { $o = []; foreach (rules()['leave_types'] as $l) $o[strtoupper($l['code'])] = $l; return $o; }

/** Exception codes HR can put on a day (besides any leave-type code). */
const EXC_CODES = ['MP' => ['Mis-punch → present', 'present'], 'P' => ['Present (manual)', 'present'], 'HD' => ['Half day (½ LOP)', 'half'], 'LOP' => ['Absent – loss of pay', 'absent']];

/**
 * Final status of every day for one employee.
 * Priority: HR exception → approved leave (ERP) → biometric punch → weekly off / holiday → not yet joined.
 * $leaves: date => ['type'=>'CL','half'=>0|1,'status'=>'Approved|Pending']   $exc: date => code
 */
function erp_att_classify(array $cells, array $dates, array $holidays, array $R, ?string $doj, bool $exempt, array $leaves, array $exc, int $basis, float $legacyLeave = 0): array {
    $LT = leave_types(); $mp = ['present' => 1, 'half' => 0.5, 'absent' => 0][$R['single_punch']] ?? 1;
    $lateAfter = preg_match('/^(\d{1,2}):(\d{2})$/', trim((string)$R['late_after']), $la) ? (int)$la[1] * 60 + (int)$la[2] : null;
    $codes = []; $s = ['P' => 0.0, 'leave' => [], 'paid_leave' => 0.0, 'lop' => 0.0, 'off' => 0, 'N' => 0, 'late' => 0, 'mis' => 0, 'unexpl' => 0, 'conflict' => 0, 'pending' => 0, 'exc' => 0, 'hours' => 0.0];
    $addLeave = function ($t, $q) use (&$s, $LT) { $s['leave'][$t] = ($s['leave'][$t] ?? 0) + $q; if ($LT[$t]['paid'] ?? true) $s['paid_leave'] += $q; else $s['lop'] += $q; };
    $absentDates = [];
    foreach ($dates as $j => $d) {
        $cell = $cells[$j] ?? ''; $hrs = erp_att_hours($cell); $lv = $leaves[$d] ?? null; $ex = $exc[$d] ?? null;
        if ($doj && $d < $doj) { $codes[] = ['NJ', 'n']; $s['N']++; continue; }
        $off = in_array((int)date('w', strtotime($d)), $R['weekly_off']) ? 'W' : (in_array($d, $holidays, true) ? 'HO' : null);
        if ($ex !== null) {                                   // 1) HR decided this day
            $s['exc']++;
            if (isset(EXC_CODES[$ex])) { $k = EXC_CODES[$ex][1];
                if ($k === 'present') { $s['P'] += 1; $codes[] = [$ex, 'p']; }
                elseif ($k === 'half') { $s['P'] += .5; $s['lop'] += .5; $codes[] = ['HD', 'h']; }
                else { $s['lop'] += 1; $codes[] = ['LOP', 'a']; }
            } elseif (preg_match('/^(\w+)\/2$/', $ex, $hm) && isset($LT[$hm[1]])) { $addLeave($hm[1], .5); $s['P'] += .5; $codes[] = ['½' . $hm[1], 'l']; }
            elseif (isset($LT[$ex])) { $addLeave($ex, 1); $codes[] = [$ex, $LT[$ex]['paid'] ? 'l' : 'a']; }
            continue;
        }
        if ($off) { $codes[] = [$off . ($hrs !== null ? '*' : ''), $off === 'W' ? 'w' : 'o']; $s['off']++; continue; }
        if ($lv && strcasecmp($lv['status'], 'Approved') === 0 && isset($LT[$lv['type']])) {   // 2) approved leave from ERP
            if ($lv['half']) { $addLeave($lv['type'], .5);
                if ($hrs !== null && $hrs > 0) { $s['P'] += .5; } elseif (!$exempt) { $s['lop'] += .5; $s['unexpl'] += .5; } else $s['P'] += .5;
                $codes[] = ['½' . $lv['type'], 'l']; }
            else { $addLeave($lv['type'], 1); $codes[] = [$lv['type'], $LT[$lv['type']]['paid'] ? 'l' : 'a'];
                if ($hrs !== null && $hrs >= $R['half_day_hours']) $s['conflict']++; }
            continue;
        }
        if ($lv && strcasecmp($lv['status'], 'Approved') !== 0) $s['pending']++;
        if ($hrs === null || ($hrs > 0 && $hrs < $R['half_day_hours'])) {   // 3) no / too-short punch
            if ($exempt) { $s['P'] += 1; $codes[] = ['P', 'p']; continue; }
            $s['lop'] += 1; $s['unexpl'] += 1; $absentDates[] = $d; $codes[] = [$lv ? 'A?' : 'A', 'a']; continue;
        }
        $s['hours'] += $hrs; $it = erp_att_intime($cell);
        if ($lateAfter !== null && $it !== null && $it > $lateAfter && $hrs > 0) $s['late']++;
        if ($hrs == 0) { $s['mis']++; $s['P'] += $mp; $s['lop'] += 1 - $mp; $codes[] = ['M', 'm']; }
        elseif ($hrs >= $R['full_day_hours']) { $s['P'] += 1; $codes[] = ['P', 'p']; }
        else { $s['P'] += .5; if (!$exempt) { $s['lop'] += .5; $s['unexpl'] += .5; } else $s['P'] += .5; $codes[] = ['H', 'h']; }
    }
    if ($legacyLeave > 0) { $use = min($legacyLeave, $s['unexpl']); $s['lop'] -= $use; $s['paid_leave'] += $use; $s['leave']['OTH'] = $use; $s['unexpl'] -= $use; }
    $s['late_lop'] = $lateAfter !== null && $R['lates_per_halfday'] > 0 ? floor($s['late'] / $R['lates_per_halfday']) * 0.5 : 0;
    $lop = min($basis, $s['N'] + max(0, $s['lop']) + $s['late_lop']);
    return ['codes' => $codes, 'sum' => $s + ['lop_total' => round($lop, 2), 'payable' => round(max(0, $basis - $lop), 2), 'cal_days' => count($dates), 'exempt' => $exempt,
            'absent_dates' => $absentDates, 'needs' => ($s['mis'] > 0 ? 1 : 0) + ($s['unexpl'] > 0 ? 1 : 0) + ($s['conflict'] > 0 ? 1 : 0)]];
}

/** Store a parsed export for a payroll month. */
function erp_att_store(string $ym, array $p, string $source): array {
    $R = rules();
    $auto = $R['auto_holidays'] ? erp_att_detect_holidays($p, $R) : [];
    $hol = array_values(array_unique(array_merge(array_filter($R['holidays'], fn($d) => in_array($d, $p['dates'], true)), $auto))); sort($hol);
    $keep = []; foreach (rows('SELECT emp_id, leave_days, note FROM ' . T('att_days') . ' WHERE month=?', [$ym]) as $k) $keep[$k['emp_id']] = $k;
    db()->beginTransaction();
    q('DELETE FROM ' . T('att_days') . ' WHERE month=?', [$ym]);
    foreach ($p['rows'] as [$code, $name, $cells])
        q('INSERT INTO ' . T('att_days') . ' (month, emp_id, name, cells, summary, leave_days, note) VALUES (?,?,?,?,?,?,?)',
          [$ym, $code, $name, json_encode($cells), null, $keep[$code]['leave_days'] ?? 0, $keep[$code]['note'] ?? null]);
    q('REPLACE INTO ' . T('att_meta') . ' (month, dates, holidays, source, fetched_by, fetched_at) VALUES (?,?,?,?,?,?)',
      [$ym, json_encode($p['dates']), json_encode($hol), mb_substr($source, 0, 250), me()['emp_id'] ?? 'system', date('Y-m-d H:i:s')]);
    db()->commit();
    erp_att_recalc($ym);
    return ['employees' => count($p['rows']), 'from' => $p['dates'][0], 'to' => end($p['dates']), 'holidays' => $hol, 'auto' => $auto];
}

/** Re-classify all employees of a month with current rules, holidays, DOJ, exemptions, ERP leaves and HR exceptions. */
function erp_att_recalc(string $ym): void {
    $R = rules(); $meta = row('SELECT * FROM ' . T('att_meta') . ' WHERE month=?', [$ym]); if (!$meta) return;
    $dates = json_decode($meta['dates'], true); $hol = json_decode($meta['holidays'], true) ?: [];
    $from = $dates[0]; $to = end($dates);
    $emp = []; foreach (rows('SELECT emp_id, doj, att_exempt FROM ' . T('employees')) as $e) $emp[$e['emp_id']] = $e;
    $LV = []; foreach (rows('SELECT * FROM ' . T('leaves') . ' WHERE to_date>=? AND from_date<=?', [$from, $to]) as $l)
        for ($d = max($l['from_date'], $from); $d <= min($l['to_date'], $to); $d = date('Y-m-d', strtotime($d . ' +1 day')))
            if (!isset($LV[$l['emp_id']][$d]) || strcasecmp($l['status'], 'Approved') === 0) $LV[$l['emp_id']][$d] = ['type' => strtoupper($l['leave_type']), 'half' => (int)$l['half_day'], 'status' => $l['status']];
    $EX = []; foreach (rows('SELECT emp_id, d, code FROM ' . T('att_exc') . " WHERE month=? AND status='approved' ORDER BY id", [$ym]) as $x) $EX[$x['emp_id']][$x['d']] = $x['code'];
    $basis = $R['days_basis'] === 'fixed30' ? 30 : count($dates);
    db()->beginTransaction();
    foreach (rows('SELECT emp_id, cells, leave_days FROM ' . T('att_days') . ' WHERE month=?', [$ym]) as $a) {
        $e = $emp[$a['emp_id']] ?? null;
        $c = erp_att_classify(json_decode($a['cells'], true), $dates, $hol, $R, $e['doj'] ?? null, (bool)($e['att_exempt'] ?? 0), $LV[$a['emp_id']] ?? [], $EX[$a['emp_id']] ?? [], $basis, (float)$a['leave_days']);
        q('UPDATE ' . T('att_days') . ' SET summary=? WHERE month=? AND emp_id=?', [json_encode($c), $ym, $a['emp_id']]);
    }
    db()->commit();
}

/** Write the final attendance into payroll (keeps arrears / advances / ACCS / TDS already entered). */
function erp_att_apply(string $ym): array {
    $R = rules(); $basis = $R['days_basis'] === 'fixed30' ? 30 : 0; $n = 0; $skipped = [];
    $inMaster = array_flip(array_column(rows('SELECT emp_id FROM ' . T('employees')), 'emp_id'));
    db()->beginTransaction();
    foreach (rows('SELECT * FROM ' . T('att_days') . ' WHERE month=?', [$ym]) as $a) {
        if (!isset($inMaster[$a['emp_id']])) { $skipped[] = $a['emp_id']; continue; }
        $c = json_decode($a['summary'], true); $s = $c['sum']; $days = $basis ?: $s['cal_days'];
        $lop = $s['lop_total']; $leave = min($s['paid_leave'], max(0, $days - $lop));
        $off = min($s['off'], max(0, $days - $lop - $leave)); $present = max(0, $days - $lop - $leave - $off);
        $lv = implode(' ', array_map(fn($k, $v) => "$k " . (0 + $v), array_keys($s['leave']), $s['leave']));
        $rem = 'ERP: present ' . (0 + $s['P']) . ($lv ? " · leave $lv" : '') . ($s['N'] ? ' · not joined ' . $s['N'] : '') . ($s['late_lop'] ? " · late marks {$s['late']}" : '') . ($a['note'] ? ' · ' . $a['note'] : '');
        $vals = [$days, $present, $leave, $off, $lop, mb_substr($rem, 0, 250)];
        if (row('SELECT 1 FROM ' . T('attendance') . ' WHERE month=? AND emp_id=?', [$ym, $a['emp_id']]))
            q('UPDATE ' . T('attendance') . ' SET days_in_month=?, present_days=?, paid_leaves=?, holidays=?, lop_days=?, pending_leaves=0, remarks=? WHERE month=? AND emp_id=?', array_merge($vals, [$ym, $a['emp_id']]));
        else q('INSERT INTO ' . T('attendance') . ' (days_in_month, present_days, paid_leaves, holidays, lop_days, remarks, month, emp_id, pending_leaves) VALUES (?,?,?,?,?,?,?,?,0)', array_merge($vals, [$ym, $a['emp_id']]));
        $n++;
    }
    q('UPDATE ' . T('att_meta') . ' SET applied_by=?, applied_at=? WHERE month=?', [me()['emp_id'] ?? 'system', date('Y-m-d H:i:s'), $ym]);
    db()->commit();
    return ['applied' => $n, 'skipped' => $skipped];
}

/* ------------------------------------------------------------------ leaves from the ERP */
/** Normalise leave rows from any source (ERP page table, ERP database, Excel) and store them. Returns counts. */
function leaves_import(array $raw, string $source, ?string $from = null, ?string $to = null): array {
    $LT = leave_types(); $alias = ['CASUAL' => 'CL', 'CASUAL LEAVE' => 'CL', 'EARNED' => 'EL', 'EARNED LEAVE' => 'EL', 'PRIVILEGE' => 'EL', 'PL' => 'EL', 'SICK' => 'ML', 'SL' => 'ML', 'MEDICAL' => 'ML',
        'MEDICAL LEAVE' => 'ML', 'OUT DOOR DUTY' => 'OD', 'OUTDOOR DUTY' => 'OD', 'ON DUTY' => 'OD', 'DUTY LEAVE' => 'OD', 'COMPENSATORY OFF' => 'CO', 'COMP OFF' => 'CO', 'COMPENSATORY' => 'CO', 'C-OFF' => 'CO', 'LEAVE WITHOUT PAY' => 'LWP', 'LOP' => 'LWP', 'VACATION' => 'VL', 'MATERNITY' => 'MAT', 'PATERNITY' => 'MAT'];
    $pick = function (array $r, array $keys) { foreach ($keys as $k) if (isset($r[$k]) && trim((string)$r[$k]) !== '') return trim((string)$r[$k]); return null; };
    $ok = 0; $bad = []; $unknown = []; $rows = [];
    foreach ($raw as $i => $r) {
        $id = strtoupper((string)$pick($r, ['emp_id', 'emp_code', 'employee_code', 'employee_id', 'code', 'empcode']));
        if (!$id && preg_match('/\b([A-Z]{2,4}\d{3,5})\b/', strtoupper((string)$pick($r, ['application_from', 'employee', 'employee_name', 'name', 'applicant'])), $m)) $id = $m[1];
        $f = excel_date($pick($r, ['from_date', 'from', 'leave_from', 'start_date', 'fromdate', 'date_from', 'date']));
        $t = excel_date($pick($r, ['to_date', 'to', 'leave_to', 'end_date', 'todate', 'date_to'])) ?: $f;
        if (!$f && preg_match_all('#(\d{1,2}[-/.]\d{1,2}[-/.]\d{4}|\d{4}-\d{2}-\d{2})#', (string)$pick($r, ['leave_from_to', 'leave_from_-_to', 'from_to', 'period', 'dates']), $dm)) { $f = excel_date($dm[1][0]); $t = excel_date($dm[1][1] ?? $dm[1][0]); }
        $tyRaw = strtoupper(trim((string)$pick($r, ['leave_type', 'type', 'leave', 'leave_name', 'leavetype', 'category'])));
        $ty = $alias[$tyRaw] ?? (preg_match('/(?:-|\(|^)\s*([A-Z]{2,4})\s*\)?$/', $tyRaw, $m) ? $m[1] : $tyRaw);
        foreach ($alias as $k => $v) if ($ty === $tyRaw && !isset($LT[$ty]) && str_contains($tyRaw, $k)) { $ty = $v; break; }
        $ty = ['COMPOFF' => 'CO', 'C/OFF' => 'CO'][$ty] ?? $ty;
        $days = (float)str_replace(',', '.', (string)$pick($r, ['no_of_days', 'days', 'total_days', 'leave_days', 'noofdays']));
        $half = preg_match('/half|first|second|0\.5|½/i', (string)$pick($r, ['half_day', 'session', 'day_type', 'halfday', 'duration'])) || ($days > 0 && $days < 1) ? 1 : 0;
        $st = (string)($pick($r, ['status', 'approval_status', 'leave_status', 'final_status', 'doc_leave_status', 'doc_status', 'decision']) ?? 'Approved');
        $st = preg_match('/approv|sanction|grant/i', $st) ? 'Approved' : (preg_match('/reject|cancel|decline/i', $st) ? 'Rejected' : 'Pending');
        if (!$id || !$f) { $bad[] = $i + 2; continue; }
        if (!isset($LT[$ty])) { $unknown[$ty] = ($unknown[$ty] ?? 0) + 1; continue; }
        if ($st === 'Rejected') continue;
        $rows[] = [$id, $f, $t, $ty, $half, $st, $source, (string)$pick($r, ['ref', 'application_no', 'leave_id', 'id', 'sr_no']), mb_substr((string)$pick($r, ['reason', 'remarks', 'purpose']), 0, 250)];
    }
    db()->beginTransaction();
    if ($from && $to) q('DELETE FROM ' . T('leaves') . ' WHERE source=? AND to_date>=? AND from_date<=?', [$source, $from, $to]);
    foreach ($rows as $r) { q('DELETE FROM ' . T('leaves') . ' WHERE emp_id=? AND from_date=? AND to_date=? AND leave_type=?', [$r[0], $r[1], $r[2], $r[3]]);
        q('INSERT INTO ' . T('leaves') . ' (emp_id, from_date, to_date, leave_type, half_day, status, source, ref, reason, imported_at) VALUES (?,?,?,?,?,?,?,?,?,?)', array_merge($r, [date('Y-m-d H:i:s')])); $ok++; }
    db()->commit();
    return ['imported' => $ok, 'bad_rows' => $bad, 'unknown_types' => $unknown];
}
/** Generic HTML-table reader (for an ERP leave report page). */
function html_table_rows(string $html): array {
    if (!preg_match_all('#<table.*?</table>#si', $html, $tb)) return [];
    $best = []; foreach ($tb[0] as $t) {
        preg_match_all('#<tr[^>]*>(.*?)</tr>#si', $t, $trs); $rows = [];
        foreach ($trs[1] as $tr) { preg_match_all('#<t[hd][^>]*>(.*?)</t[hd]>#si', $tr, $c); $rows[] = array_map(fn($x) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($x), ENT_QUOTES, 'UTF-8'))), $c[1]); }
        if (count($rows) > count($best)) $best = $rows; }
    return rows_to_assoc($best);
}
