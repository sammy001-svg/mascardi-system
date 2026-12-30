<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/auth.php';

// ── CSRF helpers ─────────────────────────────────────────────
function csrfToken(): string {
    return $_SESSION['csrf_token'] ?? '';
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrfToken() . '">';
}

/**
 * Whether the thing that made this request wants JSON back.
 *
 * A page gets a page. A script that asked for JSON gets JSON — because it will
 * call .json() on whatever comes back, and a refusal served as HTML throws
 * inside the parser, where the caller sees only "unexpected token <" and tells
 * the user something generic. That is how an explanation written to be helpful
 * ends up as "Failed to save. Please try again."
 */
function _wantsJson(): bool {
    $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    $ctype  = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    return str_contains(strtolower($ctype), 'application/json')
        || str_contains(strtolower($accept), 'application/json')
        || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
}

/**
 * The page both refusals end on — or the JSON, for a caller that asked for it.
 */
function _csrfStop(string $heading, string $message, string $hint = ''): void {
    http_response_code(403);

    if (_wantsJson()) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        die(json_encode(['error' => $heading . ' — ' . $message
                                  . ($hint !== '' ? ' ' . $hint : ''),
                         'reason' => $heading]));
    }

    $h = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
    $m = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $x = $hint === '' ? '' : '<p class="text-muted small">'
       . htmlspecialchars($hint, ENT_QUOTES, 'UTF-8') . '</p>';
    die('<!DOCTYPE html><html><head><title>Request Rejected</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>body{display:flex;align-items:center;justify-content:center;min-height:100vh;background:#f8fafc}
    .card{max-width:470px;width:100%;padding:2rem;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.1);text-align:center}</style>
    </head><body><div class="card">
    <h4>' . $h . '</h4>
    <p class="text-muted">' . $m . '</p>' . $x . '
    <a href="javascript:history.back()" class="btn btn-primary">Go Back</a>
    </div></body></html>');
}

/** Shorthand like 25M as a number of bytes. */
function iniBytes(string $v): int {
    $v = trim($v);
    if ($v === '') return 0;
    $n = (float)$v;
    switch (strtolower(substr($v, -1))) {
        case 'g': $n *= 1024; // fall through
        case 'm': $n *= 1024; // fall through
        case 'k': $n *= 1024;
    }
    return (int)$n;
}

function verifyCsrf(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;

    /*
     * A request larger than post_max_size is answered by PHP throwing the
     * whole body away -- $_POST and $_FILES both -- and saying nothing. The
     * token goes with it, so an upload that was simply too big used to arrive
     * here indistinguishable from a forged request, and the person was told
     * their session had expired. They would sign in again and try the same
     * upload, because nothing had told them the size was the problem.
     *
     * A POST that declares a length but arrives with nothing in it is that
     * case and no other: a genuine empty POST declares no length, and a
     * forged one still carries its fields.
     */
    /*
     * ...but only for a body PHP would have unpacked into $_POST in the first
     * place. It fills $_POST from form-urlencoded and multipart bodies and
     * from nothing else, so a JSON request arrives here with a content length
     * and an empty $_POST every single time, by design — and was being told
     * its 88 bytes were too large for a 25MB limit. That answer came back as
     * HTML, the caller's .json() choked on it, and the stock take, and Karl,
     * and anything else that posts JSON, failed with whatever generic message
     * its catch block happened to carry.
     */
    $ctype = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    $isFormBody = $ctype === '' 
        || str_contains($ctype, 'application/x-www-form-urlencoded')
        || str_contains($ctype, 'multipart/form-data');

    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > 0 && $isFormBody && empty($_POST) && empty($_FILES)) {
        $max = (string)ini_get('post_max_size');
        _csrfStop(
            'That upload was too large',
            'The server takes up to ' . $max . 'B in one request and this was about '
            . number_format($len / 1048576, 1) . ' MB, so none of it arrived.',
            'You are still signed in and nothing was saved. Send the photos in smaller '
            . 'batches and they will go through.'
        );
    }

    $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token === '' && str_contains($ctype, 'application/json')) {
        // A JSON caller that cannot set headers can send it in the body. The
        // stream is re-readable for non-multipart requests, so the endpoint
        // still gets its own copy afterwards.
        $raw = file_get_contents('php://input');
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($body) && isset($body['csrf_token']) && is_string($body['csrf_token'])) {
            $token = $body['csrf_token'];
        }
    }
    if (!$token || !hash_equals(csrfToken(), $token)) {
        _csrfStop('Security Check Failed',
            'Your session may have expired. Please go back and try again.');
    }
}


