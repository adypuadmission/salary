<?php
/* ADYPU Payroll – bootstrap: config, DB, session bridge, roles, helpers, layout */
declare(strict_types=1);

$CFG = require __DIR__ . '/../config.php';
date_default_timezone_set($CFG['timezone']);
if (!empty($CFG['debug'])) { ini_set('display_errors', '1'); error_reporting(E_ALL); }

require_once __DIR__ . '/security.php';
pr_session_start($CFG);
pr_security_headers($CFG);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/xlsx.php';
require_once __DIR__ . '/words.php';
require_once __DIR__ . '/import.php';
require_once __DIR__ . '/review.php';

/* ------------------------------------------------------------------ DB */
function db(): PDO {
    static $pdo = null; global $CFG;
    if ($pdo) return $pdo;
    $d = $CFG['db'];
    if ($d['driver'] === 'mysql') {
        $pdo = new PDO("mysql:host={$d['host']};port={$d['port']};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    } else {
        if (!is_dir(dirname($d['sqlite']))) mkdir(dirname($d['sqlite']), 0775, true);
        $pdo = new PDO('sqlite:' . $d['sqlite'], null, null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON;');
    }
    payroll_install($pdo, $d['driver'], $d['prefix']);
    return $pdo;
}
function T(string $name): string { global $CFG; return $CFG['db']['prefix'] . $name; }
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function row(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r ?: null; }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }

/* ------------------------------------------------------------------ helpers */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function inr($n, int $dec = 2): string {                    // Indian digit grouping 1,25,430.00
    $n = round((float)$n, $dec); $neg = $n < 0; $n = abs($n);
    $int = (string)floor($n); $frac = $dec ? '.' . str_pad((string)round(($n - floor($n)) * (10 ** $dec)), $dec, '0', STR_PAD_LEFT) : '';
    if (strlen($int) > 3) { $last3 = substr($int, -3); $rest = substr($int, 0, -3);
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest); $int = $rest . ',' . $last3; }
    return ($neg ? '-' : '') . $int . $frac;
}
function month_label(string $ym): string { return date('F, Y', strtotime($ym . '-01')); }
function current_month(): string { return $_GET['month'] ?? $_POST['month'] ?? ($_SESSION['pr_month'] ?? date('Y-m', strtotime('first day of last month'))); }
function redirect(string $url): never { header('Location: ' . $url); exit; }
function flash(?string $msg = null, string $type = 'success') {
    if ($msg !== null) { $_SESSION['pr_flash'][] = [$type, $msg]; return null; }
    $f = $_SESSION['pr_flash'] ?? []; unset($_SESSION['pr_flash']); return $f;
}
function csrf(): string { if (empty($_SESSION['pr_csrf'])) $_SESSION['pr_csrf'] = bin2hex(random_bytes(16)); return $_SESSION['pr_csrf']; }
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . csrf() . '">'; }
function csrf_check(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrf(), $_POST['_csrf'] ?? '')) { http_response_code(403); exit('Session expired or invalid form – reload the page and try again.'); }
}
function audit(string $action, string $details = '', ?string $month = null): void {
    q('INSERT INTO ' . T('audit') . ' (ts, user_id, action, month, details, ip) VALUES (?,?,?,?,?,?)',
      [date('Y-m-d H:i:s'), me()['emp_id'] ?? 'system', $action, $month, mb_substr($details, 0, 2000), function_exists('pr_client_ip') && PHP_SAPI !== 'cli' ? pr_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? 'cli')]);
}

/* ------------------------------------------------------------------ rules */
function rules(): array {
    static $r = null, $v = -1; if ($r !== null && $v === ($GLOBALS['__rules_v'] ?? 0)) return $r; $v = $GLOBALS['__rules_v'] ?? 0;
    $r = default_rules();
    foreach (rows('SELECT k, v FROM ' . T('rules')) as $x) $r[$x['k']] = json_decode($x['v'], true);
    return $r;
}
function save_rule(string $k, $v): void { $GLOBALS['__rules_v'] = ($GLOBALS['__rules_v'] ?? 0) + 1; q('REPLACE INTO ' . T('rules') . ' (k, v, updated_at) VALUES (?,?,?)', [$k, json_encode($v), date('Y-m-d H:i:s')]); }

