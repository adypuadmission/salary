<?php
/* Print-ready slip(s): ?month=YYYY-MM&emp=ID  or  ?month=YYYY-MM&school=Name (bulk)  or  &all=1 */
require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/slip_view.php';
$u = require_login(); $ym = preg_replace('/[^0-9-]/', '', $_GET['month'] ?? '');
$run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);
$final = $run && in_array($run['status'], ['locked', 'paid'], true);
if (can('payslips')) {
    if (!empty($_GET['emp'])) $ids = [$_GET['emp']];
    else $ids = array_column(rows('SELECT emp_id FROM ' . T('lines') . ' WHERE month=?' . (isset($_GET['school']) ? ' AND school=?' : '') . ' ORDER BY school, emp_id',
                                  isset($_GET['school']) ? [$ym, $_GET['school']] : [$ym]), 'emp_id');
} else {                                    // employees: only own slip, only after payroll is finalized
    if (!$final) { http_response_code(404); exit('Salary slip for this month is not released yet.'); }
    $ids = [$u['emp_id']];
}
$html = ''; foreach ($ids as $id) if ($d = slip_data($ym, $id)) $html .= render_slip($d, !$final);
if (!can('payslips')) audit('view_own_slip', $ym, $ym);
page_head('Salary Slip', false);
echo slip_css();
echo "<div class='no-print text-center py-2' style='position:sticky;top:0;background:#f4f6f9;z-index:5'><button onclick='window.print()' class='btn btn-plum btn-sm'><i class='fas fa-print'></i> Print / Save as PDF</button> <span class='small-muted ml-2'>" . count($ids) . ' slip(s) · ' . h(month_label($ym)) . ($final ? '' : ' · DRAFT (not finalized)') . '</span></div>';
echo $html ?: '<div class="alert alert-warning m-4">No slip found.</div>';
page_foot();
