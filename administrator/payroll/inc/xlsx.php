<?php
/* Minimal, dependency-free XLSX reader & writer (needs only PHP's zip + SimpleXML extensions). */

/** List sheets of an .xlsx/.xlsm: [['name'=>..,'state'=>'visible|hidden']] */
function xlsx_sheets(string $file): array {
    $z = new ZipArchive(); if ($z->open($file) !== true) return [];
    $wb = simplexml_load_string($z->getFromName('xl/workbook.xml')); $z->close(); $o = [];
    foreach ($wb->sheets->sheet as $s) $o[] = ['name' => (string)$s['name'], 'state' => (string)($s['state'] ?: 'visible')];
    return $o;
}
/** Read a sheet (by name, or the first sheet) into an array of associative rows keyed by header. Also reads .csv. */
function xlsx_read(string $file, ?string $sheetName = null, string $origName = ''): array {
    $ext = strtolower(pathinfo($origName ?: $file, PATHINFO_EXTENSION));
    if ($ext === 'csv') {
        $fh = fopen($file, 'r'); $rows = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '\\')) !== false) $rows[] = $r;
        fclose($fh); return rows_to_assoc($rows);
    }
    $z = new ZipArchive();
    if ($z->open($file) !== true) throw new RuntimeException('Not a valid .xlsx file. Save as "Excel Workbook (*.xlsx)" or CSV.');
    $ss = [];
    if (($x = $z->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($x);
        foreach ($sx->si as $si) { $t = ''; if (isset($si->t)) $t = (string)$si->t; else foreach ($si->r as $r) $t .= (string)$r->t; $ss[] = $t; }
    }
    $wb = simplexml_load_string($z->getFromName('xl/workbook.xml'));
    $rels = simplexml_load_string($z->getFromName('xl/_rels/workbook.xml.rels'));
    $target = null; $map = [];
    foreach ($rels->Relationship as $rel) $map[(string)$rel['Id']] = (string)$rel['Target'];
    foreach ($wb->sheets->sheet as $s) {
        $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        if ($target === null || ($sheetName && strcasecmp((string)$s['name'], $sheetName) === 0)) {
            $target = $map[$rid] ?? null;
            if ($sheetName && strcasecmp((string)$s['name'], $sheetName) === 0) break;
        }
    }
    $target = ltrim(str_replace('/xl/', '', $target ?? 'worksheets/sheet1.xml'), '/');
    $sheet = simplexml_load_string($z->getFromName('xl/' . $target));
    $z->close();
    $rows = [];
    foreach ($sheet->sheetData->row as $r) {
        $line = [];
        foreach ($r->c as $c) {
            $ref = (string)$c['r']; $col = col_index(preg_replace('/\d/', '', $ref)); $t = (string)$c['t'];
            if ($t === 's') $v = $ss[(int)$c->v] ?? '';
            elseif ($t === 'inlineStr') $v = (string)$c->is->t;
            elseif ($t === 'b') $v = ((string)$c->v) === '1';
            else $v = (string)$c->v;
            $line[$col] = $v;
        }
        if ($line) { $max = max(array_keys($line)); $full = array_fill(0, $max + 1, ''); foreach ($line as $k => $v) $full[$k] = $v; $rows[] = $full; }
    }
    return rows_to_assoc($rows);
}
function col_index(string $letters): int { $n = 0; foreach (str_split(strtoupper($letters)) as $ch) $n = $n * 26 + (ord($ch) - 64); return $n - 1; }
function col_letter(int $i): string { $s = ''; $i++; while ($i > 0) { $m = ($i - 1) % 26; $s = chr(65 + $m) . $s; $i = intdiv($i - 1, 26); } return $s; }
function norm_key(string $h): string { return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($h))), '_'); }
function rows_to_assoc(array $rows): array {
    // header = first row that has at least 2 non-empty cells
    while ($rows && count(array_filter($rows[0], fn($v) => trim((string)$v) !== '')) < 2) array_shift($rows);
    if (!$rows) return [];
    $hdr = []; foreach (array_shift($rows) as $i => $h) {            // empty header -> col_b ; duplicate -> name_2
        $k = norm_key((string)$h); if ($k === '') $k = 'col_' . strtolower(col_letter($i));
        $base = $k; $n = 2; while (in_array($k, $hdr, true)) $k = $base . '_' . $n++; $hdr[$i] = $k; }
    $out = [];
    foreach ($rows as $r) {
        if (!array_filter($r, fn($v) => trim((string)$v) !== '')) continue;
        $a = []; foreach ($hdr as $i => $k) if ($k !== '') $a[$k] = is_string($r[$i] ?? '') ? trim($r[$i] ?? '') : ($r[$i] ?? '');
        $out[] = $a;
    }
    return $out;
}
function excel_date($v): ?string {
    if ($v === '' || $v === null) return null;
    if (is_numeric($v)) return gmdate('Y-m-d', (int)(((float)$v - 25569) * 86400));
    $v = str_replace(['.', '-'], '/', (string)$v);
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);   // dd/mm/yyyy
    $t = strtotime(str_replace('/', '-', $v)); return $t ? date('Y-m-d', $t) : null;
}

