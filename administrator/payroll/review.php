<?php
/* Pre-Run Review endpoint (JSON) for the "check once, then confirm" pop-up.
 *   GET  review.php?month=YYYY-MM&json=1          → full calculation window
 *   GET  review.php?month=YYYY-MM&xlsx=1          → the same window as an Excel file
 *   POST act=preview  edits={json}                → live re-calculation with HR's edits (nothing saved)
 *   POST act=confirm  edits={json} ticks={json}   → save edits, generate final salary sheet, stamp fingerprint */
require __DIR__ . '/inc/bootstrap.php';
require_perm('process');
$u = me(); $ym = current_month();
if (!preg_match('/^\d{4}-\d{2}$/', $ym)) { http_response_code(400); exit('Bad month'); }

$edits = function (): array {
    $e = json_decode($_POST['edits'] ?? '{}', true); if (!is_array($e)) return [];
    $out = []; foreach ($e as $id => $f) if (is_array($f) && preg_match('/^[A-Za-z0-9_\-\/]{1,30}$/', (string)$id)) $out[(string)$id] = $f;
    return $out;
};
$json = function ($d, int $code = 200) { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR); exit; };

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check(); $act = $_POST['act'] ?? '';
        if ($act === 'preview') { $P = review_payload($ym, $edits()); $json($P); }
        if ($act === 'confirm') {
            $r = review_confirm($ym, $edits(), json_decode($_POST['ticks'] ?? '{}', true) ?: [], trim((string)($_POST['note'] ?? '')), $u);
            $json(['ok' => 1, 'result' => $r, 'links' => ['sheet' => "reports.php?type=salary_sheet&month=$ym", 'process' => "process.php?month=$ym", 'payment' => "payment.php?month=$ym", 'slips' => "payslip.php?month=$ym"]]);
        }
        $json(['error' => 'Unknown action'], 400);
    }
    if (isset($_GET['xlsx'])) {
        $P = preview_payroll($ym); $rows = [];
        foreach ($P['rows'] as $r) $rows[] = [$r['id'], $r['name'], $r['school'], $r['desig'], $r['days'], $r['lop_days'], $r['paid_days'], $r['full_gross'], $r['gross'], $r['arrears'] + $r['other_earnings'],
            $r['pf'], $r['pt'], $r['tds'], $r['salary_adv'] + $r['short_ded'] + $r['other_deductions'] + $r['accs'], $r['ded'], $r['net'], $r['prev_net'] ?? '', $r['delta'] ?? '',
            implode('; ', $r['why']), implode(', ', array_map(fn($f) => $f[1], $r['flags'])), $r['hold'] ? 'HOLD' : ''];
        audit('review_download', count($rows) . ' rows', $ym);
        xlsx_download('Pre_Run_Review_' . date('M_Y', strtotime($ym . '-01')) . '.xlsx', ['Review' => ['title' => 'Pre-run salary review – ' . month_label($ym) . ' (not final – generated ' . date('d M Y H:i') . ')',
            'header' => ['Emp ID', 'Name', 'School', 'Designation', 'Days', 'LOP', 'Paid days', 'Full gross', 'Gross earned', 'One-time earnings', 'PF', 'PT', 'TDS', 'Recoveries', 'Total deductions', 'Net', 'Last month net', 'Change', 'Why it changed', 'Checks', 'Hold'],
            'rows' => $rows, 'money' => [7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17], 'totals' => true]]);
    }
    $json(review_payload($ym));
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    $json(['error' => $e->getMessage()] + (!empty($CFG['debug']) ? ['where' => basename($e->getFile()) . ':' . $e->getLine()] : []), 400);
}
