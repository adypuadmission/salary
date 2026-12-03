<?php
/* Renders one salary slip in the existing ADYPU format (A4, print-ready). */
function render_slip(array $d, bool $draft = false): string {
    global $CFG; $e = $d['emp']; $c = $d['calc']; $ym = $d['line']['month'];
    $er = []; foreach (EARNINGS as $k => $l) if ((float)$c['earnings'][$k] != 0 || in_array($k, ['basic', 'special', 'hra'])) $er[] = [$l, $c['earnings'][$k]];
    $er[] = ['Arrears', $c['earnings']['arrears']]; if ($c['earnings']['other_earnings']) $er[] = ['Other Earnings', $c['earnings']['other_earnings']];
    $dr = [['Income Tax', $c['deductions']['tds']], ['Professional Tax', $c['deductions']['pt']], ['Provident Fund', $c['deductions']['pf']], ['ACCS membership fees deduction', $c['deductions']['accs']]];
    foreach (['salary_adv' => 'Salary Advance', 'short_ded' => 'Short Deduction', 'other_deductions' => 'Other Deductions'] as $k => $lbl) if (!empty($c['deductions'][$k])) $dr[] = [$lbl, $c['deductions'][$k]];
    $n = max(count($er), count($dr)) + 1;
    $mask = fn($s, $k = 4) => $s ? str_repeat('X', max(0, strlen($s) - $k)) . substr($s, -$k) : '';
    ob_start(); ?>
<div class="slip">
 <?php if ($draft) echo '<div class="wm">DRAFT – NOT APPROVED</div>'; ?>
 <div class="text-center"><img src="<?= h($CFG['org']['logo']) ?>" class="slip-logo"></div>
 <table class="slip-hd"><tr><td class="k">Salary slip for the month of</td><td>:</td><td class="v"><?= h(month_label($ym)) ?></td><td class="k2">PAN Number</td><td>:</td><td><?= h($mask($e['pan'], 4)) ?></td></tr>
  <tr><td class="k">Employee ID</td><td>:</td><td class="v"><?= h($e['emp_id']) ?></td><td class="k2">PF Number</td><td>:</td><td><?= h($e['pf_no']) ?></td></tr>
  <tr><td class="k">Employee Name</td><td>:</td><td class="v"><?= h($e['name']) ?></td><td class="k2">UAN No.</td><td>:</td><td><?= h($e['uan']) ?></td></tr>
  <tr><td class="k">Date of Joining</td><td>:</td><td class="v"><?= $e['doj'] ? date('d/m/Y', strtotime($e['doj'])) : '' ?></td><td class="k2">Bank A/c No.</td><td>:</td><td><?= h($mask($e['bank_ac'])) ?></td></tr>
  <tr><td class="k">Department</td><td>:</td><td class="v"><?= h($e['school']) ?></td><td class="k2">Total Days</td><td>:</td><td class="r"><?= (int)$c['days'] ?></td></tr>
  <tr><td class="k">Designation</td><td>:</td><td class="v"><?= h($e['designation']) ?></td><td class="k2">Payable Days</td><td>:</td><td class="r"><?= 0 + $c['payable_days'] ?></td></tr></table>
 <table class="slip-tb"><tr><th>EARNINGS</th><th class="r">Amount Rs.</th><th>DEDUCTIONS</th><th class="r">Amount Rs.</th></tr>
 <?php for ($i = 0; $i < $n; $i++) { $a = $er[$i] ?? ['', null]; $b = $dr[$i] ?? ['', null];
   echo '<tr><td class="b">' . h($a[0]) . '</td><td class="r">' . ($a[1] !== null ? number_format((float)$a[1], 2) : '') . '</td><td class="b">' . h($b[0]) . '</td><td class="r">' . ($b[1] !== null ? number_format((float)$b[1], 2) : '') . '</td></tr>'; } ?>
 <tr class="tot"><td class="b">Gross salary</td><td class="r"><?= number_format($c['gross'], 2) ?></td><td class="b">Gross deductions</td><td class="r"><?= number_format($c['total_ded'], 2) ?></td></tr></table>
 <table class="slip-tb2"><tr><td class="b" style="width:22%">Net salary :</td><td class="b"><?= number_format($c['net'], 2) ?></td></tr><tr><td class="b">In Words :</td><td><?= h(amount_words($c['net'])) ?></td></tr></table>
 <table class="slip-tb2" style="width:45%"><tr><td class="b">Days in Month :</td><td><?= (int)$c['days'] ?></td></tr><tr><td class="b">Absent Days :</td><td><?= 0 + $c['lop_days'] ?></td></tr><tr><td class="b">Days Paid :</td><td><?= 0 + $c['payable_days'] ?></td></tr></table>
 <p class="slip-ft">This is a system generated payslip, does not require any signature</p>
 <p class="slip-ref">Ref: PR/<?= h(str_replace('-', '', $ym)) ?>/<?= h($e['emp_id']) ?> · TDS basis: <?= h($c['tds_calc']['source'] ?? '—') ?></p>
</div>
<?php return ob_get_clean();
}
function slip_css(): string { return <<<CSS
<style>
.slip{width:190mm;margin:0 auto 10mm;background:#fff;padding:8mm 9mm;font-family:Arial,Helvetica,sans-serif;font-size:11.5px;color:#000;position:relative;page-break-after:always;box-shadow:0 1px 6px rgba(0,0,0,.12)}
.slip:last-child{page-break-after:auto}.slip-logo{height:58px;margin-bottom:12px}
.slip-hd{width:100%;margin-bottom:14px}.slip-hd td{padding:2px 3px}.slip-hd .k,.slip-hd .k2{font-weight:bold;white-space:nowrap}.slip-hd .v{text-align:right;padding-right:28px}.slip-hd .k2{padding-left:10px}
.slip-tb,.slip-tb2{width:100%;border-collapse:collapse;margin-bottom:12px}.slip-tb th,.slip-tb td,.slip-tb2 td{border:1px solid #000;padding:2px 4px;height:17px}
.slip-tb th{text-align:left}.r{text-align:right}.b{font-weight:bold}.slip-tb .tot td{border-top:2px solid #000}
.slip-ft{text-align:center;font-weight:bold;margin:4px 0 0}.slip-ref{text-align:center;font-size:9px;color:#888;margin:2px 0 0}
.wm{position:absolute;top:45%;left:8%;font-size:46px;color:rgba(220,0,0,.13);transform:rotate(-25deg);font-weight:bold;pointer-events:none}
@media print{@page{size:A4;margin:8mm}.slip{box-shadow:none;margin:0;width:auto}body{background:#fff!important}}
</style>
CSS; }
