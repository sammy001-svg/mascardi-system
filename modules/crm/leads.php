<?php
/**
 * All Leads: every lead a person may see, one card each, four abreast.
 *
 * A card is a customer: the car they are about (its photo, when a car is
 * pinned to the lead), who they are and how to reach them, what the deal is
 * worth and where it stands, and when they are next due a call. From the card:
 * WhatsApp, a call, the next follow-up date, a star to keep them in sight
 * (api/star_lead.php), and, for the General Manager and a Super Admin, delete.
 *
 * Repeats stay out of the grid. One customer is one lead (_dupes.php now stops
 * a second one being made in any way), but the books from before that rule can
 * still hold two or three leads for one phone number or email. The earliest
 * stays in the grid; the others are counted on the Repeated button, which lists
 * every group so somebody can open them and delete the extra ones. That button
 * replaced a scan that notified the managers about the same pairs on every
 * visit to this page.
 *
 * The filters are remembered between visits (_leads_query.php), the export link
 * carries them, and the grid shows 24 cards a page.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/images.php';
// waLinkFor() lives here; every card with a phone number calls it.
require_once __DIR__ . '/crm_helpers.php';
require_once __DIR__ . '/_delete.php';
require_once __DIR__ . '/_leads_query.php';
require_once __DIR__ . '/_dupes.php';
requireLogin();
canAccess('crm') || redirect(BASE_URL . '/index.php');

$db  = getDB();
$me  = authUser();
$uid = (int)$me['id'];
$b   = BASE_URL;

// Data isolation: CRM agents see only their own leads; supervisors see leads for their location
$isCrmAgent   = ($me['role'] === 'customer_relations');
$isSupervisor = ($me['role'] === 'supervisor');
$supLocId     = $isSupervisor ? supervisorLocationId() : null;
$pageTitle    = $isCrmAgent ? 'My Leads' : ($isSupervisor ? 'Location Leads' : 'All Leads');
$canDeleteLeads = leadDeleteAllowed($me);
$canEdit        = canWrite('crm');

// Where a form on this page comes back to: the same page of cards, the starred
// view kept. A bare leads.php puts the remembered filters back, so those
// survive the round trip without being repeated here.
$backTo = static function (): string {
    $q = [];
    if (($p = (int)($_POST['back_p'] ?? 0)) > 1) $q['p'] = $p;
    if (!empty($_POST['back_starred']))          $q['starred'] = 1;
    return 'leads.php' . ($q ? '?' . http_build_query($q) : '');
};

// ─── SINGLE LEAD DELETE (General Manager and Super Admin) ────────────────────
// For duplicates. leadDelete() refuses any lead carrying money or a history,
// so the worst this can do is tidy the list.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_lead') {
    verifyCsrf();
    if (!leadDeleteAllowed($me)) {
        setFlash('danger', 'Only the General Manager or a Super Admin can delete leads.');
        redirect($backTo());
    }
    $delId = (int)($_POST['lead_id'] ?? 0);
    if (!$delId) { setFlash('warning', 'Invalid lead.'); redirect($backTo()); }

    $res = leadDelete($db, $delId);
    if ($res['ok']) {
        setFlash('success', 'Lead "' . $res['name'] . '" deleted.'
            . ($res['freed'] ? ' ' . $res['freed'] . ' is back in stock.' : ''));
    } else {
        setFlash('warning', 'Cannot delete "' . ($res['name'] ?: 'that lead') . '". '
            . $res['error'] . ' Mark it Lost instead — that keeps the record.');
    }
    redirect($backTo());
}
// ─── END DELETE HANDLER ─────────────────────────────────────────────────────

// ─── BULK ACTION POST HANDLER ────────────────────────────────────────────────
// Also answers the calendar button on a card, which posts bulk_followup for
// one lead.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['bulk_action'])) {
    $bulkAction = $_POST['bulk_action'];
    $leadIds    = isset($_POST['lead_ids']) && is_array($_POST['lead_ids'])
                    ? array_values(array_filter(array_map('intval', $_POST['lead_ids'])))
                    : [];

    if (empty($leadIds)) {
        setFlash('warning', 'No leads selected.');
        redirect($backTo());
    }

    // Build per-ID placeholders
    $placeholders = implode(',', array_fill(0, count($leadIds), '?'));

    // Restrict bulk updates to owned/location-scoped leads
    if ($isCrmAgent) {
        $ownerClause = " AND assigned_to = $uid";
    } elseif ($isSupervisor) {
        $ownerClause = $supLocId
            ? " AND assigned_to IN (SELECT id FROM users WHERE location_id = " . (int)$supLocId . ")"
            : " AND 1 = 0";
    } else {
        $ownerClause = '';
    }

    if ($bulkAction === 'bulk_reassign') {
        if ($isCrmAgent) {
            setFlash('danger', 'You do not have permission to reassign leads.');
            redirect($backTo());
        }
        $reassignTo = (int)($_POST['reassign_to'] ?? 0);
        if (!$reassignTo) {
            setFlash('warning', 'Please select a staff member to assign to.');
            redirect($backTo());
        }
        try {
            $stmt = $db->prepare("UPDATE crm_leads SET assigned_to = ?, updated_at = NOW() WHERE id IN ($placeholders)");
            $stmt->execute(array_merge([$reassignTo], $leadIds));
            setFlash('success', count($leadIds) . ' lead(s) reassigned successfully.');
        } catch (\Throwable $e) {
            setFlash('danger', 'Reassign failed: ' . $e->getMessage());
        }
        redirect($backTo());
    }

    if ($bulkAction === 'bulk_stage') {
        $validStages = ['hot','lukewarm','cold','lost','reserved','delivered'];
        $newStage    = $_POST['bulk_stage'] ?? '';
        if (!in_array($newStage, $validStages, true)) {
            setFlash('warning', 'Please select a valid stage.');
            redirect($backTo());
        }
        try {
            $stmt = $db->prepare("UPDATE crm_leads SET stage = ?, updated_at = NOW() WHERE id IN ($placeholders)$ownerClause");
            $stmt->execute(array_merge([$newStage], $leadIds));
            setFlash('success', count($leadIds) . ' lead(s) updated to stage "' . htmlspecialchars($newStage) . '".');
        } catch (\Throwable $e) {
            setFlash('danger', 'Stage update failed: ' . $e->getMessage());
        }
        redirect($backTo());
    }

    if ($bulkAction === 'bulk_followup') {
        $newDate = $_POST['bulk_followup_date'] ?? '';
        if (!$newDate || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate)) {
            setFlash('warning', 'Please select a valid follow-up date.');
            redirect($backTo());
        }
        try {
            $stmt = $db->prepare("UPDATE crm_leads SET follow_up_date = ?, updated_at = NOW() WHERE id IN ($placeholders)$ownerClause");
            $stmt->execute(array_merge([$newDate], $leadIds));
            setFlash('success', (count($leadIds) === 1 ? 'Next follow-up set for ' : count($leadIds) . ' leads: follow-up set for ')
                . date('D j M Y', strtotime($newDate)) . '.');
        } catch (\Throwable $e) {
            setFlash('danger', 'Follow-up update failed: ' . $e->getMessage());
        }
        redirect($backTo());
    }

    if ($bulkAction === 'bulk_export') {
        // Source labels needed for export output
        $exportSources = leadsSources();
        try {
            $extraOwner = $isCrmAgent ? " AND l.assigned_to = $uid" : '';
            $stmt = $db->prepare("
                SELECT l.name, l.phone, l.email, l.source, l.campaign, l.stage,
                       l.interested_in, l.budget, l.follow_up_date, l.created_at,
                       u.name AS assigned_name
                FROM crm_leads l
                LEFT JOIN users u ON u.id = l.assigned_to
                WHERE l.id IN ($placeholders)$extraOwner
                ORDER BY l.created_at DESC
            ");
            $stmt->execute($leadIds);
            $exportLeads = $stmt->fetchAll();
        } catch (\Throwable $e) {
            $exportLeads = [];
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="leads_export_' . date('Ymd_His') . '.csv"');
        header('Pragma: no-cache');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Name','Phone','Email','Source','Campaign','Stage','Interested In','Budget','Follow-up Date','Assigned To','Added Date']);
        foreach ($exportLeads as $row) {
            fputcsv($out, [
                $row['name'],
                $row['phone'],
                $row['email'],
                $exportSources[$row['source']] ?? $row['source'],
                $row['campaign'] ?? '',
                $row['stage'],
                $row['interested_in'],
                $row['budget'],
                $row['follow_up_date'],
                $row['assigned_name'],
                $row['created_at'],
            ]);
        }
        fclose($out);
        exit;
    }

    // Unknown bulk action — redirect cleanly
    redirect($backTo());
}
// ─── END BULK ACTION HANDLER ─────────────────────────────────────────────────

// Inline migrations: silent no-ops once they have run.
foreach ([
    "ALTER TABLE crm_leads ADD COLUMN campaign VARCHAR(150) NULL DEFAULT NULL",
    "ALTER TABLE crm_leads ADD COLUMN last_notified_date DATE NULL DEFAULT NULL",
    "ALTER TABLE crm_leads ADD COLUMN pinned_car_id INT NULL DEFAULT NULL",
    "ALTER TABLE crm_leads ADD COLUMN lead_score TINYINT UNSIGNED DEFAULT 0",
    "CREATE TABLE IF NOT EXISTS crm_lead_stars (
        user_id    INT       NOT NULL,
        lead_id    INT       NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, lead_id),
        INDEX idx_lead (lead_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
] as $__mig) {
    try { $db->exec($__mig); } catch (\Throwable $_) {}
}

// Today by the database's clock, which runs on Nairobi time; PHP's runs on UTC.
try { $today = (string)$db->query("SELECT CURDATE()")->fetchColumn(); } catch (\Throwable $_) { $today = date('Y-m-d'); }

// The filters, remembered between visits. Somebody who filtered to one
// agent's overdue leads, opened one and came back used to find the whole book
// again, and filtered a second time; now the set is put back and only Clear
// empties it. leadsStickyFilters() decides, so the export agrees.
$leadScope = leadsScope($me, $supLocId);
$leadF     = leadsStickyFilters($_GET, $leadScope);

$filterStage    = $leadF['stage'];
$filterSource   = $leadF['source'];
$filterCampaign = $leadF['campaign'];
$filterUser     = (int)$leadF['assigned'];
$search         = $leadF['q'];
$filterFrom     = $leadF['date_from'];
$filterTo       = $leadF['date_to'];
$sortBy         = $leadF['sort'];
// Starred is a view of one's own, not a filter of the book: it rides in the
// link rather than the remembered set, and the export ignores it.
$starOnly       = !empty($_GET['starred']);

// ── Repeats ───────────────────────────────────────────────────────────────────
// Groups of leads sharing a phone number or an email, within what this person
// may see (an agent's repeats are among their own leads). The earliest lead of
// a group stays in the grid; every other one is hidden from it and listed under
// the Repeated button. A lead in two groups (one shares its phone with an older
// lead, the other its email) is hidden if either group has an older lead.
$scopeQ    = leadsWhere(leadsReadFilters([], $leadScope), $leadScope);
$dupGroups = crmDuplicateGroups($db, $scopeQ['sql'], $scopeQ['params'], 300);
$repeatIds = [];
foreach ($dupGroups as $g) {
    $ids  = array_map(static fn($r) => (int)$r['id'], $g['leads']);
    $keep = min($ids);
    foreach ($ids as $gid) {
        if ($gid !== $keep) $repeatIds[$gid] = true;
    }
}
$repeatN = count($repeatIds);

// What the grid shows: the filters, less the repeats, and the starred view.
$extraSql  = [];
$extraArgs = [];
if ($repeatIds) {
    $extraSql[] = 'l.id NOT IN (' . implode(',', array_map('intval', array_keys($repeatIds))) . ')';
}
if ($starOnly) {
    $extraSql[]  = 'EXISTS (SELECT 1 FROM crm_lead_stars s WHERE s.lead_id = l.id AND s.user_id = ?)';
    $extraArgs[] = $uid;
}
$narrow = static function (array $q) use ($extraSql, $extraArgs): array {
    return [
        'sql'    => $q['sql'] . ($extraSql ? ' AND ' . implode(' AND ', $extraSql) : ''),
        'params' => array_merge($q['params'], $extraArgs),
    ];
};
$listQ = $narrow(leadsWhere($leadF, $leadScope));
// The same without the stage, for the stage tabs and the figures above them.
$tabQ  = $narrow(leadsWhere(array_merge($leadF, ['stage' => '']), $leadScope));

$isOpen = static fn(string $s): bool => !in_array($s, ['lost', 'delivered'], true);

// ── The stage tabs and the figures ────────────────────────────────────────────
$stageN    = [];
$allN      = 0;
$dueN      = 0;
$openValue = 0.0;
try {
    $st = $db->prepare("SELECT l.stage, COUNT(*) AS n,
                               SUM(l.follow_up_date IS NOT NULL AND l.follow_up_date <= CURDATE()) AS due,
                               COALESCE(SUM(l.budget), 0) AS value
                          FROM crm_leads l
                         WHERE {$tabQ['sql']}
                      GROUP BY l.stage");
    $st->execute($tabQ['params']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = (string)$r['stage'];
        $stageN[$s] = (int)$r['n'];
        $allN      += (int)$r['n'];
        if ($isOpen($s)) {
            $dueN      += (int)$r['due'];
            $openValue += (float)$r['value'];
        }
    }
} catch (\Throwable $e) {
    error_log('leads tabs: ' . $e->getMessage());
}

$starN = 0;
try {
    $st = $db->prepare("SELECT COUNT(*) FROM crm_lead_stars s JOIN crm_leads l ON l.id = s.lead_id
                         WHERE s.user_id = ? AND {$scopeQ['sql']}");
    $st->execute(array_merge([$uid], $scopeQ['params']));
    $starN = (int)$st->fetchColumn();
} catch (\Throwable $_) {}

// ── This page of cards ────────────────────────────────────────────────────────
$perPage = 24;
$total   = $filterStage !== '' ? (int)($stageN[$filterStage] ?? 0) : $allN;
$pages   = max(1, (int)ceil($total / $perPage));
$page    = min($pages, max(1, (int)($_GET['p'] ?? 1)));
$offset  = ($page - 1) * $perPage;

$leads = [];
try {
    $st = $db->prepare("
        SELECT l.*, u.name AS assigned_name,
               c.make AS car_make, c.model AS car_model, c.year AS car_year,
               c.registration_number AS car_reg,
               DATEDIFF(l.follow_up_date, CURDATE())   AS fu_in,
               DATEDIFF(CURDATE(), DATE(l.created_at)) AS age_days
          FROM crm_leads l
          LEFT JOIN users u ON u.id = l.assigned_to
          LEFT JOIN cars  c ON c.id = l.pinned_car_id
         WHERE {$listQ['sql']}
         ORDER BY " . leadsOrder($sortBy) . "
         LIMIT $perPage OFFSET $offset");
    $st->execute($listQ['params']);
    $leads = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    error_log('leads list: ' . $e->getMessage());
}

// The photo of each pinned car: its first, in the order the car's gallery
// keeps (includes/car_images.php), with a plainer order if that column is
// missing on an older database.
$photos = [];
$carIds = array_values(array_unique(array_filter(array_map(static fn($l) => (int)($l['pinned_car_id'] ?? 0), $leads))));
if ($carIds) {
    $inCars = implode(',', $carIds);
    foreach (['ORDER BY car_id, sort_order ASC, is_primary DESC, id ASC', 'ORDER BY car_id, is_primary DESC, id ASC'] as $ord) {
        try {
            foreach ($db->query("SELECT car_id, file_path FROM car_images WHERE car_id IN ($inCars) $ord")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $photos[(int)$r['car_id']] ??= (string)$r['file_path'];
            }
            break;
        } catch (\Throwable $_) {
            $photos = [];
        }
    }
}

// Starred by this person, and gone quiet: a week old with nothing logged in a week.
$pageIds      = array_map(static fn($l) => (int)$l['id'], $leads);
$inPage       = $pageIds ? implode(',', $pageIds) : '0';
$starred      = [];
$staleLeadIds = [];
$staleSql     = "l.stage NOT IN ('lost','delivered')
                 AND l.created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)
                 AND NOT EXISTS (SELECT 1 FROM crm_activities a
                                  WHERE a.lead_id = l.id AND a.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY))";
if ($pageIds) {
    try {
        $st = $db->prepare("SELECT lead_id FROM crm_lead_stars WHERE user_id = ? AND lead_id IN ($inPage)");
        $st->execute([$uid]);
        $starred = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    } catch (\Throwable $_) {}
    try {
        $staleLeadIds = array_flip(array_map('intval',
            $db->query("SELECT l.id FROM crm_leads l WHERE l.id IN ($inPage) AND $staleSql")->fetchAll(PDO::FETCH_COLUMN)));
    } catch (\Throwable $_) {}
}
$staleN = 0;
try {
    $st = $db->prepare("SELECT COUNT(*) FROM crm_leads l WHERE {$listQ['sql']} AND $staleSql");
    $st->execute($listQ['params']);
    $staleN = (int)$st->fetchColumn();
} catch (\Throwable $_) {}

// Who leads can be reassigned to (the bar for picked cards): CRM agents see
// none; supervisors see only their location's users; managers see all.
$salesUsers = [];
$crStaff = [];
$campaignOptions = [];
try {
    if ($isCrmAgent) {
        $salesUsers = [];
    } elseif ($isSupervisor && $supLocId) {
        $salesUsers = $db->query("SELECT id, name FROM users WHERE status='active' AND location_id = " . (int)$supLocId . " ORDER BY name")->fetchAll();
    } else {
        $salesUsers = $db->query("SELECT id, name FROM users WHERE status='active' ORDER BY name")->fetchAll();
    }

    // The staff filter lists Customer Relations only: they are the ones who
    // work leads, and a list of every account (reception, the super admin,
    // the visitors book) buried them. Same location rule as above.
    if (!$isCrmAgent && (!$isSupervisor || $supLocId)) {
        $crStaff = $db->query("SELECT id, name FROM users
                                WHERE status = 'active' AND role = 'customer_relations'"
                            . ($isSupervisor ? " AND location_id = " . (int)$supLocId : '') . "
                             ORDER BY name")->fetchAll();
        // A remembered filter on somebody outside that list stays visible, so
        // the box never reads "All staff" while the list is narrowed to one.
        if ($filterUser > 0 && !in_array($filterUser, array_map(static fn($u) => (int)$u['id'], $crStaff), true)) {
            $st = $db->prepare("SELECT id, name FROM users WHERE id = ?");
            $st->execute([$filterUser]);
            if ($row = $st->fetch()) $crStaff[] = $row;
        }
    }

    // Distinct campaigns for the campaign filter dropdown
    if ($isCrmAgent) {
        $campaignScope = "AND assigned_to = $uid";
    } elseif ($isSupervisor && $supLocId) {
        $campaignScope = "AND assigned_to IN (SELECT id FROM users WHERE location_id = " . (int)$supLocId . ")";
    } else {
        $campaignScope = '';
    }
    $campaignOptions = $db->query("
        SELECT DISTINCT campaign FROM crm_leads
        WHERE campaign IS NOT NULL AND campaign <> '' $campaignScope
        ORDER BY campaign ASC
    ")->fetchAll(PDO::FETCH_COLUMN);
} catch (\Throwable $_) {}

$stages  = leadsStages();
$sources = leadsSources();

// ── Words and pictures for the cards ──────────────────────────────────────────
$stageMeta = [
    'new'          => ['New',          'fa-star'],
    'hot'          => ['Hot',          'fa-fire'],
    'lukewarm'     => ['Lukewarm',     'fa-temperature-half'],
    'cold'         => ['Cold',         'fa-snowflake'],
    'reserved'     => ['Reserved',     'fa-bookmark'],
    'import_order' => ['Import order', 'fa-ship'],
    'delivered'    => ['Delivered',    'fa-circle-check'],
    'lost'         => ['Lost',         'fa-circle-xmark'],
];
/** [label, icon, tone class suffix] for a stage, known or not. */
$stageOf = static function (string $s) use ($stageMeta): array {
    if (isset($stageMeta[$s])) return [$stageMeta[$s][0], $stageMeta[$s][1], $s];
    return [ucwords(str_replace('_', ' ', $s)) ?: 'Unknown', 'fa-circle', 'other'];
};
// The tabs: the everyday stages always, New and Import order when they hold
// leads, and any stage the books use that this page has no word for.
$tabs = [];
foreach (array_keys($stageMeta) as $k) {
    if (in_array($k, ['new', 'import_order'], true) && empty($stageN[$k]) && $filterStage !== $k) continue;
    $tabs[] = $k;
}
foreach (array_keys($stageN) as $k) {
    if (!isset($stageMeta[$k])) $tabs[] = $k;
}

