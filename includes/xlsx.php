<?php
/**
 * A small .xlsx writer — no library, because there is no composer vendor
 * directory on this install.
 *
 * The report used to go out as SpreadsheetML with a .xls extension. It carried
 * the formatting, but every modern Excel opens it with "the file format and
 * extension don't match — the file could be corrupted or unsafe", and Google
 * Sheets and most phone viewers refuse it outright. People learn to click
 * through the warning, which is exactly the habit you do not want to teach.
 *
 * A real .xlsx is a zip of XML parts. That is a couple of hundred lines to write
 * once and it opens silently everywhere, so this writes one.
 *
 * Deliberately narrow: text and numbers, named cell styles, column widths, a
 * frozen top row and an autofilter. That is what a report needs. It is not a
 * spreadsheet library and should not grow into one.
 */

if (!function_exists('xlsxText')) {

/** A text cell. */
function xlsxText(?string $v, string $style = ''): array
{
    return ['t' => 's', 'v' => (string)$v, 's' => $style];
}

/** A number cell — written as a number so the column can be summed. */
function xlsxNumber(float $v, string $style = ''): array
{
    return ['t' => 'n', 'v' => $v, 's' => $style];
}

/** A cell that spans columns to its right. */
function xlsxMerge(?string $v, int $across, string $style = ''): array
{
    return ['t' => 's', 'v' => (string)$v, 's' => $style, 'across' => max(0, $across)];
}

/**
 * A date cell, written as a real Excel date so the column sorts and filters
 * as dates rather than as text ("10 Dec" sorting before "9 Dec"). Give the
 * style a date 'fmt'. An empty or unreadable date comes back as an empty cell.
 */
function xlsxDate(?string $ymd, string $style = ''): array
{
    $ymd = substr((string)$ymd, 0, 10);
    $d   = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('UTC'));
    if (!$d || $d->format('Y-m-d') !== $ymd) return xlsxText('', $style);
    // Excel counts days from 30 December 1899, the day before its day one.
    $serial = (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))->diff($d)->days;
    return ['t' => 'n', 'v' => (float)$serial, 's' => $style];
}

/**
 * A formula, with the value it comes to when written. The cached value is what
 * a viewer that does not calculate (a phone preview, a mail attachment pane)
 * shows, so it must be the right answer and not a placeholder.
 */
function xlsxFormula(string $formula, float $cached, string $style = ''): array
{
    return ['t' => 'f', 'f' => ltrim($formula, '='), 'v' => $cached, 's' => $style];
}

/** XML text, with the control characters Excel refuses stripped out. */
function xlsxEsc(string $s): string
{
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? $s;
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** A1, B1 … Z1, AA1 — the column letters a cell reference needs. */
function xlsxCol(int $i): string
{
    $s = '';
    for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
        $s = chr(65 + (($n - 1) % 26)) . $s;
    }
    return $s;
}

/**
 * Turn the declarative style list into styles.xml, and hand back the name→index
 * map the cells refer to.
 *
 * Each style is ['fill'=>'RRGGBB', 'color'=>'RRGGBB', 'bold'=>bool,
 * 'italic'=>bool, 'size'=>10, 'align'=>'left|center|right', 'wrap'=>bool,
 * 'fmt'=>'#,##0', 'top'=>'RRGGBB', 'border'=>false] and every part is optional.
 *
 * Every styled cell gets the thin grid line on its right and bottom unless it
 * says 'border' => false, which is what a title above a table wants: a
 * heading drawn in a grid reads as a row of data.
 */
