<?php
/**
 * XML Sitemap — public resource, no auth required.
 * Lists static showroom pages plus every vehicle currently visible on the
 * public website. Referenced from robots.txt.
 */
ob_start();
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/modules/cars/_slug.php';
ob_end_clean();

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$base = rtrim(BASE_URL, '/');
$db   = getDB();
carSlugMigrate($db);

$staticPages = [
    ['loc' => $base . '/showroom/',                  'priority' => '1.0', 'changefreq' => 'daily'],
    ['loc' => $base . '/showroom/vehicles.php',       'priority' => '0.9', 'changefreq' => 'daily'],
    ['loc' => $base . '/showroom/in-shipment.php',     'priority' => '0.6', 'changefreq' => 'weekly'],
    ['loc' => $base . '/showroom/compare.php',        'priority' => '0.4', 'changefreq' => 'weekly'],
    ['loc' => $base . '/showroom/contact.php',        'priority' => '0.5', 'changefreq' => 'monthly'],
    ['loc' => $base . '/showroom/book-service.php',   'priority' => '0.5', 'changefreq' => 'monthly'],
    ['loc' => $base . '/showroom/inquiry.php',        'priority' => '0.4', 'changefreq' => 'monthly'],
    // Low priority, but they must be reachable: these are the addresses Meta
    // holds as the app's privacy policy and data-deletion instructions, and an
    // unindexed page is one more thing for a reviewer to fail to find.
    ['loc' => $base . '/showroom/privacy.php',        'priority' => '0.3', 'changefreq' => 'yearly'],
    ['loc' => $base . '/showroom/data-deletion.php',  'priority' => '0.2', 'changefreq' => 'yearly'],
];

try {
    $cars = $db->query("
        SELECT id, product_id, updated_at, slug, make, model, year
        FROM cars
        WHERE car_type IN ('inventory','sale_on_behalf') AND show_on_website = 1
          AND (status IS NULL OR status NOT IN ('delivered','sold','in_transit'))
        ORDER BY updated_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    $cars = [];
}

// Vehicle makes power the /showroom/vehicles.php?make=... landing pages
try {
    $makes = $db->query("
        SELECT DISTINCT make FROM cars
        WHERE car_type IN ('inventory','sale_on_behalf') AND show_on_website = 1 AND make != ''
          AND (status IS NULL OR status NOT IN ('delivered','sold','in_transit'))
        ORDER BY make
    ")->fetchAll(PDO::FETCH_COLUMN);
} catch (\Throwable $e) {
    $makes = [];
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<?php foreach ($staticPages as $p): ?>
    <url>
        <loc><?= htmlspecialchars($p['loc']) ?></loc>
        <changefreq><?= $p['changefreq'] ?></changefreq>
        <priority><?= $p['priority'] ?></priority>
    </url>
<?php endforeach; ?>
<?php foreach ($makes as $mk): ?>
    <url>
        <loc><?= htmlspecialchars($base . '/showroom/vehicles.php?make=' . urlencode($mk)) ?></loc>
        <changefreq>daily</changefreq>
        <priority>0.7</priority>
    </url>
<?php endforeach; ?>
<?php foreach ($cars as $c): ?>
    <url>
        <?php /* The readable address, which is the one that should be indexed.
                 A car with no slug yet gets one the first time it is listed here. */ ?>
        <loc><?= htmlspecialchars(carUrl($db, $c)) ?></loc>
        <?php if (!empty($c['updated_at'])): ?>
        <lastmod><?= date('Y-m-d', strtotime($c['updated_at'])) ?></lastmod>
        <?php endif; ?>
        <changefreq>weekly</changefreq>
        <priority>0.8</priority>
    </url>
<?php endforeach; ?>
</urlset>