// ── Sanitize output ──────────────────────────────────────
/**
 * HTML-escape for output.
 *
 * Accepts null. The strict `string` hint used to throw
 *   TypeError: e(): Argument #1 ($val) must be of type string, null given
 * on any nullable column rendered without a `?? ''` guard — a single NULL in
 * one row was enough to take a whole page down with a 500. Optional columns are
 * common (email, phone, notes…), so tolerating null here removes an entire
 * class of avoidable crash rather than requiring every call site to remember.
 */
function e(?string $val): string {
    return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
}

// ── Format currency ──────────────────────────────────────
function money(float $amount): string {
    return 'KES ' . number_format($amount, 2);
}

// ── Format date ──────────────────────────────────────────
function fmtDate(?string $date, string $format = 'd M Y'): string {
    if (!$date) return '—';
    return date($format, strtotime($date));
}

// ── Status badge ─────────────────────────────────────────
function statusBadge(string $status): string {
    $map = [
        'in_transit'     => 'warning',
        'arrived'        => 'info',
        'in_assessment'  => 'primary',
        'in_workshop'    => 'secondary',
        'completed'      => 'success',
        'delivered'      => 'dark',
        'sold'           => 'success',
        'paid_full'      => 'success',
        'financed'       => 'info',
        'active'         => 'success',
        'inactive'       => 'danger',
        'pending'        => 'warning',
        'in_progress'    => 'primary',
        'waiting_parts'  => 'info',
        'on_hold'        => 'secondary',
        'cancelled'      => 'danger',
        'draft'          => 'secondary',
        'sent'           => 'info',
        'approved'       => 'success',
        'rejected'       => 'danger',
        'converted'      => 'dark',
        'unpaid'         => 'danger',
        'partial'        => 'warning',
        'paid'           => 'success',
        'acknowledged'   => 'info',
        'received'       => 'success',
        'good'           => 'success',
        'fair'           => 'warning',
        'poor'           => 'danger',
        'critical'       => 'danger',
        'excellent'      => 'success',
        'high'           => 'danger',
        'urgent'         => 'danger',
        'normal'         => 'primary',
        'low'            => 'secondary',
        'reserved'       => 'purple',
    ];
    $class = $map[$status] ?? 'secondary';
    $label = ucwords(str_replace('_', ' ', $status));
    return "<span class=\"badge bg-{$class}\">{$label}</span>";
}

// ── Generate next document number ────────────────────────
/**
 * The next PREFIX-0001 for a table, counting only the numbers this prefix
 * issued.
 *
 * It used to count every row in the table, cutting each number at a fixed
 * offset and casting whatever followed. A table holding numbers from more
 * than one prefix -- and every one of them does, after a prefix is changed in
 * settings or a fixture is loaded -- was therefore cut in the wrong place, and
 * one shape of leftover was catastrophic:
 *
 *     WFXJ-0181, cut at 5, leaves "-0181"
 *     CAST('-0181' AS UNSIGNED) is 18446744073709551435, not -181,
 *     because an unsigned cast wraps rather than clamps
 *
 * That is larger than PHP_INT_MAX, so adding one to it produced a float, and
 * str_pad() wrote the float out in scientific notation: JOB-1.844674407371E+19.
 * The column is twenty characters, so MySQL silently cut it to
 * JOB-1.844674407371E+ -- and since every later call computed the same
 * overflow, the second document and every one after it died on the unique key
 * with "Duplicate entry". One stray number permanently stopped a whole module
 * from issuing any.
 *
 * Both the workshop's job cards and its purchase orders were in that state.
 *
 * So: match the prefix rather than assume it, require what follows to be
 * nothing but digits, and keep the count inside a range an integer can hold.
 * A row from another prefix, a hand-typed number, or the scientific-notation
 * wreckage of the old bug all simply do not count, which is what they were
 * always meant to do. Nothing has to be cleaned up first.
 */
/**
 * Adds a column if it is missing, and otherwise does nothing.
 *
 * Pages have long kept their schema current with a blind ALTER TABLE on every
 * load, swallowing the "duplicate column" error. That is a failing DDL
 * statement per page view, and in MySQL any ALTER TABLE, failing or not,
 * silently commits whatever transaction is open on the connection. Asking
 * first costs one indexed read, once per request.
 *
 * $definition is everything after the column name, e.g. "VARCHAR(20) NULL AFTER x".
 */
