<?php
/* ADYPU salary-sheet export – same columns (A…AG) and the same Excel formulas as the sheet Accounts uses today.
 * Every calculated cell carries a live formula AND the value the module calculated, so the file opens with numbers
 * and recalculates in Excel if anyone edits Gross, Present days, TDS or a deduction. */

function pt_formula(string $B, string $W, array $R, string $ym): string {
    $feb = substr($ym, 5, 2) === '02' && !empty($R['pt_february_on']);
    $nest = function (array $slabs) use ($W, $R, $feb): string {
        $out = ''; $close = '';
        foreach ($slabs as [$lim, $v]) { if ($feb && $v == 200) $v = (float)$R['pt_february'];
            if ($lim === null) { $out .= (0 + $v); break; } $out .= "IF($W<=$lim," . (0 + $v) . ','; $close .= ')'; }
        return $out . $close;
    };
    return "IF($B=\"F\"," . $nest($R['pt_slabs_female']) . ',' . $nest($R['pt_slabs_male']) . ')';
}

/** One worksheet in ADYPU layout. $first = first data row (header row = $first-1). */
function adypu_sheet(string $ym, string $category = '', ?string $school = null): array {
    global $CFG; $R = json_decode((string)val('SELECT rules_snapshot FROM ' . T('runs') . ' WHERE month=?', [$ym]), true) ?: rules();
    $hdr = ['Sr. No', 'M/F', 'Emp Code', 'Name of the Employee', 'DOJ', 'IFSC Code', 'Account No', 'Designation', 'Name of the School / Department', "Total Day's", "Present day's",
            'Gross Salary', 'Salary Payable', 'Basic', 'Spcl All.', 'HRA', 'Hostel Exp Allow', 'Child Edu Allow', 'LTA', 'Reimb Mobile Exp', 'Salary', 'Arrears', 'Gross Salary',
            'TDS', 'P.Tax', 'P. Fund', 'Salary Adv', 'Short Deduction', 'Ajeenkya Employees Credit co op Society Ltd', 'Other Deduction', 'Total Deduction', 'Net Salary', 'Salary Status'];
    $w = []; $p = [$ym];
    if ($category !== '') { $w[] = 'e.staff_category=?'; $p[] = $category; }
    if ($school !== null) { $w[] = 'l.school=?'; $p[] = $school; }
    $list = rows('SELECT l.*, e.*, s.hostel AS s_hostel, s.cea AS s_cea, s.mobile AS s_mobile, s.pf_fixed AS s_pf_fixed, s.gross_monthly FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id LEFT JOIN ' . T('structure') .
                 ' s ON s.emp_id=l.emp_id WHERE l.month=?' . ($w ? ' AND ' . implode(' AND ', $w) : '') . ' ORDER BY l.school, l.emp_id', $p);
    $first = 4; $rows = []; $i = 0; $formulaMode = ($R['structure_mode'] ?? 'formula') === 'formula';
    foreach ($list as $l) {
        $c = json_decode($l['data'], true); if (!$c) continue; $r = $first + $i; $i++;
        $E = $c['earnings']; $D = $c['deductions'];
        $fix = fn($col, $rule) => $l[$col] !== null && $l[$col] !== '' ? 0 + $l[$col] : 0 + $R[$rule];
        $F = fn($f, $v) => ['f' => $f, 'v' => $v];
        $pfCell = (int)$l['pf_applicable'] !== 1 || empty($R['pf_enabled']) ? 0 : ($l['s_pf_fixed'] !== null && $l['s_pf_fixed'] !== '' ? (float)$l['s_pf_fixed']
            : $F('MIN(ROUND(' . ((float)$R['pf_wage_ceiling'] > 0 ? "MIN(N$r," . (0 + $R['pf_wage_ceiling']) . ')' : "N$r") . '*' . (0 + $R['pf_rate']) . '%,0),' . ((float)$R['pf_cap_amount'] > 0 ? 0 + $R['pf_cap_amount'] : 9.99E+307) . ')', $D['pf']));
        $row = [$i, strtoupper(substr((string)$l['gender'], 0, 1)), $l['emp_id'], $l['name'], $l['doj'] ? date('d-m-Y', strtotime($l['doj'])) : '', (string)$l['ifsc'], (string)$l['bank_ac'],
            (string)$l['designation'], (string)$l['school'], (int)$c['days'], 0 + $c['payable_days'], (float)$c['full_gross']];
        if ($formulaMode) array_push($row,
            $F("ROUND(L$r*K$r/J$r,0)", $c['payable']), $F("ROUND(M$r*{$R['basic_pct']}/100,0)", $E['basic']), $F("M$r-N$r-P$r-Q$r-R$r-S$r-T$r", $E['special']),
            $F("ROUND({$R['hra_pct_of_basic']}%*N$r,0)", $E['hra']), $F('ROUND(' . $fix('s_hostel', 'fixed_hostel') . "*K$r/J$r,0)", $E['hostel']),
            $F('ROUND(' . $fix('s_cea', 'fixed_cea') . "*K$r/J$r,0)", $E['cea']), $F("ROUND(N$r*1/{$R['lta_divisor']},0)", $E['lta']),
            $F('ROUND(' . $fix('s_mobile', 'fixed_mobile') . "*K$r/J$r,0)", $E['mobile']));
        else array_push($row, $F("SUM(N$r:T$r)", $c['payable']), $E['basic'], $E['special'], $E['hra'], $E['hostel'], $E['cea'], $E['lta'], $E['mobile']);
        array_push($row, $F("SUM(N$r:T$r)", $c['payable']), $E['arrears'] + $E['other_earnings'], $F("U$r+V$r", $c['gross']), $D['tds'],
            (int)$l['pt_applicable'] !== 1 || empty($R['pt_enabled']) ? 0 : $F(pt_formula("B$r", "W$r", $R, $ym), $D['pt']), $pfCell,
            $D['salary_adv'], $D['short_ded'], $D['accs'], $D['other_deductions'], $F("SUM(X$r:AD$r)", $c['total_ded']), $F("ROUND(W$r-AE$r,0)", $c['net']),
            $l['pay_status'] === 'paid' ? 'Paid' : ($l['pay_status'] === 'failed' ? 'Failed' : (array_filter(json_decode($l['flags'], true) ?: [], fn($f) => in_array($f[1], ['NO_BANK', 'BAD_IFSC'])) ? 'Hold' : 'Release')));
        $rows[] = $row;
    }
    $sig = $CFG['sheet_signatories'] ?? []; $foot = [[], []]; $n1 = []; $n2 = [];
    foreach ($sig as $k => [$nm, $ds]) { $n1[2 + $k * 6] = $nm; $n2[2 + $k * 6] = $ds; }
    $foot[] = $n1; $foot[] = $n2;
    $ttl = 'Ajeenkya D Y Patil University  –  Salary-sheet ' . ($category ?: 'All') . ' Staff' . ($school ? " ($school)" : '') . ' for the month of ' . date('M Y', strtotime($ym . '-01'));
    return ['header' => $hdr, 'rows' => $rows, 'money' => range(11, 31), 'totals' => true, 'title' => $ttl, 'footer' => $foot];
}

