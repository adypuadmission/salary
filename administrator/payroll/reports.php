<?php
/* Step 9: Excel generation – school-wise, department-wise, university-wide, statutory (PF / PT / TDS). */
require __DIR__ . '/inc/bootstrap.php';
require_perm('reports');
require_once __DIR__ . '/inc/sheet_export.php';
$ym = current_month(); $_SESSION['pr_month'] = $ym;
$run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);

function register(string $ym, ?string $school = null): array {
    $hdr = ['Emp ID', 'Employee Name', 'School', 'Department', 'Designation', 'Days', 'LOP Days', 'Paid Days'];
    foreach (EARNINGS as $l) $hdr[] = $l; array_push($hdr, 'Arrears', 'Other Earnings', 'GROSS', 'Income Tax (TDS)', 'Professional Tax', 'Provident Fund', 'Salary Advance', 'Short Deduction', 'ACCS', 'Other Deductions', 'TOTAL DEDUCTIONS', 'NET SALARY', 'Bank A/c', 'IFSC', 'PAN', 'Checks', 'HR Note');
    $rows = [];
    foreach (rows('SELECT l.*, e.name, e.designation, e.bank_ac, e.ifsc, e.pan FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id WHERE l.month=?' . ($school !== null ? ' AND l.school=?' : '') . ' ORDER BY l.school, l.department, l.emp_id', $school !== null ? [$ym, $school] : [$ym]) as $l) {
        $c = json_decode($l['data'], true); if (!$c) continue;
        $r = [$l['emp_id'], $l['name'], $l['school'], $l['department'], $l['designation'], $c['days'], 0 + $c['lop_days'], 0 + $c['payable_days']];
        foreach (EARNINGS as $k => $_) $r[] = (float)$c['earnings'][$k];
        array_push($r, (float)$c['earnings']['arrears'], (float)$c['earnings']['other_earnings'], (float)$c['gross'], (float)$c['deductions']['tds'], (float)$c['deductions']['pt'],
            (float)$c['deductions']['pf'], (float)($c['deductions']['salary_adv'] ?? 0), (float)($c['deductions']['short_ded'] ?? 0), (float)$c['deductions']['accs'], (float)$c['deductions']['other_deductions'], (float)$c['total_ded'], (float)$c['net'],
            (string)$l['bank_ac'], (string)$l['ifsc'], (string)$l['pan'], implode(', ', array_column(json_decode($l['flags'], true) ?: [], 1)), (string)$l['hr_note']);
        $rows[] = $r;
    }
    return ['header' => $hdr, 'rows' => $rows, 'money' => range(8, 8 + count(EARNINGS) + 11), 'totals' => true];
}
function summary(string $ym, string $by): array {
    $rows = array_map(fn($r) => [$r['k'] ?: '—', (int)$r['n'], (float)$r['g'], (float)$r['d'], (float)$r['nt']],
        rows("SELECT $by AS k, COUNT(*) n, SUM(gross) g, SUM(deductions) d, SUM(net) nt FROM " . T('lines') . " WHERE month=? GROUP BY $by ORDER BY $by", [$ym]));
    return ['header' => [$by === 'school' ? 'School' : 'Department', 'Employees', 'Gross', 'Deductions', 'Net'], 'rows' => $rows, 'money' => [2, 3, 4], 'totals' => true];
}
$tag = date('M_Y', strtotime($ym . '-01')); $T = fn($s) => $s . ' – ' . month_label($ym) . ' – ' . $CFG['org']['name'] . ($run && in_array($run['status'], ['locked', 'paid']) ? '' : '  [DRAFT]');
if (isset($_GET['type'])) {
    $type = $_GET['type'];
    audit('export_' . $type, $_GET['school'] ?? '', $ym);
    if ($type === 'salary_sheet') {                       // ADYPU layout with live formulas
        $R = json_decode((string)$run['rules_snapshot'], true) ?: rules(); $sheets = [];
        $cats = array_column(rows('SELECT DISTINCT e.staff_category c FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id WHERE l.month=? ORDER BY c DESC', [$ym]), 'c');
        $sch = $_GET['school'] ?? null;
        foreach ($cats ?: [''] as $c) $sheets[$c ?: 'All Staff'] = adypu_sheet($ym, (string)$c, $sch);
        $sheets['Formula Guide'] = formula_guide($R);
        xlsx_download('Salary_ADYPU_' . strtoupper(date('M_Y', strtotime($ym . '-01'))) . ($sch ? '_' . preg_replace('/\W+/', '_', $sch) : '') . '.xlsx', $sheets);
    }
    if ($type === 'university') {
        $sheets = ['Summary' => summary($ym, 'school') + ['title' => $T('University-wide salary summary')], 'All Employees' => register($ym) + ['title' => $T('Salary register')]];
        foreach (rows('SELECT DISTINCT school FROM ' . T('lines') . ' WHERE month=? ORDER BY school', [$ym]) as $s) $sheets[mb_substr($s['school'] ?: 'Unassigned', 0, 31)] = register($ym, $s['school']) + ['title' => $T($s['school'])];
        xlsx_download("ADYPU_Salary_University_$tag.xlsx", $sheets);
    }
    if ($type === 'school') { $s = $_GET['school'] ?? ''; xlsx_download('ADYPU_Salary_' . preg_replace('/\W+/', '_', $s) . "_$tag.xlsx", [mb_substr($s ?: 'School', 0, 31) => register($ym, $s) + ['title' => $T($s)]]); }
    if ($type === 'department') xlsx_download("ADYPU_Salary_Departmentwise_$tag.xlsx", ['Department summary' => summary($ym, 'department') + ['title' => $T('Department-wise summary')]]);
    if ($type === 'pf') {
        $rows = []; $R = rules();
        foreach (rows('SELECT l.*, e.uan, e.name FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id WHERE l.month=?', [$ym]) as $l) { $c = json_decode($l['data'], true); if (!$c || !$c['deductions']['pf']) continue;
            $epfw = min($c['earnings']['basic'], (float)$R['pf_wage_ceiling'] ?: INF); $epsw = min($c['earnings']['basic'], 15000);
            $rows[] = [(string)$l['uan'], $l['name'], (float)$c['gross'], (float)$epfw, (float)$epsw, (float)$epsw, (float)$c['deductions']['pf'], round($epsw * 0.0833), round($c['employer_pf'] - round($epsw * 0.0833)), 0 + $c['lop_days'], 0]; }
        xlsx_download("PF_ECR_$tag.xlsx", ['ECR' => ['header' => ['UAN', 'Member Name', 'Gross Wages', 'EPF Wages', 'EPS Wages', 'EDLI Wages', 'EPF Contribution (EE)', 'EPS Contribution (ER)', 'EPF-EPS Diff (ER)', 'NCP Days', 'Refund of Advances'], 'rows' => $rows, 'money' => [2, 3, 4, 5, 6, 7, 8], 'totals' => true, 'title' => $T('PF ECR working (verify against EPFO format before upload)')]]);
    }
    if ($type === 'pt_tds') {
        $rows = []; foreach (rows('SELECT l.*, e.name, e.pan, e.tax_regime FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id WHERE l.month=? ORDER BY l.emp_id', [$ym]) as $l) { $c = json_decode($l['data'], true); if (!$c) continue;
            $rows[] = [$l['emp_id'], $l['name'], (string)$l['pan'], strtoupper($l['tax_regime']), (float)$c['gross'], (float)$c['deductions']['pt'], (float)$c['deductions']['tds'], $c['tds_calc']['source'] ?? '', (float)($c['tds_calc']['taxable'] ?? 0)]; }
        xlsx_download("PT_TDS_$tag.xlsx", ['PT & TDS' => ['header' => ['Emp ID', 'Name', 'PAN', 'Regime', 'Gross', 'Professional Tax', 'TDS', 'TDS basis', 'Projected annual taxable'], 'rows' => $rows, 'money' => [4, 5, 6, 8], 'totals' => true, 'title' => $T('Professional Tax & TDS (for 24Q / PT return)')]]);
    }
    redirect('reports.php');
}
page_head('Excel Reports');
echo month_picker($ym, '<span class="ml-2">' . status_badge($run['status'] ?? null) . '</span>');
if (!$run) { echo '<div class="alert alert-info">Calculate payroll for this month first.</div>'; page_foot(); exit; }
if (!in_array($run['status'], ['locked', 'paid'])) echo '<div class="alert alert-warning py-2">Payroll not finalized yet – files are marked <b>[DRAFT]</b>.</div>';
$card = fn($href, $ico, $col, $t, $d) => "<div class='col-md-6 col-xl-4 mb-3'><a href='$href' class='text-dark'><div class='kpi' style='--c:$col'><i class='fas $ico ic'></i><div class='val' style='font-size:17px'>$t</div><div class='sub'>$d</div></div></a></div>";
echo '<div class="row">';
echo $card("?type=salary_sheet&month=$ym", 'fa-table', '#1d6f42', 'ADYPU Salary Sheet (with formulas)', 'Teaching / Non-Teaching sheets, columns A–AG, live Excel formulas + formula guide');
echo $card("?type=university&month=$ym", 'fa-university', '#7F1F5D', 'University-wide salary Excel', 'Summary sheet + all employees + one sheet per school');
echo $card("?type=department&month=$ym", 'fa-sitemap', '#3c8dbc', 'Department-wise summary', 'Head-count, gross, deductions, net by department');
echo $card("?type=pf&month=$ym", 'fa-piggy-bank', '#6f42c1', 'PF ECR working', 'UAN-wise EPF / EPS wages and contributions');
echo $card("?type=pt_tds&month=$ym", 'fa-landmark', '#F89621', 'PT & TDS statement', 'For PT return and 24Q working');
echo $card("payment.php?month=$ym", 'fa-money-check-alt', '#28a745', 'Bank payment file', 'NEFT/RTGS bulk upload file (after lock)');
echo $card("payslip.php?month=$ym&all=1", 'fa-print', '#dc3545', 'Print all salary slips', 'One A4 page per employee – save as PDF');
echo '</div><div class="card card-top"><div class="card-header">School-wise Excel</div><div class="card-body p-0"><table class="table table-sm mb-0"><tbody>';
foreach (rows('SELECT school, COUNT(*) n, SUM(net) nt FROM ' . T('lines') . ' WHERE month=? GROUP BY school ORDER BY school', [$ym]) as $s)
    echo '<tr><td>' . h($s['school']) . "</td><td class='text-right'>{$s['n']} staff</td><td class='money'>₹" . inr($s['nt'], 0) . "</td><td class='text-right'><a class='btn btn-sm btn-outline-success py-0' href='?type=school&month=$ym&school=" . urlencode((string)$s['school']) . "'><i class='fas fa-file-excel'></i> Excel</a> <a class='btn btn-sm btn-outline-success py-0' href='?type=salary_sheet&month=$ym&school=" . urlencode((string)$s['school']) . "'><i class='fas fa-table'></i> Formula sheet</a> <a class='btn btn-sm btn-outline-secondary py-0' target='_blank' href='payslip.php?month=$ym&school=" . urlencode((string)$s['school']) . "'><i class='fas fa-print'></i> Slips</a></td></tr>";
echo '</tbody></table></div></div>';
page_foot();
