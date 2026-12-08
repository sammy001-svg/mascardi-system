<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/car_images.php';
// This page had no auth check at all — unlike every sibling page in the module —
// so uploading and deleting vehicle photos was reachable without logging in.
requireWrite('cars');

$id = (int)($_GET['id'] ?? 0);
if (!$id) redirect(BASE_URL . '/modules/cars/index.php');

$db = getDB();
$stmt = $db->prepare("SELECT * FROM cars WHERE id=?");
$stmt->execute([$id]);
$car = $stmt->fetch();
if (!$car) { setFlash('error', 'Car not found.'); redirect(BASE_URL . '/modules/cars/index.php'); }

$errors = [];

// Handle Upload — accepts one or many files in a single submission.
/* The page sends photographs one at a time and asks for JSON back, so that
   twenty pictures are twenty short requests rather than one long one. That
   is what keeps a batch inside max_execution_time; it also means a picture
   that fails costs itself and not the rest, and there is something truthful
   to show on screen while it happens. The ordinary form post below is
   untouched and still works where the JavaScript cannot run. */
/* A new arrangement, sent by the gallery after a picture is dropped.
   Answered in JSON: nothing is reloaded, the page already shows the order the
   person just made, and all this has to say is whether it was kept. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reorder') {
    header('Content-Type: application/json; charset=utf-8');
    $order = $_POST['order'] ?? [];
    if (is_string($order)) $order = array_filter(explode(',', $order));
    $r = carImagesReorder($db, $id, (array)$order);
    if ($r['ok']) {
        logActivity('update', 'media', $id,
            "Rearranged {$r['moved']} photo(s) for vehicle: {$car['make']} {$car['model']}");
    }
    echo json_encode($r);
    exit;
}

$ajax = ($_POST['ajax'] ?? '') === '1'
     || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

/* PHP discards the whole body of a request larger than post_max_size before a
   line of this file runs, so a picture that was too big arrives as a POST with
   nothing in it. Caught here, it is answered in the caller's own language
   instead of rendering the page back at a fetch() that wanted JSON. */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_FILES) && empty($_POST)
    && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $sent = (int)$_SERVER['CONTENT_LENGTH'];
    $cap  = iniBytes((string)ini_get('post_max_size'));
    $msg  = 'That upload was ' . number_format($sent / 1048576, 1) . ' MB and the server '
          . 'accepts ' . number_format($cap / 1048576, 1) . ' MB in one request, so none of '
          . 'it arrived.';
    if (str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(413);
        echo json_encode(['ok' => false, 'uploaded' => 0, 'error' => $msg]);
        exit;
    }
    setFlash('error', $msg);
    redirect(BASE_URL . '/modules/cars/media.php?id=' . (int)($_GET['id'] ?? 0));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['photos']['name'][0])) {
    $caption = trim($_POST['caption'] ?? '');

    // PHP hands multi-file inputs over as parallel arrays (name[], tmp_name[], …).
    // Flatten them back into one array per file so handleUpload() can be reused
    // unchanged, keeping its size/extension validation as the single gatekeeper.
    $files = [];
    foreach ($_FILES['photos']['name'] as $i => $name) {
        if (($_FILES['photos']['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $files[] = [
            'name'     => $name,
            'type'     => $_FILES['photos']['type'][$i]     ?? '',
            'tmp_name' => $_FILES['photos']['tmp_name'][$i] ?? '',
            'error'    => $_FILES['photos']['error'][$i]    ?? UPLOAD_ERR_NO_FILE,
            'size'     => $_FILES['photos']['size'][$i]     ?? 0,
        ];
    }

    // Read the existing count once; the first successful upload of a car that
    // has no photos yet becomes the primary image.
    $existing = $db->prepare("SELECT COUNT(*) FROM car_images WHERE car_id=?");
    $existing->execute([$id]);
    $photoCount = (int)$existing->fetchColumn();

    $ok = 0;
    $ins = $db->prepare("INSERT INTO car_images (car_id, file_path, caption, is_primary) VALUES (?,?,?,?)");

    // Per-file try/catch: one oversized or wrong-format file must not discard
    // the rest of the batch, which is easy to hit when selecting many at once.
    foreach ($files as $file) {
        try {
            $filename  = handleUpload($file, __DIR__ . '/../../uploads/cars');
            $isPrimary = ($photoCount === 0 && $ok === 0) ? 1 : 0;
            $ins->execute([$id, $filename, $caption, $isPrimary]);
            $ok++;
        } catch (Exception $e) {
            $errors[] = e($file['name']) . ': ' . $e->getMessage();
        }
    }

    if ($ok > 0) {
        // New pictures go on the end; this closes any gaps and makes sure the
        // car still has exactly one thumbnail.
        carImagesNormalise($db, $id);
        logActivity('upload', 'media', $id,
            "Uploaded {$ok} photo(s) for vehicle: {$car['make']} {$car['model']}");
    }

    if ($ajax) {
        // One picture, one answer. The page keeps its own count.
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok > 0, 'uploaded' => $ok,
                          'error' => $errors ? strip_tags($errors[0]) : '']);
        exit;
    }

    if ($ok > 0 && !$errors) {
        setFlash('success', $ok === 1 ? 'Photo uploaded successfully.' : "{$ok} photos uploaded successfully.");
        redirect("media.php?id=$id");
    }
    if ($ok > 0 && $errors) {
        // Partial success — keep the failures on screen rather than redirecting
        // away, so it is clear which files still need attention.
        setFlash('warning', "{$ok} photo(s) uploaded. " . count($errors) . " could not be uploaded — see below.");
    }
}