function dbEnsureColumn(PDO $db, string $table, string $column, string $definition): void {
    static $seen = [];
    $key = $table . '.' . $column;
    if (isset($seen[$key])) return;
    $seen[$key] = true;
    try {
        $st = $db->prepare("SELECT 1 FROM information_schema.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
        $st->execute([$table, $column]);
        if ($st->fetchColumn()) return;
        $t = str_replace('`', '', $table);
        $c = str_replace('`', '', $column);
        $db->exec("ALTER TABLE `{$t}` ADD COLUMN `{$c}` {$definition}");
    } catch (\Throwable $e) {
        error_log("dbEnsureColumn {$key}: " . $e->getMessage());
    }
}

function nextNumber(string $table, string $column, string $prefix): string {
    $db  = getDB();
    $off = strlen($prefix) + 2;

    /* LIKE's own wildcards have to be neutralised: a prefix is a setting, and
       settings get typed into by people. The escape character is '!' rather
       than the usual backslash because the backslash would have to survive
       both PHP's double quotes and MySQL's, and ESCAPE '\\' written once too
       few ends the SQL string early and takes the rest of the WHERE with it. */
    $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix . '-') . '%';

    /* Nine digits is far past any real document count and comfortably inside
       an int on every platform this runs on, so the cast below cannot overflow
       no matter what is in the column. */
    $sql = "SELECT MAX(CAST(SUBSTRING({$column}, {$off}) AS UNSIGNED)) AS mx
              FROM {$table}
             WHERE {$column} LIKE ? ESCAPE '!'
               AND SUBSTRING({$column}, {$off}) REGEXP '^[0-9]+$'
               AND CHAR_LENGTH(SUBSTRING({$column}, {$off})) <= 9";
    $st = $db->prepare($sql);
    $st->execute([$like]);
    $next = (int)$st->fetchColumn() + 1;

    /* And if the number is somehow taken anyway -- a prefix changed back to
       one used before, two people saving in the same second -- step over it
       rather than hand back a number that will be refused. Bounded, because a
       loop that cannot end is worse than a duplicate. */
    $exists = $db->prepare("SELECT 1 FROM {$table} WHERE {$column} = ? LIMIT 1");
    for ($i = 0; $i < 50; $i++) {
        $candidate = $prefix . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
        $exists->execute([$candidate]);
        if (!$exists->fetchColumn()) return $candidate;
        $next++;
    }
    return $prefix . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
}

// ── Pagination helper ─────────────────────────────────────
function paginate(int $total, int $page, int $perPage, string $url): string {
    $pages = (int)ceil($total / $perPage);
    if ($pages <= 1) return '';
    $html = '<nav><ul class="pagination pagination-sm mb-0">';
    for ($i = 1; $i <= $pages; $i++) {
        $active = $i === $page ? ' active' : '';
        $html .= "<li class=\"page-item{$active}\"><a class=\"page-link\" href=\"{$url}&page={$i}\">{$i}</a></li>";
    }
    $html .= '</ul></nav>';
    return $html;
}

// ── Redirect helper ───────────────────────────────────────
function redirect(string $url): void {
    header("Location: {$url}");
    exit;
}

// ── Car parts checklist ───────────────────────────────────
function getPartsList(): array {
    return [
        'Exterior' => ['Front Bumper','Rear Bumper','Hood/Bonnet','Trunk/Boot Lid','Left Front Door','Right Front Door','Left Rear Door','Right Rear Door','Left Front Fender','Right Front Fender','Roof','Windshield (Front)','Windshield (Rear)','Left Side Mirror','Right Side Mirror'],
        'Lighting' => ['Headlights (Left)','Headlights (Right)','Tail Lights (Left)','Tail Lights (Right)','Fog Lights (Front)','Fog Lights (Rear)','Turn Signals'],
        'Wheels & Tyres' => ['Front Left Tyre','Front Right Tyre','Rear Left Tyre','Rear Right Tyre','Spare Tyre','Wheel Rims','Wheel Caps'],
        'Interior' => ['Dashboard','Steering Wheel','Seats (Front)','Seats (Rear)','Carpets/Mats','Headliner','Door Panels','Centre Console','Gear Shift'],
        'Electronics' => ['Radio/Infotainment','Air Conditioning','Power Windows','Central Locking','Alarm System','Battery'],
        'Engine & Mechanical' => ['Engine','Transmission/Gearbox','Radiator','Exhaust System','Brake System','Suspension','Steering System','Fuel System'],
        'Documents' => ['Logbook','Insurance','Road Licence','Keys'],
    ];
}

