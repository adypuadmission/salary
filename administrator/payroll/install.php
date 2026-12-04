<?php
/* First run: creates tables (automatic) and the first payroll admin. Disabled once an admin exists. */
require __DIR__ . '/inc/bootstrap.php';
if (val('SELECT COUNT(*) FROM ' . T('users') . " WHERE role='admin'")) { redirect('index.php'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $id = strtoupper(trim($_POST['emp_id']));
    if ($id && pr_password_ok((string)$_POST['password'])) {
        q('REPLACE INTO ' . T('users') . " (emp_id, name, role, school_scope, password_hash, created_at) VALUES (?,?,'admin','',?,?)", [$id, trim($_POST['name']) ?: $id, password_hash($_POST['password'], PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
        $_SESSION['pr_user'] = $id; audit('install', 'first admin created'); flash('Payroll module installed. Next: set Rules, then upload the Employee Master.'); redirect('rules.php');
    }
    flash('Employee ID and a password of at least 10 characters with letters and numbers are required.', 'danger');
}
page_head('Install payroll module', false); foreach (flash() as [$t, $m]) echo "<div class='alert alert-$t m-3'>$m</div>"; ?>
<div class="login-box-pr"><div class="card card-top"><div class="card-body p-4"><img src="<?= h($CFG['org']['logo']) ?>" style="max-width:230px"><h5 class="pr-title mt-3">Create payroll administrator</h5>
<p class="small-muted">Database: <b><?= h($CFG['db']['driver']) ?></b> · tables created with prefix <code><?= h($CFG['db']['prefix']) ?></code></p>
<form method="post"><?= csrf_field() ?><input name="emp_id" class="form-control mb-2" placeholder="Your ERP Employee ID" required><input name="name" class="form-control mb-2" placeholder="Name">
<input name="password" type="password" class="form-control mb-2" placeholder="Password (min 8)" required><button class="btn btn-plum btn-block">Install</button></form></div></div></div>
<?php page_foot();
