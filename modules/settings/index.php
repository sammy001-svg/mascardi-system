<?php
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();
requireRole('admin');
$pageTitle = 'System Settings';
$db = getDB();

$defaults = [
    'company_name'      => 'Mascardi Showroom',
    'company_address'   => 'Nairobi, Kenya',
    'company_address_2' => 'Westlands, Spring Valley',
    'company_phone'     => '+254 717 277777',
    'company_email'     => 'sales@mascardi.co',
    'company_pin'       => 'P051234567X',
    'company_logo'      => '',
    'vat_rate'          => '16',
    'currency'          => 'KES',
    'invoice_prefix'    => 'INV',
    'quotation_prefix'  => 'QT',
    'lpo_prefix'        => 'LPO',
    'job_prefix'        => 'JOB',
    'booking_prefix'    => 'BK',
    'payment_prefix'    => 'PAY',
    'sale_prefix'       => 'SALE',
    'issue_prefix'      => 'ISS',
    'assessment_prefix' => 'ASS',
    'smtp_host'         => '',
    'smtp_port'         => '587',
    'smtp_user'         => '',
    'smtp_pass'         => '',
    'smtp_from_email'   => '',
    'smtp_from_name'    => '',
    'smtp_encryption'   => 'tls',
    'mpesa_env'             => 'sandbox',
    'mpesa_consumer_key'    => '',
    'mpesa_consumer_secret' => '',
    'mpesa_shortcode'       => '',
    'mpesa_passkey'         => '',
    'mpesa_callback_url'    => '',
    'seo_default_title'       => '',
    'seo_default_description' => '',
    'seo_og_image_url'        => '',
    'seo_google_verification' => '',
    'seo_ga_id'                => '',
    'seo_allow_indexing'       => '1',
    'anthropic_api_key'        => '',
    'anthropic_model'          => 'claude-sonnet-5',
    'ai_provider'              => 'google',
    'google_api_key'           => '',
    'google_model'             => 'gemini-2.5-flash',
];

$rows     = $db->query("SELECT setting_key, setting_value FROM settings")->fetchAll();
$settings = array_column($rows, 'setting_value', 'setting_key');
$stmt     = $db->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?,?)");
foreach ($defaults as $k => $v) {
    if (!array_key_exists($k, $settings)) { $stmt->execute([$k, $v]); $settings[$k] = $v; }
}

$errors  = [];
$success = '';
$activeTab = $_GET['tab'] ?? 'branding';

// ── Logo upload ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_logo') {
    $file = $_FILES['company_logo'] ?? null;
    if ($file && $file['error'] === UPLOAD_ERR_OK) {
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/svg+xml' => 'svg'];
        $mime    = mime_content_type($file['tmp_name']);
        if (!isset($allowed[$mime])) {
            $errors[] = 'Logo must be JPG, PNG, WebP, or SVG.';
        } elseif ($file['size'] > 2 * 1024 * 1024) {
            $errors[] = 'Logo must be under 2 MB.';
        } else {
            $imgDir = BASE_PATH . '/assets/images';
            if (!is_dir($imgDir)) mkdir($imgDir, 0755, true);
            $ext      = $allowed[$mime];
            $fileName = 'company_logo.' . $ext;                 // stored as a bare filename
            $dest     = BASE_PATH . '/assets/images/' . $fileName;
            // Remove any old logos with different extension
            foreach (['jpg','png','webp','svg'] as $e) {
                $old = BASE_PATH . '/assets/images/company_logo.' . $e;
                if (file_exists($old) && $e !== $ext) @unlink($old);
            }
            if (move_uploaded_file($file['tmp_name'], $dest)) {
                $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES ('company_logo',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([$fileName]);
                $settings['company_logo'] = $fileName;
                setFlash('success', 'Logo uploaded successfully.');
            } else {
                $errors[] = 'Failed to save logo. Check folder permissions.';
            }
        }
    } elseif ($file && $file['error'] !== UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Upload error code: ' . $file['error'];
    }
    $activeTab = 'branding';
}

// ── Remove logo ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_logo') {
    foreach (['jpg','png','webp','svg'] as $e) {
        $f = BASE_PATH . '/assets/images/company_logo.' . $e;
        if (file_exists($f)) @unlink($f);
    }
    $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES ('company_logo','') ON DUPLICATE KEY UPDATE setting_value=''")->execute();
    $settings['company_logo'] = '';
    setFlash('success', 'Logo removed.');
    $activeTab = 'branding';
}

// ── Background picture (Appearance) ───────────────────────────────────────
// Kept beside the logo in assets/images, as ui_background.<ext>. A picture
// wider than 2560 px is brought down to that: plenty behind frosted glass on
// a 4K screen, and a fraction of the download on every page.
require_once BASE_PATH . '/includes/appearance.php';
$__saveSetting = static function (string $k, string $v) use ($db, &$settings): void {
    $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")
       ->execute([$k, $v]);
    $settings[$k] = $v;
};
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_bg') {
    $activeTab = 'appearance';
    $file = $_FILES['ui_bg_image'] ?? null;
    $info = null;
    if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Choose a picture to upload.';
    } elseif ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'That picture is larger than the server accepts. Try one under 8 MB.'
            : 'The upload failed (error ' . (int)$file['error'] . '). Try again.';
    } else {
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $mime    = (string)@mime_content_type($file['tmp_name']);
        $info    = @getimagesize($file['tmp_name']);
        if (!isset($allowed[$mime]) || !$info) {
            $errors[] = 'The background must be a JPG, PNG or WebP picture.';
        } elseif ($file['size'] > 12 * 1024 * 1024) {
            $errors[] = 'The picture must be under 12 MB.';
        } elseif ((int)$info[0] < 1280) {
            $errors[] = 'That picture is ' . (int)$info[0] . ' pixels wide. A background needs at least 1280 to stay sharp on a wide screen.';
        }
    }
    if (!$errors) {
        $ext  = $allowed[$mime];
        $dir  = BASE_PATH . '/assets/images';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $src  = $dir . '/ui_background_upload.' . $ext;
        $dest = $dir . '/ui_background.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $src)) {
            $errors[] = 'The picture could not be saved. Check that assets/images can be written to.';
        } else {
            foreach (['jpg', 'jpeg', 'png', 'webp'] as $x) {
                $old = $dir . '/ui_background.' . $x;
                if (is_file($old)) @unlink($old);
            }
            $done = false;
            if ((int)$info[0] > 2560) {
                require_once BASE_PATH . '/includes/images.php';
                $done = imgWrite($src, $dest, 2560, 84, false);
                if ($done) @unlink($src);
            }
            if (!$done) $done = @rename($src, $dest);
            if ($done) {
                $__saveSetting('ui_bg_image', basename($dest));
                $__saveSetting('ui_bg_preset', 'photo');
                logActivity('update', 'settings', 0, 'Uploaded a new background picture');
                setFlash('success', 'Background picture uploaded and in use. Adjust the dim and the glass below if text is hard to read on it.');
                redirect(BASE_URL . '/modules/settings/index.php?tab=appearance');
            }
            @unlink($src);
            $errors[] = 'The picture could not be put in place. Try again.';
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_bg') {
    foreach (['jpg', 'jpeg', 'png', 'webp'] as $x) {
        $f = BASE_PATH . '/assets/images/ui_background.' . $x;
        if (is_file($f)) @unlink($f);
    }
    $__saveSetting('ui_bg_image', '');
    if (($settings['ui_bg_preset'] ?? '') === 'photo') $__saveSetting('ui_bg_preset', 'aurora');
    logActivity('update', 'settings', 0, 'Removed the background picture');
    setFlash('success', 'Background picture removed. The Aurora scene is behind the glass now.');
    redirect(BASE_URL . '/modules/settings/index.php?tab=appearance');
}

