<?php
/**
 * The finance shell — sidebar, top bar, and the surface everything sits on.
 *
 * Mirrors modules/workshop/_shell.php so the Finance portal wears the exact
 * same clean navigation, rounded sidebar, top search bar, and dark/light
 * tokens as the Workshop portal while preserving Finance permissions & badges.
 */

if (!function_exists('finNav')) {

/** Roles whose primary home is the Finance portal (no "Back to main system" needed). */
function finIsHome(): bool
{
    return function_exists('authRole')
        && in_array(authRole(), ['finance_manager', 'accountant', 'cashier'], true);
}

/** Whether a main-system user (e.g. admin/GM) has stepped into the Finance portal. */
function finInWorkspace(): bool
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me) return false;
    $ws = $_SESSION['workspace'] ?? null;
    return is_array($ws)
        && ($ws['name'] ?? '') === 'finance'
        && (int)($ws['user'] ?? 0) === (int)$me['id']
        && (canAccess('installments') || canAccess('payments') || canAccess('invoices') || canAccess('expenses'));
}

/**
 * Is the Finance portal offered to this person on the admin portal?
 *
 * The administration tier, as the Workshop and Sales & CRM portals are. The
 * dashboard's own gate still decides who may open it; this only decides who is
 * shown the door. authRole() rather than hasRole(), which says yes to every role
 * for an administrator.
 */
function finCanEnter(): bool
{
    return function_exists('authRole')
        && in_array(authRole(), ['admin', 'super_admin'], true)
        && (canAccess('installments') || canAccess('payments') || canAccess('invoices') || canAccess('expenses'));
}

/** Enters the Finance portal workspace for this session. */
function finEnterWorkspace(): void
{
    $me = function_exists('authUser') ? authUser() : null;
    if (!$me || finIsHome()) return;
    $_SESSION['workspace'] = ['name' => 'finance', 'user' => (int)$me['id']];
}

/** Steps back out into the main system. */
function finLeaveWorkspace(): void
{
    if (isset($_SESSION['workspace']['name']) && $_SESSION['workspace']['name'] === 'finance') {
        unset($_SESSION['workspace']);
    }
}

/** Whether the current request should wear the Workshop-matched Finance chrome. */
function finChromeActive(): bool
{
    static $yes = null;
    if ($yes !== null) return $yes;
    if (function_exists('wkChromeActive') && wkChromeActive()) return $yes = false;
    if (finIsHome() || finInWorkspace()) return $yes = true;
    return $yes = str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/modules/finance/');
}

