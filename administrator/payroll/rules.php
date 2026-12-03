<?php
/* The only "setup" HR and Accounts need: a handful of basic rules. */
require __DIR__ . '/inc/bootstrap.php';
require_perm('view_all');
$R = rules();
$canHr = can('rules_hr'); $canAc = can('rules_accounts');
$slabTxt = fn($s) => implode("\n", array_map(fn($x) => ($x[0] === null ? 'above' : $x[0]) . ' = ' . $x[1], $s));
$parseSlabs = function (string $t): array { $o = [];
    foreach (preg_split('/\R/', trim($t)) as $ln) if (preg_match('/^\s*(above|\d+)\s*=\s*([\d.]+)\s*$/i', $ln, $m)) $o[] = [strtolower($m[1]) === 'above' ? null : (int)$m[1], (float)$m[2]];
    if (!$o || end($o)[0] !== null) throw new InvalidArgumentException('Each slab list must end with an "above = x" line.'); return $o; };

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $p = $_POST; $changed = [];
    try {
        if ($canHr && ($p['section'] ?? '') === 'hr') {
            $set = ['structure_mode' => $p['structure_mode'] === 'components' ? 'components' : 'formula', 'basic_pct' => (float)$p['basic_pct'], 'hra_pct_of_basic' => (float)$p['hra_pct_of_basic'],
                'lta_divisor' => max(1, (float)$p['lta_divisor']), 'fixed_hostel' => (float)$p['fixed_hostel'], 'fixed_cea' => (float)$p['fixed_cea'], 'fixed_mobile' => (float)$p['fixed_mobile'],
                'days_basis' => in_array($p['days_basis'], ['fixed30', 'calendar']) ? $p['days_basis'] : 'fixed30',
                'pending_leave_as_lop' => !empty($p['pending_leave_as_lop']), 'variance_alert_pct' => (float)$p['variance_alert_pct'],
                'rounding' => $p['rounding'] === 'paise' ? 'paise' : 'rupee',
                'lop_prorate_components' => array_values(array_intersect(array_keys(EARNINGS), (array)($p['prorate'] ?? [])))];
        } elseif ($canAc && ($p['section'] ?? '') === 'accounts') {
            $set = ['pf_enabled' => !empty($p['pf_enabled']), 'pf_rate' => (float)$p['pf_rate'], 'pf_wage_ceiling' => (float)$p['pf_wage_ceiling'], 'pf_cap_amount' => (float)$p['pf_cap_amount'],
                'pt_february_on' => !empty($p['pt_february_on']), 'tds_projection' => $p['tds_projection'] === 'flat12' ? 'flat12' : 'fy',
                'employer_pf_rate' => (float)$p['employer_pf_rate'], 'pt_enabled' => !empty($p['pt_enabled']), 'pt_february' => (float)$p['pt_february'],
                'pt_slabs_male' => $parseSlabs($p['pt_slabs_male']), 'pt_slabs_female' => $parseSlabs($p['pt_slabs_female']),
                'tds_mode' => in_array($p['tds_mode'], ['auto', 'upload', 'none']) ? $p['tds_mode'] : 'auto', 'fy_label' => trim($p['fy_label']),
                'tds_exclude' => array_values(array_intersect(array_keys(EARNINGS), (array)($p['tds_exclude'] ?? []))),
                'new_regime' => ['std' => (float)$p['new_std'], 'rebate_limit' => (float)$p['new_rebate'], 'cess' => (float)$p['cess'], 'slabs' => $parseSlabs($p['new_slabs'])],
                'old_regime' => ['std' => (float)$p['old_std'], 'rebate_limit' => (float)$p['old_rebate'], 'cess' => (float)$p['cess'], 'slabs' => $parseSlabs($p['old_slabs'])],
                'debit_account' => preg_replace('/\D/', '', $p['debit_account']), 'debit_bank_ifsc_prefix' => strtoupper(substr(trim($p['debit_bank_ifsc_prefix']), 0, 4)),
                'rtgs_threshold' => (float)$p['rtgs_threshold'], 'narration' => mb_substr(trim($p['narration']), 0, 30)];
        } else throw new RuntimeException('Not allowed.');
        foreach ($set as $k => $v) if (($R[$k] ?? null) !== $v) { save_rule($k, $v); $changed[] = $k; }
        audit('rules_update', implode(', ', $changed) ?: 'no change'); flash($changed ? 'Rules saved: ' . h(implode(', ', $changed)) . '. Re-process the open month to apply.' : 'No changes.');
    } catch (Throwable $e) { flash(h($e->getMessage()), 'danger'); }
    redirect('rules.php');
}
$dis = fn($ok) => $ok ? '' : 'disabled';
$chk = fn($b) => $b ? 'checked' : '';
page_head('Payroll Rules (set once by HR & Accounts)');
?>
<p class="text-muted">These are the only rules the system needs. Everything else (LOP, PF, PT, TDS, net pay, Excel, slips, bank file) is calculated automatically.</p>
<div class="row">
<div class="col-lg-5 mb-3"><form method="post" class="card card-top h-100"><?= csrf_field() ?><input type="hidden" name="section" value="hr">
 <div class="card-header"><i class="fas fa-user-tie text-primary"></i> HR rules – attendance &amp; validation <?= $canHr ? '' : '<span class="badge badge-secondary">view only</span>' ?></div>
 <fieldset class="card-body" <?= $dis($canHr) ?>>
  <div class="form-group"><label>Salary structure method</label><select name="structure_mode" class="form-control">
    <option value="formula">ADYPU salary-sheet formulas – enter only monthly Gross (recommended)</option>
    <option value="components" <?= $R['structure_mode'] === 'components' ? 'selected' : '' ?>>Each component entered separately in the master Excel</option></select></div>
  <div class="form-row"><div class="col-4 form-group"><label class="small">Basic % of payable</label><input name="basic_pct" type="number" step="0.01" class="form-control" value="<?= h($R['basic_pct']) ?>"></div>
   <div class="col-4 form-group"><label class="small">HRA % of Basic</label><input name="hra_pct_of_basic" type="number" step="0.01" class="form-control" value="<?= h($R['hra_pct_of_basic']) ?>"></div>
   <div class="col-4 form-group"><label class="small">LTA = Basic ÷</label><input name="lta_divisor" type="number" class="form-control" value="<?= h($R['lta_divisor']) ?>"></div>
   <div class="col-4 form-group"><label class="small">Hostel Exp ₹</label><input name="fixed_hostel" type="number" class="form-control" value="<?= h($R['fixed_hostel']) ?>"></div>
   <div class="col-4 form-group"><label class="small">Child Edu ₹</label><input name="fixed_cea" type="number" class="form-control" value="<?= h($R['fixed_cea']) ?>"></div>
   <div class="col-4 form-group"><label class="small">Mobile Reimb ₹</label><input name="fixed_mobile" type="number" class="form-control" value="<?= h($R['fixed_mobile']) ?>"></div></div>
  <div class="rule-help mb-3" style="font-family:monospace;background:#f7eef3;padding:6px 8px;border-radius:4px">M = ROUND(Gross×Present/Total,0) · Basic = ROUND(M×<?= h($R['basic_pct']) ?>%) · HRA = ROUND(<?= h($R['hra_pct_of_basic']) ?>%×Basic) · LTA = ROUND(Basic/<?= h($R['lta_divisor']) ?>) · Hostel/CEA/Mobile = ROUND(amount×Present/Total) · Special = M − all others</div>
  <div class="form-group"><label>Days in month for salary</label><select name="days_basis" class="form-control">
    <option value="fixed30" <?= $R['days_basis'] === 'fixed30' ? 'selected' : '' ?>>Fixed 30 days every month (current ADYPU practice)</option>
    <option value="calendar" <?= $R['days_basis'] === 'calendar' ? 'selected' : '' ?>>Actual calendar days (28–31)</option></select>
    <div class="rule-help">Per-day salary = monthly component ÷ days. LOP deduction = per-day × LOP days.</div></div>
  <div class="form-group"><label>Components reduced for LOP</label><div class="row">
   <?php foreach (EARNINGS as $k => $l) echo "<div class='col-6'><div class='custom-control custom-checkbox'><input type='checkbox' class='custom-control-input' id='pr_$k' name='prorate[]' value='$k' " . $chk(in_array($k, $R['lop_prorate_components'])) . "><label class='custom-control-label' for='pr_$k'>" . h($l) . '</label></div></div>'; ?>
  </div></div>
  <div class="custom-control custom-switch mb-3"><input type="checkbox" class="custom-control-input" id="pl" name="pending_leave_as_lop" <?= $chk($R['pending_leave_as_lop']) ?>><label class="custom-control-label" for="pl">Treat leaves still pending approval as LOP</label></div>
  <div class="form-row"><div class="form-group col-6"><label>Alert if net changes more than (%)</label><input type="number" step="0.5" name="variance_alert_pct" class="form-control" value="<?= h($R['variance_alert_pct']) ?>"></div>
   <div class="form-group col-6"><label>Rounding</label><select name="rounding" class="form-control"><option value="rupee">Nearest rupee</option><option value="paise" <?= $R['rounding'] === 'paise' ? 'selected' : '' ?>>Paise (2 decimals)</option></select></div></div>
  <?php if ($canHr): ?><button class="btn btn-plum"><i class="fas fa-save"></i> Save HR rules</button><?php endif; ?>
 </fieldset></form></div>

