<?php
/* Excel column definitions (template headers) + tolerant header matching + import into DB. */

function master_columns(): array {      // field => [Template header, aliases...]
    return [
        'emp_id' => ['Emp ID', 'employee_id', 'emp_code', 'employee_code', 'empid', 'code'],
        'name' => ['Employee Name', 'name_of_the_employee', 'name_of_employee', 'name', 'emp_name', 'full_name'],
        'school' => ['School', 'name_of_the_school_department', 'school_name', 'institute'], 'department' => ['Department', 'dept'],
        'staff_category' => ['Staff Category (Teaching/Non-Teaching)', 'staff_category', 'category'],
        'gross_monthly' => ['Gross Salary (monthly)', 'gross_salary', 'gross_monthly', 'monthly_gross', 'ctc_monthly'],
        'designation' => ['Designation'], 'doj' => ['Date of Joining (dd/mm/yyyy)', 'doj', 'date_of_joining', 'joining_date'],
        'gender' => ['Gender (M/F)', 'gender', 'sex', 'col_b'], 'pan' => ['PAN', 'pan_number', 'pan_no'], 'uan' => ['UAN', 'uan_no'],
        'pf_no' => ['PF Number', 'pf_no', 'pf'], 'bank_name' => ['Bank Name', 'bank'], 'bank_ac' => ['Bank A/c No', 'bank_a_c_no', 'account_no', 'hdfc_a_c_no', 'bank_account', 'account_number'],
        'ifsc' => ['IFSC', 'ifsc_code'], 'email' => ['Email', 'email_id'], 'mobile' => ['Mobile', 'mobile_no', 'phone'],
        'tax_regime' => ['Tax Regime (new/old)', 'tax_regime', 'regime'], 'pf_applicable' => ['PF Applicable (Y/N)', 'pf_applicable'],
        'pt_applicable' => ['PT Applicable (Y/N)', 'pt_applicable'], 'att_exempt' => ['Biometric Exempt (Y/N)', 'att_exempt', 'biometric_exempt', 'attendance_exempt'], 'status' => ['Status (Active/Inactive)', 'status'],
        'hostel' => ['Hostel Allowance (blank = 600)', 'hostel_expenditure_allowance', 'hostel_allowance'], 'cea' => ['Child Edu Allowance (blank = 200)', 'children_education_allowance', 'cea'],
        'mobile_r' => ['Mobile Reimb (blank = 1000)', 'reimbursement_of_mobile', 'mobile_reimbursement'],
        // only for structure_mode = components
        'basic' => ['Basic (components mode only)', 'basic_pay'], 'special' => ['Special Allowance (components mode only)', 'special_allowance'], 'hra' => ['HRA (components mode only)'],
        'lta' => ['LTA (components mode only)', 'leave_travel_allowance'], 'other_allow' => ['Other Allowance', 'other_allowance'], 'pf_fixed' => ['PF Fixed Amount (optional)', 'pf_fixed', 'pf_fixed_amount'],
        'tds_fixed' => ['TDS Fixed Monthly (optional)', 'tds_fixed', 'tds_fixed_monthly'],
        'old_regime_deductions' => ['Old Regime Deductions 80C etc (annual)', 'old_regime_deductions', 'investment_declaration'],
    ];
}
function attendance_columns(): array {
    return [
        'emp_id' => ['Emp ID', 'employee_id', 'emp_code', 'employee_code', 'empid', 'code'], 'name' => ['Employee Name', 'name'],
        'days_in_month' => ['Days in Month', 'total_day_s', 'total_days', 'days'], 'present_days' => ['Present Days', 'present'],
        'paid_leaves' => ['Approved Paid Leaves', 'paid_leaves', 'approved_leaves', 'leaves'], 'holidays' => ['Holidays / Weekly Off', 'holidays', 'weekly_off'],
        'lop_days' => ['LOP Days (Unpaid)', 'lop_days', 'lop', 'absent_days', 'unpaid_leave'],
        'payable_days' => ['Payable Days (optional)', 'present_day_s', 'payable_days', 'paid_days'], 'pending_leaves' => ['Leaves Pending Approval', 'pending_leaves', 'pending_leave'],
        'arrears' => ['Arrears', 'arrear'], 'other_earnings' => ['Other Earnings', 'incentive', 'bonus'],
        'salary_adv' => ['Salary Advance', 'salary_adv', 'salary_advance'], 'short_ded' => ['Short Deduction', 'short_deduction', 'short_ded'],
        'accs' => ['ACCS Deduction', 'ajeenkya_employees_credit_co_op_society_ltd', 'accs', 'accs_membership_fees_deduction'],
        'other_deductions' => ['Other Deductions', 'other_deduction', 'recovery'],
        'tds_override' => ['Income Tax TDS (leave blank = auto)', 'tds', 'income_tax', 'tds_override'],
        'remarks' => ['Remarks'],
    ];
}
function map_rows(array $rows, array $cols): array {
    if (!$rows) return [[], ['The sheet is empty.']];
    $keys = array_keys($rows[0]); $map = [];
    foreach ($cols as $f => $al) foreach ($al as $a) { $n = norm_key($a); if (in_array($n, $keys, true)) { $map[$f] = $n; break; } }
    $miss = array_diff(['emp_id'], array_keys($map));
    if ($miss) return [[], ['Column "Emp ID" not found. Use the template headers.']];
    $out = []; foreach ($rows as $r) { $o = []; foreach ($map as $f => $k) $o[$f] = $r[$k]; $out[] = $o; }
    return [$out, []];
}
function num($v): float { return (float)str_replace([',', '₹', ' '], '', (string)$v); }
function yn($v, int $def = 1): int { $v = strtoupper(trim((string)$v)); return $v === '' ? $def : (in_array($v, ['Y', 'YES', '1', 'TRUE'], true) ? 1 : 0); }