function xlsxStyles(array $defs): array
{
    // Index 0 of each table is the default, and fills 0 and 1 are reserved by
    // the format itself — an xlsx whose first fill is not "none" opens wrong.
    $fonts  = ['<font><sz val="10"/><name val="Calibri"/><color rgb="FF1F2937"/></font>'];
    $fills  = ['<fill><patternFill patternType="none"/></fill>',
               '<fill><patternFill patternType="gray125"/></fill>'];
    $borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>',
                '<border><left/>'
                . '<right style="thin"><color rgb="FFE2E8F0"/></right><top/>'
                . '<bottom style="thin"><color rgb="FFE2E8F0"/></bottom><diagonal/></border>'];
    $numFmts = [];
    $xfs     = ['<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'];
    $map     = ['' => 0];

    foreach ($defs as $name => $d) {
        $fontId = 0;
        if (!empty($d['color']) || !empty($d['bold']) || !empty($d['italic']) || !empty($d['size'])) {
            $f = '<font><sz val="' . (float)($d['size'] ?? 10) . '"/><name val="Calibri"/>'
               . (!empty($d['bold'])   ? '<b/>' : '')
               . (!empty($d['italic']) ? '<i/>' : '')
               . '<color rgb="FF' . ($d['color'] ?? '1F2937') . '"/></font>';
            $fontId = array_search($f, $fonts, true);
            if ($fontId === false) { $fonts[] = $f; $fontId = count($fonts) - 1; }
        }

        $fillId = 0;
        if (!empty($d['fill'])) {
            $f = '<fill><patternFill patternType="solid">'
               . '<fgColor rgb="FF' . $d['fill'] . '"/><bgColor indexed="64"/></patternFill></fill>';
            $fillId = array_search($f, $fills, true);
            if ($fillId === false) { $fills[] = $f; $fillId = count($fills) - 1; }
        }

        $borderId = (array_key_exists('border', $d) && !$d['border']) ? 0 : 1;
        if (!empty($d['top'])) {
            $b = '<border><left/><right style="thin"><color rgb="FFE2E8F0"/></right>'
               . '<top style="medium"><color rgb="FF' . $d['top'] . '"/></top>'
               . '<bottom style="thin"><color rgb="FFE2E8F0"/></bottom><diagonal/></border>';
            $borderId = array_search($b, $borders, true);
            if ($borderId === false) { $borders[] = $b; $borderId = count($borders) - 1; }
        }

        $numId = 0;
        if (!empty($d['fmt'])) {
            $code = $d['fmt'];
            $numId = array_search($code, $numFmts, true);
            if ($numId === false) { $numFmts[] = $code; $numId = count($numFmts) - 1; }
            $numId += 164;   // custom formats start at 164; below that is reserved
        }

        $align = '';
        if (!empty($d['align']) || !empty($d['wrap'])) {
            $align = '<alignment'
                   . (!empty($d['align']) ? ' horizontal="' . $d['align'] . '"' : '')
                   . ' vertical="center"'
                   . (!empty($d['wrap']) ? ' wrapText="1"' : '') . '/>';
        }

        $xfs[] = '<xf numFmtId="' . $numId . '" fontId="' . $fontId . '" fillId="' . $fillId
               . '" borderId="' . $borderId . '" xfId="0"'
               . ($numId  ? ' applyNumberFormat="1"' : '')
               . ($fontId ? ' applyFont="1"'   : '')
               . ($fillId ? ' applyFill="1"'   : '')
               . ' applyBorder="1"'
               . ($align  ? ' applyAlignment="1">' . $align . '</xf>' : '/>');
        $map[$name] = count($xfs) - 1;
    }

    $nf = '';
    foreach ($numFmts as $i => $code) {
        $nf .= '<numFmt numFmtId="' . (164 + $i) . '" formatCode="' . xlsxEsc($code) . '"/>';
    }

    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
         . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
         . ($nf ? '<numFmts count="' . count($numFmts) . '">' . $nf . '</numFmts>' : '')
         . '<fonts count="' . count($fonts) . '">' . implode('', $fonts) . '</fonts>'
         . '<fills count="' . count($fills) . '">' . implode('', $fills) . '</fills>'
         . '<borders count="' . count($borders) . '">' . implode('', $borders) . '</borders>'
         . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
         . '<cellXfs count="' . count($xfs) . '">' . implode('', $xfs) . '</cellXfs>'
         . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
         . '</styleSheet>';

    return [$xml, $map];
}

/**
 * Write a one-sheet workbook and return the path to it.
 *
 * The header is row 1: it is frozen and carries the filter dropdowns. This is
 * what every list export needs, and what the three exports that came before
 * xlsxWriteBook() were written against — they get exactly what they always got.
 *
 * @param array $rows    each row a list of cells from xlsxText()/xlsxNumber()
 * @param array $widths  column widths in characters
 * @param array $defs    named styles, see xlsxStyles()
 * @return string|null   temp file path, or null if it could not be written
 */
