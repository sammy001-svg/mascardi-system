<?php
/**
 * The photograph panel shared by the assessment add and edit forms.
 *
 * Two ways in, one way out. An inspector can choose files from the device, or
 * open the device's own camera and take the picture here without leaving the
 * form — a phone in the workshop is the camera, and making somebody shoot,
 * find the file and upload it is three steps where one will do.
 *
 * A captured frame is written into the *same* <input type="file"> as a chosen
 * one, using a DataTransfer. That matters: the photograph then travels to the
 * server by the ordinary multipart route and through handleUpload(), which
 * verifies the bytes really are an image. A base64 field posted to a bespoke
 * handler would have been a second, laxer door into the uploads folder, and
 * there is no reason to build one.
 *
 * Expects in scope:
 *   $existing  array  rows from assessmentImages(), or [] when creating
 */
if (!isset($existing) || !is_array($existing)) $existing = [];
?>
<div class="card mb-4" id="asPhotoCard">
    <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <span><i class="fa fa-camera me-2"></i>Photographs</span>
        <span class="text-muted small fw-normal">
            Evidence of the vehicle's condition as found — attach files or take them here
        </span>
    </div>
    <div class="card-body">

        <?php if ($existing): ?>
        <?php /* Already attached. Shown first so an inspector adding to an
                 assessment can see what is on it without opening the record. */ ?>
        <div class="mb-3">
            <div class="small text-muted mb-2">
                Already attached (<?= count($existing) ?>)
            </div>
            <div class="as-photo-grid">
                <?php foreach ($existing as $ex): ?>
                <figure class="as-photo">
                    <img src="<?= e(thumbUrl('assessments', $ex['file_path'])) ?>"
                         alt="<?= e($ex['caption'] ?: 'Assessment photograph') ?>"
                         width="160" height="120" loading="lazy">
                    <?php if ($ex['source'] === 'camera'): ?>
                    <span class="as-photo-src" title="Taken with the device camera"><i class="fa fa-camera"></i></span>
                    <?php endif; ?>
                    <?php if ($ex['caption']): ?>
                    <figcaption><?= e($ex['caption']) ?></figcaption>
                    <?php endif; ?>
                    <?php /* Removal is a deliberate act on a record of condition,
                             so it is a checkbox that takes effect on save rather
                             than a button that acts the moment it is clicked. */ ?>
                    <label class="as-photo-del">
                        <input type="checkbox" name="photo_remove[]" value="<?= (int)$ex['id'] ?>">
                        <span>Remove</span>
                    </label>
                </figure>
                <?php endforeach; ?>
            </div>
        </div>
        <hr>
        <?php endif; ?>

        <div class="d-flex gap-2 flex-wrap mb-3">
            <label class="btn btn-outline-primary mb-0">
                <i class="fa fa-folder-open me-1"></i>Choose photographs
                <input type="file" name="photos[]" id="asPhotoInput"
                       accept="image/jpeg,image/png,image/webp" multiple hidden>
            </label>
            <button type="button" class="btn btn-primary" id="asCamOpen">
                <i class="fa fa-camera me-1"></i>Take a picture
            </button>
            <span class="align-self-center text-muted small" id="asPhotoCount"></span>
        </div>

        <?php /* The camera. Hidden until asked for: getUserMedia lights the
                 device's camera indicator, and doing that on page load for a
                 form nobody may photograph is rude and alarming. */ ?>
        <div id="asCamPane" class="as-cam" hidden>
            <div class="as-cam-stage">
                <video id="asCamVideo" playsinline muted></video>
                <canvas id="asCamCanvas" hidden></canvas>
            </div>
            <div class="as-cam-bar">
                <button type="button" class="btn btn-sm btn-light" id="asCamFlip" hidden>
                    <i class="fa fa-camera-rotate me-1"></i>Flip
                </button>
                <button type="button" class="btn btn-sm btn-primary" id="asCamShoot">
                    <i class="fa fa-circle-dot me-1"></i>Capture
                </button>
                <button type="button" class="btn btn-sm btn-outline-light" id="asCamClose">
                    <i class="fa fa-xmark me-1"></i>Close camera
                </button>
            </div>
            <div class="as-cam-msg small" id="asCamMsg" role="status" aria-live="polite"></div>
        </div>

        <?php /* What is about to be sent, with a caption box each. Captions are
                 what make a photograph usable six months later. */ ?>
        <div class="as-photo-grid mt-3" id="asPhotoPending"></div>

        <div class="form-text mt-2">
            JPEG, PNG or WebP. Large photographs are resized on upload, so there is
            no need to shrink them first.
        </div>
    </div>
</div>

<style>
/* The photograph panel. Scoped to its own prefix so it cannot reach the rest
   of the assessment form, and built from the system tokens so it follows
   whichever theme is on. */
