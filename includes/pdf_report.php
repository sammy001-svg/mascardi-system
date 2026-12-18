<?php
/**
 * Report PDFs, written directly, with no library.
 *
 * composer.json names DOMPDF, but there is no vendor directory on this install
 * (includes/xlsx.php was written without a library for the same reason). A
 * report built on it would offer a PDF button that fails on the live site the
 * first time anybody presses it.
 *
 * A tabular report needs very little of PDF: the Helvetica fonts every viewer
 * already carries, filled rectangles, lines, text, and one image for the logo.
 * That is a few hundred lines, written once.
 *
 * What it does: an A4 page (landscape unless told otherwise) with a masthead on
 * the first page and a running header on the rest; a row of summary figures;
 * section headings; tables that break across pages and repeat their header
 * row; tables side by side; wrapped notes; and "Page n of m" on every page.
 *
 * What it deliberately does not do: fonts beyond standard Helvetica. Text is
 * therefore limited to Windows-1252, which covers English and the accented
 * Latin names this business deals with. Anything outside it prints as "?"
 * rather than failing. It is a report writer, not a PDF library, and should
 * not grow into one.
 */

if (!class_exists('ReportPdf')) {

final class ReportPdf
{
    private const ML = 36.0;   // margins, in points
    private const MR = 36.0;
    private const MT = 34.0;
    private const MB = 46.0;   // leaves room for the footer under the last row

    private const ROW_H  = 14.0;
    private const HEAD_H = 16.0;
    private const TOT_H  = 15.0;

    /** Colours by role, as 0–255 RGB. Status inks are the dark half of the
     *  workshop's chip pairs, which is what prints legibly on white. */
    private const C = [
        'ink'      => [16, 24, 40],    'ink2'   => [71, 84, 103],  'ink3'  => [102, 112, 133],
        'line'     => [228, 231, 236], 'head'   => [29, 41, 57],   'white' => [255, 255, 255],
        'zebra'    => [248, 250, 252], 'total'  => [238, 242, 246], 'tile' => [248, 250, 252],
        'accent'   => [37, 99, 235],
        'good'     => [6, 118, 71],    'warn'   => [181, 71, 8],   'serious' => [196, 50, 10],
        'critical' => [180, 35, 24],   'info'   => [23, 92, 211],  'mute'    => [71, 84, 103],
    ];

    private float $pw;
    private float $ph;
    /** @var string[] one content stream per page */
    private array $pages = [];
    private int   $cur = -1;
    /** Cursor: distance of the next thing from the TOP edge of the page. */
    private float $y = 0;
    private array $m;
    private ?array $logo = null;
    private bool  $footed = false;

    /**
     * @param array $meta  title, subtitle, company, contact, generated, footer,
     *                     author, logo (a file path), landscape (bool)
     */
    public function __construct(array $meta)
    {
        $this->m = $meta + [
            'title' => 'Report', 'subtitle' => '', 'company' => '', 'contact' => '',
            'generated' => '', 'footer' => '', 'author' => '', 'logo' => '', 'landscape' => true,
        ];
        [$this->pw, $this->ph] = $this->m['landscape'] ? [841.89, 595.28] : [595.28, 841.89];
        if ($this->m['logo'] !== '' && is_file($this->m['logo'])) {
            $this->logo = self::image($this->m['logo']);
        }
        $this->startPage();
    }

    /* ── Public: the things a report is made of ───────────────────────────── */

    /**
     * A row of summary figures.
     *
     * @param array $tiles  each ['label'=>, 'value'=>, 'note'=>?, 'tone'=>?]
     */
    public function kpis(array $tiles): void
    {
        $n = count($tiles);
        if (!$n) return;
        $per = min($n, 6);
        $gap = 8.0;
        $tw  = ($this->bodyW() - $gap * ($per - 1)) / $per;
        $th  = 50.0;
        foreach (array_chunk($tiles, $per) as $row) {
            $this->ensure($th + 8);
            foreach ($row as $i => $t) {
                $x = self::ML + $i * ($tw + $gap);
                $this->rect($x, $this->y, $tw, $th, 'tile', 'line');
                $this->rect($x, $this->y, 2.6, $th, $t['tone'] ?? 'accent');
                $this->text($x + 10, $this->y + 14, mb_strtoupper((string)$t['label']), 'B', 6.4, 'ink3', 'L', $tw - 16);
                $this->text($x + 10, $this->y + 32.5, (string)$t['value'], 'B', 14.5, 'ink', 'L', $tw - 16, true);
                if (!empty($t['note'])) {
                    $this->text($x + 10, $this->y + 43.5, (string)$t['note'], 'R', 6.8, 'ink3', 'L', $tw - 16);
                }
            }
            $this->y += $th + 8;
        }
        $this->y += 6;
    }

    /**
     * A table across the full width, breaking across pages as it needs to.
     *
     * @param array $spec  title, aside, cols (each label, w, align), rows, total
     *                     A cell is a string, or ['t'=>text, 'tone'=>role, 'b'=>bold].
     */
    public function table(array $spec): void
    {
        $x  = self::ML;
        $W  = $this->bodyW();
        $ws = $this->widths($spec['cols'], $W);
        $rows = $spec['rows'] ?? [];

        // Never leave a heading and a header row stranded at the foot of a page.
        $this->ensure((empty($spec['title']) ? 0 : 20) + self::HEAD_H + self::ROW_H * min(3, max(1, count($rows))));
        if (!empty($spec['title'])) $this->heading((string)$spec['title'], (string)($spec['aside'] ?? ''), $x, $W);
        $this->headerRow($spec['cols'], $ws, $x);

        if (!$rows) {
            $this->emptyRow($x, $W, (string)($spec['empty'] ?? 'Nothing recorded in this period.'));
        }
        foreach ($rows as $i => $r) {
            if ($this->y + self::ROW_H > $this->limit()) $this->continueTable($spec, $ws, $x, $W);
            $this->row($spec['cols'], $ws, $x, $r, $i);
        }
        if (!empty($spec['total'])) {
            if ($this->y + self::TOT_H > $this->limit()) $this->continueTable($spec, $ws, $x, $W);
            $this->row($spec['cols'], $ws, $x, $spec['total'], 0, true);
        }
        $this->y += 14;
    }

    /**
     * Several short tables side by side, each sized by its 'span'.
     *
     * They are kept together on one page. If the tallest of them could not fit
     * even on a fresh page, they are drawn one after another full width instead,
     * where they are free to break.
     */
    public function group(array $specs): void
    {
        $specs = array_values($specs);
        if (count($specs) === 1) { $this->table($specs[0]); return; }

        $gap   = 16.0;
        $spans = array_map(fn($s) => (float)($s['span'] ?? 1), $specs);
        $avail = $this->bodyW() - $gap * (count($specs) - 1);
        $need  = max(array_map(fn($s) => $this->blockHeight($s), $specs));

        if ($need > $this->ph - self::MB - 52) {
            foreach ($specs as $s) $this->table($s);
            return;
        }
        if ($this->y + $need > $this->limit()) $this->startPage();

        $top = $this->y;
        $x   = self::ML;
        $bottom = $top;
        foreach ($specs as $k => $s) {
            $w = $avail * $spans[$k] / array_sum($spans);
            $this->y = $top;
            $this->block($s, $x, $w);
            $bottom = max($bottom, $this->y);
            $x += $w + $gap;
        }
        $this->y = $bottom + 14;
    }

    /** A section heading across the full width. */
    public function section(string $title, string $aside = ''): void
    {
        $this->ensure(40);
        $this->heading($title, $aside, self::ML, $this->bodyW());
    }

    /** A wrapped paragraph of small print: definitions, footnotes. */
    public function note(string $text, float $size = 7.2): void
    {
        $lh = $size * 1.5;
        foreach ($this->wrap($text, 'R', $size, $this->bodyW()) as $line) {
            $this->ensure($lh);
            $this->raw(self::ML, $this->y + $size, $line, 'R', $size, 'ink2');
            $this->y += $lh;
        }
        $this->y += 3;
    }

    /** The finished file, as bytes. */
    public function render(): string
    {
        if (!$this->footed) {
            $n = count($this->pages);
            for ($i = 0; $i < $n; $i++) { $this->cur = $i; $this->footer($i + 1, $n); }
            $this->footed = true;
        }

        $objs = [];
        $add  = function (string $body) use (&$objs): int { $objs[] = $body; return count($objs); };
        $stream = function (string $dict, string $data, bool $deflate = true): string {
            if ($deflate && function_exists('gzcompress')) {
                $data = gzcompress($data, 6);
                $dict .= ' /Filter /FlateDecode';
            }
            return '<< ' . $dict . ' /Length ' . strlen($data) . " >>\nstream\n" . $data . "\nendstream";
        };

        $catalog = $add('');                 // filled in once the page tree's number is known
        $tree    = $add('');
        $f1 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $f2 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
        $f3 = $add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>');

        $xobj = '';
        if ($this->logo) {
            $L = $this->logo;
            $smask = '';
            if ($L['smask'] !== null) {
                $sm = $add($stream('/Type /XObject /Subtype /Image /Width ' . $L['w'] . ' /Height ' . $L['h']
                    . ' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode'
                    . ' /DecodeParms << /Predictor 15 /Colors 1 /BitsPerComponent 8 /Columns ' . $L['w'] . ' >>',
                    $L['smask'], false));
                $smask = ' /SMask ' . $sm . ' 0 R';
            }
            $im = $add($stream('/Type /XObject /Subtype /Image /Width ' . $L['w'] . ' /Height ' . $L['h']
                . ' /ColorSpace ' . $L['cs'] . ' /BitsPerComponent ' . $L['bpc']
                . ' /Filter /' . $L['filter'] . ($L['parms'] !== '' ? ' /DecodeParms << ' . $L['parms'] . ' >>' : '')
                . $smask, $L['data'], false));
            $xobj = ' /XObject << /Im1 ' . $im . ' 0 R >>';
        }
        $res = $add('<< /ProcSet [/PDF /Text /ImageB /ImageC /ImageI] /Font << /F1 ' . $f1 . ' 0 R /F2 '
                    . $f2 . ' 0 R /F3 ' . $f3 . ' 0 R >>' . $xobj . ' >>');

        $kids = [];
        foreach ($this->pages as $content) {
            $c = $add($stream('', $content));
            $kids[] = $add('<< /Type /Page /Parent ' . $tree . ' 0 R /MediaBox [0 0 '
                . sprintf('%.2F %.2F', $this->pw, $this->ph) . '] /Resources ' . $res . ' 0 R /Contents ' . $c . ' 0 R >>');
        }
        $objs[$tree - 1]    = '<< /Type /Pages /Kids [' . implode(' ', array_map(fn($k) => $k . ' 0 R', $kids))
                            . '] /Count ' . count($kids) . ' >>';
        $objs[$catalog - 1] = '<< /Type /Catalog /Pages ' . $tree . ' 0 R /PageLayout /OneColumn >>';

        $info = $add('<< /Title (' . self::esc(self::enc($this->m['title'] . ($this->m['subtitle'] !== '' ? ' - ' . $this->m['subtitle'] : ''))) . ')'
            . ' /Author (' . self::esc(self::enc((string)$this->m['author'])) . ')'
            . ' /Subject (' . self::esc(self::enc((string)$this->m['company'])) . ')'
            . ' /Creator (' . self::esc(self::enc((string)$this->m['company'])) . ')'
            . ' /Producer (Mascardi report writer)'
            . ' /CreationDate (D:' . gmdate('YmdHis') . "Z) >>");

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $off = [];
        foreach ($objs as $i => $body) {
            $off[$i + 1] = strlen($out);
            $out .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objs); $i++) $out .= sprintf("%010d 00000 n \n", $off[$i]);
        $out .= "trailer\n<< /Size " . (count($objs) + 1) . ' /Root ' . $catalog . ' 0 R /Info ' . $info
              . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return $out;
    }

    /** Send the file to the browser as a download. */
    public function send(string $fileName): void
    {
        $pdf  = $this->render();
        $safe = str_replace(['"', "\r", "\n"], '', $fileName);
        while (ob_get_level() > 0) ob_end_clean();   // nothing may precede %PDF
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $safe . '"; filename*=UTF-8\'\'' . rawurlencode($fileName));
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $pdf;
    }

    /* ── Page furniture ───────────────────────────────────────────────────── */

    private function startPage(): void
    {
        $this->pages[] = '';
        $this->cur = count($this->pages) - 1;
        $this->cur === 0 ? $this->masthead() : $this->runningHead();
    }

    private function masthead(): void
    {
        $x     = self::ML;
        $right = $this->pw - self::MR;
        $top   = self::MT;

        if ($this->logo) {
            $h = 26.0;
            $w = $h * $this->logo['w'] / $this->logo['h'];
            if ($w > 200) { $w = 200; $h = $w * $this->logo['h'] / $this->logo['w']; }
            $this->image_($x, $top, $w, $h);
            $ly = $top + $h + 13;
            $this->text($x, $ly, (string)$this->m['company'], 'B', 9, 'ink', 'L', 380);
        } else {
            $ly = $top + 15;
            $this->text($x, $ly, (string)$this->m['company'], 'B', 15, 'ink', 'L', 380);
        }
        if ($this->m['contact'] !== '') {
            $ly += 11;
            $this->text($x, $ly, (string)$this->m['contact'], 'R', 7.4, 'ink3', 'L', 380);
        }

        $ry = $top + 15;
        $this->text($right, $ry, (string)$this->m['title'], 'B', 16, 'ink', 'R', 400);
        if ($this->m['subtitle'] !== '') {
            $ry += 15;
            $this->text($right, $ry, (string)$this->m['subtitle'], 'R', 9.5, 'ink2', 'R', 400);
        }
        if ($this->m['generated'] !== '') {
            $ry += 12;
            $this->text($right, $ry, (string)$this->m['generated'], 'R', 7.4, 'ink3', 'R', 400);
        }

        $rule = max($ly, $ry) + 10;
        $this->rect($x, $rule, $right - $x, 1.6, 'accent');
        $this->y = $rule + 16;
    }

    private function runningHead(): void
    {
        $right = $this->pw - self::MR;
        $this->text(self::ML, 30, (string)$this->m['company'], 'B', 8.5, 'ink', 'L', 300);
        $this->text($right, 30, $this->m['title'] . ($this->m['subtitle'] !== '' ? '  ·  ' . $this->m['subtitle'] : ''),
                    'R', 8, 'ink2', 'R', 440);
        $this->line(self::ML, 37, $right, 37, 'line', 0.7);
        $this->y = 52;
    }

    private function footer(int $n, int $of): void
    {
        $right = $this->pw - self::MR;
        $fy = $this->ph - 24;
        $this->line(self::ML, $fy - 11, $right, $fy - 11, 'line', 0.7);
        $this->text(self::ML, $fy, (string)$this->m['footer'], 'R', 6.8, 'ink3', 'L', $this->bodyW() - 90);
        $this->text($right, $fy, "Page {$n} of {$of}", 'R', 6.8, 'ink2', 'R');
    }

    /* ── Tables ───────────────────────────────────────────────────────────── */

    private function heading(string $title, string $aside, float $x, float $w): void
    {
        $this->rect($x, $this->y + 1, 3, 11, 'accent');
        // The title has first claim on the line. The aside takes only the room
        // it needs, and is left off rather than squeezing the title into "…".
        $titleW = $this->width(self::enc($title), 'B', 10.5);
        $asideW = $aside !== '' ? $this->width(self::enc($aside), 'R', 7.4) : 0;
        if ($aside !== '' && 9 + $titleW + 14 + $asideW > $w) $aside = '';
        $this->text($x + 9, $this->y + 10.5, $title, 'B', 10.5, 'ink', 'L', $w - 9 - ($aside !== '' ? $asideW + 14 : 0));
        if ($aside !== '') $this->text($x + $w, $this->y + 10.5, $aside, 'R', 7.4, 'ink3', 'R');
        $this->y += 20;
    }

    private function headerRow(array $cols, array $ws, float $x): void
    {
        $this->rect($x, $this->y, array_sum($ws), self::HEAD_H, 'head');
        $cx = $x;
        foreach ($cols as $i => $c) {
            [$tx, $al] = $this->anchor($c, $cx, $ws[$i]);
            // A heading shrinks rather than losing the end of its own name.
            $this->text($tx, $this->y + 10.6, (string)$c['label'], 'B', 6.8, 'white', $al, $ws[$i] - 8, true);
            $cx += $ws[$i];
        }
        $this->y += self::HEAD_H;
    }

    private function row(array $cols, array $ws, float $x, array $cells, int $i, bool $total = false): void
    {
        $W = array_sum($ws);
        $h = $total ? self::TOT_H : self::ROW_H;
        if ($total) {
            $this->rect($x, $this->y, $W, $h, 'total');
            $this->line($x, $this->y, $x + $W, $this->y, 'head', 0.9);
        } elseif ($i % 2 === 1) {
            $this->rect($x, $this->y, $W, $h, 'zebra');
        }
        $this->line($x, $this->y + $h, $x + $W, $this->y + $h, 'line', 0.5);

        $cx = $x;
        foreach ($cols as $k => $c) {
            $cell = $cells[$k] ?? '';
            $t    = is_array($cell) ? (string)($cell['t'] ?? '') : (string)$cell;
            $tone = is_array($cell) ? ($cell['tone'] ?? null) : null;
            $bold = $total || $tone || (is_array($cell) && !empty($cell['b']));
            [$tx, $al] = $this->anchor($c, $cx, $ws[$k]);
            // Right-aligned is a figure: it shrinks to fit and is never cut.
            $this->text($tx, $this->y + $h / 2 + 2.6, $t, $bold ? 'B' : 'R', 7.3, $tone ?: 'ink', $al,
                        $ws[$k] - 8, ($c['align'] ?? 'L') === 'R');
            $cx += $ws[$k];
        }
        $this->y += $h;
    }

    private function emptyRow(float $x, float $W, string $msg): void
    {
        $this->line($x, $this->y + 20, $x + $W, $this->y + 20, 'line', 0.5);
        $this->text($x + $W / 2, $this->y + 13, $msg, 'I', 7.6, 'ink3', 'C', $W - 10);
        $this->y += 20;
    }

    /** A new page, with the table's title marked as continued and its header again. */
    private function continueTable(array $spec, array $ws, float $x, float $W): void
    {
        $this->startPage();
        if (!empty($spec['title'])) $this->heading($spec['title'] . ' (continued)', '', $x, $W);
        $this->headerRow($spec['cols'], $ws, $x);
    }

    /** A short table in a column of its own, with no page break inside it. */
    private function block(array $s, float $x, float $w): void
    {
        $ws = $this->widths($s['cols'], $w);
        if (!empty($s['title'])) $this->heading((string)$s['title'], (string)($s['aside'] ?? ''), $x, $w);
        $this->headerRow($s['cols'], $ws, $x);
        if (empty($s['rows'])) $this->emptyRow($x, $w, (string)($s['empty'] ?? 'Nothing recorded in this period.'));
        foreach ($s['rows'] ?? [] as $i => $r) $this->row($s['cols'], $ws, $x, $r, $i);
        if (!empty($s['total'])) $this->row($s['cols'], $ws, $x, $s['total'], 0, true);
    }

    private function blockHeight(array $s): float
    {
        return (empty($s['title']) ? 0 : 20) + self::HEAD_H
             + (empty($s['rows']) ? 20 : count($s['rows']) * self::ROW_H)
             + (empty($s['total']) ? 0 : self::TOT_H);
    }

    /** Column widths from their relative weights. */
    private function widths(array $cols, float $W): array
    {
        $w   = array_map(fn($c) => max(0.1, (float)($c['w'] ?? 1)), $cols);
        $sum = array_sum($w);
        return array_map(fn($v) => $W * $v / $sum, $w);
    }

    /** Where text starts in a cell, and which way it runs from there. */
    private function anchor(array $col, float $cx, float $w): array
    {
        $al = $col['align'] ?? 'L';
        if ($al === 'R') return [$cx + $w - 5, 'R'];
        if ($al === 'C') return [$cx + $w / 2, 'C'];
        return [$cx + 5, 'L'];
    }

    /* ── Drawing ──────────────────────────────────────────────────────────── */

    private function bodyW(): float { return $this->pw - self::ML - self::MR; }
    private function limit(): float { return $this->ph - self::MB; }

    private function ensure(float $h): void
    {
        if ($this->y + $h > $this->limit()) $this->startPage();
    }

    private function out(string $s): void { $this->pages[$this->cur] .= $s . "\n"; }

    private function rgb(string $role): array
    {
        $c = self::C[$role] ?? self::C['ink'];
        return [$c[0] / 255, $c[1] / 255, $c[2] / 255];
    }

    /** A filled rectangle, optionally outlined. $y is measured from the top. */
    private function rect(float $x, float $y, float $w, float $h, string $fill, ?string $stroke = null): void
    {
        [$r, $g, $b] = $this->rgb($fill);
        $ops = sprintf('%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f', $r, $g, $b, $x, $this->ph - $y - $h, $w, $h);
        if ($stroke !== null) {
            [$r, $g, $b] = $this->rgb($stroke);
            $ops .= sprintf(' %.3F %.3F %.3F RG 0.6 w %.2F %.2F %.2F %.2F re S', $r, $g, $b, $x, $this->ph - $y - $h, $w, $h);
        }
        $this->out('q ' . $ops . ' Q');
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $c, float $w): void
    {
        [$r, $g, $b] = $this->rgb($c);
        $this->out(sprintf('q %.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S Q',
            $r, $g, $b, $w, $x1, $this->ph - $y1, $x2, $this->ph - $y2));
    }

    private function image_(float $x, float $y, float $w, float $h): void
    {
        $this->out(sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /Im1 Do Q', $w, $h, $x, $this->ph - $y - $h));
    }

    /**
     * Text from UTF-8, made to fit $max points.
     *
     * A name may lose its tail to an ellipsis. A figure may not: "12,345,6…"
     * is a wrong number, not a short one. So with $shrink the type gets smaller
     * until it fits, and only below the smallest legible size does anything
     * get cut.
     */
    private function text(float $x, float $baseline, string $s, string $font = 'R', float $size = 8,
                          string $c = 'ink', string $align = 'L', ?float $max = null, bool $shrink = false): void
    {
        $t = self::enc($s);
        if ($max !== null && $max > 0) {
            $w = $this->width($t, $font, $size);
            if ($shrink && $w > $max) $size = max(4.6, $size * $max / $w);
            $t = $this->fit($t, $font, $size, $max);
        }
        $this->raw($x, $baseline, $t, $font, $size, $c, $align);
    }

    /** Text already in Windows-1252. */
    private function raw(float $x, float $baseline, string $t, string $font, float $size, string $c, string $align = 'L'): void
    {
        if ($t === '') return;
        $w = $this->width($t, $font, $size);
        if ($align === 'R') $x -= $w;
        elseif ($align === 'C') $x -= $w / 2;
        [$r, $g, $b] = $this->rgb($c);
        $f = ['R' => 'F1', 'B' => 'F2', 'I' => 'F3'][$font] ?? 'F1';
        $this->out(sprintf('BT /%s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td (%s) Tj ET',
            $f, $size, $r, $g, $b, $x, $this->ph - $baseline, self::esc($t)));
    }

    /* ── Text ─────────────────────────────────────────────────────────────── */

    private function width(string $t, string $font, float $size): float
    {
        $m = self::metrics()[$font === 'B' ? 'B' : 'R'];   // Oblique shares Helvetica's widths
        $u = 0;
        $n = strlen($t);
        for ($i = 0; $i < $n; $i++) {
            $o = ord($t[$i]);
            $u += $o >= 32 ? $m[$o - 32] : 0;
        }
        return $u * $size / 1000;
    }

    private function fit(string $t, string $font, float $size, float $max): string
    {
        if ($this->width($t, $font, $size) <= $max) return $t;
        $ell = "\x85";   // … in Windows-1252
        $lim = $max - $this->width($ell, $font, $size);
        while ($t !== '' && $this->width($t, $font, $size) > $lim) $t = substr($t, 0, -1);
        return rtrim($t) . $ell;
    }

    /** @return string[] lines, already in Windows-1252 */
    private function wrap(string $s, string $font, float $size, float $max): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $s) as $para) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($para)) as $word) {
                $w = self::enc($word);
                $try = $line === '' ? $w : $line . ' ' . $w;
                if ($this->width($try, $font, $size) <= $max) { $line = $try; continue; }
                if ($line !== '') $lines[] = $line;
                $line = $this->width($w, $font, $size) <= $max ? $w : $this->fit($w, $font, $size, $max);
            }
            $lines[] = $line;
        }
        return $lines;
    }

    private static function enc(string $s): string
    {
        $s = str_replace(["\u{00A0}", "\u{2009}", "\u{202F}"], ' ', $s);
        $out = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        return is_string($out) ? $out : (preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '');
    }

    private static function esc(string $t): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $t);
    }

    /**
     * Advance widths of Helvetica and Helvetica-Bold for characters 32–255 in
     * Windows-1252, in thousandths of the font size, from Adobe's metrics for
     * the standard fonts. They are what lets a figure line up against the
     * right edge of its column and a long name stop short of the next one.
     */
    private static function metrics(): array
    {
        static $m = null;
        if ($m !== null) return $m;
        $r = '278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,'
           . '556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,'
           . '1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,'
           . '667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,'
           . '333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,'
           . '556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,350,'
           . '556,350,222,556,333,1000,556,556,333,1000,667,333,1000,350,611,350,'
           . '350,222,222,333,333,350,556,1000,333,1000,500,333,944,350,500,667,'
           . '278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,'
           . '400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,'
           . '667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,'
           . '722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,'
           . '556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,'
           . '556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500';
        $b = '278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,'
           . '556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,'
           . '975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,'
           . '667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,'
           . '333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,'
           . '611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,350,'
           . '556,350,278,556,500,1000,556,556,333,1000,667,333,1000,350,611,350,'
           . '350,278,278,500,500,350,556,1000,333,1000,556,333,944,350,500,667,'
           . '278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,'
           . '400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,'
           . '722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,'
           . '722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,'
           . '556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,'
           . '611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556';
        return $m = [
            'R' => array_map('intval', explode(',', $r)),
            'B' => array_map('intval', explode(',', $b)),
        ];
    }

    /* ── The logo ─────────────────────────────────────────────────────────── */

    /**
     * A JPEG or PNG, ready to embed, or null if it is a kind this cannot use
     * (16-bit or interlaced PNG). A logo that will not load costs the masthead
     * its picture and nothing else; the company name is printed either way.
     */
    private static function image(string $path): ?array
    {
        $info = @getimagesize($path);
        if (!$info) return null;

        if ($info[2] === IMAGETYPE_JPEG) {
            $ch = (int)($info['channels'] ?? 3);
            return ['w' => $info[0], 'h' => $info[1], 'bpc' => 8, 'filter' => 'DCTDecode', 'parms' => '',
                    'cs' => $ch === 1 ? '/DeviceGray' : ($ch === 4 ? '/DeviceCMYK' : '/DeviceRGB'),
                    'data' => (string)file_get_contents($path), 'smask' => null];
        }
        if ($info[2] !== IMAGETYPE_PNG) return null;

        $f = (string)file_get_contents($path);
        if (substr($f, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
        $pos = 8;
        $ihdr = null; $pal = ''; $idat = '';
        while ($pos + 8 <= strlen($f)) {
            $len  = unpack('N', substr($f, $pos, 4))[1];
            $type = substr($f, $pos + 4, 4);
            $data = substr($f, $pos + 8, $len);
            $pos += 12 + $len;
            if ($type === 'IHDR') $ihdr = unpack('Nw/Nh/Cbit/Cct/Ccomp/Cfilt/Cint', $data);
            elseif ($type === 'PLTE') $pal = $data;
            elseif ($type === 'IDAT') $idat .= $data;
            elseif ($type === 'IEND') break;
        }
        if (!$ihdr || $ihdr['bit'] > 8 || $ihdr['int'] !== 0 || $idat === '') return null;

        $w = $ihdr['w']; $h = $ihdr['h']; $bit = $ihdr['bit']; $ct = $ihdr['ct'];
        $colors = match ($ct) { 0, 3, 4 => 1, 2, 6 => 3, default => 0 };
        if (!$colors) return null;
        $cs = match ($ct) {
            0, 4 => '/DeviceGray',
            2, 6 => '/DeviceRGB',
            3    => '[/Indexed /DeviceRGB ' . (intdiv(strlen($pal), 3) - 1) . ' <' . bin2hex($pal) . '>]',
        };
        $parms = '/Predictor 15 /Colors ' . $colors . ' /BitsPerComponent ' . $bit . ' /Columns ' . $w;

        if ($ct < 4) {
            return ['w' => $w, 'h' => $h, 'bpc' => $bit, 'filter' => 'FlateDecode', 'parms' => $parms,
                    'cs' => $cs, 'data' => $idat, 'smask' => null];
        }

        /* Transparency. PDF keeps the alpha as a separate greyscale image, so
           the channels are pulled apart scanline by scanline. Each PNG filter
           works byte by byte against the same channel of the pixel before or
           above, so the filtered bytes can be split as they are and each half
           still decodes with the filter byte its row started with. */
        if ($bit !== 8) return null;
        $raw = @gzuncompress($idat);
        if ($raw === false) return null;
        $bpp = $colors;          // colour bytes per pixel, alpha excluded
        $len = $w * ($bpp + 1);
        $color = ''; $alpha = '';
        for ($row = 0; $row < $h; $row++) {
            $p = $row * ($len + 1);
            $fb   = $raw[$p];
            $line = substr($raw, $p + 1, $len);
            $color .= $fb . preg_replace('/(.{' . $bpp . '})./s', '$1', $line);
            $alpha .= $fb . preg_replace('/.{' . $bpp . '}(.)/s', '$1', $line);
        }
        return ['w' => $w, 'h' => $h, 'bpc' => 8, 'filter' => 'FlateDecode', 'parms' => $parms,
                'cs' => $cs, 'data' => gzcompress($color), 'smask' => gzcompress($alpha)];
    }
}

} // class_exists('ReportPdf')
