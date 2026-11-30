<?php
/**
 * The pop-up banner on the website.
 *
 * A pop-up is an interruption, and the difference between one that works and
 * one that makes people leave is almost entirely in the details this page
 * controls: where it appears, how long it waits, how big it is, and whether
 * it takes no for an answer. So all of that is here rather than in the code,
 * and marketing can run a promotion without a deployment.
 *
 * Up to five images, each with its own link. Five is the limit because a
 * carousel nobody waits through is a carousel with one slide, and the first
 * is the only one most people will see.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/banner.php';
requireLogin();
requireRole('admin');

$db        = getDB();
$pageTitle = 'Pop-up Banner';
$errors    = [];

bannerEnsure($db);

/* ── Actions ──────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        // Filtered against what is on offer rather than stored as sent, so a
        // hand-edited form cannot put a page key on file that nothing reads.
        $sent  = array_filter((array)($_POST['pages'] ?? []), 'is_string');
        $pages = array_values(array_intersect(array_keys(bannerPages()), $sent));
        $shape = (string)($_POST['shape'] ?? '');
        if (!isset(bannerShapes()[$shape])) $shape = 'landscape';
        $delay = max(0, min(30, (int)($_POST['delay'] ?? 2)));

        $put = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
                             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $put->execute(['banner_enabled', isset($_POST['enabled']) ? '1' : '0']);
        $put->execute(['banner_pages',   implode(',', $pages)]);
        $put->execute(['banner_shape',   $shape]);
        $put->execute(['banner_delay',   (string)$delay]);
        bannerBumpVersion($db);
        setFlash('success', 'Banner settings saved.');
        redirect(BASE_URL . '/modules/settings/banner.php');
    }

    if ($action === 'add_slide') {
        $count = (int)$db->query("SELECT COUNT(*) FROM site_banner_slides")->fetchColumn();
        if ($count >= BANNER_MAX_SLIDES) {
            $errors[] = 'The banner already holds ' . BANNER_MAX_SLIDES . ' images. Remove one first.';
        } else {
            $file = $_FILES['image'] ?? null;
            if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
                // A file larger than the server accepts arrives as no file at
                // all, so the size is named rather than leaving them guessing.
                $errors[] = ($file && $file['error'] === UPLOAD_ERR_INI_SIZE)
                    ? 'That image is larger than the server accepts (' . ini_get('upload_max_filesize') . 'B).'
                    : 'Choose an image to add.';
            } else {
                $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $mime    = (string)mime_content_type($file['tmp_name']);
                if (!isset($allowed[$mime])) {
                    $errors[] = 'The image must be a JPG, PNG or WebP.';
                } elseif ($file['size'] > 4 * 1024 * 1024) {
                    $errors[] = 'The image must be under 4 MB.';
                } else {
                    $dir = BASE_PATH . '/' . BANNER_DIR;
                    if (!is_dir($dir)) @mkdir($dir, 0775, true);
                    // A random name, so one banner image can never overwrite
                    // another and a replaced image is not served from cache.
                    $name = 'bn-' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
                    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
                        $errors[] = 'Could not save the image. Check the folder permissions on ' . BANNER_DIR . '.';
                    } else {
                        $link = trim((string)($_POST['link_url'] ?? ''));
                        // A bare domain typed without a scheme is the usual
                        // slip, and a link without one is read as a path.
                        if ($link !== '' && !preg_match('~^(https?:)?//|^/~i', $link)) {
                            $link = 'https://' . $link;
                        }
                        $next = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM site_banner_slides")->fetchColumn();
                        $db->prepare("INSERT INTO site_banner_slides (image_path, link_url, alt_text, sort_order)
                                      VALUES (?,?,?,?)")
                           ->execute([$name, $link ?: null,
                                      trim((string)($_POST['alt_text'] ?? '')) ?: null, $next]);
                        bannerBumpVersion($db);
                        setFlash('success', 'Image added to the banner.');
                        redirect(BASE_URL . '/modules/settings/banner.php');
                    }
                }
            }
        }
    }

    if ($action === 'update_slide') {
        $sid  = (int)($_POST['slide_id'] ?? 0);
        $link = trim((string)($_POST['link_url'] ?? ''));
        if ($link !== '' && !preg_match('~^(https?:)?//|^/~i', $link)) $link = 'https://' . $link;
        $db->prepare("UPDATE site_banner_slides SET link_url = ?, alt_text = ? WHERE id = ?")
           ->execute([$link ?: null, trim((string)($_POST['alt_text'] ?? '')) ?: null, $sid]);
        bannerBumpVersion($db);
        setFlash('success', 'Image updated.');
        redirect(BASE_URL . '/modules/settings/banner.php');
    }

    if ($action === 'move_slide') {
        $sid = (int)($_POST['slide_id'] ?? 0);
        $dir = ($_POST['dir'] ?? '') === 'up' ? 'up' : 'down';
        $rows = $db->query("SELECT id, sort_order FROM site_banner_slides ORDER BY sort_order, id")
                   ->fetchAll(PDO::FETCH_ASSOC);
        $pos = null;
        foreach ($rows as $i => $r) { if ((int)$r['id'] === $sid) { $pos = $i; break; } }
        $swap = $dir === 'up' ? $pos - 1 : $pos + 1;
        if ($pos !== null && isset($rows[$swap])) {
            // Rewritten by position rather than by swapping two numbers, so a
            // list that has drifted out of order sorts itself out.
            $order = $rows;
            [$order[$pos], $order[$swap]] = [$order[$swap], $order[$pos]];
            $up = $db->prepare("UPDATE site_banner_slides SET sort_order = ? WHERE id = ?");
            foreach ($order as $i => $r) { $up->execute([$i + 1, (int)$r['id']]); }
            bannerBumpVersion($db);
        }
        redirect(BASE_URL . '/modules/settings/banner.php');
    }

    if ($action === 'delete_slide') {
        $sid = (int)($_POST['slide_id'] ?? 0);
        $row = $db->prepare("SELECT image_path FROM site_banner_slides WHERE id = ?");
        $row->execute([$sid]);
        if ($file = $row->fetchColumn()) {
            @unlink(BASE_PATH . '/' . BANNER_DIR . '/' . basename((string)$file));
        }
        $db->prepare("DELETE FROM site_banner_slides WHERE id = ?")->execute([$sid]);
        bannerBumpVersion($db);
        setFlash('success', 'Image removed from the banner.');
        redirect(BASE_URL . '/modules/settings/banner.php');
    }
}

/* ── What is on file ──────────────────────────────────────────────────────── */
$slides   = $db->query("SELECT * FROM site_banner_slides ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$enabled  = getSetting('banner_enabled', '0') === '1';
$onPages  = array_filter(explode(',', (string)getSetting('banner_pages', 'home')));
$shape    = (string)getSetting('banner_shape', 'landscape');
$delay    = (int)getSetting('banner_delay', '2');
if (!isset(bannerShapes()[$shape])) $shape = 'landscape';

include __DIR__ . '/../../includes/header.php';
?>

<div class="container-fluid px-0">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
        <div>
            <h4 class="mb-1"><i class="fa fa-rectangle-ad me-2 text-primary"></i>Pop-up Banner</h4>
            <div class="text-muted small">
                Shown over the website once per visitor, on the pages you choose.
            </div>
        </div>
        <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/modules/settings/index.php?tab=seo">
            <i class="fa fa-arrow-left me-1"></i>Back to Settings
        </a>
    </div>

    <?php if ($errors): ?>
    <div class="alert alert-danger py-2">
        <?php foreach ($errors as $e): ?><div><i class="fa fa-circle-exclamation me-1"></i><?= e($e) ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!$slides && $enabled): ?>
    <div class="alert alert-warning py-2 small">
        <i class="fa fa-triangle-exclamation me-1"></i>
        The banner is switched on but holds no images, so nothing is shown. Add one below.
    </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- ── Where, when and what shape ──────────────────────────────── -->
        <div class="col-lg-5">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save">
                <div class="card mb-4">
                    <div class="card-header"><i class="fa fa-toggle-on me-2"></i>Where it appears</div>
                    <div class="card-body">
                        <div class="form-check form-switch mb-3">
                            <input type="checkbox" name="enabled" id="bnEnabled" class="form-check-input"
                                   value="1" <?= $enabled ? 'checked' : '' ?>>
                            <label class="form-check-label fw-semibold" for="bnEnabled">
                                Show the banner on the website
                            </label>
                        </div>

                        <label class="form-label fw-semibold mb-2">Pages</label>
                        <div class="row g-2 mb-3">
                            <?php foreach (bannerPages() as $key => $label): ?>
                            <div class="col-sm-6">
                                <div class="form-check">
                                    <input type="checkbox" name="pages[]" value="<?= e($key) ?>"
                                           id="bnPage<?= e($key) ?>" class="form-check-input"
                                           <?= in_array($key, $onPages, true) ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="bnPage<?= e($key) ?>"><?= e($label) ?></label>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <label class="form-label fw-semibold">Wait before showing</label>
                        <div class="input-group mb-1" style="max-width:200px">
                            <input type="number" name="delay" class="form-control" min="0" max="30"
                                   value="<?= (int)$delay ?>">
                            <span class="input-group-text">seconds</span>
                        </div>
                        <div class="form-text mb-0">
                            A banner that lands the instant a page opens is read as an error and
                            closed without being looked at. Two or three seconds is usual.
                        </div>
                    </div>
                </div>

                <div class="card mb-4">
                    <div class="card-header"><i class="fa fa-crop-simple me-2"></i>Shape</div>
                    <div class="card-body">
                        <div class="row g-2">
                            <?php foreach (bannerShapes() as $key => [$name, $ratio, $hint]): ?>
                            <div class="col-6">
                                <label class="bn-shape <?= $shape === $key ? 'on' : '' ?>">
                                    <input type="radio" name="shape" value="<?= e($key) ?>"
                                           <?= $shape === $key ? 'checked' : '' ?> hidden>
                                    <span class="bn-shape-box" style="aspect-ratio:<?= e($ratio) ?>"></span>
                                    <span class="bn-shape-nm"><?= e($name) ?></span>
                                    <span class="bn-shape-rt"><?= e(str_replace(' ', '', $ratio)) ?></span>
                                </label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="form-text mt-2">
                            Every image is shown in this shape and cropped to fill it, so a set
                            that is all the same shape to begin with will not lose anything.
                        </div>
                    </div>
                </div>

                <button class="btn btn-primary w-100"><i class="fa fa-floppy-disk me-1"></i>Save settings</button>
            </form>
        </div>

        <!-- ── The images ──────────────────────────────────────────────── -->
        <div class="col-lg-7">
            <div class="card mb-4">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span><i class="fa fa-images me-2"></i>Images</span>
                    <span class="badge bg-secondary"><?= count($slides) ?> of <?= BANNER_MAX_SLIDES ?></span>
                </div>
                <div class="card-body">
                    <?php if (!$slides): ?>
                    <div class="text-muted small mb-3">
                        No images yet. The banner does not appear until it has at least one.
                    </div>
                    <?php endif; ?>

                    <?php foreach ($slides as $i => $s): ?>
                    <div class="bn-row">
                        <img class="bn-thumb" src="<?= BASE_URL ?>/<?= e(BANNER_DIR) ?>/<?= e($s['image_path']) ?>"
                             alt="" width="110" height="70">
                        <form method="POST" class="bn-row-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update_slide">
                            <input type="hidden" name="slide_id" value="<?= (int)$s['id'] ?>">
                            <div class="mb-2">
                                <label class="form-label small mb-1">Opens this address when clicked</label>
                                <input type="text" name="link_url" class="form-control form-control-sm"
                                       value="<?= e((string)($s['link_url'] ?? '')) ?>"
                                       placeholder="https://… — leave empty and the image is not a link">
                            </div>
                            <div class="mb-2">
                                <label class="form-label small mb-1">
                                    Describes the image <span class="text-muted">(for screen readers)</span>
                                </label>
                                <input type="text" name="alt_text" class="form-control form-control-sm"
                                       value="<?= e((string)($s['alt_text'] ?? '')) ?>"
                                       placeholder="e.g. December service offer">
                            </div>
                            <button class="btn btn-sm btn-outline-primary">Save</button>
                        </form>
                        <div class="bn-row-side">
                            <form method="POST" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="move_slide">
                                <input type="hidden" name="slide_id" value="<?= (int)$s['id'] ?>">
                                <input type="hidden" name="dir" value="up">
                                <button class="btn btn-sm btn-outline-secondary" title="Move up" <?= $i === 0 ? 'disabled' : '' ?>>
                                    <i class="fa fa-arrow-up"></i>
                                </button>
                            </form>
                            <form method="POST" class="d-inline">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="move_slide">
                                <input type="hidden" name="slide_id" value="<?= (int)$s['id'] ?>">
                                <input type="hidden" name="dir" value="down">
                                <button class="btn btn-sm btn-outline-secondary" title="Move down" <?= $i === count($slides) - 1 ? 'disabled' : '' ?>>
                                    <i class="fa fa-arrow-down"></i>
                                </button>
                            </form>
                            <form method="POST" class="d-inline"
                                  data-confirm="Remove this image from the banner?">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_slide">
                                <input type="hidden" name="slide_id" value="<?= (int)$s['id'] ?>">
                                <button class="btn btn-sm btn-outline-danger" title="Remove">
                                    <i class="fa fa-trash"></i>
                                </button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach; ?>

                    <?php if (count($slides) < BANNER_MAX_SLIDES): ?>
                    <form method="POST" enctype="multipart/form-data" class="bn-add">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_slide">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label small mb-1 fw-semibold">Add an image</label>
                                <input type="file" name="image" class="form-control form-control-sm"
                                       accept="image/jpeg,image/png,image/webp" required>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label small mb-1">Link <span class="text-muted">(optional)</span></label>
                                <input type="text" name="link_url" class="form-control form-control-sm"
                                       placeholder="https://…">
                            </div>
                            <div class="col-md-2">
                                <button class="btn btn-sm btn-success w-100"><i class="fa fa-plus me-1"></i>Add</button>
                            </div>
                        </div>
                        <div class="form-text">JPG, PNG or WebP, up to 4 MB.</div>
                    </form>
                    <?php else: ?>
                    <div class="alert alert-secondary py-2 small mb-0">
                        <i class="fa fa-circle-info me-1"></i>
                        The banner holds its full <?= BANNER_MAX_SLIDES ?> images. Remove one to add another.
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($slides): ?>
            <div class="card">
                <div class="card-header"><i class="fa fa-eye me-2"></i>How it will look</div>
                <div class="card-body text-center">
                    <div class="bn-preview" style="aspect-ratio:<?= e(bannerShapes()[$shape][1]) ?>">
                        <img src="<?= BASE_URL ?>/<?= e(BANNER_DIR) ?>/<?= e($slides[0]['image_path']) ?>" alt="">
                        <span class="bn-preview-x"><i class="fa fa-xmark"></i></span>
                        <?php if (count($slides) > 1): ?>
                        <span class="bn-preview-dots">
                            <?php for ($i = 0; $i < count($slides); $i++): ?><i class="<?= $i === 0 ? 'on' : '' ?>"></i><?php endfor; ?>
                        </span>
                        <?php endif; ?>
                    </div>
                    <div class="form-text mt-2">
                        The first image, in the shape chosen. On the website it is about 520px
                        across on a desktop and the width of the screen less a margin on a phone.
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<style>
/* The system's own tokens throughout, so this page follows the theme the rest
   of it is wearing. It was written in flat greys first, and in the dark theme
   -- which is the default here -- the shape cards came out as light panels cut
   into a dark page. */
