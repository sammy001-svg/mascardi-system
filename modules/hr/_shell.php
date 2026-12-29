<?php
/**
 * The HR shell: its own menu, its own front door, the workshop's furniture.
 *
 * Built the way the Workshop, Finance, Sales & CRM and Inventory portals are
 * built, so all five behave alike:
 *
 *   The HR manager lives here. For them it is not a place they visit; it is
 *   the whole system, on every page, with no "main system" to go back to.
 *
 *   The administration tier steps in from the admin portal (the HR Dashboard
 *   in its menu) and stays in until they choose "Back to the main system".
 *
 * The menu follows the work: the people, their time, their leave, their pay,
 * and the ways HR talks to them. Every item is still behind its own
 * permission test: the menu is not the permission.
 *
 * The exit is hr/exit.php, not leave.php as in the other portals, because
 * hr/leave.php is the leave register.
 */

if (!function_exists('hrpNav')) {

/** Is the HR portal this person's whole system? */
function hrpIsHome(): bool
{
    return function_exists('authRole') && authRole() === 'hr_manager';
}

/**
 * May this person step into the portal from somewhere else? The
 * administration tier, as with the other portals. authRole() rather than
 * hasRole(), which says yes to every role for an administrator.
 */
function hrpCanEnter(): bool
{
    return function_exists('authRole')
        && in_array(authRole(), ['admin', 'super_admin'], true)
        && canAccess('hr');
}

/**
 * Has this person stepped in and not yet stepped out? Remembered against the
 * person, as the other portals do, so an impersonated account never inherits
 * it, and it lapses as soon as the portal stops being open to them.
 */
function hrpInWorkspace(): bool
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me) return false;
    $ws = $_SESSION['workspace'] ?? null;
    return is_array($ws)
        && ($ws['name'] ?? '') === 'hr'
        && (int)($ws['user'] ?? 0) === (int)$me['id']
        && hrpCanEnter();
}

/** Steps in. Called by the dashboard, once its gate has passed. */
function hrpEnterWorkspace(): void
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me || hrpIsHome() || !hrpCanEnter()) return;
    $_SESSION['workspace'] = ['name' => 'hr', 'user' => (int)$me['id']];
}

/** Steps back out into the rest of the system. */
function hrpLeaveWorkspace(): void
{
    if (($_SESSION['workspace']['name'] ?? '') === 'hr') {
        unset($_SESSION['workspace']);
    }
}

/**
 * Does this request wear the HR interface? Never where another portal answers
 * first; always for the HR manager; for an administrator from the moment they
 * step in until they leave.
 */
function hrpChromeActive(): bool
{
    static $yes = null;
    if ($yes !== null) return $yes;
    if (function_exists('wkChromeActive')  && wkChromeActive())  return $yes = false;
    if (function_exists('finChromeActive') && finChromeActive()) return $yes = false;
    if (function_exists('crmChromeActive') && crmChromeActive()) return $yes = false;
    if (function_exists('ivpChromeActive') && ivpChromeActive()) return $yes = false;
    return $yes = (hrpIsHome() || hrpInWorkspace());
}