// Handle Delete
if (isset($_GET['delete'])) {
    $imgId = (int)$_GET['delete'];
    $stmt = $db->prepare("SELECT * FROM car_images WHERE id=? AND car_id=?");
    $stmt->execute([$imgId, $id]);
    $img = $stmt->fetch();
    if ($img) {
        $filePath = __DIR__ . '/../../uploads/cars/' . $img['file_path'];
        if (file_exists($filePath)) unlink($filePath);
        $db->prepare("DELETE FROM car_images WHERE id=?")->execute([$imgId]);
        // If the one deleted was the thumbnail, the next picture becomes it.
        carImagesNormalise($db, $id);
        logActivity('delete', 'media', $id, "Deleted photo: {$img['file_path']}");
        setFlash('success', 'Photo deleted.');
    }
    redirect("media.php?id=$id");
}

// Handle Set Primary
if (isset($_GET['primary'])) {
    /* The thumbnail is whichever photograph is first, so this moves it to the
       front rather than setting a flag that the order would then contradict. */
    carImagesMakeFirst($db, $id, (int)$_GET['primary']);
    setFlash('success', 'That photo is now first, and is the one shown everywhere else.');
    redirect("media.php?id=$id");
}

$images = carImages($db, $id);

$pageTitle = "Manage Photos - " . $car['make'] . ' ' . $car['model'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0">Manage Photos: <?= e($car['make'] . ' ' . $car['model']) ?></h5>
    <a href="view.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back to Vehicle</a>
</div>

<?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach($errors as $e) echo "<li>$e</li>"; ?></ul></div><?php endif; ?>

<div class="row g-4">
    <!-- Upload Form -->
    <div class="col-md-4">
        <div class="card h-100">
            <div class="card-header"><i class="fa fa-upload me-2"></i>Upload Photos</div>
            <div class="card-body">
                <?php
                /* The limit that actually bites is on the whole request, not on each
                   file. This read 20 MB each and up to 20 files -- 400 MB -- against a
                   post_max_size of 25M, and PHP answers an oversized request by
                   discarding the entire body, the security token with it, so the
                   upload came back as a session error. These come from the server. */
                $__maxFiles = (int)ini_get('max_file_uploads') ?: 20;
                $__postMax  = iniBytes((string)ini_get('post_max_size'));
                $__fileMax  = iniBytes((string)ini_get('upload_max_filesize'));
                if ($__postMax > 0 && ($__fileMax === 0 || $__fileMax > $__postMax)) {
                    $__fileMax = $__postMax;
                }
                // A little headroom for the caption and the token, so a selection that
                // only just fits is not refused after the wait.
                $__totalMax = $__postMax > 0 ? (int)($__postMax * 0.95) : 0;
                $__mb = static function (int $b): string {
                    return rtrim(rtrim(number_format($b / 1048576, 1), '0'), '.') . ' MB';
                };
                ?>
                <form method="POST" enctype="multipart/form-data" id="photoUploadForm">
                    <?= csrfField() ?>
                    <div class="mb-3">
                        <label class="form-label">Select Images</label>
                        <input type="file" name="photos[]" id="photoInput" class="form-control"
                               accept="image/jpeg,image/png,image/webp" multiple required>
                        <div class="form-text text-muted">
                            Select several at once — hold <strong>Ctrl</strong> (or <strong>Cmd</strong>) while clicking,
                            or drag a selection.<br>
                            <span id="photoLimitModern" style="display:none">
                            <i class="fa fa-wand-magic-sparkles me-1 text-primary"></i><strong>Any size.</strong>
                            Every picture is reduced to fit before it is sent, and they go one at a
                            time &mdash; so there is no limit on the size of a photograph or on how
                            many you choose. Quality is kept: a picture small enough already is sent
                            exactly as it is.</span>
                            <span id="photoLimitPlain">Up to <strong><?= $__mb($__totalMax) ?></strong> in one upload
                            (<?= $__mb($__fileMax) ?> per file), at most <?= $__maxFiles ?> files.</span>
                            JPG, PNG or WEBP.
                        </div>
                        <div id="photoPickSummary" class="small mt-2" style="display:none"></div>
                        <div id="photoProgress" class="mt-3" style="display:none">
                            <div class="progress" style="height:6px">
                                <div id="photoBar" class="progress-bar" role="progressbar" style="width:0%"></div>
                            </div>
                            <div id="photoProgressText" class="small text-muted mt-2"></div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Caption (optional)</label>
                        <input type="text" name="caption" class="form-control" placeholder="e.g. Front View, Interior">
                        <div class="form-text text-muted">Applied to every image in this upload.</div>
                    </div>
                    <button type="submit" class="btn btn-primary w-100" id="photoUploadBtn">
                        <i class="fa fa-cloud-upload me-1"></i><span id="photoUploadLabel">Upload Now</span>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Gallery -->
    <div class="col-md-8">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="fa fa-images me-2"></i>Photo Gallery</span>
                <span class="badge bg-secondary"><?= count($images) ?> Photos</span>
            </div>
            <div class="card-body">
                <?php if (!$images): ?>
                <div class="text-center py-5 text-muted">
                    <i class="fa fa-image fa-3x mb-3 opacity-25"></i>
                    <p>No photos uploaded yet for this vehicle.</p>
                </div>
                <?php else: ?>
                <div class="small text-muted mb-3" id="galHint">
                    <i class="fa fa-up-down-left-right me-1"></i>
                    Drag a photograph by its handle to rearrange them. The first one is the
                    thumbnail shown on the website, in search results and on WhatsApp.
                    <span id="galSaved" class="ms-2 text-success" style="display:none">
                        <i class="fa fa-check me-1"></i>Order saved
                    </span>
                </div>
                <div class="row row-cols-1 row-cols-sm-2 row-cols-md-3 g-3" id="photoGrid">
                    <?php /* The order here is the order everywhere: the website gallery,
                             the shared page, the lead panel, and the thumbnail. */ ?>
                    <?php foreach ($images as $pos => $img): ?>
                    <div class="col gal-col" data-img-id="<?= (int)$img['id'] ?>">
                        <div class="card h-100 border-0 shadow-sm overflow-hidden gallery-card">
                            <img src="<?= thumbUrl('cars', $img['file_path']) ?>" class="card-img-top"
                                 style="height:150px; object-fit:cover;" loading="lazy" decoding="async"
                                 draggable="false" alt="">
                            <span class="gal-pos" aria-hidden="true"><?= (int)$pos + 1 ?></span>
                            <?php if ($pos === 0): ?>
                            <div class="position-absolute top-0 start-0 m-2">
                                <span class="badge bg-primary">Primary</span>
                            </div>
                            <?php endif; ?>
                            <button type="button" class="gal-grip" title="Drag to rearrange"
                                    aria-label="Drag to rearrange this photo">
                                <i class="fa fa-grip-vertical"></i>
                            </button>
                            <div class="card-body p-2">
                                <p class="small text-truncate mb-2"><?= e($img['caption'] ?: 'No caption') ?></p>
                                <div class="d-flex justify-content-between">
                                    <?php if ($pos !== 0): ?>
                                    <a href="?id=<?= $id ?>&primary=<?= $img['id'] ?>" class="btn btn-xs btn-outline-primary" title="Move to the front"><i class="fa fa-star"></i></a>
                                    <?php endif; ?>
                                    <a href="?id=<?= $id ?>&delete=<?= $img['id'] ?>" class="btn btn-xs btn-outline-danger confirm-delete" title="Delete"><i class="fa fa-trash"></i></a>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<style>
.gallery-card { position: relative; transition: transform .25s, box-shadow .25s; }
.gallery-card:hover { transform: translateY(-5px); }

/* The handle. A whole-card drag would fight the scroll on a tablet and would
   make the delete button hard to hit, so there is one place to take hold of. */
.gal-grip {
    position: absolute; top: 8px; right: 8px; z-index: 3;
    width: 34px; height: 34px; border-radius: 8px;
    border: 1px solid rgba(255,255,255,.35);
    background: rgba(17,24,39,.55); color: #fff;
    display: flex; align-items: center; justify-content: center;
    cursor: grab; opacity: 0; transition: opacity .2s, background .2s;
    -webkit-backdrop-filter: blur(5px); backdrop-filter: blur(5px);
    /* Without this the browser starts scrolling the page instead of dragging. */
    touch-action: none;
}
.gallery-card:hover .gal-grip, .gal-grip:focus-visible { opacity: 1; }
.gal-grip:hover { background: rgba(17,24,39,.85); }
.gal-col.dragging .gal-grip { cursor: grabbing; opacity: 1; }

/* Which position each one is in. The number is the whole point of the feature,
   so it is on the picture rather than left to be counted. */
.gal-pos {
    /* On the picture, not at the bottom of the card. Anchored to the card it
       landed in the footer, directly on top of the "move to front" star — a
       number covering a button nobody could then press. The thumbnail is a
       fixed 150px tall, so sitting 118px down puts it in the bottom-left
       corner of the image itself. */
    position: absolute; left: 8px; top: 118px; z-index: 3;
    min-width: 24px; height: 24px; padding: 0 7px; border-radius: 12px;
    background: rgba(17,24,39,.72); color: #fff;
    font-size: 12px; font-weight: 600; line-height: 24px; text-align: center;
}

.gal-col { transition: transform .18s ease; }
.gal-col.dragging { opacity: .45; }
.gal-col.dragging .gallery-card { transform: scale(.97); box-shadow: 0 12px 28px rgba(0,0,0,.25); }
#photoGrid.is-dragging .gallery-card:hover { transform: none; }

@media (max-width: 767px) {
    /* No hover on a phone, so the handle is always visible. */
    .gal-grip { opacity: 1; }
}
@media (prefers-reduced-motion: reduce) {
    .gal-col, .gallery-card { transition: none; }
}
</style>

<script>
(function () {
    var input   = document.getElementById('photoInput');
    var form    = document.getElementById('photoUploadForm');
    var summary = document.getElementById('photoPickSummary');
    var btn     = document.getElementById('photoUploadBtn');
    var label   = document.getElementById('photoUploadLabel');
    if (!input || !form) return;

    /* Can this browser reduce a picture and post it on its own? If not,
       everything below is skipped and the form posts the ordinary way. */
    var CAN_STREAM = !!(window.fetch && window.FormData && window.Promise
                        && window.createImageBitmap
                        && document.createElement('canvas').getContext);
    var MAX_EDGE = 2560;          // what the server reduces to anyway

    /* The number of bytes a request may actually carry, which is the thing
       that was breaking uploads. A photograph is reduced until it fits this,
       whatever size it started at, so the person choosing it never has to
       think about megabytes -- which is the whole point of the change.
       Headroom for the multipart boundaries, the caption and the token: the
       envelope is not free, and a picture that only just fits the limit makes
       a request that does not. */
    var BUDGET = <?= (int)$__fileMax ?>;
    var TARGET = BUDGET > 0 ? Math.max(262144, BUDGET - 65536) : 4194304;

    if (CAN_STREAM) {
        var modern = document.getElementById('photoLimitModern');
        var plain  = document.getElementById('photoLimitPlain');
        if (modern) modern.style.display = '';
        if (plain)  plain.style.display  = 'none';
    }

    var MAX_FILES = <?= (int)$__maxFiles ?>;
    var MAX_BYTES = <?= (int)$__fileMax ?>;
    // The one that was missing, and the one that was breaking the upload.
    var MAX_TOTAL = <?= (int)$__totalMax ?>;

    input.addEventListener('change', function () {
        var files = Array.prototype.slice.call(input.files || []);
        if (!files.length) { summary.style.display = 'none'; label.textContent = 'Upload Now'; return; }

        var total = files.reduce(function (s, f) { return s + f.size; }, 0);
        var big   = files.filter(function (f) { return f.size > MAX_BYTES; });
        var mb    = function (b) { return (b / 1048576).toFixed(1) + ' MB'; };

        // Warn before the round-trip — the server rejects these anyway, but
        // finding out after a long upload is a poor experience.
        var notes = [];
        if (!CAN_STREAM && files.length > MAX_FILES) {
            notes.push('<div class="text-danger"><i class="fa fa-triangle-exclamation me-1"></i>'
                     + files.length + ' selected, but the server accepts at most ' + MAX_FILES
                     + ' per upload. Please upload in smaller batches.</div>');
        }
        if (big.length && !CAN_STREAM) {
            notes.push('<div class="text-danger"><i class="fa fa-triangle-exclamation me-1"></i>'
                     + big.length + ' file(s) are over ' + mb(MAX_BYTES) + ' and will be skipped: '
                     + big.map(function (f) { return f.name; }).join(', ') + '</div>');
        } else if (big.length) {
            // Not a problem any more, but worth saying, because the file sizes
            // on screen will not match what is stored.
            notes.push('<div class="text-muted"><i class="fa fa-wand-magic-sparkles me-1"></i>'
                     + big.length + ' large picture(s) will be reduced before sending.</div>');
        }
        // Over the request limit the server never sees the upload at all: it
        // discards the body and the browser is told nothing, so this has to be
        // caught here or not at all.
        // Only the ordinary form post shares one envelope. Sent one at a
        // time, neither the total nor the file count means anything.
        var tooMuch = !CAN_STREAM && MAX_TOTAL > 0 && total > MAX_TOTAL;
        if (tooMuch) {
            notes.push('<div class="text-danger"><i class="fa fa-triangle-exclamation me-1"></i>'
                     + 'That is ' + mb(total) + ' in one upload and the server takes '
                     + mb(MAX_TOTAL) + '. Send them in two or three batches and all of them '
                     + 'will go through.</div>');
        }

        summary.innerHTML = '<span class="text-muted"><i class="fa fa-images me-1"></i>'
                          + files.length + ' file(s) selected · ' + mb(total) + ' total</span>'
                          + notes.join('');
        summary.style.display = '';
        label.textContent = files.length > 1 ? 'Upload ' + files.length + ' Photos' : 'Upload Now';
        // Nothing is gained by letting it be sent.
        if (btn) btn.disabled = tooMuch || files.length > MAX_FILES;
    });

    // Large batches take a while; make it obvious the upload is running so the
    // button is not clicked twice.
    form.addEventListener('submit', function () {
        btn.disabled = true;
        label.innerHTML = 'Uploading…';
    });

    /* ── Sending ────────────────────────────────────────────────────────────
       One picture per request. Twenty photographs used to be one request of
       about two minutes, which is over most max_execution_time settings and
       lost every picture when it expired; this is twenty requests of a few
       seconds, and a failure costs one picture. */
    /* One encode at a given long edge and quality. */
    function encodeAt(bmp, edge, quality) {
        var longest = Math.max(bmp.width, bmp.height);
        var scale   = Math.min(1, edge / longest);
        var w = Math.max(1, Math.round(bmp.width  * scale));
        var h = Math.max(1, Math.round(bmp.height * scale));
        var c = document.createElement('canvas');
        c.width = w; c.height = h;
        var ctx = c.getContext('2d');
        // Without these the browser uses a cheap nearest-neighbour scale and a
        // reduced photograph looks visibly worse than the original.
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(bmp, 0, 0, w, h);
        return new Promise(function (res) {
            c.toBlob(function (blob) { res(blob); }, 'image/jpeg', quality);
        });
    }

    /* Reduce a picture until the request will carry it.
     *
     * This used to give up after one attempt: it reduced only when the picture
     * was wider than 2560px, and if the result was not smaller than the
     * original it sent the original instead. So a heavy photograph that
     * happened to be 2500px wide went up untouched, the request went over
     * post_max_size, PHP threw the whole body away before any of this
     * application's code ran, and the page reported a failure it could not
     * explain. That is why pictures "under the limit" were still refused: the
     * limit that matters is on the request, not on the file, and nothing was
     * measuring it.
     *
     * Now the size it arrives at is the only thing that decides. The first
     * step is full size at quality 0.9, which for an ordinary photograph is
     * both indistinguishable from the original and comfortably inside any
     * sane limit; the rest of the ladder exists for the pictures that are not
     * ordinary, and is walked only as far as it has to be.
     */
    var LADDER = [
        [MAX_EDGE, 0.90], [MAX_EDGE, 0.82], [MAX_EDGE, 0.74],
        [1920, 0.80], [1920, 0.70],
        [1600, 0.70], [1280, 0.68], [1024, 0.62]
    ];

    function shrink(file) {
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return Promise.resolve(file);

        return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bmp) {
            var longest = Math.max(bmp.width, bmp.height);

            // Small in both senses already: send exactly what was chosen.
            // Re-encoding it would cost a little quality and gain nothing.
            if (longest <= MAX_EDGE && file.size <= TARGET) { bmp.close(); return file; }

            var best = null;
            function tryStep(i) {
                if (i >= LADDER.length) return Promise.resolve(best);
                return encodeAt(bmp, LADDER[i][0], LADDER[i][1]).then(function (blob) {
                    if (!blob) return tryStep(i + 1);
                    if (!best || blob.size < best.size) best = blob;
                    // Good enough the moment it fits; no point going further
                    // down the ladder and losing quality for nothing.
                    if (blob.size <= TARGET) return blob;
                    return tryStep(i + 1);
                });
            }

            return tryStep(0).then(function (blob) {
                bmp.close();
                // Nothing usable came back, or what came back is bigger than
                // what we started with and the original already fits.
                if (!blob) return file;
                if (blob.size >= file.size && file.size <= TARGET) return file;
                return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg',
                                { type: 'image/jpeg' });
            });
        }).catch(function () { return file; });   // unreadable: let the server try
    }

    function sendOne(file, caption) {
        return shrink(file).then(function (f) {
            var fd = new FormData();
            fd.append('photos[]', f, f.name);
            fd.append('caption', caption);
            fd.append('ajax', '1');
            var tok = document.querySelector('input[name="csrf_token"]');
            if (tok) fd.append('csrf_token', tok.value);
            return fetch(window.location.href, {
                       method: 'POST', body: fd, credentials: 'same-origin',
                       headers: { 'Accept': 'application/json' }
                   })
                /* Read it as text and parse it here. PHP prints its own
                   warning before our code runs when a request is too big, so
                   the reply can be a warning followed by a page; .json() threw
                   on that and the only thing left to say was "Server error".
                   The reason was in the reply the whole time. */
                .then(function (r) {
                    return r.text().then(function (txt) {
                        try { return JSON.parse(txt); } catch (e) {}
                        var m = /Content-Length of (\d+) bytes exceeds the limit of (\d+)/.exec(txt);
                        if (m) {
                            return { ok: false, error: 'too big for the server to accept ('
                                   + (m[1] / 1048576).toFixed(1) + ' MB against a '
                                   + (m[2] / 1048576).toFixed(1) + ' MB limit)' };
                        }
                        return { ok: false, error: 'the server answered ' + r.status
                                 + ' and not in the expected format' };
                    });
                });
        });
    }

    form.addEventListener('submit', function (e) {
        if (!CAN_STREAM) return;                       // ordinary post
        var files = Array.prototype.slice.call(input.files || []);
        if (!files.length) return;
        e.preventDefault();

        var capEl   = form.querySelector('[name="caption"]');
        var caption = capEl ? capEl.value : '';
        var box     = document.getElementById('photoProgress');
        var bar     = document.getElementById('photoBar');
        var text    = document.getElementById('photoProgressText');
        box.style.display = '';
        if (btn) btn.disabled = true;
        summary.style.display = 'none';

        var done = 0, failed = [];
        function step(i) {
            if (i >= files.length) {
                text.innerHTML = failed.length
                    ? done + ' uploaded, ' + failed.length + ' could not be: ' + failed.join(', ')
                    : 'All ' + done + ' uploaded. Reloading…';
                // Reload either way, so what did arrive is on screen.
                setTimeout(function () { window.location.href = window.location.pathname
                    + window.location.search; }, failed.length ? 2500 : 500);
                return;
            }
            text.textContent = 'Uploading ' + (i + 1) + ' of ' + files.length
                             + ' — ' + files[i].name;
            sendOne(files[i], caption).then(function (res) {
                if (res && res.ok) { done++; return; }
                var why = res && res.error ? ' (' + res.error + ')' : '';
                failed.push(files[i].name + why);
            }).catch(function (err) {
                failed.push(files[i].name
                    + (err && err.message ? ' (' + err.message + ')' : ''));
            }).then(function () {
                bar.style.width = Math.round(((i + 1) / files.length) * 100) + '%';
                step(i + 1);
            });
        }
        step(0);
    });

}());
</script>

