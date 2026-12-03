<?php
/* Setup helper: shows which ERP $_SESSION KEYS exist (names only, never values) so you can set
 * 'erp_session_keys' in config.php. Works only while 'debug' => true. Delete after setup. */
require __DIR__ . '/inc/bootstrap.php';
if (empty($CFG['debug'])) { http_response_code(404); exit; }
header('Content-Type: text/plain');
echo "PHP " . PHP_VERSION . " | zip: " . (class_exists('ZipArchive') ? 'ok' : 'MISSING') . " | simplexml: " . (function_exists('simplexml_load_string') ? 'ok' : 'MISSING') . " | DB: {$CFG['db']['driver']}\n";
echo "Session name: " . session_name() . "\nSession keys present: " . implode(', ', array_keys($_SESSION)) . "\n";
$u = me(); echo "Resolved payroll user: " . ($u ? "{$u['emp_id']} ({$u['role']})" : 'NONE – add the right key to erp_session_keys') . "\n";
