<?php
/* ============================================================================
 * ADYPU Payroll – calculation & validation engine
 * Every number on a salary slip is produced here, from:
 *   (1) the employee's monthly salary structure, (2) the month's attendance/LOP,
 *   (3) the rules HR / Accounts set on the Rules page.
 * ==========================================================================*/

const EARNINGS = [   // key => label on the slip (order = order on slip)
    'basic' => 'Basic', 'special' => 'Special Allowance', 'hra' => 'HRA',
    'hostel' => 'Hostel Expenditure Allowance', 'cea' => 'Children Education Allowance',
    'lta' => 'Leave Travel Allowance', 'mobile' => 'Reimbursement of Mobile', 'other_allow' => 'Other Allowance',
];
const DEDUCTIONS = ['tds' => 'Income Tax', 'pt' => 'Professional Tax', 'pf' => 'Provident Fund', 'salary_adv' => 'Salary Advance',
    'short_ded' => 'Short Deduction', 'accs' => 'ACCS membership fees deduction', 'other_deductions' => 'Other Deductions'];

function default_rules(): array {
    return [
        // --- salary structure method (HR)
        'structure_mode'    => 'formula',       // formula = ADYPU salary-sheet formulas from monthly gross | components = each component given
        'basic_pct'         => 50,              // N = ROUND(M*50%,0)
        'hra_pct_of_basic'  => 50,              // P = ROUND(50%*N,0)
        'lta_divisor'       => 12,              // S = ROUND(N/12,0)
        'fixed_hostel'      => 600,             // Q = ROUND(600*K/J,0)
        'fixed_cea'         => 200,             // R = ROUND(200*K/J,0)
        'fixed_mobile'      => 1000,            // T = ROUND(1000*K/J,0)
        // --- biometric attendance from ERP (HR)
        'weekly_off'        => [0, 6],          // 0 = Sunday … 6 = Saturday
        'holidays'          => [],              // ['2026-10-02', …] – detected days are suggested on import
        'auto_holidays'     => true,            // treat a weekday with almost nobody present as a holiday
        'holiday_detect_pct'=> 15,              // … "almost nobody" = fewer than this % of staff punched
        'full_day_hours'    => 6,               // worked ≥ 6 h  = full day
        'half_day_hours'    => 3,               // worked ≥ 3 h  = half day; less = absent
        'single_punch'      => 'present',       // in = out (forgot to punch out): present | half | absent
        'late_after'        => '',              // e.g. '09:45' – blank = late marks off
        'lates_per_halfday' => 3,               // every 3 late marks = 0.5 day LOP
        // leave types: paid ones keep salary, unpaid ones are LOP. Codes as used in the ERP leave module.
        'leave_types'       => [
            ['code' => 'CL', 'name' => 'Casual Leave', 'paid' => true], ['code' => 'ML', 'name' => 'Medical Leave', 'paid' => true],
            ['code' => 'OD', 'name' => 'Out Door Duty', 'paid' => true], ['code' => 'CO', 'name' => 'Compensatory Off', 'paid' => true],
            ['code' => 'EL', 'name' => 'Earned Leave', 'paid' => true], ['code' => 'VL', 'name' => 'Vacation', 'paid' => true],
            ['code' => 'SPL', 'name' => 'Special Leave', 'paid' => true], ['code' => 'MAT', 'name' => 'Maternity / Paternity', 'paid' => true],
            ['code' => 'LWP', 'name' => 'Leave Without Pay', 'paid' => false]],
        // --- attendance / LOP (HR)
        'days_basis'        => 'fixed30',       // fixed30 = every month 30 days (current ADYPU slips) | calendar = 28-31
        'lop_prorate_components' => ['basic', 'special', 'hra', 'hostel', 'cea', 'lta', 'mobile', 'other_allow'],
        'pending_leave_as_lop' => false,        // treat un-approved leave as LOP?
        'rounding'          => 'rupee',         // rupee | paise
        // --- PF (Accounts)
        'pf_enabled'        => true,
        'pf_rate'           => 12.0,            // % of PF wages
        'pf_wage_base'      => 'basic',         // basic | basic_da
        'pf_wage_ceiling'   => 0,               // optional cap on PF wages (0 = none)
        'pf_cap_amount'     => 3000,            // Z = MIN(ROUND(N*12%,0),3000)  – as in the ADYPU salary sheet
        'employer_pf_rate'  => 12.0,            // shown in cost-to-company report only
        // --- Professional Tax, Maharashtra
        'pt_enabled'        => true,
        'pt_slabs_male'     => [[7500, 0], [10000, 175], [null, 200]],   // monthly gross upper limit => PT
        'pt_slabs_female'   => [[25000, 0], [null, 200]],
        'pt_february_on'    => true,            // Maharashtra: ₹300 in February (the Excel sheet formula has no February rule)
        'pt_february'       => 300,
        // --- Income tax TDS (Accounts)
        'tds_mode'          => 'auto',          // auto = compute | upload = only from Excel column | none
        'tds_projection'    => 'fy',            // fy = actual YTD + projection (handles joiners) | flat12 = monthly gross × 12
        'fy_label'          => 'FY 2026-27',
        'new_regime'        => ['std' => 75000, 'rebate_limit' => 1200000, 'cess' => 4,
                                'slabs' => [[400000, 0], [800000, 5], [1200000, 10], [1600000, 15], [2000000, 20], [2400000, 25], [null, 30]]],
        'old_regime'        => ['std' => 50000, 'rebate_limit' => 500000, 'cess' => 4,
                                'slabs' => [[250000, 0], [500000, 5], [1000000, 20], [null, 30]]],
        'surcharge'         => [[5000000, 0], [10000000, 10], [20000000, 15], [null, 25]],
        'tds_exclude'       => [],              // components excluded from TDS projection, e.g. ['mobile'] (ADYPU currently taxes full gross)
        // --- validation (HR)
        'variance_alert_pct' => 10,             // flag if net changes > x % vs last month
        // --- bank payment (Accounts)
        'debit_account'     => '',
        'debit_bank_ifsc_prefix' => '',         // e.g. HDFC  → same-bank transfers marked IFT
        'rtgs_threshold'    => 200000,
        'narration'         => 'SALARY {MON} {YEAR}',
    ];
}

