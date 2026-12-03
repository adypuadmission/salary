<?php
/* Indian-system amount in words: 125430 -> "Rupees One Lakh Twenty Five Thousand Four Hundred and Thirty Only" */
function amount_words(float $amt): string {
    $amt = round($amt, 2); $r = (int)floor($amt); $p = (int)round(($amt - $r) * 100);
    $w = $r ? num_words_in($r) : 'Zero';
    return 'Rupees ' . $w . ($p ? ' and ' . num_words_in($p) . ' Paise' : '') . ' Only';
}
function num_words_in(int $n): string {
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $two = function (int $x) use ($ones, $tens): string { return $x < 20 ? $ones[$x] : trim($tens[intdiv($x, 10)] . ' ' . $ones[$x % 10]); };
    $out = [];
    foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand']] as [$div, $name]) {
        if ($n >= $div) { $c = intdiv($n, $div); $out[] = ($c >= 100 ? num_words_in($c) : $two($c)) . ' ' . $name; $n %= $div; }
    }
    if ($n >= 100) { $out[] = $ones[intdiv($n, 100)] . ' Hundred'; $n %= 100; }
    if ($n) $out[] = (count($out) ? 'and ' : '') . $two($n);
    return implode(' ', $out);
}
