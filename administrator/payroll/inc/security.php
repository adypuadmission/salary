<?php
/* Security layer: hardened session, idle time-out, HTTP security headers, login throttling.
 * Inside the ERP the ERP's own session is reused, so cookie settings are only changed when this
 * module starts the session itself (standalone / test server). Everything is configurable by env. */

function pr_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function pr_security_headers(array $CFG): void {
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    $frame = trim((string)($CFG['frame_ancestors'] ?? "'self'"));
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; "
         . "font-src 'self' data: https://cdn.jsdelivr.net https://fonts.gstatic.com; img-src 'self' data: blob:; connect-src 'self'; form-action 'self'; base-uri 'self'; object-src 'none'; frame-ancestors $frame");
    if ($frame === "'self'") header('X-Frame-Options: SAMEORIGIN');
    if (pr_is_https()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

function pr_session_start(array $CFG): void {
    if (session_status() !== PHP_SESSION_NONE) return;
    if (!empty($CFG['erp_session_name'])) session_name($CFG['erp_session_name']);
    elseif (!empty($CFG['standalone'])) session_name('PRSESSID');
    if (!empty($CFG['standalone']) && PHP_SAPI !== 'cli') {
        ini_set('session.use_strict_mode', '1'); ini_set('session.use_only_cookies', '1');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => pr_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    }
    session_start();
    $idle = (int)($CFG['idle_minutes'] ?? 0);
    if ($idle > 0 && !empty($_SESSION['pr_user'])) {
        if (!empty($_SESSION['pr_seen']) && time() - $_SESSION['pr_seen'] > $idle * 60) {
            unset($_SESSION['pr_user']); $_SESSION['pr_timeout'] = 1;
        }
    }
    $_SESSION['pr_seen'] = time();
}

/* ---- login throttling: max N failures per (IP, user) and per IP in the window, then a lock-out ---- */
function pr_client_ip(): string {
    global $CFG;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (!empty($CFG['trust_proxy']) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    return substr($ip, 0, 45);
}
function pr_login_blocked(string $emp): int {   // seconds left, 0 = allowed
    $win = 15 * 60; $since = date('Y-m-d H:i:s', time() - $win); $ip = pr_client_ip();
    $byUser = (int)val('SELECT COUNT(*) FROM ' . T('login_fail') . ' WHERE emp_id=? AND ts>=?', [strtoupper($emp), $since]);
    $byIp = (int)val('SELECT COUNT(*) FROM ' . T('login_fail') . ' WHERE ip=? AND ts>=?', [$ip, $since]);
    if ($byUser < 5 && $byIp < 20) return 0;
    $last = val('SELECT MAX(ts) FROM ' . T('login_fail') . ' WHERE (emp_id=? OR ip=?) AND ts>=?', [strtoupper($emp), $ip, $since]);
    return max(1, $win - (time() - strtotime((string)$last)));
}
function pr_login_failed(string $emp): void {
    q('INSERT INTO ' . T('login_fail') . ' (ip, emp_id, ts) VALUES (?,?,?)', [pr_client_ip(), strtoupper(substr($emp, 0, 30)), date('Y-m-d H:i:s')]);
    q('DELETE FROM ' . T('login_fail') . ' WHERE ts<?', [date('Y-m-d H:i:s', time() - 86400)]);
}
function pr_login_ok(string $emp): void { q('DELETE FROM ' . T('login_fail') . ' WHERE emp_id=?', [strtoupper($emp)]); }
function pr_password_ok(string $p): bool { return strlen($p) >= 10 && preg_match('/[A-Za-z]/', $p) && preg_match('/\d/', $p); }
