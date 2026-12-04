<?php
/* Creates payroll tables on first run (MySQL or SQLite). Safe to run repeatedly. */
function payroll_install(PDO $pdo, string $driver, string $p): void {
    $flag = dirname(__DIR__) . '/data/.installed_v7_' . md5($driver . $p);
    if (is_file($flag)) return;
    $my = $driver === 'mysql';
    $eng = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $auto = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $money = $my ? 'DECIMAL(12,2)' : 'REAL';
    $sql = [
"CREATE TABLE IF NOT EXISTS {$p}employees (
  emp_id VARCHAR(30) PRIMARY KEY, name VARCHAR(150) NOT NULL, school VARCHAR(150), department VARCHAR(150),
  designation VARCHAR(150), doj DATE, gender VARCHAR(10), pan VARCHAR(15), uan VARCHAR(20), pf_no VARCHAR(30),
  bank_name VARCHAR(100), bank_ac VARCHAR(30), ifsc VARCHAR(15), email VARCHAR(150), mobile VARCHAR(15),
  staff_category VARCHAR(20) DEFAULT 'Teaching', tax_regime VARCHAR(5) DEFAULT 'new', pf_applicable TINYINT DEFAULT 1, pt_applicable TINYINT DEFAULT 1, att_exempt TINYINT DEFAULT 0,
  status VARCHAR(10) DEFAULT 'Active', updated_at DATETIME)$eng",
"CREATE TABLE IF NOT EXISTS {$p}structure (
  emp_id VARCHAR(30) PRIMARY KEY, gross_monthly $money DEFAULT 0, basic $money DEFAULT 0, special $money DEFAULT 0, hra $money DEFAULT 0,
  hostel $money NULL, cea $money NULL, lta $money DEFAULT 0, mobile $money NULL, other_allow $money DEFAULT 0,
  pf_fixed $money NULL, tds_fixed $money NULL, old_regime_deductions $money DEFAULT 0, effective_from VARCHAR(7), updated_at DATETIME)$eng",
"CREATE TABLE IF NOT EXISTS {$p}attendance (
  month VARCHAR(7) NOT NULL, emp_id VARCHAR(30) NOT NULL, days_in_month INT, present_days $money DEFAULT 0,
  paid_leaves $money DEFAULT 0, holidays $money DEFAULT 0, lop_days $money DEFAULT 0, pending_leaves INT DEFAULT 0,
  arrears $money DEFAULT 0, other_earnings $money DEFAULT 0, salary_adv $money DEFAULT 0, short_ded $money DEFAULT 0, other_deductions $money DEFAULT 0, accs $money DEFAULT 0,
  tds_override $money NULL, pay_hold TINYINT DEFAULT 0, remarks VARCHAR(255), PRIMARY KEY (month, emp_id))$eng",
"CREATE TABLE IF NOT EXISTS {$p}runs (
  month VARCHAR(7) PRIMARY KEY, status VARCHAR(20) DEFAULT 'draft', calculated_by VARCHAR(30), calculated_at DATETIME,
  verified_by VARCHAR(30), verified_at DATETIME, approved_by VARCHAR(30), approved_at DATETIME, locked_by VARCHAR(30), locked_at DATETIME,
  paid_by VARCHAR(30), paid_at DATETIME, payment_ref VARCHAR(100), rules_snapshot TEXT, totals TEXT)$eng",
"CREATE TABLE IF NOT EXISTS {$p}lines (
  month VARCHAR(7) NOT NULL, emp_id VARCHAR(30) NOT NULL, school VARCHAR(150), department VARCHAR(150),
  gross $money, deductions $money, net $money, payable_days $money, lop_days $money, data TEXT, flags TEXT,
  hr_note VARCHAR(255), pay_status VARCHAR(15) DEFAULT 'pending', utr VARCHAR(60), paid_on DATE, PRIMARY KEY (month, emp_id))$eng",