/** One count for a menu badge, or 0 when the table is not there yet. */
function hrpBadge(string $sql, array $args = []): int
{
    try {
        $st = getDB()->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * The menu, in groups. Each item: label, icon, url, match (substrings of the
 * address that light it up), and optionally key (canAccess), allow (any other
 * test), badge / tone / title, badge_id or badge_class (a count filled in by a
 * poller), not (a substring that keeps it dark) and children.
 */
function hrpNav(): array
{
    $b   = BASE_URL;
    $uid = (int)(authUser()['id'] ?? 0);

    $pendingLeave = hrpBadge("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'");
    // The same windows the Documents page counts in, so the two never disagree.
    $docsDue      = hrpBadge("SELECT COUNT(*) FROM hr_documents
                               WHERE expiry_date IS NOT NULL AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)");
    $zkAlert      = hrpBadge("SELECT (SELECT COUNT(*) FROM zk_devices WHERE status = 'pending')
                                   + (SELECT COUNT(DISTINCT device_pin) FROM zk_punches WHERE staff_id IS NULL)");
    $drafts       = canAccess('payroll') ? hrpBadge("SELECT COUNT(*) FROM payroll_runs WHERE status IN ('draft','approved')") : 0;
    $deliverables = hrpBadge("SELECT COUNT(*) FROM meeting_actions WHERE assigned_to = ? AND status IN ('pending','in_progress','blocked')", [$uid]);

    return [
        ['group' => '', 'items' => [
            ['label' => 'Dashboard', 'icon' => 'fa-gauge-high', 'url' => $b . '/modules/hr/index.php',
             'match' => '/modules/hr/index'],
        ]],

        ['group' => 'People', 'items' => [
            ['label' => 'Employees', 'icon' => 'fa-users', 'key' => 'hr',
             'url' => $b . '/modules/hr/employees.php', 'match' => '/modules/hr/employee'],
            ['label' => 'Documents', 'icon' => 'fa-folder-open', 'key' => 'hr',
             'url' => $b . '/modules/hr/documents.php', 'match' => '/modules/hr/document',
             'badge' => $docsDue, 'tone' => 'bad', 'title' => 'Expired or expiring within 30 days'],
            ['label' => 'Team Board', 'icon' => 'fa-people-group', 'key' => 'team',
             'url' => $b . '/modules/team/index.php', 'match' => '/modules/team/index'],
        ]],

        ['group' => 'Time & Attendance', 'items' => [
            ['label' => 'Daily Register', 'icon' => 'fa-clipboard-user', 'allow' => canAccess('hr') || canAccess('attendance'),
             'url' => $b . '/modules/hr/attendance.php', 'match' => '/modules/hr/attendance'],
            ['label' => 'Monthly Attendance', 'icon' => 'fa-calendar-days', 'key' => 'attendance',
             'url' => $b . '/modules/attendance/index.php', 'match' => '/modules/attendance/index'],
            ['label' => 'Biometric', 'icon' => 'fa-fingerprint', 'key' => 'hr',
             'url' => $b . '/modules/hr/biometric.php', 'match' => ['/modules/hr/biometric', '/modules/hr/zk_'],
             'badge' => $zkAlert, 'tone' => 'bad', 'title' => 'Devices awaiting approval and unlinked numbers'],
            ['label' => 'Absences', 'icon' => 'fa-user-xmark', 'key' => 'team',
             'url' => $b . '/modules/team/absences.php', 'match' => '/modules/team/absences'],
            ['label' => 'Attendance Report', 'icon' => 'fa-chart-column', 'key' => 'attendance',
             'url' => $b . '/modules/attendance/report.php', 'match' => '/modules/attendance/report'],
        ]],

        ['group' => 'Leave', 'items' => [
            ['label' => 'Leave Requests', 'icon' => 'fa-plane-departure', 'key' => 'hr',
             'url' => $b . '/modules/hr/leave.php', 'match' => '/modules/hr/leave',
             'badge' => $pendingLeave, 'tone' => 'bad', 'title' => 'Waiting for a decision'],
            ['label' => 'Leave Calendar', 'icon' => 'fa-calendar-week', 'allow' => canAccess('team') || canAccess('attendance'),
             'url' => $b . '/modules/team/leave_calendar.php', 'match' => '/modules/team/leave_calendar'],
            ['label' => 'My Leave', 'icon' => 'fa-umbrella-beach', 'key' => 'team',
             'url' => $b . '/modules/team/leave.php', 'match' => '/modules/team/leave.php'],
        ]],

        ['group' => 'Payroll', 'items' => [
            ['label' => 'Payroll Runs', 'icon' => 'fa-money-bill-wave', 'key' => 'payroll',
             'url' => $b . '/modules/payroll/index.php',
             'match' => ['/modules/payroll/index', '/modules/payroll/run', '/modules/payroll/create',
                         '/modules/payroll/payslip', '/modules/payroll/?'],
             'badge' => $drafts, 'tone' => 'info', 'title' => 'Runs not yet paid'],
            ['label' => 'Salary Profiles', 'icon' => 'fa-wallet', 'key' => 'payroll',
             'url' => $b . '/modules/payroll/staff.php', 'match' => '/modules/payroll/staff'],
        ]],

        ['group' => 'Communication', 'items' => [
            ['label' => 'Team Chat', 'icon' => 'fa-comments', 'key' => 'chat',
             'url' => $b . '/modules/chat/index.php', 'match' => '/modules/chat/', 'badge_id' => 'chatNavBadge'],
            ['label' => 'Mail', 'icon' => 'fa-envelope', 'url' => $b . '/modules/mail/index.php',
             'match' => '/modules/mail/', 'badge_class' => 'mailNavBadge'],
            ['label' => 'Meetings', 'icon' => 'fa-handshake-angle', 'key' => 'meetings',
             'url' => $b . '/modules/meetings/index.php', 'match' => '/modules/meetings/index',
             'children' => [
                ['label' => 'My Deliverables', 'url' => $b . '/modules/meetings/actions.php',
                 'match' => '/modules/meetings/actions', 'count' => $deliverables],
             ]],
            ['label' => 'Call Centre', 'icon' => 'fa-headset', 'key' => 'callcenter',
             'url' => $b . '/modules/callcenter/index.php', 'match' => '/modules/callcenter/index',
             'children' => [
                ['label' => 'Dialer', 'url' => $b . '/modules/callcenter/dialer.php', 'match' => '/modules/callcenter/dialer'],
             ]],
        ]],

        ['group' => 'Reports', 'items' => [
            ['label' => 'Reports', 'icon' => 'fa-chart-line', 'key' => 'reports',
             'url' => $b . '/modules/reports/index.php', 'match' => '/modules/reports/'],
        ]],
    ];
}

/** Does the current address light up this item? */
function hrpNavOn(array $item, string $uri): bool
{
    if (!empty($item['not']) && str_contains($uri, $item['not'])) return false;
    foreach ((array)$item['match'] as $m) {
        if ($m !== '' && str_contains($uri, $m)) return true;
    }
    return false;
}

/** May this person see this item? */
function hrpNavAllowed(array $item): bool
{
    if (array_key_exists('allow', $item) && !$item['allow']) return false;
    if (!empty($item['key']) && !canAccess($item['key'])) return false;
    return true;
}

/**
 * The HR sidebar. Its groups fold, as the Sales & CRM menu's do: the group
 * holding this page is always open, the rest remember how they were left in
 * this browser, and a folded group still shows the sum of its counts.
 */
function hrpSidebar(): void
{
    $company = getSetting('company_name', 'Mascardi');
    $support = getSetting('company_phone', '');
    $uri     = (string)($_SERVER['REQUEST_URI'] ?? '');
    $b       = BASE_URL;
    $gi      = 0;
    ?>
  <!-- ── HR sidebar (the workshop's furniture) ──────────────────────────── -->
  <div class="wk-scrim" id="wkScrim" hidden></div>
  <aside class="wk-side hrp-side" id="wkSide">
    <a class="wk-brand" href="<?= $b ?>/modules/hr/index.php">
        <span class="wk-brand-mark"><i class="fa fa-people-roof" aria-hidden="true"></i></span>
        <span class="wk-brand-text">
            <strong><?= e($company) ?></strong>
            <span>Human Resources</span>
        </span>
    </a>

    <nav class="wk-nav hrp-nav" aria-label="Human Resources">
    <?php foreach (hrpNav() as $group):
        $items = array_values(array_filter($group['items'], 'hrpNavAllowed'));
        if (!$items) continue;
        $hasOn = false;
        foreach ($items as $it) {
            if (hrpNavOn($it, $uri)) { $hasOn = true; break; }
            foreach ($it['children'] ?? [] as $c) { if (hrpNavOn($c, $uri)) { $hasOn = true; break 2; } }
        }
        $gid = 'hrpGrp' . (++$gi);
        if ($group['group'] !== ''): ?>
        <div class="hrp-group<?= $hasOn ? ' has-on' : '' ?>" data-group="<?= e($group['group']) ?>">
            <button type="button" class="hrp-group-head" aria-expanded="true" aria-controls="<?= $gid ?>">
                <span class="lbl"><?= e($group['group']) ?></span>
                <span class="hrp-group-sum" hidden></span>
                <i class="fa fa-chevron-down chev" aria-hidden="true"></i>
            </button>
            <div class="hrp-group-body" id="<?= $gid ?>"><div class="hrp-group-inner">
        <?php endif; ?>
        <?php foreach ($items as $item):
            $on    = hrpNavOn($item, $uri);
            $badge = (int)($item['badge'] ?? 0);
            $tone  = ($item['tone'] ?? 'info') === 'bad' ? 'bad' : 'info';
        ?>
            <a class="wk-nav-item<?= $on ? ' on' : '' ?>" href="<?= e($item['url']) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
                <i class="fa <?= e($item['icon']) ?>" aria-hidden="true"></i>
                <span><?= e($item['label']) ?></span>
                <?php if ($badge > 0): ?>
                <span class="wk-nav-badge wk-nav-badge-<?= $tone ?>"<?= !empty($item['title']) ? ' title="' . e($item['title']) . '"' : '' ?>><?= $badge > 99 ? '99+' : $badge ?></span>
                <?php elseif (!empty($item['badge_id'])): ?>
                <span class="wk-nav-badge wk-nav-badge-info" id="<?= e($item['badge_id']) ?>" style="display:none"></span>
                <?php elseif (!empty($item['badge_class'])): ?>
                <span class="wk-nav-badge wk-nav-badge-info <?= e($item['badge_class']) ?>" style="display:none"></span>
                <?php endif; ?>
            </a>
            <?php if (!empty($item['children'])): ?>
            <div class="wk-sub hrp-sub">
                <?php foreach ($item['children'] as $c): $con = hrpNavOn($c, $uri); $cn = (int)($c['count'] ?? 0); ?>
                <a class="wk-sub-item<?= $con ? ' on' : '' ?>" href="<?= e($c['url']) ?>"<?= $con ? ' aria-current="page"' : '' ?>>
                    <span class="wk-sub-dot" aria-hidden="true"></span><?= e($c['label']) ?>
                    <?php if ($cn > 0): ?><span class="wk-nav-badge wk-nav-badge-info hrp-sub-n"><?= $cn > 99 ? '99+' : $cn ?></span><?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($group['group'] !== ''): ?>
            </div></div>
        </div>
        <?php endif; ?>
    <?php endforeach; ?>
    </nav>

    <div class="wk-side-foot">
        <?php if ($support !== ''): ?>
        <div class="wk-support">
            <span class="wk-support-ico"><i class="fa fa-headset" aria-hidden="true"></i></span>
            <div>
                <strong>Support</strong>
                <a href="tel:<?= e(preg_replace('/\s+/', '', $support)) ?>"><?= e($support) ?></a>
            </div>
        </div>
        <?php endif; ?>
        <?php if (!hrpIsHome()): ?>
        <a class="wk-leave" href="<?= $b ?>/modules/hr/exit.php">
            <i class="fa fa-arrow-left-long" aria-hidden="true"></i> Back to the main system
        </a>
        <?php endif; ?>
        <svg class="wk-side-art" viewBox="0 0 240 40" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="40" cy="14" r="6"/><path d="M26 36 C26 26 54 26 54 36"/>
                <circle cx="120" cy="10" r="7"/><path d="M104 36 C104 24 136 24 136 36"/>
                <circle cx="200" cy="14" r="6"/><path d="M186 36 C186 26 214 26 214 36"/>
                <path d="M2 36 H238"/>
            </g>
        </svg>
    </div>
  </aside>
<script>
/* The groups fold. Run here, straight after the menu, so a folded group never
   shows itself open first. People, Time & Attendance and Leave start open. */
(function () {
    'use strict';
    var KEY = 'hrp_nav_groups', state = {};
    try { state = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { state = {}; }
    var OPEN_BY_DEFAULT = { 'People': 1, 'Time & Attendance': 1, 'Leave': 1 };
    [].forEach.call(document.querySelectorAll('#wkSide .hrp-group'), function (g) {
        var name = g.getAttribute('data-group');
        var head = g.querySelector('.hrp-group-head');
        var sum  = g.querySelector('.hrp-group-sum');
        function count() {
            var n = 0;
            [].forEach.call(g.querySelectorAll('.wk-nav-badge'), function (b) {
                if (b.style.display === 'none' || b.hidden) return;
                var v = parseInt((b.textContent || '').replace(/[^\d]/g, ''), 10);
                if (v > 0) n += v;
            });
            sum.textContent = n > 99 ? '99+' : (n ? String(n) : '');
            sum.hidden = !n || !g.classList.contains('folded');
        }
        function set(folded, save) {
            g.classList.toggle('folded', folded);
            head.setAttribute('aria-expanded', folded ? 'false' : 'true');
            count();
            if (save) {
                state[name] = folded ? 0 : 1;
                try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) {}
            }
        }
        var open = g.classList.contains('has-on') || (name in state ? state[name] === 1 : !!OPEN_BY_DEFAULT[name]);
        set(!open, false);
        head.addEventListener('click', function () { set(!g.classList.contains('folded'), true); });
        if (window.MutationObserver) {
            new MutationObserver(count).observe(g.querySelector('.hrp-group-body'),
                { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['style', 'hidden'] });
        }
    });
    var side = document.getElementById('wkSide');
    if (side) requestAnimationFrame(function () { requestAnimationFrame(function () { side.classList.add('hrp-nav-ready'); }); });
}());
</script>
    <?php
}

} // function_exists('hrpNav')