// ── Dashboard counts ──────────────────────────────────────
function getDashboardStats(): array {
    $db = getDB();
    $stats = [];
    $stats['total_cars']         = $db->query("SELECT COUNT(*) FROM cars")->fetchColumn();
    $stats['in_transit']         = $db->query("SELECT COUNT(*) FROM cars WHERE status='in_transit'")->fetchColumn();
    require_once __DIR__ . '/workshop_floor.php';
    $stats['in_workshop']        = wsFloorCount($db);   // on the floor: checked in with a job card under way
    $stats['completed']          = $db->query("SELECT COUNT(*) FROM cars WHERE status='completed'")->fetchColumn();
    $stats['open_jobs']          = $db->query("SELECT COUNT(*) FROM workshop_jobs WHERE status NOT IN ('completed','cancelled')")->fetchColumn();
    $stats['unpaid_invoices']    = $db->query("SELECT COUNT(*) FROM invoices WHERE status='unpaid'")->fetchColumn();
    $stats['low_stock']          = $db->query("SELECT COUNT(*) FROM inventory WHERE quantity <= reorder_level")->fetchColumn();
    $stats['pending_lpo']        = $db->query("SELECT COUNT(*) FROM lpo WHERE status IN ('draft','sent')")->fetchColumn();
    $stats['revenue_month']      = $db->query("SELECT COALESCE(SUM(total),0) FROM invoices WHERE status='paid' AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW())")->fetchColumn();
    return $stats;
}

/**
 * Log system activity to audit_logs table
 */
function logActivity(string $action, string $module, ?int $recordId = null, ?string $details = null, $oldValues = null, $newValues = null): void {
    try {
        $db = getDB();
        $user = authUser();
        $userId = $user ? $user['id'] : null;
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        /* While a super administrator is acting as somebody, every action in
           this system looks to every other part of it exactly like that person
           acting for themselves. The log is the one place that must not be
           fooled: the responsible human is the administrator, and the account
           they were wearing is said out loud.
           Without this, "Amina deleted a vehicle" would be written down about
           something Amina had no part in. */
        if (function_exists('impersonating') && impersonating()) {
            $real = $_SESSION[IMPERSONATOR_KEY] ?? null;
            if ($real && !empty($real['id'])) {
                $userId  = (int)$real['id'];
                $details = 'Acting as ' . ($user['name'] ?? '?')
                         . ' (' . ($user['username'] ?? '?') . '): ' . (string)$details;
            }
        }

        $stmt = $db->prepare("INSERT INTO audit_logs (user_id, action, module, record_id, details, old_values, new_values, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $userId,
            $action,
            $module,
            $recordId,
            $details,
            $oldValues ? json_encode($oldValues) : null,
            $newValues ? json_encode($newValues) : null,
            $ip
        ]);
    } catch (Exception $e) {
        error_log("Audit Log Error: " . $e->getMessage());
    }
}
/**
 * What goes into an uploads folder to stop anything in it being executed.
 *
 * This used to be one unguarded line: "php_flag engine off". php_flag belongs
 * to mod_php, and a server without mod_php calls it an invalid command and
 * answers 500 to every request in that folder -- which is every photograph on
 * the site, all at once. cPanel's current default is PHP-FPM, so a routine
 * change of PHP version would have done exactly that. The guards below fix it;
 * the FilesMatch is the belt to their braces, because it refuses to serve a
 * script whatever module is or is not present.
 */
function _uploadsHtaccess(): string
{
    return file_get_contents(__DIR__ . '/uploads.htaccess.txt') ?: "Options -ExecCGI -Indexes
";
}


/**
 * Handle file upload with basic security checks
 */
