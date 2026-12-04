<?php
/* Standalone login (used only when the page is opened outside the ERP session). */
require __DIR__ . '/inc/bootstrap.php';
if (!$CFG['allow_local_login']) redirect($CFG['erp_login_url']);
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $emp = strtoupper(trim((string)($_POST['emp_id'] ?? '')));
    if ($wait = pr_login_blocked($emp)) { $err = 'Too many failed attempts. Try again in ' . ceil($wait / 60) . ' minute(s).'; goto show; }
    $u = row('SELECT * FROM ' . T('users') . ' WHERE emp_id=?', [$emp]);
    if ($u && $u['password_hash'] && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
        pr_login_ok($emp); session_regenerate_id(true); $_SESSION['pr_user'] = $u['emp_id']; $_SESSION['pr_seen'] = time(); audit('login', 'local login from ' . pr_client_ip());
        $next = $_GET['next'] ?? 'index.php'; redirect(preg_match('#^[\w./?=&%-]+$#', $next) && !str_contains($next, '//') ? $next : 'index.php');
    }
    pr_login_failed($emp); usleep(random_int(200000, 500000));
    $err = 'Invalid Employee ID or password.';
}
if (!empty($_SESSION['pr_timeout'])) { unset($_SESSION['pr_timeout']); $err = $err ?: 'You were signed out after ' . (int)$CFG['idle_minutes'] . ' minutes of inactivity.'; }
show:
page_head('Login', false); ?>
<div class="login-box-pr"><div class="card card-top"><div class="card-body p-4">
  <div class="text-center mb-3"><img src="<?= h($CFG['org']['logo']) ?>" style="max-width:240px"><h5 class="mt-3 pr-title">Salary / Payroll Module</h5></div>
  <?php if ($err): ?><div class="alert alert-danger py-2"><?= h($err) ?></div><?php endif; ?>
  <form method="post"><?= csrf_field() ?>
    <div class="form-group"><label>Employee ID</label><input name="emp_id" class="form-control" required autofocus></div>
    <div class="form-group"><label>Password</label><input type="password" name="password" class="form-control" required></div>
    <button class="btn btn-plum btn-block">Sign in</button>
  </form>
  <p class="small-muted mt-3 mb-0">Inside the ERP you are signed in automatically through the ERP session.</p>
</div></div></div>
<?php page_foot();