function rnd(float $v, array $R): float { return $R['rounding'] === 'paise' ? round($v, 2) : round($v); }

function slab_value(array $slabs, float $amount): float {
    foreach ($slabs as [$limit, $v]) if ($limit === null || $amount <= $limit) return (float)$v;
    return 0;
}

/** Annual income tax for a taxable income (after standard deduction). */
function annual_tax(float $taxable, array $regime, array $R): array {
    $tax = 0; $prev = 0;
    foreach ($regime['slabs'] as [$limit, $rate]) {
        $top = $limit ?? INF;
        if ($taxable > $prev) $tax += (min($taxable, $top) - $prev) * $rate / 100;
        if ($limit === null || $taxable <= $limit) break;
        $prev = $limit;
    }
    $rebate = 0;
    if ($taxable <= $regime['rebate_limit']) { $rebate = $tax; }
    elseif ($tax > $taxable - $regime['rebate_limit'] && ($regime['rebate_limit'] ?? 0) >= 1200000) {
        $rebate = $tax - ($taxable - $regime['rebate_limit']);  // marginal relief just above 12 L (new regime)
    }
    $tax -= $rebate;
    $sur = $tax * slab_value($R['surcharge'], $taxable) / 100;
    $cess = ($tax + $sur) * $regime['cess'] / 100;
    return ['taxable' => $taxable, 'tax' => $tax, 'rebate' => $rebate, 'surcharge' => $sur, 'cess' => $cess, 'total' => $tax + $sur + $cess];
}