/** Safe scalar count helper for sidebar badges. */
function finBadgeCount(string $sql): int
{
    try {
        return (int)getDB()->query($sql)->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * Finance portal sidebar navigation items (with optional live action badges).
 *
 * @return array<int, array{key:string, label:string, icon:string, url:string, match:string|array, badge?:int, badge_tone?:string, allow?:bool}>
 */
function finNav(): array
{
    $b = BASE_URL;

    $creditOverdue = canAccess('installments')
        ? finBadgeCount("SELECT COUNT(DISTINCT a.id) FROM credit_agreements a
                           JOIN credit_installments ci ON ci.agreement_id = a.id
                          WHERE a.status IN ('active','defaulted')
                            AND ci.due_date < CURDATE()
                            AND (ci.amount - ci.amount_paid) > 0.009")
        : 0;

    $arrears = canAccess('installments')
        ? finBadgeCount("SELECT COUNT(*) FROM sale_installments
                          WHERE due_date < CURDATE()
                            AND (amount_due - COALESCE(amount_paid, 0)) > 0.009
                            AND COALESCE(status, '') <> 'cancelled'")
        : 0;

    $pendingPay = canAccess('payments')
        ? finBadgeCount("SELECT COUNT(*) FROM payments WHERE status = 'pending'")
        : 0;

    $unpaidInv = canAccess('invoices')
        ? finBadgeCount("SELECT COUNT(*) FROM invoices WHERE status IN ('unpaid','partial')")
        : 0;

    $openQuote = canAccess('quotations')
        ? finBadgeCount("SELECT COUNT(*) FROM quotations WHERE status IN ('draft','sent')")
        : 0;

    $inStock = canAccess('cars')
        ? finBadgeCount("SELECT COUNT(*) FROM cars WHERE car_type = 'inventory'
                            AND (status IS NULL OR status NOT IN ('delivered','sold'))")
        : 0;

    $openLpo = canAccess('lpo')
        ? finBadgeCount("SELECT COUNT(*) FROM lpo WHERE status IN ('draft','sent','acknowledged','partial')")
        : 0;

    return [
        ['key' => '', 'label' => 'Dashboard', 'icon' => 'fa-gauge-high',
         'url' => $b . '/modules/finance/index.php', 'match' => ['/modules/finance/index.php', '/modules/finance/?']],

        // Vehicle sales: the money side of a car leaving the yard. Here because
        // the admin portal reaches finance only through this menu.
        ['key' => 'sales', 'label' => 'Sales', 'icon' => 'fa-tag',
         'url' => $b . '/modules/sales/index.php', 'match' => '/modules/sales/'],

        ['key' => 'installments', 'label' => 'Receivables', 'icon' => 'fa-hand-holding-dollar',
         'url' => $b . '/modules/finance/receivables.php', 'match' => ['/finance/receivables', '/finance/account.php', '/finance/debtors'],
         'badge' => $creditOverdue, 'badge_tone' => 'bad',
         // Who owes on the book, aged: moved here from the Customer Relations portal.
         'children' => [
            ['label' => 'Debtors & collections', 'url' => $b . '/modules/finance/debtors.php', 'match' => '/finance/debtors'],
         ]],

        ['key' => 'installments', 'label' => 'Monthly Collection', 'icon' => 'fa-calendar-check',
         'url' => $b . '/modules/finance/month.php', 'match' => '/finance/month.php'],

        ['key' => 'installments', 'label' => 'Payment Plans', 'icon' => 'fa-list-check',
         'url' => $b . '/modules/installments/index.php', 'match' => '/installments/',
         'badge' => $arrears, 'badge_tone' => 'bad'],

        // Finance holds the logbook on a credit sale and releases it, so it
        // follows the ownership transfers waiting on that.
        ['key' => 'logbook_transfers', 'label' => 'Logbook Transfers', 'icon' => 'fa-book',
         'url' => $b . '/modules/logbook_transfers/index.php', 'match' => '/logbook_transfers/'],

        ['key' => 'payments', 'label' => 'Payments', 'icon' => 'fa-cash-register',
         'url' => $b . '/modules/payments/index.php', 'match' => '/payments/',
         'badge' => $pendingPay, 'badge_tone' => 'info'],

        ['key' => 'invoices', 'label' => 'Invoices', 'icon' => 'fa-file-invoice-dollar',
         'url' => $b . '/modules/invoices/index.php', 'match' => '/invoices/',
         'badge' => $unpaidInv, 'badge_tone' => 'info'],

        ['key' => 'quotations', 'label' => 'Quotations', 'icon' => 'fa-file-lines',
         'url' => $b . '/modules/quotations/index.php', 'match' => '/quotations/',
         'badge' => $openQuote, 'badge_tone' => 'info'],

        ['key' => 'lpo', 'label' => 'LPOs', 'icon' => 'fa-truck-ramp-box',
         'url' => $b . '/modules/lpo/index.php', 'match' => '/lpo/',
         'badge' => $openLpo, 'badge_tone' => 'info'],

        ['key' => '', 'label' => 'Company Accounts', 'icon' => 'fa-building-columns',
         'url' => $b . '/modules/finance/accounts.php', 'match' => ['/finance/accounts.php', '/finance/statement.php'],
         'allow' => canAccess('payments') || canAccess('expenses')],

        ['key' => 'expenses', 'label' => 'Expenses', 'icon' => 'fa-receipt',
         'url' => $b . '/modules/expenses/index.php', 'match' => '/expenses/'],

        ['key' => 'reports', 'label' => 'Reports', 'icon' => 'fa-chart-column',
         'url' => $b . '/modules/finance/reports.php', 'match' => '/finance/report',
         'allow' => canAccess('reports') && (canAccess('invoices') || canAccess('quotations') || canAccess('lpo') || canAccess('expenses') || canAccess('payments'))],

        ['key' => 'cars', 'label' => 'Vehicle Stock', 'icon' => 'fa-car-side',
         'url' => $b . '/modules/cars/index.php', 'match' => '/cars/',
         'badge' => $inStock, 'badge_tone' => 'info'],

        ['key' => 'car_costs', 'label' => 'Vehicle Costs', 'icon' => 'fa-screwdriver-wrench',
         'url' => $b . '/modules/car_costs/index.php', 'match' => '/car_costs/'],

        ['key' => 'settings', 'label' => 'Reminder Settings', 'icon' => 'fa-sliders',
         'url' => $b . '/modules/finance/settings.php', 'match' => '/finance/settings.php'],
    ];
}

/** Renders the Workshop-matched Finance portal sidebar. */
function finSidebar(): void
{
    $company = getSetting('company_name', 'Mascardi');
    $support = getSetting('company_phone', '');
    $uri     = (string)($_SERVER['REQUEST_URI'] ?? '');
    $b       = BASE_URL;
    ?>
  <!-- ── Finance Sidebar (Workshop layout) ────────────────── -->
  <div class="wk-scrim" id="wkScrim" hidden></div>
  <aside class="wk-side" id="wkSide">
    <a class="wk-brand" href="<?= $b ?>/modules/finance/index.php">
        <span class="wk-brand-mark"><i class="fa fa-coins" aria-hidden="true"></i></span>
        <span class="wk-brand-text">
            <strong><?= e($company) ?></strong>
            <span>Finance</span>
        </span>
    </a>

    <nav class="wk-nav" aria-label="Finance">
    <?php foreach (finNav() as $item):
        if (array_key_exists('allow', $item) && !$item['allow']) continue;
        if ($item['key'] !== '' && !canAccess($item['key'])) continue;

        $on = false;
        foreach ((array)$item['match'] as $m) {
            if (str_contains($uri, $m)) { $on = true; break; }
        }
        if (!$on && $item['label'] === 'Dashboard' && preg_match('~/modules/finance/(\?|$)~', $uri)) {
            $on = true;
        }
        $badge = (int)($item['badge'] ?? 0);
        $tone  = ($item['badge_tone'] ?? 'info') === 'bad' ? 'bad' : 'info';
    ?>
        <a class="wk-nav-item<?= $on ? ' on' : '' ?>" href="<?= e($item['url']) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
            <i class="fa <?= e($item['icon']) ?>" aria-hidden="true"></i>
            <span><?= e($item['label']) ?></span>
            <?php if ($badge > 0): ?>
            <span class="wk-nav-badge wk-nav-badge-<?= $tone ?>"><?= $badge ?></span>
            <?php endif; ?>
        </a>
        <?php /* Pages that belong to an item, drawn under it as the workshop
                 menu draws its own (modules/workshop/_shell.php). */
        if (!empty($item['children'])): ?>
        <div class="wk-sub">
            <?php foreach ($item['children'] as $c):
                $con = false;
                foreach ((array)$c['match'] as $m) {
                    if (str_contains($uri, $m)) { $con = true; break; }
                }
            ?>
            <a class="wk-sub-item<?= $con ? ' on' : '' ?>" href="<?= e($c['url']) ?>"<?= $con ? ' aria-current="page"' : '' ?>>
                <span class="wk-sub-dot" aria-hidden="true"></span><?= e($c['label']) ?>
            </a>
            <?php endforeach; ?>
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
        <?php if (!finIsHome()): ?>
        <a class="wk-leave" href="<?= $b ?>/modules/finance/leave.php">
            <i class="fa fa-arrow-left-long" aria-hidden="true"></i> Back to the main system
        </a>
        <?php endif; ?>
        <svg class="wk-side-art" viewBox="0 0 240 40" preserveAspectRatio="none" aria-hidden="true" focusable="false">
            <path d="M0 30 L42 22 L76 26 L112 14 L152 19 L190 9 L240 13"
                  fill="none" stroke="currentColor" stroke-width="2"
                  stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </div>
  </aside>
    <?php
}

} // function_exists('finNav')

