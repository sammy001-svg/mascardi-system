<?php
/**
 * The chrome every legal page on the public site wears.
 *
 * There are two of these pages — the privacy policy and the data-deletion
 * instructions — and both are addresses Meta holds against the WhatsApp app.
 * A reviewer opens one from the other, so they have to look like the same
 * company wrote them; left as two page-local stylesheets they would drift
 * apart on the first edit to either.
 *
 * Set before including:
 *   $legalTitle   string  the heading
 *   $legalLead    string  the sentence under it (HTML allowed)
 *   $legalAside   array   optional [heading, [[icon, line], ...]] summary box
 *   $legalUpdated string  optional "last reviewed" date, shown in the hero
 *
 * The page's own <h2>/<p>/<ol> then use .dd-h2, .dd-p and .dd-ol below.
 */

$legalTitle   = $legalTitle   ?? 'Legal';
$legalLead    = $legalLead    ?? '';
$legalAside   = $legalAside   ?? null;
$legalUpdated = $legalUpdated ?? '';
?>
<section style="background:linear-gradient(135deg,#0f172a 0%,#1e293b 60%,#334155 100%);padding:64px 0 52px;position:relative;overflow:hidden">
    <div style="position:absolute;inset:0;background-image:linear-gradient(rgba(255,255,255,.022) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.022) 1px,transparent 1px);background-size:50px 50px;pointer-events:none"></div>
    <div style="position:absolute;top:-80px;right:-60px;width:320px;height:320px;border-radius:50%;background:radial-gradient(rgba(37,99,235,.16),transparent 70%);pointer-events:none"></div>

    <div class="container-xl" style="position:relative">
        <nav style="font-size:13px;color:rgba(255,255,255,.38);margin-bottom:18px">
            <a href="<?= BASE_URL ?>/showroom/" style="color:rgba(255,255,255,.38);text-decoration:none">Home</a>
            <span style="margin:0 8px">›</span>
            <?= e($legalTitle) ?>
        </nav>

        <div class="row g-4 align-items-center">
            <div class="<?= $legalAside ? 'col-lg-7' : 'col-lg-9' ?>">
                <h1 style="font-size:clamp(28px,4.6vw,46px);font-weight:900;color:#fff;letter-spacing:-1.5px;line-height:1.1;margin:0 0 16px">
                    <?= e($legalTitle) ?>
                </h1>
                <p style="font-size:16px;color:rgba(255,255,255,.58);line-height:1.75;margin:0;max-width:620px">
                    <?= $legalLead ?>
                </p>
                <?php if ($legalUpdated !== ''): ?>
                <div style="font-size:12px;color:rgba(255,255,255,.34);letter-spacing:.08em;text-transform:uppercase;margin-top:22px">
                    Last reviewed <?= e($legalUpdated) ?>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($legalAside): ?>
            <div class="col-lg-5">
                <div style="background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:22px">
                    <div style="font-size:10.5px;font-weight:700;letter-spacing:.18em;text-transform:uppercase;color:rgba(255,255,255,.35);margin-bottom:14px">
                        <?= e($legalAside[0]) ?>
                    </div>
                    <?php foreach ($legalAside[1] as $i => [$ico, $line]): ?>
                    <div style="display:flex;gap:12px;align-items:flex-start;<?= $i ? 'margin-top:13px' : '' ?>">
                        <i class="fa <?= e($ico) ?>" style="color:#60a5fa;font-size:13px;margin-top:4px;flex-shrink:0;width:14px"></i>
                        <span style="font-size:13.5px;color:rgba(255,255,255,.72);line-height:1.6"><?= $line ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<style>
/* Shared by every legal page. Kept here rather than in each page so the
   privacy policy and the deletion instructions cannot drift apart. */