function days_in(string $ym, array $R): int { return $R['days_basis'] === 'fixed30' ? 30 : (int)date('t', strtotime($ym . '-01')); }

/**
 * ADYPU salary-sheet method (structure_mode = 'formula') – identical to the Excel columns:
 *   M Salary Payable = ROUND(L*K/J,0)      L = monthly gross, K = present (paid) days, J = total days
 *   N Basic          = ROUND(M*50%,0)
 *   P HRA            = ROUND(50%*N,0)
 *   Q Hostel Exp     = ROUND(600*K/J,0)    R Child Edu = ROUND(200*K/J,0)    T Mobile = ROUND(1000*K/J,0)
 *   S LTA            = ROUND(N/12,0)
 *   O Special        = M-N-P-Q-R-S-T        (balancing figure)
 */
function formula_earnings(float $L, float $K, int $J, array $st, array $R): array {
    $fx = fn($k) => isset($st[$k]) && $st[$k] !== null && $st[$k] !== '' ? (float)$st[$k] : (float)$R['fixed_' . ($k === 'mobile' ? 'mobile' : $k)];
    $M = $J ? round($L * $K / $J) : 0;
    $N = round($M * $R['basic_pct'] / 100);
    $P = round($R['hra_pct_of_basic'] / 100 * $N);
    $Q = $J ? round($fx('hostel') * $K / $J) : 0;
    $Rc = $J ? round($fx('cea') * $K / $J) : 0;
    $S = round($N / max(1, (float)$R['lta_divisor']));
    $T = $J ? round($fx('mobile') * $K / $J) : 0;
    $O = $M - $N - $P - $Q - $Rc - $S - $T;
    return ['basic' => $N, 'special' => $O, 'hra' => $P, 'hostel' => $Q, 'cea' => $Rc, 'lta' => $S, 'mobile' => $T, 'other_allow' => 0, '_payable' => $M];
}
function monthly_gross(array $st, array $R): float {
    if ($R['structure_mode'] === 'formula') return (float)($st['gross_monthly'] ?? 0);
    return array_sum(array_map(fn($k) => (float)($st[$k] ?? 0), array_keys(EARNINGS)));
}

/**
 * Income-tax TDS for the month, projected over the financial year (April–March):
 *   annual income = actual gross already paid this FY (from payroll history; months before the module
 *                   was used are assumed at the current monthly gross) + this month + current gross × remaining months
 *   monthly TDS   = (annual tax − TDS already deducted this FY) ÷ months left including this one
 * A new joiner is projected only from the date of joining, so a mid-year joiner below the rebate pays nil.
 */