<div class="col-lg-7 mb-3"><form method="post" class="card card-top h-100"><?= csrf_field() ?><input type="hidden" name="section" value="accounts">
 <div class="card-header"><i class="fas fa-calculator text-warning"></i> Accounts rules – statutory &amp; bank <?= $canAc ? '' : '<span class="badge badge-secondary">view only</span>' ?></div>
 <fieldset class="card-body" <?= $dis($canAc) ?>>
  <h6 class="text-muted">Provident Fund</h6>
  <div class="form-row align-items-end"><div class="col-3 form-group"><div class="custom-control custom-switch"><input type="checkbox" class="custom-control-input" id="pfe" name="pf_enabled" <?= $chk($R['pf_enabled']) ?>><label class="custom-control-label" for="pfe">PF on</label></div></div>
   <div class="col-3 form-group"><label>Employee %</label><input name="pf_rate" type="number" step="0.01" class="form-control" value="<?= h($R['pf_rate']) ?>"></div>
   <div class="col-3 form-group"><label>Max PF ₹ / month</label><input name="pf_cap_amount" type="number" class="form-control" value="<?= h($R['pf_cap_amount']) ?>"><input type="hidden" name="pf_wage_ceiling" value="<?= h($R['pf_wage_ceiling']) ?>"></div>
   <div class="col-3 form-group"><label>Employer %</label><input name="employer_pf_rate" type="number" step="0.01" class="form-control" value="<?= h($R['employer_pf_rate']) ?>"></div></div>
  <div class="rule-help mb-2">PF = MIN(ROUND(Basic × <?= h($R['pf_rate']) ?>%), <?= h($R['pf_cap_amount']) ?>) – as in the ADYPU salary sheet. 0 = no maximum. Per-employee fixed PF can be set in the master Excel.</div>
  <h6 class="text-muted mt-3">Professional Tax (Maharashtra)</h6>
  <div class="form-row"><div class="col-md-3 form-group"><div class="custom-control custom-switch mt-4"><input type="checkbox" class="custom-control-input" id="pte" name="pt_enabled" <?= $chk($R['pt_enabled']) ?>><label class="custom-control-label" for="pte">PT on</label></div></div>
   <div class="col-md-3 form-group"><label>Men: gross ≤ limit = PT</label><textarea name="pt_slabs_male" rows="3" class="form-control form-control-sm"><?= h($slabTxt($R['pt_slabs_male'])) ?></textarea></div>
   <div class="col-md-3 form-group"><label>Women</label><textarea name="pt_slabs_female" rows="3" class="form-control form-control-sm"><?= h($slabTxt($R['pt_slabs_female'])) ?></textarea></div>
   <div class="col-md-3 form-group"><label>February PT</label><input name="pt_february" type="number" class="form-control" value="<?= h($R['pt_february']) ?>">
     <div class="custom-control custom-checkbox mt-1"><input type="checkbox" class="custom-control-input" id="ptf" name="pt_february_on" <?= $chk($R['pt_february_on']) ?>><label class="custom-control-label small" for="ptf">Apply in February</label></div></div></div>
  <h6 class="text-muted mt-2">Income-tax TDS</h6>
  <div class="form-row"><div class="col-md-3 form-group"><label>TDS mode</label><select name="tds_mode" class="form-control">
     <option value="auto">Auto-calculate (override any employee via Excel)</option><option value="upload" <?= $R['tds_mode'] === 'upload' ? 'selected' : '' ?>>Only from uploaded Excel</option><option value="none" <?= $R['tds_mode'] === 'none' ? 'selected' : '' ?>>No TDS</option></select></div>
   <div class="col-md-2 form-group"><label>Projection</label><select name="tds_projection" class="form-control"><option value="fy">FY actual + remaining</option><option value="flat12" <?= $R['tds_projection'] === 'flat12' ? 'selected' : '' ?>>Gross × 12</option></select></div>
   <div class="col-md-2 form-group"><label>FY</label><input name="fy_label" class="form-control" value="<?= h($R['fy_label']) ?>"></div>
   <div class="col-md-2 form-group"><label>Cess %</label><input name="cess" type="number" step="0.1" class="form-control" value="<?= h($R['new_regime']['cess']) ?>"></div>
   <div class="col-md-3 form-group"><label>Exclude from TDS</label><select name="tds_exclude[]" multiple class="form-control" size="2"><?php foreach (EARNINGS as $k => $l) echo "<option value='$k' " . (in_array($k, $R['tds_exclude']) ? 'selected' : '') . '>' . h($l) . '</option>'; ?></select></div></div>
  <div class="form-row">
   <div class="col-md-6"><label>New regime: std deduction / rebate up to</label><div class="input-group input-group-sm mb-1"><input name="new_std" class="form-control" value="<?= h($R['new_regime']['std']) ?>"><input name="new_rebate" class="form-control" value="<?= h($R['new_regime']['rebate_limit']) ?>"></div>
     <textarea name="new_slabs" rows="7" class="form-control form-control-sm" title="income up to = rate %"><?= h($slabTxt($R['new_regime']['slabs'])) ?></textarea></div>
   <div class="col-md-6"><label>Old regime: std deduction / rebate up to</label><div class="input-group input-group-sm mb-1"><input name="old_std" class="form-control" value="<?= h($R['old_regime']['std']) ?>"><input name="old_rebate" class="form-control" value="<?= h($R['old_regime']['rebate_limit']) ?>"></div>
     <textarea name="old_slabs" rows="7" class="form-control form-control-sm"><?= h($slabTxt($R['old_regime']['slabs'])) ?></textarea></div></div>
  <div class="rule-help mb-2">Monthly TDS = (tax on projected FY income − TDS already deducted this FY) ÷ months left. Projected income = salary actually paid this FY + this month + gross × remaining months (from date of joining). A figure typed in the TDS column of the monthly Excel always wins. Check the slabs each April.</div>
  <h6 class="text-muted mt-3">Bank payment file</h6>
  <div class="form-row"><div class="col-md-4 form-group"><label>University debit A/c no.</label><input name="debit_account" class="form-control" value="<?= h($R['debit_account']) ?>"></div>
   <div class="col-md-2 form-group"><label>Bank IFSC prefix</label><input name="debit_bank_ifsc_prefix" class="form-control" maxlength="4" placeholder="HDFC" value="<?= h($R['debit_bank_ifsc_prefix']) ?>"></div>
   <div class="col-md-3 form-group"><label>RTGS from ₹</label><input name="rtgs_threshold" type="number" class="form-control" value="<?= h($R['rtgs_threshold']) ?>"></div>
   <div class="col-md-3 form-group"><label>Narration</label><input name="narration" class="form-control" value="<?= h($R['narration']) ?>"></div></div>
  <?php if ($canAc): ?><button class="btn btn-mustard"><i class="fas fa-save"></i> Save Accounts rules</button><?php endif; ?>
 </fieldset></form></div>
</div>
<?php page_foot();