function xlsxWrite(string $sheetName, array $rows, array $widths, array $defs,
                   bool $autoFilter = true, bool $freezeHeader = true): ?string
{
    return xlsxWriteBook([[
        'name'    => $sheetName,
        'rows'    => $rows,
        'widths'  => $widths,
        'header'  => 1,
        'freeze'  => $freezeHeader,
        'filter'  => $autoFilter,
        'heights' => [1 => 30],
        'legacy'  => true,
    ]], $defs);
}

/**
 * Write a workbook of one or more sheets and return the path to it.
 *
 * A report is not a list. It opens with a title block — who, what, which
 * period, when it was produced — and only then the table, so the row that
 * freezes and carries the filters is wherever the table's header lands, not
 * row 1. Each sheet says where that is.
 *
 * Each sheet is an array of:
 *   name     sheet tab name (Excel allows 31 characters)
 *   rows     list of rows, each a list of cells
 *   widths   column widths in characters
 *   header   1-based row number of the table header; 0 for none
 *   freeze   freeze the rows above and including the header (default: yes)
 *   filter   filter dropdowns on the header (default: yes)
 *   filterTo last row the filter covers — the data, not a totals row beneath
 *            it, which would otherwise be sorted in among the data
 *   heights  [row number => height in points]
 *   footer   text printed at the foot of every page, beside "Page n of m"
 *   portrait print upright rather than landscape
 *
 * $props sets the file's own properties (title, subject, creator), which is
 * what Explorer and Finder show and what a document system files it under.
 */