function handleUpload(array $file, string $targetDir, array $allowedTypes = ['jpg', 'jpeg', 'png', 'webp'], int $maxSize = 20971520): string {
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE   => 'The file exceeds the server\'s maximum upload size (' . ini_get('upload_max_filesize') . '). Ask your administrator to increase upload_max_filesize in php.ini.',
            UPLOAD_ERR_FORM_SIZE  => 'The file exceeds the form\'s maximum size limit.',
            UPLOAD_ERR_PARTIAL    => 'The file was only partially uploaded. Please try again.',
            UPLOAD_ERR_NO_FILE    => 'No file was selected for upload.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server temporary folder is missing. Contact your administrator.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write the file to disk. Check server permissions.',
            UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the upload.',
        ];
        $msg = $uploadErrors[$file['error']] ?? 'Unknown upload error (code ' . $file['error'] . ').';
        throw new Exception($msg);
    }

    if ($file['size'] > $maxSize) {
        throw new Exception("File too large. Maximum " . ($maxSize / 1048576) . "MB allowed.");
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedTypes)) {
        throw new Exception("Invalid file type. Allowed: " . implode(', ', $allowedTypes));
    }

    // Server-side MIME type verification (defense against extension spoofing)
    $mimeToExt = [
        'image/jpeg'  => ['jpg', 'jpeg'],
        'image/png'   => ['png'],
        'image/webp'  => ['webp'],
        'image/gif'   => ['gif'],
        'application/pdf' => ['pdf'],
    ];
    if (function_exists('finfo_open')) {
        $finfo    = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        $allowedMimes = array_filter($mimeToExt, fn($exts) => !empty(array_intersect($exts, $allowedTypes)));
        if (!array_key_exists($mimeType, $allowedMimes)) {
            throw new Exception("File content does not match its extension. Upload rejected.");
        }
    }

    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0777, true);
    }

    // Prevent PHP execution in uploads directory
    if (!file_exists($targetDir . '/.htaccess')) {
        file_put_contents($targetDir . '/.htaccess', _uploadsHtaccess());
    }

    $filename = bin2hex(random_bytes(8)) . '.' . $ext;
    $targetPath = $targetDir . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new Exception("Failed to move uploaded file.");
    }

    // Auto-compress full image + generate thumbnail if GD is available
    if (in_array($ext, ['jpg','jpeg','png','webp','gif'])) {
        _imgProcess($targetPath, $ext, $targetDir);
    }

    return $filename;
}

/**
 * Compress/resize an uploaded image and generate a thumbnail.
 *
 * Two grades, because the two jobs are different:
 *
 *   car photos   max 2560×1600, quality 88, plus the derivative ladder in
 *                includes/images.php. These are looked at closely -- the
 *                lightbox on a 2x laptop asks for about 2700 pixels across --
 *                and 1920 at quality 82 is what made them look pixelated.
 *   everything   max 1920×1200, quality 82, unchanged. A scan of a logbook or
 *   else         a profile picture gains nothing from being larger, and
 *                enlarging all of them would cost disk for no benefit.
 *
 * Thumbnail:   max 480×360, quality 78 — stored in targetDir/thumbs/
 * Silently skips if GD is unavailable or the image cannot be read.
 */
function _imgProcess(string $filePath, string $ext, string $targetDir): void {
    if (!function_exists('imagecreatetruecolor')) return;
    try {
        $src = _imgLoad($filePath, $ext);
        if (!$src) return;

        $ow = imagesx($src);
        $oh = imagesy($src);

        // Is this a vehicle photograph or a document?
        $isPhoto = basename(rtrim($targetDir, '/\\')) === 'cars';
        [$boxW, $boxH, $q] = $isPhoto ? [2560, 1600, 88] : [1920, 1200, 82];

        // ── Full image: resize to fit the box, preserve aspect ──────────
        [$nw, $nh] = _imgFit($ow, $oh, $boxW, $boxH);
        if ($nw < $ow || $nh < $oh) {
            $dst = imagecreatetruecolor($nw, $nh);
            _imgAlpha($dst, $ext);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $ow, $oh);
            // Resampling softens a photograph; without this it reads as flat.
            // Mild, so chrome and badges do not ring.
            if ($isPhoto) {
                @imageconvolution($dst, [[0, -0.45, 0], [-0.45, 2.8, -0.45], [0, -0.45, 0]], 1, 0);
            }
            _imgSave($dst, $filePath, $ext, $q);
            imagedestroy($dst);
        }

        // ── Thumbnail: max 480×360 ───────────────────────────────────────
        $thumbDir = $targetDir . '/thumbs';
        if (!is_dir($thumbDir)) @mkdir($thumbDir, 0755, true);
        $thumbPath = $thumbDir . '/' . basename($filePath);

        // Re-load (may have been re-saved above)
        $src2 = _imgLoad($filePath, $ext);
        if ($src2) {
            [$tw, $th] = _imgFit(imagesx($src2), imagesy($src2), 480, 360);
            $tdst = imagecreatetruecolor($tw, $th);
            _imgAlpha($tdst, $ext);
            imagecopyresampled($tdst, $src2, 0, 0, 0, 0, $tw, $th, imagesx($src2), imagesy($src2));
            _imgSave($tdst, $thumbPath, $ext, 78);
            imagedestroy($tdst);
            imagedestroy($src2);
        }

        imagedestroy($src);

        // The sizes a browser actually wants, built from the master now that it
        // is final. Only for vehicle photographs: nothing else is shown with a
        // srcset, so derivatives of a logbook scan would be dead weight.
        if ($isPhoto) {
            require_once __DIR__ . '/images.php';
            // No WebP here: it is the slowest part by a distance and the one
            // nothing waits on. scripts/build_image_sizes.php writes it later.
            imgDerive('cars', basename($filePath), false);
        }
    } catch (\Throwable $e) {
        // Never fail an upload due to image processing errors
        error_log('[imgProcess] ' . $e->getMessage());
    }
}

