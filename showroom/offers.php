<?php
/**
 * Sales Offers — the stock that has been marked down.
 *
 * A car reaches this page when somebody with the authority to discount it has
 * ticked the box on its record and put a figure in the offer price. Both are
 * required: a car flagged with no price would appear here with nothing to say,
 * which is worse than not appearing.
 *
 * The cards are deliberately small. The page it is modelled on gives each car
 * a photograph the width of the screen, which means one car per scroll and no
 * way to compare them; a visitor on this page is shopping, and shopping is
 * looking at several things at once.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/images.php';
require_once __DIR__ . '/../modules/cars/_slug.php';

$db = getDB();
carSlugMigrate($db);

// The column is added on first use, like the rest of the schema, so this page
// works on an install that has not opened the vehicle editor yet.
try { $db->exec("ALTER TABLE cars ADD COLUMN on_offer TINYINT(1) NOT NULL DEFAULT 0"); } catch (\Throwable $_) {}

/* ── Sorting ─────────────────────────────────────────────────────────────────
   Four ways, and the default is the one the page is about: the biggest saving
   first. Done in SQL rather than in PHP so it holds over the whole list. */
$sort = (string)($_GET['sort'] ?? 'saving');
$orderBy = [
    'saving'     => '(c.asking_price - c.offer_price) DESC',
    'price_asc'  => 'c.offer_price ASC',
    'price_desc' => 'c.offer_price DESC',
    'newest'     => 'c.created_at DESC',
][$sort] ?? '(c.asking_price - c.offer_price) DESC';

