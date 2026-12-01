<?php
/**
 * The roles this system has, in one place.
 *
 * There used to be two lists: one in add.php and one in edit.php, each hand
 * written, and they had drifted — super_admin existed in the editor and not in
 * the form that creates people, so the top role could be granted to somebody
 * who already existed and never given to anybody new. The role descriptions
 * were a third list, in JavaScript, which is how "Super Admin" came to be
 * described as "same as Admin" while the two had started to mean different
 * things.
 *
 * One list now, read by both forms and by the description panel.
 */

/**
 * The top of the tree.
 *
 * Super Admin is the role with everything: hasRole(), canAccess() and
 * canWrite() all answer true for it on every module, and it is the one account
 * that may be sent copies of its sign-in codes (see includes/otp.php).
 *
 * Admin is the same authority — includes/auth.php has treated the two as one
 * level since long before this file — and is kept because most of this
 * install's accounts have it. What separates them is not power but custody:
 * only a Super Admin may hand out or take away the Super Admin role.
 */
const ROLE_TOP = 'super_admin';

/**
 * @return array<string, array{group:string, label:string, desc:string}>
 */
function userRoles(): array
{
    return [
        'super_admin' => ['Administration', 'Super Admin — the whole system',
            'Everything, everywhere, with nothing withheld. Only a Super Admin can grant or '
            . 'remove this role, and the system will not let you remove the last one.'],
        'admin' => ['Administration', 'Admin — full unrestricted access',
            'Full unrestricted access. The permissions below do not apply to an Admin. Cannot '
            . 'grant or remove the Super Admin role.'],
        'general_manager' => ['Administration', 'General Manager',
            'Broad management access across all departments.'],
        'supervisor' => ['Administration', 'Supervisor (location-scoped)',
            'Oversees a specific location: cars, staff, service bookings, quick assessments, '
            . 'quotations and invoices.'],

        'sales_manager' => ['Sales & Client Relations', 'Sales Manager',
            'Manages the sales team, pipeline, quotations, invoices and reporting.'],
        'sales_officer' => ['Sales & Client Relations', 'Sales Officer',
            'Manages invoices, quotations, payment collection and the sales pipeline.'],
        'sales_person' => ['Sales & Client Relations', 'Sales Person',
            'Handles client interactions, bookings, quick assessments and the sales pipeline.'],
        'customer_relations' => ['Sales & Client Relations', 'Customer Relations',
            'Manages client relationships — CRM, clients, and can view all cars.'],
        'receptionist' => ['Sales & Client Relations', 'Receptionist / Front Desk',
            'Front desk — client check-ins, service bookings and quick assessments.'],

        'finance_manager' => ['Finance', 'Finance Manager',
            'Full financial access — payments, invoices, expenses, payroll and reports.'],
        'accountant' => ['Finance', 'Accountant',
            'Accounting access — invoices, payments, expenses, reports and cost analysis.'],
        'cashier' => ['Finance', 'Cashier',
            'Handles payments and installment collection.'],

        'workshop_manager' => ['Workshop & Operations', 'Workshop Manager',
            'Manages the full workshop — jobs, mechanics, assessments, inventory, attendance and payroll.'],
        'mechanic' => ['Workshop & Operations', 'Mechanic',
            'Accesses assigned job cards and performs vehicle assessments.'],
        'driver' => ['Workshop & Operations', 'Driver',
            'Field staff — limited access to car records and pre-departure assessments.'],
        'inventory_manager' => ['Workshop & Operations', 'Inventory Manager',
            'Manages parts stock, supplier orders and purchase requisitions.'],
        'procurement_officer' => ['Workshop & Operations', 'Procurement Officer',
            'Handles purchasing — LPOs, suppliers, parts requests and stock.'],

        'hr_manager' => ['Human Resources', 'HR Manager',
            'Full HR portal — employee records, attendance, leave, documents and payroll.'],

        'visitor_book' => ['Reception kiosk', 'Visitors Book (kiosk only)',
            'Reaches the visitors book and nothing else. For the unattended screen in reception.'],

        'manager' => ['Legacy', 'Manager (legacy)',
            'Legacy broad-access role. Consider moving the account to a specific role.'],
    ];
}