function project_tds(array $emp, array $st, array $R, string $ym, float $thisGross, array $prior): array {
    $regimeKey = ($emp['tax_regime'] ?? 'new') === 'old' ? 'old_regime' : 'new_regime'; $regime = $R[$regimeKey];
    $full = monthly_gross($st, $R);
    $y = (int)substr($ym, 0, 4); $m = (int)substr($ym, 5, 2); $fy = $m >= 4 ? $y : $y - 1;
    $months = []; for ($i = 0; $i < 12; $i++) $months[] = date('Y-m', mktime(0, 0, 0, 4 + $i, 1, $fy));
    $doj = !empty($emp['doj']) ? substr($emp['doj'], 0, 7) : $months[0];
    $income = 0; $paidTds = 0; $noData = 0; $employed = 0; $future = 0; $actualMonths = 0;
    foreach ($months as $mm) {
        if ($mm < $doj) continue; $employed++;
        if ($mm < $ym) { if (isset($prior[$mm])) { $income += $prior[$mm]['gross']; $paidTds += $prior[$mm]['tds']; $actualMonths++; } else { $income += $full; $noData++; } }
        elseif ($mm === $ym) $income += $thisGross;
        else { $income += $full; $future++; }
    }
    if ($R['tds_projection'] === 'flat12') { $income = $full * 12; $employed = 12; $noData = 0; $paidTds = 0; $future = 11; $actualMonths = 0; }
    $excl = array_sum(array_map(fn($k) => $R['structure_mode'] === 'formula' && in_array($k, ['hostel', 'cea', 'mobile']) ? (float)($st[$k] ?? $R['fixed_' . $k] ?? 0) : (float)($st[$k] ?? 0), $R['tds_exclude'])) * $employed;
    $ded = $regime['std'] + ($regimeKey === 'old_regime' ? (float)($st['old_regime_deductions'] ?? 0) : 0);
    $calc = annual_tax(max(0, $income - $excl - $ded), $regime, $R);
    if ($noData) $paidTds += $calc['total'] * $noData / max(1, $employed);
    $left = $future + 1;
    $tds = max(0, rnd(($calc['total'] - $paidTds) / $left, $R));
    return [$tds, $calc + ['source' => 'Auto (' . ($regimeKey === 'old_regime' ? 'Old' : 'New') . ' regime, ' . $R['fy_label'] . ', FY projection)',
        'annual_income' => $income, 'deductions' => $ded, 'tds_already' => round($paidTds), 'months_left' => $left, 'months_employed' => $employed]];
}

/**
 * Compute one employee's salary for a month.
 * $prior = this employee's earlier months of the same FY: ['2026-08' => ['gross'=>…, 'tds'=>…], …]
 */