.bn-shape {
    display: block; border: 1px solid var(--border); border-radius: 10px; padding: 10px;
    cursor: pointer; text-align: center; transition: border-color .15s, background .15s;
}
.bn-shape:hover { border-color: var(--text-3); }
.bn-shape.on { border-color: var(--brand); background: var(--brand-soft); }
.bn-shape-box {
    display: block; width: 100%; max-width: 92px; margin: 0 auto 8px;
    background: var(--text-3); border-radius: 4px; opacity: .5;
}
.bn-shape.on .bn-shape-box { background: var(--brand); opacity: 1; }
.bn-shape-nm { display: block; font-size: 12.5px; font-weight: 600; color: var(--text); }
.bn-shape-rt { display: block; font-size: 11px; color: var(--text-3); }

.bn-row {
    display: grid; grid-template-columns: 110px 1fr auto; gap: 14px;
    align-items: start; padding: 14px 0; border-bottom: 1px solid var(--border);
}
.bn-row:first-child { padding-top: 0; }
.bn-thumb {
    width: 110px; height: 70px; object-fit: cover;
    border-radius: 6px; border: 1px solid var(--border);
}
.bn-row-side { display: flex; flex-direction: column; gap: 5px; }
.bn-add { margin-top: 16px; padding-top: 16px; border-top: 1px dashed var(--border); }

