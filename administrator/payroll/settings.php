<?php
/* Admin: payroll roles (keyed on ERP employee code), optional local passwords, full audit trail. */
require __DIR__ . '/inc/bootstrap.php';
$u = require_login(); if ($u['role'] !== 'admin') { http_response_code(403); exit('Admin only.'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $id = strtoupper(trim($_POST['emp_id'] ?? ''));
    if (($_POST['act'] ?? '') === 'delete' && $id !== $u['emp_id']) { q('DELETE FROM ' . T('users') . ' WHERE emp_id=?', [$id]); audit('role_removed', $id); flash('Removed ' . h($id)); }
    elseif ($id) {
        $role = array_key_exists($_POST['role'], ROLES) ? $_POST['role'] : 'employee';
        $old = row('SELECT * FROM ' . T('users') . ' WHERE emp_id=?', [$id]);
        if (trim($_POST['password'] ?? '') !== '' && !pr_password_ok($_POST['password'])) { flash('Password needs at least 10 characters with letters and numbers.', 'danger'); redirect('settings.php'); }
        $hash = trim($_POST['password'] ?? '') !== '' ? password_hash($_POST['password'], PASSWORD_DEFAULT) : ($old['password_hash'] ?? null);
        $name = trim($_POST['name'] ?? '') ?: (val('SELECT name FROM ' . T('employees') . ' WHERE emp_id=?', [$id]) ?: $id);
        q('REPLACE INTO ' . T('users') . ' (emp_id, name, role, school_scope, password_hash, created_at) VALUES (?,?,?,?,?,?)', [$id, $name, $role, '', $hash, $old['created_at'] ?? date('Y-m-d H:i:s')]);
        audit('role_set', "$id → $role"); flash('Saved ' . h($id) . ' as ' . h($role));
    }
    redirect('settings.php');
}
page_head('Users, Roles & Audit Trail');
if (isset($_GET['finder'])) {               // ERP leave table finder: table & column NAMES only (no data) – helps fill erp_leave_sql
    echo '<div class="card card-top mb-3"><div class="card-header"><i class="fas fa-search"></i> ERP leave / holiday table finder</div><div class="card-body small">';
    try { if ($CFG['db']['driver'] !== 'mysql') throw new RuntimeException('Works when payroll uses the ERP MySQL server (config.php → db driver mysql).');
        $t = rows("SELECT TABLE_NAME t, GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION SEPARATOR ', ') c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND (TABLE_NAME LIKE '%leave%' OR TABLE_NAME LIKE '%holiday%' OR TABLE_NAME LIKE '%calendar%' OR TABLE_NAME LIKE '%compoff%' OR TABLE_NAME LIKE '%attendance%') AND TABLE_NAME NOT LIKE ?  GROUP BY TABLE_NAME", [$CFG['db']['prefix'] . '%']);
        foreach ($t as $x) echo '<p><b>' . h($x['t']) . '</b><br><code>' . h($x['c']) . '</code></p>'; if (!$t) echo 'No matching tables found.';
        echo '<p class="mt-2">Write one SELECT in <code>config.php → erp_leave_sql</code> returning <code>emp_code, from_date, to_date, leave_type, status, half_day</code> with <code>:from</code> / <code>:to</code>. Then click <b>Read leaves from ERP</b> on the Attendance Desk.</p>';
    } catch (Throwable $e) { echo h($e->getMessage()); }
    echo '</div></div>';
} ?>
<p><a href="?finder=1" class="btn btn-sm btn-outline-secondary"><i class="fas fa-search"></i> ERP leave table finder</a></p>
<div class="row"><div class="col-lg-5 mb-3"><div class="card card-top"><div class="card-header">Payroll roles</div><div class="card-body">
 <p class="small-muted">Everyone signed in to the ERP can see their own slips. Give HR, Accounts and Admin rights here using the ERP employee code. A local password is needed only for sign-in outside the ERP.</p>
 <form method="post" class="form-row"><?= csrf_field() ?>
  <div class="col-4 mb-2"><input name="emp_id" class="form-control form-control-sm" placeholder="Emp ID" required></div>
  <div class="col-4 mb-2"><select name="role" class="form-control form-control-sm"><?php foreach (ROLES as $k => $l) echo "<option value='$k'" . ($k === 'hr_admin' ? ' selected' : '') . '>' . h($l) . '</option>'; ?></select></div>
  <div class="col-4 mb-2"><input name="password" type="password" class="form-control form-control-sm" placeholder="Local password (opt.)"></div>
  <div class="col-12"><button class="btn btn-sm btn-plum">Save role</button></div></form>
 <table class="table table-sm mt-3"><thead><tr><th>Emp ID</th><th>Name</th><th>Role</th><th>Local login</th><th></th></tr></thead><tbody>
 <?php foreach (rows('SELECT * FROM ' . T('users') . ' ORDER BY role, emp_id') as $x) echo '<tr><td>' . h($x['emp_id']) . '</td><td>' . h($x['name']) . '</td><td><span class="badge badge-info">' . h(ROLES[$x['role']] ?? $x['role']) . '</span></td><td>' . ($x['password_hash'] ? 'yes' : '—') .
   '</td><td><form method="post" data-confirm="Remove this role?">' . csrf_field() . '<input type="hidden" name="act" value="delete"><input type="hidden" name="emp_id" value="' . h($x['emp_id']) . '"><button class="btn btn-sm btn-link text-danger py-0"><i class="fas fa-trash"></i></button></form></td></tr>'; ?>
 </tbody></table></div></div></div>
<div class="col-lg-7"><div class="card card-top"><div class="card-header">Audit trail (every action is logged)</div><div class="card-body"><table class="table table-sm pr-dt"><thead><tr><th>Time</th><th>User</th><th>Action</th><th>Month</th><th>Details</th><th>IP</th></tr></thead><tbody>
 <?php foreach (rows('SELECT * FROM ' . T('audit') . ' ORDER BY id DESC LIMIT 2000') as $a) echo '<tr><td class="small">' . h($a['ts']) . '</td><td>' . h($a['user_id']) . '</td><td>' . h($a['action']) . '</td><td>' . h($a['month']) . '</td><td class="small">' . h($a['details']) . '</td><td class="small">' . h($a['ip']) . '</td></tr>'; ?>
 </tbody></table></div></div></div></div>
<?php page_foot();
