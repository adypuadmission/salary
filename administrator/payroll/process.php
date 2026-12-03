<?php
/* Steps 6-8 & 10: calculate → validate → HR verify → Accounts approve → lock. */
require __DIR__ . '/inc/bootstrap.php';
require_perm('view_all');
$u = me(); $ym = current_month(); $_SESSION['pr_month'] = $ym;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $act = $_POST['act'] ?? '';
    try {
        $run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);
        if ($act === 'calculate') {
            throw new RuntimeException('Salaries are generated from the Review window: click “Review & generate final sheet”, check, edit if needed, then confirm.');
        } elseif ($act === 'note') {
            if (!can('hr_verify') && !can('approve')) throw new RuntimeException('Not allowed.');
            if (in_array($run['status'] ?? '', ['locked', 'paid'])) throw new RuntimeException('Locked.');
            q('UPDATE ' . T('lines') . ' SET hr_note=? WHERE month=? AND emp_id=?', [mb_substr(trim($_POST['note']), 0, 250), $ym, $_POST['emp_id']]);
            audit('hr_note', $_POST['emp_id'] . ': ' . $_POST['note'], $ym); flash('Note saved for ' . h($_POST['emp_id']));
        } elseif (isset(workflow()[$act])) {
            $w = workflow()[$act];
            if ($w['perm'] === 'admin' ? $u['role'] !== 'admin' : !can($w['perm'])) throw new RuntimeException('You are not allowed to ' . $w['label'] . '.');
            if (!$run || !in_array($run['status'], $w['from'], true)) throw new RuntimeException($w['label'] . ' is not possible from status "' . ($run['status'] ?? 'none') . '".');
            if ($act === 'hr_verify') {
                $rs = review_status($ym);
                if (!$rs['confirmed']) throw new RuntimeException('Open “Review & generate final sheet” and confirm the calculation first.');
                if ($rs['drift']) throw new RuntimeException('Data changed after the last confirmation (attendance, structure or rules). Open the Review window and confirm again.');
                $open = 0; foreach (rows('SELECT flags, hr_note FROM ' . T('lines') . ' WHERE month=?', [$ym]) as $l)
                    if (array_filter(json_decode($l['flags'], true) ?: [], fn($f) => $f[0] === 'danger') && trim((string)$l['hr_note']) === '') $open++;
                if ($open) throw new RuntimeException("$open employee(s) still have errors. Fix the data and re-calculate, or add an HR note explaining each one.");
            }
            if ($act === 'approve' && $u['role'] !== 'admin' && $run['verified_by'] === $u['emp_id']) throw new RuntimeException('Maker-checker: the person who HR-verified cannot also give Accounts approval.');
            if (in_array($act, ['reject', 'unlock']) && trim($_POST['reason'] ?? '') === '') throw new RuntimeException('Please give a reason.');
            $set = 'status=?' . ($w['col'] ? ", {$w['col']}_by=?, {$w['col']}_at=?" : '');
            $par = [$w['to']]; if ($w['col']) array_push($par, $u['emp_id'], date('Y-m-d H:i:s')); $par[] = $ym;
            q('UPDATE ' . T('runs') . " SET $set WHERE month=?", $par);
            audit($act, trim(($_POST['reason'] ?? '') . ' → ' . $w['to']), $ym); flash($w['label'] . ' done for ' . month_label($ym) . '.');
        }
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); flash(h($e->getMessage()), 'danger'); }
    redirect("process.php?month=$ym" . (!empty($_POST['only']) ? '&only=' . urlencode($_POST['only']) : ''));
}

