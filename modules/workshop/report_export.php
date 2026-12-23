<?php
/**
 * A workshop report, downloaded: Excel or PDF.
 *
 * Both are drawn from the same build the screen draws (modules/workshop/
 * _reports.php), with the same period, so the file says exactly what the page
 * said when the button was pressed.
 *
 * Excel is for working with the numbers. Two sheets: a Summary (the headline
 * figures and every breakdown) and the Register (one row per check or invoice,
 * real dates and real numbers, the header frozen and filterable, and totals
 * written as SUBTOTAL formulas so they follow whatever is filtered).
 *
 * PDF is for sending and filing: the company masthead, the same figures, and
 * the register on as many pages as it needs, numbered.
 *
 * Every download is written to the audit log. A report of who owes the
 * workshop money is the kind of document somebody will one day ask who took.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/xlsx.php';
require_once __DIR__ . '/../../includes/pdf_report.php';
require_once __DIR__ . '/_reports.php';
requireLogin();

$back    = BASE_URL . '/modules/workshop/reports.php';
$allowed = (canAccess('jobs') && canAccess('reports')) ? wkrAllowed() : [];
$key     = (string)($_GET['report'] ?? '');
$format  = (string)($_GET['format'] ?? '');

if (!isset($allowed[$key])) {
    setFlash('error', 'That report is not open to your account.');
    redirect($back);
}
if ($format !== 'xlsx' && $format !== 'pdf') {
    redirect($back . '?' . http_build_query(['report' => $key]));
}

$db     = getDB();
$inc    = $key === 'income' ? wkrNormalizeIncomeOpts($_GET) : ['sub' => 'income', 'scope' => ''];
$incQuery = $key === 'income'
    ? array_filter(['sub' => $inc['sub'], 'scope' => $inc['scope']], fn($v) => $v !== '')
    : [];
$period = wkrPeriod($db, $_GET);
$here   = $back . '?' . http_build_query(array_merge(['report' => $key], $incQuery, $period['query']));

try {
    $R = wkrBuild($db, $key, $period, $inc);
} catch (\Throwable $e) {
    error_log('workshop report export ' . $key . ': ' . $e->getMessage());
    setFlash('error', 'The report could not be produced just now. Please try again.');
    redirect($here);
}

$me  = authUser();
$now = (string)$db->query('SELECT NOW()')->fetchColumn();   // Nairobi time, as the data is
$company = [
    'name'    => getSetting('company_name', 'Mascardi'),
    'address' => trim((string)getSetting('company_address', '')),
    'phone'   => trim((string)getSetting('company_phone', '')),
    'email'   => trim((string)getSetting('company_email', '')),
    'pin'     => trim((string)getSetting('company_pin', '')),
];
$meta = [
    'company'   => $company['name'],
    'contact'   => implode('  ·  ', array_filter([
                       $company['address'], $company['phone'], $company['email'],
                       $company['pin'] !== '' ? 'PIN ' . $company['pin'] : '',
                   ])),
    'generated' => 'Generated ' . date('j M Y, H:i', strtotime($now)) . ' by ' . ($me['name'] ?? 'the system'),
    'author'    => (string)($me['name'] ?? ''),
];

logActivity('export', 'reports', null,
    'Downloaded the ' . $R['doc_title'] . ' as ' . ($format === 'pdf' ? 'PDF' : 'Excel')
    . ' for ' . $period['label'] . '.');

if ($format === 'pdf') {
    wkrSendPdf($R, $meta);
} else {
    wkrSendXlsx($R, $meta);
}
exit;

/* ══ PDF ═════════════════════════════════════════════════════════════════ */

