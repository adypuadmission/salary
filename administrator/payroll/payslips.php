<?php
/* Salary slips for a month: search, view, bulk print (all / school-wise). */
require __DIR__ . '/inc/bootstrap.php';
require_perm('payslips');
$ym = current_month(); $_SESSION['pr_month'] = $ym;
$run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);
page_head('Salary Slips'); echo month_picker($ym, '<span class="ml-2">' . status_badge($run['status'] ?? null) . '</span>');
$l = rows('SELECT l.emp_id, l.school, l.net, l.pay_status, e.name, e.designation FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id WHERE l.month=? ORDER BY l.school, l.emp_id', [$ym]);
if (!$l) { echo '<div class="alert alert-info">No payroll for this month yet.</div>'; page_foot(); exit; }
if (!in_array($run['status'], ['locked', 'paid'])) echo '<div class="alert alert-warning py-2">Not finalized – slips show a DRAFT watermark and are not yet visible to employees.</div>';
echo "<p><a class='btn btn-plum btn-sm' target='_blank' href='payslip.php?month=$ym&all=1'><i class='fas fa-print'></i> Print all " . count($l) . ' slips</a></p>';
echo '<div class="card card-top"><div class="card-body"><table class="table table-sm pr-dt" style="width:100%"><thead><tr><th>Emp ID</th><th>Name</th><th>Designation</th><th>School</th><th class="money">Net</th><th>Payment</th><th></th></tr></thead><tbody>';
foreach ($l as $r) echo '<tr><td>' . h($r['emp_id']) . '</td><td>' . h($r['name']) . '</td><td>' . h($r['designation']) . '</td><td>' . h($r['school']) . "</td><td class='money'>" . inr($r['net']) . '</td><td>' . h($r['pay_status']) . "</td><td><a target='_blank' class='btn btn-sm py-0 btn-outline-primary' href='payslip.php?month=$ym&emp=" . urlencode($r['emp_id']) . "'><i class='fas fa-file-invoice'></i> View</a></td></tr>";
echo '</tbody></table></div></div>'; page_foot();