"CREATE TABLE IF NOT EXISTS {$p}rules (k VARCHAR(60) PRIMARY KEY, v TEXT, updated_at DATETIME)$eng",
"CREATE TABLE IF NOT EXISTS {$p}users (emp_id VARCHAR(30) PRIMARY KEY, name VARCHAR(150), role VARCHAR(15) DEFAULT 'employee',
  school_scope VARCHAR(150) DEFAULT '', password_hash VARCHAR(255), created_at DATETIME)$eng",
"CREATE TABLE IF NOT EXISTS {$p}certificates (id $auto, ref_no VARCHAR(40), verify_code VARCHAR(20), emp_id VARCHAR(30), month VARCHAR(7),
  purpose VARCHAR(200), addressed_to VARCHAR(255), issued_by VARCHAR(30), issued_at DATETIME, snapshot TEXT)$eng",
"CREATE TABLE IF NOT EXISTS {$p}files (id $auto, ts DATETIME, user_id VARCHAR(30), type VARCHAR(30), month VARCHAR(7), orig_name VARCHAR(200), stored VARCHAR(300), size INT, rows_n INT)$eng",
"CREATE TABLE IF NOT EXISTS {$p}att_days (month VARCHAR(7) NOT NULL, emp_id VARCHAR(30) NOT NULL, name VARCHAR(150), cells TEXT, summary TEXT, leave_days $money DEFAULT 0, note VARCHAR(255), PRIMARY KEY (month, emp_id))$eng",
"CREATE TABLE IF NOT EXISTS {$p}att_meta (month VARCHAR(7) PRIMARY KEY, dates TEXT, holidays TEXT, source VARCHAR(255), fetched_by VARCHAR(30), fetched_at DATETIME, applied_by VARCHAR(30), applied_at DATETIME)$eng",
"CREATE TABLE IF NOT EXISTS {$p}leaves (id $auto, emp_id VARCHAR(30) NOT NULL, from_date DATE NOT NULL, to_date DATE NOT NULL, leave_type VARCHAR(10) NOT NULL,
  half_day TINYINT DEFAULT 0, status VARCHAR(15) DEFAULT 'Approved', source VARCHAR(20) DEFAULT 'erp', ref VARCHAR(60), reason VARCHAR(255), imported_at DATETIME)$eng",
"CREATE TABLE IF NOT EXISTS {$p}att_exc (id $auto, month VARCHAR(7) NOT NULL, emp_id VARCHAR(30) NOT NULL, d DATE NOT NULL, code VARCHAR(8) NOT NULL, reason VARCHAR(255),
  status VARCHAR(12) DEFAULT 'approved', requested_by VARCHAR(30), decided_by VARCHAR(30), created_at DATETIME, decided_at DATETIME)$eng",
"CREATE TABLE IF NOT EXISTS {$p}login_fail (ip VARCHAR(45), emp_id VARCHAR(30), ts DATETIME)$eng",
"CREATE TABLE IF NOT EXISTS {$p}confirms (id $auto, month VARCHAR(7) NOT NULL, ts DATETIME, user_id VARCHAR(30), fingerprint VARCHAR(64), edits TEXT, checklist TEXT, note VARCHAR(255), totals TEXT)$eng",
"CREATE TABLE IF NOT EXISTS {$p}audit (id $auto, ts DATETIME, user_id VARCHAR(30), action VARCHAR(60), month VARCHAR(7), details TEXT, ip VARCHAR(45))$eng",
    ];
    foreach ($sql as $s) $pdo->exec($s);
    // upgrades for databases created by an earlier version (ignored if the column already exists)
    foreach ([['employees', 'staff_category', "VARCHAR(20) DEFAULT 'Teaching'"], ['structure', 'gross_monthly', "$money DEFAULT 0"],
              ['attendance', 'salary_adv', "$money DEFAULT 0"], ['attendance', 'short_ded', "$money DEFAULT 0"], ['employees', 'att_exempt', 'TINYINT DEFAULT 0'], ['attendance', 'pay_hold', 'TINYINT DEFAULT 0']] as [$t, $c, $ty]) {
        try { $pdo->exec("ALTER TABLE {$p}$t ADD COLUMN $c $ty"); } catch (Throwable $e) { /* exists */ }
    }
    @file_put_contents($flag, date('c'));
}