/** A section as the PDF writer takes it: formatted text, right-aligned figures. */
function wkrPdfSpec(array $s): array
{
    $keep = array_keys(array_filter($s['cols'], fn($c) => ($c['pdf'] ?? true) !== false));
    $cell = function ($v, array $c, bool $total) {
        if ($c['type'] === 'chip' && is_array($v)) return ['t' => (string)$v['t'], 'tone' => $v['tone'] ?? 'mute'];
        if ($total && ($v === null || $v === '')) return '';
        return wkrFmt($v, $c['type']);
    };
    $out = [
        'title' => $s['title'] ?? '',
        'aside' => $s['aside'] ?? '',
        'span'  => $s['span'] ?? 1,
        'empty' => $s['empty'] ?? 'Nothing recorded in this period.',
        'cols'  => [],
        'rows'  => [],
        'total' => null,
    ];
    foreach ($keep as $i) {
        $c = $s['cols'][$i];
        $out['cols'][] = ['label' => $c['label'], 'w' => $c['w'] ?? 1,
                          'align' => wkrNumeric($c['type']) ? 'R' : 'L'];
    }
    foreach ($s['rows'] as $r) {
        $out['rows'][] = array_map(fn($i) => $cell($r[$i] ?? null, $s['cols'][$i], false), $keep);
    }
    if (!empty($s['total']) && $s['rows']) {
        $out['total'] = array_map(fn($i) => $cell($s['total'][$i] ?? null, $s['cols'][$i], true), $keep);
    }
    return $out;
}

function wkrSendPdf(array $R, array $meta): void
{
    $P    = $R['period'];
    $logo = companyLogo();
    $pdf  = new ReportPdf([
        'title'     => $R['doc_title'],
        'subtitle'  => $P['name'] !== '' ? $P['name'] . '  ·  ' . $P['range'] : $P['range'],
        'company'   => $meta['company'],
        'contact'   => $meta['contact'],
        'generated' => $meta['generated'],
        'author'    => $meta['author'],
        'footer'    => $meta['company'] . '  ·  ' . $R['doc_title'] . '  ·  ' . $P['range'] . '  ·  Confidential',
        // The company's own logo when one has been uploaded in Settings; the
        // house wordmark otherwise, which is drawn for a light page.
        'logo'      => $logo['exists'] ? $logo['file'] : BASE_PATH . '/assets/images/brand/wordmark.png',
    ]);

    $pdf->kpis(array_map(fn($k) => [
        'label' => $k['label'], 'value' => wkrKpiFmt($k), 'note' => $k['note'] ?? '', 'tone' => $k['tone'] ?? 'accent',
    ], $R['kpis']));

    foreach ($R['groups'] as $g) {
        $pdf->group(array_map('wkrPdfSpec', $g));
    }

    $reg = wkrPdfSpec($R['register']);
    $reg['aside'] = $R['register']['aside'];
    $pdf->table($reg);

    $pdf->section('About these figures');
    foreach ($R['notes'] as $n) $pdf->note('•  ' . $n);

    $pdf->send(wkrFileName($R, 'pdf'));
}

/* ══ Excel ═══════════════════════════════════════════════════════════════ */

/** The styles every workshop report workbook uses. */
function wkrXlsxStyles(): array
{
    $ink = '101828'; $ink2 = '475467'; $ink3 = '667085';
    $head = ['fill' => '1D2939', 'color' => 'FFFFFF', 'bold' => true];
    $tot  = ['fill' => 'EEF2F6', 'bold' => true, 'top' => '1D2939'];
    return [
        'title'    => ['bold' => true, 'size' => 16, 'color' => $ink, 'border' => false],
        'subtitle' => ['bold' => true, 'size' => 12, 'color' => '1D2939', 'border' => false],
        'meta'     => ['size' => 9, 'color' => $ink3, 'border' => false],
        'sec'      => ['bold' => true, 'size' => 11, 'color' => '1740B8', 'border' => false],
        'aside'    => ['italic' => true, 'size' => 9, 'color' => $ink3, 'border' => false],
        'note'     => ['size' => 9, 'color' => $ink2, 'wrap' => true, 'border' => false],
        'hdr'      => $head + ['align' => 'left', 'wrap' => true],
        'hdrR'     => $head + ['align' => 'right', 'wrap' => true],
        'txt'      => ['color' => $ink],
        'mute'     => ['color' => $ink3],
        'int'      => ['fmt' => '#,##0', 'align' => 'right'],
        'money'    => ['fmt' => '#,##0.00', 'align' => 'right'],
        'pct'      => ['fmt' => '0.0%', 'align' => 'right'],
        'km'       => ['fmt' => '#,##0" km"', 'align' => 'right'],
        'date'     => ['fmt' => 'dd mmm yyyy', 'align' => 'left'],
        'txtT'     => $tot,
        'intT'     => $tot + ['fmt' => '#,##0', 'align' => 'right'],
        'moneyT'   => $tot + ['fmt' => '#,##0.00', 'align' => 'right'],
        'pctT'     => $tot + ['fmt' => '0.0%', 'align' => 'right'],
        'kmT'      => $tot + ['fmt' => '#,##0" km"', 'align' => 'right'],
        'dateT'    => $tot + ['fmt' => 'dd mmm yyyy'],
        // Status words keep their colour in the workbook too, in the dark half
        // of the workshop's chip pairs, which is what reads on white.
        'tone_good'     => ['bold' => true, 'color' => '067647'],
        'tone_warn'     => ['bold' => true, 'color' => 'B54708'],
        'tone_serious'  => ['bold' => true, 'color' => 'C4320A'],
        'tone_critical' => ['bold' => true, 'color' => 'B42318'],
        'tone_info'     => ['bold' => true, 'color' => '175CD3'],
        'tone_mute'     => ['bold' => true, 'color' => $ink2],
    ];
}