.dd-h2 { font-size: 20px; font-weight: 800; color: #0f172a; letter-spacing: -.3px; margin: 0 0 12px; }
.dd-p  { font-size: 14.5px; color: #475569; line-height: 1.8; margin: 0 0 18px; }
.dd-p strong { color: #0f172a; }
.dd-p a, .dd-li a { color: #2563eb; font-weight: 600; }

.dd-item { display: flex; gap: 14px; padding: 14px 0; border-bottom: 1px solid #f1f5f9; }
.dd-item:last-of-type { border-bottom: 0; }
.dd-ico {
    width: 38px; height: 38px; border-radius: 10px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center; font-size: 15px;
}
.dd-item-h { font-size: 14.5px; font-weight: 700; color: #0f172a; margin-bottom: 4px; }
.dd-item-p { font-size: 13.5px; color: #64748b; line-height: 1.7; margin: 0; }

.dd-ol, .dd-ul { margin: 0; padding-left: 20px; }
.dd-ol li, .dd-ul li { font-size: 14.5px; color: #475569; line-height: 1.8; margin-bottom: 12px; }
.dd-ol li strong, .dd-ul li strong { color: #0f172a; }
.dd-ol a, .dd-ul a { color: #2563eb; font-weight: 600; }
.dd-ol code, .dd-ul code, .dd-p code {
    background: #f1f5f9; color: #0f172a; border-radius: 4px;
    padding: 1px 6px; font-size: 13px; font-weight: 700;
}

.dd-note {
    display: flex; gap: 13px; background: #fffbeb; border: 1px solid #fde68a;
    border-radius: 12px; padding: 16px 18px; font-size: 13.5px; color: #78350f; line-height: 1.75;
}
.dd-note i { color: #d97706; font-size: 15px; margin-top: 4px; flex-shrink: 0; }
.dd-note strong { display: block; color: #78350f; margin-bottom: 4px; }
.dd-note a { color: #78350f; font-weight: 700; }

.dd-card {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 18px;
    padding: 28px; box-shadow: 0 10px 40px rgba(15,23,42,.06); position: sticky; top: 92px;
}
@media (max-width: 991px) { .dd-card { position: static; } }

.dd-field { margin-bottom: 18px; }
.dd-field > label {
    display: block; font-size: 12.5px; font-weight: 700; color: #334155;
    margin-bottom: 7px; letter-spacing: .01em;
}
.dd-opt { font-weight: 500; color: #94a3b8; text-transform: lowercase; letter-spacing: 0; }
.dd-field input[type="text"], .dd-field input[type="tel"],
.dd-field input[type="email"], .dd-field textarea {
    width: 100%; border: 1px solid #cbd5e1; border-radius: 10px; padding: 11px 14px;
    font-size: 14.5px; color: #0f172a; font-family: inherit; background: #fff;
    transition: border-color .15s, box-shadow .15s;
}
.dd-field input:focus, .dd-field textarea:focus {
    outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,.12);
}
.dd-field textarea { resize: vertical; }
.dd-hint { font-size: 12px; color: #94a3b8; line-height: 1.6; margin-top: 6px; }

.dd-radio {
    display: flex; align-items: flex-start; gap: 10px; cursor: pointer;
    border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 9px;
    font-size: 14px; color: #334155; line-height: 1.5; transition: border-color .15s, background .15s;
}
.dd-radio:last-child { margin-bottom: 0; }
.dd-radio.on, .dd-radio:hover { border-color: #2563eb; background: #f8fafc; }
.dd-radio input { margin-top: 3px; accent-color: #2563eb; flex-shrink: 0; }

.dd-btn {
    width: 100%; background: #0f172a; color: #fff; border: 0; border-radius: 10px;
    padding: 14px 20px; font-size: 14px; font-weight: 700; font-family: inherit;
    cursor: pointer; transition: background .15s;
}
.dd-btn:hover { background: #1e293b; color: #fff; }

/* The quiet row of links from one legal page to its siblings. Each page drops
   itself from the row, so it never offers the page you are already reading. */
.dd-sibs { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 34px; }
.dd-sib {
    display: inline-flex; align-items: center; gap: 8px; text-decoration: none;
    border: 1px solid #e2e8f0; border-radius: 10px; padding: 10px 16px;
    font-size: 13.5px; font-weight: 600; color: #334155; background: #fff;
    transition: border-color .15s, color .15s;
}
.dd-sib:hover { border-color: #2563eb; color: #2563eb; }
.dd-sib i { color: #94a3b8; font-size: 13px; }
.dd-sib:hover i { color: #2563eb; }
</style>