/** Validate parsed rows; returns [clean rows, row-level issues]. */
function check_rows(array $rows, string $type): array {
    $seen = []; $issues = []; $clean = [];
    foreach ($rows as $i => $r) {
        $line = $i + 2; $id = strtoupper(trim((string)($r['emp_id'] ?? '')));
        if ($id === '' || in_array($id, ['TOTAL', 'GRAND TOTAL', 'SR. NO', 'EMP CODE'], true) || !preg_match('/^[A-Z0-9\/_-]{2,30}$/', $id)) { continue; }   // blank, TOTAL, signature rows etc.
        if (isset($seen[$id])) { $issues[] = [$line, $id, 'danger', "Duplicate Emp ID (also row {$seen[$id]}) – row skipped"]; continue; }
        $seen[$id] = $line; $r['emp_id'] = $id;
        if ($type === 'master') {
            if (trim((string)($r['name'] ?? '')) === '') $issues[] = [$line, $id, 'danger', 'Name missing'];
            if (isset($r['ifsc']) && $r['ifsc'] !== '' && !preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', strtoupper($r['ifsc']))) $issues[] = [$line, $id, 'warning', 'IFSC looks invalid'];
            if (isset($r['pan']) && $r['pan'] !== '' && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', strtoupper($r['pan']))) $issues[] = [$line, $id, 'warning', 'PAN looks invalid'];
            if (num($r['gross_monthly'] ?? 0) <= 0 && num($r['basic'] ?? 0) <= 0) $issues[] = [$line, $id, 'warning', 'Monthly gross salary is zero'];
        } else {
            if ($type === 'attendance' && !row('SELECT 1 FROM ' . T('employees') . ' WHERE emp_id=?', [$id])) $issues[] = [$line, $id, 'warning', 'Not in employee master (upload master first)'];
            if (isset($r['payable_days']) && $r['payable_days'] !== '' && (!isset($r['lop_days']) || $r['lop_days'] === '')) { $r['lop_days'] = max(0, num($r['days_in_month'] ?? 30) - num($r['payable_days'])); $r['present_days'] = num($r['payable_days']); }
            $d = num($r['days_in_month'] ?? 0); $sum = num($r['present_days'] ?? 0) + num($r['paid_leaves'] ?? 0) + num($r['holidays'] ?? 0) + num($r['lop_days'] ?? 0);
            if ($d && $sum && abs($d - $sum) > 0.01) $issues[] = [$line, $id, 'warning', "Days add up to $sum, not $d"];
            if (num($r['lop_days'] ?? 0) < 0) $issues[] = [$line, $id, 'danger', 'Negative LOP'];
        }
        $clean[] = $r;
    }
    return [$clean, $issues];
}

function import_master(array $rows): int {
    $now = date('Y-m-d H:i:s'); $n = 0; db()->beginTransaction();
    foreach ($rows as $r) {
        $old = row('SELECT * FROM ' . T('employees') . ' WHERE emp_id=?', [$r['emp_id']]) ?? [];
        $g = fn($k, $d = '') => array_key_exists($k, $r) && trim((string)$r[$k]) !== '' ? trim((string)$r[$k]) : ($old[$k] ?? $d);
        q('REPLACE INTO ' . T('employees') . ' (emp_id,name,school,department,staff_category,designation,doj,gender,pan,uan,pf_no,bank_name,bank_ac,ifsc,email,mobile,tax_regime,pf_applicable,pt_applicable,att_exempt,status,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            $r['emp_id'], $g('name'), $g('school'), $g('department'), stripos($g('staff_category', 'Teaching'), 'non') !== false ? 'Non-Teaching' : 'Teaching', $g('designation'), isset($r['doj']) && $r['doj'] !== '' ? excel_date($r['doj']) : ($old['doj'] ?? null),
            strtoupper(substr($g('gender'), 0, 1)), strtoupper($g('pan')), $g('uan'), $g('pf_no'), $g('bank_name'), preg_replace('/\s/', '', $g('bank_ac')), strtoupper($g('ifsc')),
            $g('email'), $g('mobile'), strtolower($g('tax_regime', 'new')) === 'old' ? 'old' : 'new',
            isset($r['pf_applicable']) ? yn($r['pf_applicable']) : ($old['pf_applicable'] ?? 1), isset($r['pt_applicable']) ? yn($r['pt_applicable']) : ($old['pt_applicable'] ?? 1), isset($r['att_exempt']) && trim((string)$r['att_exempt']) !== '' ? yn($r['att_exempt'], 0) : ($old['att_exempt'] ?? 0),
            ucfirst(strtolower($g('status', 'Active'))) === 'Inactive' ? 'Inactive' : 'Active', $now]);
        if (isset($r['gross_monthly']) || isset($r['basic'])) {
            $os = row('SELECT * FROM ' . T('structure') . ' WHERE emp_id=?', [$r['emp_id']]) ?? [];
            $opt = fn($k, $col = null) => isset($r[$k]) && trim((string)$r[$k]) !== '' ? num($r[$k]) : ($os[$col ?? $k] ?? null);
            $comp = num($r['basic'] ?? 0) + num($r['special'] ?? 0) + num($r['hra'] ?? 0) + num($r['hostel'] ?? 0) + num($r['cea'] ?? 0) + num($r['lta'] ?? 0) + num($r['mobile_r'] ?? 0) + num($r['other_allow'] ?? 0);
            $gross = num($r['gross_monthly'] ?? 0) ?: ($comp ?: (float)($os['gross_monthly'] ?? 0));
            q('REPLACE INTO ' . T('structure') . ' (emp_id,gross_monthly,basic,special,hra,hostel,cea,lta,mobile,other_allow,pf_fixed,tds_fixed,old_regime_deductions,effective_from,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
                $r['emp_id'], $gross, num($r['basic'] ?? ($os['basic'] ?? 0)), num($r['special'] ?? ($os['special'] ?? 0)), num($r['hra'] ?? ($os['hra'] ?? 0)),
                $opt('hostel'), $opt('cea'), num($r['lta'] ?? ($os['lta'] ?? 0)), $opt('mobile_r', 'mobile'), num($r['other_allow'] ?? ($os['other_allow'] ?? 0)),
                $opt('pf_fixed'), $opt('tds_fixed'), num($r['old_regime_deductions'] ?? ($os['old_regime_deductions'] ?? 0)), date('Y-m'), $now]);
        }
        $n++;
    }
    db()->commit(); return $n;
}
function import_attendance(array $rows, string $ym): int {
    $R = rules(); $n = 0; db()->beginTransaction();
    foreach ($rows as $r) {
        $tds = isset($r['tds_override']) && trim((string)$r['tds_override']) !== '' ? num($r['tds_override']) : null;
        q('REPLACE INTO ' . T('attendance') . ' (month,emp_id,days_in_month,present_days,paid_leaves,holidays,lop_days,pending_leaves,arrears,other_earnings,salary_adv,short_ded,other_deductions,accs,tds_override,remarks) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            $ym, $r['emp_id'], (int)num($r['days_in_month'] ?? 0) ?: days_in($ym, $R), num($r['present_days'] ?? 0), num($r['paid_leaves'] ?? 0), num($r['holidays'] ?? 0),
            num($r['lop_days'] ?? 0), (int)num($r['pending_leaves'] ?? 0), num($r['arrears'] ?? 0), num($r['other_earnings'] ?? 0), num($r['salary_adv'] ?? 0), num($r['short_ded'] ?? 0), num($r['other_deductions'] ?? 0),
            num($r['accs'] ?? 0), $tds, mb_substr((string)($r['remarks'] ?? ''), 0, 250)]);
        $n++;
    }
    db()->commit(); return $n;
}