function compute_salary(array $emp, array $st, ?array $att, string $ym, array $R, array $prior = []): array {
    $days = (int)($att['days_in_month'] ?? 0) ?: days_in($ym, $R);
    $lop = (float)($att['lop_days'] ?? 0);
    if (!empty($R['pending_leave_as_lop'])) $lop += (float)($att['pending_leaves'] ?? 0);
    // joining mid-month without attendance: unpaid days before DOJ
    if (!$att && !empty($emp['doj']) && substr($emp['doj'], 0, 7) === $ym) $lop = max($lop, (int)substr($emp['doj'], 8, 2) - 1);
    $lop = max(0, min($lop, $days));
    $paid = $days - $lop;
    $fullGross = monthly_gross($st, $R);

    if ($R['structure_mode'] === 'formula') {
        $earn = formula_earnings($fullGross, $paid, $days, $st, $R); $payable = $earn['_payable']; unset($earn['_payable']);
    } else {
        $factor = $days ? $paid / $days : 0; $earn = [];
        foreach (EARNINGS as $k => $lbl) { $f = (float)($st[$k] ?? 0); $earn[$k] = in_array($k, $R['lop_prorate_components'], true) ? rnd($f * $factor, $R) : $f; }
        $payable = array_sum($earn);
    }
    $earn['arrears'] = (float)($att['arrears'] ?? 0);
    $earn['other_earnings'] = (float)($att['other_earnings'] ?? 0);
    $gross = array_sum($earn);                                          // W = U + V
    $lopAmount = $fullGross - $payable;

    // ---- PF  Z = MIN(ROUND(N*12%,0), 3000)
    $pf = 0; $pfBase = $earn['basic'];
    if ((float)$R['pf_wage_ceiling'] > 0) $pfBase = min($pfBase, (float)$R['pf_wage_ceiling']);
    if ($R['pf_enabled'] && (int)($emp['pf_applicable'] ?? 1) === 1) {
        if (isset($st['pf_fixed']) && $st['pf_fixed'] !== null && $st['pf_fixed'] !== '') $pf = (float)$st['pf_fixed'];
        else { $pf = round($pfBase * $R['pf_rate'] / 100); if ((float)$R['pf_cap_amount'] > 0) $pf = min($pf, (float)$R['pf_cap_amount']); }
    }
    $erpf = $pf ? min(round($pfBase * $R['employer_pf_rate'] / 100), (float)$R['pf_cap_amount'] > 0 ? (float)$R['pf_cap_amount'] : INF) : 0;
    // ---- Professional Tax  Y = IF(B="M",IF(W<=7500,0,IF(W<=10000,175,200)),IF(B="F",IF(W<=25000,0,200),""))
    $pt = 0;
    if ($R['pt_enabled'] && (int)($emp['pt_applicable'] ?? 1) === 1) {
        $female = strtoupper(substr((string)($emp['gender'] ?? ''), 0, 1)) === 'F';
        $pt = slab_value($female ? $R['pt_slabs_female'] : $R['pt_slabs_male'], $gross);
        if ($pt == 200 && substr($ym, 5, 2) === '02' && !empty($R['pt_february_on'])) $pt = (float)$R['pt_february'];
    }
    // ---- TDS  X (Accounts' figure from Excel wins; else fixed; else auto FY projection)
    $tdsCalc = null; $tds = 0;
    if ($att && isset($att['tds_override']) && $att['tds_override'] !== null && $att['tds_override'] !== '') { $tds = (float)$att['tds_override']; $tdsCalc = ['source' => 'Entered by Accounts (Excel)']; }
    elseif (isset($st['tds_fixed']) && $st['tds_fixed'] !== null && $st['tds_fixed'] !== '') { $tds = (float)$st['tds_fixed']; $tdsCalc = ['source' => 'Fixed in salary structure']; }
    elseif ($R['tds_mode'] === 'auto') [$tds, $tdsCalc] = project_tds($emp, $st, $R, $ym, $gross, $prior);

    $deds = ['tds' => $tds, 'pt' => $pt, 'pf' => $pf, 'salary_adv' => (float)($att['salary_adv'] ?? 0), 'short_ded' => (float)($att['short_ded'] ?? 0),
             'accs' => (float)($att['accs'] ?? 0), 'other_deductions' => (float)($att['other_deductions'] ?? 0)];
    $totalDed = array_sum($deds);                                       // AE = SUM(X:AD)
    return ['earnings' => $earn, 'deductions' => $deds, 'gross' => $gross, 'full_gross' => $fullGross, 'payable' => $payable, 'lop_amount' => $lopAmount,
            'total_ded' => $totalDed, 'net' => round($gross - $totalDed), 'days' => $days, 'payable_days' => $paid, 'lop_days' => $lop,  // AF = ROUND(W-AE,0)
            'present_days' => (float)($att['present_days'] ?? $paid), 'tds_calc' => $tdsCalc, 'employer_pf' => $erpf, 'mode' => $R['structure_mode']];
}