.as-photo-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
    gap: 12px;
}
.as-photo {
    position: relative;
    margin: 0;
    border: 1px solid var(--border);
    border-radius: var(--r);
    overflow: hidden;
    background: var(--surface-alt);
    /* A column, so the Remove row sits on the bottom edge of every tile. A
       caption that wraps to two lines otherwise pushes its own Remove box out
       of line with its neighbours', and a row of controls that does not line
       up reads as a layout fault. */
    display: flex;
    flex-direction: column;
}
.as-photo figcaption { flex: 1 1 auto; }
.as-photo .as-photo-del { margin-top: auto; }
.as-photo > img {
    display: block;
    width: 100%;
    height: 120px;
    object-fit: cover;
    background: var(--surface-alt);
}
.as-photo figcaption {
    padding: 6px 8px;
    font-size: 11.5px;
    color: var(--text-2);
    border-top: 1px solid var(--border);
    word-break: break-word;
}
.as-photo-src {
    position: absolute; top: 6px; left: 6px;
    width: 22px; height: 22px;
    display: grid; place-items: center;
    border-radius: 50%;
    background: rgba(15,23,42,.72);
    color: #fff;
    font-size: 10px;
}
.as-photo-del {
    display: flex; align-items: center; gap: 5px;
    margin: 0;
    padding: 5px 8px;
    font-size: 11.5px;
    color: var(--text-2);
    border-top: 1px solid var(--border);
    cursor: pointer;
}
.as-photo-del input { margin: 0; }
/* A photograph marked for removal should look marked, not merely ticked. */
.as-photo-del input:checked ~ span { color: #b91c1c; font-weight: 600; }
.as-photo:has(.as-photo-del input:checked) > img { opacity: .35; filter: grayscale(1); }

/* A pending caption box sits in the tile it belongs to. */
.as-photo-cap {
    width: 100%;
    border: 0;
    border-top: 1px solid var(--border);
    padding: 6px 8px;
    font-size: 11.5px;
    background: var(--surface);
    color: var(--text);
}
.as-photo-cap:focus { outline: 2px solid var(--brand-ring); outline-offset: -2px; }
.as-photo-drop {
    position: absolute; top: 6px; right: 6px;
    width: 22px; height: 22px;
    display: grid; place-items: center;
    border: 0; border-radius: 50%;
    background: rgba(15,23,42,.72);
    color: #fff; font-size: 10px; cursor: pointer;
}
.as-photo-drop:hover { background: #b91c1c; }

/* The camera */
.as-cam {
    border: 1px solid var(--border);
    border-radius: var(--r-lg);
    overflow: hidden;
    background: #0b1020;
}
.as-cam-stage { position: relative; background: #0b1020; }
.as-cam-stage video {
    display: block;
    width: 100%;
    max-height: 56vh;
    object-fit: contain;
    background: #0b1020;
}
.as-cam-bar {
    display: flex; align-items: center; justify-content: center; gap: 8px;
    padding: 10px;
    background: #111a2e;
    flex-wrap: wrap;
}
.as-cam-msg { padding: 0 12px 10px; color: #cbd5e1; text-align: center; }
.as-cam-msg:empty { display: none; }
</style>

<script>
(function () {
    'use strict';

    var input   = document.getElementById('asPhotoInput');
    var pending = document.getElementById('asPhotoPending');
    var countEl = document.getElementById('asPhotoCount');
    var pane    = document.getElementById('asCamPane');
    var video   = document.getElementById('asCamVideo');
    var canvas  = document.getElementById('asCamCanvas');
    var msg     = document.getElementById('asCamMsg');
    var openBtn = document.getElementById('asCamOpen');
    if (!input || !pending) return;

    /* The browser will not let a file input be assembled field by field, but it
       will accept a DataTransfer's file list wholesale. Everything the form is
       about to send lives in this array, and the input is rebuilt from it after
       every change — which is how a captured frame and a chosen file end up in
       one list, and how removing one of them actually removes it. */
    var queue = [];
    var canAssemble = (function () {
        try { return !!new DataTransfer(); } catch (e) { return false; }
    })();

    function syncInput() {
        if (!canAssemble) return;          // see addFiles(): we never got here
        var dt = new DataTransfer();
        queue.forEach(function (f) { dt.items.add(f.file); });
        input.files = dt.files;
    }

    function captionName(i) { return 'photo_caption[' + i + ']'; }
    function sourceName(i)  { return 'photo_source[' + i + ']'; }

    function render() {
        pending.innerHTML = '';
        queue.forEach(function (entry, i) {
            var fig = document.createElement('figure');
            fig.className = 'as-photo';

            var img = document.createElement('img');
            img.alt = 'Photograph about to be attached';
            img.width = 160; img.height = 120;
            img.src = entry.url;
            fig.appendChild(img);

            if (entry.source === 'camera') {
                var tag = document.createElement('span');
                tag.className = 'as-photo-src';
                tag.title = 'Taken with the device camera';
                tag.innerHTML = '<i class="fa fa-camera"></i>';
                fig.appendChild(tag);
            }

            var cap = document.createElement('input');
            cap.type = 'text';
            cap.className = 'as-photo-cap';
            cap.name = captionName(i);
            cap.placeholder = 'Caption — e.g. front bumper, nearside';
            cap.maxLength = 255;
            cap.value = entry.caption || '';
            cap.addEventListener('input', function () { entry.caption = cap.value; });
            fig.appendChild(cap);

            var src = document.createElement('input');
            src.type = 'hidden';
            src.name = sourceName(i);
            src.value = entry.source;
            fig.appendChild(src);

            var drop = document.createElement('button');
            drop.type = 'button';
            drop.className = 'as-photo-drop';
            drop.title = 'Do not attach this one';
            drop.innerHTML = '<i class="fa fa-xmark"></i>';
            drop.addEventListener('click', function () {
                URL.revokeObjectURL(entry.url);
                queue.splice(i, 1);
                syncInput();
                render();
            });
            fig.appendChild(drop);

            pending.appendChild(fig);
        });

        countEl.textContent = queue.length
            ? queue.length + (queue.length === 1 ? ' photograph ready' : ' photographs ready')
            : '';
    }

    function addFiles(files, source) {
        if (!canAssemble) {
            /* Old browser: the input keeps whatever was chosen and we simply do
               not offer previews or captions for it. The upload still works —
               worse, but not broken, and never silently dropping a photograph. */
            countEl.textContent = files.length + ' selected';
            return;
        }
        Array.prototype.forEach.call(files, function (file) {
            if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return;
            queue.push({ file: file, url: URL.createObjectURL(file), caption: '', source: source });
        });
        syncInput();
        render();
    }

    input.addEventListener('change', function () {
        // A plain selection replaces nothing: it adds, so picking a second
        // batch does not discard the first.
        var picked = input.files;
        if (!canAssemble) { addFiles(picked, 'upload'); return; }
        var fresh = Array.prototype.filter.call(picked, function (f) {
            return !queue.some(function (q) {
                return q.file.name === f.name && q.file.size === f.size && q.file.lastModified === f.lastModified;
            });
        });
        addFiles(fresh, 'upload');
    });

    /* ── the camera ──────────────────────────────────────────────────────── */
    var stream = null;
    var facing = 'environment';   // the rear camera is the one pointed at a car

    function say(t) { if (msg) msg.textContent = t || ''; }

    function stop() {
        if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
        if (video) video.srcObject = null;
    }

    function start() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            say('This browser cannot open a camera. Choose a photograph instead.');
            return;
        }
        stop();
        say('Opening the camera…');
        navigator.mediaDevices.getUserMedia({
            video: { facingMode: facing, width: { ideal: 1920 }, height: { ideal: 1440 } },
            audio: false
        }).then(function (s) {
            stream = s;
            video.srcObject = s;
            return video.play();
        }).then(function () {
            say('');
            // Only worth offering a flip where there is more than one camera.
            if (navigator.mediaDevices.enumerateDevices) {
                navigator.mediaDevices.enumerateDevices().then(function (ds) {
                    var cams = ds.filter(function (d) { return d.kind === 'videoinput'; });
                    var flip = document.getElementById('asCamFlip');
                    if (flip && cams.length > 1) flip.hidden = false;
                }).catch(function () {});
            }
        }).catch(function (err) {
            // Said plainly, because the usual cause is a refused permission
            // prompt and the usual fix is the padlock in the address bar.
            var why = (err && err.name === 'NotAllowedError')
                ? 'Camera access was blocked. Allow it for this site, then try again.'
                : (err && err.name === 'NotFoundError')
                    ? 'No camera was found on this device.'
                    : 'The camera could not be started' + (err && err.name ? ' (' + err.name + ').' : '.');
            say(why);
        });
    }

    if (openBtn) {
        openBtn.addEventListener('click', function () {
            if (pane.hidden) { pane.hidden = false; start(); }
            else { pane.hidden = true; stop(); say(''); }
        });
    }

    var closeBtn = document.getElementById('asCamClose');
    if (closeBtn) closeBtn.addEventListener('click', function () {
        pane.hidden = true; stop(); say('');
    });

    var flipBtn = document.getElementById('asCamFlip');
    if (flipBtn) flipBtn.addEventListener('click', function () {
        facing = (facing === 'environment') ? 'user' : 'environment';
        start();
    });

    var shootBtn = document.getElementById('asCamShoot');
    if (shootBtn) shootBtn.addEventListener('click', function () {
        if (!stream || !video.videoWidth) { say('The camera is not ready yet.'); return; }

        canvas.width  = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);

        if (!canvas.toBlob) { say('This browser cannot save the captured frame.'); return; }
        canvas.toBlob(function (blob) {
            if (!blob) { say('The frame could not be saved. Try again.'); return; }
            // Named so it is obvious in the uploads folder where it came from.
            var stamp = new Date().toISOString().replace(/[-:T]/g, '').slice(0, 14);
            var file = new File([blob], 'capture-' + stamp + '.jpg', { type: 'image/jpeg' });
            addFiles([file], 'camera');
            say('Captured. Take another, or close the camera.');
        }, 'image/jpeg', 0.92);
    });

    // A camera left running after the form is submitted or the page is left
    // keeps the device's indicator lit, which looks like spying.
    window.addEventListener('pagehide', stop);
    var form = input.closest('form');
    if (form) form.addEventListener('submit', stop);
})();
</script>