/* ------------------------------------------------------------------ identity & roles */
function me(): ?array {
    global $CFG; static $me = false;
    if ($me !== false) return $me;
    $id = $_SESSION['pr_user'] ?? null;
    if (!$id) foreach ($CFG['erp_session_keys'] as $k) if (!empty($_SESSION[$k])) { $id = (string)$_SESSION[$k]; break; }
    if (!$id) return $me = null;
    $id = (string)$id;
    $u = row('SELECT * FROM ' . T('users') . ' WHERE emp_id = ?', [$id]);
    $e = row('SELECT name, school, designation FROM ' . T('employees') . ' WHERE emp_id = ?', [$id]);
    return $me = ['emp_id' => $id, 'role' => $u['role'] ?? 'employee',
                  'name' => $u['name'] ?? ($e['name'] ?? $id), 'school_scope' => $u['school_scope'] ?? ''];
}
function role_rank(string $r): int { return ['employee' => 0, 'hr' => 1, 'accounts' => 1, 'hr_admin' => 5, 'admin' => 9][$r] ?? 0; }
const ROLES = ['admin' => 'Admin (everything)', 'hr_admin' => 'HR Main – all uploads & downloads', 'hr' => 'HR', 'accounts' => 'Accounts', 'employee' => 'Employee (own slips)'];
function can(string $perm): bool {
    $r = me()['role'] ?? 'employee';
    if ($r === 'admin') return true;
    $map = [
        // HR main account: every upload & download, every report, bank file, backups; approvals still maker-checker
        'hr_admin' => ['view_all', 'upload', 'rules_hr', 'rules_accounts', 'process', 'hr_verify', 'approve', 'lock', 'payment', 'payslips', 'reports', 'certificates', 'data_centre'],
        'hr'       => ['view_all', 'upload', 'rules_hr', 'process', 'hr_verify', 'payslips', 'reports', 'certificates'],
        'accounts' => ['view_all', 'rules_accounts', 'process', 'approve', 'lock', 'payment', 'payslips', 'reports', 'certificates'],
        'employee' => [],
    ];
    return in_array($perm, $map[$r] ?? [], true);
}
function require_login(): array {
    global $CFG; $u = me();
    if (!$u) redirect($CFG['allow_local_login'] ? 'login.php?next=' . urlencode($_SERVER['REQUEST_URI'] ?? '') : $CFG['erp_login_url']);
    return $u;
}
function require_perm(string $perm): void { require_login(); if (!can($perm)) { http_response_code(403); page_head('Access denied'); echo '<div class="alert alert-danger m-3">You do not have permission for this page. Ask the payroll administrator.</div>'; page_foot(); exit; } }

