<?php
/**
 * The pop-up banner, as a visitor meets it.
 *
 * Included from the footer, which every public page loads, so a banner set to
 * appear on a page appears there without that page knowing anything about it.
 *
 * Three things govern whether anything is written at all: the banner is on, it
 * has at least one image, and this is one of the pages chosen for it. When any
 * of those is false the function returns before it has opened a tag, so the
 * markup is not merely hidden — it is not there, and neither are the requests
 * for its images.
 *
 * What is deliberate about the behaviour:
 *
 *   · It waits. A dialog that lands with the page is read as a fault and
 *     closed unseen; the delay is set in the manager.
 *   · It takes no for an answer, and remembers the answer against the version
 *     of the banner that was shown — so closing December's promotion does not
 *     hide January's.
 *   · The images are not fetched until it is known the banner will be shown.
 *     A visitor who closed it once pays nothing for it on every later page.
 *   · Escape closes it, the close button takes focus when it opens and gives
 *     it back when it shuts, and the page behind it does not scroll. A pop-up
 *     that cannot be escaped from with the keyboard is a trap.
 */

if (!function_exists('renderSiteBanner')):
function renderSiteBanner(?string $pageKey = null): void
{
    require_once __DIR__ . '/../includes/banner.php';

    if (getSetting('banner_enabled', '0') !== '1') return;

    $here = bannerPageKey($pageKey);
    if ($here === '') return;

    $on = array_filter(array_map('trim', explode(',', (string)getSetting('banner_pages', 'home'))));
    if (!in_array($here, $on, true)) return;

    $slides = bannerSlides(getDB());
    if (!$slides) return;

    $shape   = (string)getSetting('banner_shape', 'landscape');
    $ratio   = bannerRatio($shape);
    $delay   = max(0, min(30, (int)getSetting('banner_delay', '2')));
    $version = (string)getSetting('banner_version', '0');
    $dir     = rtrim(BASE_URL, '/') . '/' . BANNER_DIR . '/';
    $many    = count($slides) > 1;
?>
<!-- ── Pop-up banner ──────────────────────────────────────────────────────── -->
<div class="bnr" id="siteBanner" hidden
     data-delay="<?= (int)$delay ?>" data-version="<?= e($version) ?>"
     role="dialog" aria-modal="true" aria-label="Announcement">
    <div class="bnr-veil" data-bnr-close></div>

    <div class="bnr-card" role="document" tabindex="-1">
        <button type="button" class="bnr-x" data-bnr-close aria-label="Close">
            <svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true">
                <path d="M5 5l14 14M19 5L5 19" fill="none" stroke="currentColor"
                      stroke-width="2.2" stroke-linecap="round"/>
            </svg>
        </button>

        <div class="bnr-stage" style="aspect-ratio:<?= e($ratio) ?>">
            <div class="bnr-track" id="bnrTrack">
                <?php foreach ($slides as $i => $s):
                    $link = trim((string)($s['link_url'] ?? ''));
                    $alt  = trim((string)($s['alt_text'] ?? ''));
                    // A link off our own site opens beside the page rather than
                    // taking it over; one of ours continues in place.
                    $away = $link !== '' && preg_match('~^(https?:)?//~i', $link)
                            && !str_contains($link, (string)($_SERVER['HTTP_HOST'] ?? '|'));
                    $img  = '<img class="bnr-img" data-src="' . e($dir . rawurlencode((string)$s['image_path'])) . '"'
                          . ' alt="' . e($alt) . '" decoding="async">';
                ?>
                <div class="bnr-slide" data-i="<?= (int)$i ?>"
                     <?= $i ? 'aria-hidden="true"' : '' ?>>
                    <?php if ($link !== ''): ?>
                    <a class="bnr-a" href="<?= e($link) ?>"
                       <?= $away ? 'target="_blank" rel="noopener noreferrer"' : '' ?>
                       data-bnr-go><?= $img ?></a>
                    <?php else: ?>
                    <?= $img ?>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <?php if ($many): ?>
            <button type="button" class="bnr-arw bnr-arw-l" data-bnr-step="-1" aria-label="Previous">
                <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">
                    <path d="M15 5l-7 7 7 7" fill="none" stroke="currentColor"
                          stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </button>
            <button type="button" class="bnr-arw bnr-arw-r" data-bnr-step="1" aria-label="Next">
                <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">
                    <path d="M9 5l7 7-7 7" fill="none" stroke="currentColor"
                          stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </button>
            <div class="bnr-dots" id="bnrDots">
                <?php foreach ($slides as $i => $_): ?>
                <button type="button" class="bnr-dot<?= $i ? '' : ' on' ?>" data-bnr-to="<?= (int)$i ?>"
                        aria-label="Image <?= (int)$i + 1 ?>"></button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<style>
.bnr {
    position: fixed; inset: 0; z-index: 2000;
    display: flex; align-items: center; justify-content: center;
    padding: 20px;
}
.bnr[hidden] { display: none; }
.bnr-veil {
    position: absolute; inset: 0; background: rgba(8,8,8,.62);
    -webkit-backdrop-filter: blur(3px); backdrop-filter: blur(3px);
    opacity: 0; transition: opacity .3s var(--ease, ease);
}
.bnr-card {
    position: relative;
    /* Medium: wide enough to carry a photograph, narrow enough that it is
       plainly a message over the page rather than a new page. */
    width: min(92vw, 520px);
    max-height: 88vh;
    border-radius: 4px; overflow: hidden; background: #0e0e0e;
    box-shadow: 0 30px 80px rgba(0,0,0,.5);
    opacity: 0; transform: translateY(14px) scale(.98);
    transition: opacity .34s var(--ease, ease), transform .34s var(--ease, ease);
}
.bnr.in .bnr-veil { opacity: 1; }
.bnr.in .bnr-card { opacity: 1; transform: none; }

.bnr-stage {
    position: relative; width: 100%;
    /* The shape is what was chosen, until the shape would be taller than the
       screen -- then the screen wins and the picture is let out of its ratio
       rather than running off the bottom. */
    max-height: 78vh;
    overflow: hidden; background: #0e0e0e;
}
.bnr-track { display: flex; height: 100%; transition: transform .45s var(--ease, ease); }
.bnr-slide { flex: 0 0 100%; height: 100%; }
.bnr-a     { display: block; height: 100%; }
.bnr-img   { width: 100%; height: 100%; object-fit: cover; display: block; }

.bnr-x {
    position: absolute; top: 10px; right: 10px; z-index: 3;
    width: 32px; height: 32px; border-radius: 50%;
    border: 1px solid rgba(255,255,255,.28); background: rgba(10,10,10,.55);
    color: #fff; display: flex; align-items: center; justify-content: center;
    cursor: pointer; -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
    transition: background .2s, transform .2s;
}
.bnr-x:hover { background: rgba(10,10,10,.85); transform: rotate(90deg); }
.bnr-card:focus { outline: none; }
.bnr-x:focus-visible, .bnr-arw:focus-visible, .bnr-dot:focus-visible {
    outline: 2px solid #fff; outline-offset: 2px;
}

.bnr-arw {
    position: absolute; top: 50%; transform: translateY(-50%); z-index: 2;
    width: 34px; height: 34px; border-radius: 50%;
    border: 1px solid rgba(255,255,255,.22); background: rgba(10,10,10,.42);
    color: #fff; display: flex; align-items: center; justify-content: center;
    cursor: pointer; opacity: 0; transition: opacity .25s, background .2s;
}
.bnr-arw-l { left: 10px; }
.bnr-arw-r { right: 10px; }
.bnr-card:hover .bnr-arw, .bnr-arw:focus-visible { opacity: 1; }
.bnr-arw:hover { background: rgba(10,10,10,.8); }

.bnr-dots {
    position: absolute; left: 0; right: 0; bottom: 12px; z-index: 2;
    display: flex; justify-content: center; gap: 6px;
}
.bnr-dot {
    width: 20px; height: 3px; border: none; padding: 0; cursor: pointer;
    background: rgba(255,255,255,.4); transition: background .2s, width .2s;
}
.bnr-dot.on { background: #fff; width: 28px; }

@media (max-width: 575px) {
    .bnr { padding: 16px; }
    /* Thumb-sized rather than cursor-sized, and always on show: there is no
       hover on a phone to reveal them with. */
    .bnr-x   { width: 34px; height: 34px; }
    .bnr-arw { opacity: 1; width: 32px; height: 32px; }
    .bnr-arw-l { left: 6px; }
    .bnr-arw-r { right: 6px; }
}
@media (prefers-reduced-motion: reduce) {
    .bnr-veil, .bnr-card, .bnr-track { transition: none; }
}
</style>

<script>
(function () {
    var box = document.getElementById('siteBanner');
    if (!box) return;

    var KEY   = 'mascardi_banner_seen';
    var ver   = box.getAttribute('data-version') || '0';
    var delay = parseInt(box.getAttribute('data-delay') || '2', 10);

    /* Was this banner already closed? Storage can be unavailable -- a private
       window, blocked site data -- and the banner showing is a better failure
       than the page throwing, so both reads and writes are guarded. */
    function seen() {
        try { return localStorage.getItem(KEY) === ver; } catch (e) { return false; }
    }
    function remember() {
        try { localStorage.setItem(KEY, ver); } catch (e) {}
    }
    if (seen()) { box.remove(); return; }

    var track  = document.getElementById('bnrTrack');
    var slides = [].slice.call(box.querySelectorAll('.bnr-slide'));
    var dots   = [].slice.call(box.querySelectorAll('.bnr-dot'));
    var imgs   = [].slice.call(box.querySelectorAll('.bnr-img'));
    var at = 0, timer = null, opener = null;
    var still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* Fetched now that it is settled the banner will be shown -- the first at
       once, the others once it is open, so the one being looked at is never
       waiting behind the four that are not. */
    function load(i) {
        var im = imgs[i];
        if (im && im.dataset.src) { im.src = im.dataset.src; delete im.dataset.src; }
    }

    function go(i) {
        at = (i + slides.length) % slides.length;
        track.style.transform = 'translateX(' + (-at * 100) + '%)';
        slides.forEach(function (s, n) {
            n === at ? s.removeAttribute('aria-hidden') : s.setAttribute('aria-hidden', 'true');
        });
        dots.forEach(function (d, n) { d.classList.toggle('on', n === at); });
        load(at); load(at + 1 < imgs.length ? at + 1 : 0);
    }

    function run()  { if (slides.length > 1 && !still && !timer) timer = setInterval(function () { go(at + 1); }, 5200); }
    function halt() { if (timer) { clearInterval(timer); timer = null; } }

    function open() {
        opener = document.activeElement;
        load(0);
        box.hidden = false;
        // Two frames, so the opening state is painted before the class that
        // transitions away from it -- otherwise it simply appears.
        requestAnimationFrame(function () {
            requestAnimationFrame(function () { box.classList.add('in'); });
        });
        document.body.style.overflow = 'hidden';
        imgs.forEach(function (_, i) { if (i) load(i); });
        /* Focus goes to the card, not to the close button. It has to move
           inside the dialog -- otherwise Tab carries on through the page
           behind it and a screen reader is still on the page it was reading.
           The card and not the button because Chrome paints a focus ring on a
           programmatically focused button, and a white ring round the X is the
           first thing every visitor would see. Tab from here reaches the close
           button, with its ring, as it should. */
        var card = box.querySelector('.bnr-card');
        if (card) card.focus({ preventScroll: true });
        run();
    }

    function close() {
        halt();
        remember();
        box.classList.remove('in');
        document.body.style.overflow = '';
        if (opener && opener.focus) { try { opener.focus({ preventScroll: true }); } catch (e) {} }
        setTimeout(function () { box.remove(); }, still ? 0 : 340);
    }

    box.addEventListener('click', function (ev) {
        if (ev.target.closest('[data-bnr-close]')) { ev.preventDefault(); close(); return; }
        var step = ev.target.closest('[data-bnr-step]');
        if (step) { halt(); go(at + parseInt(step.getAttribute('data-bnr-step'), 10)); run(); return; }
        var to = ev.target.closest('[data-bnr-to]');
        if (to) { halt(); go(parseInt(to.getAttribute('data-bnr-to'), 10)); run(); return; }
        // They followed the banner, which is the whole point of it; it has
        // done its job and should not be waiting when they come back.
        if (ev.target.closest('[data-bnr-go]')) { remember(); halt(); box.classList.remove('in');
            document.body.style.overflow = ''; setTimeout(function () { box.remove(); }, 340); }
    });

    document.addEventListener('keydown', function (ev) {
        if (box.hidden) return;
        if (ev.key === 'Escape') { close(); }
        else if (slides.length > 1 && ev.key === 'ArrowRight') { halt(); go(at + 1); run(); }
        else if (slides.length > 1 && ev.key === 'ArrowLeft')  { halt(); go(at - 1); run(); }
    });

    /* Not advancing behind a tab nobody is looking at, and not advancing under
       a cursor that is reading the slide it is on. */
    box.addEventListener('mouseenter', halt);
    box.addEventListener('mouseleave', run);
    box.addEventListener('focusin', halt);
    document.addEventListener('visibilitychange', function () {
        document.hidden ? halt() : (box.hidden ? null : run());
    });

    setTimeout(open, delay * 1000);
}());
</script>
<?php
}
endif;

renderSiteBanner($bannerPage ?? null);
