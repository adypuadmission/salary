<?php
/* JSON API for the ERP or any other platform.  Header:  X-API-Key: <config api_key>
 *   GET api.php?action=status&month=2026-10
 *   GET api.php?action=summary&month=2026-10          (school-wise totals)
 *   GET api.php?action=slip&month=2026-10&emp=SE1808  (only finalized months)
 *   GET api.php?action=employee_slips&emp=SE1808      (list of finalized months)  */
require __DIR__ . '/inc/bootstrap.php';
header('Content-Type: application/json');
$key = $_SERVER['HTTP_X_API_KEY'] ?? '';
if (str_starts_with($CFG['api_key'], 'CHANGE-ME') || !hash_equals($CFG['api_key'], $key)) { http_response_code(401); exit(json_encode(['error' => 'invalid api key'])); }
$ym = preg_replace('/[^0-9-]/', '', $_GET['month'] ?? ''); $emp = (string)($_GET['emp'] ?? '');
$out = match ($_GET['action'] ?? '') {
    'status' => row('SELECT month, status, calculated_at, verified_by, approved_by, locked_at, paid_at, totals FROM ' . T('runs') . ' WHERE month=?', [$ym]),
    'summary' => rows('SELECT school, COUNT(*) employees, SUM(gross) gross, SUM(deductions) deductions, SUM(net) net FROM ' . T('lines') . ' WHERE month=? GROUP BY school', [$ym]),
    'slip' => (function () use ($ym, $emp) { $r = row('SELECT status FROM ' . T('runs') . ' WHERE month=?', [$ym]);
        if (!$r || !in_array($r['status'], ['locked', 'paid'])) return ['error' => 'not finalized'];
        $d = slip_data($ym, $emp); if (!$d) return ['error' => 'not found'];
        return ['emp_id' => $emp, 'name' => $d['emp']['name'], 'month' => $ym] + array_intersect_key($d['calc'], array_flip(['earnings', 'deductions', 'gross', 'total_ded', 'net', 'days', 'payable_days', 'lop_days'])) + ['net_words' => amount_words($d['calc']['net'])]; })(),
    'employee_slips' => rows('SELECT l.month, l.gross, l.net, l.pay_status FROM ' . T('lines') . ' l JOIN ' . T('runs') . " r ON r.month=l.month WHERE l.emp_id=? AND r.status IN ('locked','paid') ORDER BY l.month DESC", [$emp]),
    default => ['error' => 'unknown action'],
};
echo json_encode($out ?? ['error' => 'not found'], JSON_PRETTY_PRINT);