// ── Main settings save ────────────────────────────────────────────────────
// Each tab only submits its own fields, so $updates is scoped per-tab —
// otherwise saving e.g. Email would blank out Branding/M-Pesa/SEO fields
// that simply weren't present in that tab's <form>.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $activeTab = $_POST['_tab'] ?? 'branding';
    $updates = [];

    if ($activeTab === 'branding') {
        $updates = [
            'company_name'    => trim($_POST['company_name'] ?? ''),
            'company_address' => trim($_POST['company_address'] ?? ''),
            // Website only -- never reaches a printed document.
            'company_address_2' => trim($_POST['company_address_2'] ?? ''),
            'company_phone'   => trim($_POST['company_phone'] ?? ''),
            'company_email'   => trim($_POST['company_email'] ?? ''),
            'company_pin'     => trim($_POST['company_pin'] ?? ''),
            // The customer door on the sign-in page. Off means staff only;
            // signup off means the door still opens for people already on
            // file, but will not create anybody new.
            'client_portal_enabled' => isset($_POST['client_portal_enabled']) ? '1' : '0',
            'client_portal_signup'  => isset($_POST['client_portal_signup'])  ? '1' : '0',
        ];
        if (!$updates['company_name']) $errors[] = 'Company name is required.';

    } elseif ($activeTab === 'appearance') {
        // The glass interface and the picture behind it. The dials are
        // clamped to the ranges uiAppearance() reads, so a hand-edited form
        // cannot make the system unreadable.
        $scene = (string)($_POST['ui_bg_preset'] ?? 'aurora');
        if (!in_array($scene, array_merge(array_keys(uiScenes()), ['photo']), true)) $scene = 'aurora';
        if ($scene === 'photo' && uiBackgroundPhoto()['url'] === '') {
            $errors[] = 'Upload a picture first, or choose one of the scenes.';
        }
        $updates = [
            'ui_glass'       => isset($_POST['ui_glass']) ? '1' : '0',
            'ui_bg_preset'   => $scene,
            'ui_bg_dim'      => (string)max(0, min(85, (int)($_POST['ui_bg_dim'] ?? 30))),
            'ui_glass_alpha' => (string)max(35, min(96, (int)($_POST['ui_glass_alpha'] ?? 70))),
            'ui_glass_blur'  => (string)max(0, min(40, (int)($_POST['ui_glass_blur'] ?? 20))),
        ];
    } elseif ($activeTab === 'documents') {
        $updates = [
            'vat_rate'          => trim($_POST['vat_rate'] ?? '16'),
            'currency'          => trim($_POST['currency'] ?? 'KES'),
            'invoice_prefix'    => strtoupper(trim($_POST['invoice_prefix']    ?? 'INV')),
            'quotation_prefix'  => strtoupper(trim($_POST['quotation_prefix']  ?? 'QT')),
            'lpo_prefix'        => strtoupper(trim($_POST['lpo_prefix']        ?? 'LPO')),
            'job_prefix'        => strtoupper(trim($_POST['job_prefix']        ?? 'JOB')),
            'booking_prefix'    => strtoupper(trim($_POST['booking_prefix']    ?? 'BK')),
            'payment_prefix'    => strtoupper(trim($_POST['payment_prefix']    ?? 'PAY')),
            'sale_prefix'       => strtoupper(trim($_POST['sale_prefix']       ?? 'SALE')),
            'issue_prefix'      => strtoupper(trim($_POST['issue_prefix']      ?? 'ISS')),
            'assessment_prefix' => strtoupper(trim($_POST['assessment_prefix'] ?? 'ASS')),
        ];

    } elseif ($activeTab === 'email') {
        $updates = [
            'smtp_host'       => trim($_POST['smtp_host']       ?? ''),
            'smtp_port'       => trim($_POST['smtp_port']       ?? '587'),
            'smtp_user'       => trim($_POST['smtp_user']       ?? ''),
            'smtp_from_email' => trim($_POST['smtp_from_email'] ?? ''),
            'smtp_from_name'  => trim($_POST['smtp_from_name']  ?? ''),
            'smtp_encryption' => in_array($_POST['smtp_encryption'] ?? '', ['none','tls','ssl']) ? $_POST['smtp_encryption'] : 'tls',
        ];
        // Only update password if provided (don't blank it out)
        if (!empty($_POST['smtp_pass'])) {
            $updates['smtp_pass'] = $_POST['smtp_pass'];
        }

    } elseif ($activeTab === 'mailserver') {
        // The company's own mail server, for staff mailboxes. Separate from
        // the SMTP above, which is the system's own notification account: one
        // sends as the company, this lets each person send as themselves.
        $updates = [
            'mail_enabled'       => !empty($_POST['mail_enabled']) ? '1' : '0',
            'mail_imap_host'     => trim($_POST['mail_imap_host'] ?? ''),
            'mail_imap_port'     => (string)max(1, min(65535, (int)($_POST['mail_imap_port'] ?? 993))),
            'mail_imap_security' => in_array($_POST['mail_imap_security'] ?? '', ['ssl','tls','none'], true)
                                        ? $_POST['mail_imap_security'] : 'ssl',
            'mail_smtp_host'     => trim($_POST['mail_smtp_host'] ?? ''),
            'mail_smtp_port'     => (string)max(1, min(65535, (int)($_POST['mail_smtp_port'] ?? 465))),
            'mail_smtp_security' => in_array($_POST['mail_smtp_security'] ?? '', ['ssl','tls','none'], true)
                                        ? $_POST['mail_smtp_security'] : 'ssl',
            'mail_max_attach_mb' => (string)max(1, min(50, (int)($_POST['mail_max_attach_mb'] ?? 20))),
        ];

    } elseif ($activeTab === 'integrations') {
        $updates = [
            'mpesa_env'             => in_array($_POST['mpesa_env'] ?? '', ['sandbox','production']) ? $_POST['mpesa_env'] : 'sandbox',
            'mpesa_consumer_key'    => trim($_POST['mpesa_consumer_key']    ?? ''),
            'mpesa_consumer_secret' => trim($_POST['mpesa_consumer_secret'] ?? ''),
            'mpesa_shortcode'       => trim($_POST['mpesa_shortcode']       ?? ''),
            'mpesa_passkey'         => trim($_POST['mpesa_passkey']         ?? ''),
            'mpesa_callback_url'    => trim($_POST['mpesa_callback_url']    ?? ''),
        ];

    } elseif ($activeTab === 'carl') {
        $updates = [
            'anthropic_model' => in_array($_POST['anthropic_model'] ?? '', [
                'claude-3-5-haiku-20241022',
                'claude-3-5-sonnet-20241022',
                'claude-3-haiku-20240307',
                'claude-sonnet-4-5',
                'claude-opus-4-5',
            ]) ? $_POST['anthropic_model'] : 'claude-3-5-haiku-20241022',
        ];
        // Only update the key when a value was supplied — preserves the current key
        // when the admin opens settings and saves without touching the field.
        if (!empty($_POST['anthropic_api_key'])) {
            $updates['anthropic_api_key'] = trim($_POST['anthropic_api_key']);
        }

        // Google, same rule: a blank field means "leave the key alone".
        if (!empty($_POST['google_api_key'])) {
            $updates['google_api_key'] = trim($_POST['google_api_key']);
        }
        if (isset($_POST['ai_provider'])) {
            $updates['ai_provider'] = $_POST['ai_provider'] === 'anthropic' ? 'anthropic' : 'google';
        }
        if (isset($_POST['google_model'])) {
            $updates['google_model'] = trim($_POST['google_model']);
        }

        // Forget why the last call failed.
        //
        // The stored reason is shown to admins as a banner and is only cleared by
        // a call that works. Switching provider, or pasting a new key, means the
        // old reason describes a setup that no longer exists — a yard that moved
        // to Gemini kept being told the Anthropic API was unreachable, which is
        // an account they do not have. Changing the settings is a statement that
        // the previous failure is no longer the question.
        $updates['carl_llm_last_error'] = '';

    } elseif ($activeTab === 'seo') {
        $updates = [
            'seo_default_title'       => trim($_POST['seo_default_title']       ?? ''),
            'seo_default_description' => trim($_POST['seo_default_description'] ?? ''),
            'seo_og_image_url'        => trim($_POST['seo_og_image_url']        ?? ''),
            // Google shows the DNS form (google-site-verification=TOKEN) and the meta
            // form (just TOKEN) on the same screen, and the two are easy to confuse.
            // Pasting the DNS form into a meta tag makes Google reject the page, so
            // the prefix and any stray quotes are stripped here rather than leaving
            // someone to work out why verification keeps failing.
            'seo_google_verification' => preg_replace(
                '/^\s*(?:<meta[^>]*content=)?[\x27"]*(?:google-site-verification[=:])?\s*|[\x27">\s]*$/i',
                '', (string)($_POST['seo_google_verification'] ?? '')
            ),
            'seo_ga_id'               => trim($_POST['seo_ga_id']               ?? ''),
            'seo_allow_indexing'      => isset($_POST['seo_allow_indexing']) ? '1' : '0',
            // Whatever was pasted -- a watch link, a share link, a Shorts
            // link -- is reduced to the id here, once, so the page never has
            // to guess what shape it is holding. Something that is not a
            // YouTube address at all is stored empty, and the site falls back
            // to the film it shipped with rather than showing a broken frame.
            'site_hero_video'         => youtubeId($_POST['site_hero_video'] ?? ''),
            'site_film_video'         => youtubeId($_POST['site_film_video'] ?? ''),
        ];
        foreach (['site_hero_video' => 'Hero film', 'site_film_video' => 'Brand film'] as $k => $label) {
            if (trim((string)($_POST[$k] ?? '')) !== '' && $updates[$k] === '') {
                $errors[] = $label . ': that does not look like a YouTube link.';
            }
        }
    }

    if (empty($errors)) {
        $uStmt = $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        foreach ($updates as $k => $v) { $uStmt->execute([$k, $v]); }
        $settings = array_merge($settings, $updates);
        setFlash('success', 'Settings saved.');
        redirect(BASE_URL . '/modules/settings/index.php?tab=' . $activeTab);
    }
}

// ── Role permissions matrix ───────────────────────────────────────────────
$roleMatrix = [
    'workshop_manager' => [
        'access' => ['cars','mechanics','drivers','assessments','jobs','parts_requests','issues','quick_assessments','inventory','lpo'],
        'write'  => ['jobs','assessments','mechanics','drivers','parts_requests','issues','quick_assessments'],
    ],
    'sales_person' => [
        'access' => ['cars','clients','service_bookings','quick_assessments','quotations','invoices','payments','sales'],
        'write'  => ['service_bookings','quick_assessments','clients','payments','sales'],
    ],
    'sales_officer' => [
        'access' => ['cars','clients','service_bookings','quotations','invoices','payments','quick_assessments','sales','reports'],
        'write'  => ['payments','quotations','invoices','clients','service_bookings','quick_assessments','sales'],
    ],
    'mechanic' => [
        'access' => ['jobs','assessments','parts_requests','issues','inventory'],
        'write'  => ['assessments','parts_requests'],
    ],
];
$matrixModules = [
    'cars'              => 'Vehicles',
    'intake'            => 'Intake / Arrivals',
    'assessments'       => 'Assessments',
    'jobs'              => 'Workshop Jobs',
    'inventory'         => 'Inventory',
    'parts_requests'    => 'Quote Requests',
    'lpo'               => 'LPO / Orders',
    'quotations'        => 'Quotations',
    'invoices'          => 'Invoices',
    'payments'          => 'Payments',
    'service_bookings'  => 'Service Bookings',
    'quick_assessments' => 'Quick Assessments',
    'clients'           => 'Clients',
    'sales'             => 'Car Sales',
    'issues'            => 'Issues',
    'mechanics'         => 'Mechanics',
    'drivers'           => 'Drivers',
    'reports'           => 'Reports',
    'suppliers'         => 'Suppliers',
];

include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h5 class="mb-1">System Settings</h5>
        <div class="text-muted small">Configure company information, integrations, and system defaults</div>
    </div>
    <a href="messaging.php" class="btn btn-sm btn-outline-primary">
        <i class="fa fa-comment-sms me-1"></i>Messaging &amp; Alerts
    </a>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger mb-3"><ul class="mb-0"><?php foreach ($errors as $er) echo '<li>'.e($er).'</li>'; ?></ul></div>
<?php endif; ?>