function xlsxWriteBook(array $sheets, array $defs, array $props = []): ?string
{
    if (!class_exists('ZipArchive')) {
        error_log('xlsxWriteBook: ZipArchive is not available');
        return null;
    }
    if (!$sheets) return null;

    [$stylesXml, $map] = xlsxStyles($defs);

    $sheetXml = [];
    $names    = [];
    $defined  = [];
    foreach (array_values($sheets) as $si => $sh) {
        // Excel truncates sheet names at 31 and rejects these characters outright.
        $name = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/u', '-', (string)($sh['name'] ?? '')) ?: 'Sheet' . ($si + 1), 0, 31);
        while (in_array($name, $names, true)) $name = mb_substr($name, 0, 28) . ' ' . ($si + 1);
        $names[] = $name;

        [$xml, $hdr, $nCols, $lastRow] = xlsxSheetXml($sh, $map);
        $sheetXml[] = $xml;

        $quoted = "'" . str_replace("'", "''", $name) . "'";
        if ($hdr > 0 && empty($sh['legacy'])) {
            // Print the table header again at the top of every printed page.
            $defined[] = '<definedName name="_xlnm.Print_Titles" localSheetId="' . $si . '">'
                       . xlsxEsc($quoted) . '!$' . $hdr . ':$' . $hdr . '</definedName>';
        }
        if ($hdr > 0 && ($sh['filter'] ?? true) && empty($sh['legacy'])) {
            $to = max($hdr, (int)($sh['filterTo'] ?? $hdr));
            $defined[] = '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $si . '" hidden="1">'
                       . xlsxEsc($quoted) . '!$A$' . $hdr . ':$' . xlsxCol($nCols - 1) . '$' . $to . '</definedName>';
        }
    }

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    if ($tmp === false) return null;

    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) { @unlink($tmp); return null; }

    $hasProps = !empty($props);
    $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
           . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
           . '<Default Extension="xml" ContentType="application/xml"/>'
           . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
    foreach ($sheetXml as $i => $_) {
        $types .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $types .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . ($hasProps ? '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
                         . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>' : '')
            . '</Types>';
    $zip->addFromString('[Content_Types].xml', $types);

    $zip->addFromString('_rels/.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      . '<Relationship Id="rId1" Target="xl/workbook.xml"'
      . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"/>'
      . ($hasProps
          ? '<Relationship Id="rId2" Target="docProps/core.xml"'
            . ' Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties"/>'
            . '<Relationship Id="rId3" Target="docProps/app.xml"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties"/>'
          : '')
      . '</Relationships>');

    $sheetsList = '';
    $wbRels     = '';
    foreach ($names as $i => $name) {
        $sheetsList .= '<sheet name="' . xlsxEsc($name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        $wbRels     .= '<Relationship Id="rId' . ($i + 1) . '" Target="worksheets/sheet' . ($i + 1) . '.xml"'
                     . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"/>';
    }
    $zip->addFromString('xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
      . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
      . '<sheets>' . $sheetsList . '</sheets>'
      . ($defined ? '<definedNames>' . implode('', $defined) . '</definedNames>' : '')
      . '</workbook>');

    $zip->addFromString('xl/_rels/workbook.xml.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      . $wbRels
      . '<Relationship Id="rId' . (count($names) + 1) . '" Target="styles.xml"'
      . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"/>'
      . '</Relationships>');

    $zip->addFromString('xl/styles.xml', $stylesXml);
    foreach ($sheetXml as $i => $xml) {
        $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $xml);
    }

    if ($hasProps) {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $zip->addFromString('docProps/core.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
          . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/"'
          . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
          . '<dc:title>' . xlsxEsc((string)($props['title'] ?? '')) . '</dc:title>'
          . '<dc:subject>' . xlsxEsc((string)($props['subject'] ?? '')) . '</dc:subject>'
          . '<dc:creator>' . xlsxEsc((string)($props['creator'] ?? '')) . '</dc:creator>'
          . '<cp:lastModifiedBy>' . xlsxEsc((string)($props['creator'] ?? '')) . '</cp:lastModifiedBy>'
          . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
          . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
          . '</cp:coreProperties>');
        $zip->addFromString('docProps/app.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
          . '<Application>' . xlsxEsc((string)($props['company'] ?? 'Microsoft Excel')) . '</Application>'
          . '<Company>' . xlsxEsc((string)($props['company'] ?? '')) . '</Company>'
          . '</Properties>');
    }

    if (!$zip->close()) { @unlink($tmp); return null; }
    return $tmp;
}

/**
 * One worksheet's XML.
 *
 * @return array{0:string, 1:int, 2:int, 3:int}  xml, header row, columns, last row
 */
function xlsxSheetXml(array $sh, array $map): array
{
    $rows    = $sh['rows']   ?? [];
    $widths  = $sh['widths'] ?? [];
    $hdr     = (int)($sh['header'] ?? 0);
    $heights = $sh['heights'] ?? [];
    $legacy  = !empty($sh['legacy']);
    $freeze  = $hdr > 0 && ($sh['freeze'] ?? true);
    $filter  = $hdr > 0 && ($sh['filter'] ?? true);

    $cols = '';
    foreach ($widths as $i => $w) {
        $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1)
               . '" width="' . round($w, 2) . '" customWidth="1"/>';
    }

    $body = '';
    $merges = [];
    foreach ($rows as $rIdx => $cells) {
        $r = $rIdx + 1;
        $ht = $heights[$r] ?? null;
        $body .= '<row r="' . $r . '"' . ($ht ? ' ht="' . (float)$ht . '" customHeight="1"' : '') . '>';
        $c = 0;
        foreach ($cells as $cell) {
            $ref = xlsxCol($c) . $r;
            $s   = $map[$cell['s'] ?? ''] ?? 0;
            $t   = $cell['t'] ?? 's';
            if ($t === 'n') {
                $body .= '<c r="' . $ref . '" s="' . $s . '"><v>'
                       . rtrim(rtrim(number_format((float)$cell['v'], 4, '.', ''), '0'), '.')
                       . '</v></c>';
            } elseif ($t === 'f') {
                $body .= '<c r="' . $ref . '" s="' . $s . '"><f>' . xlsxEsc((string)$cell['f']) . '</f><v>'
                       . rtrim(rtrim(number_format((float)$cell['v'], 4, '.', ''), '0'), '.')
                       . '</v></c>';
            } else {
                $v = (string)($cell['v'] ?? '');
                $body .= '<c r="' . $ref . '" s="' . $s . '" t="inlineStr"><is><t xml:space="preserve">'
                       . xlsxEsc($v) . '</t></is></c>';
            }
            if (!empty($cell['across'])) {
                $merges[] = $ref . ':' . xlsxCol($c + (int)$cell['across']) . $r;
                // The cells a merge swallows still have to exist, or Excel repairs the file.
                for ($k = 1; $k <= (int)$cell['across']; $k++) {
                    $body .= '<c r="' . xlsxCol($c + $k) . $r . '" s="' . $s . '"/>';
                }
                $c += (int)$cell['across'];
            }
            $c++;
        }
        $body .= '</row>';
    }

    $nCols = max(1, count($widths));
    $nRows = max(1, count($rows));
    $dim   = 'A1:' . xlsxCol($nCols - 1) . $nRows;
    $last  = xlsxCol($nCols - 1);
    $below = 'A' . ($hdr + 1);
    $filterTo = max($hdr, (int)($sh['filterTo'] ?? $hdr));

    // Report sheets print fitted to the width of the paper, as many pages
    // down as they need. sheetPr comes first in the sequence, ahead of
    // dimension; pageSetup only honours fitToWidth when it is switched on here.
    $sheetPr = $legacy ? '' : '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>';
    $setup   = $legacy
        ? '<pageSetup orientation="landscape" paperSize="9" fitToWidth="1"/>'
        : '<pageSetup orientation="' . (!empty($sh['portrait']) ? 'portrait' : 'landscape')
          . '" paperSize="9" fitToWidth="1" fitToHeight="0"/>';
    $footer  = '';
    if (!$legacy && !empty($sh['footer'])) {
        // & is the header/footer language's escape character, so a literal one
        // in the text has to be doubled or it swallows the letter after it.
        $txt    = str_replace('&', '&&', (string)$sh['footer']);
        $footer = '<headerFooter><oddFooter>' . xlsxEsc('&L&8' . $txt . '&R&8Page &P of &N') . '</oddFooter></headerFooter>';
    }

    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . $sheetPr
        . '<dimension ref="' . $dim . '"/>'
        . '<sheetViews><sheetView workbookViewId="0"' . ($legacy ? '' : ' showGridLines="0"') . '>'
        . ($freeze
            ? '<pane ySplit="' . $hdr . '" topLeftCell="' . $below . '" activePane="bottomLeft" state="frozen"/>'
              . '<selection pane="bottomLeft" activeCell="' . $below . '" sqref="' . $below . '"/>'
            : '')
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/>'
        . ($cols ? '<cols>' . $cols . '</cols>' : '')
        . '<sheetData>' . $body . '</sheetData>'
        // Order matters, and it is the other way round from what this used to
        // say. ECMA-376 CT_Worksheet is a sequence, not a choice, and autoFilter
        // comes before mergeCells in it:
        //
        //   … sheetData, sheetCalcPr, sheetProtection, protectedRanges,
        //     scenarios, autoFilter, sortState, dataConsolidate,
        //     customSheetViews, mergeCells, phoneticPr, …,
        //     pageMargins, pageSetup, headerFooter, …
        //
        // Emitted the other way, Excel validates the part, fails on the
        // sequence and throws the whole worksheet away: "Replaced Part:
        // /xl/worksheets/sheet1.xml part with XML error. Load error", and a
        // workbook that opens empty. Only a sheet with both a merge and a
        // filter was affected, which is why it went unnoticed — a template or
        // a plain list has no merges.
        //
        // Well-formedness checks do not catch this, so the order is checked
        // against the schema sequence whenever this function changes.
        . ($filter ? '<autoFilter ref="A' . $hdr . ':' . $last . $filterTo . '"/>' : '')
        . ($merges ? '<mergeCells count="' . count($merges) . '">'
            . implode('', array_map(fn($m) => '<mergeCell ref="' . $m . '"/>', $merges))
            . '</mergeCells>' : '')
        . '<pageMargins left="0.3" right="0.3" top="0.4" bottom="' . ($legacy ? '0.4' : '0.5') . '" header="0.3" footer="0.3"/>'
        . $setup
        . $footer
        . '</worksheet>';

    return [$xml, $hdr, $nCols, $nRows];
}

/** Send the workbook and delete the temp file. */
function xlsxSend(string $path, string $fileName): void
{
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $fileName) . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    @unlink($path);
}

} // function_exists('xlsxText')
