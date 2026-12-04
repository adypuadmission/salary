<?php
/* DEMO ONLY – fills the module with sample staff and 3 closed months, and writes sample Excel files.
 *   php tools/seed_demo.php            (refuses to run if real data exists)
 * Never run on the production database. */
if (PHP_SAPI !== 'cli') exit('CLI only');
$_SERVER['REMOTE_ADDR'] = 'cli';
require __DIR__ . '/../inc/bootstrap.php';
if ((int)val('SELECT COUNT(*) FROM ' . T('employees')) > 0 && !in_array('--force', $argv)) exit("Employees already exist – not seeding.\n");
mt_srand(2026);
$schools = ['School Of Engineering' => ['Computer Engineering', 'Mechanical Engineering', 'Civil Engineering', 'AI & Data Science'], 'School Of Management' => ['MBA', 'BBA'],
            'School Of Design' => ['Product Design', 'Fashion Design'], 'School Of Law' => ['Law'], 'School Of Pharmacy' => ['Pharmaceutics', 'Pharmacology'], 'Administration' => ['Registrar Office', 'Accounts', 'HR']];
$first = ['Aarti', 'Rahul', 'Sneha', 'Vikram', 'Pooja', 'Sachin', 'Neha', 'Amol', 'Kavita', 'Rohan', 'Meera', 'Ajay', 'Shweta', 'Nitin', 'Prachi', 'Ganesh', 'Anjali', 'Suresh', 'Komal', 'Manoj', 'Deepa', 'Kiran', 'Swati', 'Yogesh', 'Rupali', 'Mahesh', 'Vaishali', 'Sandeep', 'Pallavi', 'Tushar', 'Rekha', 'Omkar', 'Seema', 'Vivek', 'Madhuri', 'Akash', 'Shital', 'Prasad'];
$last = ['Patil', 'Deshmukh', 'Kulkarni', 'Jadhav', 'Pawar', 'Shinde', 'Joshi', 'Gaikwad', 'More', 'Chavan', 'Bhosale', 'Kale', 'Shirke', 'Wagh', 'Salunkhe', 'Mane'];
$desig = [['Professor', 120000], ['Associate Professor', 85000], ['Assistant Professor', 48000], ['Assistant Professor', 45000], ['Lab Assistant', 18000], ['Office Executive', 22000]];
$fem = ['Aarti', 'Sneha', 'Pooja', 'Neha', 'Kavita', 'Meera', 'Shweta', 'Prachi', 'Anjali', 'Komal', 'Deepa', 'Swati', 'Rupali', 'Vaishali', 'Pallavi', 'Rekha', 'Seema', 'Madhuri', 'Shital'];
$banks = [['HDFC Bank', 'HDFC0001234'], ['State Bank of India', 'SBIN0005943'], ['ICICI Bank', 'ICIC0000105'], ['Bank of Maharashtra', 'MAHB0000123']];
$master = [];
// demo admin / reference employee (fictional figures)
$master[] = ['emp_id' => 'SE1808', 'name' => 'Dr. Demo Dean', 'school' => 'School Of Engineering', 'department' => 'Dean Office', 'designation' => 'Dean And Professor', 'staff_category' => 'Teaching', 'gross_monthly' => 180000,
    'doj' => '22/09/2025', 'gender' => 'M', 'tax_regime' => 'new', ];
