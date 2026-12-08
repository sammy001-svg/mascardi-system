<?php
require_once __DIR__ . '/../../includes/functions.php';
requireRole('admin');
$pageTitle = 'Users';
$db = getDB();

// Auto-migrate columns that may not exist on older installations
try { $db->exec("ALTER TABLE users ADD COLUMN location_id INT NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE users ADD COLUMN profile_image VARCHAR(255) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
// Convert role from ENUM to VARCHAR so new roles (supervisor, etc.) are never silently dropped
try { $db->exec("ALTER TABLE users MODIFY COLUMN role VARCHAR(50) NOT NULL DEFAULT 'mechanic'"); } catch (\Throwable $_) {}

$users = $db->query("SELECT u.*,
    CASE u.linked_type WHEN 'mechanic' THEN m.name ELSE NULL END AS linked_name,
    l.name AS location_name
    FROM users u
    LEFT JOIN mechanics m ON m.id = u.linked_id AND u.linked_type = 'mechanic'
    LEFT JOIN locations l ON l.id = u.location_id
    ORDER BY u.created_at DESC")->fetchAll();

include __DIR__ . '/../../includes/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0"><i class="fa fa-users-gear me-2 text-primary"></i>System Users</h5>
    <a href="add.php" class="btn btn-primary btn-sm"><i class="fa fa-plus me-1"></i>Add User</a>
</div>

<div class="card">
    <div class="card-body p-0">
        <table class="table table-hover mb-0 datatable">
            <thead>
                <tr>
                    <th class="ps-3">Name</th>
                    <th>Username</th>
                    <th>Role</th>
                    <th>Linked To</th>
                    <th>Status</th>
                    <th>Last Login</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                <tr>
                    <td class="ps-3 fw-medium">
                        <?php /* The photo sits beside the name so it is obvious at a
                                 glance who still needs one — the visitors book shows
                                 these to waiting customers. */ ?>
                        <span class="d-inline-flex align-items-center gap-2">
                            <span style="width:30px;height:30px;border-radius:50%;overflow:hidden;
                                         flex:0 0 30px;background:var(--surface-alt,#f1f5f9);
                                         border:1px solid var(--border,#e2e8f0);display:inline-flex;
                                         align-items:center;justify-content:center">
                                <?php if (!empty($u['profile_image'])): ?>
                                <img src="<?= BASE_URL ?>/uploads/profiles/<?= e($u['profile_image']) ?>"
                                     alt="" loading="lazy" style="width:100%;height:100%;object-fit:cover">
                                <?php else: ?>
                                <i class="fa fa-user" style="font-size:12px;color:var(--text-2,#94a3b8)"></i>
                                <?php endif; ?>
                            </span>
                            <?= e($u['name']) ?>
                        </span>
                    </td>
                    <td><code><?= e($u['username']) ?></code></td>
                    <td>
                        <?php
                        $roleColors = [
                            'admin'               => ['danger',    'Admin'],
                            'general_manager'     => ['dark',      'General Manager'],
                            'supervisor'          => ['info',      'Supervisor'],
                            'finance_manager'     => ['warning',   'Finance Manager'],
                            'accountant'          => ['warning',   'Accountant'],
                            'cashier'             => ['warning',   'Cashier'],
                            'sales_manager'       => ['success',   'Sales Manager'],
                            'sales_officer'       => ['info',      'Sales Officer'],
                            'sales_person'        => ['success',   'Sales Person'],
                            'customer_relations'  => ['info',      'Customer Relations'],
                            'receptionist'        => ['secondary', 'Receptionist'],
                            'workshop_manager'    => ['primary',   'Workshop Manager'],
                            'mechanic'            => ['secondary', 'Mechanic'],
                            'driver'              => ['secondary', 'Driver'],
                            'inventory_manager'   => ['primary',   'Inventory Manager'],
                            'procurement_officer' => ['primary',   'Procurement Officer'],
                            'hr_manager'          => ['dark',      'HR Manager'],
                            'manager'             => ['primary',   'Manager (Legacy)'],
                        ];
                        [$rc, $rl] = $roleColors[$u['role']] ?? ['secondary', ucfirst(str_replace('_', ' ', $u['role']))];
                        ?>
                        <span class="badge bg-<?= $rc ?>"><?= $rl ?></span>
                    </td>
                    <td>
                        <?php if ($u['linked_name']): ?>
                        <span class="text-muted small">
                            <i class="fa fa-link me-1"></i><?= e($u['linked_name']) ?>
                            <span class="badge bg-light text-dark border"><?= e($u['linked_type']) ?></span>
                        </span>
                        <?php elseif ($u['location_name']): ?>
                        <span class="text-muted small fw-medium">
                            <i class="fa fa-location-dot me-1 text-primary"></i><?= e($u['location_name']) ?>
                        </span>
                        <?php else: ?>
                        <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td><?= statusBadge($u['status']) ?></td>
                    <td class="text-muted small"><?= $u['last_login'] ? fmtDate($u['last_login'], 'd M Y H:i') : 'Never' ?></td>
                    <td>
                        <div class="d-flex gap-1">
                            <a href="view.php?id=<?= $u['id'] ?>" class="btn btn-xs btn-outline-secondary" title="View account">
                                <i class="fa fa-eye"></i>
                            </a>
                            <a href="edit.php?id=<?= $u['id'] ?>" class="btn btn-xs btn-outline-primary" title="Edit">
                                <i class="fa fa-pen"></i>
                            </a>
                            <?php
                            /* Shown only where it would actually work, so nobody
                               presses it and is told no: a Super Admin, not
                               already acting as somebody, and never on a Super
                               Admin or an account that is switched off. */
                            $__imp = mayImpersonate($db, (int)$u['id']);
                            if ($__imp['ok']): ?>
                            <form method="POST" action="impersonate.php" class="d-inline m-0"
                                  data-confirm="Open <?= e($u['name']) ?>'s account?&#10;&#10;You will see the system exactly as they do. Everything you do will be recorded under your own name, and a band at the top of every page will say whose account you are in.">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="start">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <button class="btn btn-xs btn-outline-warning" type="submit"
                                        title="Open this account without a password">
                                    <i class="fa fa-user-secret"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                            <?php if ($u['id'] !== authUser()['id']): ?>
                            <a href="delete.php?id=<?= $u['id'] ?>" class="btn btn-xs btn-outline-danger confirm-delete">
                                <i class="fa fa-trash"></i>
                            </a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