function _imgLoad(string $path, string $ext) {
    return match($ext) {
        'jpg','jpeg' => @imagecreatefromjpeg($path),
        'png'        => @imagecreatefrompng($path),
        'webp'       => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
        'gif'        => @imagecreatefromgif($path),
        default      => false,
    };
}

function _imgSave($img, string $path, string $ext, int $quality): void {
    match($ext) {
        'jpg','jpeg' => imagejpeg($img, $path, $quality),
        'png'        => imagepng($img, $path, (int)round((100 - $quality) / 10)),
        'webp'       => function_exists('imagewebp') ? imagewebp($img, $path, $quality) : imagejpeg($img, $path, $quality),
        'gif'        => imagegif($img, $path),
        default      => imagejpeg($img, $path, $quality),
    };
}

function _imgAlpha($img, string $ext): void {
    if (in_array($ext, ['png','webp','gif'])) {
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);
        imagealphablending($img, true);
    }
}

function _imgFit(int $w, int $h, int $maxW, int $maxH): array {
    if ($w <= $maxW && $h <= $maxH) return [$w, $h];
    $ratio = min($maxW / $w, $maxH / $h);
    return [max(1, (int)round($w * $ratio)), max(1, (int)round($h * $ratio))];
}

/**
 * Return the thumbnail URL for an uploaded file, falling back to full if thumb missing.
 * Usage: thumbUrl('cars', $filename)  →  BASE_URL/uploads/cars/thumbs/abc.jpg
 */
function thumbUrl(string $subDir, string $filename): string {
    $thumbFile = BASE_PATH . '/uploads/' . $subDir . '/thumbs/' . $filename;
    if ($filename && file_exists($thumbFile)) {
        return BASE_URL . '/uploads/' . $subDir . '/thumbs/' . $filename;
    }
    return BASE_URL . '/uploads/' . $subDir . '/' . $filename;
}

/**
 * Internal helper to convert number to words without currency wrapper
 */
