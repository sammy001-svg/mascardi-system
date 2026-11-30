<?php
/**
 * What the pop-up banner is made of.
 *
 * Shared by the page that sets the banner up (modules/settings/banner.php) and
 * the one that shows it (showroom/_banner.php), because the two have to agree
 * exactly: a page key the manager offers but the website does not recognise is
 * a banner that is switched on and never appears, and nobody would know why.
 */

/** As many images as a carousel can hold before the last ones are never seen. */
const BANNER_MAX_SLIDES = 5;

/** Where the uploaded images live, relative to the installation root. */
const BANNER_DIR = 'uploads/banner';

/**
 * The pages the banner may be set to appear on.
 *
 * The key is what is stored; the label is what the manager shows. Each entry
 * also carries the test that recognises the page, so adding a page here is the
 * only edit needed — see bannerPageKey().
 */
function bannerPages(): array
{
    return [
        'home'        => 'Home page',
        'vehicles'    => 'Vehicle listing',
        'vehicle'     => 'A vehicle page',
        'offers'      => 'Sales Offers',
        'in-shipment' => 'In Shipment',
        'compare'     => 'Compare',
        'contact'     => 'Contact',
        'service'     => 'Book a Service',
    ];
}

/**
 * The shapes an image may be shown in: [label, CSS ratio, what it suits].
 */
function bannerShapes(): array
{
    return [
        'landscape' => ['Landscape', '16 / 9', 'A still from a film, a wide photograph'],
        'wide'      => ['Letterbox', '21 / 9', 'A strip: a line of text over a car'],
        'square'    => ['Square',    '1 / 1',  'A social post, a logo lock-up'],
        'portrait'  => ['Portrait',  '4 / 5',  'A poster; taller on a phone'],
    ];
}

/** The ratio for a stored shape, falling back rather than rendering nothing. */
function bannerRatio(string $shape): string
{
    return bannerShapes()[$shape][1] ?? bannerShapes()['landscape'][1];
}

/**
 * Which of those pages is being looked at.
 *
 * A vehicle's address is /audi/q7-MSC-1200 — nothing in the path says it is a
 * vehicle — so a page may name itself by setting $bannerPage before the footer
 * is included, exactly as it may name its tab on the bottom bar. The path is
 * only the fallback.
 */
function bannerPageKey(?string $declared = null): string
{
    if ($declared !== null && isset(bannerPages()[$declared])) return $declared;

    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $dir    = dirname($script);   // a URL path; never a Windows one
    $file   = basename($script);

    /* Only the public site has a banner. The guard is the directory rather
       than the file, because the system has an index.php of its own and a
       dozen view.php files -- recognising a page by its basename alone would
       have called the CRM dashboard the home page. */
    if (!str_ends_with($dir, '/showroom')) return '';

    // The script name, not the address: a vehicle arrives on /audi/a6-MSC-1200
    // and there is nothing in that to recognise.
    return [
        'index.php'        => 'home',
        'vehicles.php'     => 'vehicles',
        'view.php'         => 'vehicle',
        'offers.php'       => 'offers',
        'in-shipment.php'  => 'in-shipment',
        'compare.php'      => 'compare',
        'contact.php'      => 'contact',
        'book-service.php' => 'service',
        'inquiry.php'      => 'contact',
    ][$file] ?? '';
}

/** The slides table, created on first use like the rest of the schema. */
function bannerEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS site_banner_slides (
                id INT AUTO_INCREMENT PRIMARY KEY,
                image_path VARCHAR(255) NOT NULL,
                link_url   VARCHAR(500) NULL,
                alt_text   VARCHAR(160) NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_banner_order (sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (\Throwable $e) {
        error_log('bannerEnsure: ' . $e->getMessage());
    }
}

/**
 * The images, in the order they were put in.
 *
 * Capped rather than trusted: a row added by hand past the fifth would make a
 * carousel the manager cannot see the whole of.
 */
function bannerSlides(PDO $db): array
{
    try {
        $rows = $db->query("SELECT id, image_path, link_url, alt_text
                              FROM site_banner_slides
                          ORDER BY sort_order, id
                             LIMIT " . BANNER_MAX_SLIDES)->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        // The table is made when the manager is first opened. Until then there
        // is no banner, which is not an error worth a blank page over.
        return [];
    }
    return $rows ?: [];
}

/**
 * Bumped whenever the banner changes, so somebody who closed the last one is
 * shown the new one. Without this a visitor who dismissed a banner in January
 * would never see another.
 */
function bannerBumpVersion(PDO $db): void
{
    try {
        /* The clock, except when the clock has not moved: two edits inside the
           same second would otherwise leave the version unchanged, and a
           visitor who closed the banner between them would never be shown the
           second. One greater than the last is always a change. */
        $q = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'banner_version'");
        $last = (int)($q ? $q->fetchColumn() : 0);
        $next = max(time(), $last + 1);
        $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('banner_version', ?)
                      ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
           ->execute([(string)$next]);
    } catch (\Throwable $e) {
        error_log('bannerBumpVersion: ' . $e->getMessage());
    }
}