/**
 * A link to this page with some of the view changed: a stage tab, a page
 * number, the starred view. It always carries the stage box, empty or not: a
 * link without any filter box is read as somebody arriving at the page, and
 * gets the remembered filters put back over it.
 */
$linkTo = static function (array $over = []) use ($leadF, $leadScope, $starOnly): string {
    $star = array_key_exists('starred', $over) ? (bool)$over['starred'] : $starOnly;
    $p    = (int)($over['p'] ?? 1);
    unset($over['starred'], $over['p']);
    parse_str(ltrim(leadsFilterQuery(array_merge($leadF, $over), $leadScope), '?'), $q);
    $q = ['stage' => (string)($q['stage'] ?? '')] + $q;
    if ($star)  $q['starred'] = 1;
    if ($p > 1) $q['p'] = $p;
    return 'leads.php?' . http_build_query($q);
};

$initials = static function (string $name): string {
    $out = '';
    foreach (array_slice(preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $w) {
        $out .= mb_strtoupper(mb_substr($w, 0, 1));
    }
    return $out !== '' ? $out : '?';
};
$ago = static function ($d): string {
    if ($d === null || $d === '') return '';
    $d = (int)$d;
    if ($d <= 0)   return 'today';
    if ($d === 1)  return 'yesterday';
    if ($d < 30)   return $d . ' days ago';
    if ($d < 365)  { $m = intdiv($d, 30);  return $m . ' month' . ($m > 1 ? 's' : '') . ' ago'; }
    $y = intdiv($d, 365);
    return $y . ' year' . ($y > 1 ? 's' : '') . ' ago';
};
$short = static function (float $v): string {
    $trim = static fn(string $s): string => rtrim(rtrim($s, '0'), '.');
    if ($v >= 1e9) return 'KES ' . $trim(number_format($v / 1e9, 1)) . 'B';
    if ($v >= 1e6) return 'KES ' . $trim(number_format($v / 1e6, 1)) . 'M';
    if ($v >= 1e4) return 'KES ' . number_format($v / 1e3) . 'K';
    return 'KES ' . number_format($v);
};

$listTitle = $isCrmAgent ? 'My Leads' : ($isSupervisor ? 'Location Leads' : 'All Leads');
$fromN     = $total ? $offset + 1 : 0;
$toN       = min($total, $offset + count($leads));
$hasDates  = $filterFrom !== '' || $filterTo !== '';

$pageStyles = ['leads.css'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="ld" id="ld" data-starred="<?= $starOnly ? '1' : '0' ?>">

<!-- ── Title and what can be done from here ─────────────────────────────── -->
<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-address-card" aria-hidden="true"></i></span>
        <div>
            <h1><?= e($listTitle) ?> <span class="n"><?= number_format($allN) ?></span></h1>
            <p><?= $isCrmAgent ? 'Every customer assigned to you, one card each.' : 'Every customer on the books, one card each.' ?></p>
        </div>
    </div>
    <div class="ld-actions">
        <?php if ($isCrmAgent): ?>
        <a href="my_dashboard.php" class="ld-btn"><i class="fa fa-gauge-high"></i>Dashboard</a>
        <?php endif; ?>
        <a href="index.php" class="ld-btn"><i class="fa fa-table-columns"></i>Pipeline</a>
        <?php if ($repeatN): ?>
        <button type="button" class="ld-btn repeat" data-bs-toggle="modal" data-bs-target="#ldRepeatModal"
                title="Leads that share a phone number or an email with an earlier lead. They are kept out of the cards.">
            <i class="fa fa-clone"></i>Repeated <span class="c"><?= $repeatN ?></span>
        </button>
        <?php endif; ?>
        <?php if ($staleN): ?>
        <a href="my_tasks.php?tab=stale" class="ld-btn gold" title="A week old with nothing logged in the last 7 days">
            <i class="fa fa-hourglass-half"></i>Going cold <span class="c"><?= $staleN ?></span>
        </a>
        <?php endif; ?>
        <?php /* The filters ride along in the link, so what downloads is what is
                 on screen even for somebody who bookmarks this. */ ?>
        <a href="export_leads.php<?= e(leadsFilterQuery($leadF, $leadScope)) ?>" class="ld-btn"
           title="The leads under these filters, as an Excel sheet">
            <i class="fa fa-file-excel"></i>Export
        </a>
        <?php if ($canEdit): ?>
        <a href="import_leads.php" class="ld-btn"><i class="fa fa-file-import"></i>Import</a>
        <a href="add_lead.php" class="ld-btn primary"><i class="fa fa-plus"></i>New lead</a>
        <?php endif; ?>
    </div>
</header>

<!-- ── The figures ──────────────────────────────────────────────────────── -->
<section class="ld-stats" aria-label="Summary">
    <div class="ld-stat t-wine">
        <span class="ic"><i class="fa fa-users"></i></span>
        <div><b><?= number_format($allN) ?></b><span><?= $starOnly ? 'Starred leads' : 'Leads in view' ?></span></div>
    </div>
    <a class="ld-stat t-coral" href="<?= e($linkTo(['stage' => 'hot'])) ?>">
        <span class="ic"><i class="fa fa-fire"></i></span>
        <div><b><?= number_format((int)($stageN['hot'] ?? 0)) ?></b><span>Hot right now</span></div>
    </a>
    <a class="ld-stat t-gold" href="<?= e($linkTo(['sort' => 'overdue'])) ?>" title="Follow-ups due today or already past, on leads still open">
        <span class="ic"><i class="fa fa-bell"></i></span>
        <div><b><?= number_format($dueN) ?></b><span>Due or overdue</span></div>
    </a>
    <div class="ld-stat t-emerald" title="The budgets of the leads still open: <?= e('KES ' . number_format($openValue)) ?>">
        <span class="ic"><i class="fa fa-sack-dollar"></i></span>
        <div><b><?= e($short($openValue)) ?></b><span>Open pipeline</span></div>
    </div>
    <a class="ld-stat t-sapphire" href="<?= e($linkTo(['starred' => !$starOnly])) ?>">
        <span class="ic"><i class="fa fa-star"></i></span>
        <div><b id="ldStarN"><?= number_format($starN) ?></b><span><?= $starOnly ? 'Starred · show all' : 'Starred by you' ?></span></div>
    </a>
</section>

<!-- ── Stages ───────────────────────────────────────────────────────────── -->
<nav class="ld-tabs" aria-label="Stages">
    <a class="ld-tab s-all<?= $filterStage === '' ? ' on' : '' ?>" href="<?= e($linkTo(['stage' => ''])) ?>"
       <?= $filterStage === '' ? 'aria-current="page"' : '' ?>>
        <span class="dot"></span>All<b><?= number_format($allN) ?></b>
    </a>
    <?php foreach ($tabs as $k): [$lbl, , $tone] = $stageOf($k); $on = $filterStage === $k; ?>
    <a class="ld-tab s-<?= e($tone) ?><?= $on ? ' on' : '' ?>" href="<?= e($linkTo(['stage' => $k])) ?>"
       <?= $on ? 'aria-current="page"' : '' ?>>
        <span class="dot"></span><?= e($lbl) ?><b><?= number_format((int)($stageN[$k] ?? 0)) ?></b>
    </a>
    <?php endforeach; ?>
</nav>

<!-- ── Search and filters ───────────────────────────────────────────────── -->
<form method="GET" class="ld-bar" id="ldFilters" role="search">
    <input type="hidden" name="stage" value="<?= e($filterStage) ?>">
    <?php if ($starOnly): ?><input type="hidden" name="starred" value="1"><?php endif; ?>
    <div class="ld-search">
        <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" class="form-control" placeholder="Search name, phone, email, car, campaign…"
               value="<?= e($search) ?>" aria-label="Search leads">
    </div>
    <select name="source" class="form-select" aria-label="Source" data-autosubmit>
        <option value="">All sources</option>
        <?php foreach ($sources as $k => $lbl): ?>
        <option value="<?= e($k) ?>" <?= $filterSource === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
        <?php endforeach; ?>
    </select>
    <?php if ($campaignOptions): ?>
    <select name="campaign" class="form-select" aria-label="Campaign" data-autosubmit>
        <option value="">All campaigns</option>
        <?php foreach ($campaignOptions as $c): ?>
        <option value="<?= e($c) ?>" <?= $filterCampaign === $c ? 'selected' : '' ?>><?= e($c) ?></option>
        <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <?php if (!$isCrmAgent): ?>
    <select name="assigned" class="form-select" aria-label="Staff" data-autosubmit>
        <option value="">All staff</option>
        <?php foreach ($crStaff as $u): ?>
        <option value="<?= (int)$u['id'] ?>" <?= $filterUser === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option>
        <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <select name="sort" class="form-select" aria-label="Order" data-autosubmit>
        <option value="newest"     <?= $sortBy === 'newest'     ? 'selected' : '' ?>>Newest first</option>
        <option value="oldest"     <?= $sortBy === 'oldest'     ? 'selected' : '' ?>>Oldest first</option>
        <option value="overdue"    <?= $sortBy === 'overdue'    ? 'selected' : '' ?>>Overdue first</option>
        <option value="updated"    <?= $sortBy === 'updated'    ? 'selected' : '' ?>>Recently updated</option>
        <option value="score_desc" <?= $sortBy === 'score_desc' ? 'selected' : '' ?>>Score: high to low</option>
        <option value="score_asc"  <?= $sortBy === 'score_asc'  ? 'selected' : '' ?>>Score: low to high</option>
    </select>
    <div class="dropdown">
        <button type="button" class="ld-btn<?= $hasDates ? ' has-dates' : '' ?>" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
            <i class="fa fa-calendar-days"></i>Dates
        </button>
        <div class="dropdown-menu dropdown-menu-end ld-dates">
            <div class="row g-2">
                <div class="col-6">
                    <label class="form-label" for="ldFrom">Entered from</label>
                    <input type="date" name="date_from" id="ldFrom" class="form-control form-control-sm" value="<?= e($filterFrom) ?>" max="<?= e($today) ?>">
                </div>
                <div class="col-6">
                    <label class="form-label" for="ldTo">Entered to</label>
                    <input type="date" name="date_to" id="ldTo" class="form-control form-control-sm" value="<?= e($filterTo) ?>" max="<?= e($today) ?>">
                </div>
            </div>
            <button class="btn btn-primary btn-sm w-100 mt-2"><i class="fa fa-check me-1"></i>Apply dates</button>
        </div>
    </div>
    <a href="<?= e($linkTo(['starred' => !$starOnly])) ?>" class="ld-btn ld-star-f<?= $starOnly ? ' on' : '' ?>"
       title="<?= $starOnly ? 'Show every lead again' : 'Only the leads you have starred' ?>">
        <i class="fa-<?= $starOnly ? 'solid' : 'regular' ?> fa-star"></i>Starred
    </a>
    <button class="ld-btn primary"><i class="fa fa-filter"></i>Apply</button>
    <?php /* ?clear=1, not a bare leads.php: a bare visit is what puts the
             remembered filters back. */ ?>
    <a href="leads.php?clear=1" class="ld-btn" title="Clear every filter"><i class="fa fa-rotate-left"></i>Clear</a>
</form>

<div class="ld-meta">
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <?php if ($total): ?>
        <span>Showing <b><?= number_format($fromN) ?>–<?= number_format($toN) ?></b> of <b><?= number_format($total) ?></b></span>
        <?php else: ?>
        <span>No leads to show</span>
        <?php endif; ?>
        <?php if ($hasDates): ?>
        <span class="pill"><i class="fa fa-calendar-days"></i>
            <?php if ($filterFrom && $filterTo): ?>Entered <?= fmtDate($filterFrom) ?> – <?= fmtDate($filterTo) ?>
            <?php elseif ($filterFrom): ?>Entered from <?= fmtDate($filterFrom) ?>
            <?php else: ?>Entered up to <?= fmtDate($filterTo) ?><?php endif; ?>
        </span>
        <?php endif; ?>
        <?php if ($starOnly): ?><span class="pill"><i class="fa fa-star"></i>Starred only</span><?php endif; ?>
        <?php if ($repeatN): ?>
        <a href="#" class="pill text-decoration-none" data-bs-toggle="modal" data-bs-target="#ldRepeatModal">
            <i class="fa fa-clone"></i><?= $repeatN ?> repeat<?= $repeatN === 1 ? '' : 's' ?> kept out of the cards
        </a>
        <?php endif; ?>
    </div>
    <?php if ($leads): ?>
    <label class="ld-sel"><input type="checkbox" id="ldSelectAll"> Select this page</label>
    <?php endif; ?>
</div>

<!-- ── The cards ────────────────────────────────────────────────────────── -->
<?php if (!$leads): ?>
<div class="ld-empty">
    <span class="ld-empty-ico"><i class="fa <?= $starOnly ? 'fa-star' : 'fa-address-card' ?>"></i></span>
    <?php if ($starOnly): ?>
        <h3>No starred leads here</h3>
        <p>Star a lead on its card to keep it in sight. Starred leads are yours alone.</p>
    <?php elseif (leadsFilterActive($leadF, $leadScope)): ?>
        <h3>No lead matches these filters</h3>
        <p>Try another stage, a wider date range, or clear the filters to see every lead.</p>
    <?php else: ?>
        <h3>No leads yet</h3>
        <p>Every customer who asks about a car belongs here. Add the first one, or bring a list in from a spreadsheet.</p>
    <?php endif; ?>
    <div class="ld-actions">
        <?php if ($starOnly): ?>
        <a href="<?= e($linkTo(['starred' => false])) ?>" class="ld-btn"><i class="fa fa-users"></i>Show every lead</a>
        <?php elseif (leadsFilterActive($leadF, $leadScope)): ?>
        <a href="leads.php?clear=1" class="ld-btn"><i class="fa fa-rotate-left"></i>Clear the filters</a>
        <?php endif; ?>
        <?php if ($canEdit): ?>
        <a href="add_lead.php" class="ld-btn primary"><i class="fa fa-plus"></i>New lead</a>
        <?php endif; ?>
    </div>
</div>
<?php else: ?>
<div class="ld-gridwrap">
<div class="ld-grid">
<?php foreach ($leads as $i => $l):
    $id     = (int)$l['id'];
    $name   = (string)$l['name'];
    $stage  = (string)$l['stage'];
    [$stLabel, $stIcon, $stTone] = $stageOf($stage);
    $tint   = $id % 6;

    // The car: the one pinned to the lead, else what they asked about.
    $carId  = (int)($l['pinned_car_id'] ?? 0);
    $car    = trim(implode(' ', array_filter([(string)($l['car_year'] ?? ''), (string)($l['car_make'] ?? ''), (string)($l['car_model'] ?? '')])));
    $asked  = trim(preg_replace('/\s+/', ' ', (string)($l['interested_in'] ?? '')));
    $sub    = $car !== '' ? $car : ($asked !== '' ? $asked : 'No car chosen yet');
    $photo  = $carId ? ($photos[$carId] ?? '') : '';
    $set    = $photo !== '' ? imgSrcset('cars', $photo) : '';
    $plate  = $carId ? strtoupper(trim((string)($l['car_reg'] ?? ''))) : '';

    // Reaching them
    $phone  = trim((string)($l['phone'] ?? ''));
    $waHref = '';
    $telHref = '';
    if ($phone !== '') {
        $waNum = preg_replace('/\D+/', '', $phone);
        if (str_starts_with($waNum, '0'))  $waNum = '254' . substr($waNum, 1);
        elseif (strlen($waNum) === 9)      $waNum = '254' . $waNum;
        $waMsg = rawurlencode("Hello {$name}! Following up on your interest"
            . ($sub !== 'No car chosen yet' ? " in the {$sub}" : '')
            . ". When is a good time to connect?");
        $waHref  = waLinkFor($waNum, $waMsg);
        $telHref = 'tel:' . preg_replace('/[^\d+]/', '', $phone);
    }

    // The deal and the next call
    $agreed = (float)($l['agreed_sale_price'] ?? 0);
    $budget = (float)($l['budget'] ?? 0);
    $value  = $agreed > 0 ? $agreed : $budget;
    $fuIn   = $l['fu_in'] === null ? null : (int)$l['fu_in'];
    if (!$isOpen($stage)) {
        [$fuCls, $fuIco, $fuTxt] = ['closed', 'fa-flag-checkered', $stage === 'delivered' ? 'Delivered: no follow-up needed' : 'Closed as lost'];
    } elseif ($fuIn === null) {
        [$fuCls, $fuIco, $fuTxt] = ['none', 'fa-calendar-xmark', 'No follow-up set'];
    } elseif ($fuIn < 0) {
        [$fuCls, $fuIco, $fuTxt] = ['over', 'fa-triangle-exclamation', 'Overdue by ' . (-$fuIn) . ' day' . ($fuIn === -1 ? '' : 's')];
    } elseif ($fuIn === 0) {
        [$fuCls, $fuIco, $fuTxt] = ['today', 'fa-bell', 'Follow up today'];
    } elseif ($fuIn === 1) {
        [$fuCls, $fuIco, $fuTxt] = ['next', 'fa-calendar-day', 'Follow up tomorrow'];
    } else {
        [$fuCls, $fuIco, $fuTxt] = ['next', 'fa-calendar-day', 'Follow up ' . fmtDate($l['follow_up_date'], 'D j M')];
    }

    $isStar  = isset($starred[$id]);
    $isStale = isset($staleLeadIds[$id]);
    $score   = (int)($l['lead_score'] ?? 0);
    $srcLbl  = $sources[$l['source']] ?? ucwords(str_replace('_', ' ', (string)$l['source']));
    $added   = $ago($l['age_days']);
?>
    <article class="ld-card" style="--i:<?= $i ?>" data-id="<?= $id ?>">
        <a class="ld-media<?= $photo === '' ? ' mg' . $tint : '' ?>" href="view_lead.php?id=<?= $id ?>" aria-label="Open <?= e($name) ?>" tabindex="-1">
            <?php if ($photo !== ''): ?>
            <img src="<?= $b ?>/uploads/cars/<?= e($photo) ?>" alt="<?= e($car) ?>" loading="lazy" decoding="async"
                 <?php if ($set): ?>srcset="<?= e($set) ?>" sizes="(max-width: 600px) 92vw, 340px"<?php endif; ?>>
            <?php else: ?>
            <span class="ld-none"><i class="fa fa-car-side" aria-hidden="true"></i><em><?= e($carId ? ($car ?: 'Car pinned, no photo yet') : ($asked !== '' ? $asked : 'No car pinned yet')) ?></em></span>
            <?php endif; ?>
            <?php if ($plate !== ''): ?><span class="ld-plate"><?= e($plate) ?></span><?php endif; ?>
        </a>
        <label class="ld-pick" title="Select">
            <input type="checkbox" class="ld-check" value="<?= $id ?>" aria-label="Select <?= e($name) ?>">
            <i class="fa fa-check" aria-hidden="true"></i>
        </label>
        <button type="button" class="ld-star<?= $isStar ? ' on' : '' ?>" data-id="<?= $id ?>"
                aria-pressed="<?= $isStar ? 'true' : 'false' ?>" aria-label="Star <?= e($name) ?>"
                title="<?= $isStar ? 'Starred: click to unstar' : 'Star this lead' ?>">
            <i class="fa-<?= $isStar ? 'solid' : 'regular' ?> fa-star"></i>
        </button>

        <div class="ld-body">
            <div class="ld-who">
                <span class="ld-av av<?= $tint ?>" aria-hidden="true"><?= e($initials($name)) ?></span>
                <?php if (!$isCrmAgent): ?>
                <span class="ld-when" title="Added <?= e(fmtDate($l['created_at'], 'j M Y')) ?>">
                    <i class="fa fa-user-tie"></i><?= e($l['assigned_name'] ? strtok((string)$l['assigned_name'], ' ') : 'Unassigned') ?>
                </span>
                <?php else: ?>
                <span class="ld-when" title="Added <?= e(fmtDate($l['created_at'], 'j M Y')) ?>">
                    <i class="fa-regular fa-clock"></i>Added <?= e($added) ?>
                </span>
                <?php endif; ?>
            </div>
            <a class="ld-name" href="view_lead.php?id=<?= $id ?>">
                <span><?= e($name) ?></span>
                <?php if (!empty($l['client_id'])): ?><i class="fa fa-circle-check client" title="Already a client"></i><?php endif; ?>
            </a>
            <div class="ld-sub" title="<?= e($sub) ?>"><i class="fa fa-car"></i><span><?= e($sub) ?></span></div>
            <div class="ld-loc">
                <?php if ($phone !== ''): ?><i class="fa fa-phone"></i><span><?= e($phone) ?></span><i class="sep"></i>
                <?php elseif (!empty($l['email'])): ?><i class="fa fa-envelope"></i><span><?= e($l['email']) ?></span><i class="sep"></i>
                <?php endif; ?>
                <span><?= e($srcLbl) ?></span>
            </div>

            <div class="ld-deal">
                <span class="ld-deal-k"><?= $agreed > 0 ? 'Agreed price' : 'Budget' ?></span>
                <span class="ld-chip s-<?= e($stTone) ?>"><i class="fa <?= e($stIcon) ?>"></i><?= e($stLabel) ?></span>
                <span class="ld-deal-v<?= $value > 0 ? '' : ' muted' ?>"><?= $value > 0 ? e('KES ' . number_format($value)) : 'Not given yet' ?></span>
                <span class="ld-fu <?= $fuCls ?>"><i class="fa <?= $fuIco ?>"></i><?= e($fuTxt) ?></span>
            </div>

            <?php if (!empty($l['client_id']) || $isStale || !empty($l['campaign']) || $score > 0 || !$isCrmAgent): ?>
            <div class="ld-flags">
                <?php if (!empty($l['client_id'])): ?><span class="ld-flag f-client"><i class="fa fa-user-check"></i>Client</span><?php endif; ?>
                <?php if ($isStale): ?><span class="ld-flag f-cold" title="No activity in the last 7 days"><i class="fa fa-hourglass-half"></i>Going cold</span><?php endif; ?>
                <?php if (!empty($l['campaign'])): ?><span class="ld-flag f-camp" title="Campaign: <?= e($l['campaign']) ?>"><i class="fa fa-bullhorn"></i><?= e($l['campaign']) ?></span><?php endif; ?>
                <?php if ($score > 0): ?><span class="ld-flag f-score" title="Lead score"><i class="fa fa-bolt"></i>Score <?= $score ?></span><?php endif; ?>
                <?php if (!$isCrmAgent && $added !== ''): ?><span class="ld-flag f-age" title="Added <?= e(fmtDate($l['created_at'], 'j M Y')) ?>"><i class="fa-regular fa-clock"></i><?= e(ucfirst($added)) ?></span><?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <div class="ld-acts">
            <?php if ($waHref !== ''): ?>
            <a class="ld-act msg" href="<?= e($waHref) ?>" target="_blank" rel="noopener" title="WhatsApp <?= e($phone) ?>">
                <i class="fab fa-whatsapp"></i><span>Message</span>
            </a>
            <a class="ld-act call" href="<?= e($telHref) ?>" title="Call <?= e($phone) ?>">
                <i class="fa fa-phone"></i><span>Call</span>
            </a>
            <?php else: ?>
            <span class="ld-act msg off" aria-disabled="true" title="No phone number on this lead"><i class="fab fa-whatsapp"></i><span>Message</span></span>
            <span class="ld-act call off" aria-disabled="true" title="No phone number on this lead"><i class="fa fa-phone"></i><span>Call</span></span>
            <?php endif; ?>
            <?php if ($canEdit): ?>
            <button type="button" class="ld-act ico cal" data-follow data-id="<?= $id ?>" data-name="<?= e($name) ?>"
                    data-date="<?= e((string)($l['follow_up_date'] ?? '')) ?>" title="Set the next follow-up">
                <i class="fa-regular fa-calendar"></i>
            </button>
            <?php else: ?>
            <span class="ld-act ico cal off" aria-hidden="true"><i class="fa-regular fa-calendar"></i></span>
            <?php endif; ?>
            <div class="dropdown">
                <button type="button" class="ld-act ico" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More for <?= e($name) ?>">
                    <i class="fa fa-ellipsis"></i>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="view_lead.php?id=<?= $id ?>"><i class="fa fa-arrow-up-right-from-square"></i>Open the lead</a></li>
                    <?php if (!empty($l['email'])): ?>
                    <li><a class="dropdown-item" href="mailto:<?= e($l['email']) ?>"><i class="fa fa-envelope"></i>Email <?= e(strtok($name, ' ')) ?></a></li>
                    <?php endif; ?>
                    <?php if ($carId): ?>
                    <li><a class="dropdown-item" href="<?= $b ?>/modules/cars/view.php?id=<?= $carId ?>"><i class="fa fa-car-side"></i>Open the car</a></li>
                    <?php endif; ?>
                    <?php if ($canDeleteLeads): ?>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <form method="POST" class="delete-lead-form" data-name="<?= e($name) ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="action"  value="delete_lead">
                            <input type="hidden" name="lead_id" value="<?= $id ?>">
                            <input type="hidden" name="back_p"  value="<?= $page ?>">
                            <?php if ($starOnly): ?><input type="hidden" name="back_starred" value="1"><?php endif; ?>
                            <button type="submit" class="dropdown-item text-danger"><i class="fa fa-trash"></i>Delete the lead</button>
                        </form>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
    </article>
<?php endforeach; ?>
</div>
</div>

<?php if ($pages > 1):
    // A window of pages around this one, with the first and last always there.
    $win = array_unique(array_filter(
        array_merge([1, $pages], range(max(1, $page - 2), min($pages, $page + 2))),
        static fn($n) => $n >= 1 && $n <= $pages));
    sort($win);
?>
<nav class="ld-pager" aria-label="Pages">
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <div class="ld-pages">
        <?php if ($page > 1): ?>
        <a href="<?= e($linkTo(['p' => $page - 1])) ?>" aria-label="Previous page"><i class="fa fa-chevron-left"></i></a>
        <?php else: ?>
        <span class="off" aria-hidden="true"><i class="fa fa-chevron-left"></i></span>
        <?php endif; ?>
        <?php $prev = 0; foreach ($win as $n): ?>
            <?php if ($prev && $n > $prev + 1): ?><span class="gap">…</span><?php endif; ?>
            <?php if ($n === $page): ?>
            <span class="on" aria-current="page"><?= $n ?></span>
            <?php else: ?>
            <a href="<?= e($linkTo(['p' => $n])) ?>"><?= $n ?></a>
            <?php endif; ?>
        <?php $prev = $n; endforeach; ?>
        <?php if ($page < $pages): ?>
        <a href="<?= e($linkTo(['p' => $page + 1])) ?>" aria-label="Next page"><i class="fa fa-chevron-right"></i></a>
        <?php else: ?>
        <span class="off" aria-hidden="true"><i class="fa fa-chevron-right"></i></span>
        <?php endif; ?>
    </div>
</nav>
<?php endif; ?>
<?php endif; ?>

</div><!-- /.ld -->

<?php
/* ── Outside the page body: the bar for picked cards and the two pop-ups ───── */
ob_start();
?>
<div class="ld ld-bulk" id="ldBulk" role="region" aria-label="Selected leads">
    <form method="POST" id="bulkForm">
        <input type="hidden" name="bulk_action" id="bulkActionInput">
        <input type="hidden" name="back_p" value="<?= $page ?>">
        <?php if ($starOnly): ?><input type="hidden" name="back_starred" value="1"><?php endif; ?>
        <span class="ld-bulk-n"><b id="bulkCount">0</b>selected</span>
        <?php if ($canEdit): ?>
        <?php if (!$isCrmAgent): ?>
        <span class="ld-bulk-g">
            <select name="reassign_to" class="form-select" aria-label="Assign to">
                <option value="">Assign to…</option>
                <?php foreach ($salesUsers as $u): ?>
                <option value="<?= (int)$u['id'] ?>"><?= e($u['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="ld-bulk-b" data-bulk="bulk_reassign"><i class="fa fa-user-tag"></i>Reassign</button>
        </span>
        <?php endif; ?>
        <span class="ld-bulk-g">
            <select name="bulk_stage" class="form-select" aria-label="Stage">
                <option value="">Stage…</option>
                <?php foreach ($stages as $k => [$lbl, $c]): ?>
                <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="button" class="ld-bulk-b" data-bulk="bulk_stage"><i class="fa fa-tags"></i>Set</button>
        </span>
        <span class="ld-bulk-g">
            <input type="date" name="bulk_followup_date" class="form-control" min="<?= e($today) ?>" aria-label="Follow-up date">
            <button type="button" class="ld-bulk-b" data-bulk="bulk_followup"><i class="fa-regular fa-calendar"></i>Follow-up</button>
        </span>
        <?php endif; ?>
        <span class="ld-bulk-g">
            <button type="button" class="ld-bulk-b gold" data-bulk="bulk_export"><i class="fa fa-file-csv"></i>CSV</button>
            <button type="button" class="ld-bulk-b ld-bulk-x" id="bulkClear" title="Clear the selection (Esc)" aria-label="Clear the selection"><i class="fa fa-xmark"></i></button>
        </span>
    </form>
</div>

<?php if ($canEdit): ?>
<div class="modal fade ld-modal ld" id="ldFollowModal" tabindex="-1" aria-labelledby="ldFollowTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width:430px">
        <form method="POST" class="modal-content">
            <input type="hidden" name="bulk_action" value="bulk_followup">
            <input type="hidden" name="lead_ids[]" id="ldFollowId" value="">
            <input type="hidden" name="back_p" value="<?= $page ?>">
            <?php if ($starOnly): ?><input type="hidden" name="back_starred" value="1"><?php endif; ?>
            <div class="modal-header">
                <span class="ld-modal-ico gold"><i class="fa-regular fa-calendar"></i></span>
                <h5 class="modal-title" id="ldFollowTitle">Next follow-up<small id="ldFollowName"></small></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label fw-semibold" for="ldFollowDate">Call them on</label>
                <input type="date" class="form-control" name="bulk_followup_date" id="ldFollowDate" min="<?= e($today) ?>" required>
                <div class="ld-quick" data-today="<?= e($today) ?>">
                    <button type="button" data-days="0">Today</button>
                    <button type="button" data-days="1">Tomorrow</button>
                    <button type="button" data-days="3">In 3 days</button>
                    <button type="button" data-days="7">In a week</button>
                    <button type="button" data-days="14">In 2 weeks</button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fa fa-check me-1"></i>Save the date</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($repeatN): ?>
<div class="modal fade ld-modal ld" id="ldRepeatModal" tabindex="-1" aria-labelledby="ldRepeatTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <span class="ld-modal-ico coral"><i class="fa fa-clone"></i></span>
                <h5 class="modal-title" id="ldRepeatTitle">Repeated leads
                    <small><?= count($dupGroups) ?> customer<?= count($dupGroups) === 1 ? '' : 's' ?> entered more than once · <?= $repeatN ?> extra lead<?= $repeatN === 1 ? '' : 's' ?></small>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="ld-rep-intro">
                    <i class="fa fa-circle-info"></i>
                    <div>
                        Each group below is one customer entered more than once, matched by phone number or email.
                        The earliest lead stays on the cards; the others are kept out of them.
                        <?php if ($canDeleteLeads): ?>
                        Open each one to see which to keep, then delete the extra. A lead holding a deposit, a credit
                        agreement, signed papers or a delivery will not delete: that one is the real deal.
                        <?php else: ?>
                        Only the General Manager or a Super Admin can delete the extra ones.
                        <?php endif; ?>
                        New repeats can no longer be made: the system now refuses a lead whose phone number or email is already on the books.
                    </div>
                </div>
                <?php foreach ($dupGroups as $g):
                    $first = $g['leads'][0] ?? [];
                    $key   = $g['by'] === 'phone' ? (string)($first['phone'] ?? $g['key']) : (string)$g['key'];
                ?>
                <section class="ld-rep">
                    <div class="ld-rep-h">
                        <i class="fa <?= $g['by'] === 'phone' ? 'fa-phone' : 'fa-envelope' ?>"></i>
                        <span>Same <?= $g['by'] === 'phone' ? 'phone number' : 'email' ?>: <b><?= e($key) ?></b></span>
                        <span class="n"><?= count($g['leads']) ?> leads</span>
                    </div>
                    <?php foreach ($g['leads'] as $r):
                        $rid = (int)$r['id'];
                        [$rl, $ri, $rt] = $stageOf((string)$r['stage']);
                        $hidden = isset($repeatIds[$rid]);
                    ?>
                    <div class="ld-rep-row">
                        <span class="ld-av av<?= $rid % 6 ?>" aria-hidden="true"><?= e($initials((string)$r['name'])) ?></span>
                        <div class="ld-rep-who">
                            <a href="view_lead.php?id=<?= $rid ?>"><?= e($r['name']) ?></a> <small class="d-inline text-muted">#<?= $rid ?></small>
                            <small>
                                <?= e(trim(implode(' · ', array_filter([(string)($r['phone'] ?? ''), (string)($r['email'] ?? '')])))) ?>
                                · added <?= e(fmtDate($r['created_at'], 'j M Y')) ?><?= $r['assigned_name'] ? ' · ' . e($r['assigned_name']) : '' ?>
                            </small>
                        </div>
                        <span class="ld-chip s-<?= e($rt) ?>"><i class="fa <?= e($ri) ?>"></i><?= e($rl) ?></span>
                        <span class="ld-rep-tag <?= $hidden ? 'hide' : 'keep' ?>"><?= $hidden ? 'Repeat' : 'On the cards' ?></span>
                        <a href="view_lead.php?id=<?= $rid ?>" class="btn btn-sm btn-outline-primary">Open</a>
                        <?php if ($canDeleteLeads): ?>
                        <form method="POST" class="delete-lead-form" data-name="<?= e($r['name']) ?>">
                            <?= csrfField() ?>
                            <input type="hidden" name="action"  value="delete_lead">
                            <input type="hidden" name="lead_id" value="<?= $rid ?>">
                            <input type="hidden" name="back_p"  value="<?= $page ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete this lead" aria-label="Delete <?= e($r['name']) ?>">
                                <i class="fa fa-trash"></i>
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </section>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
<?php
$extraModal = ob_get_clean();

ob_start();
?>
<script>
/* On DOMContentLoaded: footer.php prints this before $extraModal, and the bar
   and the pop-ups it works with are in there. */
document.addEventListener('DOMContentLoaded', function () {
    var root = document.getElementById('ld');
    if (!root) return;
    var STAR_URL = <?= json_encode($b . '/modules/crm/api/star_lead.php') ?>;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function toast(msg, type) {
        if (typeof window.showToast === 'function') window.showToast(esc(msg), type || 'info');
        else window.alert(msg);
    }

    /* ── The filters: a change of box is a search ─────────────────────── */
    var filters = document.getElementById('ldFilters');
    if (filters) {
        filters.querySelectorAll('[data-autosubmit]').forEach(function (sel) {
            sel.addEventListener('change', function () { filters.submit(); });
        });
    }

    /* ── Picking cards ────────────────────────────────────────────────── */
    var bar     = document.getElementById('ldBulk');
    var countEl = document.getElementById('bulkCount');
    var all     = document.getElementById('ldSelectAll');
    var clear   = document.getElementById('bulkClear');
    function checks() { return root.querySelectorAll('.ld-check'); }
    function sync() {
        var n = 0, list = checks();
        list.forEach(function (c) {
            var card = c.closest('.ld-card');
            if (card) card.classList.toggle('is-picked', c.checked);
            if (c.checked) n++;
        });
        if (countEl) countEl.textContent = n;
        if (bar) bar.classList.toggle('show', n > 0);
        root.classList.toggle('selecting', n > 0);
        document.body.classList.toggle('ld-bulk-on', n > 0);
        if (all) { all.checked = n > 0 && n === list.length; all.indeterminate = n > 0 && n < list.length; }
    }
    root.addEventListener('change', function (e) {
        if (e.target.classList && e.target.classList.contains('ld-check')) sync();
    });
    if (all) all.addEventListener('change', function () {
        checks().forEach(function (c) { c.checked = all.checked; });
        sync();
    });
    if (clear) clear.addEventListener('click', function () {
        checks().forEach(function (c) { c.checked = false; });
        sync();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && bar && bar.classList.contains('show') && !document.querySelector('.modal.show') && clear) clear.click();
    });
    sync();   // a reload can keep boxes ticked

    /* ── What to do to them ───────────────────────────────────────────── */
    var form = document.getElementById('bulkForm');
    if (form) form.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-bulk]');
        if (!btn) return;
        var action = btn.getAttribute('data-bulk');
        var picked = root.querySelectorAll('.ld-check:checked');
        if (!picked.length) return;
        var el = form.elements;
        if (action === 'bulk_reassign' && el['reassign_to'] && !el['reassign_to'].value) { toast('Choose who to assign them to first.', 'warning'); return; }
        if (action === 'bulk_stage' && el['bulk_stage'] && !el['bulk_stage'].value) { toast('Choose a stage first.', 'warning'); return; }
        if (action === 'bulk_followup' && el['bulk_followup_date'] && !el['bulk_followup_date'].value) { toast('Choose a follow-up date first.', 'warning'); return; }
        form.querySelectorAll('.bulk-id').forEach(function (x) { x.remove(); });
        picked.forEach(function (c) {
            var inp = document.createElement('input');
            inp.type = 'hidden'; inp.name = 'lead_ids[]'; inp.value = c.value; inp.className = 'bulk-id';
            form.appendChild(inp);
        });
        document.getElementById('bulkActionInput').value = action;
        form.submit();
    });

    /* ── Stars ────────────────────────────────────────────────────────── */
    root.addEventListener('click', function (e) {
        var s = e.target.closest('.ld-star');
        if (!s) return;
        e.preventDefault();
        if (s.classList.contains('busy')) return;
        s.classList.add('busy');
        var fd = new FormData();
        fd.append('lead_id', s.getAttribute('data-id'));
        fetch(STAR_URL, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server sent an answer this page could not read.' }; }); })
            .then(function (d) {
                if (!d || !d.ok) { toast((d && d.error) || 'The star could not be saved.', 'danger'); return; }
                var on = !!d.starred;
                s.classList.toggle('on', on);
                s.setAttribute('aria-pressed', on ? 'true' : 'false');
                s.title = on ? 'Starred: click to unstar' : 'Star this lead';
                var i = s.querySelector('i');
                if (i) i.className = (on ? 'fa-solid' : 'fa-regular') + ' fa-star';
                var n = document.getElementById('ldStarN');
                if (n) n.textContent = Math.max(0, (parseInt(n.textContent.replace(/\D/g, ''), 10) || 0) + (on ? 1 : -1));
                // In the starred view an unstarred card has no business staying.
                if (!on && root.getAttribute('data-starred') === '1') {
                    var card = s.closest('.ld-card');
                    if (card) {
                        card.classList.add('is-gone');
                        setTimeout(function () { card.remove(); sync(); }, 320);
                    }
                }
            })
            .catch(function () { toast('No connection: the star was not saved.', 'danger'); })
            .then(function () { s.classList.remove('busy'); });
    });

    /* ── The calendar on a card ───────────────────────────────────────── */
    var fm = document.getElementById('ldFollowModal');
    if (fm && window.bootstrap) {
        var modal  = window.bootstrap.Modal.getOrCreateInstance(fm);
        var dateIn = document.getElementById('ldFollowDate');
        var quick  = fm.querySelector('.ld-quick');
        var today  = quick ? quick.getAttribute('data-today') : '';
        root.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-follow]');
            if (!btn) return;
            document.getElementById('ldFollowId').value = btn.getAttribute('data-id');
            document.getElementById('ldFollowName').textContent = btn.getAttribute('data-name');
            var d = btn.getAttribute('data-date') || '';
            dateIn.value = (d && (!today || d >= today)) ? d : '';   // an overdue date is the one to change
            modal.show();
        });
        if (quick) quick.addEventListener('click', function (e) {
            var q = e.target.closest('[data-days]');
            if (!q || !today) return;
            var p = today.split('-');
            var t = new Date(+p[0], +p[1] - 1, +p[2] + (+q.getAttribute('data-days')));
            dateIn.value = t.getFullYear() + '-' + String(t.getMonth() + 1).padStart(2, '0') + '-' + String(t.getDate()).padStart(2, '0');
        });
        fm.addEventListener('shown.bs.modal', function () { dateIn.focus(); });
    }

    /* ── Delete: said out loud first ──────────────────────────────────── */
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f.classList || !f.classList.contains('delete-lead-form')) return;
        var name = f.getAttribute('data-name') || 'this lead';
        if (!window.confirm('Delete "' + name + '"?\n\nUse this for duplicates only. A lead with a deposit, a credit '
                + 'agreement, signed papers or a delivery will be refused.\n\nThis cannot be undone.')) {
            e.preventDefault();
        }
    });
});
</script>
<?php
$extraJs = ob_get_clean();
include __DIR__ . '/../../includes/footer.php';