/** Template workbooks (master is pre-filled with current data so HR edits instead of retyping). */
function template_sheets(string $type, string $ym): array {
    if ($type === 'master') {
        $cols = master_columns(); $hdr = array_map(fn($a) => $a[0], $cols); $rows = [];
        foreach (rows('SELECT e.*, s.gross_monthly, s.basic, s.special, s.hra, s.hostel, s.cea, s.lta, s.mobile AS mobile_r, s.other_allow, s.pf_fixed, s.tds_fixed, s.old_regime_deductions FROM ' . T('employees') . ' e LEFT JOIN ' . T('structure') . ' s ON s.emp_id=e.emp_id ORDER BY e.school, e.emp_id') as $e) {
            $row = []; foreach ($cols as $f => $_) { $v = $e[$f] ?? '';
                if ($f === 'doj' && $v) $v = date('d/m/Y', strtotime($v)); if (in_array($f, ['pf_applicable', 'pt_applicable', 'att_exempt'])) $v = $v ? 'Y' : 'N';
                $row[] = is_numeric($v) && !in_array($f, ['emp_id', 'bank_ac', 'uan', 'mobile', 'pf_no'], true) ? 0 + $v : (string)$v; }
            $rows[] = $row;
        }
        if (!$rows) { $sample = ['emp_id' => 'SE0001', 'name' => 'Sample Name', 'school' => 'School Of Engineering', 'department' => 'Computer Engineering', 'staff_category' => 'Teaching', 'gross_monthly' => 75000,
            'designation' => 'Assistant Professor', 'doj' => '01/07/2024', 'gender' => 'M', 'pan' => 'ABCDE1234F', 'bank_name' => 'HDFC Bank', 'bank_ac' => '50100012345678', 'ifsc' => 'HDFC0000123', 'tax_regime' => 'new', 'pf_applicable' => 'Y', 'pt_applicable' => 'Y', 'status' => 'Active'];
            $rows[] = array_map(fn($f) => $sample[$f] ?? '', array_keys($cols)); }
        $mi = array_flip(array_keys($cols));
        return ['Employee_Master' => ['header' => $hdr, 'rows' => $rows, 'money' => [$mi['gross_monthly']]],
                'How_to_fill' => ['header' => ['Column', 'What to enter'], 'rows' => [
                    ['Emp ID', 'Same code as ERP (e.g. SE1808). Mandatory, unique.'], ['Gross Salary (monthly)', 'Full-month gross as per appointment letter. Basic, HRA, LTA, Special etc. are derived by the ADYPU formulas.'],
                    ['Hostel / Child Edu / Mobile', 'Leave blank for the standard 600 / 200 / 1000 (pro-rated by days). Enter 0 if not eligible.'],
                    ['Components columns', 'Use only if Rules → Structure method = components.'],
                    ['Tip', 'You can also upload the monthly ADYPU salary sheet (.xlsm/.xlsx) directly – choose "ADYPU salary sheet" on the upload page.'],
                    ['PF Fixed Amount', 'Leave blank to calculate 12% automatically; enter a number to force a fixed PF.'],
                    ['TDS Fixed Monthly', 'Leave blank for auto income-tax; enter amount if Accounts fixes TDS for the year.'],
                    ['Tax Regime', 'new (default) or old. For old, fill annual 80C/80D etc. in the last column.'],
                    ['Status', 'Inactive employees are not paid.'], ['Re-upload', 'Upload again any time – only the rows in the file are updated.']]]];
    }
    $cols = attendance_columns(); $hdr = array_map(fn($a) => $a[0], $cols); $R = rules(); $d = days_in($ym, $R); $rows = [];
    foreach (rows('SELECT a.*, e.emp_id, e.name FROM ' . T('employees') . ' e LEFT JOIN ' . T('attendance') . " a ON a.emp_id=e.emp_id AND a.month=? WHERE e.status='Active' ORDER BY e.school, e.emp_id", [$ym]) as $e)
        $rows[] = [$e['emp_id'] ?? '', $e['name'], (int)($e['days_in_month'] ?? $d), (float)($e['present_days'] ?? $d), (float)($e['paid_leaves'] ?? 0), (float)($e['holidays'] ?? 0),
                   (float)($e['lop_days'] ?? 0), '', (int)($e['pending_leaves'] ?? 0), (float)($e['arrears'] ?? 0), (float)($e['other_earnings'] ?? 0), (float)($e['salary_adv'] ?? 0), (float)($e['short_ded'] ?? 0),
                   (float)($e['accs'] ?? 0), (float)($e['other_deductions'] ?? 0), $e['tds_override'] ?? '', (string)($e['remarks'] ?? '')];
    return ['Attendance_' . str_replace('-', '_', $ym) => ['header' => $hdr, 'rows' => $rows, 'title' => 'Monthly attendance & variable pay – ' . month_label($ym) . '  (Present + Paid Leave + Holidays + LOP = Days;  or fill only Payable Days)', 'money' => [9, 10, 11, 12, 13, 14, 15]]];
}