$i = 0;
foreach ($schools as $s => $deps) {
    $n = $s === 'School Of Engineering' ? 14 : ($s === 'Administration' ? 5 : 7);
    for ($k = 0; $k < $n; $k++, $i++) {
        $f = $first[mt_rand(0, count($first) - 1)]; $d = $s === 'Administration' ? $desig[mt_rand(4, 5)] : $desig[min(5, (int)floor(pow(mt_rand(0, 1000) / 1000, 1.6) * 5))];
        $basic = round($d[1] * (0.9 + mt_rand(0, 30) / 100) / 100) * 100; $b = $banks[mt_rand(0, 3)];
        $master[] = ['emp_id' => sprintf('%s%04d', strtoupper(substr(str_replace('School Of ', '', $s), 0, 2)), 1100 + $i * 7), 'name' => (in_array($d[0], ['Professor', 'Associate Professor']) ? 'Dr. ' : '') . "$f " . $last[mt_rand(0, count($last) - 1)],
            'school' => $s, 'department' => $deps[mt_rand(0, count($deps) - 1)], 'designation' => $d[0], 'staff_category' => in_array($d[0], ['Lab Assistant', 'Office Executive']) ? 'Non-Teaching' : 'Teaching', 'doj' => sprintf('%02d/%02d/%d', mt_rand(1, 28), mt_rand(1, 12), mt_rand(2012, 2025)),
            'gender' => in_array($f, $fem) ? 'F' : 'M', 'pan' => chr(65 + mt_rand(0, 25)) . chr(65 + mt_rand(0, 25)) . chr(65 + mt_rand(0, 25)) . 'P' . chr(65 + mt_rand(0, 25)) . mt_rand(1000, 9999) . chr(65 + mt_rand(0, 25)),
            'uan' => (string)mt_rand(100000000000, 101999999999), 'pf_no' => 'MH/PUN/0123456/000/' . str_pad((string)(1000 + $i), 7, '0', STR_PAD_LEFT), 'bank_name' => $b[0],
            'bank_ac' => (string)mt_rand(10000000000, 99999999999), 'ifsc' => $b[1], 'email' => strtolower($f) . ".demo$i@adypu.edu.in", 'tax_regime' => mt_rand(0, 9) ? 'new' : 'old',
            'gross_monthly' => round($basic * 2 / 100) * 100,
            'old_regime_deductions' => 150000];
    }
}
// one deliberate data problem for the validation demo: missing IFSC
$master[9]['ifsc'] = '';
import_master($master);
$demoDir = __DIR__ . '/../sample_data'; @mkdir($demoDir);
xlsx_write("$demoDir/1_Employee_Master_Salary_Structure.xlsx", template_sheets('master', '2026-11'));
$users = [['SE1808', 'admin'], ['HR01', 'hr'], ['ACC01', 'accounts']];
foreach ($users as [$id, $r]) q('REPLACE INTO ' . T('users') . ' (emp_id,name,role,school_scope,password_hash,created_at) VALUES (?,?,?,?,?,?)',
    [$id, $id === 'SE1808' ? 'Dr. Demo Dean' : ($r === 'hr' ? 'HR Officer (demo)' : 'Accounts Officer (demo)'), $r, '', password_hash(getenv('PAYROLL_DEMO_PASSWORD') ?: 'Demo@2026', PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
$_SESSION['pr_user'] = 'SE1808';
foreach (['2026-08', '2026-09', '2026-10', '2026-11'] as $mi => $ym) {
    $att = [];
    foreach ($master as $e) { $lop = mt_rand(0, 100) < 12 ? mt_rand(1, 3) : 0; $pl = mt_rand(0, 3);
        $att[] = ['emp_id' => $e['emp_id'], 'days_in_month' => 30, 'present_days' => 30 - $lop - $pl - 4, 'paid_leaves' => $pl, 'holidays' => 4, 'lop_days' => $e['emp_id'] === 'SE1808' ? 0 : $lop,
                  'pending_leaves' => $ym === '2026-11' && mt_rand(0, 30) === 1 ? 1 : 0, 'arrears' => $ym === '2026-11' && mt_rand(0, 12) === 1 ? 5000 : 0, 'accs' => mt_rand(0, 6) ? 0 : 500, 'salary_adv' => mt_rand(0, 20) ? 0 : 5000, 'short_ded' => 0, 'other_deductions' => 0];
        if ($e['emp_id'] === 'SE1808') { $x = count($att) - 1; $att[$x]['present_days'] = 30 - $pl - 4; $att[$x]['accs'] = 0; $att[$x]['salary_adv'] = 0; $att[$x]['arrears'] = 0; $att[$x]['pending_leaves'] = 0; } }
    if ($ym === '2026-10') foreach ([3, 17, 25] as $x) { $master[$x]['gross_monthly'] = round($master[$x]['gross_monthly'] * 1.08 / 100) * 100; import_master([$master[$x]]); }  // increments
    if ($ym === '2026-11') { xlsx_write("$demoDir/2_Attendance_November_2026.xlsx", ['Attendance_2026_11' => template_sheets('attendance', $ym)['Attendance_2026_11']]);
        // fill the generated template's numbers from $att for the sample file
        $sheet = template_sheets('attendance', $ym)['Attendance_2026_11']; $map = []; foreach ($att as $a) $map[$a['emp_id']] = $a;
        foreach ($sheet['rows'] as &$r) { $a = $map[$r[0]] ?? null; if ($a) { $r[3] = $a['present_days']; $r[4] = $a['paid_leaves']; $r[5] = $a['holidays']; $r[6] = $a['lop_days']; $r[8] = $a['pending_leaves']; $r[9] = $a['arrears']; $r[11] = $a['salary_adv']; $r[13] = $a['accs']; } } unset($r);
        xlsx_write("$demoDir/2_Attendance_November_2026.xlsx", ['Attendance_2026_11' => $sheet]); continue; }   // November is left for the live demo
    import_attendance($att, $ym);
    run_payroll($ym, 'HR01');
    q('UPDATE ' . T('lines') . " SET hr_note='Bank details to be updated' WHERE month=? AND flags LIKE '%danger%'", [$ym]);
    $t = fn($d) => "$ym-" . sprintf('%02d', $d) . ' 1' . $d % 8 . ':00:00';
    q('UPDATE ' . T('runs') . " SET status='paid', verified_by='HR01', verified_at=?, approved_by='ACC01', approved_at=?, locked_by='ACC01', locked_at=?, paid_by='ACC01', paid_at=?, payment_ref=? WHERE month=?",
      [$t(26), $t(27), $t(27), $t(28), 'BATCH' . str_replace('-', '', $ym), $ym]);
    foreach (rows('SELECT l.emp_id FROM ' . T('lines') . ' l JOIN ' . T('employees') . " e ON e.emp_id=l.emp_id WHERE l.month=? AND l.net>0 AND e.bank_ac<>'' AND e.ifsc<>''", [$ym]) as $p)
        q('UPDATE ' . T('lines') . " SET pay_status='paid', utr=?, paid_on=? WHERE month=? AND emp_id=?", ['N' . str_replace('-', '', $ym) . mt_rand(100000, 999999), "$ym-28", $ym, $p['emp_id']]);
    audit('demo_seed', "closed $ym", $ym);
}

/* ---------- November 2026 on the Attendance Desk: a realistic ERP biometric export (25 Oct → 24 Nov),
 * approved ERP leaves, a festival holiday, mis-punches, late marks and two staff requests waiting for HR. */
require_once __DIR__ . '/../inc/erp_attendance.php';
$ym = '2026-11'; $dates = []; for ($d = strtotime('2026-10-25'); $d <= strtotime('2026-11-24'); $d += 86400) $dates[] = date('Y-m-d', $d);
$holiday = '2026-11-10';                                   // Diwali (Balipratipada) – found automatically: nobody punched
$fmt = fn($m) => sprintf('%02d:%02d%s', (intdiv($m, 60) % 12) ?: 12, $m % 60, $m >= 720 ? 'PM' : 'AM');
$rowsHtml = ''; $leaves = []; $requests = []; $sr = 0;
foreach ($master as $e) {
    $id = $e['emp_id']; $cells = '';
    foreach ($dates as $d) {
        $w = (int)date('w', strtotime($d)); $c = '--';
        if ($w !== 0 && $w !== 6 && $d !== $holiday) {
            $r = mt_rand(1, 1000);
            if ($id !== 'SE1808' && $r <= 30) {                               // absent
                $k = mt_rand(1, 10);
                if ($k <= 6) $leaves[] = ['emp_id' => $id, 'leave_type' => $k <= 4 ? 'CL' : 'ML', 'from_date' => $d, 'to_date' => $d, 'status' => 'Approved', 'reason' => 'Applied in ERP'];
                elseif ($k === 7) $leaves[] = ['emp_id' => $id, 'leave_type' => 'OD', 'from_date' => $d, 'to_date' => $d, 'status' => 'Approved', 'reason' => 'Exam duty'];
                // k 8-10: absence with no leave → shows on the desk as "needs attention"
            } elseif ($id !== 'SE1808' && $r <= 42) {                         // forgot to punch out → single punch
                $in = 540 + mt_rand(0, 35); $c = $fmt($in) . ' : ' . $fmt($in) . '|0 : 0';
                if (count($requests) < 2) $requests[] = [$id, $d];
            } else {
                $in = 525 + mt_rand(0, $r > 980 ? 70 : 40); $out = 1020 + mt_rand(0, 60); $mins = $out - $in;
                $c = $fmt($in) . ' : ' . $fmt($out) . '|' . intdiv($mins, 60) . ' : ' . ($mins % 60);
            }
        }
        $cells .= '<td>' . str_replace('|', '<br>', $c) . '</td>';
    }
    $rowsHtml .= '<tr><td>' . (++$sr) . '</td><td>' . htmlspecialchars($e['name']) . "</td><td>$id</td>$cells</tr>";
}
$hdr = '<tr><th>Sr. No</th><th>Employee Name</th><th>Employee Code</th>' . implode('', array_map(fn($d) => '<th>' . date('d/m/Y', strtotime($d)) . '</th>', $dates)) . '</tr>';
$html = "<table><thead>$hdr</thead><tbody>$rowsHtml</tbody></table>";
file_put_contents("$demoDir/3_ERP_Attendance_November_2026_demo.xls", $html);
leaves_import($leaves, 'erp_db', $dates[0], end($dates));
erp_att_store($ym, erp_att_parse($html), 'Demo ERP export (25 Oct – 24 Nov 2026)');
foreach ($requests as [$id, $d]) q('INSERT INTO ' . T('att_exc') . " (month, emp_id, d, code, reason, status, requested_by, created_at) VALUES (?,?,?,?,?,'requested',?,?)",
    [$ym, $id, $d, 'P', 'Forgot to punch out – was in class till 5 pm', $id, date('Y-m-d H:i:s')]);
erp_att_recalc($ym);
audit('demo_seed', 'November ERP attendance on the desk: ' . count($master) . ' staff, ' . count($leaves) . ' leaves, ' . count($requests) . ' staff requests', $ym);
echo "Seeded " . count($master) . " employees; Aug–Oct 2026 closed & paid; November 2026 synced on the Attendance Desk (leaves, holiday, mis-punches, 2 staff requests); sample files in sample_data/.\nLogins: SE1808 admin, HR01 hr, ACC01 accounts – password " . (getenv('PAYROLL_DEMO_PASSWORD') ? 'from PAYROLL_DEMO_PASSWORD' : 'Demo@2026') . "\n";