function formula_guide(array $R): array {
    $g = [
        ['J', "Total Day's", 'Input', 'Days in month (30 for every month in ADYPU practice)'],
        ['K', "Present day's", 'Input', 'Paid days = Total days − LOP'],
        ['L', 'Gross Salary', 'Input (master)', 'Full-month gross as per appointment'],
        ['M', 'Salary Payable', '=ROUND(L*K/J,0)', 'Gross pro-rated for present days'],
        ['N', 'Basic', "=ROUND(M*{$R['basic_pct']}/100,0)", "{$R['basic_pct']}% of payable"],
        ['O', 'Spcl All.', '=M-N-P-Q-R-S-T', 'Balancing figure so components add up to payable'],
        ['P', 'HRA', "=ROUND({$R['hra_pct_of_basic']}%*N,0)", "{$R['hra_pct_of_basic']}% of Basic"],
        ['Q', 'Hostel Exp Allow', "=ROUND({$R['fixed_hostel']}*K/J,0)", 'Fixed amount pro-rated (per-employee amount if set in master)'],
        ['R', 'Child Edu Allow', "=ROUND({$R['fixed_cea']}*K/J,0)", 'Fixed amount pro-rated'],
        ['S', 'LTA', "=ROUND(N*1/{$R['lta_divisor']},0)", 'Basic ÷ ' . $R['lta_divisor']],
        ['T', 'Reimb Mobile Exp', "=ROUND({$R['fixed_mobile']}*K/J,0)", 'Fixed amount pro-rated'],
        ['U', 'Salary', '=SUM(N:T)', 'Equals Salary Payable'],
        ['V', 'Arrears', 'Input', 'Arrears + other one-time earnings'],
        ['W', 'Gross Salary', '=U+V', 'Gross for the month'],
        ['X', 'TDS', 'Value', 'Accounts figure if entered, else FY projection (new/old regime, rebate, surcharge, cess)'],
        ['Y', 'P.Tax', '=IF(B="F",IF(W<=25000,0,200),IF(W<=7500,0,IF(W<=10000,175,200)))', 'Maharashtra PT' . (!empty($R['pt_february_on']) ? '; ₹' . $R['pt_february'] . ' in February' : '')],
        ['Z', 'P. Fund', '=MIN(ROUND(N*' . $R['pf_rate'] . '%,0),' . $R['pf_cap_amount'] . ')', $R['pf_rate'] . '% of Basic, capped at ₹' . $R['pf_cap_amount']],
        ['AA–AD', 'Salary Adv / Short Ded / ACCS / Other', 'Input', 'From the monthly upload'],
        ['AE', 'Total Deduction', '=SUM(X:AD)', 'All deductions'],
        ['AF', 'Net Salary', '=ROUND(W-AE,0)', 'Amount credited to bank'],
    ];
    return ['header' => ['Column', 'Heading', 'Formula (row n)', 'Meaning'], 'rows' => $g, 'title' => 'How every column is calculated'];
}
