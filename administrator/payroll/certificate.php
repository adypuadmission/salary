<?php
require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/cert_view.php';
$u = require_login();
$c = row('SELECT * FROM ' . T('certificates') . ' WHERE id=?', [(int)($_GET['id'] ?? 0)]);
if (!$c || (!can('certificates') && $c['emp_id'] !== $u['emp_id'])) { http_response_code(404); exit('Certificate not found.'); }
page_head('Salary Certificate ' . $c['ref_no'], false); echo cert_css();
echo "<div class='no-print text-center py-2'><button onclick='window.print()' class='btn btn-plum btn-sm'><i class='fas fa-print'></i> Print / Save as PDF</button></div>";
echo render_certificate($c); page_foot();
