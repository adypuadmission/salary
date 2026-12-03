<?php
/* Salary certificate: issue (with ref no. + online verification code) and render. */
function issue_certificate(string $empId, ?string $ym, string $purpose, string $to, string $by, bool $withYtd = false): int {
    if (!$ym) $ym = val('SELECT l.month FROM ' . T('lines') . ' l JOIN ' . T('runs') . " r ON r.month=l.month WHERE l.emp_id=? AND r.status IN ('locked','paid') ORDER BY l.month DESC LIMIT 1", [$empId]);
    if (!$ym) throw new RuntimeException('No finalized salary month found for ' . $empId . '.');
    $d = slip_data($ym, $empId); if (!$d) throw new RuntimeException('No salary record for ' . $empId . ' in ' . month_label($ym) . '.');
    // certificate shows the regular full-month salary (no LOP, arrears or one-time items)
    $st = row('SELECT * FROM ' . T('structure') . ' WHERE emp_id=?', [$empId]);
    $att = row('SELECT * FROM ' . T('attendance') . ' WHERE month=? AND emp_id=?', [$ym, $empId]) ?? [];
    $att = array_merge($att, ['lop_days' => 0, 'pending_leaves' => 0, 'arrears' => 0, 'other_earnings' => 0, 'other_deductions' => 0]);
    if ($st) $d['calc'] = compute_salary($d['emp'], $st, $att + ['tds_override' => null], $ym, json_decode($d['run']['rules_snapshot'] ?? '', true) ?: rules());
    $fyStart = (int)date('Y', strtotime($ym . '-01')) - ((int)date('n', strtotime($ym . '-01')) < 4 ? 1 : 0);
    $ytd = row('SELECT COUNT(*) n, SUM(gross) g, SUM(deductions) d, SUM(net) nt FROM ' . T('lines') . ' l JOIN ' . T('runs') . " r ON r.month=l.month WHERE l.emp_id=? AND l.month BETWEEN ? AND ? AND r.status IN ('locked','paid')", [$empId, "$fyStart-04", $ym]);
    $seq = (int)val('SELECT COUNT(*) FROM ' . T('certificates')) + 1;
    $ref = 'ADYPU/HR/SC/' . date('Y') . '/' . str_pad((string)$seq, 5, '0', STR_PAD_LEFT);
    $code = strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
    q('INSERT INTO ' . T('certificates') . ' (ref_no, verify_code, emp_id, month, purpose, addressed_to, issued_by, issued_at, snapshot) VALUES (?,?,?,?,?,?,?,?,?)',
      [$ref, $code, $empId, $ym, mb_substr($purpose, 0, 200), mb_substr($to, 0, 250), $by, date('Y-m-d H:i:s'), json_encode(['emp' => $d['emp'], 'calc' => $d['calc'], 'ytd' => $withYtd ? $ytd : null, 'fy' => "$fyStart-" . substr((string)($fyStart + 1), 2)])]);
    $id = (int)db()->lastInsertId();
    audit('certificate_issued', "$ref for $empId ($purpose)", $ym);
    return $id;
}
function render_certificate(array $c): string {
    global $CFG; $s = json_decode($c['snapshot'], true); $e = $s['emp']; $k = $s['calc'];
    $he = in_array(strtoupper(substr((string)$e['gender'], 0, 1)), ['F']) ? ['She', 'her', 'Ms./Dr.'] : ['He', 'his', 'Mr./Dr.'];
    $name = $e['name']; $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
    $vurl = $CFG['public_url'] ? rtrim($CFG['public_url'], '/') . '/verify.php?code=' . $c['verify_code'] : (isset($_SERVER['HTTP_HOST']) ? (($_SERVER['HTTPS'] ?? '') ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] : '') . $base . '/verify.php?code=' . $c['verify_code'];
    ob_start(); ?>
<div class="cert">
 <div class="cert-hd"><img src="<?= h($CFG['org']['logo']) ?>"><div class="addr"><?= h($CFG['org']['address']) ?></div></div>
 <div class="cert-meta"><span>Ref. No.: <b><?= h($c['ref_no']) ?></b></span><span>Date: <b><?= date('d/m/Y', strtotime($c['issued_at'])) ?></b></span></div>
 <h3 class="cert-title">SALARY CERTIFICATE</h3>
 <?php if ($c['addressed_to']) echo '<p>To,<br>' . nl2br(h($c['addressed_to'])) . '</p>'; else echo '<p class="text-center"><b>TO WHOM IT MAY CONCERN</b></p>'; ?>
 <p>This is to certify that <b><?= h($name) ?></b> (Employee ID: <b><?= h($e['emp_id']) ?></b>) is employed with <b><?= h($CFG['org']['name']) ?>, Pune</b>,
 working as <b><?= h($e['designation']) ?></b> in the <b><?= h($e['school']) ?></b> since <b><?= $e['doj'] ? date('d F Y', strtotime($e['doj'])) : '—' ?></b>.
 <?= $he[0] ?> is presently drawing the following monthly salary (as per the payroll for <b><?= h(month_label($c['month'])) ?></b>):</p>
 <table class="cert-tb"><tr><th>Earnings</th><th class="r">Monthly (₹)</th><th class="r">Annual (₹)</th></tr>
 <?php $full = 0; foreach (EARNINGS as $kk => $l) { $v = (float)$k['earnings'][$kk]; if (!$v) continue; $full += $v; echo '<tr><td>' . h($l) . "</td><td class='r'>" . inr($v) . "</td><td class='r'>" . inr($v * 12) . '</td></tr>'; } ?>
 <tr class="b"><td>Gross Salary</td><td class="r"><?= inr($full) ?></td><td class="r"><?= inr($full * 12) ?></td></tr>
 <tr><th>Deductions</th><th></th><th></th></tr>
 <?php foreach (['tds' => 'Income Tax (TDS)', 'pf' => 'Provident Fund', 'pt' => 'Professional Tax', 'accs' => 'ACCS', 'other_deductions' => 'Other'] as $kk => $l) { $v = (float)$k['deductions'][$kk]; if (!$v) continue;
   echo '<tr><td>' . h($l) . "</td><td class='r'>" . inr($v) . "</td><td class='r'>" . inr($kk === 'pt' ? $v * 11 + (float)rules()['pt_february'] : $v * 12) . '</td></tr>'; } ?>
 <tr class="b"><td>Total Deductions</td><td class="r"><?= inr($k['total_ded']) ?></td><td class="r"></td></tr>
 <tr class="b net"><td>Net Take-home Salary</td><td class="r"><?= inr($k['net']) ?></td><td class="r"><?= inr($k['net'] * 12) ?></td></tr></table>
 <p>Net monthly salary in words: <b><?= h(amount_words($k['net'])) ?></b>.
 <?php if (!empty($s['ytd']['n'])): ?> Salary actually paid in <?= h($s['fy'] ? 'FY ' . $s['fy'] : '') ?> up to <?= h(month_label($c['month'])) ?> (<?= (int)$s['ytd']['n'] ?> months): gross ₹<?= inr($s['ytd']['g']) ?>, net ₹<?= inr($s['ytd']['nt']) ?>.<?php endif; ?>
 Salary is credited to <?= $he[1] ?> bank account <?= $e['bank_ac'] ? 'no. XXXX' . h(substr($e['bank_ac'], -4)) . ' (' . h($e['bank_name'] ?: $e['ifsc']) . ')' : '' ?> every month.</p>
 <p>This certificate is issued at the request of the employee<?= $c['purpose'] ? ' for the purpose of <b>' . h($c['purpose']) . '</b>' : '' ?>, without any liability on the part of the University.</p>
 <div class="cert-sign"><div class="seal">University<br>Seal</div><div>______________________________<br><b><?= h($CFG['org']['signatory']) ?></b><br><?= h($CFG['org']['name']) ?></div></div>
 <div class="cert-ft">Verify this certificate online: <b><?= h($vurl) ?></b> &nbsp;·&nbsp; Verification code <b><?= h($c['verify_code']) ?></b><br>Annual figures are the current monthly salary × 12; annual PT reflects ₹<?= h(rules()['pt_february']) ?> in February.</div>
</div>
<?php return ob_get_clean();
}
function cert_css(): string { return '<style>
.cert{width:190mm;margin:8mm auto;background:#fff;padding:12mm 15mm;font-family:Georgia,"Times New Roman",serif;font-size:13.5px;line-height:1.55;color:#111;box-shadow:0 1px 6px rgba(0,0,0,.12);position:relative;border-top:6px solid #7F1F5D}
.cert-hd{display:flex;align-items:center;justify-content:space-between;border-bottom:2px solid #F89621;padding-bottom:6px}.cert-hd img{height:64px}.cert-hd .addr{font-size:10.5px;color:#555;max-width:62%;text-align:right;font-family:Arial}
.cert-meta{display:flex;justify-content:space-between;margin:10px 0 4px;font-size:12.5px}.cert-title{text-align:center;letter-spacing:3px;color:#7F1F5D;margin:14px 0;font-weight:bold;text-decoration:underline}
.cert-tb{width:100%;border-collapse:collapse;margin:8px 0 12px;font-family:Arial;font-size:12.5px}.cert-tb th,.cert-tb td{border:1px solid #999;padding:3px 7px}.cert-tb th{background:#f7eef3;text-align:left}.cert-tb .r{text-align:right}.cert-tb .b td{font-weight:bold}.cert-tb .net td{background:#fdf0dc}
.cert-sign{display:flex;justify-content:space-between;align-items:flex-end;margin-top:38px}.seal{width:90px;height:90px;border:1px dashed #bbb;border-radius:50%;display:flex;align-items:center;justify-content:center;text-align:center;font-size:10px;color:#aaa}
.cert-ft{margin-top:26px;font-size:9.5px;color:#666;border-top:1px solid #ddd;padding-top:4px;font-family:Arial}
@media print{@page{size:A4;margin:0}.cert{box-shadow:none;margin:0;width:auto;}body{background:#fff!important}}</style>'; }