$rows = [];
try {
    $rows = $db->query(
        "SELECT c.id, c.make, c.model, c.year, c.color, c.body_type, c.fuel_type,
                c.transmission, c.engine_cc, c.asking_price, c.offer_price,
                c.product_id, c.status, c.created_at,
                (SELECT file_path FROM car_images WHERE car_id = c.id AND is_primary = 1 LIMIT 1) AS primary_image,
                (SELECT COUNT(*)  FROM car_images WHERE car_id = c.id) AS image_count
           FROM cars c
          WHERE c.on_offer = 1
            AND c.show_on_website = 1
            AND c.car_type IN ('inventory','sale_on_behalf')
            AND c.offer_price IS NOT NULL AND c.offer_price > 0
            AND (c.status IS NULL OR c.status NOT IN ('delivered','sold','in_transit'))
          ORDER BY $orderBy, c.id DESC"
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (\Throwable $e) {
    $rows = [];
}

/* The makes present, for the filter. Taken from what is actually on the page,
   so the filter can never offer a make with nothing behind it. */
$makes = [];
foreach ($rows as $r) {
    $m = trim((string)$r['make']);
    if ($m !== '') $makes[$m] = ($makes[$m] ?? 0) + 1;
}
ksort($makes);

$totalSaving = 0.0;
foreach ($rows as $r) {
    $totalSaving += max(0, (float)$r['asking_price'] - (float)$r['offer_price']);
}

$companyName = getSetting('company_name', 'Mascardi');
// The header appends the company name itself, so this must not carry one too.
$pageTitle   = 'Limited Time Offers';
$metaDesc    = 'Luxury cars. Unbelievable prices. Only at Mascardi. Limited units available.';
$vehiclesUrl = BASE_URL . '/showroom/vehicles.php';

/** A figure in the short form the offers page uses: 470K, 1.2M. */
function offerShort(float $n): string
{
    if ($n >= 1000000) {
        $m = $n / 1000000;
        return rtrim(rtrim(number_format($m, 1), '0'), '.') . 'M';
    }
    return number_format($n / 1000, 0) . 'K';
}

include __DIR__ . '/header.php';
?>

<section class="so-head">
    <div class="lx-wrap">
        <?php /* ── The words ───────────────────────────────────────────────────
                 Reproduced from the page this one is modelled on, exactly as
                 they are written there, including "Mascardis" without its
                 apostrophe. Asked for unaltered, so unaltered it is. */ ?>
        <div class="so-eyebrow rv">Luxury Redefined</div>
        <h1 class="so-h1 rv rv-d1">
            <strong>RIDICULOUSLY GOOD DEALS?</strong>
            Mascardis most aggressive sales quarter on record!
        </h1>
        <div class="so-copy rv rv-d2">
            <p>Get ready to feel like a car dealer yourself for some of these deals are quite simply <strong>steals.</strong></p>
            <p>We're talking prices BELOW import cost with current duty rulings or what even dealers can manage to get them at<strong>.</strong></p>
            <p>Yes, you read that right.</p>
        </div>
        <p class="so-tagline rv rv-d3"><strong>Luxury cars. Unbelievable prices. Only at Mascardi.</strong></p>
        <p class="so-fine rv rv-d3"><em>Limited units available. Terms &amp; conditions apply.</em></p>
    </div>
</section>

<?php if ($rows): ?>
<section class="so-bar">
    <div class="lx-wrap so-bar-in">
        <div class="so-count">
            <strong id="soShown"><?= count($rows) ?></strong> of <?= count($rows) ?>
            <?= count($rows) === 1 ? 'vehicle' : 'vehicles' ?> on offer
            <?php if ($totalSaving > 0): ?>
            <span class="so-total">&middot; up to <?= offerShort($totalSaving) ?> off across the range</span>
            <?php endif; ?>
        </div>

        <div class="so-tools">
            <?php if (count($makes) > 1): ?>
            <div class="so-chips" id="soChips" role="group" aria-label="Filter by make">
                <button type="button" class="so-chip on" data-make="">All</button>
                <?php foreach ($makes as $m => $n): ?>
                <button type="button" class="so-chip" data-make="<?= htmlspecialchars($m) ?>">
                    <?= htmlspecialchars($m) ?> <span><?= (int)$n ?></span>
                </button>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <label class="so-sort">
                <span>Sort</span>
                <select id="soSort">
                    <?php foreach ([
                        'saving'     => 'Biggest saving',
                        'price_asc'  => 'Price: low to high',
                        'price_desc' => 'Price: high to low',
                        'newest'     => 'Newest first',
                    ] as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $sort === $k ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
    </div>
</section>

<section class="so-list-wrap">
    <div class="lx-wrap">
        <div class="so-grid" id="soGrid">
            <?php foreach ($rows as $car):
                $ask    = (float)$car['asking_price'];
                $now    = (float)$car['offer_price'];
                $save   = max(0, $ask - $now);
                $pct    = $ask > 0 ? round(($save / $ask) * 100) : 0;
                $img    = $car['primary_image'] ? imgFallbackUrl('cars', (string)$car['primary_image'], 480) : null;
                $srcset = $car['primary_image'] ? imgSrcset('cars', (string)$car['primary_image']) : '';
                $name   = trim(($car['year'] ? $car['year'] . ' ' : '') . $car['make'] . ' ' . $car['model']);
                $meta   = array_filter([
                    $car['transmission'] ? ucfirst((string)$car['transmission']) : null,
                    $car['fuel_type']    ? ucfirst((string)$car['fuel_type'])    : null,
                    $car['engine_cc']    ? number_format((int)$car['engine_cc']) . 'cc' : null,
                ]);
            ?>
            <a class="so-card rv" href="<?= htmlspecialchars(carUrl($db, $car)) ?>"
               data-make="<?= htmlspecialchars((string)$car['make']) ?>"
               data-saving="<?= (int)$save ?>" data-price="<?= (int)$now ?>"
               data-new="<?= strtotime((string)$car['created_at']) ?>">
                <div class="so-ph">
                    <?php if ($save > 0): ?>
                    <span class="so-save">SAVE <?= offerShort($save) ?></span>
                    <?php endif; ?>
                    <?php if ($img): ?>
                    <img src="<?= htmlspecialchars($img) ?>"
                         <?php if ($srcset !== ''): ?>srcset="<?= htmlspecialchars($srcset) ?>" sizes="(max-width:640px) 46vw, (max-width:1100px) 30vw, 236px"<?php endif; ?>
                         width="480" height="300" loading="lazy" decoding="async"
                         alt="<?= htmlspecialchars($name) ?>">
                    <?php else: ?>
                    <div class="so-noimg"><i class="fa fa-car-side"></i></div>
                    <?php endif; ?>
                </div>
                <div class="so-bd">
                    <div class="so-nm"><?= htmlspecialchars($name) ?></div>
                    <?php if ($meta): ?>
                    <div class="so-meta"><?= htmlspecialchars(implode(' · ', $meta)) ?></div>
                    <?php endif; ?>
                    <div class="so-prices">
                        <span class="so-now">KES <?= number_format($now) ?></span>
                        <?php if ($ask > $now): ?>
                        <span class="so-was">KES <?= number_format($ask) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($pct > 0): ?>
                    <div class="so-pct"><?= $pct ?>% off</div>
                    <?php endif; ?>
                </div>
            </a>
            <?php endforeach; ?>
        </div>

        <?php /* Shown only when a filter leaves nothing, so the grid never just
                 empties with no explanation. */ ?>
        <div class="so-none" id="soNone" hidden>
            No offers on that make just now.
            <button type="button" id="soClear">Show all offers</button>
        </div>
    </div>
</section>

<?php else: ?>
<section class="so-list-wrap">
    <div class="lx-wrap">
        <div class="so-empty">
            <i class="fa fa-tag"></i>
            <div class="t">No offers running at the moment</div>
            <p>When a deal goes live it appears here first. In the meantime the whole
               collection is worth a look.</p>
            <a class="btn-lx" href="<?= $vehiclesUrl ?>">Browse all vehicles</a>
        </div>
    </div>
</section>
<?php endif; ?>

<style>
/* ── Sales Offers ───────────────────────────────────────────────────────────
   Small cards, several across. The page this is modelled on runs one
   screen-wide photograph per car, which reads well on a phone and makes
   comparing two of them on a desktop impossible. */
.so-head { padding: min(84px, 12vw) 0 min(34px, 6vw); background: var(--white); }
.so-eyebrow {
    font-size: 11px; font-weight: 600; letter-spacing: .22em; text-transform: uppercase;
    color: var(--ink-3); margin-bottom: 18px;
}
.so-h1 {
    font-size: clamp(27px, 4vw, 46px); font-weight: 300; line-height: 1.14;
    letter-spacing: -.015em; color: var(--ink); margin: 0 0 22px; max-width: 920px;
}
.so-h1 strong { font-weight: 700; display: block; margin-bottom: 6px; }
.so-copy { max-width: 720px; }
.so-copy p { font-size: 15.5px; line-height: 1.75; color: var(--ink-2); margin: 0 0 12px; }
.so-copy strong { color: var(--ink); font-weight: 700; }
.so-tagline { font-size: 16px; line-height: 1.6; color: var(--ink); margin: 20px 0 8px; }
.so-fine { font-size: 13px; color: var(--ink-3); margin: 0; }

/* The toolbar sticks, because the filter is useless once it has scrolled away. */
.so-bar {
    position: sticky; top: 0; z-index: 40;
    background: rgba(255,255,255,.94);
    -webkit-backdrop-filter: saturate(180%) blur(12px);
    backdrop-filter: saturate(180%) blur(12px);
    border-top: 1px solid var(--line); border-bottom: 1px solid var(--line);
}
.so-bar-in {
    display: flex; align-items: center; justify-content: space-between;
    gap: 18px; flex-wrap: wrap; padding-top: 13px; padding-bottom: 13px;
}
.so-count { font-size: 13px; color: var(--ink-2); }
.so-count strong { color: var(--ink); font-weight: 600; }
.so-total { color: var(--ink-3); }
.so-tools { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; }
.so-chips { display: flex; gap: 7px; flex-wrap: wrap; }
.so-chip {
    border: 1px solid var(--line); background: transparent; border-radius: 999px;
    padding: 6px 13px; font-size: 12px; font-weight: 500; font-family: inherit;
    color: var(--ink-2); cursor: pointer; white-space: nowrap;
    transition: all .22s var(--ease);
}
.so-chip span { color: var(--ink-3); font-size: 11px; }
.so-chip:hover { border-color: var(--ink-3); color: var(--ink); }
.so-chip.on { background: var(--ink); border-color: var(--ink); color: #fff; }
.so-chip.on span { color: rgba(255,255,255,.6); }
.so-sort { display: inline-flex; align-items: center; gap: 9px; font-size: 12px; color: var(--ink-3); }
.so-sort span { font-weight: 600; letter-spacing: .14em; text-transform: uppercase; font-size: 10.5px; }
.so-sort select {
    border: 0; border-bottom: 1px solid var(--line); background: transparent;
    font-family: inherit; font-size: 13px; color: var(--ink); padding: 5px 2px; cursor: pointer;
}

.so-list-wrap { padding: min(48px, 8vw) 0 min(96px, 14vw); background: var(--paper); }
.so-grid {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(232px, 1fr));
    gap: 20px;
}
.so-card {
    display: flex; flex-direction: column; text-decoration: none; color: inherit;
    background: var(--white); border: 1px solid var(--line); border-radius: var(--r);
    overflow: hidden; transition: transform .35s var(--ease), box-shadow .35s var(--ease), border-color .35s var(--ease);
}
.so-card:hover {
    transform: translateY(-3px); border-color: var(--ink-3);
    box-shadow: 0 14px 34px rgba(0,0,0,.10);
}
.so-ph { position: relative; aspect-ratio: 16/10; overflow: hidden; background: linear-gradient(180deg,#f7f7f5,#ececea); }
.so-ph img { width: 100%; height: 100%; object-fit: cover; transition: transform .8s var(--ease); }
.so-card:hover .so-ph img { transform: scale(1.05); }
.so-noimg { display: flex; align-items: center; justify-content: center; height: 100%; color: #d2d2cf; font-size: 30px; }
.so-save {
    position: absolute; top: 9px; left: 9px; z-index: 2;
    background: #a51208; color: #fff; font-size: 10px; font-weight: 700;
    letter-spacing: .1em; padding: 5px 9px; border-radius: 2px;
}
.so-bd { padding: 13px 14px 15px; display: flex; flex-direction: column; gap: 4px; }
.so-nm { font-size: 13.5px; font-weight: 600; line-height: 1.35; color: var(--ink); }
.so-meta { font-size: 11.5px; color: var(--ink-3); }
.so-prices { display: flex; align-items: baseline; gap: 9px; flex-wrap: wrap; margin-top: 5px; }
.so-now { font-size: 15px; font-weight: 500; color: var(--ink); letter-spacing: -.01em; }
.so-was { font-size: 12px; color: var(--ink-3); text-decoration: line-through; }
.so-pct { font-size: 11px; font-weight: 600; color: #a51208; letter-spacing: .04em; }

.so-none, .so-empty { text-align: center; padding: 60px 20px; color: var(--ink-2); }
.so-none[hidden] { display: none; }
.so-none button {
    display: block; margin: 14px auto 0; border: 1px solid var(--ink); background: transparent;
    font-family: inherit; font-size: 11px; font-weight: 600; letter-spacing: .16em;
    text-transform: uppercase; padding: 11px 22px; border-radius: var(--r); cursor: pointer;
}
.so-empty i { font-size: 30px; color: var(--ink-3); margin-bottom: 16px; display: block; }
.so-empty .t { font-size: 20px; font-weight: 400; color: var(--ink); margin-bottom: 8px; }
.so-empty p { font-size: 14px; line-height: 1.7; max-width: 420px; margin: 0 auto 24px; }

/* Cards fade in as they arrive, and a card the filter has hidden is simply
   not there -- no empty gap in the grid where it was. */
.so-card.rv { opacity: 0; transform: translateY(18px); transition: opacity .6s var(--ease), transform .6s var(--ease); }
.so-card.rv.in { opacity: 1; transform: none; }
.so-card[hidden] { display: none; }
@media (prefers-reduced-motion: reduce) {
    .so-card.rv { opacity: 1; transform: none; transition: none; }
    .so-card, .so-ph img { transition: none; }
}

@media (max-width: 640px) {
    .so-grid { grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 13px; }
    .so-bd { padding: 11px 11px 13px; }
    .so-nm { font-size: 12.5px; }
    .so-now { font-size: 14px; }
    .so-bar-in { gap: 11px; }
    .so-tools { width: 100%; justify-content: space-between; }
    .so-chips { overflow-x: auto; flex-wrap: nowrap; padding-bottom: 2px; -webkit-overflow-scrolling: touch; }
    .so-chips::-webkit-scrollbar { display: none; }
}
</style>

<script>
(function () {
    'use strict';
    var grid = document.getElementById('soGrid');
    if (!grid) return;
    var cards = [].slice.call(grid.children);
    var chips = document.getElementById('soChips');
    var sort  = document.getElementById('soSort');
    var shown = document.getElementById('soShown');
    var none  = document.getElementById('soNone');
    var clear = document.getElementById('soClear');
    var make  = '';

    /* Filtering and sorting happen here rather than by reloading the page:
       the whole list is already on it, and a visitor comparing offers should
       not lose their place to see one make. The sort is still reflected in
       the address so a sorted page can be sent to somebody. */
    function apply() {
        var visible = 0;
        cards.forEach(function (c) {
            var ok = !make || c.getAttribute('data-make') === make;
            c.hidden = !ok;
            if (ok) visible++;
        });
        if (shown) shown.textContent = visible;
        if (none) none.hidden = visible !== 0;
    }

    function order(key) {
        var dir = key === 'price_asc' ? 1 : -1;
        var field = key === 'saving' ? 'data-saving'
                  : key === 'newest' ? 'data-new' : 'data-price';
        cards.slice().sort(function (a, b) {
            return (parseInt(a.getAttribute(field), 10) - parseInt(b.getAttribute(field), 10)) * dir;
        }).forEach(function (c) { grid.appendChild(c); });
    }

    if (chips) {
        chips.addEventListener('click', function (e) {
            var btn = e.target.closest('.so-chip');
            if (!btn) return;
            [].slice.call(chips.children).forEach(function (b) { b.classList.remove('on'); });
            btn.classList.add('on');
            make = btn.getAttribute('data-make') || '';
            apply();
        });
    }
    if (clear) {
        clear.addEventListener('click', function () {
            make = '';
            if (chips) {
                [].slice.call(chips.children).forEach(function (b) { b.classList.remove('on'); });
                chips.firstElementChild.classList.add('on');
            }
            apply();
        });
    }
    if (sort) {
        sort.addEventListener('change', function () {
            order(sort.value);
            var u = new URL(window.location.href);
            u.searchParams.set('sort', sort.value);
            history.replaceState(null, '', u);
        });
    }

    // Fade the cards in as they come into view.
    if ('IntersectionObserver' in window) {
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (en.isIntersecting) { en.target.classList.add('in'); io.unobserve(en.target); }
            });
        }, { threshold: .12 });
        cards.forEach(function (c) { io.observe(c); });
    } else {
        cards.forEach(function (c) { c.classList.add('in'); });
    }
}());
</script>

<?php
// A page of its own now, with its own tab in the phone's bottom bar.
$showroomTab = 'offers';
include __DIR__ . '/footer.php';