/** Data-quality and anomaly checks shown on the Validate step. */
function validate_line(array $emp, ?array $st, ?array $att, ?array $calc, ?array $prev, array $R): array {
    $f = [];
    if (!$st || monthly_gross($st, $R) <= 0) $f[] = ['danger', 'NO_STRUCTURE', 'Monthly gross salary missing / zero'];
    if ($calc && $calc['earnings']['special'] < 0) $f[] = ['danger', 'NEG_SPECIAL', 'Special allowance negative – gross too low for fixed allowances'];
    if (!in_array(strtoupper(substr((string)($emp['gender'] ?? ''), 0, 1)), ['M', 'F'])) $f[] = ['warning', 'NO_GENDER', 'Gender (M/F) missing – PT taken as male slab'];
    if (!empty($emp['doj']) && substr($emp['doj'], 0, 7) === ($calc ? ($GLOBALS['__pr_ym'] ?? '') : '')) $f[] = ['warning', 'NEW_JOINER', 'Joined this month (' . date('d/m/Y', strtotime($emp['doj'])) . ') – check present days'];
    if (!$att) $f[] = ['danger', 'NO_ATTENDANCE', 'Attendance not uploaded for this month'];
    if (empty($emp['bank_ac'])) $f[] = ['danger', 'NO_BANK', 'Bank account number missing'];
    if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', strtoupper((string)($emp['ifsc'] ?? '')))) $f[] = ['danger', 'BAD_IFSC', 'IFSC missing or invalid'];
    if (!preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', strtoupper((string)($emp['pan'] ?? '')))) $f[] = ['warning', 'NO_PAN', 'PAN missing/invalid – TDS at 20% may apply (Sec 206AA)'];
    if ($att) {
        $days = (int)($att['days_in_month'] ?: 0);
        $sum = (float)$att['present_days'] + (float)$att['paid_leaves'] + (float)$att['holidays'] + (float)$att['lop_days'];
        if ($days && $sum > 0 && abs($sum - $days) > 0.01) $f[] = ['warning', 'DAYS_MISMATCH', "Present+Leave+Holiday+LOP = $sum ≠ $days days"];
        if ((float)$att['lop_days'] > ($days ?: 31)) $f[] = ['danger', 'LOP_EXCEEDS', 'LOP days exceed days in month'];
        if ((int)$att['pending_leaves'] > 0) $f[] = ['warning', 'PENDING_LEAVE', $att['pending_leaves'] . ' leave(s) pending approval'];
    }
    if ($calc) {
        if ($calc['net'] <= 0) $f[] = ['danger', 'NEG_NET', 'Net salary is zero or negative'];
        if ($prev && (float)$prev['net'] > 0) {
            $chg = ($calc['net'] - (float)$prev['net']) / (float)$prev['net'] * 100;
            if (abs($chg) > $R['variance_alert_pct']) $f[] = ['warning', 'VARIANCE', sprintf('Net %s %.1f%% vs last month (₹%s)', $chg > 0 ? 'up' : 'down', abs($chg), inr($prev['net'], 0))];
        }
    }
    return $f;
}

/** Run (or re-run) payroll for a month. Returns summary. */
function run_payroll(string $ym, string $by): array {
    $R = rules();
    $run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);
    if ($run && in_array($run['status'], ['locked', 'paid'], true)) throw new RuntimeException('Payroll for ' . month_label($ym) . ' is locked. Unlock first (admin).');
    $prevYm = date('Y-m', strtotime($ym . '-01 -1 month'));
    $emps = rows('SELECT * FROM ' . T('employees') . " WHERE status='Active' ORDER BY school, emp_id");
    $sts = []; foreach (rows('SELECT * FROM ' . T('structure')) as $s) $sts[$s['emp_id']] = $s;
    $atts = []; foreach (rows('SELECT * FROM ' . T('attendance') . ' WHERE month=?', [$ym]) as $a) $atts[$a['emp_id']] = $a;
    $prevs = []; foreach (rows('SELECT emp_id, net FROM ' . T('lines') . ' WHERE month=?', [$prevYm]) as $p) $prevs[$p['emp_id']] = $p;
    $notes = []; foreach (rows('SELECT emp_id, hr_note FROM ' . T('lines') . ' WHERE month=?', [$ym]) as $n) $notes[$n['emp_id']] = $n['hr_note'];
    $GLOBALS['__pr_ym'] = $ym;
    $fyStart = (substr($ym, 5, 2) >= '04' ? substr($ym, 0, 4) : (string)((int)substr($ym, 0, 4) - 1)) . '-04';
    $prior = []; foreach (rows('SELECT emp_id, month, gross, data FROM ' . T('lines') . ' WHERE month>=? AND month<?', [$fyStart, $ym]) as $p) {
        $d = json_decode($p['data'], true); $prior[$p['emp_id']][$p['month']] = ['gross' => (float)$p['gross'], 'tds' => (float)($d['deductions']['tds'] ?? 0)]; }

    $pdo = db(); $pdo->beginTransaction();
    q('DELETE FROM ' . T('lines') . ' WHERE month=?', [$ym]);
    $tot = ['employees' => 0, 'gross' => 0, 'deductions' => 0, 'net' => 0, 'pf' => 0, 'pt' => 0, 'tds' => 0, 'flags_red' => 0, 'flags_amber' => 0];
    $ins = $pdo->prepare('INSERT INTO ' . T('lines') . ' (month, emp_id, school, department, gross, deductions, net, payable_days, lop_days, data, flags, hr_note, pay_status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($emps as $e) {
        $st = $sts[$e['emp_id']] ?? null; $att = $atts[$e['emp_id']] ?? null;
        $calc = $st ? compute_salary($e, $st, $att, $ym, $R, $prior[$e['emp_id']] ?? []) : null;
        $flags = validate_line($e, $st, $att, $calc, $prevs[$e['emp_id']] ?? null, $R);
        $hold = (int)($att['pay_hold'] ?? 0);
        if ($hold) $flags[] = ['warning', 'ON_HOLD', 'Payment on hold – excluded from the bank file until released'];
        foreach ($flags as $fl) $fl[0] === 'danger' ? $tot['flags_red']++ : ($fl[1] === 'ON_HOLD' ? null : $tot['flags_amber']++);
        $ins->execute([$ym, $e['emp_id'], $e['school'], $e['department'], $calc['gross'] ?? 0, $calc['total_ded'] ?? 0, $calc['net'] ?? 0,
            $calc['payable_days'] ?? 0, $calc['lop_days'] ?? 0, json_encode($calc), json_encode($flags), $notes[$e['emp_id']] ?? null, $hold ? 'hold' : 'pending']);
        if ($calc) { $tot['employees']++; $tot['gross'] += $calc['gross']; $tot['deductions'] += $calc['total_ded']; $tot['net'] += $calc['net'];
            $tot['pf'] += $calc['deductions']['pf']; $tot['pt'] += $calc['deductions']['pt']; $tot['tds'] += $calc['deductions']['tds']; }
    }
    // employees present in attendance sheet but not in master
    $orphans = array_diff(array_keys($atts), array_column($emps, 'emp_id'));
    $tot['orphans'] = array_values($orphans);
    q('REPLACE INTO ' . T('runs') . ' (month, status, calculated_by, calculated_at, rules_snapshot, totals) VALUES (?,?,?,?,?,?)',
      [$ym, 'calculated', $by, date('Y-m-d H:i:s'), json_encode($R), json_encode($tot)]);
    $pdo->commit();
    return $tot;
}