/** The roles grouped the way the form shows them, in the order declared. */
function userRoleGroups(): array
{
    $out = [];
    foreach (userRoles() as $key => [$group, $label, $desc]) {
        $out[$group][$key] = $label;
    }
    return $out;
}

/** Whether a posted value is a role at all. */
function isUserRole(string $role): bool
{
    return isset(userRoles()[$role]);
}

/** The description map the form's JavaScript shows under the select. */
function userRoleDescriptions(): array
{
    $out = [];
    foreach (userRoles() as $key => [$group, $label, $desc]) $out[$key] = $desc;
    return $out;
}

/**
 * Renders the role <select>'s option groups.
 *
 * $selected is the value to mark; $lockTop hides the top role from somebody who
 * is not allowed to hand it out, so it cannot be chosen by accident and then
 * rejected on save. A user who already holds it keeps it visible, otherwise
 * editing their name would show a select that does not include what they are.
 */
function userRoleOptions(string $selected, bool $mayGrantTop): string
{
    $html = '';
    foreach (userRoleGroups() as $group => $roles) {
        $opts = '';
        foreach ($roles as $key => $label) {
            if ($key === ROLE_TOP && !$mayGrantTop && $selected !== ROLE_TOP) continue;
            $opts .= '<option value="' . htmlspecialchars($key, ENT_QUOTES) . '"'
                   . ($selected === $key ? ' selected' : '')
                   . ($key === ROLE_TOP && !$mayGrantTop ? ' disabled' : '')
                   . '>' . htmlspecialchars($label, ENT_QUOTES) . '</option>';
        }
        if ($opts === '') continue;
        $html .= '<optgroup label="' . htmlspecialchars($group, ENT_QUOTES) . '">' . $opts . '</optgroup>';
    }
    return $html;
}

/** How many super admins the system has, counting only accounts that can sign in. */
function topRoleCount(PDO $db, ?int $excludingId = null): int
{
    try {
        $sql = "SELECT COUNT(*) FROM users WHERE role = ? AND status = 'active'";
        $args = [ROLE_TOP];
        if ($excludingId !== null) { $sql .= " AND id <> ?"; $args[] = $excludingId; }
        $st = $db->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    } catch (\Throwable $e) { return 0; }
}

/** Whether the person signed in may hand out or take away the top role. */
function mayGrantTopRole(): bool
{
    return authRole() === ROLE_TOP;
}

/**
 * Decides the role a save should store, and why if it refuses.
 *
 * Three rules, each of which exists because of a way somebody can lock
 * themselves or everybody else out:
 *
 *   · Editing your own account never changes your own role. It used to set it
 *     to 'admin' outright, so a Super Admin who corrected their phone number
 *     was quietly demoted and had no way back — only a Super Admin can grant
 *     the role, and they had just stopped being one.
 *   · Only a Super Admin may grant or remove Super Admin. Otherwise an Admin
 *     could promote themselves into the one role that receives copies of other
 *     people's sign-in codes.
 *   · The last Super Admin cannot be demoted or deactivated. There would be
 *     nobody left who could appoint another.
 *
 * @return array{role:string, error:string}
 */
function resolveRoleChange(PDO $db, array $user, string $posted, bool $isSelf, string $newStatus = 'active'): array
{
    $current = (string)$user['role'];

    if ($isSelf) return ['role' => $current, 'error' => ''];
    if ($posted === '' || !isUserRole($posted)) return ['role' => $current, 'error' => ''];
    if ($posted === $current) {
        // Not a role change, but deactivating the last super admin is the same
        // loss by another route.
        if ($current === ROLE_TOP && $newStatus !== 'active'
            && topRoleCount($db, (int)$user['id']) === 0) {
            return ['role' => $current,
                    'error' => 'This is the only Super Admin. Appoint another before '
                             . 'deactivating this account.'];
        }
        return ['role' => $current, 'error' => ''];
    }

    if (($posted === ROLE_TOP || $current === ROLE_TOP) && !mayGrantTopRole()) {
        return ['role' => $current,
                'error' => 'Only a Super Admin can grant or remove the Super Admin role.'];
    }

    if ($current === ROLE_TOP && topRoleCount($db, (int)$user['id']) === 0) {
        return ['role' => $current,
                'error' => 'This is the only Super Admin. Appoint another before changing '
                         . 'this one\'s role.'];
    }

    return ['role' => $posted, 'error' => ''];
}