<!-- Tabs -->
<ul class="nav nav-tabs mb-4" id="settingsTabs" role="tablist">
    <?php
    $tabs = [
        'branding'     => ['fa-palette',           'Branding'],
        'appearance'   => ['fa-swatchbook',         'Appearance'],
        'documents'    => ['fa-file-lines',         'Documents'],
        'email'        => ['fa-envelope',           'Email'],
        'mailserver'   => ['fa-inbox',              'Staff mail'],
        'integrations' => ['fa-mobile-screen-button','Integrations'],
        'carl'         => ['fa-wand-magic-sparkles', 'Karl AI'],
        'seo'          => ['fa-magnifying-glass',   'SEO'],
        'permissions'  => ['fa-shield-halved',      'Permissions'],
        'system'       => ['fa-server',             'System'],
    ];
    foreach ($tabs as $tid => [$icon, $label]): ?>
    <li class="nav-item" role="presentation">
        <button class="nav-link <?= $activeTab === $tid ? 'active' : '' ?>"
                id="tab-<?= $tid ?>" data-bs-toggle="tab"
                data-bs-target="#pane-<?= $tid ?>" type="button" role="tab">
            <i class="fa <?= $icon ?> me-1"></i><?= $label ?>
        </button>
    </li>
    <?php endforeach; ?>
</ul>

<div class="tab-content">