function _numberToWordsRaw($number): string {
    $hyphen      = '-';
    $conjunction = ' and ';
    $separator   = ', ';
    $dictionary  = array(
        0                   => 'zero',
        1                   => 'one',
        2                   => 'two',
        3                   => 'three',
        4                   => 'four',
        5                   => 'five',
        6                   => 'six',
        7                   => 'seven',
        8                   => 'eight',
        9                   => 'nine',
        10                  => 'ten',
        11                  => 'eleven',
        12                  => 'twelve',
        13                  => 'thirteen',
        14                  => 'fourteen',
        15                  => 'fifteen',
        16                  => 'sixteen',
        17                  => 'seventeen',
        18                  => 'eighteen',
        19                  => 'nineteen',
        20                  => 'twenty',
        30                  => 'thirty',
        40                  => 'forty',
        50                  => 'fifty',
        60                  => 'sixty',
        70                  => 'seventy',
        80                  => 'eighty',
        90                  => 'ninety',
        100                 => 'hundred',
        1000                => 'thousand',
        1000000             => 'million',
        1000000000          => 'billion',
        1000000000000       => 'trillion'
    );

    if (!is_numeric($number)) return '';
    $number = (int)$number;
    if ($number == 0) return $dictionary[0];

    $num_parts = array();
    if ($number >= 1000000000) {
        $billions = floor($number / 1000000000);
        $num_parts[] = _numberToWordsRaw($billions) . ' ' . $dictionary[1000000000];
        $number %= 1000000000;
    }
    if ($number >= 1000000) {
        $millions = floor($number / 1000000);
        $num_parts[] = _numberToWordsRaw($millions) . ' ' . $dictionary[1000000];
        $number %= 1000000;
    }
    if ($number >= 1000) {
        $thousands = floor($number / 1000);
        $num_parts[] = _numberToWordsRaw($thousands) . ' ' . $dictionary[1000];
        $number %= 1000;
    }
    if ($number >= 100) {
        $hundreds = floor($number / 100);
        $num_parts[] = $dictionary[$hundreds] . ' ' . $dictionary[100];
        $number %= 100;
    }
    if ($number > 0) {
        if (count($num_parts) > 0) $num_parts[] = trim($conjunction);
        if ($number < 21) {
            $num_parts[] = $dictionary[$number];
        } else {
            $tens = floor($number / 10) * 10;
            $units = $number % 10;
            $num_parts[] = $dictionary[$tens] . ($units ? $hyphen . $dictionary[$units] : '');
        }
    }
    return implode(' ', $num_parts);
}

/**
 * Convert number to words (KES Currency)
 */
function numberToWords($number): string {
    if (!is_numeric($number)) return '—';
    $number = (float)$number;
    $negative = $number < 0 ? 'Negative ' : '';
    $number = abs($number);

    $whole = floor($number);
    $fraction = round(($number - $whole) * 100);

    $string = $negative . ucwords(_numberToWordsRaw($whole)) . " Shillings";
    
    if ($fraction > 0) {
        $string .= " and " . ucwords(_numberToWordsRaw($fraction)) . " Cents Only";
    } else {
        $string .= " Only";
    }

    return $string;
}

/**
 * Ends the HTTP response, then runs $work with the browser already released.
 *
 * For work that must happen but that the user should not wait on — chiefly
 * sending mail, which goes over a blocking SMTP socket with a connect timeout
 * measured in seconds. Under PHP-FPM the connection is closed properly; on other
 * SAPIs the buffers are flushed and the work simply runs on, with the abort
 * handler disabled so a closing browser cannot kill it half way.
 *
 * Send any redirect header BEFORE calling this, then exit after it.
 */
function afterResponse(callable $work): void
{
    @ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    } else {
        if (!headers_sent()) header('Content-Length: 0');
        while (ob_get_level() > 0) { @ob_end_flush(); }
        @flush();
    }
    try { $work(); } catch (\Throwable $e) { error_log('afterResponse: ' . $e->getMessage()); }
}

/**
 * The status meaning "back in stock, free to sell", as this database spells it.
 *
 * cars.status is an ENUM and does NOT contain 'available' — the values in use are
 * 'arrived', 'completed' and so on. Writing 'available' looks harmless and is
 * silently coerced to '' because MySQL strict mode is off here, which leaves the
 * car with no status at all: it then matches no status filter and drops out of
 * listings that select by state.
 *
 * So the value is resolved from the column rather than assumed. Preference order
 * puts 'available' first so an installation that does have it keeps working, then
 * falls back to what this schema actually uses.
 */
function carAvailableStatus(PDO $db): string
{
    static $cached = null;
    if ($cached !== null) return $cached;

    $allowed = [];
    try {
        $col = $db->query("SHOW COLUMNS FROM cars LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if ($col && preg_match('/^enum\((.*)\)$/is', trim($col['Type']), $m)) {
            foreach (explode("','", trim($m[1], "'")) as $v) {
                $v = trim($v, "' ");
                if ($v !== '') $allowed[] = $v;
            }
        }
    } catch (\Throwable $_) {}

    // Not an ENUM (or unreadable): any string is accepted, so use the plain word.
    if (!$allowed) return $cached = 'available';

    foreach (['available', 'arrived', 'completed', 'in_assessment'] as $want) {
        if (in_array($want, $allowed, true)) return $cached = $want;
    }
    return $cached = $allowed[0];
}

/**
 * Fuel levels offered when a vehicle is despatched and received.
 *
 * A fixed list rather than a free-text box: "half", "1/2", "50%" and "Half tank"
 * all mean the same thing, none of them compare, and a dispute about what was
 * handed over cannot be settled from a record that spells it four ways.
 */