/** One value as a cell: numbers as numbers, dates as dates, labels as text. */
function wkrXCell($v, string $type, bool $total = false): array
{
    $t = $total ? 'T' : '';
    if ($type === 'chip') {
        if (!is_array($v)) return xlsxText((string)$v, 'txt' . $t);
        return xlsxText((string)($v['t'] ?? ''), $total ? 'txtT' : 'tone_' . ($v['tone'] ?? 'mute'));
    }
    if ($v === null || $v === '') return xlsxText('', 'txt' . $t);
    if (wkrNumeric($type)) {
        return is_numeric($v) ? xlsxNumber((float)$v, $type . $t) : xlsxText((string)$v, 'txt' . $t);
    }
    if ($type === 'date' && wkrDate(substr((string)$v, 0, 10))) return xlsxDate((string)$v, 'date' . $t);
    return xlsxText((string)$v, 'txt' . $t);
}

function wkrHeaderCells(array $cols): array
{
    return array_map(fn($c) => xlsxText($c['label'], wkrNumeric($c['type']) ? 'hdrR' : 'hdr'), $cols);
}

function wkrSendXlsx(array $R, array $meta): void
{
    $P      = $R['period'];
    $defs   = wkrXlsxStyles();
    $footer = $meta['company'] . ' · ' . $R['doc_title'] . ' · ' . $P['range'];

    /* ── Summary ── */
    $rows = [];
    $h    = [];
    $rows[] = [xlsxText($meta['company'], 'title')];                 $h[1] = 24;
    $rows[] = [xlsxText($R['doc_title'], 'subtitle')];               $h[2] = 18;
    $rows[] = [xlsxText('Period: ' . $P['label'], 'meta')];
    $rows[] = [xlsxText($meta['generated'], 'meta')];
    $rows[] = [];
    $rows[] = [xlsxText('Key figures', 'sec')];                      $h[count($rows)] = 18;
    $rows[] = [xlsxText('Measure', 'hdr'), xlsxText('Value', 'hdrR'), xlsxText('Detail', 'hdr')];
    foreach ($R['kpis'] as $k) {
        $type = $k['type'] ?? 'int';
        $rows[] = [xlsxText($k['label'], 'txt'), wkrXCell($k['value'], $type), xlsxText((string)($k['note'] ?? ''), 'mute')];
    }

    $widest = 3;
    foreach ($R['groups'] as $g) {
        foreach ($g as $s) {
            $widest = max($widest, count($s['cols']));
            $rows[] = [];
            $rows[] = [xlsxText($s['title'], 'sec'), xlsxText((string)($s['aside'] ?? ''), 'aside')];
            $h[count($rows)] = 18;
            $rows[] = wkrHeaderCells($s['cols']);
            if (!$s['rows']) {
                $rows[] = [xlsxText($s['empty'] ?? 'Nothing recorded in this period.', 'mute')];
            }
            foreach ($s['rows'] as $r) {
                $cells = [];
                foreach ($s['cols'] as $i => $c) $cells[] = wkrXCell($r[$i] ?? null, $c['type']);
                $rows[] = $cells;
            }
            if (!empty($s['total']) && $s['rows']) {
                $cells = [];
                foreach ($s['cols'] as $i => $c) $cells[] = wkrXCell($s['total'][$i] ?? null, $c['type'], true);
                $rows[] = $cells;
            }
        }
    }

    $rows[] = [];
    $rows[] = [xlsxText('About these figures', 'sec')];
    $h[count($rows)] = 18;
    foreach ($R['notes'] as $note) {
        $rows[] = [xlsxMerge($note, $widest - 1, 'note')];
        // Merged cells do not grow to fit wrapped text, so the row is sized
        // for it: roughly the characters that fit across the merged width.
        $h[count($rows)] = 13 * max(1, (int)ceil(mb_strlen($note) / (28 + 15 * ($widest - 1)) * 1.1));
    }

    $summary = [
        'name'    => 'Summary',
        'rows'    => $rows,
        'widths'  => array_merge([30], array_fill(0, $widest - 1, 17)),
        'header'  => 0,
        'heights' => $h,
        'footer'  => $footer,
        'portrait'=> $widest <= 5,
    ];

    /* ── Register ── */
    $reg  = $R['register'];
    $cols = $reg['cols'];
    $rows = [];
    $rows[] = [xlsxText($reg['title'], 'subtitle')];
    $rows[] = [xlsxText($R['doc_title'] . ' · ' . $P['label'], 'meta')];
    $rows[] = [xlsxText($meta['generated'], 'meta')];
    $rows[] = [];
    $hdr    = 5;
    $rows[] = wkrHeaderCells($cols);
    foreach ($reg['rows'] as $r) {
        $cells = [];
        foreach ($cols as $i => $c) $cells[] = wkrXCell($r[$i] ?? null, $c['type']);
        $rows[] = $cells;
    }
    $first = $hdr + 1;
    $last  = $hdr + count($reg['rows']);
    if ($reg['rows'] && !empty($reg['total'])) {
        $cells = [];
        foreach ($cols as $i => $c) {
            $v = $reg['total'][$i] ?? null;
            if (!empty($c['sum']) && is_numeric($v)) {
                // SUBTOTAL(109, …) adds only the rows a filter leaves showing, so
                // the total answers for exactly what is on screen.
                $L = xlsxCol($i);
                $cells[] = xlsxFormula("SUBTOTAL(109,{$L}{$first}:{$L}{$last})", (float)$v, $c['type'] . 'T');
            } else {
                $cells[] = wkrXCell($v, $c['type'], true);
            }
        }
        $rows[] = $cells;
    } elseif (!$reg['rows']) {
        $rows[] = [xlsxText($reg['empty'], 'mute')];
    }

    $register = [
        'name'     => 'Register',
        'rows'     => $rows,
        'widths'   => array_map(fn($c) => (float)($c['xw'] ?? 14), $cols),
        'header'   => $hdr,
        'filter'   => (bool)$reg['rows'],
        'filterTo' => max($hdr, $last),
        'heights'  => [1 => 18, $hdr => 20],
        'footer'   => $footer,
    ];

    $path = xlsxWriteBook([$summary, $register], $defs, [
        'title'   => $R['doc_title'] . ' — ' . $P['label'],
        'subject' => $R['blurb'],
        'creator' => $meta['author'],
        'company' => $meta['company'],
    ]);
    if ($path === null) {
        setFlash('error', 'The Excel file could not be written on this server. The PDF download still works.');
        $failQ = array_merge(['report' => $R['key']],
            $R['key'] === 'income' ? array_filter(['sub' => $R['sub'] ?? '', 'scope' => $R['scope'] ?? ''], fn($v) => $v !== '') : [],
            $P['query']);
        redirect(BASE_URL . '/modules/workshop/reports.php?' . http_build_query($failQ));
    }
    while (ob_get_level() > 0) ob_end_clean();
    xlsxSend($path, wkrFileName($R, 'xlsx'));
}