/**
 * Write a workbook. $sheets = [ 'Sheet name' => ['header'=>[...], 'rows'=>[[...]], 'money'=>[colIdx,...], 'title'=>'optional title line', 'totals'=>true ] ]
 */
function xlsx_write(string $path, array $sheets): void {
    $z = new ZipArchive(); $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $esc = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $names = array_keys($sheets); $n = count($names);
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    for ($i = 1; $i <= $n; $i++) $ct .= "<Override PartName=\"/xl/worksheets/sheet$i.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
    $z->addFromString('[Content_Types].xml', $ct . '</Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach ($names as $i => $nm) { $k = $i + 1; $wb .= '<sheet name="' . $esc(mb_substr(preg_replace('#[\\\\/*?:\[\]]#', ' ', $nm), 0, 31)) . "\" sheetId=\"$k\" r:id=\"rId$k\"/>";
        $rel .= "<Relationship Id=\"rId$k\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet$k.xml\"/>"; }
    $rel .= '<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $z->addFromString('xl/workbook.xml', $wb . '</sheets><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', $rel);
    // styles: 0 normal, 1 header (bold white on purple), 2 money, 3 title, 4 total row money bold, 5 bold text
    $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##,##0.00"/></numFmts><fonts count="4"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="13"/><color rgb="FF7F1F5D"/><name val="Calibri"/></font><font><b/><sz val="10"/><name val="Calibri"/></font></fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF7F1F5D"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFDEBD3"/></patternFill></fill></fills><borders count="2"><border/><border><left style="thin"><color rgb="FFBFBFBF"/></left><right style="thin"><color rgb="FFBFBFBF"/></right><top style="thin"><color rgb="FFBFBFBF"/></top><bottom style="thin"><color rgb="FFBFBFBF"/></bottom></border></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="6"><xf borderId="1" applyBorder="1"/><xf fontId="1" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment wrapText="1" vertical="center" horizontal="center"/></xf><xf numFmtId="164" borderId="1" applyNumberFormat="1" applyBorder="1"/><xf fontId="2" applyFont="1"/><xf numFmtId="164" fontId="3" fillId="3" borderId="1" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/><xf fontId="3" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1"/></cellXfs></styleSheet>');
    foreach ($names as $i => $nm) {
        $s = $sheets[$nm]; $hdr = array_values($s["header"]); $money = array_flip($s['money'] ?? []); $rows = $s['rows']; $r = 1; $data = '';
        $cell = function (int $c, int $r, $v, int $style) use ($esc) {
            $ref = col_letter($c) . $r;
            if (is_array($v)) {                                   // ['f' => 'ROUND(L9*K9/J9,0)', 'v' => 150000]
                $cv = $v['v'] ?? null; $st = $style === 0 && is_numeric($cv) ? 2 : $style;
                return "<c r=\"$ref\" s=\"$st\"><f>" . $esc(ltrim($v['f'], '=')) . '</f>' . ($cv !== null && $cv !== '' ? (is_numeric($cv) ? "<v>$cv</v>" : '') : '') . '</c>';
            }
            if ((is_int($v) || is_float($v)) || ($style === 2 || $style === 4) && is_numeric($v)) return "<c r=\"$ref\" s=\"$style\"><v>" . (0 + $v) . '</v></c>';
            return "<c r=\"$ref\" s=\"$style\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . $esc($v) . '</t></is></c>';
        };
        if (!empty($s['title'])) { $data .= "<row r=\"$r\">" . $cell(0, $r, $s['title'], 3) . '</row>'; $r += 2; }
        $hr = $r; $data .= "<row r=\"$r\" ht=\"30\" customHeight=\"1\">"; foreach ($hdr as $c => $hv) $data .= $cell($c, $r, $hv, 1); $data .= '</row>'; $r++;
        $first = $r; $widths = array_map(fn($h) => max(10, min(40, mb_strlen((string)$h) + 2)), $hdr);
        foreach ($rows as $row) { $data .= "<row r=\"$r\">"; foreach (array_values($row) as $c => $v) {
            $data .= $cell($c, $r, $v, isset($money[$c]) && (is_numeric($v) || is_array($v)) ? 2 : 0); $widths[$c] = max($widths[$c] ?? 10, min(45, (int)ceil(mb_strlen(is_array($v) ? (string)($v['v'] ?? '') : (string)$v) * 1.2) + 3)); }
            $data .= '</row>'; $r++; }
        if (!empty($s['totals']) && $rows) { $data .= "<row r=\"$r\">" . $cell(0, $r, 'TOTAL', 5);
            foreach ($hdr as $c => $_) if ($c > 0) { $sum = 0; foreach ($rows as $rw) { $x = array_values($rw)[$c] ?? 0; $sum += (float)(is_array($x) ? ($x['v'] ?? 0) : (is_numeric($x) ? $x : 0)); }
                $data .= isset($money[$c]) ? '<c r="' . col_letter($c) . $r . '" s="4"><f>SUM(' . col_letter($c) . $first . ':' . col_letter($c) . ($r - 1) . ')</f><v>' . round($sum, 2) . '</v></c>' : $cell($c, $r, '', 5); }
            $data .= '</row>'; }
        foreach ($s['footer'] ?? [] as $fr) { $r++; $data .= "<row r=\"$r\">"; foreach ($fr as $c => $v) if ($v !== '' && $v !== null) $data .= $cell($c, $r, $v, 5); $data .= '</row>'; }
        foreach ($money as $mc => $_) $widths[$mc] = max($widths[$mc] ?? 10, 14);
        $cols = '<cols>'; foreach ($widths as $c => $w) $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . "\" width=\"$w\" customWidth=\"1\"/>"; $cols .= '</cols>';
        $pane = '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $hr . '" xSplit="2" topLeftCell="C' . ($hr + 1) . '" activePane="bottomRight" state="frozen"/></sheetView></sheetViews>';
        $af = $rows ? '<autoFilter ref="A' . $hr . ':' . col_letter(count($hdr) - 1) . ($hr + count($rows)) . '"/>' : '';
        $z->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>' . $pane . $cols . '<sheetData>' . $data . '</sheetData>' . $af . '<pageMargins left="0.3" right="0.3" top="0.4" bottom="0.4" header="0.2" footer="0.2"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>');
    }
    $z->close();
}
function xlsx_download(string $filename, array $sheets): never {
    $tmp = tempnam(sys_get_temp_dir(), 'prx'); xlsx_write($tmp, $sheets);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"'); header('Content-Length: ' . filesize($tmp));
    readfile($tmp); unlink($tmp); exit;
}