$run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);
$lines = rows('SELECT l.*, e.name, e.designation FROM ' . T('lines') . ' l JOIN ' . T('employees') . ' e ON e.emp_id=l.emp_id WHERE l.month=? ORDER BY l.school, l.emp_id', [$ym]);
$st = $run['status'] ?? null; $locked = in_array($st, ['locked', 'paid']);
require_once __DIR__ . '/inc/review_modal.php'; $RS = review_status($ym);
page_head('Process Payroll');
if (can('process') && !$locked) echo review_modal($ym, isset($_GET['review']));
echo month_picker($ym, '<span class="ml-2">' . status_badge($st) . '</span>');
$btn = function (string $act, string $cls, string $ico, string $label, string $confirm = '', bool $reason = false) use ($ym) {
    return "<form method='post' class='d-inline-block mr-1 mb-1'" . ($confirm ? " data-confirm='" . h($confirm) . "'" : '') . '>' . csrf_field() .
        "<input type='hidden' name='act' value='$act'><input type='hidden' name='month' value='$ym'>" .
        ($reason ? "<input name='reason' class='form-control form-control-sm d-inline-block' style='width:180px' placeholder='Reason' required> " : '') .
        "<button class='btn btn-sm $cls'><i class='fas $ico'></i> $label</button></form>";
};
?>
<div class="card card-top mb-3"><div class="card-body py-2">
 <?php
 if (can('process') && !$locked) echo "<button type='button' class='btn btn-sm btn-review mr-1 mb-1' data-review-open><i class='fas fa-search-dollar'></i> " . ($run ? 'Review &amp; re-generate final sheet' : 'Review &amp; generate final sheet') . '</button>';
 if ($st === 'calculated' && can('hr_verify')) echo $btn('hr_verify', 'btn-primary', 'fa-user-check', 'HR Verify & submit to Accounts');
 if ($st === 'hr_verified' && can('approve')) echo $btn('approve', 'btn-warning', 'fa-stamp', 'Accounts Approve');
 if ($st === 'approved' && can('lock')) echo $btn('lock', 'btn-dark', 'fa-lock', 'Finalize & Lock', 'After locking, nobody can change this month. Continue?');
 if (in_array($st, ['hr_verified', 'approved']) && can('process')) echo $btn('reject', 'btn-outline-danger', 'fa-undo', 'Send back', '', true);
 if ($st === 'locked' && $u['role'] === 'admin') echo $btn('unlock', 'btn-outline-danger', 'fa-unlock', 'Unlock', '', true);
 if ($run) echo '<span class="small-muted ml-2">Calculated by ' . h($run['calculated_by']) . ' · ' . h($run['calculated_at']) .
     ($run['verified_by'] ? ' · HR: ' . h($run['verified_by']) : '') . ($run['approved_by'] ? ' · Accounts: ' . h($run['approved_by']) : '') . ($run['locked_by'] ? ' · Locked: ' . h($run['locked_by']) : '') . '</span>';
 ?>
</div></div>
<?php
if ($RS['last']) { $L = $RS['last']; $nE = count(json_decode($L['edits'], true) ?: []);
    echo $RS['drift'] ? "<div class='rv-banner drift'><i class='fas fa-exclamation-triangle big text-warning'></i><div><b>Data changed after the last confirmation.</b> Attendance, salary structure or rules were edited after " . h($L['user_id']) . ' confirmed on ' . h($L['ts']) . '. HR verification stays blocked until the calculation is reviewed and confirmed again.</div>' . (can('process') && !$locked ? "<button type='button' class='btn btn-sm btn-review ml-auto' data-review-open>Review again</button>" : '') . '</div>'
        : "<div class='rv-banner ok'><i class='fas fa-shield-alt big text-success'></i><div><b>Reviewed &amp; confirmed</b> by " . h($L['user_id']) . ' on ' . h(date('d M Y, H:i', strtotime($L['ts']))) . " · $nE change(s) · version {$RS['versions']} · fingerprint <span class='fp'>" . fp_short($L['fingerprint']) . '</span>' . ($L['note'] ? '<br><i>“' . h($L['note']) . '”</i>' : '') . '</div></div>';
} elseif ($run && !$locked) echo "<div class='rv-banner none'><i class='fas fa-search-dollar big' style='color:#7F1F5D'></i><div><b>Not reviewed yet.</b> Open the Review window, check everything once and confirm – HR verification unlocks after that.</div>" . (can('process') ? "<button type='button' class='btn btn-sm btn-review ml-auto' data-review-open>Open review</button>" : '') . '</div>';
?>