function transferFuelLevels(): array
{
    return ['Empty', '1/4', '1/2', '3/4', 'Full'];
}

/**
 * Auto-ensure car_sales and car_costs tables exist and sync delivered/sold cars
 */
/**
 * What a location's type is called on screen.
 *
 * The stored value is still 'yard' — it is in every locations row already, and
 * renaming it would be a migration rather than a wording change. Pages used to
 * print it through ucfirst(), which is how a database key ended up being the
 * label a user reads. This keeps the key where it is and puts a word in front
 * of it.
 */
function locationTypeLabel(?string $type): string
{
    return [
        'yard'     => 'Storage',
        'showroom' => 'Showroom',
        'port'     => 'Port',
        'office'   => 'Office',
    ][(string)$type] ?? ucfirst((string)$type);
}

function syncDeliveredCarSales(PDO $db): void {
    static $synced = false;
    if ($synced) return;
    $synced = true;

    try {
        $db->exec("CREATE TABLE IF NOT EXISTS car_sales (
            id                INT AUTO_INCREMENT PRIMARY KEY,
            sale_number       VARCHAR(30)  UNIQUE NOT NULL,
            car_id            INT          NOT NULL,
            sale_date         DATE         NOT NULL,
            sale_price        DECIMAL(12,2) NOT NULL,
            cost_price        DECIMAL(12,2) NULL DEFAULT NULL,
            buyer_name        VARCHAR(150) NOT NULL,
            buyer_phone       VARCHAR(30),
            buyer_email       VARCHAR(150),
            buyer_id_number   VARCHAR(30),
            payment_method    ENUM('cash','bank_transfer','financing','cheque','mpesa') DEFAULT 'cash',
            payment_status    ENUM('paid_full','partial','financed','pending') DEFAULT 'paid_full',
            deposit_amount    DECIMAL(12,2) DEFAULT 0.00,
            balance_amount    DECIMAL(12,2) DEFAULT 0.00,
            finance_company   VARCHAR(150),
            delivered_at      DATETIME     NULL,
            delivery_notes    TEXT,
            sold_by           INT          NULL,
            notes             TEXT,
            status            ENUM('active','cancelled') DEFAULT 'active',
            created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_sale_car  FOREIGN KEY (car_id)  REFERENCES cars(id)  ON DELETE RESTRICT,
            CONSTRAINT fk_sale_user FOREIGN KEY (sold_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS car_costs (
            id                INT AUTO_INCREMENT PRIMARY KEY,
            car_id            INT UNIQUE NOT NULL,
            purchase_price    DECIMAL(12,2) DEFAULT 0.00,
            freight           DECIMAL(12,2) DEFAULT 0.00,
            marine_insurance  DECIMAL(12,2) DEFAULT 0.00,
            port_charges      DECIMAL(12,2) DEFAULT 0.00,
            duty_tax          DECIMAL(12,2) DEFAULT 0.00,
            clearing_fees     DECIMAL(12,2) DEFAULT 0.00,
            transport_to_yard DECIMAL(12,2) DEFAULT 0.00,
            workshop_costs    DECIMAL(12,2) DEFAULT 0.00,
            other_costs       DECIMAL(12,2) DEFAULT 0.00,
            created_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at        TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_cost_car FOREIGN KEY (car_id) REFERENCES cars(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // The backfill that used to live here read the cars table and made up
        // whatever it could not find: the asking price (or a flat 3,500,000)
        // as the sale price, the day the car ARRIVED as the day it sold, the
        // number plate as the buyer's name, no agent at all, and a full set of
        // costs derived as percentages of that invented price.
        //
        // Every one of those figures reached the sales and profit reports. The
        // date was the worst of them: a car that arrived in July and sold in
        // September was filed under July, so the month filter finance actually
        // uses came back empty.
        //
        // The real sale is on the lead. modules/sales/_sync.php builds it from
        // there and invents nothing.
        require_once __DIR__ . '/../modules/sales/_sync.php';
        salesSyncFromLeads($db);

    } catch (\Throwable $e) {
        error_log('[syncDeliveredCarSales] ' . $e->getMessage());
    }
}

/* Loaded last, so everything it leans on is already defined. logActivity()
   above asks whether an account is being acted as, and the answer has to be
   available on every authenticated page rather than only where somebody
   remembered to include it. */
require_once __DIR__ . '/impersonate.php';