<script>
/* Rearranging the photographs.
 *
 * Pointer Events rather than the HTML5 drag-and-drop API, for one reason: the
 * HTML5 one does not exist on a touch screen, and the people who do this work
 * are as often on a tablet in the yard as at a desk. Pointer Events are the
 * same events for a mouse, a finger and a stylus, so there is one code path
 * and it is the one that gets tested.
 *
 * The order is saved when the picture is let go, not on every move. Nothing
 * reloads: the page already shows the arrangement that was just made, so a
 * reload would only make it flicker and lose the scroll position.
 */
(function () {
    var grid = document.getElementById('photoGrid');
    if (!grid || !window.PointerEvent) return;

    var cols = function () { return [].slice.call(grid.querySelectorAll('.gal-col')); };
    if (cols().length < 2) {
        var hint = document.getElementById('galHint');
        if (hint) hint.style.display = 'none';     // nothing to rearrange
        return;
    }

    var dragging = null, startX = 0, startY = 0, moved = false, pointerId = null;

    function renumber() {
        cols().forEach(function (c, i) {
            var badge = c.querySelector('.gal-pos');
            if (badge) badge.textContent = String(i + 1);
            var old = c.querySelector('.badge.bg-primary');
            var star = c.querySelector('a[href*="primary="]');
            if (i === 0) {
                if (!old) {
                    var wrap = document.createElement('div');
                    wrap.className = 'position-absolute top-0 start-0 m-2';
                    wrap.innerHTML = '<span class="badge bg-primary">Primary</span>';
                    c.querySelector('.gallery-card').appendChild(wrap);
                }
                if (star) star.style.display = 'none';
            } else {
                if (old && old.parentNode) old.parentNode.remove();
                if (star) star.style.display = '';
            }
        });
    }

    var saveTimer = null;
    function save() {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(function () {
            var order = cols().map(function (c) { return c.getAttribute('data-img-id'); });
            var body = new FormData();
            body.append('action', 'reorder');
            body.append('order', order.join(','));
            var tok = document.querySelector('input[name="csrf_token"]');
            if (tok) body.append('csrf_token', tok.value);
            fetch(window.location.href, {
                method: 'POST', body: body, credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            })
            .then(function (r) { return r.text(); })
            .then(function (txt) {
                var d = null;
                try { d = JSON.parse(txt); } catch (e) {}
                var note = document.getElementById('galSaved');
                if (d && d.ok) {
                    if (note) {
                        note.style.display = '';
                        clearTimeout(note._t);
                        note._t = setTimeout(function () { note.style.display = 'none'; }, 2200);
                    }
                } else {
                    alert('The new order could not be saved.\n\n'
                        + ((d && d.error) ? d.error : 'The server did not answer as expected.')
                        + '\n\nReload the page to see the order that is actually stored.');
                }
            })
            .catch(function () {
                alert('The new order could not be saved — the server could not be reached.');
            });
        }, 250);          // one save per flurry of drops, not one per drop
    }

    /* Where the dragged picture should sit, given where the pointer is.
     *
     * The nearest other card, and then which side of it — decided purely from
     * the geometry on screen at this moment. Two earlier attempts decided it
     * from the cards' positions in the list instead, and both drifted: the
     * list is rewritten on every move, so the answer depended on the moves
     * before it, and dragging the last picture to the front reliably stopped
     * one place short. There is no history in this one.
     *
     * Nearest rather than "the one underneath" because the cards wrap onto
     * several rows and the pointer is often in the gap between them. */
    function nearest(x, y) {
        var best = null, bestD = Infinity;
        cols().forEach(function (c) {
            if (c === dragging) return;
            var r = c.getBoundingClientRect();
            var dx = x - (r.left + r.width / 2);
            var dy = y - (r.top + r.height / 2);
            var d = dx * dx + dy * dy;
            if (d < bestD) { bestD = d; best = { el: c, r: r }; }
        });
        return best;
    }

    grid.addEventListener('pointerdown', function (ev) {
        var grip = ev.target.closest('.gal-grip');
        if (!grip || ev.button > 0) return;
        dragging  = grip.closest('.gal-col');
        if (!dragging) return;
        pointerId = ev.pointerId;
        startX = ev.clientX; startY = ev.clientY; moved = false;
        grip.setPointerCapture(pointerId);
        dragging.classList.add('dragging');
        grid.classList.add('is-dragging');
        ev.preventDefault();
    });

    grid.addEventListener('pointermove', function (ev) {
        if (!dragging || ev.pointerId !== pointerId) return;
        if (!moved && Math.abs(ev.clientX - startX) < 6 && Math.abs(ev.clientY - startY) < 6) return;
        moved = true;

        var near = nearest(ev.clientX, ev.clientY);
        if (!near) return;
        // Before it if the pointer is on its leading half, after it otherwise.
        var ref = (ev.clientX < near.r.left + near.r.width / 2) ? near.el : near.el.nextSibling;
        if (ref === dragging) return;                 // already in that gap
        grid.insertBefore(dragging, ref);
        renumber();
    });

    function finish(ev) {
        if (!dragging || (ev && ev.pointerId !== pointerId)) return;
        dragging.classList.remove('dragging');
        grid.classList.remove('is-dragging');
        var did = moved;
        dragging = null; pointerId = null; moved = false;
        if (did) save();
    }
    grid.addEventListener('pointerup', finish);
    grid.addEventListener('pointercancel', finish);

    /* And a keyboard way, because a drag is not reachable without a pointer.
       The handle takes focus; the arrow keys move the picture. */
    grid.addEventListener('keydown', function (ev) {
        var grip = ev.target.closest('.gal-grip');
        if (!grip) return;
        if (ev.key !== 'ArrowLeft' && ev.key !== 'ArrowRight') return;
        var col = grip.closest('.gal-col');
        var list = cols();
        var i = list.indexOf(col);
        var j = ev.key === 'ArrowLeft' ? i - 1 : i + 1;
        if (j < 0 || j >= list.length) return;
        ev.preventDefault();
        if (j < i) col.parentNode.insertBefore(col, list[j]);
        else       col.parentNode.insertBefore(col, list[j].nextSibling);
        renumber();
        grip.focus();
        save();
    });
}());
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