/** Workflow transitions: who can move a run from which state to which. */
function workflow(): array {
    return [
        'hr_verify' => ['from' => ['calculated'], 'to' => 'hr_verified', 'perm' => 'hr_verify', 'label' => 'HR Verify', 'col' => 'verified'],
        'approve'   => ['from' => ['hr_verified'], 'to' => 'approved', 'perm' => 'approve', 'label' => 'Accounts Approve', 'col' => 'approved'],
        'lock'      => ['from' => ['approved'], 'to' => 'locked', 'perm' => 'lock', 'label' => 'Finalize & Lock', 'col' => 'locked'],
        'reject'    => ['from' => ['hr_verified', 'approved'], 'to' => 'calculated', 'perm' => 'process', 'label' => 'Send back', 'col' => null],
        'unlock'    => ['from' => ['locked'], 'to' => 'approved', 'perm' => 'admin', 'label' => 'Unlock (admin)', 'col' => null],
    ];
}

function slip_data(string $ym, string $empId): ?array {
    $l = row('SELECT * FROM ' . T('lines') . ' WHERE month=? AND emp_id=?', [$ym, $empId]);
    $e = row('SELECT * FROM ' . T('employees') . ' WHERE emp_id=?', [$empId]);
    if (!$l || !$e) return null;
    $c = json_decode($l['data'], true); if (!$c) return null;
    return ['emp' => $e, 'calc' => $c, 'line' => $l, 'run' => row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym])];
}