<!-- ══ BRANDING ══════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade <?= $activeTab === 'branding' ? 'show active' : '' ?>" id="pane-branding" role="tabpanel">
<form method="POST" enctype="multipart/form-data">
<input type="hidden" name="action" value="save">
<input type="hidden" name="_tab" value="branding">
<div class="row g-4">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><i class="fa fa-building me-2"></i>Company Information</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label">Company Name <span class="text-danger">*</span></label>
                    <input type="text" name="company_name" class="form-control" required value="<?= e($settings['company_name'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Address</label>
                    <textarea name="company_address" class="form-control" rows="2"><?= e($settings['company_address'] ?? '') ?></textarea>
                    <div class="form-text">The registered address. It is printed on invoices,
                        quotations, job cards, payslips and every other document, and it is the
                        first address shown on the website.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Second showroom</label>
                    <textarea name="company_address_2" class="form-control" rows="2" placeholder="e.g. Westlands, Spring Valley"><?= e($settings['company_address_2'] ?? '') ?></textarea>
                    <div class="form-text">Shown under <strong>Visit Us</strong> in the website
                        footer and on the Contact page. It never appears on a printed document.
                        Leave it empty to show one address only.</div>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label">Phone</label>
                        <input type="text" name="company_phone" class="form-control" value="<?= e($settings['company_phone'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Email</label>
                        <input type="email" name="company_email" class="form-control" value="<?= e($settings['company_email'] ?? '') ?>">
                    </div>
                </div>
                <div class="mb-0">
                    <label class="form-label">KRA PIN Number</label>
                    <input type="text" name="company_pin" class="form-control" placeholder="P051234567X" value="<?= e($settings['company_pin'] ?? '') ?>">
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><i class="fa fa-image me-2"></i>Company Logo</div>
            <div class="card-body d-flex flex-column">
                <!-- Current logo preview -->
                <?php $__logoPrev = companyLogo(); ?>
                <div class="text-center mb-3">
                    <?php if ($__logoPrev['exists']): ?>
                    <img src="<?= e($__logoPrev['url']) ?>"
                         alt="Company Logo" style="max-height:100px;max-width:100%;object-fit:contain;border-radius:6px">
                    <?php else: ?>
                    <div class="d-flex align-items-center justify-content-center bg-light rounded"
                         style="height:100px;color:#94a3b8">
                        <div class="text-center">
                            <i class="fa fa-image fa-2x mb-1"></i>
                            <div class="small">No logo uploaded</div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="mb-3">
                    <label class="form-label small">Upload New Logo</label>
                    <input type="file" name="company_logo" class="form-control" accept="image/jpeg,image/png,image/webp,image/svg+xml">
                    <div class="form-text">JPG, PNG, WebP or SVG. Max 2 MB. Displays on documents and portal.</div>
                </div>
                <div class="mt-auto d-flex gap-2">
                    <button type="submit" form="logoUploadForm" class="btn btn-sm btn-outline-primary">
                        <i class="fa fa-upload me-1"></i>Upload
                    </button>
                    <?php if ($__logoPrev['exists']): ?>
                    <button type="submit" form="logoRemoveForm" class="btn btn-sm btn-outline-danger">
                        <i class="fa fa-trash me-1"></i>Remove
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card mt-4">
    <div class="card-header d-flex align-items-center gap-2">
        <i class="fa fa-user-lock text-primary" style="font-size:17px"></i>
        <span>Customer Portal</span>
        <span class="badge bg-<?= ($settings['client_portal_enabled'] ?? '1') === '1' ? 'success' : 'secondary' ?> ms-auto">
            <?= ($settings['client_portal_enabled'] ?? '1') === '1' ? 'Open' : 'Closed' ?>
        </span>
    </div>
    <div class="card-body">
        <div class="alert alert-info py-2 small mb-3">
            <i class="fa fa-info-circle me-1"></i>
            Buyers sign in on the same page as staff, with the email address you invoice
            them at. Nobody is let in on a typed address alone &mdash; a code goes to that
            address and has to come back, so only the person who can read the mailbox gets
            the account.
        </div>

        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" value="1"
                   name="client_portal_enabled" id="portalOpen"
                   <?= ($settings['client_portal_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
            <label class="form-check-label" for="portalOpen">
                <strong>Show the customer door</strong>
                <div class="text-muted small">
                    Off, and the sign-in page is staff only. Customers already signed in
                    are not thrown out, but nobody new can get in.
                </div>
            </label>
        </div>

        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" value="1"
                   name="client_portal_signup" id="portalSignup"
                   <?= ($settings['client_portal_signup'] ?? '1') === '1' ? 'checked' : '' ?>>
            <label class="form-check-label" for="portalSignup">
                <strong>Let new people open an account</strong>
                <div class="text-muted small">
                    Off, and only people already in your Clients list can set up access &mdash;
                    useful if you would rather your customer book held buyers only. Either way,
                    an existing customer can always claim their own record.
                </div>
            </label>
        </div>
    </div>
</div>

<div class="mt-4">
    <button type="submit" class="btn btn-primary px-5"><i class="fa fa-check me-2"></i>Save Company Info</button>
</div>
</form>

<!-- Separate forms for logo actions -->
<form id="logoUploadForm" method="POST" enctype="multipart/form-data" class="d-none">
    <input type="hidden" name="action" value="upload_logo">
    <input type="file" name="company_logo" id="logoFileHidden">
</form>
<form id="logoRemoveForm" method="POST">
    <input type="hidden" name="action" value="remove_logo">
</form>
<script>
document.querySelector('[form="logoUploadForm"]') && document.querySelector('[form="logoUploadForm"]').addEventListener('click', function(e) {
    e.preventDefault();
    var fileInput = document.querySelector('input[name="company_logo"][type="file"]');
    if (!fileInput || !fileInput.files.length) {
        alert('Please select a file first.');
        return;
    }
    var form = document.getElementById('logoUploadForm');
    var newInput = fileInput.cloneNode(true);
    newInput.id = 'logoFileTransfer';
    form.appendChild(newInput);
    // Copy the selected file
    var dt = new DataTransfer();
    dt.items.add(fileInput.files[0]);
    newInput.files = dt.files;
    form.submit();
});
</script>
</div><!-- /branding pane -->

<!-- ══ APPEARANCE ════════════════════════════════════════════════════════════ -->
<?php
$__ap      = uiAppearance();
$__apPhoto = uiBackgroundPhoto();
$__apOn    = getSetting('ui_glass', '1') === '1';
?>
<div class="tab-pane fade <?= $activeTab === 'appearance' ? 'show active' : '' ?>" id="pane-appearance" role="tabpanel">
<div class="row g-4">
    <div class="col-xl-8">
        <form method="POST" id="apForm">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="_tab" value="appearance">
            <div class="card">
                <div class="card-header d-flex align-items-center justify-content-between gap-3">
                    <span><i class="fa fa-layer-group me-2"></i>Glass interface</span>
                    <div class="form-check form-switch m-0">
                        <input class="form-check-input" type="checkbox" role="switch" id="apGlass" name="ui_glass" value="1" <?= $__apOn ? 'checked' : '' ?>>
                        <label class="form-check-label small fw-semibold" for="apGlass"><?= $__apOn ? 'On' : 'Off' ?></label>
                    </div>
                </div>
                <div class="card-body">
                    <p class="ap-lead">
                        Cards, menus, pop-ups and both bars become frosted glass over the background chosen here,
                        on every page and in every portal, for everybody. Each change shows on this page as you make it;
                        <b>Save</b> puts it in place for everyone.
                    </p>

                    <label class="form-label fw-semibold">Background</label>
                    <div class="ap-scenes" role="radiogroup" aria-label="Background">
                        <label class="ap-scene<?= $__apPhoto['url'] === '' ? ' is-empty' : '' ?>" id="apPhotoTile">
                            <input type="radio" name="ui_bg_preset" value="photo" <?= $__ap['scene'] === 'photo' ? 'checked' : '' ?> <?= $__apPhoto['url'] === '' ? 'disabled' : '' ?>>
                            <span class="ap-swatch ap-photo" <?= $__apPhoto['url'] !== '' ? 'style="background-image:url(\'' . e($__apPhoto['url']) . '\')"' : '' ?>>
                                <?php if ($__apPhoto['url'] === ''): ?><i class="fa fa-image"></i><?php endif; ?>
                            </span>
                            <b>Your picture</b>
                            <small><?= $__apPhoto['url'] === '' ? 'Upload one on the right' : 'Uploaded' ?></small>
                        </label>
                        <?php foreach (uiScenes() as $k => $lbl): ?>
                        <label class="ap-scene">
                            <input type="radio" name="ui_bg_preset" value="<?= e($k) ?>" <?= $__ap['scene'] === $k ? 'checked' : '' ?>>
                            <span class="ap-swatch" data-bg="<?= e($k) ?>"></span>
                            <b><?= e($lbl) ?></b>
                            <small><?= e(['aurora' => 'Blue, sky and emerald', 'showroom' => 'A lit gallery floor', 'midnight' => 'Deep blue and violet',
                                           'champagne' => 'Warm gold', 'plain' => 'No picture'][$k] ?? '') ?></small>
                        </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="ap-dials">
                        <div class="ap-dial">
                            <label for="apDim">Dim the background <output id="apDimOut"><?= (int)$__ap['dim'] ?>%</output></label>
                            <input type="range" class="form-range" id="apDim" name="ui_bg_dim" min="0" max="85" step="1" value="<?= (int)$__ap['dim'] ?>">
                            <small>Raise it if text is hard to read on a busy picture.</small>
                        </div>
                        <div class="ap-dial">
                            <label for="apAlpha">Glass opacity <output id="apAlphaOut"><?= (int)$__ap['alpha'] ?>%</output></label>
                            <input type="range" class="form-range" id="apAlpha" name="ui_glass_alpha" min="35" max="96" step="1" value="<?= (int)$__ap['alpha'] ?>">
                            <small>Lower shows more of the picture through the panes.</small>
                        </div>
                        <div class="ap-dial">
                            <label for="apBlur">Frost <output id="apBlurOut"><?= (int)$__ap['blur'] ?>px</output></label>
                            <input type="range" class="form-range" id="apBlur" name="ui_glass_blur" min="0" max="40" step="1" value="<?= (int)$__ap['blur'] ?>">
                            <small>How much the picture behind a pane is softened.</small>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-4">
                        <button type="button" class="btn btn-light btn-sm" id="apReset"><i class="fa fa-rotate-left me-1"></i>Back to the defaults</button>
                        <button type="submit" class="btn btn-primary"><i class="fa fa-check me-1"></i>Save appearance</button>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <div class="col-xl-4">
        <div class="card">
            <div class="card-header"><i class="fa fa-image me-2"></i>Your own picture</div>
            <div class="card-body">
                <div class="ap-upload-preview" id="apPreview"
                     <?= $__apPhoto['url'] !== '' ? 'style="background-image:url(\'' . e($__apPhoto['url']) . '\')"' : '' ?>>
                    <?php if ($__apPhoto['url'] === ''): ?>
                    <span><i class="fa fa-mountain-sun"></i>No picture yet</span>
                    <?php endif; ?>
                </div>
                <form method="POST" enctype="multipart/form-data" class="mt-3">
                    <input type="hidden" name="action" value="upload_bg">
                    <input type="file" name="ui_bg_image" id="apFile" class="form-control" accept="image/jpeg,image/png,image/webp" required>
                    <button type="submit" class="btn btn-primary w-100 mt-2"><i class="fa fa-upload me-1"></i>Upload and use it</button>
                </form>
                <?php if ($__apPhoto['url'] !== ''): ?>
                <form method="POST" class="mt-2" onsubmit="return confirm('Remove the background picture? The Aurora scene takes its place.')">
                    <input type="hidden" name="action" value="remove_bg">
                    <button type="submit" class="btn btn-outline-danger w-100"><i class="fa fa-trash me-1"></i>Remove the picture</button>
                </form>
                <?php endif; ?>
                <ul class="ap-tips">
                    <li>A wide landscape picture works best: 1920 pixels across or more, JPG, PNG or WebP, up to 12 MB.</li>
                    <li>Keep the subject away from the left edge, where the menu sits.</li>
                    <li>Pictures wider than 2560 pixels are brought down to that, so pages stay quick.</li>
                </ul>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var body  = document.body;
    var form  = document.getElementById('apForm');
    if (!form) return;
    var PHOTO = <?= json_encode($__apPhoto['url']) ?>;
    var glass = document.getElementById('apGlass');
    var dials = { apDim: ['--glass-dim', '%', 100], apAlpha: ['--glass-alpha', '%', 100], apBlur: ['--glass-blur', 'px', 0] };

    function setPhoto(url) {
        if (url) body.style.setProperty('--glass-photo', "url('" + url.replace(/'/g, '%27') + "')");
        else body.style.removeProperty('--glass-photo');
    }
    function scene(v) {
        body.setAttribute('data-bg', v === 'photo' ? (body.getAttribute('data-bg') || 'aurora') : v);
        setPhoto(v === 'photo' ? PHOTO : '');
    }
    glass.addEventListener('change', function () {
        body.classList.toggle('glass', glass.checked);
        glass.nextElementSibling.textContent = glass.checked ? 'On' : 'Off';
    });
    form.querySelectorAll('input[name="ui_bg_preset"]').forEach(function (r) {
        r.addEventListener('change', function () { if (r.checked) scene(r.value); });
    });
    Object.keys(dials).forEach(function (id) {
        var input = document.getElementById(id), d = dials[id];
        var out = document.getElementById(id + 'Out');
        input.addEventListener('input', function () {
            out.textContent = input.value + d[1];
            body.style.setProperty(d[0], d[2] ? (input.value / d[2]).toFixed(2) : input.value + 'px');
        });
    });
    document.getElementById('apReset').addEventListener('click', function () {
        [['apDim', 30], ['apAlpha', 70], ['apBlur', 20]].forEach(function (p) {
            var i = document.getElementById(p[0]);
            i.value = p[1];
            i.dispatchEvent(new Event('input'));
        });
        var a = form.querySelector('input[name="ui_bg_preset"][value="aurora"]');
        if (a) { a.checked = true; scene('aurora'); }
        if (!glass.checked) { glass.checked = true; glass.dispatchEvent(new Event('change')); }
    });

    // A picture chosen for upload is shown behind the page straight away, so
    // the dials can be set against it before it is even sent.
    var file = document.getElementById('apFile');
    if (file) file.addEventListener('change', function () {
        var f = file.files && file.files[0];
        if (!f || !/^image\//.test(f.type)) return;
        var url = URL.createObjectURL(f);
        var pv = document.getElementById('apPreview');
        pv.style.backgroundImage = "url('" + url + "')";
        pv.innerHTML = '';
        setPhoto(url);
        if (!body.classList.contains('glass')) { glass.checked = true; glass.dispatchEvent(new Event('change')); }
    });
}());
</script>
</div><!-- /appearance pane -->

<!-- ══ DOCUMENTS ═════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade <?= $activeTab === 'documents' ? 'show active' : '' ?>" id="pane-documents" role="tabpanel">
<form method="POST">
<input type="hidden" name="action" value="save">
<input type="hidden" name="_tab" value="documents">
<div class="row g-4">
    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-coins me-2"></i>Financial Settings</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-6">
                        <label class="form-label">Currency</label>
                        <select name="currency" class="form-select">
                            <?php foreach (['KES','USD','EUR','GBP','TZS','UGX'] as $cur): ?>
                            <option value="<?= $cur ?>" <?= ($settings['currency'] ?? 'KES')===$cur?'selected':'' ?>><?= $cur ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Default VAT (%)</label>
                        <div class="input-group">
                            <input type="number" name="vat_rate" class="form-control" min="0" max="100" step="0.01"
                                   value="<?= e($settings['vat_rate'] ?? '16') ?>">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-file-lines me-2"></i>Document Number Prefixes</div>
            <div class="card-body">
                <div class="row g-3">
                    <?php
                    $prefixFields = [
                        ['invoice_prefix',    'Invoice',          'INV'],
                        ['quotation_prefix',  'Quotation',        'QT'],
                        ['lpo_prefix',        'LPO',              'LPO'],
                        ['job_prefix',        'Job Card',         'JOB'],
                        ['booking_prefix',    'Service Booking',  'BK'],
                        ['payment_prefix',    'Payment',          'PAY'],
                        ['sale_prefix',       'Car Sale',         'SALE'],
                        ['issue_prefix',      'Issue',            'ISS'],
                        ['assessment_prefix', 'Assessment',       'ASS'],
                    ];
                    foreach ($prefixFields as [$key, $label, $def]):
                    ?>
                    <div class="col-4">
                        <label class="form-label small"><?= $label ?></label>
                        <div class="input-group input-group-sm">
                            <input type="text" name="<?= $key ?>" class="form-control font-monospace text-uppercase"
                                   placeholder="<?= $def ?>" value="<?= e($settings[$key] ?? $def) ?>">
                            <span class="input-group-text text-muted" style="font-size:10px">-0001</span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="alert alert-info mt-3 mb-0 py-2 small">
                    <i class="fa fa-info-circle me-1"></i>Prefix changes only affect <strong>new</strong> documents. Existing numbers are unchanged.
                </div>
            </div>
        </div>
    </div>
</div>
<button type="submit" class="btn btn-primary px-5"><i class="fa fa-check me-2"></i>Save Document Settings</button>
</form>
</div><!-- /documents pane -->

<!-- ══ EMAIL ═════════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade <?= $activeTab === 'email' ? 'show active' : '' ?>" id="pane-email" role="tabpanel">
<form method="POST">
<input type="hidden" name="action" value="save">
<input type="hidden" name="_tab" value="email">
<div class="row g-4">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="fa fa-envelope text-primary"></i>
                <span>SMTP Email Configuration</span>
                <?php $smtpOk = !empty($settings['smtp_host'] ?? ''); ?>
                <span class="badge bg-<?= $smtpOk ? 'success' : 'secondary' ?> ms-auto">
                    <?= $smtpOk ? 'Configured' : 'Not Configured' ?>
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-info py-2 small mb-4">
                    <i class="fa fa-info-circle me-1"></i>
                    Used for sending invoices, booking confirmations, and status updates.
                    Common hosts: <strong>smtp.gmail.com</strong> (port 587, TLS) or <strong>smtp.office365.com</strong>.
                </div>
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label">SMTP Host</label>
                        <input type="text" name="smtp_host" class="form-control" placeholder="smtp.gmail.com"
                               value="<?= e($settings['smtp_host'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Port</label>
                        <input type="number" name="smtp_port" class="form-control" placeholder="587"
                               value="<?= e($settings['smtp_port'] ?? '587') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Username / Email</label>
                        <input type="text" name="smtp_user" class="form-control" autocomplete="off"
                               placeholder="your@email.com" value="<?= e($settings['smtp_user'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Password / App Password</label>
                        <div class="input-group">
                            <input type="password" name="smtp_pass" id="smtpPassInput" class="form-control" autocomplete="new-password"
                                   placeholder="<?= $smtpOk ? '••••••• (unchanged if blank)' : 'Enter password' ?>">
                            <button type="button" class="btn btn-outline-secondary" onclick="var f=document.getElementById('smtpPassInput');f.type=f.type==='text'?'password':'text'">
                                <i class="fa fa-eye"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Encryption</label>
                        <select name="smtp_encryption" class="form-select">
                            <option value="tls" <?= ($settings['smtp_encryption'] ?? 'tls')==='tls'?'selected':'' ?>>TLS (Recommended)</option>
                            <option value="ssl" <?= ($settings['smtp_encryption'] ?? '')==='ssl'?'selected':'' ?>>SSL</option>
                            <option value="none" <?= ($settings['smtp_encryption'] ?? '')==='none'?'selected':'' ?>>None</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">From Email</label>
                        <input type="email" name="smtp_from_email" class="form-control"
                               placeholder="noreply@yourdomain.com" value="<?= e($settings['smtp_from_email'] ?? '') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">From Name</label>
                        <input type="text" name="smtp_from_name" class="form-control"
                               placeholder="<?= e($settings['company_name'] ?? 'Mascardi') ?>"
                               value="<?= e($settings['smtp_from_name'] ?? '') ?>">
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><i class="fa fa-paper-plane me-2"></i>Test Email</div>
            <div class="card-body">
                <p class="text-muted small">Send a test email to verify your SMTP settings are working correctly. Save settings first.</p>
                <div class="mb-3">
                    <label class="form-label small">Send test to</label>
                    <input type="email" id="testEmailAddr" class="form-control" placeholder="your@email.com">
                </div>
                <button type="button" class="btn btn-outline-primary w-100" id="sendTestEmail">
                    <i class="fa fa-paper-plane me-1"></i>Send Test Email
                </button>
                <div id="testEmailResult" class="mt-2 small"></div>
            </div>
        </div>
        <div class="card mt-3">
            <div class="card-header small fw-semibold">Quick Setup Guides</div>
            <div class="list-group list-group-flush" style="font-size:12.5px">
                <div class="list-group-item py-2">
                    <strong>Gmail:</strong> host <code>smtp.gmail.com</code>, port <code>587</code>, TLS.<br>
                    Use an <a href="https://myaccount.google.com/apppasswords" target="_blank">App Password</a>, not your regular password.
                </div>
                <div class="list-group-item py-2">
                    <strong>Outlook/Office 365:</strong> host <code>smtp.office365.com</code>, port <code>587</code>, TLS.
                </div>
                <div class="list-group-item py-2">
                    <strong>cPanel:</strong> host <code>mail.yourdomain.com</code>, port <code>465</code>, SSL.
                </div>
            </div>
        </div>
    </div>
</div>
<div class="mt-4">
    <button type="submit" class="btn btn-primary px-5"><i class="fa fa-check me-2"></i>Save Email Settings</button>
</div>
</form>
<script>
document.getElementById('sendTestEmail').addEventListener('click', function () {
    var addr = document.getElementById('testEmailAddr').value.trim();
    var res  = document.getElementById('testEmailResult');
    if (!addr) { res.innerHTML = '<span class="text-danger">Enter a recipient email.</span>'; return; }
    var btn = this;
    btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sending…';
    res.innerHTML = '';
    fetch('<?= BASE_URL ?>/modules/settings/test_email.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'to=' + encodeURIComponent(addr)
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false; btn.innerHTML = '<i class="fa fa-paper-plane me-1"></i>Send Test Email';
        res.innerHTML = d.ok
            ? '<span class="text-success"><i class="fa fa-check-circle me-1"></i>' + d.message + '</span>'
            : '<span class="text-danger"><i class="fa fa-exclamation-circle me-1"></i>' + d.error + '</span>';
    })
    .catch(() => {
        btn.disabled = false; btn.innerHTML = '<i class="fa fa-paper-plane me-1"></i>Send Test Email';
        res.innerHTML = '<span class="text-danger">Network error. Check the console.</span>';
    });
});
</script>
</div><!-- /email pane -->

<!-- ══ INTEGRATIONS ═══════════════════════════════════════════════════════════ -->
<div class="tab-pane fade <?= $activeTab === 'mailserver' ? 'show active' : '' ?>" id="pane-mailserver" role="tabpanel">
<form method="POST">
<input type="hidden" name="action" value="save">
<input type="hidden" name="_tab" value="mailserver">
<?php
require_once __DIR__ . '/../mail/_bootstrap.php';
mailMigrate($db);
$mailReady = trim((string)($settings['mail_imap_host'] ?? '')) !== ''
          && trim((string)($settings['mail_smtp_host'] ?? '')) !== '';
$connected = 0;
try { $connected = (int)$db->query("SELECT COUNT(*) FROM mail_accounts")->fetchColumn(); } catch (\Throwable $e) {}
?>
<div class="row g-4">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="fa fa-inbox text-primary"></i>
                <span>Staff mailboxes</span>
                <span class="badge bg-<?= $mailReady ? 'success' : 'secondary' ?> ms-auto">
                    <?= $mailReady ? 'Configured' : 'Not configured' ?>
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-info py-2 small mb-4">
                    <i class="fa fa-info-circle me-1"></i>
                    This lets each member of staff read and send <strong>their own</strong> company
                    email from inside the system. It is not the same as the SMTP settings on the
                    Email tab — those send invoices and alerts as the company. On cPanel both hosts
                    are usually <strong>mail.yourdomain.co.ke</strong>.
                </div>

                <div class="form-check form-switch mb-4">
                    <input class="form-check-input" type="checkbox" name="mail_enabled" id="mailEnabled"
                           <?= ($settings['mail_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="mailEnabled">Staff may connect their mailboxes</label>
                </div>

                <h6 class="small text-muted text-uppercase mb-2">Incoming — IMAP</h6>
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label">Host</label>
                        <input type="text" name="mail_imap_host" class="form-control"
                               value="<?= e($settings['mail_imap_host'] ?? '') ?>"
                               placeholder="mail.yourdomain.co.ke">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Port</label>
                        <input type="number" name="mail_imap_port" class="form-control"
                               value="<?= e($settings['mail_imap_port'] ?? '993') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Security</label>
                        <select name="mail_imap_security" class="form-select">
                            <?php foreach (['ssl' => 'SSL (993)', 'tls' => 'STARTTLS (143)', 'none' => 'None'] as $v => $l): ?>
                            <option value="<?= $v ?>" <?= ($settings['mail_imap_security'] ?? 'ssl') === $v ? 'selected' : '' ?>><?= $l ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <h6 class="small text-muted text-uppercase mb-2">Outgoing — SMTP</h6>
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label">Host</label>
                        <input type="text" name="mail_smtp_host" class="form-control"
                               value="<?= e($settings['mail_smtp_host'] ?? '') ?>"
                               placeholder="mail.yourdomain.co.ke">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Port</label>
                        <input type="number" name="mail_smtp_port" class="form-control"
                               value="<?= e($settings['mail_smtp_port'] ?? '465') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Security</label>
                        <select name="mail_smtp_security" class="form-select">
                            <?php foreach (['ssl' => 'SSL (465)', 'tls' => 'STARTTLS (587)', 'none' => 'None'] as $v => $l): ?>
                            <option value="<?= $v ?>" <?= ($settings['mail_smtp_security'] ?? 'ssl') === $v ? 'selected' : '' ?>><?= $l ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label">Largest attachment total</label>
                        <div class="input-group">
                            <input type="number" name="mail_max_attach_mb" class="form-control" min="1" max="50"
                                   value="<?= e($settings['mail_max_attach_mb'] ?? '20') ?>">
                            <span class="input-group-text">MB</span>
                        </div>
                        <div class="form-text">cPanel usually refuses above 50MB.</div>
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white text-end">
                <button class="btn btn-primary"><i class="fa fa-save me-1"></i>Save</button>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card">
            <div class="card-header fw-semibold">
                <i class="fa fa-shield-halved me-2 text-primary"></i>What you can and cannot see
            </div>
            <div class="card-body" style="font-size:13px">
                <p class="text-muted mb-2">
                    You set the server here. You cannot read anybody's mail through this system, and
                    neither can any other administrator — there is no screen that opens a colleague's
                    mailbox and no setting that turns one on.
                </p>
                <p class="text-muted mb-0">
                    If you genuinely need a colleague's mail, reset that mailbox's password in cPanel.
                    They will notice, which is the point.
                </p>
            </div>
        </div>
        <div class="card mt-3">
            <div class="card-body py-3 small text-muted">
                <i class="fa fa-user-group me-1"></i>
                <strong><?= (int)$connected ?></strong> member<?= $connected === 1 ? '' : 's' ?> of staff
                <?= $connected === 1 ? 'has' : 'have' ?> connected a mailbox.
                Each person connects their own under <a href="<?= BASE_URL ?>/modules/mail/setup.php">Mail → Mailbox settings</a>.
            </div>
        </div>
    </div>
</div>
</form>
</div>

<div class="tab-pane fade <?= $activeTab === 'integrations' ? 'show active' : '' ?>" id="pane-integrations" role="tabpanel">
<form method="POST">
<input type="hidden" name="action" value="save">
<input type="hidden" name="_tab" value="integrations">
<div class="card">
    <div class="card-header d-flex align-items-center gap-2">
        <i class="fa fa-mobile-screen-button text-success" style="font-size:18px"></i>
        <span>M-Pesa Integration (Daraja API)</span>
        <span class="badge bg-<?= ($settings['mpesa_consumer_key'] ?? '') ? 'success' : 'secondary' ?> ms-auto">
            <?= ($settings['mpesa_consumer_key'] ?? '') ? 'Configured' : 'Not Configured' ?>
        </span>
    </div>
    <div class="card-body">
        <div class="alert alert-info py-2 small mb-3">
            <i class="fa fa-info-circle me-1"></i>
            Register at <strong>developer.safaricom.co.ke</strong> to get credentials.
            The Callback URL must be a publicly accessible HTTPS address.
        </div>
        <div class="row g-3">
            <div class="col-md-3">
                <label class="form-label">Environment</label>
                <select name="mpesa_env" class="form-select">
                    <option value="sandbox"    <?= ($settings['mpesa_env']??'sandbox')==='sandbox'   ?'selected':'' ?>>Sandbox (Testing)</option>
                    <option value="production" <?= ($settings['mpesa_env']??'')==='production'?'selected':'' ?>>Production (Live)</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Shortcode (Paybill/Till)</label>
                <input type="text" name="mpesa_shortcode" class="form-control" placeholder="e.g. 174379"
                       value="<?= e($settings['mpesa_shortcode'] ?? '') ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">Consumer Key</label>
                <input type="text" name="mpesa_consumer_key" class="form-control font-monospace"
                       placeholder="From Daraja portal" value="<?= e($settings['mpesa_consumer_key'] ?? '') ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">Consumer Secret</label>
                <input type="password" name="mpesa_consumer_secret" class="form-control font-monospace"
                       placeholder="From Daraja portal" value="<?= e($settings['mpesa_consumer_secret'] ?? '') ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label">Lipa Na M-Pesa Passkey</label>
                <input type="password" name="mpesa_passkey" class="form-control font-monospace"
                       placeholder="From Daraja portal" value="<?= e($settings['mpesa_passkey'] ?? '') ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label">Callback URL <span class="text-danger">*</span></label>
                <input type="url" name="mpesa_callback_url" class="form-control"
                       placeholder="https://yourdomain.com/modules/payments/mpesa_callback.php"
                       value="<?= e($settings['mpesa_callback_url'] ?? '') ?>">
                <div class="form-text">Must be publicly accessible HTTPS.</div>
            </div>
        </div>
    </div>
</div>
<div class="mt-4">
    <button type="submit" class="btn btn-primary px-5"><i class="fa fa-check me-2"></i>Save Integration Settings</button>
</div>
</form>
</div><!-- /integrations pane -->

<!-- ══ CARL AI ══════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade <?= $activeTab === 'carl' ? 'show active' : '' ?>" id="pane-carl" role="tabpanel">
<form method="POST">
<input type="hidden" name="action" value="save">
<input type="hidden" name="_tab" value="carl">
<div class="row g-4">
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="fa fa-wand-magic-sparkles" style="color:#4285f4"></i>
                <span>Karl AI — Google AI Studio</span>
                <?php
                $gOk   = !empty($settings['google_api_key'] ?? '');
                $using = ($settings['ai_provider'] ?? 'google') === 'google';
                ?>
                <span class="badge bg-<?= $gOk ? ($using ? 'success' : 'secondary') : 'secondary' ?> ms-auto">
                    <?= $gOk ? ($using ? 'Active' : 'Configured, not in use') : 'Not Configured' ?>
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-info py-2 small mb-4">
                    <i class="fa fa-info-circle me-1"></i>
                    Karl works fully offline with no key at all — greetings, figures, the pipeline,
                    the workshop and every task still answer from your own data. A key adds free-form
                    conversation for questions her vocabulary does not cover. Google AI Studio has a
                    free tier that is generous enough for a business this size. Get a key at
                    <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener">aistudio.google.com/apikey</a>.
                </div>

                <div class="mb-3">
                    <label class="form-label">Which service should Karl use?</label>
                    <select name="ai_provider" class="form-select">
                        <option value="google" <?= $using ? 'selected' : '' ?>>Google AI Studio (Gemini)</option>
                        <option value="anthropic" <?= $using ? '' : 'selected' ?>>Anthropic (Claude)</option>
                    </select>
                    <div class="form-text">
                        Whichever you choose, Karl falls back to answering from your own data if the
                        service cannot be reached — she never stops working.
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">Google API Key</label>
                    <div class="input-group">
                        <span class="input-group-text font-monospace text-muted" style="font-size:11px">AIza…</span>
                        <input type="password" name="google_api_key" id="googleKeyInput" class="form-control font-monospace"
                               autocomplete="new-password"
                               placeholder="<?= $gOk ? '••••••• (unchanged if blank)' : 'Paste your API key here' ?>">
                        <button type="button" class="btn btn-outline-secondary"
                                onclick="var f=document.getElementById('googleKeyInput');f.type=f.type==='text'?'password':'text'">
                            <i class="fa fa-eye"></i>
                        </button>
                    </div>
                    <div class="form-text">Leave blank to keep the current key. Clear it by pasting a single space and saving.</div>
                </div>

                <div class="mb-0">
                    <label class="form-label">Gemini Model</label>
                    <?php $gm = $settings['google_model'] ?? 'gemini-2.5-flash'; ?>
                    <select name="google_model" class="form-select">
                        <?php foreach ([
                            'gemini-2.5-flash'      => 'Gemini 2.5 Flash — fast and cheap (recommended)',
                            'gemini-2.5-pro'        => 'Gemini 2.5 Pro — stronger reasoning, slower',
                            'gemini-2.0-flash'      => 'Gemini 2.0 Flash',
                            'gemini-2.0-flash-lite' => 'Gemini 2.0 Flash Lite — cheapest',
                            'gemini-1.5-flash'      => 'Gemini 1.5 Flash',
                            'gemini-1.5-pro'        => 'Gemini 1.5 Pro',
                        ] as $val => $label): ?>
                            <option value="<?= $val ?>" <?= $gm === $val ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">
                        Flash handles Karl's work well: her answers are grounded in figures the system
                        looks up, not open reasoning, so the stronger model buys little here.
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="fa fa-wand-magic-sparkles" style="background:linear-gradient(135deg,#a855f7,#7c3aed);-webkit-background-clip:text;-webkit-text-fill-color:transparent"></i>
                <span>Karl AI — Anthropic / Claude</span>
                <?php $carlOk = !empty($settings['anthropic_api_key'] ?? ''); ?>
                <span class="badge bg-<?= $carlOk ? 'success' : 'secondary' ?> ms-auto">
                    <?= $carlOk ? 'Active' : 'Not Configured' ?>
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-info py-2 small mb-4">
                    <i class="fa fa-info-circle me-1"></i>
                    Karl works fully offline with no key. Adding a Claude key enables natural-language
                    intent routing, conversational answers to any business question, and varied daily greetings.
                    Get a key at <a href="https://console.anthropic.com" target="_blank">console.anthropic.com</a>.
                </div>
                <div class="mb-3">
                    <label class="form-label">Anthropic API Key</label>
                    <div class="input-group">
                        <span class="input-group-text font-monospace text-muted" style="font-size:11px">sk-ant-…</span>
                        <input type="password" name="anthropic_api_key" id="anthropicKeyInput" class="form-control font-monospace"
                               autocomplete="new-password"
                               placeholder="<?= $carlOk ? '••••••• (unchanged if blank)' : 'Paste your API key here' ?>">
                        <button type="button" class="btn btn-outline-secondary"
                                onclick="var f=document.getElementById('anthropicKeyInput');f.type=f.type==='text'?'password':'text'">
                            <i class="fa fa-eye"></i>
                        </button>
                    </div>
                    <div class="form-text">Leave blank to keep the current key. Clear it by pasting a single space and saving.</div>
                </div>
                <div class="mb-0">
                    <label class="form-label">Claude Model</label>
                    <select name="anthropic_model" class="form-select">
                        <?php
                        $models = [
                            'claude-3-5-haiku-20241022'  => 'claude-3-5-haiku — Fastest, lowest cost (recommended for chat)',
                            'claude-3-5-sonnet-20241022' => 'claude-3-5-sonnet — More capable, slightly slower',
                            'claude-sonnet-4-5'          => 'claude-sonnet-4-5 — Latest Sonnet',
                            'claude-opus-4-5'            => 'claude-opus-4-5 — Most capable (highest cost)',
                        ];
                        foreach ($models as $val => $label):
                        ?>
                        <option value="<?= $val ?>" <?= ($settings['anthropic_model'] ?? 'claude-3-5-haiku-20241022') === $val ? 'selected' : '' ?>>
                            <?= e($label) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Haiku is the fastest model and is ideal for real-time chat. Switch to Sonnet for more nuanced answers.</div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header"><i class="fa fa-circle-info me-2"></i>How Karl uses Claude</div>
            <div class="list-group list-group-flush" style="font-size:12.5px">
                <div class="list-group-item py-3">
                    <div class="fw-semibold mb-1"><i class="fa fa-route me-1 text-purple"></i>Intent routing</div>
                    Karl uses Claude to understand natural questions she wouldn't otherwise match — like
                    <em>"anything slipping?"</em> or <em>"how's business looking?"</em>
                </div>
                <div class="list-group-item py-3">
                    <div class="fw-semibold mb-1"><i class="fa fa-comments me-1 text-purple"></i>Conversational answers</div>
                    Questions that don't match any skill get a real, data-backed answer instead of
                    <em>"I did not catch that."</em>
                </div>
                <div class="list-group-item py-3">
                    <div class="fw-semibold mb-1"><i class="fa fa-sun me-1 text-purple"></i>Personalised greetings</div>
                    Each morning Karl's opening message is freshly written — varied, warm, and based on
                    the live state of your business.
                </div>
                <div class="list-group-item py-3">
                    <div class="fw-semibold mb-1"><i class="fa fa-shield-halved me-1 text-success"></i>Always safe</div>
                    Claude only receives the figures Karl already has. It cannot browse, cannot write to
                    the database, and cannot invent a number. If it is unavailable, Karl works offline as before.
                </div>
            </div>
        </div>
    </div>
</div>
<div class="mt-4">
    <button type="submit" class="btn btn-primary px-5"><i class="fa fa-check me-2"></i>Save Karl AI Settings</button>
    <?php if ($carlOk): ?>
    <a href="#" class="btn btn-outline-secondary ms-2" id="clearCarlKey"
       onclick="document.getElementById('anthropicKeyInput').type='text';
                document.getElementById('anthropicKeyInput').value=' ';
                this.closest('form').submit(); return false;">
        <i class="fa fa-trash me-1"></i>Remove API Key
    </a>
    <?php endif; ?>
</div>
</form>
</div><!-- /carl pane -->

<!-- ══ SEO ═══════════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade <?= $activeTab === 'seo' ? 'show active' : '' ?>" id="pane-seo" role="tabpanel">
<form method="POST">
<input type="hidden" name="action" value="save">
<input type="hidden" name="_tab" value="seo">
<div class="row g-4">
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-globe me-2"></i>Default Website Meta Tags</div>
            <div class="card-body">
                <div class="alert alert-info py-2 small mb-3">
                    <i class="fa fa-info-circle me-1"></i>
                    Used as the fallback title/description for pages that don't set their own
                    (e.g. the homepage). Each vehicle can still override these on its own Add/Edit page.
                </div>
                <div class="mb-3">
                    <label class="form-label">Default Meta Title <small class="text-muted">(~60 characters)</small></label>
                    <input type="text" name="seo_default_title" id="seoTitleInput" class="form-control" maxlength="255"
                           value="<?= e($settings['seo_default_title'] ?? '') ?>"
                           placeholder="<?= e(($settings['company_name'] ?? 'Mascardi Showroom') . ' — Quality Imported Vehicles in Kenya') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Default Meta Description <small class="text-muted">(~160 characters)</small></label>
                    <textarea name="seo_default_description" id="seoDescInput" class="form-control" rows="2" maxlength="500"
                              placeholder="Browse quality vehicles at Mascardi Showroom. Transparent pricing, flexible financing."><?= e($settings['seo_default_description'] ?? '') ?></textarea>
                </div>
                <div class="mb-0">
                    <label class="form-label">Default Social Share Image (OG Image) <small class="text-muted">(absolute URL)</small></label>
                    <input type="url" name="seo_og_image_url" class="form-control"
                           value="<?= e($settings['seo_og_image_url'] ?? '') ?>" placeholder="https://yourdomain.com/assets/images/og-default.jpg">
                    <div class="form-text">Shown when the homepage or a page without its own image is shared on Facebook/WhatsApp/Twitter.</div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-film me-2"></i>Website Films</div>
            <div class="card-body">
                <div class="alert alert-info py-2 small mb-3">
                    <i class="fa fa-info-circle me-1"></i>
                    Paste the YouTube link — the address bar, the Share button, a Shorts link,
                    any of them. Leave a box empty to keep the film the site ships with.
                </div>
                <div class="mb-3">
                    <label class="form-label">Hero Film <small class="text-muted">(the top of the homepage)</small></label>
                    <input type="text" name="site_hero_video" class="form-control"
                           value="<?= e($settings['site_hero_video'] ?? '') ?>"
                           placeholder="https://www.youtube.com/watch?v=...">
                    <div class="form-text">
                        Shot wide, please: it is cropped to fill the screen on a computer, and
                        shown whole on a phone.
                    </div>
                </div>
                <div class="mb-0">
                    <label class="form-label">Brand Film <small class="text-muted">(the band further down)</small></label>
                    <input type="text" name="site_film_video" class="form-control"
                           value="<?= e($settings['site_film_video'] ?? '') ?>"
                           placeholder="https://www.youtube.com/watch?v=...">
                </div>
            </div>
        </div>

        <?php
        /* The banner has its own page -- a page picker, five uploads and a
           link apiece is more than a card, and it saves on its own rather
           than riding on this form's Save. What is here is its state and the
           way in. */
        $__bnSlides = 0;
        try { $__bnSlides = (int) $db->query("SELECT COUNT(*) FROM site_banner_slides")->fetchColumn(); }
        catch (\Throwable $__e) { $__bnSlides = 0; }
        $__bnOn    = ($settings['banner_enabled'] ?? '0') === '1';
        $__bnPages = array_filter(array_map('trim', explode(',', (string)($settings['banner_pages'] ?? ''))));
        $__bnLive  = $__bnOn && $__bnSlides > 0 && $__bnPages;
        ?>
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-rectangle-ad me-2"></i>Pop-up Banner</div>
            <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>
                    <div class="mb-1">
                        <?php if ($__bnLive): ?>
                            <span class="badge bg-success">Showing</span>
                            <span class="ms-1 small text-muted">
                                <?= (int)$__bnSlides ?> image<?= $__bnSlides === 1 ? '' : 's' ?>
                                on <?= count($__bnPages) ?> page<?= count($__bnPages) === 1 ? '' : 's' ?>
                            </span>
                        <?php elseif ($__bnOn && !$__bnSlides): ?>
                            <span class="badge bg-warning text-dark">On, but empty</span>
                            <span class="ms-1 small text-muted">no images, so nothing is shown</span>
                        <?php elseif ($__bnOn && !$__bnPages): ?>
                            <span class="badge bg-warning text-dark">On, but nowhere</span>
                            <span class="ms-1 small text-muted">no pages chosen</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">Off</span>
                            <span class="ms-1 small text-muted">nothing is shown on the website</span>
                        <?php endif; ?>
                    </div>
                    <div class="text-muted small mb-0">
                        Up to five images in a carousel, each with its own link, shown once over
                        the pages you choose.
                    </div>
                </div>
                <a class="btn btn-outline-primary" href="<?= BASE_URL ?>/modules/settings/banner.php">
                    <i class="fa fa-sliders me-1"></i>Manage banner
                </a>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><i class="fa fa-chart-line me-2"></i>Search Console &amp; Analytics</div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Google Search Console Verification Code</label>
                        <input type="text" name="seo_google_verification" class="form-control font-monospace"
                               value="<?= e($settings['seo_google_verification'] ?? '') ?>" placeholder="e.g. AbCdEf123...">
                        <div class="form-text">The "content" value from the meta tag Google gives you when verifying ownership.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Google Analytics (GA4) Measurement ID</label>
                        <input type="text" name="seo_ga_id" class="form-control font-monospace"
                               value="<?= e($settings['seo_ga_id'] ?? '') ?>" placeholder="G-XXXXXXXXXX">
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input type="checkbox" name="seo_allow_indexing" id="seoAllowIndexChk" class="form-check-input"
                                   value="1" <?= ($settings['seo_allow_indexing'] ?? '1') === '1' ? 'checked' : '' ?>>
                            <label class="form-check-label fw-semibold" for="seoAllowIndexChk">
                                Allow search engines to index this website
                                <div class="text-muted fw-normal" style="font-size:11.5px">
                                    Uncheck only while the site is under construction or on a staging domain — this blocks the whole site from Google.
                                </div>
                            </label>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card">
            <div class="card-header"><i class="fa fa-eye me-2"></i>Google Search Result Preview</div>
            <div class="card-body">
                <div id="serpPreview" style="padding:16px 20px;border:1px solid #e2e8f0;border-radius:8px;background:#fff;font-family:arial,sans-serif">
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <div style="width:22px;height:22px;border-radius:50%;background:#e2e8f0;flex-shrink:0"></div>
                        <div>
                            <div id="serpSite" style="font-size:13px;color:#202124;line-height:1.3"><?= e($settings['company_name'] ?? 'Mascardi Showroom') ?></div>
                            <div id="serpUrl" style="font-size:12px;color:#4d5156;line-height:1.3"><?= e(rtrim(BASE_URL, '/')) ?>/showroom/</div>
                        </div>
                    </div>
                    <div id="serpTitle" style="font-size:19px;line-height:1.3;color:#1a0dab;margin:2px 0 3px"></div>
                    <div id="serpDesc" style="font-size:13.5px;line-height:1.5;color:#4d5156"></div>
                </div>
                <div class="form-text mt-2">This is how your homepage may appear in Google search results.</div>
            </div>
        </div>
    </div>
</div>
<div class="mt-4">
    <button type="submit" class="btn btn-primary px-5"><i class="fa fa-check me-2"></i>Save SEO Settings</button>
</div>
</form>
<script>
(function () {
    var titleEl = document.getElementById('seoTitleInput');
    var descEl  = document.getElementById('seoDescInput');
    var fallbackTitle = <?= json_encode(($settings['company_name'] ?? 'Mascardi Showroom') . ' — Quality Imported Vehicles in Kenya') ?>;
    var fallbackDesc  = <?= json_encode('Browse quality vehicles at ' . ($settings['company_name'] ?? 'Mascardi Showroom') . '. Transparent pricing, flexible financing.') ?>;
    function render() {
        var title = titleEl.value.trim() || fallbackTitle;
        var desc  = descEl.value.trim()  || fallbackDesc;
        document.getElementById('serpTitle').textContent = title.length > 60 ? title.slice(0, 57) + '…' : title;
        document.getElementById('serpDesc').textContent  = desc.length > 160 ? desc.slice(0, 157) + '…' : desc;
    }
    titleEl.addEventListener('input', render);
    descEl.addEventListener('input', render);
    render();
}());
</script>
</div><!-- /seo pane -->

<!-- ══ PERMISSIONS ════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade <?= $activeTab === 'permissions' ? 'show active' : '' ?>" id="pane-permissions" role="tabpanel">
        <?php
        $__otpOn   = ($settings['otp_enabled'] ?? '0') === '1';
        $__otpBoot = ($settings['otp_bootstrap_enabled'] ?? '1') === '1'
                     && ($settings['otp_bootstrap_hash'] ?? '') !== '';
        ?>
        <div class="card mb-4">
            <div class="card-header"><i class="fa fa-shield-halved me-2"></i>Sign-in Codes</div>
            <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>
                    <div class="mb-1">
                        <?php if ($__otpOn): ?>
                            <span class="badge bg-success">On</span>
                            <?php if ($__otpBoot): ?>
                                <span class="badge bg-danger ms-1">setup code still on</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="badge bg-secondary">Off</span>
                            <span class="ms-1 small text-muted">a password is all anybody needs</span>
                        <?php endif; ?>
                    </div>
                    <div class="text-muted small mb-0">
                        A one-time code by email, SMS or WhatsApp after the password, so a stolen
                        password is not a stolen account.
                    </div>
                </div>
                <a class="btn btn-outline-primary" href="<?= BASE_URL ?>/modules/settings/otp.php">
                    <i class="fa fa-sliders me-1"></i>Manage codes
                </a>
            </div>
        </div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="fa fa-shield-halved me-2"></i>Default Role Permissions</span>
        <a href="<?= BASE_URL ?>/modules/users/index.php" class="btn btn-xs btn-outline-primary">Manage Users</a>
    </div>
    <div class="card-body p-0">
        <div class="alert alert-info mx-3 mt-3 mb-0 py-2 small">
            <i class="fa fa-info-circle me-1"></i>
            These are the default permissions assigned when creating a new user. Individual permissions can be customised per user.
            <strong>Admin</strong> always has full unrestricted access.
        </div>
        <div class="table-responsive">
        <table class="table table-sm table-bordered mb-0 mt-3" style="font-size:12.5px">
            <thead class="table-dark">
                <tr>
                    <th class="ps-3" style="width:180px">Module</th>
                    <th class="text-center">Admin</th>
                    <th class="text-center">Workshop Mgr</th>
                    <th class="text-center">Sales Officer</th>
                    <th class="text-center">Sales Person</th>
                    <th class="text-center">Mechanic</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($matrixModules as $mod => $label): ?>
                <tr>
                    <td class="ps-3 fw-medium"><?= $label ?></td>
                    <?php
                    // Admin
                    echo '<td class="text-center"><span class="badge bg-success">Full</span></td>';
                    // Other roles
                    $roleKeys = ['workshop_manager','sales_officer','sales_person','mechanic'];
                    foreach ($roleKeys as $rk):
                        $canWrite  = in_array($mod, $roleMatrix[$rk]['write']  ?? []);
                        $canAccess = in_array($mod, $roleMatrix[$rk]['access'] ?? []);
                        if ($canWrite):
                    ?>
                    <td class="text-center"><span class="badge bg-warning text-dark">Read &amp; Write</span></td>
                    <?php elseif ($canAccess): ?>
                    <td class="text-center"><span class="badge bg-info text-dark">Read</span></td>
                    <?php else: ?>
                    <td class="text-center text-muted">—</td>
                    <?php endif; endforeach; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <div class="px-3 pb-3 pt-2">
            <div class="d-flex gap-3 flex-wrap" style="font-size:12px">
                <span><span class="badge bg-success me-1">Full</span>Access + Write</span>
                <span><span class="badge bg-warning text-dark me-1">Read &amp; Write</span>Can view and modify</span>
                <span><span class="badge bg-info text-dark me-1">Read</span>View only</span>
                <span class="text-muted">— No access</span>
            </div>
        </div>
    </div>
</div>
</div><!-- /permissions pane -->

<!-- ══ SYSTEM ═════════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade <?= $activeTab === 'system' ? 'show active' : '' ?>" id="pane-system" role="tabpanel">
<div class="row g-4">
    <!-- Backup -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="fa fa-database me-2"></i>Database Backup</div>
            <div class="card-body d-flex flex-column">
                <p class="text-muted small">
                    Create a full database backup. Backups are stored in <code>/backups/</code>
                    and auto-cleaned after 30 days. Schedule <code>scripts/backup.bat</code>
                    in Windows Task Scheduler for daily automated backups.
                </p>
                <div class="mt-auto d-flex gap-2 flex-wrap">
                    <a href="<?= BASE_URL ?>/scripts/backup.php" class="btn btn-outline-primary">
                        <i class="fa fa-download me-1"></i>Create Backup Now
                    </a>
                    <a href="<?= BASE_URL ?>/scripts/backup.php?download=1" class="btn btn-outline-secondary">
                        <i class="fa fa-file-arrow-down me-1"></i>Download Latest
                    </a>
                </div>
            </div>
        </div>
    </div>
    <!-- Picture sizes -->
    <div class="col-12">
        <?php
        /* Whether the gallery is actually being served the small copies.
           Without this the answer is invisible: a photograph with no display
           sizes is still shown, just at full weight, so nothing looks broken
           while every phone downloads a megabyte per picture. It went
           unnoticed here until somebody asked why the site was slow. */
        require_once BASE_PATH . '/includes/images.php';
        $__picDir  = BASE_PATH . '/uploads/cars';
        $__masters = glob($__picDir . '/*.{jpg,jpeg,png}', GLOB_BRACE) ?: [];
        $__done = 0; $__mBytes = 0; $__dBytes = 0;
        foreach ($__masters as $__m) {
            $__mBytes += @filesize($__m) ?: 0;
            $__v = imgVariantPath('cars', basename($__m), 960, false);
            if (is_file($__v)) { $__done++; $__dBytes += @filesize($__v) ?: 0; }
        }
        $__total   = count($__masters);
        $__missing = $__total - $__done;
        $__engine  = imgEngine();
        $__pc      = $__total ? (int) round($__done * 100 / $__total) : 100;
        $__saving  = ($__mBytes && $__dBytes && $__done)
                   ? (int) round(100 - (($__dBytes / $__done) * 100 / ($__mBytes / max(1, $__total))))
                   : 0;
        ?>
        <div class="card mb-4">
            <div class="card-header d-flex align-items-center justify-content-between">
                <span><i class="fa fa-images me-2"></i>Picture sizes</span>
                <?php if ($__engine === 'none'): ?>
                    <span class="badge bg-danger">No image library</span>
                <?php elseif ($__missing > 0): ?>
                    <span class="badge bg-warning text-dark"><?= (int)$__missing ?> without</span>
                <?php else: ?>
                    <span class="badge bg-success">All built</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($__engine === 'none'): ?>
                <div class="alert alert-danger py-2 small">
                    <i class="fa fa-circle-exclamation me-1"></i>
                    <strong>This server has neither GD nor Imagick.</strong> No display sizes can be
                    made, so every phone downloads the full-size photograph &mdash; around
                    <?= $__total ? number_format($__mBytes / $__total / 1024) : 0 ?>&nbsp;KB each
                    instead of about 100&nbsp;KB. Ask the host to enable the <code>gd</code>
                    extension; nothing else here needs to change.
                </div>
                <?php else: ?>
                <div class="row g-3 align-items-center">
                    <div class="col-md-7">
                        <div class="progress mb-2" style="height:8px">
                            <div class="progress-bar <?= $__missing ? 'bg-warning' : 'bg-success' ?>"
                                 style="width:<?= (int)$__pc ?>%"></div>
                        </div>
                        <div class="small text-muted">
                            <strong><?= (int)$__done ?></strong> of <strong><?= (int)$__total ?></strong>
                            photographs have the small copies a browser picks from
                            <?php if ($__saving > 0): ?>
                                &mdash; those are about <strong><?= (int)$__saving ?>% lighter</strong>
                                than the full-size picture.
                            <?php endif; ?>
                            <?php if ($__missing > 0): ?>
                                <br><span class="text-warning">
                                <i class="fa fa-triangle-exclamation me-1"></i>
                                <?= (int)$__missing ?> still send the full-size file to every visitor.</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-5 text-md-end">
                        <a href="<?= BASE_URL ?>/scripts/build_image_sizes.php?check=1"
                           class="btn btn-sm btn-outline-secondary mb-1">
                            <i class="fa fa-magnifying-glass me-1"></i>Check
                        </a>
                        <a href="<?= BASE_URL ?>/scripts/build_image_sizes.php"
                           class="btn btn-sm btn-primary mb-1">
                            <i class="fa fa-wand-magic-sparkles me-1"></i>Build missing sizes
                        </a>
                    </div>
                </div>
                <div class="form-text mt-2 mb-0">
                    Built automatically when a photograph is uploaded. This is for the ones that
                    came before, or that were missed while the server had no image library.
                    Running it again is safe &mdash; nothing already built is touched.
                    <br>To keep it building by itself, add this to cron (cPanel &rarr; Cron Jobs),
                    once a night:
                    <code class="user-select-all d-inline-block mt-1">0 2 * * * cd <?= e(BASE_PATH) ?> &amp;&amp; php scripts/build_image_sizes.php &gt;/dev/null 2&gt;&amp;1</code>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- System Info -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><i class="fa fa-circle-info me-2"></i>System Information</div>
            <div class="card-body p-0">
                <?php
                $sysInfo = [
                    'PHP Version'       => PHP_VERSION,
                    'PHP SAPI'          => PHP_SAPI,
                    'OS'                => PHP_OS,
                    'Server Software'   => $_SERVER['SERVER_SOFTWARE'] ?? 'N/A',
                    'Document Root'     => BASE_PATH,
                    'Max Upload Size'   => ini_get('upload_max_filesize'),
                    'Max POST Size'     => ini_get('post_max_size'),
                    'Memory Limit'      => ini_get('memory_limit'),
                    'Max Exec Time'     => ini_get('max_execution_time') . 's',
                ];
                try {
                    $ver = $db->query("SELECT VERSION()")->fetchColumn();
                    $sysInfo['MySQL Version'] = $ver;
                    $cnt = $db->query("SELECT COUNT(*) FROM cars")->fetchColumn();
                    $sysInfo['Total Cars'] = number_format($cnt);
                    $ucnt = $db->query("SELECT COUNT(*) FROM users WHERE status='active'")->fetchColumn();
                    $sysInfo['Active Users'] = $ucnt;
                } catch (\Throwable $e) {}
                ?>
                <table class="table table-sm mb-0" style="font-size:12.5px">
                    <?php foreach ($sysInfo as $label => $val): ?>
                    <tr>
                        <td class="ps-3 text-muted" style="width:45%"><?= $label ?></td>
                        <td class="fw-medium"><code style="font-size:12px"><?= e($val) ?></code></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        </div>
    </div>
    <!-- Quick Links -->
    <div class="col-12">
        <div class="card">
            <div class="card-header"><i class="fa fa-link me-2"></i>Quick Administration Links</div>
            <div class="card-body">
                <div class="row g-3">
                    <?php
                    $adminLinks = [
                        ['modules/users/index.php',     'fa-users-gear', '#dbeafe', '#2563eb', 'Manage Users'],
                        ['modules/inventory/index.php', 'fa-boxes-stacked','#dcfce7','#16a34a','Inventory'],
                        ['modules/suppliers/index.php', 'fa-truck',      '#fef3c7', '#d97706', 'Suppliers'],
                        ['modules/audit/index.php',     'fa-clock-rotate-left','#f3e8ff','#7c3aed','Audit Log'],
                        ['modules/reports/index.php',   'fa-chart-bar',  '#fff7ed', '#ea580c', 'Reports'],
                        ['modules/locations/index.php', 'fa-location-dot','#fef2f2','#dc2626', 'Locations'],
                        ['modules/email_logs/index.php','fa-envelope-open-text','#f0fdf4','#15803d','Email Logs'],
                    ];
                    foreach ($adminLinks as [$path, $icon, $bg, $clr, $lbl]):
                    ?>
                    <div class="col-6 col-md-2">
                        <a href="<?= BASE_URL ?>/<?= $path ?>" class="quick-action-card">
                            <div class="qa-icon" style="background:<?= $bg ?>;color:<?= $clr ?>;font-size:20px"><i class="fa <?= $icon ?>"></i></div>
                            <span><?= $lbl ?></span>
                        </a>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>
</div><!-- /system pane -->

</div><!-- /tab-content -->

<?php include __DIR__ . '/../../includes/footer.php'; ?>