<?php if (!$lines): ?><div class="alert alert-info">No calculation yet for <?= h(month_label($ym)) ?>. Make sure the employee master and this month's attendance are uploaded, then click <b>Review &amp; generate final sheet</b>.</div>
<?php else:
$sumFlags = []; foreach ($lines as $l) foreach (json_decode($l['flags'], true) ?: [] as $f) $sumFlags[$f[1]] = ($sumFlags[$f[1]] ?? 0) + 1; ?>
<div class="mb-2"><?php foreach ($sumFlags as $k => $n) echo "<span class='flag flag-" . (in_array($k, ['NO_STRUCTURE', 'NO_ATTENDANCE', 'NO_BANK', 'BAD_IFSC', 'LOP_EXCEEDS', 'NEG_NET', 'NEG_SPECIAL']) ? 'danger' : 'warning') . "'>" . h($k) . " × $n</span> "; if (!$sumFlags) echo '<span class="flag" style="background:#d4edda;color:#155724">✓ All records passed validation</span>'; ?></div>
<?php $only = $_GET['only'] ?? '';
if ($only) $lines = array_values(array_filter($lines, fn($l) => array_filter(json_decode($l['flags'], true) ?: [], fn($f) => $f[0] === ($only === 'errors' ? 'danger' : 'warning'))));
echo '<div class="btn-group btn-group-sm mb-2">'; foreach (['' => 'All employees', 'errors' => 'Errors only', 'warnings' => 'Warnings only'] as $k => $lbl) echo "<a class='btn " . ($only === $k ? 'btn-plum' : 'btn-outline-secondary') . "' href='?month=$ym&only=$k'>$lbl</a>"; echo '</div>'; ?>
<div class="card card-top"><div class="card-body">
<table class="table table-sm table-hover pr-dt" style="width:100%"><thead><tr><th>Emp ID</th><th>Name</th><th>School</th><th class="text-right">Paid days</th><th class="text-right">LOP</th><th class="money">Gross</th><th class="money">PF</th><th class="money">PT</th><th class="money">TDS</th><th class="money">Other ded.</th><th class="money">Net</th><th>Checks</th><th>HR note</th><th></th></tr></thead><tbody>
<?php foreach ($lines as $l): $c = json_decode($l['data'], true); $fl = json_decode($l['flags'], true) ?: []; ?>
<tr><td><?= h($l['emp_id']) ?></td><td><?= h($l['name']) ?></td><td class="small"><?= h($l['school']) ?></td>
 <td class="text-right"><?= $c ? (0 + $c['payable_days']) . '/' . $c['days'] : '—' ?></td><td class="text-right"><?= $c && $c['lop_days'] ? '<b class="text-danger">' . (0 + $c['lop_days']) . '</b>' : 0 ?></td>
 <td class="money"><?= inr($l['gross'], 0) ?></td><td class="money"><?= inr($c['deductions']['pf'] ?? 0, 0) ?></td><td class="money"><?= inr($c['deductions']['pt'] ?? 0, 0) ?></td>
 <td class="money" title="<?= h($c['tds_calc']['source'] ?? '') ?>"><?= inr($c['deductions']['tds'] ?? 0, 0) ?></td><td class="money"><?= inr(($c['deductions']['accs'] ?? 0) + ($c['deductions']['other_deductions'] ?? 0) + ($c['deductions']['salary_adv'] ?? 0) + ($c['deductions']['short_ded'] ?? 0), 0) ?></td>
 <td class="money font-weight-bold"><?= inr($l['net'], 0) ?></td>
 <td><?php foreach ($fl as $f) echo "<span class='flag flag-{$f[0]}' title='" . h($f[2]) . "'>" . h($f[1]) . '</span>'; ?></td>
 <td><?php if (!$locked && (can('hr_verify') || can('approve'))): ?><form method="post" class="form-inline flex-nowrap"><?= csrf_field() ?><input type="hidden" name="act" value="note"><input type="hidden" name="month" value="<?= $ym ?>"><input type="hidden" name="emp_id" value="<?= h($l['emp_id']) ?>"><input type="hidden" name="only" value="<?= h($only) ?>"><input name="note" class="form-control form-control-sm" style="width:130px" value="<?= h($l['hr_note']) ?>"><button class="btn btn-sm btn-link px-1"><i class="fas fa-save"></i></button></form><?php else: echo h($l['hr_note']); endif; ?></td>
 <td><?php if ($c): ?><a target="_blank" href="payslip.php?month=<?= $ym ?>&emp=<?= urlencode($l['emp_id']) ?>" class="btn btn-sm py-0 btn-outline-secondary" title="Preview slip"><i class="fas fa-file-invoice"></i></a><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php endif; page_foot();
