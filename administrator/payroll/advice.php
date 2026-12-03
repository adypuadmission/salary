<?php
/* Payment advice / covering letter to the bank for the salary batch. */
require __DIR__ . '/inc/bootstrap.php';
require_perm('payment');
$ym = current_month(); $R = rules();
$run = row('SELECT * FROM ' . T('runs') . ' WHERE month=?', [$ym]);
if (!$run || !in_array($run['status'], ['locked', 'paid'])) exit('Payroll not locked.');
$t = row('SELECT COUNT(*) n, SUM(net) a FROM ' . T('lines') . " l JOIN " . T('employees') . " e ON e.emp_id=l.emp_id WHERE l.month=? AND l.net>0 AND e.bank_ac<>'' AND e.ifsc<>''", [$ym]);
audit('payment_advice', 'printed', $ym);
page_head('Payment advice', false); ?>
<style>.letter{width:190mm;margin:10mm auto;background:#fff;padding:14mm;font-family:Georgia,serif;font-size:13.5px;line-height:1.6;box-shadow:0 1px 6px rgba(0,0,0,.12)}@media print{.letter{box-shadow:none;margin:0}}</style>
<div class="no-print text-center py-2"><button onclick="window.print()" class="btn btn-plum btn-sm"><i class="fas fa-print"></i> Print</button></div>
<div class="letter">
 <img src="<?= h($CFG['org']['logo']) ?>" style="height:46px"><hr style="border-color:#7F1F5D">
 <p>Ref: ADYPU/ACCTS/SAL/<?= h(str_replace('-', '', $ym)) ?> &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; Date: <?= date('d/m/Y') ?></p>
 <p>To,<br>The Branch Manager,<br>____________________________ Bank,<br>____________________________</p>
 <p><b>Subject: Transfer of staff salary for the month of <?= h(month_label($ym)) ?></b></p>
 <p>Dear Sir / Madam,</p>
 <p>Kindly debit our account No. <b><?= h($R['debit_account'] ?: '______________') ?></b> by <b>₹<?= inr($t['a']) ?></b> (<?= h(amount_words((float)$t['a'])) ?>) and credit the accounts of <b><?= (int)$t['n'] ?></b> employees as per the enclosed bulk-upload file <i>ADYPU_Salary_Bank_<?= date('M_Y', strtotime($ym . '-01')) ?></i>, towards salary for <?= h(month_label($ym)) ?>.</p>
 <p>The file total and beneficiary count above may be matched with the uploaded file before processing.</p>
 <p>Thanking you,<br>Yours faithfully,</p><br><br>
 <table style="width:100%"><tr><td>______________________<br>Finance Officer</td><td style="text-align:right">______________________<br><?= h($CFG['org']['signatory']) ?></td></tr></table>
 <p class="small-muted mt-4">Encl.: Bank upload file (<?= (int)$t['n'] ?> records)</p>
</div>
<?php page_foot();
