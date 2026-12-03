<?php
/* Single sign-on for any platform.
 * The calling system builds:  sso.php?u=<EMP_ID>&ts=<unix time>&sig=<hex hmac_sha256("u|ts", sso_secret)>&go=index.php
 * Link is valid for 120 seconds.  See README for PHP / Node / .NET snippets. */
require __DIR__ . '/inc/bootstrap.php';
$u = (string)($_GET['u'] ?? ''); $ts = (int)($_GET['ts'] ?? 0); $sig = (string)($_GET['sig'] ?? '');
if ($CFG['sso_secret'] === '' || str_starts_with($CFG['sso_secret'], 'CHANGE-ME')) { http_response_code(500); exit('SSO secret not configured in config.php'); }
if (abs(time() - $ts) > 120 || !hash_equals(hash_hmac('sha256', "$u|$ts", $CFG['sso_secret']), $sig)) { http_response_code(403); exit('Invalid or expired sign-on link.'); }
session_regenerate_id(true); $_SESSION['pr_user'] = $u; audit('sso_login', 'via SSO link');
$go = $_GET['go'] ?? 'index.php'; redirect(preg_match('#^[a-z_]+\.php(\?[\w=&%-]*)?$#', $go) ? $go : 'index.php');
