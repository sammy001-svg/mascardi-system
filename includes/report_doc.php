<?php
/**
 * The house style for formal reports: an A4 document on the company's
 * letterhead, opened in its own tab, saved as PDF through the browser's own
 * PDF writer (the way every document in the system is) or printed.
 *
 * Shared by the Sales Report (modules/sales/report.php) and the CRM Analytics
 * Report (modules/crm/analytics_report.php) so the company's documents look
 * like one company's: the same letterhead, from Settings (name, logo, address,
 * phone, e-mail, KRA PIN); the same title block, section headings, figure
 * tiles, tables, notes and sign-off; page numbers along the foot of every
 * printed page.
 *
 *   rdCompany()                   the company, from Settings
 *   rdStyles($footer)             the <style> block (footer: the printed foot line)
 *   rdToolbar(...)                the bar above the sheet, on screen only
 *   rdLetterhead($co, $tagline)   the letterhead
 *   rdSignoff($preparedBy, $roles)
 */

if (!function_exists('rdCompany')) {

function rdCompany(): array
{
    $contact = function_exists('companyContact') ? companyContact()
             : ['phone' => getSetting('company_phone', ''), 'email' => getSetting('company_email', '')];
    $logo = function_exists('companyLogo') ? companyLogo() : ['exists' => false, 'url' => ''];
    return [
        'name'  => (string)getSetting('company_name', 'Mascardi'),
        'addr'  => array_values(array_filter([trim(getSetting('company_address', '')), trim(getSetting('company_address_2', ''))])),
        'phone' => trim((string)($contact['phone'] ?? '')),
        'email' => trim((string)($contact['email'] ?? '')),
        'pin'   => trim((string)getSetting('company_pin', '')),
        'logo'  => !empty($logo['exists']) ? (string)$logo['url'] : '',
    ];
}

/** Text for inside a <style> block, where HTML entities are not decoded. */
function rdCss(string $v): string
{
    return str_replace(['\\', '"', "\n", "\r", '<'], ['\\\\', '\\"', ' ', ' ', '\\3C '], $v);
}

function rdStyles(string $footer): string
{
    $foot = rdCss($footer);
    return <<<CSS
<style>
/* The system's own colours: --wine is the house accent (its blue), --gold the
   warm one (its amber), the inks and lines its slate. */
:root { --wine: #1d4ed8; --wine-2: #2563eb; --gold: #f59e0b; --ink: #0f172a; --ink-2: #475569; --ink-3: #94a3b8; --line: #e2e8f0; --soft: #f8fafc; }
* { box-sizing: border-box; }
html, body { margin: 0; background: #e2e8f0; color: var(--ink); font-family: Inter, 'Helvetica Neue', Arial, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body { padding: 76px 0 40px; }
.bar { position: fixed; top: 0; left: 0; right: 0; z-index: 10; display: flex; align-items: center; gap: 10px; padding: 12px 20px;
       background: rgba(15, 23, 42, .92); color: #fff; backdrop-filter: blur(12px); box-shadow: 0 6px 24px rgba(0,0,0,.2); }
.bar b { font-size: 14px; } .bar span { font-size: 12px; opacity: .7; }
.bar .sp { flex: 1; }
.bar a, .bar button { display: inline-flex; align-items: center; gap: 8px; height: 38px; padding: 0 16px; border-radius: 10px; border: 1px solid rgba(255,255,255,.22);
       background: rgba(255,255,255,.08); color: #fff; font: 600 13px Inter, sans-serif; text-decoration: none; cursor: pointer; }
.bar .go { background: #2563eb; color: #fff; border-color: transparent; }
.tip { max-width: 210mm; margin: 0 auto 14px; font-size: 12px; color: #64748b; text-align: center; }
.sheet { width: 210mm; min-height: 297mm; margin: 0 auto; background: #fff; padding: 15mm 14mm 16mm; box-shadow: 0 18px 50px rgba(15, 23, 42, .18); font-size: 9.5pt; line-height: 1.5; }
.lh { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; }
.lh-brand { display: flex; align-items: center; gap: 14px; }
.lh-logo { width: 62px; height: 62px; object-fit: contain; }
.lh-mark { width: 58px; height: 58px; border-radius: 14px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 22pt; font-weight: 800;
           background: linear-gradient(135deg, var(--wine), var(--wine-2)); }
.lh-name { font-size: 19pt; font-weight: 800; letter-spacing: .04em; color: var(--wine); line-height: 1.05; text-transform: uppercase; }
.lh-tag { font-size: 7.5pt; letter-spacing: .22em; text-transform: uppercase; color: var(--ink-3); margin-top: 4px; }
.lh-contact { text-align: right; font-size: 8.5pt; color: var(--ink-2); line-height: 1.65; }
.lh-contact b { color: var(--ink); font-weight: 700; }
.lh-rule { height: 4px; margin: 12px 0 16px; border-radius: 2px; background: linear-gradient(90deg, var(--wine) 0%, var(--wine-2) 55%, #38bdf8 100%); }
.title { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; margin-bottom: 12px; }
.title h1 { margin: 0; font-size: 17pt; font-weight: 800; letter-spacing: .02em; color: var(--ink); }
.title p { margin: 2px 0 0; font-size: 10pt; color: var(--ink-2); }
.badge { display: inline-block; padding: 5px 12px; border-radius: 4px; background: var(--wine); color: #fff; font-size: 7.5pt; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; }
.meta { display: grid; grid-template-columns: repeat(3, 1fr); border: 1px solid var(--line); border-radius: 8px; overflow: hidden; margin-bottom: 14px; }
.meta div { padding: 7px 10px; border-right: 1px solid var(--line); border-bottom: 1px solid var(--line); }
.meta div:nth-child(3n) { border-right: 0; }
.meta div:nth-last-child(-n+3) { border-bottom: 0; }
.meta small { display: block; font-size: 6.8pt; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--ink-3); }
.meta b { font-size: 9pt; font-weight: 600; color: var(--ink); }
h2 { font-size: 10.5pt; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--wine); margin: 16px 0 8px; display: flex; align-items: center; gap: 8px; }
h2::after { content: ''; flex: 1; height: 1px; background: var(--line); }
h3 { font-size: 9pt; font-weight: 800; color: var(--ink); margin: 0 0 6px; }
.story { margin: 0 0 10px; font-size: 9.5pt; color: var(--ink-2); text-align: justify; }
.kpis { display: grid; grid-template-columns: repeat(var(--n, 5), 1fr); gap: 8px; }
.kpi { border: 1px solid var(--line); border-radius: 8px; padding: 9px 10px; background: var(--soft); border-top: 3px solid var(--k, var(--wine)); }
.kpi small { display: block; font-size: 6.8pt; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--ink-3); }
.kpi b { display: block; font-size: 12.5pt; font-weight: 800; color: var(--ink); margin-top: 2px; white-space: nowrap; }
.kpi em { display: block; font-style: normal; font-size: 7.5pt; color: var(--ink-3); margin-top: 1px; }
.dl { font-size: 7.5pt; font-weight: 700; }
.dl.up { color: #0a7a5a; } .dl.down { color: #b8281f; } .dl.flat { color: var(--ink-3); }
.two { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
.three { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
table { width: 100%; border-collapse: collapse; font-size: 8.6pt; }
thead { display: table-header-group; }
th { text-align: left; font-size: 6.8pt; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #fff; background: var(--wine); padding: 6px 7px; }
th.r, td.r { text-align: right; } th.c, td.c { text-align: center; }
td { padding: 5.5px 7px; border-bottom: 1px solid var(--line); vertical-align: top; color: var(--ink); }
tbody tr:nth-child(even) td { background: var(--soft); }
tr { page-break-inside: avoid; break-inside: avoid; }
tfoot td { font-weight: 800; background: #eff6ff !important; border-top: 2px solid var(--wine); border-bottom: 0; }
td small { display: block; color: var(--ink-3); font-size: 7.4pt; }
tr.red td { background: #fdeceb !important; }
tr.red td:first-child { box-shadow: inset 3px 0 0 #b8281f; }
.neg { color: #b8281f; } .pos { color: #0a7a5a; }
.chip { display: inline-block; padding: 1px 6px; border-radius: 4px; font-size: 7pt; font-weight: 700; }
.chip.ok { background: #e3f6ef; color: #0a6b52; } .chip.bad { background: #fde8e6; color: #b8281f; } .chip.mute { background: #f1f5f9; color: #475569; }
.empty { padding: 14px; text-align: center; color: var(--ink-3); border: 1px dashed var(--line); border-radius: 8px; font-size: 8.5pt; }
.notes { margin-top: 12px; padding: 8px 11px; border-left: 3px solid var(--gold); background: #fffbeb; font-size: 8pt; color: var(--ink-2); }
.notes p { margin: 2px 0; }
.sign { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; margin-top: 22px; page-break-inside: avoid; break-inside: avoid; }
.sign div { font-size: 8pt; color: var(--ink-2); }
.sign .ln { height: 34px; border-bottom: 1.2px solid var(--ink); margin-bottom: 5px; display: flex; align-items: flex-end; padding-bottom: 3px; font-weight: 700; color: var(--ink); font-size: 9pt; }
.sign small { display: block; color: var(--ink-3); font-size: 7.2pt; margin-top: 8px; }
.foot { margin-top: 18px; padding-top: 8px; border-top: 1px solid var(--line); display: flex; justify-content: space-between; font-size: 7.4pt; color: var(--ink-3); }
.bars { display: grid; gap: 5px; }
.bars div { display: grid; grid-template-columns: 96px 1fr 44px; gap: 8px; align-items: center; font-size: 8.4pt; }
.bars i { display: block; height: 8px; border-radius: 4px; background: linear-gradient(90deg, var(--wine), #60a5fa); }
.bars span:last-child { text-align: right; font-weight: 700; }
@page {
    size: A4; margin: 13mm 12mm 15mm;
    @bottom-left  { content: "{$foot}"; font: 7pt Inter, sans-serif; color: #94a3b8; }
    @bottom-right { content: "Page " counter(page) " of " counter(pages); font: 7pt Inter, sans-serif; color: #94a3b8; }
}
@media print {
    html, body { background: #fff; }
    body { padding: 0; }
    .bar, .tip { display: none !important; }
    .sheet { width: auto; min-height: 0; margin: 0; padding: 0; box-shadow: none; }
    .foot { display: none; }
    h2 { page-break-after: avoid; break-after: avoid; }
}
</style>
CSS;
}

function rdToolbar(string $backUrl, string $backLabel, string $title, string $sub, string $csvUrl = ''): void
{
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); ?>
<div class="bar">
    <a href="<?= $h($backUrl) ?>"><i class="fa fa-arrow-left"></i><?= $h($backLabel) ?></a>
    <div class="sp"><b><?= $h($title) ?></b> <span><?= $h($sub) ?></span></div>
    <?php if ($csvUrl !== ''): ?><a href="<?= $h($csvUrl) ?>"><i class="fa fa-file-excel"></i>Spreadsheet</a><?php endif; ?>
    <button type="button" class="go" onclick="window.print()"><i class="fa fa-file-pdf"></i>Download PDF</button>
</div>
<p class="tip">In the print window choose <b>Save as PDF</b> as the destination. For a clean page, open <b>More settings</b> and untick <b>Headers and footers</b>.</p>
<?php
}

function rdLetterhead(array $co, string $tagline = 'Vehicle sales & services'): void
{
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); ?>
    <header class="lh">
        <div class="lh-brand">
            <?php if ($co['logo'] !== ''): ?>
            <img class="lh-logo" src="<?= $h($co['logo']) ?>" alt="">
            <?php else: ?>
            <span class="lh-mark"><?= $h(mb_strtoupper(mb_substr($co['name'], 0, 1))) ?></span>
            <?php endif; ?>
            <div>
                <div class="lh-name"><?= $h($co['name']) ?></div>
                <div class="lh-tag"><?= $h($tagline) ?></div>
            </div>
        </div>
        <div class="lh-contact">
            <?php foreach ($co['addr'] as $a): ?><?= $h($a) ?><br><?php endforeach; ?>
            <?php if ($co['phone'] !== ''): ?>Tel: <b><?= $h($co['phone']) ?></b><br><?php endif; ?>
            <?php if ($co['email'] !== ''): ?><?= $h($co['email']) ?><br><?php endif; ?>
            <?php if ($co['pin'] !== ''): ?>KRA PIN: <b><?= $h($co['pin']) ?></b><?php endif; ?>
        </div>
    </header>
    <div class="lh-rule"></div>
<?php
}

function rdSignoff(string $preparedBy, array $roles = ['Checked by (Finance)', 'Approved by (General Manager)']): void
{
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); ?>
    <div class="sign">
        <div><div class="ln"><?= $h($preparedBy) ?></div>Prepared by<small>Date: ____________________</small></div>
        <?php foreach (array_slice($roles, 0, 2) as $r): ?>
        <div><div class="ln"></div><?= $h($r) ?><small>Date: ____________________</small></div>
        <?php endforeach; ?>
    </div>
<?php
}

} // function_exists('rdCompany')