/* The preview keeps its own near-black, because it is standing in for the
   pop-up itself rather than for a panel of this page. */
.bn-preview {
    position: relative; width: 100%; max-width: 360px; margin: 0 auto;
    border-radius: 10px; overflow: hidden; background: #0e0e0e; box-shadow: var(--sh-md);
}
.bn-preview img { width: 100%; height: 100%; object-fit: cover; display: block; }
.bn-preview-x {
    position: absolute; top: 8px; right: 8px; width: 26px; height: 26px; border-radius: 50%;
    background: rgba(10,10,10,.55); border: 1px solid rgba(255,255,255,.28); color: #fff;
    display: flex; align-items: center; justify-content: center; font-size: 12px;
}
.bn-preview-dots { position: absolute; left: 0; right: 0; bottom: 9px; display: flex; justify-content: center; gap: 5px; }
.bn-preview-dots i { width: 14px; height: 2px; background: rgba(255,255,255,.45); }
.bn-preview-dots i.on { background: #fff; }

@media (max-width: 575px) {
    .bn-row { grid-template-columns: 1fr; }
    .bn-row-side { flex-direction: row; }
}
</style>

<script>
/* The shape cards are radio buttons wearing a picture. */
document.querySelectorAll('.bn-shape input').forEach(function (r) {
    r.addEventListener('change', function () {
        document.querySelectorAll('.bn-shape').forEach(function (l) { l.classList.remove('on'); });
        r.closest('.bn-shape').classList.add('on');
    });
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