/* ------------------------------------------------------------------ layout (AdminLTE 3, same as ERP) */
function asset_urls(): array {
    global $CFG; $m = $CFG['asset_mode']; $r = rtrim($CFG['erp_root_url'], '/') . '/';
    if ($m === 'erp') return [
        'css' => [$r . 'plugins/fontawesome-free/css/all.min.css', $r . 'dist/css/adminlte.min.css',
                  $r . 'plugins/datatables-bs4/css/dataTables.bootstrap4.min.css', $r . 'plugins/datatables-buttons/css/buttons.bootstrap4.min.css'],
        'js'  => [$r . 'plugins/jquery/jquery.min.js', $r . 'plugins/bootstrap/js/bootstrap.bundle.min.js', $r . 'dist/js/adminlte.js',
                  $r . 'plugins/datatables/jquery.dataTables.min.js', $r . 'plugins/datatables-bs4/js/dataTables.bootstrap4.min.js',
                  $r . 'plugins/datatables-buttons/js/dataTables.buttons.min.js', $r . 'plugins/datatables-buttons/js/buttons.bootstrap4.min.js',
                  $r . 'plugins/jszip/jszip.min.js', $r . 'plugins/datatables-buttons/js/buttons.html5.min.js', $r . 'plugins/datatables-buttons/js/buttons.print.min.js', $r . 'plugins/chart.js/Chart.min.js']];
    $b = $m === 'local' ? 'assets/vendor/' : 'https://cdn.jsdelivr.net/npm/';
    return [
        'css' => [$b . '@fortawesome/fontawesome-free@5.15.4/css/all.min.css', $b . 'admin-lte@3.2.0/dist/css/adminlte.min.css',
                  $b . 'datatables.net-bs4@1.13.8/css/dataTables.bootstrap4.min.css', $b . 'datatables.net-buttons-bs4@2.4.2/css/buttons.bootstrap4.min.css'],
        'js'  => [$b . 'jquery@3.7.1/dist/jquery.min.js', $b . 'bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js', $b . 'admin-lte@3.2.0/dist/js/adminlte.min.js',
                  $b . 'datatables.net@1.13.8/js/jquery.dataTables.min.js', $b . 'datatables.net-bs4@1.13.8/js/dataTables.bootstrap4.min.js',
                  $b . 'datatables.net-buttons@2.4.2/js/dataTables.buttons.min.js', $b . 'datatables.net-buttons-bs4@2.4.2/js/buttons.bootstrap4.min.js',
                  $b . 'jszip@3.10.1/dist/jszip.min.js', $b . 'datatables.net-buttons@2.4.2/js/buttons.html5.min.js', $b . 'datatables.net-buttons@2.4.2/js/buttons.print.min.js', $b . 'chart.js@2.9.4/dist/Chart.min.js']];
}
/** Extra libraries for one page (ERP already ships pdfmake + vfs_fonts in plugins/pdfmake). */
function extra_assets(string $lib): array {
    global $CFG; $m = $CFG['asset_mode']; $r = rtrim($CFG['erp_root_url'], '/') . '/';
    if ($lib === 'pdfmake') return $m === 'erp' ? [$r . 'plugins/pdfmake/pdfmake.min.js', $r . 'plugins/pdfmake/vfs_fonts.js']
        : array_map(fn($f) => ($m === 'local' ? 'assets/vendor/' : 'https://cdn.jsdelivr.net/npm/') . "pdfmake@0.2.7/build/$f", ['pdfmake.min.js', 'vfs_fonts.js']);
    return [];
}
function nav_items(): array {
    $u = me(); $all = [
        ['index.php', 'fa-tachometer-alt', 'Dashboard', 'view_all'],
        ['rules.php', 'fa-sliders-h', 'Payroll Rules', 'view_all'],
        ['attendance_erp.php', 'fa-fingerprint', 'Attendance Desk', 'upload'],
        ['upload.php', 'fa-file-upload', 'Upload Excel', 'upload'],
        ['employees.php', 'fa-users', 'Employees & Structure', 'view_all'],
        ['process.php', 'fa-calculator', 'Process Payroll', 'process'],
        ['payslips.php', 'fa-file-invoice', 'Salary Slips', 'payslips'],
        ['payment.php', 'fa-university', 'Bank Payment', 'payment'],
        ['reports.php', 'fa-file-excel', 'Excel Reports', 'reports'],
        ['certificates.php', 'fa-certificate', 'Salary Certificates', 'certificates'],
        ['my.php', 'fa-user-circle', 'My Salary', null],
        ['datacentre.php', 'fa-exchange-alt', 'Download / Upload Centre', 'data_centre'],
        ['settings.php', 'fa-user-shield', 'Users & Audit', 'admin_only'],
    ];
    return array_values(array_filter($all, fn($i) => $i[3] === null || ($i[3] === 'admin_only' ? ($u['role'] ?? '') === 'admin' : can($i[3]))));
}
function page_head(string $title, bool $chrome = true): void {
    global $CFG; $a = asset_urls(); $u = me(); $self = basename($_SERVER['SCRIPT_NAME'] ?? '');
    echo "<!DOCTYPE html><html lang='en'><head><meta charset='utf-8'><meta name='viewport' content='width=device-width, initial-scale=1'>";
    echo '<title>' . h($title) . ' | Payroll – ' . h($CFG['org']['short']) . '</title>';
    echo "<link rel='stylesheet' href='https://fonts.googleapis.com/css?family=Source+Sans+Pro:300,400,600,700&display=fallback'>";
    foreach ($a['css'] as $c) echo "<link rel='stylesheet' href='" . h($c) . "'>";
    echo "<link rel='stylesheet' href='assets/payroll.css'></head><body class='pr-body'>";
    if (!empty($CFG['test_banner'])) echo "<div style='background:#F89621;color:#3a1a00;font-weight:600;text-align:center;padding:5px 10px;font-size:13px'><i class='fas fa-flask'></i> " . h($CFG['test_banner']) . '</div>';
    if (!$chrome) return;
    echo "<div class='pr-topbar d-flex align-items-center'><div class='pr-brand'><i class='fas fa-rupee-sign mr-2'></i>Salary / Payroll</div><ul class='pr-tabs'>";
    foreach (nav_items() as [$href, $ico, $lbl]) echo "<li class='" . ($self === $href ? 'active' : '') . "'><a href='$href'><i class='fas $ico'></i> $lbl</a></li>";
    echo "</ul><div class='ml-auto pr-user'>" . ($u ? '<i class="fas fa-user"></i> ' . h($u['name']) . " <span class='badge badge-light'>" . h(strtoupper($u['role'])) . '</span>' : '') . "</div></div>";
    echo "<div class='container-fluid pt-3 pb-5'><h4 class='pr-title'>" . h($title) . '</h4>';
    foreach (flash() as [$t, $m]) echo "<div class='alert alert-$t alert-dismissible fade show'>" . $m . "<button type='button' class='close' data-dismiss='alert'>&times;</button></div>";
}
function page_foot(string $js = ''): void {
    $a = asset_urls(); echo '</div>';
    foreach ($a['js'] as $j) echo "<script src='" . h($j) . "'></script>";
    foreach ($GLOBALS['__extra_js'] ?? [] as $j) echo "<script src='" . h($j) . "'></script>";
    echo "<script src='assets/payroll.js'></script>";
    if ($js) echo "<script>$js</script>";
    echo '</body></html>';
}
function month_options(string $month): string {
    $opts = ''; for ($i = -3; $i <= 14; $i++) { $m = date('Y-m', strtotime("first day of -$i month")); $opts .= "<option value='$m'" . ($m === $month ? ' selected' : '') . '>' . month_label($m) . '</option>'; }
    return $opts;
}
function month_picker(string $month, string $extra = ''): string {
    return "<form class='form-inline mb-3' method='get'><label class='mr-2 font-weight-bold'>Payroll Month</label><select name='month' class='form-control form-control-sm mr-2' onchange='this.form.submit()'>" . month_options($month) . "</select>$extra</form>";
}
function status_badge(?string $s): string {
    $c = ['draft' => 'secondary', 'calculated' => 'info', 'hr_verified' => 'primary', 'approved' => 'warning', 'locked' => 'dark', 'paid' => 'success'][$s ?? ''] ?? 'light';
    $l = ['draft' => 'Draft', 'calculated' => 'Calculated', 'hr_verified' => 'HR Verified', 'approved' => 'Accounts Approved', 'locked' => 'Locked', 'paid' => 'Paid'][$s ?? ''] ?? 'Not started';
    return "<span class='badge badge-$c'>$l</span>";
}

/* ------------------------------------------------------------------ uploaded-file archive (every upload kept, re-downloadable) */
function archive_upload(string $tmp, string $orig, string $type, ?string $month, int $rowsN = 0): int {
    $dir = dirname(__DIR__) . '/data/uploads/' . date('Y-m'); if (!is_dir($dir)) mkdir($dir, 0775, true);
    $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', basename($orig)); $dest = $dir . '/' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '_' . $safe;
    if (!@copy($tmp, $dest)) return 0;
    q('INSERT INTO ' . T('files') . ' (ts, user_id, type, month, orig_name, stored, size, rows_n) VALUES (?,?,?,?,?,?,?,?)',
      [date('Y-m-d H:i:s'), me()['emp_id'] ?? 'system', $type, $month, mb_substr($orig, 0, 200), substr($dest, strlen(dirname(__DIR__)) + 1), filesize($dest), $rowsN]);
    return (int)db()->lastInsertId();
}
