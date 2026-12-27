<?php
/**
 * Time on the system: how long a person was actually working in it, each day.
 *
 * While somebody has the system open and is using it (a click, a key, a scroll
 * in the last two minutes, with the tab in front), the page checks in once a
 * minute (footer.php → modules/crm/api/presence.php). Each check-in extends
 * the person's current session, or starts a new one after a gap of more than
 * three minutes; each minute with a check-in counts as a minute active. A tab
 * left open in the background, or a desk walked away from, counts nothing.
 *
 * So for any day there is: minutes active, when they were first and last seen,
 * and every session (09:02–09:12, 14:30–16:05...), which is how a short day can
 * be explained rather than just seen.
 *
 * Kept for Customer Relations, whose working day the reports look at
 * (presenceTracked()). Sessions older than 400 days are dropped by the daily
 * compliance run.
 */

if (!function_exists('presenceTracked')) {

/** Whose time is kept. */
function presenceTracked(?array $user = null): bool
{
    $user = $user ?? (function_exists('authUser') ? authUser() : null);
    return $user && ($user['role'] ?? '') === 'customer_relations'
        && !(function_exists('impersonating') && impersonating());
}

function presenceEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS user_presence (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            user_id    INT          NOT NULL,
            day        DATE         NOT NULL,
            start_at   DATETIME     NOT NULL,
            end_at     DATETIME     NOT NULL,
            beats      INT          NOT NULL DEFAULT 1,
            pages      INT          NOT NULL DEFAULT 0,
            first_path VARCHAR(190) NULL,
            last_path  VARCHAR(190) NULL,
            KEY idx_up_user_day (user_id, day),
            KEY idx_up_user_id (user_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // From when time has been kept, so a day before it reads "not tracked"
        // rather than "not signed in".
        $db->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('presence_since', CURDATE())");
    } catch (\Throwable $e) {
        error_log('presenceEnsure: ' . $e->getMessage());
    }
}

/** The day time-keeping started ('' if it has not). */
function presenceSince(PDO $db): string
{
    static $since = null;
    if ($since !== null) return $since;
    try {
        $since = (string)($db->query("SELECT setting_value FROM settings WHERE setting_key = 'presence_since'")->fetchColumn() ?: '');
    } catch (\Throwable $e) { $since = ''; }
    return $since;
}

/** One check-in: extends the current session or starts the next. */
function presenceBeat(PDO $db, int $uid, string $path, bool $pageView): void
{
    presenceEnsure($db);
    $path = mb_substr($path, 0, 190);
    try {
        $st = $db->prepare("SELECT id, TIMESTAMPDIFF(SECOND, end_at, NOW()) AS gap, (day = CURDATE()) AS today
                              FROM user_presence WHERE user_id = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && (int)$row['today'] === 1 && (int)$row['gap'] <= 180) {
            // Several tabs, or a page load straight after a check-in, are one
            // minute, not two.
            $minute = (int)$row['gap'] >= 50 ? 1 : 0;
            $db->prepare("UPDATE user_presence SET end_at = NOW(), beats = beats + ?, pages = pages + ?, last_path = ? WHERE id = ?")
               ->execute([$minute, $pageView ? 1 : 0, $path, (int)$row['id']]);
        } else {
            $db->prepare("INSERT INTO user_presence (user_id, day, start_at, end_at, beats, pages, first_path, last_path)
                          VALUES (?, CURDATE(), NOW(), NOW(), 1, ?, ?, ?)")
               ->execute([$uid, $pageView ? 1 : 0, $path, $path]);
        }
    } catch (\Throwable $e) {
        error_log('presenceBeat: ' . $e->getMessage());
    }
}

/** Old sessions out. Called by the daily compliance run. */
function presencePrune(PDO $db): void
{
    try { $db->exec("DELETE FROM user_presence WHERE day < DATE_SUB(CURDATE(), INTERVAL 400 DAY)"); } catch (\Throwable $e) {}
}

/** The check-in script, for footer.php. */
function presenceScript(): string
{
    $url = json_encode(BASE_URL . '/modules/crm/api/presence.php');
    return <<<JS
<script>
/* Time on the system (includes/presence.php): a check-in a minute while this
   page is in front and being used. Idle or hidden, nothing is counted. */
(function () {
    var url = {$url}, last = Date.now();
    ['mousemove', 'keydown', 'click', 'scroll', 'touchstart'].forEach(function (ev) {
        document.addEventListener(ev, function () { last = Date.now(); }, { passive: true });
    });
    function beat(page) {
        if (document.visibilityState !== 'visible') return;
        if (!page && Date.now() - last > 120000) return;
        try {
            var fd = new FormData();
            fd.append('path', location.pathname);
            if (page) fd.append('page', '1');
            fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true }).catch(function () {});
        } catch (e) {}
    }
    beat(true);
    setInterval(function () { beat(false); }, 60000);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') { last = Date.now(); beat(false); }
    });
}());
</script>
JS;
}

} // function_exists('presenceTracked')