/** Read an ADYPU monthly salary sheet (.xlsm/.xlsx, Teaching / Non-Teaching sheets) → [masterRows, attendanceRows, issues, sheetsUsed] */
function read_adypu_salary_sheet(string $file, string $orig): array {
    $master = []; $att = []; $issues = []; $used = [];
    foreach (xlsx_sheets($file) as $sh) {
        if ($sh['state'] !== 'visible') continue;
        $raw = xlsx_read($file, $sh['name'], $orig); if (!$raw) continue;
        [$m, $e1] = map_rows($raw, master_columns()); if ($e1) continue;
        [$a] = map_rows($raw, attendance_columns());
        $cat = stripos($sh['name'], 'non') !== false ? 'Non-Teaching' : (stripos($sh['name'], 'teach') !== false ? 'Teaching' : '');
        foreach ($m as &$r) if ($cat && empty($r['staff_category'])) $r['staff_category'] = $cat; unset($r);
        [$mc, $mi] = check_rows($m, 'master'); [$ac, $ai] = check_rows($a, 'sheet');
        foreach ($mi as $x) { $x[3] = $sh['name'] . ': ' . $x[3]; $issues[] = $x; }
        foreach ($ai as $x) if ($x[3] !== 'Not in employee master (upload master first)') { $x[3] = $sh['name'] . ': ' . $x[3]; $issues[] = $x; }
        $master = array_merge($master, $mc); $att = array_merge($att, $ac); $used[] = $sh['name'] . ' (' . count($mc) . ')';
    }
    if (!$used) throw new RuntimeException('No sheet with an "Emp Code" column found.');
    return [$master, $att, $issues, $used];
}
