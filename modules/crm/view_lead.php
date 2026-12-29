<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/car_images.php';
require_once __DIR__ . '/credit_bootstrap.php';
require_once __DIR__ . '/../reservations/_bootstrap.php';
requireLogin();
canAccess('crm') || redirect(BASE_URL . '/index.php');

$pageTitle = 'Lead';
$db  = getDB();
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN pinned_car_id INT NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN campaign VARCHAR(150) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN lead_score TINYINT UNSIGNED DEFAULT 0"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN deposit_amount DECIMAL(15,2) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN deposit_date DATE NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN deposit_notes TEXT NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN agreed_sale_price DECIMAL(15,2) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN due_date DATE NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN import_vehicle_details TEXT NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN expected_arrival_date DATE NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN delivered_at DATETIME NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN id_number VARCHAR(50) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN kra_pin VARCHAR(20) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN po_box VARCHAR(100) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN id_card_front VARCHAR(255) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN id_card_back VARCHAR(255) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_leads ADD COLUMN reservation_status VARCHAR(20) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
// The deposits table is created by leadDepositsEnsure() in _deposits.php now.
// Two CREATE statements for one table is how the columns drift apart.
require_once __DIR__ . '/_deposits.php';
leadDepositsEnsure($db);
try { $db->exec("CREATE TABLE IF NOT EXISTS crm_delivery_protocol (
    id INT AUTO_INCREMENT PRIMARY KEY,
    lead_id INT NOT NULL UNIQUE,
    s1_moved_at DATETIME NULL, s1_approved_at DATETIME NULL,
    s2_service_at DATETIME NULL, s2_confirmed_at DATETIME NULL, s2_workshop_done_at DATETIME NULL,
    s3_requested_at DATETIME NULL, s3_reg_number VARCHAR(50) NULL, s3_completed_at DATETIME NULL,
    s4_requested_at DATETIME NULL, s4_confirmed_at DATETIME NULL, s4_completed_at DATETIME NULL,
    s5_items TEXT NULL, s5_location VARCHAR(150) NULL, s5_confirmed_at DATETIME NULL,
    s6_requested_at DATETIME NULL, s6_approved_at DATETIME NULL, s6_approved_by INT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (\Throwable $_) {}
// Marks Step 3 as a credit sale rather than a full-payment one. Without it a
// delivered lead lost its credit summary entirely (the section is gated on
// stage = 'reserved'), leaving no way to record the monthly installments on a
// vehicle that had a signed credit agreement.
try { $db->exec("ALTER TABLE crm_delivery_protocol ADD COLUMN s3_on_credit TINYINT(1) NOT NULL DEFAULT 0"); } catch (\Throwable $_) {}

// Backfill for deliveries completed before the checkbox existed. Those rows sit
// at s3_on_credit = 0, so Step 3 reports "full payment confirmed" on vehicles
// that were in fact sold on credit. A credit agreement only exists because the
// sale was financed, so its presence identifies them unambiguously. Corrects the
// flag only — no money, dates or agreement figures are touched.
try {
    $db->exec("UPDATE crm_delivery_protocol dp
               JOIN credit_agreements ca ON ca.lead_id = dp.lead_id
               SET dp.s3_on_credit = 1
               WHERE dp.s3_on_credit = 0
                 AND dp.s3_completed_at IS NOT NULL");
} catch (\Throwable $_) {}

// Test drive & car extended fields
try { $db->exec("ALTER TABLE cars ADD COLUMN entry_number VARCHAR(100) NULL DEFAULT NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE cars MODIFY COLUMN status ENUM('in_transit','arrived','in_assessment','in_workshop','completed','sold','delivered','reserved') DEFAULT 'in_transit'"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_test_drives ADD COLUMN driver_id_no VARCHAR(50) NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_test_drives ADD COLUMN kd_number VARCHAR(50) NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_test_drives ADD COLUMN chassis_number VARCHAR(100) NULL"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE crm_test_drives ADD COLUMN entry_number VARCHAR(100) NULL"); } catch (\Throwable $_) {}
require_once __DIR__ . '/crm_helpers.php';
require_once __DIR__ . '/_delete.php';
require_once __DIR__ . '/_charges.php';
$id  = (int)($_GET['id'] ?? 0);
if (!$id) redirect(BASE_URL . '/modules/crm/leads.php');

$me  = authUser();
$uid = (int)$me['id'];
$isCrmAgent   = ($me['role'] === 'customer_relations');
// 'admin' and 'super_admin' are the same authority level (see auth.php). Comparing
// to 'super_admin' alone matched nobody on installs whose users.role ENUM has only
// 'admin', which silently made every approval step in the delivery protocol
// impossible to pass — reservations got stuck at "move to B3" with no way forward.
$isSuperAdmin = isSuperAdmin();

$lead = $db->prepare("
    SELECT l.*, u.name AS assigned_name, c.name AS client_name
    FROM crm_leads l
    LEFT JOIN users u ON u.id = l.assigned_to
    LEFT JOIN clients c ON c.id = l.client_id
    WHERE l.id = ?
");
$lead->execute([$id]); $lead = $lead->fetch();
if (!$lead) { setFlash('error','Lead not found.'); redirect(BASE_URL.'/modules/crm/leads.php'); }

// Data isolation: CRM agents can only view leads assigned to themselves
if ($isCrmAgent && (int)$lead['assigned_to'] !== $uid) {
    setFlash('error', 'You can only view leads assigned to you.');
    redirect(BASE_URL . '/modules/crm/my_dashboard.php');
}

$pageTitle = $lead['name'];

// ── Additional deposits + delivery protocol state ─────────────────────────────
// One definition of what has been paid, shared with every document that has to
// state it — see modules/crm/_deposits.php. This page had the sum right and the
// receipts did not, which is the argument for it living in one place.
require_once __DIR__ . '/_deposits.php';
$depSummary        = leadDepositSummary($db, $lead);
$extraDeposits     = $depSummary['rows'];
// The reversed ones too. A top-up that simply vanished from the history would
// look like the system had lost it; struck through with a reason it reads as
// the correction it is, and is the only trace a reversal leaves on the page.
$voidedDeposits    = leadVoidedExtraDeposits($db, $id);
$extraDepositTotal = $depSummary['extra'];
$totalDeposit      = $depSummary['total'];

$dp = null;
try {
    $st = $db->prepare("SELECT * FROM crm_delivery_protocol WHERE lead_id = ?");
    $st->execute([$id]);
    $dp = $st->fetch() ?: null;
} catch (\Throwable $_) {}

// Effective sale price for the 20% B3 threshold
$dpPrice = (float)($lead['agreed_sale_price'] ?? 0);
if (!$dpPrice && !empty($lead['pinned_car_id'])) {
    try {
        $st = $db->prepare("SELECT offer_price, asking_price FROM cars WHERE id = ?");
        $st->execute([(int)$lead['pinned_car_id']]);
        if ($pc = $st->fetch()) {
            $dpPrice = (float)($pc['offer_price'] ?: $pc['asking_price'] ?: 0);
        }
    } catch (\Throwable $_) {}
}

$stages = [
    'hot'       => ['Hot',       'danger',    'fa-fire'],
    'lukewarm'  => ['Lukewarm',  'warning',   'fa-temperature-half'],
    'cold'      => ['Cold',      'info',      'fa-snowflake'],
    'lost'      => ['Lost',      'secondary', 'fa-circle-xmark'],
    'reserved'     => ['Reserved',     'purple',  'fa-bookmark'],
    'import_order' => ['Import Order', 'warning', 'fa-ship'],
    'delivered'    => ['Delivered',    'success', 'fa-truck'],
];

$activityTypes = [
    'call'       => ['Call',       'fa-phone',        'text-success'],
    'whatsapp'   => ['WhatsApp',   'fa-comment-dots', 'text-success'],
    'email'      => ['Email',      'fa-envelope',     'text-primary'],
    'visit'      => ['Visit',      'fa-location-dot', 'text-warning'],
    'test_drive' => ['Test Drive', 'fa-car-side',     'text-purple'],
    'meeting'    => ['Meeting',    'fa-users',        'text-info'],
    'note'       => ['Note',       'fa-note-sticky',  'text-secondary'],
];

$sourceLabels = [
    'walk_in'    => 'Walk-in',    'referral'   => 'Referral',
    'facebook'   => 'Facebook',   'instagram'  => 'Instagram',
    'website'    => 'Website',    'phone_call' => 'Phone Call',
    'whatsapp'   => 'WhatsApp',   'other'      => 'Other',
];

$salesUsers = $db->query("SELECT id, name FROM users WHERE status='active' ORDER BY name")->fetchAll();

// Whether this lead may be deleted, and if not, why. Worked out here so the
// modal can show the reasons up front rather than refusing after the click.
$canDeleteLeads = leadDeleteAllowed($me);
$delBlockers    = $canDeleteLeads ? leadDeleteBlockers($db, $id) : [];

// ── POST handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Karl's automatic messages to this lead (_automsg.php), stopped or started again.
    if ($action === 'auto_msg_toggle') {
        require_once __DIR__ . '/_automsg.php';
        if (canWrite('crm')) {
            $stop = ($_POST['to'] ?? '') === 'stop';
            amOptOut($db, $id, $stop, (string)($me['name'] ?? 'a member of staff'));
            logActivity('update', 'crm_leads', $id, $stop ? 'Automatic messages to the lead stopped' : 'Automatic messages to the lead started again');
            setFlash('success', $stop ? 'Karl will not message this lead again.' : 'Automatic messages to this lead are on again.');
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    if ($action === 'delete_lead') {
        verifyCsrf();
        if (!leadDeleteAllowed($me)) {
            setFlash('danger', 'Only the General Manager or a Super Admin can delete leads.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }
        $res = leadDelete($db, $id);
        if (!$res['ok']) {
            // Stay on the lead: the reason given refers to what is on this page.
            setFlash('warning', 'Cannot delete this lead. ' . $res['error']
                . ' Mark it Lost instead — that keeps the record.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }
        setFlash('success', 'Lead "' . $res['name'] . '" has been deleted.'
            . ($res['freed'] ? ' ' . $res['freed'] . ' is back in stock.' : ''));
        redirect(BASE_URL . '/modules/crm/leads.php');
    }

    if ($action === 'update_stage' && canWrite('crm')) {
        $newStage   = $_POST['stage']       ?? '';
        $lostReason = trim($_POST['lost_reason'] ?? '') ?: null;
        if (array_key_exists($newStage, $stages)) {
            $db->prepare("UPDATE crm_leads SET stage=?, lost_reason=COALESCE(?,lost_reason), updated_at=NOW() WHERE id=?")
               ->execute([$newStage, $lostReason, $id]);
            if ($newStage === 'delivered') {
                $db->prepare("UPDATE crm_leads SET converted_at=NOW() WHERE id=? AND converted_at IS NULL")->execute([$id]);
            }
            logActivity('update','crm_leads',$id,"Stage changed to: $newStage");
            // Sync the linked vehicle with the lead's new stage.
            //
            // Delivery used to be handled inside an `elseif ($lead['stage'] === 'reserved')`
            // branch, with the UPDATE further restricted by `AND status='reserved'`.
            // Both guards had to pass, so a lead that reached Delivered without
            // going through Reserved — or whose car sat in any other status —
            // left the vehicle untouched and still sitting in inventory. That is
            // why delivered cars kept appearing in the inventory list.
            //
            // Delivery now retires the vehicle unconditionally, and matches what
            // the delivery-protocol path does (status + pulled from the website).
            $pinnedCarId = (int)($lead['pinned_car_id'] ?? 0);
            if ($pinnedCarId) {
                if ($newStage === 'delivered') {
                    $db->prepare("UPDATE cars SET status='delivered', show_on_website=0, updated_at=NOW() WHERE id=?")
                       ->execute([$pinnedCarId]);
                } elseif ($newStage === 'reserved') {
                    $db->prepare("UPDATE cars SET status='reserved', updated_at=NOW() WHERE id=?")->execute([$pinnedCarId]);
                } elseif ($lead['stage'] === 'reserved') {
                    // Moving back out of Reserved (to anything other than Delivered)
                    // releases the vehicle for sale again.
                    $db->prepare("UPDATE cars SET status='arrived', updated_at=NOW() WHERE id=? AND status='reserved'")->execute([$pinnedCarId]);
                }
            }

            // Delivery hands the buyer and their vehicle over to the client book,
            // so a return visit for service does not require re-registering both.
            if ($newStage === 'delivered') {
                // Consignment stock belongs to a customer — settle the deal so the
                // commission and owner payout are raised, exactly as selling it
                // through the Trade-In module would.
                $__ref      = crmSettleConsignmentOnDelivery($db, $lead);
                $__clientId = crmDeliverLeadToClient($db, $lead);

                // The car has been sold. Write it into the sales book now
                // rather than waiting for somebody to open a report — that
                // wait is why cars delivered this month never showed up there.
                require_once __DIR__ . '/../sales/_sync.php';
                salesSyncFromLeads($db, $id);
                if ($__clientId) {
                    setFlash('success', 'Lead delivered. ' . e($lead['name'])
                        . ' is now a client and the vehicle is registered to them.'
                        . ($__ref ? ' Consignment ' . e($__ref) . ' settled — owner payout pending.' : ''));
                } else {
                    // Do not fail silently — the delivery itself succeeded, but the
                    // handover to Clients did not, and that needs to be visible.
                    $__why = crmLastConvertError();
                    setFlash('warning', 'Lead marked delivered, but it could not be added to Clients automatically'
                        . ($__why ? ' (' . e($__why) . ')' : '')
                        . '. You can convert it from the Clients page.');
                }
            }
            require_once __DIR__ . '/../../includes/notifications.php';
            if ($newStage === 'delivered') {
                notifyRoles(['admin','sales_manager','general_manager'], 'sale',
                    "Lead Delivered: {$lead['name']}",
                    $lead['interested_in'] ? "Interested in: {$lead['interested_in']}" : '',
                    BASE_URL . '/modules/crm/view_lead.php?id=' . $id
                );
            } elseif ($newStage === 'lost') {
                notifyRoles(['admin','sales_manager'], 'info',
                    "Lead Lost: {$lead['name']}",
                    $lostReason ?: 'No reason recorded',
                    BASE_URL . '/modules/crm/view_lead.php?id=' . $id
                );
            }
            setFlash('success','Stage updated.');
        }
        redirect(BASE_URL.'/modules/crm/view_lead.php?id='.$id);
    }

    if ($action === 'log_activity' && canWrite('crm')) {
        $type      = $_POST['type']           ?? 'note';
        $summary   = trim($_POST['summary']   ?? '');
        $outcome   = trim($_POST['outcome']   ?? '') ?: null;
        $followUp  = trim($_POST['follow_up_date'] ?? '') ?: null;

        if ($summary) {
            $db->prepare("INSERT INTO crm_activities (lead_id, type, summary, outcome, follow_up_date, created_by) VALUES (?,?,?,?,?,?)")
               ->execute([$id, $type, $summary, $outcome, $followUp, authUser()['id']]);

            if ($followUp) {
                $db->prepare("UPDATE crm_leads SET follow_up_date=?, updated_at=NOW() WHERE id=?")->execute([$followUp, $id]);
            }
            setFlash('success','Activity logged.');
        }
        redirect(BASE_URL.'/modules/crm/view_lead.php?id='.$id);
    }

    if ($action === 'update_details') {
        // Everyone with CRM access can edit identity/KYC fields; other fields
        // remain gated behind canWrite('crm') even if posted directly.
        $canEditCrm = canWrite('crm');

        $name     = trim($_POST['name']      ?? '');
        $idNumber = trim($_POST['id_number'] ?? '') ?: null;
        $kraPin   = strtoupper(trim($_POST['kra_pin'] ?? '')) ?: null;
        $poBox    = trim($_POST['po_box']    ?? '') ?: null;

        if ($canEditCrm) {
            $phone        = trim($_POST['phone']          ?? '') ?: null;
            $email        = trim($_POST['email']          ?? '') ?: null;
            $interestedIn = trim($_POST['interested_in']  ?? '') ?: null;
            $budget       = $_POST['budget'] !== '' ? (float)$_POST['budget'] : null;
            $assignedTo   = (int)($_POST['assigned_to']   ?? 0) ?: null;
            $notes        = trim($_POST['notes']          ?? '') ?: null;
            $followUp     = trim($_POST['follow_up_date'] ?? '') ?: null;
            $lostReason   = trim($_POST['lost_reason']    ?? '') ?: null;
            $campaign     = trim($_POST['campaign']       ?? '') ?: null;
        } else {
            $phone        = $lead['phone'];
            $email        = $lead['email'];
            $interestedIn = $lead['interested_in'];
            $budget       = $lead['budget'];
            $assignedTo   = $lead['assigned_to'];
            $notes        = $lead['notes'];
            $followUp     = $lead['follow_up_date'];
            $lostReason   = $lead['lost_reason'];
            $campaign     = $lead['campaign'];
        }

        // ID card front/back — uploadable by anyone who can reach this page.
        $idCardFront = $lead['id_card_front'];
        $idCardBack  = $lead['id_card_back'];
        try {
            if (!empty($_FILES['id_card_front']['name'])) {
                $idCardFront = handleUpload($_FILES['id_card_front'], BASE_PATH . '/uploads/leads', ['jpg','jpeg','png','webp']);
            }
            if (!empty($_FILES['id_card_back']['name'])) {
                $idCardBack = handleUpload($_FILES['id_card_back'], BASE_PATH . '/uploads/leads', ['jpg','jpeg','png','webp']);
            }
        } catch (\Throwable $e) {
            setFlash('danger', 'ID card upload failed: ' . $e->getMessage());
            redirect(BASE_URL.'/modules/crm/view_lead.php?id='.$id);
        }

        // One customer, one lead (_dupes.php): a phone number or email that
        // already belongs to another lead is refused. Checked only when it
        // changes, so a record from before the rule can still be edited.
        require_once __DIR__ . '/_dupes.php';
        $phoneChanged = crmPhoneKey($phone) !== crmPhoneKey($lead['phone']);
        $emailChanged = strtolower(trim((string)$email)) !== strtolower(trim((string)$lead['email']));
        if ($name && ($phoneChanged || $emailChanged)) {
            $clash = crmFindDuplicateLead($db, $phoneChanged ? $phone : null, $emailChanged ? $email : null, $id);
            if ($clash) {
                setFlash('danger', 'Not saved. ' . crmDuplicateMessage($clash));
                redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
            }
        }

        if ($name) {
            $prevAssigned = (int)$lead['assigned_to'];
            $db->prepare("UPDATE crm_leads SET name=?,phone=?,email=?,interested_in=?,budget=?,assigned_to=?,notes=?,follow_up_date=?,lost_reason=?,campaign=?,id_number=?,kra_pin=?,po_box=?,id_card_front=?,id_card_back=?,updated_at=NOW() WHERE id=?")
               ->execute([$name,$phone,$email,$interestedIn,$budget,$assignedTo,$notes,$followUp,$lostReason,$campaign,$idNumber,$kraPin,$poBox,$idCardFront,$idCardBack,$id]);
            if ($canEditCrm && $assignedTo && $assignedTo !== $prevAssigned) {
                require_once __DIR__ . '/../../includes/notifications.php';
                createNotification((int)$assignedTo, 'info',
                    "Lead Assigned: {$name}",
                    $interestedIn ? "Interested in: {$interestedIn}" : 'You have been assigned a CRM lead.',
                    BASE_URL . '/modules/crm/view_lead.php?id=' . $id
                );
            }
            setFlash('success','Lead updated.');
        }
        redirect(BASE_URL.'/modules/crm/view_lead.php?id='.$id);
    }

    if ($action === 'convert' && canWrite('crm')) {
        // Convert to client if not already linked
        if (!$lead['client_id']) {
            $db->prepare("INSERT INTO clients (name,phone,email,status) VALUES (?,?,?,'active')")
               ->execute([$lead['name'], $lead['phone'], $lead['email']]);
            $clientId = (int)$db->lastInsertId();
            $db->prepare("UPDATE crm_leads SET client_id=?,stage='delivered',converted_at=NOW(),updated_at=NOW() WHERE id=?")
               ->execute([$clientId, $id]);
            logActivity('create','clients',$clientId,"Converted from CRM lead #{$id}");
            setFlash('success','Lead converted to client. You can now record a sale.');
            redirect(BASE_URL.'/modules/clients/view.php?id='.$clientId);
        }
        redirect(BASE_URL.'/modules/crm/view_lead.php?id='.$id);
    }

    if ($action === 'pin_car' && canWrite('crm')) {
        $carId    = (int)($_POST['car_id'] ?? 0) ?: null;
        $oldCarId = (int)($lead['pinned_car_id'] ?? 0) ?: null;
        $db->prepare("UPDATE crm_leads SET pinned_car_id = ?, updated_at = NOW() WHERE id = ?")
           ->execute([$carId, $id]);
        // If lead is already reserved, keep car status in sync
        if ($lead['stage'] === 'reserved') {
            if ($oldCarId && $oldCarId !== $carId) {
                $db->prepare("UPDATE cars SET status='arrived', updated_at=NOW() WHERE id=? AND status='reserved'")->execute([$oldCarId]);
            }
            if ($carId) {
                $db->prepare("UPDATE cars SET status='reserved', updated_at=NOW() WHERE id=?")->execute([$carId]);
            }
        }
        setFlash('success', $carId ? 'Vehicle linked to lead.' : 'Vehicle link removed.');
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    if ($action === 'reserve_lead' && canWrite('crm')) {
        $hasExistingReservation = ($lead['stage'] === 'reserved') || (($lead['reservation_status'] ?? '') === 'pending_approval');
        // Only Super Admin may UPDATE an existing reservation
        if ($hasExistingReservation && !$isSuperAdmin) {
            setFlash('danger', 'Only Super Admin can update an existing reservation.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }
        $reserveCarId    = (int)($_POST['reserve_car_id'] ?? 0) ?: null;
        $depositAmt      = (float)($_POST['deposit_amount'] ?? 0);
        $depositDate     = trim($_POST['deposit_date'] ?? '') ?: date('Y-m-d');
        $depositNotes    = trim($_POST['deposit_notes'] ?? '') ?: null;
        $agreedSalePrice = (float)($_POST['agreed_sale_price'] ?? 0) ?: null;
        $dueDate         = trim($_POST['due_date'] ?? '') ?: null;
        require_once __DIR__ . '/../../includes/notifications.php';

        if ($isSuperAdmin) {
            // Super Admin: takes effect immediately (create or update)
            $db->prepare("
                UPDATE crm_leads
                SET stage='reserved',
                    reservation_status = 'approved',
                    pinned_car_id     = COALESCE(?, pinned_car_id),
                    deposit_amount    = ?,
                    deposit_date      = ?,
                    deposit_notes     = ?,
                    agreed_sale_price = ?,
                    due_date          = ?,
                    updated_at        = NOW()
                WHERE id = ?
            ")->execute([$reserveCarId, $depositAmt, $depositDate, $depositNotes, $agreedSalePrice, $dueDate, $id]);
            $carForStatus = $reserveCarId ?: (int)($lead['pinned_car_id'] ?? 0);
            if ($carForStatus) {
                $db->prepare("UPDATE cars SET status='reserved', updated_at=NOW() WHERE id=?")->execute([$carForStatus]);
            }
            require_once __DIR__ . '/../../includes/dispatch.php';
            dispatchToRoles(['admin','sales_manager','general_manager'], 'reservation', [
                'title'   => "Vehicle Reserved: {$lead['name']}",
                'message' => "Deposit: " . money($depositAmt) . ($depositNotes ? " — {$depositNotes}" : ''),
                'link'    => BASE_URL . '/modules/crm/view_lead.php?id=' . $id,
            ]);
            dispatchReservationToClient($db, $lead, $id, $carForStatus, $depositAmt);
            logActivity('update', 'crm_leads', $id, "Reservation saved by Super Admin. Deposit: " . number_format($depositAmt, 2));
            setFlash('success', 'Reservation saved. Proforma Invoice and Sales Agreement are ready below.');
        } else {
            // Below approver level: the reservation is recorded but held. See
            // reservationApproverRoles() for who may release it.
            // The lead stage and the vehicle do NOT change until it is approved.
            $db->prepare("
                UPDATE crm_leads
                SET reservation_status = 'pending_approval',
                    pinned_car_id     = COALESCE(?, pinned_car_id),
                    deposit_amount    = ?,
                    deposit_date      = ?,
                    deposit_notes     = ?,
                    agreed_sale_price = ?,
                    due_date          = ?,
                    updated_at        = NOW()
                WHERE id = ?
            ")->execute([$reserveCarId, $depositAmt, $depositDate, $depositNotes, $agreedSalePrice, $dueDate, $id]);
            notifyRoles(reservationApproverRoles(), 'alert',
                "Reservation Approval Needed: {$lead['name']}",
                "Submitted by {$me['name']}. Deposit: " . money($depositAmt) . " — review and approve.",
                BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '&dp_open=1'
            );
            logActivity('update', 'crm_leads', $id, "Reservation submitted for approval by {$me['name']}. Deposit: " . number_format($depositAmt, 2));
            setFlash('success', 'Reservation submitted — awaiting approval.');
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    if ($action === 'approve_reservation' && reservationCanApprove($me)) {
        // Approving reserves a car and confirms a deposit, and the forms
        // that post it already carried a token nothing was checking.
        verifyCsrf();
        if (($lead['reservation_status'] ?? '') !== 'pending_approval') {
            setFlash('warning', 'No pending reservation to approve.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }
        $db->prepare("UPDATE crm_leads SET stage='reserved', reservation_status='approved', updated_at=NOW() WHERE id=?")->execute([$id]);
        $pinnedCarId = (int)($lead['pinned_car_id'] ?? 0);
        if ($pinnedCarId) {
            $db->prepare("UPDATE cars SET status='reserved', updated_at=NOW() WHERE id=?")->execute([$pinnedCarId]);
        }
        // Keep the delivery protocol in sync — approval of the reservation IS step 1
        try {
            $db->prepare("INSERT INTO crm_delivery_protocol (lead_id, s1_moved_at, s1_approved_at) VALUES (?, NOW(), NOW())
                          ON DUPLICATE KEY UPDATE s1_moved_at = COALESCE(s1_moved_at, NOW()), s1_approved_at = COALESCE(s1_approved_at, NOW())")->execute([$id]);
        } catch (\Throwable $_) {}
        require_once __DIR__ . '/../../includes/notifications.php';
        require_once __DIR__ . '/../../includes/dispatch.php';
        dispatchToRoles(['sales_manager','sales_officer','customer_relations','supervisor'], 'reservation', [
            'title'   => "Reservation Approved: {$lead['name']}",
            'message' => "Approved by {$me['name']}. The vehicle is now reserved.",
            'link'    => BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '&dp_open=1',
        ]);
        dispatchReservationToClient($db, $lead, $id, $pinnedCarId,
                                    (float)($lead['deposit_amount'] ?? 0));
        logActivity('update', 'crm_leads', $id,
            "Reservation approved by {$me['name']} (" . str_replace('_', ' ', (string)$me['role']) . ").");
        setFlash('success', 'Reservation approved. The vehicle is now reserved.');
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    // ── Signed paperwork against this deal ──────────────────────────────────
    // One handler for all three summaries; which part of the deal it belongs to
    // arrives as 'context' rather than as a different action.
    // ── Asking the buyer for their KYC papers ───────────────────────────────
    if ($action === 'kyc_request' && canWrite('crm')) {
        require_once __DIR__ . '/_kyc.php';
        $r = kycCreate($db, $id, (int)($_POST['agreement_id'] ?? 0) ?: null,
                       (array)($_POST['required'] ?? []),
                       (string)($_POST['email'] ?? ''),
                       (int)($_POST['days'] ?? KYC_DEFAULT_DAYS),
                       (int)$me['id']);
        if (!$r['ok']) {
            setFlash('error', $r['error']);
        } elseif (!empty($_POST['send_email'])) {
            // Opened and sent in one go. If the mail fails the link still
            // exists, so say so rather than implying nothing happened.
            $req  = kycFind($db, $r['token']);
            $sent = kycSend($db, $req, (string)($_POST['email'] ?? ''));
            setFlash($sent['ok'] ? 'success' : 'warning',
                $sent['ok'] ? 'Link created and emailed to ' . e($sent['to']) . '.'
                            : 'Link created, but the email did not send: ' . e($sent['error'])
                              . ' Copy the link below and send it yourself.');
        } else {
            setFlash('success', 'Link created. Copy it below and send it to the client.');
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#kyc');
    }

    if ($action === 'kyc_resend' && canWrite('crm')) {
        require_once __DIR__ . '/_kyc.php';
        $cur = kycCurrent($db, $id);
        if (!$cur) {
            setFlash('error', 'There is no open link to send.');
        } else {
            $sent = kycSend($db, kycFind($db, (string)$cur['token']), (string)($_POST['email'] ?? ''));
            setFlash($sent['ok'] ? 'success' : 'error',
                $sent['ok'] ? 'Sent to ' . e($sent['to']) . '.' : $sent['error']);
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#kyc');
    }

    if ($action === 'kyc_revoke' && canWrite('crm')) {
        require_once __DIR__ . '/_kyc.php';
        $r = kycRevoke($db, (int)($_POST['request_id'] ?? 0), $id);
        setFlash($r['ok'] ? 'success' : 'error',
            $r['ok'] ? 'The link has been withdrawn and will no longer open.' : $r['error']);
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#kyc');
    }

    if ($action === 'upload_lead_doc' && canWrite('crm')) {
        require_once __DIR__ . '/_documents.php';
        $ctx = (string)($_POST['context'] ?? 'other');
        $res = leadDocsStore(
            $db, $id, $ctx,
            (string)($_POST['doc_type'] ?? 'other'),
            (string)($_POST['title'] ?? ''),
            (string)($_POST['notes'] ?? ''),
            $_FILES['document'] ?? [],
            (int)$me['id']
        );
        setFlash($res['ok'] ? 'success' : 'error',
            $res['ok'] ? 'Document attached.' : $res['error']);
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#docs-' . $ctx);
    }

    if ($action === 'delete_lead_doc' && canWrite('crm')) {
        require_once __DIR__ . '/_documents.php';
        $res = leadDocsDelete($db, (int)($_POST['doc_id'] ?? 0), $id);
        setFlash($res['ok'] ? 'success' : 'error',
            $res['ok'] ? 'Document removed.' : $res['error']);
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    // ── Ancillary charges: the plates, the registration, the transfer ───────
    // Saved as a whole list rather than row by row: the form is a list the
    // operator edits until it is right, so it posts the list and chargesSave()
    // writes the list. The payments are a separate table and are untouched.
    if ($action === 'save_charges' && chargesCanWrite()) {
        verifyCsrf();
        // Written against the vehicle, not the lead. The plates belong to the
        // Harrier rather than to whoever is buying it, so correcting them here
        // corrects them in inventory and for any other deal on the same car.
        $acCarId = leadChargeCarId($db, $id);
        if ($acCarId <= 0) {
            setFlash('warning', 'Link a vehicle to this lead first — ancillary charges '
                . 'belong to the car, so there is nothing to record them against yet.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#charges');
        }
        [$acI, $acA, $acN] = chargesFromPost($_POST);
        $r = carChargesSave($db, $acCarId, $acI, $acA, $acN, $uid);
        if (!$r['ok']) {
            setFlash('danger', $r['error']);
        } elseif ($r['count'] === 0) {
            setFlash('success', 'Ancillary charges cleared for this vehicle.');
        } else {
            setFlash('success', $r['count'] . ' charge' . ($r['count'] === 1 ? '' : 's')
                . ' saved against the vehicle, totalling ' . money($r['total']) . '.');
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#charges');
    }

    if ($action === 'charge_payment' && chargesCanWrite()) {
        verifyCsrf();
        require_once __DIR__ . '/../finance/_accounts.php';
        $r = chargeAddPayment($db, $id,
            (float)str_replace(',', '', (string)($_POST['amount'] ?? 0)),
            (string)($_POST['paid_on'] ?? ''),
            (string)($_POST['method'] ?? ''),
            (string)($_POST['bank_key'] ?? ''),
            (string)($_POST['reference'] ?? ''),
            (string)($_POST['notes'] ?? ''),
            $uid, acctFromRequest($db));

        if (!$r['ok']) {
            setFlash('danger', $r['error']);
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#charges');
        }
        setFlash('success', 'Payment recorded — receipt ' . $r['receipt'] . '. '
            . ($r['balance'] > 0.009
                ? money($r['balance']) . ' still owing on the charges.'
                : 'The charges are settled in full.'));
        // Straight to the receipt: somebody taking money has a customer in
        // front of them waiting for it.
        redirect(BASE_URL . '/modules/crm/charge_receipt.php?id=' . $r['id']);
    }

    if ($action === 'void_charge_payment') {
        verifyCsrf();
        if (!chargesCanVoid($me)) {
            setFlash('danger', 'Only a manager can reverse a payment.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#charges');
        }
        $r = chargeVoidPayment($db, (int)($_POST['payment_id'] ?? 0),
                               (string)($_POST['reason'] ?? ''), $uid);
        setFlash($r['ok'] ? 'success' : 'danger',
            $r['ok'] ? 'Payment ' . ($r['receipt'] ?: 'entry') . ' of '
                       . money($r['amount']) . ' reversed.'
                     : $r['error']);
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#charges');
    }

    if ($action === 'add_deposit' && canWrite('crm')) {
        $amt   = (float)($_POST['amount'] ?? 0);
        $date  = trim($_POST['deposit_date'] ?? '') ?: date('Y-m-d');
        $notes = trim($_POST['notes'] ?? '') ?: null;
        if ($amt > 0) {
            // Which of the company's accounts the deposit went into, so it
            // shows on that account's statement like any other money in.
            require_once __DIR__ . '/../finance/_accounts.php';
            $db->prepare("INSERT INTO crm_lead_deposits (lead_id, amount, deposit_date, notes, created_by, account_id)
                          VALUES (?,?,?,?,?,?)")
               ->execute([$id, $amt, $date, $notes, $uid, acctFromRequest($db)]);
            logActivity('update', 'crm_leads', $id, "Additional deposit recorded: " . number_format($amt, 2) . " on {$date}" . ($notes ? " — {$notes}" : ''));
            require_once __DIR__ . '/../../includes/dispatch.php';
            dispatchToRoles(['super_admin','admin','sales_manager'], 'deposit', [
                'title'   => "Additional Deposit: {$lead['name']}",
                'message' => money($amt) . " received on " . date('d M Y', strtotime($date)) . ($notes ? " — {$notes}" : ''),
                'link'    => BASE_URL . '/modules/crm/view_lead.php?id=' . $id,
            ]);

            // The receipt link shows every payment and the running total, which
            // is the whole reason a customer wants one after a top-up.
            $co   = getSetting('company_name', 'Mascardi');
            $link = dispatchDocLink('deposit', (int)$id, (int)($lead['client_id'] ?? 0));
            dispatchToClient((string)($lead['phone'] ?? ''), 'deposit',
                "Hello " . (explode(' ', trim((string)$lead['name']))[0] ?: 'there') . ",\n\n"
                . "We have received your payment of *" . money($amt) . "* on "
                . date('j M Y', strtotime($date)) . ". Thank you."
                . ($link !== '' ? "\n\nYour updated receipt, showing everything paid so far:" : ''),
                $link);
            setFlash('success', 'Additional deposit recorded.');
        } else {
            setFlash('warning', 'Enter a deposit amount greater than zero.');
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    /* Correcting a top-up after the fact.

       Both are gated on leadDepositCanManage() rather than canWrite('crm'):
       taking a payment is day-to-day work, but changing one that receipts and a
       signed agreement have already quoted is not. */
    if ($action === 'void_deposit') {
        verifyCsrf();
        if (!leadDepositCanManage()) {
            setFlash('danger', 'Only a super admin can reverse a deposit.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#deposits');
        }
        $r = leadDepositVoid($db, (int)($_POST['deposit_id'] ?? 0), $id,
                             (string)($_POST['reason'] ?? ''), $uid);
        setFlash($r['ok'] ? 'success' : 'danger',
            $r['ok'] ? 'Deposit of ' . money($r['amount']) . ' reversed. The balance '
                       . 'and every document reprinted from now on read without it.'
                     : $r['error']);
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#deposits');
    }

    if ($action === 'edit_deposit') {
        verifyCsrf();
        if (!leadDepositCanManage()) {
            setFlash('danger', 'Only a super admin can edit a deposit.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#deposits');
        }
        require_once __DIR__ . '/../finance/_accounts.php';
        $r = leadDepositEdit(
            $db,
            (int)($_POST['deposit_id'] ?? 0),
            $id,
            (float)($_POST['amount'] ?? 0),
            trim((string)($_POST['deposit_date'] ?? '')),
            isset($_POST['notes']) ? (string)$_POST['notes'] : null,
            acctFromRequest($db),
            $uid
        );
        if (!$r['ok']) {
            setFlash('danger', $r['error']);
        } elseif (empty($r['changed'])) {
            setFlash('info', 'Nothing was changed on that deposit.');
        } else {
            setFlash('success', 'Deposit corrected — ' . implode('; ', $r['changes']) . '.');
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#deposits');
    }

    // ── Delivery Protocol actions (6-step gated workflow) ────────────────────
    if ($action === 'dp_action') {
        $dpStep = $_POST['dp'] ?? '';
        require_once __DIR__ . '/../../includes/notifications.php';
        try { $db->prepare("INSERT IGNORE INTO crm_delivery_protocol (lead_id) VALUES (?)")->execute([$id]); } catch (\Throwable $_) {}
        $st = $db->prepare("SELECT * FROM crm_delivery_protocol WHERE lead_id = ?");
        $st->execute([$id]);
        $dp = $st->fetch() ?: [];

        $leadUrl  = BASE_URL . '/modules/crm/view_lead.php?id=' . $id;
        $leadUrlDp = $leadUrl . '&dp_open=1';
        $isCR     = in_array($me['role'], ['customer_relations', 'super_admin', 'admin']);
        $isSales  = in_array($me['role'], ['sales_person', 'super_admin', 'admin']);
        $step1Done = !empty($dp['s1_approved_at']) || $lead['stage'] === 'reserved' || $lead['stage'] === 'delivered';
        $fail = function (string $msg) use ($leadUrl) { setFlash('danger', $msg); redirect($leadUrl); };

        switch ($dpStep) {
            case 'move_b3':
                if (!canWrite('crm'))                     $fail('You do not have permission for this step.');
                if ($step1Done)                           $fail('This lead is already reserved.');
                if ($dpPrice <= 0)                        $fail('Set the agreed sale price (or link a priced vehicle) before moving to B3.');
                if ($totalDeposit < $dpPrice * 0.20)      $fail('Client must pay at least 20% of the vehicle value (KES ' . number_format($dpPrice * 0.20) . ') before moving to B3 Reservation. Recorded so far: KES ' . number_format($totalDeposit) . '.');
                $db->prepare("UPDATE crm_delivery_protocol SET s1_moved_at = NOW() WHERE lead_id = ?")->execute([$id]);
                $db->prepare("UPDATE crm_leads SET reservation_status = 'pending_approval', updated_at = NOW() WHERE id = ?")->execute([$id]);
                notifyRoles(['super_admin','admin','supervisor','sales_officer'], 'alert',
                    "B3 Reservation Approval: {$lead['name']}",
                    "20% deposit confirmed (KES " . number_format($totalDeposit) . " of KES " . number_format($dpPrice) . "). Approval needed.",
                    $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: moved to B3 Reservation, awaiting approval.');
                setFlash('success', 'Moved to B3 Reservation — Super Admin, Supervisor and Sales Office have been notified.');
                break;

            case 'approve_b3':
                if (!$isSuperAdmin)                       $fail('Only Super Admin can approve the B3 reservation.');
                if (empty($dp['s1_moved_at']))            $fail('B3 move has not been requested yet.');
                if (!empty($dp['s1_approved_at']))        $fail('Already approved.');
                $db->prepare("UPDATE crm_delivery_protocol SET s1_approved_at = NOW() WHERE lead_id = ?")->execute([$id]);
                $db->prepare("UPDATE crm_leads SET stage = 'reserved', reservation_status = 'approved', updated_at = NOW() WHERE id = ?")->execute([$id]);
                if (!empty($lead['pinned_car_id'])) {
                    $db->prepare("UPDATE cars SET status = 'reserved', updated_at = NOW() WHERE id = ?")->execute([(int)$lead['pinned_car_id']]);
                }
                notifyRoles(['customer_relations','sales_officer','supervisor','super_admin','admin'], 'sale',
                    "B3 Approved: {$lead['name']}", "The vehicle is now Reserved. Proceed to Service when ready.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: B3 reservation approved.');
                setFlash('success', 'B3 approved — the vehicle is now Reserved.');
                break;

            case 'proceed_service':
                if (!$isCR)                               $fail('Only Customer Relations can start the Service step.');
                if (!$step1Done)                          $fail('Complete Step 1 (B3 Reservation) first.');
                if (!empty($dp['s2_service_at']))         $fail('Service step already started.');
                $db->prepare("UPDATE crm_delivery_protocol SET s2_service_at = NOW() WHERE lead_id = ?")->execute([$id]);
                notifyRoles(['sales_person','super_admin','admin'], 'info',
                    "Service Requested: {$lead['name']}", "Confirm and move the vehicle to the workshop.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: proceed to Service — Sales Person notified.');
                setFlash('success', 'Service requested — Sales Person has been notified.');
                break;

            case 'confirm_workshop':
                if (!$isSales)                            $fail('Only the Sales Person can confirm the move to workshop.');
                if (empty($dp['s2_service_at']))          $fail('Service has not been requested yet.');
                if (!empty($dp['s2_confirmed_at']))       $fail('Already confirmed.');
                $db->prepare("UPDATE crm_delivery_protocol SET s2_confirmed_at = NOW() WHERE lead_id = ?")->execute([$id]);
                notifyRoles(['workshop_manager','super_admin','admin'], 'info',
                    "Vehicle Incoming: {$lead['name']}", "Reserved vehicle confirmed for workshop service.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: confirmed — vehicle moved to workshop.');
                setFlash('success', 'Confirmed — vehicle moved to workshop.');
                break;

            case 'workshop_done':
                if (!$isSales && $me['role'] !== 'workshop_manager') $fail('Only the Sales Person or Workshop Manager can check the vehicle out of the workshop.');
                if (empty($dp['s2_confirmed_at']))        $fail('The vehicle has not been moved to the workshop yet.');
                if (!empty($dp['s2_workshop_done_at']))   $fail('Already checked out.');
                $db->prepare("UPDATE crm_delivery_protocol SET s2_workshop_done_at = NOW() WHERE lead_id = ?")->execute([$id]);
                notifyRoles(['customer_relations','super_admin','admin'], 'info',
                    "Workshop Complete: {$lead['name']}", "Vehicle checked out of workshop. You may proceed to Registration & Payment.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: vehicle checked out of workshop.');
                setFlash('success', 'Vehicle checked out of workshop — Step 3 unlocked.');
                break;

            case 'request_reg':
                if (!$isCR)                               $fail('Only Customer Relations can request registration.');
                if (empty($dp['s2_workshop_done_at']))    $fail('Complete Step 2 (Service) first.');
                if (!empty($dp['s3_requested_at']))       $fail('Registration already requested.');
                $db->prepare("UPDATE crm_delivery_protocol SET s3_requested_at = NOW() WHERE lead_id = ?")->execute([$id]);
                notifyRoles(['super_admin','admin'], 'alert',
                    "Vehicle Registration Needed: {$lead['name']}", "Register the vehicle, enter the registration number, and confirm full payment.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: registration & full-payment confirmation requested.');
                setFlash('success', 'Super Admin has been notified to register the vehicle and confirm full payment.');
                break;

            case 'complete_reg':
                if (!$isSuperAdmin)                       $fail('Only Super Admin can complete registration.');
                if (empty($dp['s3_requested_at']))        $fail('Registration has not been requested yet.');
                if (!empty($dp['s3_completed_at']))       $fail('Registration already completed.');
                $regNo = strtoupper(trim($_POST['reg_number'] ?? ''));
                if ($regNo === '')                        $fail('Enter the registration number.');
                // Cash and credit are alternatives, not extras: a credit sale is
                // settled over time so full payment cannot be confirmed, but the
                // step still has to complete. Require exactly one.
                $onCredit = !empty($_POST['on_credit']);
                $paidFull = !empty($_POST['payment_confirmed']);
                if (!$onCredit && !$paidFull) $fail('Tick either the full-payment confirmation or "Purchased on credit".');
                if ($onCredit && $paidFull)   $fail('A sale is either fully paid or on credit — tick only one.');

                $db->prepare("UPDATE crm_delivery_protocol
                              SET s3_reg_number = ?, s3_on_credit = ?, s3_completed_at = NOW()
                              WHERE lead_id = ?")
                   ->execute([$regNo, $onCredit ? 1 : 0, $id]);
                if (!empty($lead['pinned_car_id'])) {
                    try { $db->prepare("UPDATE cars SET registration_number = ?, updated_at = NOW() WHERE id = ?")->execute([$regNo, (int)$lead['pinned_car_id']]); } catch (\Throwable $_) {}
                }

                $settleWord = $onCredit ? 'sold on credit' : 'full payment confirmed';
                notifyRoles(['customer_relations','sales_person','super_admin','admin'], 'sale',
                    "Registered: {$lead['name']}", "Reg No. {$regNo}. " . ucfirst($settleWord) . " — proceed to PDI.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, "Delivery Protocol: vehicle registered ({$regNo}), {$settleWord}.");
                setFlash('success', $onCredit
                    ? 'Registration saved and marked as a credit sale — the credit summary stays available after delivery. Step 4 (PDI) unlocked.'
                    : 'Registration and full payment confirmed — Step 4 (PDI) unlocked.');
                break;

            case 'request_pdi':
                if (!$isCR)                               $fail('Only Customer Relations can request PDI.');
                if (empty($dp['s3_completed_at']))        $fail('Complete Step 3 (Registration & Payment) first.');
                if (!empty($dp['s4_requested_at']))       $fail('PDI already requested.');
                $db->prepare("UPDATE crm_delivery_protocol SET s4_requested_at = NOW() WHERE lead_id = ?")->execute([$id]);
                notifyRoles(['sales_person','super_admin','admin'], 'info',
                    "PDI Requested: {$lead['name']}", "Confirm and carry out the Pre-Delivery Inspection.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: PDI requested.');
                setFlash('success', 'PDI requested — Sales Person has been notified.');
                break;

            case 'confirm_pdi':
                if (!$isSales)                            $fail('Only the Sales Person can confirm PDI.');
                if (empty($dp['s4_requested_at']))        $fail('PDI has not been requested yet.');
                if (!empty($dp['s4_confirmed_at']))       $fail('PDI already confirmed.');
                $db->prepare("UPDATE crm_delivery_protocol SET s4_confirmed_at = NOW() WHERE lead_id = ?")->execute([$id]);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: PDI confirmed / in progress.');
                setFlash('success', 'PDI confirmed — mark it completed when done.');
                break;

            case 'pdi_done':
                if (!$isSales)                            $fail('Only the Sales Person can complete PDI.');
                if (empty($dp['s4_confirmed_at']))        $fail('Confirm the PDI first.');
                if (!empty($dp['s4_completed_at']))       $fail('PDI already completed.');
                $db->prepare("UPDATE crm_delivery_protocol SET s4_completed_at = NOW() WHERE lead_id = ?")->execute([$id]);
                notifyRoles(['customer_relations','super_admin','admin'], 'sale',
                    "PDI Completed: {$lead['name']}", "Proceed to the Delivery Experience step.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: PDI completed.');
                setFlash('success', 'PDI completed — Step 5 (Delivery Experience) unlocked.');
                break;

            case 'delivery_exp':
                if (!$isCR)                               $fail('Only Customer Relations can confirm the Delivery Experience.');
                if (empty($dp['s4_completed_at']))        $fail('Complete Step 4 (PDI) first.');
                if (!empty($dp['s5_confirmed_at']))       $fail('Delivery Experience already confirmed.');
                $items = trim($_POST['items'] ?? '');
                $loc   = trim($_POST['location'] ?? '');
                if ($items === '')                        $fail('List the items needed for the delivery experience.');
                if ($loc === '')                          $fail('Select/enter the delivery location.');
                $db->prepare("UPDATE crm_delivery_protocol SET s5_items = ?, s5_location = ?, s5_confirmed_at = NOW() WHERE lead_id = ?")->execute([$items, $loc, $id]);
                logActivity('update', 'crm_leads', $id, "Delivery Protocol: delivery experience confirmed — location: {$loc}.");
                setFlash('success', 'Delivery Experience confirmed — Step 6 (Delivery Note) unlocked.');
                break;

            case 'request_note':
                if (!$isCR)                               $fail('Only Customer Relations can request the delivery note.');
                if (empty($dp['s5_confirmed_at']))        $fail('Complete Step 5 (Delivery Experience) first.');
                if (!empty($dp['s6_requested_at']))       $fail('Delivery note confirmation already requested.');
                $db->prepare("UPDATE crm_delivery_protocol SET s6_requested_at = NOW() WHERE lead_id = ?")->execute([$id]);
                notifyRoles(['super_admin','admin','supervisor'], 'alert',
                    "Delivery Note Confirmation: {$lead['name']}", "Confirm so Customer Relations can print the delivery note.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, 'Delivery Protocol: delivery note confirmation requested.');
                setFlash('success', 'Super Admin and Supervisor have been notified to confirm the delivery note.');
                break;

            case 'approve_note':
                if (!$isSuperAdmin && $me['role'] !== 'supervisor') $fail('Only Super Admin or Supervisor can confirm the delivery note.');
                if (empty($dp['s6_requested_at']))        $fail('Delivery note confirmation has not been requested.');
                if (!empty($dp['s6_approved_at']))        $fail('Already confirmed.');
                $db->prepare("UPDATE crm_delivery_protocol SET s6_approved_at = NOW(), s6_approved_by = ? WHERE lead_id = ?")->execute([$uid, $id]);
                // The protocol is complete — mark the lead delivered and retire the vehicle
                $db->prepare("UPDATE crm_leads SET stage='delivered', delivered_at = NOW(), converted_at = COALESCE(converted_at, NOW()), updated_at = NOW() WHERE id = ?")->execute([$id]);
                if (!empty($lead['pinned_car_id'])) {
                    $db->prepare("UPDATE cars SET status='delivered', show_on_website=0, updated_at=NOW() WHERE id=?")->execute([(int)$lead['pinned_car_id']]);
                }
                // Same handover as the stage-change path: the buyer becomes a
                // client and the vehicle is registered to them, so a later
                // service booking finds both already on file.
                $__ref      = crmSettleConsignmentOnDelivery($db, $lead);
                $__clientId = crmDeliverLeadToClient($db, $lead);

                // The car has been sold. Write it into the sales book now
                // rather than waiting for somebody to open a report — that
                // wait is why cars delivered this month never showed up there.
                require_once __DIR__ . '/../sales/_sync.php';
                salesSyncFromLeads($db, $id);
                notifyRoles(['customer_relations','sales_person','sales_manager','super_admin','admin'], 'sale',
                    "Delivery Note Confirmed: {$lead['name']}", "Confirmed by {$me['name']}. The delivery note can now be printed.", $leadUrlDp);
                logActivity('update', 'crm_leads', $id, "Delivery Protocol: delivery note confirmed by {$me['name']}. Lead marked Delivered.");
                setFlash('success', 'Delivery note confirmed — Customer Relations can now print it.'
                    . ($__clientId ? ' ' . e($lead['name']) . ' has been added to Clients with their vehicle.' : '')
                    . ($__ref ? ' Consignment ' . e($__ref) . ' settled — owner payout pending.' : ''));
                break;

            default:
                $fail('Unknown protocol step.');
        }
        redirect($leadUrl);
    }

    if ($action === 'import_order_lead' && canWrite('crm')) {
        $importVehicle = trim($_POST['import_vehicle_details'] ?? '') ?: null;
        $expectedArr   = trim($_POST['expected_arrival_date'] ?? '') ?: null;
        $depositAmt    = (float)($_POST['deposit_amount'] ?? 0);
        $depositNotes  = trim($_POST['deposit_notes'] ?? '') ?: null;
        $agreedPrice   = (float)($_POST['agreed_sale_price'] ?? 0) ?: null;
        $dueDate       = trim($_POST['due_date'] ?? '') ?: null;
        $db->prepare("
            UPDATE crm_leads
            SET stage                  = 'import_order',
                import_vehicle_details = ?,
                expected_arrival_date  = ?,
                deposit_amount         = ?,
                deposit_date           = CURDATE(),
                deposit_notes          = ?,
                agreed_sale_price      = ?,
                due_date               = ?,
                updated_at             = NOW()
            WHERE id = ?
        ")->execute([$importVehicle, $expectedArr, $depositAmt, $depositNotes, $agreedPrice, $dueDate, $id]);
        require_once __DIR__ . '/../../includes/notifications.php';
        notifyRoles(['admin','sales_manager','general_manager'], 'sale',
            "Import Order: {$lead['name']}",
            ($importVehicle ? $importVehicle . ' — ' : '') . "Deposit: " . money($depositAmt),
            BASE_URL . '/modules/crm/view_lead.php?id=' . $id
        );
        logActivity('update', 'crm_leads', $id, "Import order created. Vehicle: " . ($importVehicle ?? '—') . ". Deposit: " . number_format($depositAmt, 2));
        setFlash('success', 'Import Order saved. Documents are ready below.');
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    if ($action === 'deliver_lead' && canWrite('crm')) {
        $deliveryDate  = trim($_POST['delivery_date']  ?? '') ?: date('Y-m-d');
        $deliveryNotes = trim($_POST['delivery_notes'] ?? '') ?: null;

        $db->prepare("
            UPDATE crm_leads
            SET stage        = 'delivered',
                delivered_at = ?,
                converted_at = COALESCE(converted_at, NOW()),
                updated_at   = NOW()
            WHERE id = ?
        ")->execute([$deliveryDate, $id]);

        // Remove car from inventory: mark delivered and hide from website
        $pinnedCarId = (int)($lead['pinned_car_id'] ?? 0);
        if ($pinnedCarId) {
            $db->prepare("UPDATE cars SET status='delivered', show_on_website=0, updated_at=NOW() WHERE id=?")
               ->execute([$pinnedCarId]);
        }

        if ($deliveryNotes) {
            $db->prepare("INSERT INTO crm_activities (lead_id, type, summary, created_by) VALUES (?,?,?,?)")
               ->execute([$id, 'note', 'Delivery note: ' . $deliveryNotes, $me['id']]);
        }

        require_once __DIR__ . '/../../includes/dispatch.php';
        dispatchToRoles(['admin','sales_manager','general_manager'], 'delivery', [
            'title'   => "Vehicle Delivered: {$lead['name']}",
            'message' => "Delivery confirmed on " . date('d M Y', strtotime($deliveryDate)),
            'link'    => BASE_URL . '/modules/crm/view_lead.php?id=' . $id,
        ]);

        // No document link: a delivery note is signed on paper at handover and
        // there is no customer-facing version of it to send.
        $co  = getSetting('company_name', 'Mascardi');
        $car = dispatchCarLabel($db, $pinnedCarId);
        dispatchToClient((string)($lead['phone'] ?? ''), 'delivery',
            "Hello " . (explode(' ', trim((string)$lead['name']))[0] ?: 'there') . ",\n\n"
            . "Your " . ($car !== '' ? $car : 'vehicle') . " has been delivered. "
            . "Thank you for choosing {$co}.\n\n"
            . "If anything at all needs attention, reply to this message and we will help.");
        logActivity('update', 'crm_leads', $id, "Vehicle delivered on $deliveryDate.");
        setFlash('success', 'Delivery confirmed! Delivery Note is ready below.');
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    if ($action === 'revoke_reservation' && reservationCanCancel()) {
        // Delegated so both entry points behave identically. The shared function
        // is what enforces the reason, snapshots the deposit before it is wiped,
        // and records the cancellation for the audit — none of which this handler
        // used to do when it reset the lead directly.
        $res = reservationCancel($db, $id,
            (string)($_POST['reason'] ?? ''), (string)($_POST['reason_code'] ?? 'other'), $uid);

        if (!$res['ok']) {
            setFlash('error', $res['error']);
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }

        require_once __DIR__ . '/../../includes/notifications.php';
        notifyRoles(['sales_manager','general_manager'], 'alert',
            "Reservation Revoked: {$lead['name']}",
            "Revoked by {$me['name']}. Lead returned to Active. Reason: "
                . trim((string)$_POST['reason']),
            BASE_URL . '/modules/crm/view_lead.php?id=' . $id
        );
        logActivity('update', 'crm_leads', $id,
            "Reservation revoked by {$me['name']}: " . trim((string)$_POST['reason']));

        $__who = $res['notify']['agent_name'] ?? '';
        setFlash('success', 'Reservation revoked. The vehicle is free and the lead is back to Active'
            . ($__who !== '' ? ' — ' . $__who . ' has been notified with your reason.' : '.'));

        header('Location: ' . BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        $__n = $res['notify'];
        afterResponse(function () use ($db, $__n, $me) {
            reservationNotifyCancelled($db, $__n, (string)$me['name']);
        });
        exit;
    }

    // ── Credit Payment Agreement ─────────────────────────────────────────────
    if ($action === 'save_credit' && canWrite('crm')) {
        require_once __DIR__ . '/credit_bootstrap.php';
        creditMigrate($db);

        $principal   = (float)($_POST['principal'] ?? 0);
        $interest    = (float)($_POST['interest_rate'] ?? 0); // annual interest %, per the form
        $months      = max(1, (int)($_POST['months'] ?? 1));
        $firstDue    = trim($_POST['first_due_date'] ?? '');
        $penaltyType = ($_POST['penalty_type'] ?? 'fixed') === 'percent' ? 'percent' : 'fixed';
        $penaltyVal  = (float)($_POST['penalty_value'] ?? 0);
        $agrDate     = trim($_POST['agreement_date'] ?? '') ?: date('Y-m-d');
        $saleDate    = trim($_POST['sale_agreement_date'] ?? '') ?: null;

        // Early Payment Concession — both optional, but they are printed into the
        // clause as a pair, so a lone half is treated as not set at all.
        $concDate   = trim($_POST['concession_date'] ?? '') ?: null;
        $concAmount = (float)($_POST['concession_amount'] ?? 0);
        if ($concDate && !strtotime($concDate)) $concDate = null;
        if ($concAmount <= 0)                   $concAmount = null;

        // Reducing balance interest calculation
        $red = creditCalculateReducingBalance($principal, $interest, $months);
        $totalRepayable = $red['total_repayable'];
        
        // Monthly payment = Reducing balance EMI (allow override if manually posted)
        $postedMonthly = (float)($_POST['monthly_payment'] ?? 0);
        $monthly       = $postedMonthly > 0 ? $postedMonthly : $red['monthly_payment'];

        $credErrors = [];
        if ($principal <= 0)                     $credErrors[] = 'Enter the credit amount.';
        if ($monthly <= 0)                       $credErrors[] = 'Enter the monthly payment.';
        if (!$firstDue || !strtotime($firstDue)) $credErrors[] = 'Set the first payment date.';
        $curYear = (int)substr((string)($db->query('SELECT CURDATE()')->fetchColumn() ?: date('Y-m-d')), 0, 4);
        if ((int)substr($agrDate, 0, 4) > $curYear) {
            $credErrors[] = 'Agreement date cannot be in a future year (' . substr($agrDate, 0, 4) . ').';
        }
        if ($penaltyType === 'percent' && ($penaltyVal < 0 || $penaltyVal > 100)) {
            $credErrors[] = 'A percentage penalty must be between 0 and 100.';
        }

        if ($credErrors) {
            setFlash('error', implode(' ', $credErrors));
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }

        // The term is passed, not inferred: $months is what was asked for, and
        // dividing the repayable total by the instalment to get it back added a
        // final payment of a few cents to about a third of agreements.
        $sched = creditBuildSchedule($totalRepayable, $monthly, $firstDue, $months);
        if (!$sched['count']) {
            setFlash('error', 'Those figures do not produce a payment schedule. Check the amounts.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }

        try {
            $existing = creditForLead($db, $id);
            if ($existing) {
                $db->prepare("UPDATE credit_agreements SET principal=?, monthly_payment=?, first_due_date=?,
                              installments=?, completion_date=?, total_repayable=?, penalty_type=?, penalty_value=?,
                              interest_rate=?, agreement_date=?, sale_agreement_date=?,
                              concession_date=?, concession_amount=?, car_id=?, client_id=?
                              WHERE id=?")
                   ->execute([$principal, $monthly, $firstDue, $sched['count'], $sched['completion_date'],
                              $sched['total'], $penaltyType, $penaltyVal, $interest, $agrDate, $saleDate,
                              $concDate, $concAmount,
                              (int)($lead['pinned_car_id'] ?? 0) ?: null, (int)($lead['client_id'] ?? 0) ?: null,
                              (int)$existing['id']]);
                $agrId = (int)$existing['id'];

                $paidSoFar = creditSummary($db, $agrId)['paid'];
                if ($paidSoFar > 0) {
                    if ($sched['total'] + 0.009 >= $paidSoFar) {
                        creditWriteSchedule($db, $agrId, $sched);
                        creditRebuildAllocation($db, $agrId);
                        setFlash('success', 'Credit agreement updated and existing payments (' . money($paidSoFar)
                            . ') re-applied across the ' . $sched['count'] . ' installments.');
                    } else {
                        setFlash('warning', 'Credit terms saved, but existing schedule was kept because '
                            . money($paidSoFar) . ' paid exceeds the new total (' . money($sched['total']) . ').');
                    }
                } else {
                    creditWriteSchedule($db, $agrId, $sched);
                    setFlash('success', 'Credit agreement updated — ' . $sched['count']
                        . ' installments, completing ' . date('d M Y', strtotime($sched['completion_date'])) . '.');
                }
            } else {
                $db->prepare("INSERT INTO credit_agreements
                        (lead_id, car_id, client_id, reference, agreement_date, sale_agreement_date,
                         principal, monthly_payment, first_due_date, installments, completion_date,
                         total_repayable, penalty_type, penalty_value, interest_rate,
                         concession_date, concession_amount, created_by)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                   ->execute([$id, (int)($lead['pinned_car_id'] ?? 0) ?: null,
                              (int)($lead['client_id'] ?? 0) ?: null, creditNextReference($db),
                              $agrDate, $saleDate, $principal, $monthly, $firstDue, $sched['count'],
                              $sched['completion_date'], $sched['total'], $penaltyType, $penaltyVal,
                              $interest, $concDate, $concAmount, (int)$me['id']]);
                $agrId = (int)$db->lastInsertId();
                creditWriteSchedule($db, $agrId, $sched);
                setFlash('success', 'Credit agreement created — ' . $sched['count']
                    . ' installments, completing ' . date('d M Y', strtotime($sched['completion_date'])) . '.');
                // The finance team hears of the new plan, and the buyer gets its
                // terms in their portal and by e-mail (modules/finance/_notify.php).
                try {
                    require_once __DIR__ . '/../finance/_notify.php';
                    finAfterNewPlan($db, $agrId, $sched, (float)$principal, (float)$monthly, (string)$firstDue);
                } catch (\Throwable $e) { error_log('save_credit (notify): ' . $e->getMessage()); }
            }
            logActivity('create', 'crm_leads', $id, 'Credit agreement saved: ' . money($principal)
                . ' over ' . $sched['count'] . ' installments');
        } catch (\Throwable $e) {
            error_log('save_credit: ' . $e->getMessage());
            setFlash('error', 'Could not save the credit agreement: ' . $e->getMessage());
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }

    if ($action === 'record_credit_payment' && canWrite('crm')) {
        require_once __DIR__ . '/credit_bootstrap.php';
        creditMigrate($db);

        $agr = creditForLead($db, $id);
        $amt = (float)str_replace(',', '', (string)($_POST['amount'] ?? 0));
        $on  = trim($_POST['paid_on'] ?? '') ?: date('Y-m-d');

        if (!$agr) {
            setFlash('error', 'There is no credit agreement on this lead.');
        } elseif ($amt <= 0) {
            setFlash('error', 'Enter the amount received.');
        } else {
            try {
                // Through the shared helper, so a credit payment taken here is
                // recorded, allocated, receipted and emailed exactly as one
                // taken in the finance portal. Two ways of taking money is how
                // the two screens end up disagreeing.
                require_once __DIR__ . '/../finance/_credit.php';
                require_once __DIR__ . '/../finance/_accounts.php';
                $res = creditRecordPayment($db, (int)$agr['id'], $amt, $on,
                    (string)($_POST['method'] ?? ''), (string)($_POST['reference'] ?? ''),
                    (string)($_POST['notes'] ?? ''), (int)$me['id'], acctFromRequest($db));

                if (!$res['ok']) throw new \RuntimeException($res['error']);
                $receipt = $res['receipt'];

                logActivity('create', 'crm_leads', $id, "Credit payment {$receipt} of " . money($amt) . ' recorded');
                // Whether the buyer was told is part of the outcome, not a detail.
                setFlash($res['emailed'] ? 'success' : 'warning',
                    'Payment of ' . money($amt) . ' recorded (' . $receipt . '). '
                    . ($res['balance'] > 0 ? 'Balance now ' . money($res['balance']) . '. '
                                            : 'The credit facility is now settled in full. ')
                    . ($res['emailed'] ? 'A confirmation has been emailed.' : $res['email_note']));
            } catch (\Throwable $e) {
                error_log('record_credit_payment: ' . $e->getMessage());
                setFlash('error', 'Could not record the payment: ' . $e->getMessage());
            }
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id . '#credit');
    }

    if ($action === 'schedule_test_drive' && canWrite('crm')) {
        $tdDate      = trim($_POST['td_date']         ?? '');
        $tdTime      = trim($_POST['td_time']         ?? '');
        $tdCarId     = (int)($_POST['td_car_id']      ?? 0) ?: null;
        $tdNotes     = trim($_POST['td_notes']        ?? '') ?: null;
        $tdDur       = (int)($_POST['td_duration']    ?? 60);
        $tdDriverId  = trim($_POST['td_driver_id_no'] ?? '') ?: null;
        $tdKdNum     = trim($_POST['td_kd_number']    ?? '') ?: null;
        $tdChassis   = trim($_POST['td_chassis_number'] ?? '') ?: null;
        $tdEntry     = trim($_POST['td_entry_number'] ?? '') ?: null;

        if (!$tdDate || !$tdTime) {
            setFlash('error', 'Date and time are required.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }
        if (!$tdDriverId || !$tdKdNum) {
            setFlash('error', 'Driver ID number and KD number are required.');
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
        }

        try {
            $db->prepare("CREATE TABLE IF NOT EXISTS crm_test_drives (
                id INT AUTO_INCREMENT PRIMARY KEY,
                lead_id INT NOT NULL, car_id INT NULL,
                scheduled_date DATE NOT NULL, scheduled_time TIME NOT NULL,
                duration_minutes INT DEFAULT 60,
                status ENUM('scheduled','completed','no_show','cancelled') DEFAULT 'scheduled',
                notes TEXT NULL, outcome TEXT NULL,
                created_by INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )")->execute([]);
        } catch (\Throwable $_) {}

        try {
            $db->prepare("
                INSERT INTO crm_test_drives
                    (lead_id, car_id, scheduled_date, scheduled_time, duration_minutes,
                     driver_id_no, kd_number, chassis_number, entry_number, notes, created_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)
            ")->execute([$id, $tdCarId, $tdDate, $tdTime, $tdDur,
                         $tdDriverId, $tdKdNum, $tdChassis, $tdEntry, $tdNotes, $uid]);

            $tdNewId = (int)$db->lastInsertId();
            $car = $tdCarId ? $db->prepare("SELECT make, model, registration_number FROM cars WHERE id=?")->execute([$tdCarId]) : null;
            $carDesc = $tdCarId ? (function() use ($db, $tdCarId) {
                $r = $db->prepare("SELECT make, model, registration_number FROM cars WHERE id=?");
                $r->execute([$tdCarId]); $r = $r->fetch();
                return $r ? "{$r['make']} {$r['model']}" . ($r['registration_number'] ? " ({$r['registration_number']})" : '') : '';
            })() : '';

            $db->prepare("INSERT INTO crm_activities (lead_id, type, summary, created_by) VALUES (?,?,?,?)")
               ->execute([$id, 'test_drive',
                   "Test drive scheduled: {$tdDate} at {$tdTime}" . ($carDesc ? " — {$carDesc}" : ''),
                   $uid]);

            setFlash('success', 'Test drive scheduled. <a href="' . BASE_URL . '/modules/crm/test_drive_slip.php?id=' . $tdNewId . '" target="_blank" class="alert-link">Print Slip</a>');
        } catch (\Throwable $e) {
            setFlash('error', 'Could not schedule: ' . $e->getMessage());
        }
        redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $id);
    }
}

// Load activities
$activities = $db->prepare("
    SELECT a.*, u.name AS by_name
    FROM crm_activities a
    LEFT JOIN users u ON u.id = a.created_by
    WHERE a.lead_id = ?
    ORDER BY a.created_at DESC
");
$activities->execute([$id]); $activities = $activities->fetchAll();

// Upcoming test drives for this lead
$testDrives = [];
try {
    $tdStmt = $db->prepare("
        SELECT td.*,
               c.make, c.model, c.registration_number, c.year AS car_year, c.color AS car_color,
               c.chassis_number AS car_chassis, c.entry_number AS car_entry
        FROM crm_test_drives td
        LEFT JOIN cars c ON c.id = td.car_id
        WHERE td.lead_id = ?
        ORDER BY td.scheduled_date DESC, td.scheduled_time DESC
        LIMIT 20
    ");
    $tdStmt->execute([$id]);
    $testDrives = $tdStmt->fetchAll();
} catch (\Throwable $_) {}

// Load pinned car + all images
$pinnedCar       = null;
$pinnedCarImages = [];
if ($lead['pinned_car_id']) {
    try {
        $s = $db->prepare("SELECT * FROM cars WHERE id = ?");
        $s->execute([$lead['pinned_car_id']]);
        $pinnedCar = $s->fetch() ?: null;

        if ($pinnedCar) {
            $imgQ = $db->prepare("SELECT file_path, is_primary FROM car_images WHERE car_id = ? " . CAR_IMAGE_ORDER);
            $imgQ->execute([$lead['pinned_car_id']]);
            $pinnedCarImages = $imgQ->fetchAll();
        }
    } catch (\Throwable $_) {}
}

// Cars available for reservation modal
$availCarsForModal = [];
try {
    $availCarsForModal = $db->query("
        SELECT id, make, model, year, color, registration_number,
               IFNULL(asking_price, 0)  AS asking_price,
               offer_price
        FROM cars WHERE car_type = 'inventory'
        ORDER BY make, model LIMIT 300
    ")->fetchAll();
} catch (\Throwable $_) {}

// Calculate and persist lead score
$score = calculateLeadScore($lead, $db);
try {
    $db->prepare("UPDATE crm_leads SET lead_score = ? WHERE id = ?")->execute([$score, $id]);
} catch (\Throwable $_) {}

[$stageLabel, $stageColor, $stageIcon] = $stages[$lead['stage']] ?? ['Unknown','secondary','fa-circle'];
$isOverdue = $lead['follow_up_date'] && $lead['follow_up_date'] < date('Y-m-d')
             && !in_array($lead['stage'],['lost','delivered']);

// Repeat buyer check — does this lead's phone/email match a previous buyer?
$repeatBuyer = false; $repeatBuyerCount = 0;
try {
    $rbOr = []; $rbP = [];
    if (!empty($lead['phone'])) { $rbOr[] = 'cs.buyer_phone = ?'; $rbP[] = $lead['phone']; }
    if (!empty($lead['email'])) { $rbOr[] = 'cs.buyer_email = ?'; $rbP[] = $lead['email']; }
    if ($rbOr) {
        $rbStmt = $db->prepare("SELECT COUNT(*) FROM car_sales cs WHERE cs.status='active' AND (" . implode(' OR ', $rbOr) . ")");
        $rbStmt->execute($rbP);
        $repeatBuyerCount = (int)$rbStmt->fetchColumn();
        $repeatBuyer = $repeatBuyerCount > 0;
    }
} catch (\Throwable $_) {}

include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h5 class="mb-1"><i class="fa fa-user me-2 text-primary"></i><?= e($lead['name']) ?></h5>
        <span class="badge bg-<?= $stageColor ?> me-1"><i class="fa <?= $stageIcon ?> me-1"></i><?= $stageLabel ?></span>
        <?php if ($isOverdue): ?>
        <span class="badge bg-danger">Follow-up overdue</span>
        <?php endif; ?>
        <span class="badge bg-<?= scoreColor($score) ?> ms-1" title="Lead Score">
            <i class="fa fa-star me-1"></i>Score: <?= $score ?>/100
        </span>
        <?php if ($repeatBuyer): ?>
        <span class="badge ms-1" style="background:#6d28d9;color:#fff" title="This contact has bought from us before">
            <i class="fa fa-rotate me-1"></i>Repeat Buyer (<?= $repeatBuyerCount ?> prev. purchase<?= $repeatBuyerCount > 1 ? 's' : '' ?>)
        </span>
        <?php endif; ?>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($lead['client_id']): ?>
        <a href="<?= BASE_URL ?>/modules/clients/view.php?id=<?= $lead['client_id'] ?>"
           class="btn btn-sm btn-success">
            <i class="fa fa-user-check me-1"></i>View Client
        </a>
        <a href="<?= BASE_URL ?>/modules/crm/client_history.php?client_id=<?= $lead['client_id'] ?>"
           class="btn btn-sm btn-outline-secondary">
            <i class="fa fa-clock-rotate-left me-1"></i>Comm. History
        </a>
        <a href="<?= BASE_URL ?>/modules/quotations/add.php?client_id=<?= $lead['client_id'] ?>"
           class="btn btn-sm btn-outline-info">
            <i class="fa fa-file-lines me-1"></i>New Quotation
        </a>
        <?php elseif (canWrite('crm') && $lead['stage'] !== 'lost'): ?>
        <a href="<?= BASE_URL ?>/modules/crm/convert_lead.php?id=<?= $id ?>"
           class="btn btn-sm btn-success">
            <i class="fa fa-user-plus me-1"></i>Convert to Client
        </a>
        <?php endif; ?>
        <!-- Quick contact actions -->
        <?php if (canWrite('crm') && !in_array($lead['stage'], ['lost','delivered'])): ?>
        <button type="button" class="btn btn-sm btn-outline-primary"
                data-bs-toggle="modal" data-bs-target="#scheduleTdModal">
            <i class="fa fa-car-side me-1"></i>Test Drive
        </button>
        <?php endif; ?>
        <?php if ($lead['pinned_car_id'] || $lead['interested_in']): ?>
        <a href="<?= BASE_URL ?>/modules/crm/proforma.php?lead_id=<?= $id ?>"
           target="_blank" class="btn btn-sm btn-outline-success">
            <i class="fa fa-file-invoice me-1"></i>Proforma
        </a>
        <?php endif; ?>
        <?php if ($lead['phone']): ?>
        <?php // Prefer the in-system dialer, which calls from the shared
              // call-centre number and logs the call against this lead. The
              // tel: link stays for anyone without call-centre access — it
              // hands off to whatever the device has. ?>
        <?php if (canAccess('callcenter')): ?>
        <a href="<?= BASE_URL ?>/modules/callcenter/dialer.php?to=<?= urlencode($lead['phone']) ?>&name=<?= urlencode($lead['name']) ?>&lead_id=<?= (int)$lead['id'] ?>"
           class="btn btn-sm btn-success" title="Call from the call centre">
            <i class="fa fa-phone me-1"></i><?= e($lead['phone']) ?>
        </a>
        <?php else: ?>
        <a href="tel:<?= e($lead['phone']) ?>" class="btn btn-sm btn-outline-success" title="Call">
            <i class="fa fa-phone me-1"></i><?= e($lead['phone']) ?>
        </a>
        <?php endif; ?>
        <?php
        $waNum = preg_replace('/[^0-9]/', '', $lead['phone']);
        if (str_starts_with($lead['phone'], '0')) $waNum = '254' . substr($waNum, 1);
        $agentName = $me['name'] ?? '';
        $company = getSetting('company_name', 'us');
        $interested = $lead['interested_in'] ?? '';
        $waMsg = "Hello {$lead['name']}! I'm {$agentName} from {$company}." . ($interested ? " Following up on your interest in the {$interested}." : '') . " When would be a good time to connect or visit our showroom?";
        ?>
        <a href="<?= e(waLinkFor($waNum, $waMsg, false)) ?>"
           target="_blank" class="btn btn-sm btn-outline-success" title="WhatsApp <?= e($lead['phone']) ?>">
            <i class="fab fa-whatsapp me-1"></i><i class="fa fa-phone"></i>
        </a>
        <button type="button" class="btn btn-sm btn-success"
                data-bs-toggle="modal" data-bs-target="#waTemplateModal">
            <i class="fab fa-whatsapp me-1"></i>WhatsApp
        </button>
        <?php endif; ?>
        <a href="leads.php" class="btn btn-sm btn-outline-secondary">
            <i class="fa fa-arrow-left me-1"></i>Back
        </a>
        <?php if ($canDeleteLeads): ?>
        <button type="button" class="btn btn-sm <?= $delBlockers ? 'btn-outline-secondary' : 'btn-danger' ?>"
                id="deleteLeadBtn" data-name="<?= e($lead['name']) ?>"
                title="<?= $delBlockers ? 'This lead cannot be deleted' : 'Delete this duplicate' ?>">
            <i class="fa fa-trash me-1"></i>Delete Lead
        </button>
        <?php endif; ?>
    </div>
</div>

<?php if ($canDeleteLeads): ?>
<!-- Delete confirmation modal -->
<div class="modal fade" id="deleteLeadModal" tabindex="-1" aria-labelledby="deleteLeadModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title text-danger" id="deleteLeadModalLabel">
                    <i class="fa fa-triangle-exclamation me-2"></i>Delete Lead
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <?php if ($delBlockers): ?>
                <!-- A lead carrying money or a history is a real deal, not a
                     duplicate. Say so here, with the reasons, rather than
                     offering a button that is going to be refused. -->
                <p class="mb-2">This lead cannot be deleted:</p>
                <p class="fw-bold fs-5 text-dark mb-3"><?= e($lead['name']) ?></p>
                <ul class="mb-3 ps-3" style="font-size:13px">
                    <?php foreach ($delBlockers as $b): ?>
                    <li><?= e($b) ?></li>
                    <?php endforeach; ?>
                </ul>
                <div class="alert alert-info py-2 mb-0" style="font-size:13px">
                    <i class="fa fa-circle-info me-1"></i>
                    Deleting is for duplicates. To close a deal that fell through,
                    move it to <strong>Lost</strong> &mdash; that keeps the record
                    and the money against it.
                </div>
                <?php else: ?>
                <p class="mb-2">You are about to permanently delete:</p>
                <p class="fw-bold fs-5 text-dark mb-3"><?= e($lead['name']) ?></p>
                <div class="alert alert-danger py-2 mb-0" style="font-size:13px">
                    <i class="fa fa-circle-exclamation me-1"></i>
                    Its activity timeline, follow-up reminders and enquiry notes go with it.
                    Call recordings and showroom visits are kept, unlinked.
                    <?php if (!empty($lead['pinned_car_id'])): ?>
                    Any reservation on the pinned car is released.
                    <?php endif; ?>
                    <strong>This cannot be undone.</strong>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                    <?= $delBlockers ? 'Close' : 'Cancel' ?>
                </button>
                <?php if (!$delBlockers): ?>
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action"  value="delete_lead">
                    <button type="submit" class="btn btn-danger">
                        <i class="fa fa-trash me-1"></i>Yes, Delete Permanently
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<script>
document.getElementById('deleteLeadBtn').addEventListener('click', function () {
    var modal = new bootstrap.Modal(document.getElementById('deleteLeadModal'));
    modal.show();
});
</script>
<?php endif; ?>

<div class="row g-4">
    <!-- Left: details + stage -->
    <div class="col-lg-4">

        <!-- Stage changer -->
        <?php if (canWrite('crm')): ?>
        <div class="card mb-3">
            <div class="card-header fw-semibold"><i class="fa fa-arrow-right me-2"></i>Move Stage</div>
            <div class="card-body p-2">
                <form method="POST" id="stageForm">
                    <input type="hidden" name="action" value="update_stage">
                    <input type="hidden" name="stage" id="stageInput" value="">
                    <input type="hidden" name="lost_reason" id="lostReasonInput" value="">
                    <div class="d-flex flex-wrap gap-1">
                    <?php foreach ($stages as $sk => [$sl,$sc,$si]): ?>
                        <?php if ($sk === 'lost'): ?>
                        <button type="button"
                                class="btn btn-sm <?= $lead['stage'] === $sk ? 'btn-'.$sc : 'btn-outline-'.$sc ?>"
                                data-bs-toggle="modal" data-bs-target="#lostModal">
                            <i class="fa <?= $si ?> me-1"></i><?= $sl ?>
                        </button>
                        <?php elseif ($sk === 'reserved'): ?>
                        <button type="button"
                                class="btn btn-sm <?= $lead['stage'] === $sk ? 'btn-'.$sc : 'btn-outline-'.$sc ?>"
                                data-bs-toggle="modal" data-bs-target="#reserveModal">
                            <i class="fa <?= $si ?> me-1"></i><?= $sl ?>
                        </button>
                        <?php elseif ($sk === 'import_order'): ?>
                        <button type="button"
                                class="btn btn-sm <?= $lead['stage'] === $sk ? 'btn-'.$sc : 'btn-outline-'.$sc ?>"
                                data-bs-toggle="modal" data-bs-target="#importOrderModal">
                            <i class="fa <?= $si ?> me-1"></i><?= $sl ?>
                        </button>
                        <?php elseif ($sk === 'delivered'): ?>
                        <button type="button"
                                class="btn btn-sm <?= $lead['stage'] === $sk ? 'btn-'.$sc : 'btn-outline-'.$sc ?>"
                                data-bs-toggle="modal" data-bs-target="#deliveryProtocolModal">
                            <i class="fa fa-clipboard-check me-1"></i>Delivery Protocol
                        </button>
                        <?php else: ?>
                        <button type="submit" name="stage" value="<?= $sk ?>"
                                class="btn btn-sm <?= $lead['stage'] === $sk ? 'btn-'.$sc : 'btn-outline-'.$sc ?>">
                            <i class="fa <?= $si ?> me-1"></i><?= $sl ?>
                        </button>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- Details -->
        <div class="card mb-3">
            <div class="card-header fw-semibold d-flex justify-content-between">
                <span><i class="fa fa-id-card me-2"></i>Lead Details</span>
            </div>
            <div class="card-body" style="font-size:13.5px">
                <dl class="row mb-0">
                    <dt class="col-5 text-muted">Phone</dt>
                    <dd class="col-7"><?= $lead['phone'] ? e($lead['phone']) : '—' ?></dd>
                    <dt class="col-5 text-muted">Email</dt>
                    <dd class="col-7 small"><?= $lead['email'] ? e($lead['email']) : '—' ?></dd>
                    <dt class="col-5 text-muted">Source</dt>
                    <dd class="col-7"><?= e($sourceLabels[$lead['source']] ?? $lead['source']) ?></dd>
                    <?php if (!empty($lead['campaign'])): ?>
                    <dt class="col-5 text-muted">Campaign</dt>
                    <dd class="col-7">
                        <span class="badge bg-info-subtle text-info border border-info-subtle">
                            <i class="fa fa-bullhorn me-1"></i><?= e($lead['campaign']) ?>
                        </span>
                    </dd>
                    <?php endif; ?>
                    <dt class="col-5 text-muted">Interested In</dt>
                    <dd class="col-7 small"><?= $lead['interested_in'] ? e($lead['interested_in']) : '—' ?></dd>
                    <dt class="col-5 text-muted">Budget</dt>
                    <dd class="col-7 fw-semibold text-success"><?= $lead['budget'] ? money((float)$lead['budget']) : '—' ?></dd>
                    <dt class="col-5 text-muted">Assigned To</dt>
                    <dd class="col-7"><?= e($lead['assigned_name'] ?? '—') ?></dd>
                    <dt class="col-5 text-muted">Follow-up</dt>
                    <dd class="col-7">
                        <?php if ($lead['follow_up_date']): ?>
                        <span class="badge <?= $isOverdue ? 'bg-danger' : 'bg-warning text-dark' ?>">
                            <?= fmtDate($lead['follow_up_date'],'d M Y') ?>
                        </span>
                        <?php else: ?>—<?php endif; ?>
                    </dd>
                    <dt class="col-5 text-muted">Added</dt>
                    <dd class="col-7 small text-muted"><?= fmtDate($lead['created_at'],'d M Y') ?></dd>
                    <?php if ($lead['notes']): ?>
                    <dt class="col-5 text-muted">Notes</dt>
                    <dd class="col-7 small"><?= nl2br(e($lead['notes'])) ?></dd>
                    <?php endif; ?>
                    <?php if ($lead['lost_reason']): ?>
                    <dt class="col-5 text-muted">Lost Reason</dt>
                    <dd class="col-7 small text-danger"><?= e($lead['lost_reason']) ?></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </div>

        <!-- Karl's automatic messages -->
        <?php include __DIR__ . '/_automsg_card.php'; ?>

        <!-- Linked Vehicle -->
        <?php
        $_primaryImg = null;
        foreach ($pinnedCarImages as $_img) { if ($_img['is_primary']) { $_primaryImg = $_img; break; } }
        if (!$_primaryImg && !empty($pinnedCarImages)) $_primaryImg = $pinnedCarImages[0];
        ?>
        <div class="card mb-3" style="position:relative;z-index:2">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center py-2">
                <span><i class="fa fa-car me-2 text-primary"></i>Linked Vehicle</span>
                <?php if ($pinnedCar && canWrite('crm')): ?>
                <form method="POST" id="unpinForm" class="d-inline">
                    <input type="hidden" name="action" value="pin_car">
                    <input type="hidden" name="car_id" value="">
                    <button type="submit" class="btn btn-xs btn-outline-danger"
                            style="font-size:11px;padding:2px 8px"
                            onclick="return confirm('Remove linked vehicle?')">
                        <i class="fa fa-unlink me-1"></i>Unlink
                    </button>
                </form>
                <?php endif; ?>
            </div>

            <?php if ($pinnedCar): ?>
            <!-- ── Rich vehicle display ──────────────────────────────── -->

            <?php if ($_primaryImg): ?>
            <!-- Main image + thumbnails -->
            <div style="background:#111;line-height:0">
                <img id="crmMainImg"
                     src="<?= BASE_URL ?>/uploads/cars/<?= e($_primaryImg['file_path']) ?>"
                     alt="<?= e(($pinnedCar['make'] ?? '') . ' ' . ($pinnedCar['model'] ?? '')) ?>"
                     style="width:100%;height:210px;object-fit:cover;display:block;cursor:zoom-in"
                     loading="lazy" decoding="async"
                     onclick="window.open(this.src,'_blank')">
            </div>
            <?php if (count($pinnedCarImages) > 1): ?>
            <div class="d-flex gap-1 p-2" style="overflow-x:auto;background:#f0f0f0;line-height:0">
                <?php foreach ($pinnedCarImages as $_thumb): ?>
                <img src="<?= BASE_URL ?>/uploads/cars/<?= e($_thumb['file_path']) ?>"
                     alt="" loading="lazy" decoding="async"
                     onclick="document.getElementById('crmMainImg').src=this.src;
                              document.querySelectorAll('.crm-thumb').forEach(function(t){t.style.borderColor='#ccc'});
                              this.style.borderColor='#2563eb'"
                     class="crm-thumb rounded"
                     style="width:58px;height:44px;object-fit:cover;cursor:pointer;flex-shrink:0;
                            border:2px solid <?= $_thumb['is_primary'] ? '#2563eb' : '#ccc' ?>;
                            transition:border-color .15s">
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php else: ?>
            <div class="d-flex align-items-center justify-content-center bg-light"
                 style="height:120px;border-bottom:1px solid #dee2e6">
                <i class="fa fa-car text-muted" style="font-size:40px;opacity:.35"></i>
            </div>
            <?php endif; ?>

            <!-- Vehicle specs -->
            <div class="p-3" style="font-size:13px">
                <div class="fw-bold mb-1" style="font-size:15px">
                    <?= e(trim(($pinnedCar['year'] ?? '') . ' ' . ($pinnedCar['make'] ?? '') . ' ' . ($pinnedCar['model'] ?? ''))) ?>
                </div>
                <div class="text-muted small mb-2">
                    <?php if (!empty($pinnedCar['registration_number'])): ?>
                    <span class="badge bg-light text-dark border me-1"><?= e($pinnedCar['registration_number']) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($pinnedCar['color'])): ?>
                    <span><?= e($pinnedCar['color']) ?></span>
                    <?php endif; ?>
                </div>

                <div class="row g-1 mb-2" style="font-size:12px">
                    <?php
                    $specFields = [
                        'body_type'    => 'Body',
                        'transmission' => 'Gearbox',
                        'fuel_type'    => 'Fuel',
                        'engine_cc'    => 'Engine CC',
                        'mileage'      => 'Mileage',
                    ];
                    foreach ($specFields as $col => $label):
                        $val = $pinnedCar[$col] ?? null;
                        if (empty($val)) continue;
                        if ($col === 'mileage') $val = number_format((int)$val) . ' km';
                    ?>
                    <div class="col-6">
                        <span class="text-muted"><?= $label ?>:</span>
                        <span class="fw-semibold ms-1"><?= e($val) ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>

                <?php
                $salePrice = (float)($pinnedCar['asking_price'] ?? $pinnedCar['selling_price'] ?? 0);
                ?>
                <?php if ($salePrice > 0): ?>
                <div class="d-flex align-items-center justify-content-between mb-2 py-2 border-top border-bottom">
                    <span class="text-muted small">Asking Price</span>
                    <span class="fw-bold text-success" style="font-size:17px"><?= money($salePrice) ?></span>
                </div>
                <?php endif; ?>

                <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= (int)$pinnedCar['id'] ?>"
                   target="_blank"
                   class="btn btn-sm btn-outline-primary w-100 mt-1">
                    <i class="fa fa-arrow-up-right-from-square me-1"></i>View Full Vehicle Record
                </a>
            </div>

            <?php if (canWrite('crm')): ?>
            <!-- Change vehicle search -->
            <div class="px-3 pb-3 border-top pt-2">
                <div class="small text-muted mb-1 fw-semibold">Change linked vehicle:</div>
                <div style="position:relative">
                    <input type="text" id="carSearchInput" class="form-control form-control-sm"
                           placeholder="Search make, model or registration…" autocomplete="off">
                    <div id="carResults" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:1050;background:#fff;border:1px solid #dee2e6;border-radius:6px;box-shadow:0 6px 20px rgba(0,0,0,.15);max-height:280px;overflow-y:auto;margin-top:2px"></div>
                </div>
            </div>
            <?php endif; ?>

            <?php else: ?>
            <!-- ── No vehicle linked: search-first UI ─────────────────── -->
            <div class="p-3">
                <p class="text-muted small mb-2">
                    <i class="fa fa-search me-1"></i>Search your inventory to link a vehicle to this lead.
                </p>
                <?php if (canWrite('crm')): ?>
                <div style="position:relative">
                    <input type="text" id="carSearchInput" class="form-control form-control-sm"
                           placeholder="Type make, model or registration…" autocomplete="off">
                    <div id="carResults" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:1050;background:#fff;border:1px solid #dee2e6;border-radius:6px;box-shadow:0 6px 20px rgba(0,0,0,.15);max-height:280px;overflow-y:auto;margin-top:2px"></div>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- ── Car preview panel (shown on selection) ──────────────── -->
            <?php if (canWrite('crm')): ?>
            <div id="carPreviewPanel" style="display:none;border-top:2px solid #2563eb">
                <div class="px-3 py-2 bg-primary bg-opacity-10 d-flex justify-content-between align-items-center">
                    <span class="fw-semibold text-primary small"><i class="fa fa-eye me-1"></i>Selected Vehicle — confirm to link</span>
                    <button type="button" onclick="clearCarPreview()" class="btn-close" style="font-size:10px"></button>
                </div>
                <div class="d-flex" style="min-height:90px">
                    <div id="previewImgBox" style="width:120px;flex-shrink:0;background:#eee;display:flex;align-items:center;justify-content:center;overflow:hidden">
                        <i class="fa fa-car text-muted fa-2x" id="previewImgIcon"></i>
                        <img id="previewImg" src="" alt="" style="display:none;width:120px;height:100%;object-fit:cover;min-height:90px">
                    </div>
                    <div class="p-2 flex-grow-1" style="font-size:12.5px">
                        <div class="fw-bold" id="previewTitle"></div>
                        <div class="text-muted" id="previewSub"></div>
                        <div class="text-success fw-bold mt-1" id="previewPrice" style="font-size:14px"></div>
                        <div class="text-muted small mt-1" id="previewSpecs"></div>
                    </div>
                </div>
                <div class="px-3 pb-3 pt-2">
                    <form method="POST" id="pinCarForm">
                        <input type="hidden" name="action" value="pin_car">
                        <input type="hidden" name="car_id" id="pinCarId">
                        <button type="submit" class="btn btn-primary btn-sm w-100">
                            <i class="fa fa-link me-1"></i>Link This Vehicle to Lead
                        </button>
                    </form>
                </div>
            </div>

            <script>
            (function () {
                var inp     = document.getElementById('carSearchInput');
                var res     = document.getElementById('carResults');
                var panel   = document.getElementById('carPreviewPanel');
                var pImg    = document.getElementById('previewImg');
                var pIcon   = document.getElementById('previewImgIcon');
                var pTitle  = document.getElementById('previewTitle');
                var pSub    = document.getElementById('previewSub');
                var pPrice  = document.getElementById('previewPrice');
                var pSpecs  = document.getElementById('previewSpecs');
                var idField = document.getElementById('pinCarId');
                var base    = '<?= BASE_URL ?>';
                var timer;

                if (!inp) return;

                inp.addEventListener('input', function () {
                    clearTimeout(timer);
                    var q = inp.value.trim();
                    if (q.length < 2) { res.style.display = 'none'; return; }
                    timer = setTimeout(function () {
                        fetch(base + '/modules/crm/api/search_cars.php?q=' + encodeURIComponent(q))
                            .then(function (r) { return r.json(); })
                            .then(function (d) {
                                res.innerHTML = '';
                                if (!d.cars || !d.cars.length) {
                                    res.innerHTML = '<div style="padding:10px 12px;font-size:12.5px;color:#6c757d">No vehicles found in inventory</div>';
                                    res.style.display = '';
                                    return;
                                }
                                d.cars.forEach(function (c) {
                                    var row = document.createElement('div');
                                    row.style.cssText = 'display:flex;align-items:center;gap:10px;padding:8px 12px;cursor:pointer;border-bottom:1px solid #f0f0f0;font-size:12.5px;color:#212529';
                                    row.onmouseover = function () { row.style.background = '#f0f6ff'; };
                                    row.onmouseout  = function () { row.style.background = ''; };

                                    // Thumbnail
                                    var thumb = document.createElement('div');
                                    thumb.style.cssText = 'width:54px;height:40px;flex-shrink:0;border-radius:5px;overflow:hidden;background:#e9ecef;display:flex;align-items:center;justify-content:center';
                                    if (c.primary_image) {
                                        var img = document.createElement('img');
                                        img.src = base + '/uploads/cars/' + c.primary_image;
                                        img.style.cssText = 'width:100%;height:100%;object-fit:cover';
                                        img.onerror = function () { thumb.innerHTML = '<i class="fa fa-car" style="color:#adb5bd;font-size:15px"></i>'; };
                                        thumb.appendChild(img);
                                    } else {
                                        thumb.innerHTML = '<i class="fa fa-car" style="color:#adb5bd;font-size:15px"></i>';
                                    }
                                    row.appendChild(thumb);

                                    // Text
                                    var info = document.createElement('div');
                                    info.style.flex = '1';
                                    var title = [c.year, c.make, c.model].filter(Boolean).join(' ');
                                    var sub   = [c.product_id, c.reg].filter(Boolean).join(' · ');
                                    var specs = [c.transmission, c.fuel_type].filter(Boolean).join(' · ');
                                    var priceStr = c.price ? '<span style="color:#198754;font-weight:600">KES ' + Number(c.price).toLocaleString() + '</span>' : '';
                                    // Flag consignment stock — the commercial terms differ
                                    // (the vehicle belongs to a customer, not to us), so the
                                    // salesperson needs to see that before linking it.
                                    var typeTag = '';
                                    if (c.car_type === 'sale_on_behalf') {
                                        typeTag = '<span style="background:rgba(14,165,233,.15);color:#0369a1;font-size:10px;font-weight:600;padding:1px 6px;border-radius:3px;margin-left:6px">SALE ON BEHALF</span>';
                                    } else if (c.car_type === 'trade_in') {
                                        typeTag = '<span style="background:rgba(245,158,11,.18);color:#b45309;font-size:10px;font-weight:600;padding:1px 6px;border-radius:3px;margin-left:6px">TRADE-IN</span>';
                                    }
                                    info.innerHTML =
                                        '<div style="font-weight:600">' + title + typeTag + '</div>' +
                                        '<div style="color:#6c757d;font-size:11.5px">' + sub + (specs ? ' &nbsp;·&nbsp; ' + specs : '') + (priceStr ? ' &nbsp;·&nbsp; ' + priceStr : '') + '</div>';
                                    row.appendChild(info);

                                    row.addEventListener('click', function () {
                                        showPreview(c);
                                        res.style.display = 'none';
                                        inp.value = '';
                                    });
                                    res.appendChild(row);
                                });
                                res.style.display = '';
                            }).catch(function () {});
                    }, 280);
                });

                function showPreview(c) {
                    idField.value = c.id;
                    pTitle.textContent = [c.year, c.make, c.model].filter(Boolean).join(' ');
                    pSub.textContent   = [c.reg, c.color].filter(Boolean).join(' · ');
                    pPrice.textContent = c.price ? 'KES ' + Number(c.price).toLocaleString() : '';
                    pSpecs.textContent = [c.body_type, c.transmission, c.fuel_type, c.mileage ? Number(c.mileage).toLocaleString() + ' km' : ''].filter(Boolean).join(' · ');

                    if (c.primary_image) {
                        pImg.src          = base + '/uploads/cars/' + c.primary_image;
                        pImg.style.display = '';
                        pIcon.style.display = 'none';
                    } else {
                        pImg.style.display  = 'none';
                        pIcon.style.display = '';
                    }
                    panel.style.display = '';
                    panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }

                window.clearCarPreview = function () {
                    panel.style.display = 'none';
                    idField.value = '';
                    pImg.src = '';
                };

                document.addEventListener('click', function (e) {
                    if (res && !res.contains(e.target) && e.target !== inp) {
                        res.style.display = 'none';
                    }
                });
            }());
            </script>
            <?php endif; ?>
        </div>

        <!-- Test Drives -->
        <?php if (!empty($testDrives) || (canWrite('crm') && !in_array($lead['stage'],['lost','delivered']))): ?>
        <div class="card mb-3">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center py-2">
                <span><i class="fa fa-car-side me-2 text-primary"></i>Test Drives</span>
                <?php if (canWrite('crm') && !in_array($lead['stage'],['lost','delivered'])): ?>
                <button class="btn btn-xs btn-primary" style="font-size:11px;padding:2px 8px"
                        data-bs-toggle="modal" data-bs-target="#scheduleTdModal">
                    <i class="fa fa-plus me-1"></i>Schedule
                </button>
                <?php endif; ?>
            </div>
            <?php if ($testDrives): ?>
            <ul class="list-group list-group-flush" style="font-size:12.5px">
                <?php foreach ($testDrives as $td):
                    $tdColors = ['scheduled'=>'primary','completed'=>'success','no_show'=>'danger','cancelled'=>'secondary'];
                    $tdColor  = $tdColors[$td['status']] ?? 'secondary';
                    $chassis  = $td['chassis_number'] ?: $td['car_chassis'] ?? '';
                    $entry    = $td['entry_number']   ?: $td['car_entry']   ?? '';
                ?>
                <li class="list-group-item py-2">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div class="flex-grow-1">
                            <div class="fw-semibold">
                                <?= date('d M Y', strtotime($td['scheduled_date'])) ?>
                                at <?= date('H:i', strtotime($td['scheduled_time'])) ?>
                                <span class="text-muted fw-normal">(<?= $td['duration_minutes'] ?> min)</span>
                            </div>
                            <?php if ($td['make']): ?>
                            <div class="text-muted small">
                                <?= e($td['make'].' '.$td['model']) ?>
                                <?= $td['registration_number'] ? ' · '.e($td['registration_number']) : '' ?>
                                <?= $td['car_year'] ? ' · '.e($td['car_year']) : '' ?>
                            </div>
                            <?php endif; ?>
                            <?php if ($chassis || $entry): ?>
                            <div class="text-muted small">
                                <?php if ($chassis): ?><span title="Chassis">Chassis: <code><?= e($chassis) ?></code></span><?php endif; ?>
                                <?php if ($chassis && $entry): ?> &nbsp;·&nbsp; <?php endif; ?>
                                <?php if ($entry): ?><span title="Entry No">Entry: <code><?= e($entry) ?></code></span><?php endif; ?>
                            </div>
                            <?php endif; ?>
                            <?php if ($td['driver_id_no'] || $td['kd_number']): ?>
                            <div class="text-muted small">
                                <?php if ($td['driver_id_no']): ?>ID: <?= e($td['driver_id_no']) ?><?php endif; ?>
                                <?php if ($td['driver_id_no'] && $td['kd_number']): ?> &nbsp;·&nbsp; <?php endif; ?>
                                <?php if ($td['kd_number']): ?>KD: <?= e($td['kd_number']) ?><?php endif; ?>
                            </div>
                            <?php endif; ?>
                            <?php if ($td['outcome']): ?>
                            <div class="text-muted small fst-italic mt-1"><?= e($td['outcome']) ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex flex-column align-items-end gap-1 flex-shrink-0">
                            <span class="badge bg-<?= $tdColor ?>"><?= ucfirst(str_replace('_',' ',$td['status'])) ?></span>
                            <a href="<?= BASE_URL ?>/modules/crm/test_drive_slip.php?id=<?= $td['id'] ?>"
                               target="_blank" class="btn btn-xs btn-outline-secondary" style="font-size:10px;padding:2px 7px">
                                <i class="fa fa-print me-1"></i>Slip
                            </a>
                        </div>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?>
            <div class="card-body text-muted small">No test drives scheduled yet.</div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- Edit details -->
        <?php $canEditCrm = canWrite('crm'); ?>
        <div class="card">
            <div class="card-header fw-semibold"><i class="fa fa-pen me-2"></i>Edit Details</div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="update_details">
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Full Name</label>
                        <input type="text" name="name" class="form-control form-control-sm" value="<?= e($lead['name']) ?>" required>
                    </div>

                    <?php if (!$canEditCrm): ?>
                    <div class="form-text text-muted mb-2"><i class="fa fa-lock me-1"></i>Contact/assignment fields below are read-only for your role.</div>
                    <?php endif; ?>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Phone</label>
                        <input type="text" name="phone" class="form-control form-control-sm" value="<?= e($lead['phone'] ?? '') ?>" <?= $canEditCrm ? '' : 'disabled' ?>>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Email</label>
                        <input type="email" name="email" class="form-control form-control-sm" value="<?= e($lead['email'] ?? '') ?>" <?= $canEditCrm ? '' : 'disabled' ?>>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Interested In</label>
                        <input type="text" name="interested_in" class="form-control form-control-sm" value="<?= e($lead['interested_in'] ?? '') ?>" <?= $canEditCrm ? '' : 'disabled' ?>>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Budget (KES)</label>
                            <input type="number" name="budget" class="form-control form-control-sm" value="<?= e($lead['budget'] ?? '') ?>" step="1000" <?= $canEditCrm ? '' : 'disabled' ?>>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">Follow-up</label>
                            <input type="date" name="follow_up_date" class="form-control form-control-sm" value="<?= e($lead['follow_up_date'] ?? '') ?>" <?= $canEditCrm ? '' : 'disabled' ?>>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Assigned To</label>
                        <select name="assigned_to" class="form-select form-select-sm" <?= $canEditCrm ? '' : 'disabled' ?>>
                            <option value="">— Unassigned —</option>
                            <?php foreach ($salesUsers as $u): ?>
                            <option value="<?= $u['id'] ?>" <?= $lead['assigned_to'] == $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Campaign / Ad</label>
                        <input type="text" name="campaign" class="form-control form-control-sm"
                               value="<?= e($lead['campaign'] ?? '') ?>"
                               placeholder="e.g. Facebook Summer Ad, Google Q4…" <?= $canEditCrm ? '' : 'disabled' ?>>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Notes</label>
                        <textarea name="notes" class="form-control form-control-sm" rows="2" <?= $canEditCrm ? '' : 'disabled' ?>><?= e($lead['notes'] ?? '') ?></textarea>
                    </div>
                    <?php if (in_array($lead['stage'],['lost'])): ?>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Lost Reason</label>
                        <input type="text" name="lost_reason" class="form-control form-control-sm" value="<?= e($lead['lost_reason'] ?? '') ?>" placeholder="e.g. Price too high, bought elsewhere…" <?= $canEditCrm ? '' : 'disabled' ?>>
                    </div>
                    <?php else: ?>
                    <input type="hidden" name="lost_reason" value="<?= e($lead['lost_reason'] ?? '') ?>">
                    <?php endif; ?>

                    <hr class="my-3">
                    <div class="fw-semibold small text-muted mb-2"><i class="fa fa-id-card me-1"></i>Identity / KYC Details</div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">ID Number</label>
                        <input type="text" name="id_number" class="form-control form-control-sm" value="<?= e($lead['id_number'] ?? '') ?>" placeholder="National ID / Passport No.">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">KRA PIN</label>
                        <input type="text" name="kra_pin" class="form-control form-control-sm text-uppercase" value="<?= e($lead['kra_pin'] ?? '') ?>" oninput="this.value=this.value.toUpperCase()" placeholder="A000000000X">
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">P.O. Box</label>
                        <input type="text" name="po_box" class="form-control form-control-sm" value="<?= e($lead['po_box'] ?? '') ?>" placeholder="e.g. 12345-00100, Nairobi">
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-6">
                            <label class="form-label small fw-semibold">ID Card — Front</label>
                            <?php if (!empty($lead['id_card_front'])): ?>
                            <a href="<?= BASE_URL ?>/uploads/leads/<?= e($lead['id_card_front']) ?>" target="_blank" class="d-block mb-1">
                                <img src="<?= thumbUrl('leads', $lead['id_card_front']) ?>" class="img-thumbnail" style="max-height:70px">
                            </a>
                            <?php endif; ?>
                            <input type="file" name="id_card_front" class="form-control form-control-sm" accept="image/*">
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-semibold">ID Card — Back</label>
                            <?php if (!empty($lead['id_card_back'])): ?>
                            <a href="<?= BASE_URL ?>/uploads/leads/<?= e($lead['id_card_back']) ?>" target="_blank" class="d-block mb-1">
                                <img src="<?= thumbUrl('leads', $lead['id_card_back']) ?>" class="img-thumbnail" style="max-height:70px">
                            </a>
                            <?php endif; ?>
                            <input type="file" name="id_card_back" class="form-control form-control-sm" accept="image/*">
                        </div>
                    </div>

                    <button class="btn btn-sm btn-primary w-100 mt-1"><i class="fa fa-save me-1"></i>Save Changes</button>
                </form>
            </div>
        </div>
    </div>

    <!-- Right: log activity + activity timeline -->
    <div class="col-lg-8">

        <!-- Log Activity -->
        <?php if (canWrite('crm')): ?>
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="fa fa-plus me-2 text-success"></i>Log Activity</div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="action" value="log_activity">
                    <div class="row g-2">
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Type</label>
                            <select name="type" class="form-select form-select-sm">
                                <?php foreach ($activityTypes as $k => [$lbl, $ico, $cls]): ?>
                                <option value="<?= $k ?>"><?= $lbl ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Summary <span class="text-danger">*</span></label>
                            <input type="text" name="summary" class="form-control form-control-sm" required
                                   placeholder="e.g. Called client, discussed Land Cruiser pricing…">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Next Follow-up</label>
                            <input type="date" name="follow_up_date" class="form-control form-control-sm">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Outcome / Notes</label>
                            <textarea name="outcome" class="form-control form-control-sm" rows="2"
                                      placeholder="What was the outcome? Any next steps?"></textarea>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-sm btn-success"><i class="fa fa-check me-1"></i>Log Activity</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- Pending reservation approval banner -->
        <?php if (($lead['reservation_status'] ?? '') === 'pending_approval'): ?>
        <div id="reservationApprovalBanner" class="card mb-4" style="border-color:#f59e0b;border-width:2px">
            <div class="card-body d-flex align-items-center gap-3 flex-wrap" style="background:#fffbeb">
                <i class="fa fa-hourglass-half" style="font-size:22px;color:#d97706"></i>
                <div class="flex-grow-1">
                    <div class="fw-bold" style="color:#92400e">Reservation awaiting approval</div>
                    <div class="small" style="color:#b45309">
                        Deposit: <?= money((float)($lead['deposit_amount'] ?? 0)) ?>
                        <?= $lead['deposit_date'] ? ' received ' . fmtDate($lead['deposit_date'], 'd M Y') : '' ?>
                        <?= $lead['agreed_sale_price'] ? ' · Agreed price: ' . money((float)$lead['agreed_sale_price']) : '' ?>
                        — the vehicle stays available until approved.
                    </div>
                </div>
                <?php if (reservationCanApprove($me)): ?>
                <form method="POST">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="approve_reservation">
                    <button type="submit" class="btn btn-success btn-sm">
                        <i class="fa fa-check me-1"></i>Approve Reservation
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Reservation Documents (shown only when stage = reserved) -->
        <?php
        // Computed before the reserved-only gate because the Credit Summary
        // below also needs $balance, and that section now renders after delivery
        // too. Leaving these inside the gate left $balance undefined on a
        // delivered lead, so the credit card reported a zero balance.
        $depAmt        = (float)($lead['deposit_amount']    ?? 0);
        $depDate       = $lead['deposit_date']               ?? date('Y-m-d');
        $agreedPrice   = (float)($lead['agreed_sale_price']  ?? 0);
        $carIsOffer    = $pinnedCar && !empty($pinnedCar['offer_price']) && (float)$pinnedCar['offer_price'] > 0;
        $carListPrice  = $pinnedCar
            ? ($carIsOffer ? (float)$pinnedCar['offer_price'] : (float)($pinnedCar['asking_price'] ?? 0))
            : 0;
        $effectivePrice = $agreedPrice > 0 ? $agreedPrice : $carListPrice;
        $resDiscount    = ($carListPrice > 0 && $agreedPrice > 0 && $agreedPrice < $carListPrice)
            ? ($carListPrice - $agreedPrice) : 0;
        $resDiscPct     = ($carListPrice > 0 && $resDiscount > 0)
            ? round(($resDiscount / $carListPrice) * 100, 1) : 0;
        $balance        = max(0, $effectivePrice - $totalDeposit);
        ?>
        <?php if ($lead['stage'] === 'reserved'): ?>
        <div class="card mb-4" style="border-color:#16a34a;border-width:2px">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center"
                 style="background:linear-gradient(135deg,#f0fdf4,#dcfce7);border-bottom-color:#bbf7d0">
                <span style="color:#15803d">
                    <i class="fa fa-bookmark me-2"></i>Reservation Summary
                </span>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="proforma.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-primary">
                        <i class="fa fa-file-invoice me-1"></i>Proforma
                    </a>
                    <a href="sales_agreement.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-success">
                        <i class="fa fa-file-signature me-1"></i>Agreement
                    </a>
                    <a href="deposit_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-warning">
                        <i class="fa fa-receipt me-1"></i>Deposit Receipt
                    </a>
                    <a href="sales_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-info">
                        <i class="fa fa-file-invoice-dollar me-1"></i>Sales Receipt
                    </a>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <!-- Agreed Sale Price -->
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#eff6ff;border:1px solid #bfdbfe">
                            <div class="text-muted small mb-1">
                                <?= $agreedPrice > 0 ? 'Agreed Sale Price' : 'List Price' ?>
                                <?php if ($carIsOffer): ?>
                                <span class="badge bg-danger ms-1" style="font-size:9px">OFFER</span>
                                <?php endif; ?>
                            </div>
                            <div class="fw-bold" style="font-size:20px;color:#1d4ed8">
                                <?= $effectivePrice > 0 ? money($effectivePrice) : '—' ?>
                            </div>
                            <?php if ($carListPrice > 0 && $agreedPrice > 0 && $agreedPrice != $carListPrice): ?>
                            <div class="text-muted" style="font-size:11px"><s><?= money($carListPrice) ?></s></div>
                            <?php else: ?>
                            <div class="text-muted" style="font-size:11px">
                                <?= $pinnedCar ? e(trim(($pinnedCar['year']??'').' '.($pinnedCar['make']??'').' '.($pinnedCar['model']??''))) : '—' ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <!-- Discount -->
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:<?= $resDiscount > 0 ? '#f0fdf4' : '#f8fafc' ?>;border:1px solid <?= $resDiscount > 0 ? '#bbf7d0' : '#e2e8f0' ?>">
                            <div class="text-muted small mb-1">Discount Given</div>
                            <?php if ($resDiscount > 0): ?>
                            <div class="fw-bold text-success" style="font-size:20px"><?= money($resDiscount) ?></div>
                            <div class="text-muted" style="font-size:11px"><?= $resDiscPct ?>% off list price</div>
                            <?php else: ?>
                            <div class="fw-bold text-muted" style="font-size:20px">—</div>
                            <div class="text-muted" style="font-size:11px">No discount</div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <!-- Deposit -->
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#f0fdf4;border:1px solid #bbf7d0">
                            <div class="text-muted small mb-1">Total Deposits</div>
                            <div class="fw-bold text-success" style="font-size:20px"><?= money($totalDeposit) ?></div>
                            <div class="text-muted" style="font-size:11px">
                                <?= count($extraDeposits) ? (1 + count($extraDeposits)) . ' payments' : fmtDate($depDate,'d M Y') ?>
                            </div>
                        </div>
                    </div>
                    <!-- Balance -->
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#fff7ed;border:1px solid #fed7aa">
                            <div class="text-muted small mb-1">Balance Due</div>
                            <div class="fw-bold" style="font-size:20px;color:#c2410c">
                                <?= $effectivePrice > 0 ? money($balance) : '—' ?>
                            </div>
                            <div class="text-muted" style="font-size:11px">Remaining to complete sale</div>
                        </div>
                    </div>
                </div>

                <!-- Deposit history (initial + additional, each with its date) -->
                <div class="border-top pt-2 mb-2" id="deposits">
                    <div class="text-muted small fw-semibold mb-1"><i class="fa fa-coins me-1"></i>Deposit History</div>
                    <div class="d-flex flex-column gap-1" style="font-size:13px">
                        <div class="d-flex justify-content-between align-items-center">
                            <span>Initial deposit<span class="text-muted"> — <?= fmtDate($depDate,'d M Y') ?></span></span>
                            <span class="d-flex align-items-center gap-2">
                                <strong class="text-success"><?= money($depAmt) ?></strong>
                                <?php /* The first deposit is a column on the lead rather than a row
                                         in the top-up table, so it is corrected where it was
                                         entered: on the reservation itself. */ ?>
                                <?php if ($isSuperAdmin): ?>
                                <button type="button" class="btn btn-link btn-sm p-0 text-muted" style="font-size:11px"
                                        data-bs-toggle="modal" data-bs-target="#reserveModal"
                                        title="The initial deposit is part of the reservation">
                                    <i class="fa fa-pen"></i>
                                </button>
                                <?php endif; ?>
                            </span>
                        </div>
                        <?php foreach ($extraDeposits as $xd): ?>
                        <div class="d-flex justify-content-between align-items-center">
                            <span>Additional deposit<span class="text-muted"> — <?= fmtDate($xd['deposit_date'],'d M Y') ?><?= $xd['notes'] ? ' · ' . e($xd['notes']) : '' ?><?= $xd['user_name'] ? ' · by ' . e($xd['user_name']) : '' ?></span></span>
                            <span class="d-flex align-items-center gap-2">
                                <strong class="text-success"><?= money((float)$xd['amount']) ?></strong>
                                <?php if (leadDepositCanManage()): ?>
                                <button type="button" class="btn btn-link btn-sm p-0 text-primary" style="font-size:11px"
                                        data-bs-toggle="modal" data-bs-target="#editDepositModal"
                                        data-dep-id="<?= (int)$xd['id'] ?>"
                                        data-dep-amount="<?= e((string)$xd['amount']) ?>"
                                        data-dep-date="<?= e((string)$xd['deposit_date']) ?>"
                                        data-dep-notes="<?= e((string)($xd['notes'] ?? '')) ?>"
                                        data-dep-account="<?= e((string)($xd['account_id'] ?? '')) ?>"
                                        title="Correct this deposit">
                                    <i class="fa fa-pen"></i>
                                </button>
                                <button type="button" class="btn btn-link btn-sm p-0 text-danger" style="font-size:11px"
                                        data-bs-toggle="modal" data-bs-target="#voidDepositModal"
                                        data-dep-id="<?= (int)$xd['id'] ?>"
                                        data-dep-amount="<?= e((string)$xd['amount']) ?>"
                                        data-dep-date="<?= e((string)$xd['deposit_date']) ?>"
                                        title="Reverse this deposit">
                                    <i class="fa fa-rotate-left"></i>
                                </button>
                                <?php endif; ?>
                            </span>
                        </div>
                        <?php endforeach; ?>

                        <?php /* Reversed top-ups, kept visible. Every total in the system
                                 steps over a voided row, so these are a record of what was
                                 corrected and not a figure that still counts. */ ?>
                        <?php foreach ($voidedDeposits as $vd): ?>
                        <div class="d-flex justify-content-between align-items-start text-muted"
                             style="font-size:12px">
                            <span>
                                <s>Additional deposit — <?= fmtDate($vd['deposit_date'],'d M Y') ?></s>
                                <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1"
                                      style="font-size:9.5px">Reversed</span>
                                <div style="font-size:11px">
                                    <?= e((string)($vd['voided_reason'] ?: 'No reason recorded')) ?><?php
                                        if ($vd['voided_by_name']): ?> — by <?= e((string)$vd['voided_by_name']) ?><?php endif; ?><?php
                                        if ($vd['voided_at']): ?> on <?= fmtDate($vd['voided_at'],'d M Y') ?><?php endif; ?>
                                </div>
                            </span>
                            <s><?= money((float)$vd['amount']) ?></s>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <?php if ($lead['deposit_notes']): ?>
                <div class="text-muted small fst-italic border-top pt-2">
                    <i class="fa fa-note-sticky me-1"></i><?= e($lead['deposit_notes']) ?>
                </div>
                <?php endif; ?>
                <div class="border-top pt-3 mt-2 d-flex gap-2 flex-wrap align-items-center">
                    <a href="proforma.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-outline-primary btn-sm">
                        <i class="fa fa-file-invoice me-1"></i>Proforma Invoice
                    </a>
                    <a href="sales_agreement.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-outline-success btn-sm">
                        <i class="fa fa-file-signature me-1"></i>Sales Agreement
                    </a>
                    <a href="deposit_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-warning btn-sm">
                        <i class="fa fa-receipt me-1"></i>Deposit Receipt
                    </a>
                    <a href="sales_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-info btn-sm text-white">
                        <i class="fa fa-file-invoice-dollar me-1"></i>Sales Receipt
                    </a>
                    <?php if (canWrite('crm')): ?>
                    <button type="button" class="btn btn-outline-success btn-sm ms-auto"
                            data-bs-toggle="modal" data-bs-target="#addDepositModal">
                        <i class="fa fa-plus me-1"></i>Add Deposit
                    </button>
                    <?php endif; ?>
                    <?php if ($isSuperAdmin): ?>
                    <button type="button" class="btn btn-outline-secondary btn-sm<?= canWrite('crm') ? '' : ' ms-auto' ?>"
                            data-bs-toggle="modal" data-bs-target="#reserveModal">
                        <i class="fa fa-pen me-1"></i>Update Reservation
                    </button>
                    <?php endif; ?>
                    <?php /* Was gated on $me['role'] === 'admin', a strict comparison
                             that excluded super_admin from the action it most
                             obviously needed. reservationCanCancel() covers both. */ ?>
                    <?php if (reservationCanCancel()): ?>
                    <form method="POST" class="ms-2 d-flex align-items-start gap-2" id="revokeResForm">
                        <input type="hidden" name="action" value="revoke_reservation">
                        <div style="min-width:240px">
                            <select name="reason_code" class="form-select form-select-sm mb-1">
                                <?php foreach (reservationCancelReasons() as $__k => $__l): ?>
                                <option value="<?= e($__k) ?>"><?= e($__l) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php /* Required, and required server-side too: the officer who
                                     took this reservation is told exactly what is typed here. */ ?>
                            <textarea name="reason" class="form-control form-control-sm" rows="2"
                                      required minlength="5"
                                      placeholder="Why is this being cancelled? The officer will be sent this."></textarea>
                        </div>
                        <button type="submit" class="btn btn-danger btn-sm"
                                onclick="return confirm('Cancel this reservation?\n\nThe vehicle returns to Available, the lead returns to Active, and the officer who took it is notified with your reason.')">
                            <i class="fa fa-ban me-1"></i>Revoke
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php endif; /* ── end of the reserved-only reservation documents ── */ ?>

        <?php
        // ── Why a reservation on this lead was cancelled ─────────────────────
        // The officer who took it is notified at the time, but a notification is
        // read once and gone. The reason belongs on the lead itself, where anyone
        // picking it up later can see what happened to the deposit and why the
        // vehicle went back on the market.
        $__cancel = reservationLastCancellation($db, $id);
        if ($__cancel && ($lead['stage'] ?? '') !== 'reserved'):
            $__rl = reservationCancelReasons()[$__cancel['reason_code']] ?? 'Other';
        ?>
        <div class="card mb-4" style="border-color:#fecaca;border-width:2px">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center flex-wrap gap-2"
                 style="background:linear-gradient(135deg,#fef2f2,#fee2e2);border-bottom-color:#fecaca">
                <span style="color:#b91c1c">
                    <i class="fa fa-ban me-2"></i>Reservation cancelled
                </span>
                <span class="text-muted" style="font-size:12px">
                    <?= fmtDate($__cancel['cancelled_at'], 'd M Y, H:i') ?>
                    <?= $__cancel['cancelled_by_name'] ? ' · by ' . e($__cancel['cancelled_by_name']) : '' ?>
                </span>
            </div>
            <div class="card-body">
                <div class="mb-2">
                    <span class="badge" style="background:#b91c1c;font-size:11px"><?= e($__rl) ?></span>
                    <?php if ($__cancel['vehicle_label']): ?>
                    <span class="text-muted ms-2" style="font-size:12.5px">
                        <i class="fa fa-car me-1"></i><?= e($__cancel['vehicle_label']) ?>
                    </span>
                    <?php endif; ?>
                    <?php if ($__cancel['deposit_amount'] !== null): ?>
                    <span class="text-muted ms-2" style="font-size:12.5px">
                        <i class="fa fa-coins me-1"></i>Deposit held was
                        <?= money((float)$__cancel['deposit_amount']) ?>
                    </span>
                    <?php endif; ?>
                </div>
                <div style="font-size:14px;white-space:pre-wrap;padding:12px 14px;border-radius:8px;
                            background:var(--surface-alt,#f8fafc);border-left:3px solid #b91c1c">
                    <?= e($__cancel['reason']) ?>
                </div>
                <?php if ($__cancel['deposit_amount'] !== null): ?>
                <div class="text-muted mt-2" style="font-size:11.5px">
                    <i class="fa fa-circle-info me-1"></i>A deposit was held on this reservation —
                    check with accounts whether a refund is due.
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php require_once __DIR__ . '/_documents.php'; $__docW = canWrite('crm'); ?>

        <?php // The signed paperwork for the reservation — the sales agreement
              // above all. Shown from the moment there is a deal to sign for,
              // and it stays visible afterwards, because afterwards is exactly
              // when somebody goes looking for it. ?>
        <?php if (!in_array($lead['stage'], ['new', 'lost'], true)): ?>
        <div class="card mb-3">
            <div class="card-body">
                <?php leadDocsPanel($db, $id, 'reservation', $__docW); ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- ══ ANCILLARY CHARGES ═══════════════════════════════════════════════
             The plates, the registration, the transfer, the insurance — billed
             on top of the car and not part of it. They are deliberately not
             folded into the agreed sale price or the deposit: the sale price is
             what the vehicle was sold for and the deposit is what has been paid
             towards it, and putting these in either would misstate both.

             Outside any stage gate. These are charged from the moment a deal is
             being done and are still being collected after delivery, so a card
             that disappeared at either end would be missing exactly when
             somebody went looking for it.
             ═══════════════════════════════════════════════════════════════ -->
        <?php
        $acSum   = chargesSummary($db, $id);
        $acCar   = (int)$acSum['car_id'];
        $acItems = carChargesFor($db, $acCar);
        $acPays  = chargePayments($db, $id, true);
        $acBanks = leadBankAccounts();
        $acMeth  = chargeMethods();
        $acW     = chargesCanWrite();
        $acVoid  = chargesCanVoid($me);
        ?>
        <div class="card mb-3" id="charges" style="border-color:#0ea5e9;border-width:2px">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center flex-wrap gap-2"
                 style="background:linear-gradient(135deg,#f0f9ff,#e0f2fe);border-bottom-color:#bae6fd">
                <span style="color:#075985">
                    <i class="fa fa-receipt me-2"></i>Ancillary Charges
                    <?php if ($acSum['count']): ?>
                    <span class="badge bg-info text-dark ms-1"><?= (int)$acSum['count'] ?></span>
                    <?php endif; ?>
                </span>
                <div class="d-flex gap-2 flex-wrap">
                    <?php if ($acW && $acCar): ?>
                    <button type="button" class="btn btn-sm" style="background:#0ea5e9;color:#fff"
                            data-bs-toggle="modal" data-bs-target="#chargesModal">
                        <i class="fa fa-list-check me-1"></i><?= $acSum['count'] ? 'Edit Charges' : 'Add Charges' ?>
                    </button>
                    <?php endif; ?>
                    <?php if ($acCar): ?>
                    <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= $acCar ?>#charges"
                       class="btn btn-sm btn-outline-secondary" title="These charges live on the vehicle">
                        <i class="fa fa-car me-1"></i>On the vehicle
                    </a>
                    <?php endif; ?>
                    <?php if ($acW && $acSum['balance'] > 0.009): ?>
                    <button type="button" class="btn btn-sm btn-success"
                            data-bs-toggle="modal" data-bs-target="#chargePayModal">
                        <i class="fa fa-coins me-1"></i>Record Payment
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <?php if (!$acCar): ?>
                <!-- The charges belong to the car, so without one there is nothing
                     to hang them on. Said plainly rather than shown as a confident
                     nought. -->
                <p class="text-muted mb-0" style="font-size:13px">
                    <i class="fa fa-circle-info me-1"></i>
                    Ancillary charges belong to the vehicle, so link a car to this lead and
                    they will appear here &mdash; already itemised if they were entered when
                    the car was booked into inventory.
                </p>
                <?php elseif (!$acSum['count']): ?>
                <p class="text-muted mb-0" style="font-size:13px">
                    Nothing charged on this vehicle yet. Number plates, registration, transfer
                    of ownership, insurance and the like go here &mdash; each with its own
                    amount, totalled for the customer and receipted as it is paid. They are
                    recorded against the car, so they carry over to whoever buys it.
                </p>
                <?php else: ?>

                <!-- What is charged -->
                <div class="table-responsive mb-3">
                    <table class="table table-sm mb-0" style="font-size:13px">
                        <thead class="table-light">
                            <tr><th>Item</th><th class="text-end" style="width:140px">Amount</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($acItems as $ci): ?>
                            <tr>
                                <td>
                                    <?= e((string)$ci['item']) ?>
                                    <?php if (!empty($ci['notes'])): ?>
                                    <div class="text-muted" style="font-size:11.5px"><?= e((string)$ci['notes']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="font-variant-numeric:tabular-nums">
                                    <?= money((float)$ci['amount']) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="fw-bold" style="border-top:2px solid #0f172a">
                                <td>Total charged</td>
                                <td class="text-end" style="font-variant-numeric:tabular-nums">
                                    <?= money((float)$acSum['total']) ?>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <!-- Where it stands -->
                <div class="row g-2 mb-3">
                    <div class="col-4">
                        <div class="p-2 rounded-3" style="background:#f0f9ff">
                            <div style="font-size:10px;font-weight:700;letter-spacing:.05em;
                                        text-transform:uppercase;color:#64748b">Charged</div>
                            <div class="fw-bold" style="font-size:15px;color:#075985">
                                <?= money((float)$acSum['total']) ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="p-2 rounded-3" style="background:#f0fdf4">
                            <div style="font-size:10px;font-weight:700;letter-spacing:.05em;
                                        text-transform:uppercase;color:#64748b">Paid</div>
                            <div class="fw-bold" style="font-size:15px;color:#15803d">
                                <?= money((float)$acSum['paid']) ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="p-2 rounded-3" style="background:<?= $acSum['balance'] > 0.009 ? '#fff7ed' : '#f0fdf4' ?>">
                            <div style="font-size:10px;font-weight:700;letter-spacing:.05em;
                                        text-transform:uppercase;color:#64748b">Balance</div>
                            <div class="fw-bold" style="font-size:15px;color:<?= $acSum['balance'] > 0.009 ? '#c2410c' : '#15803d' ?>">
                                <?= money((float)$acSum['balance']) ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- What has been paid against it -->
                <?php if ($acPays): ?>
                <div class="text-muted small fw-semibold mb-1">
                    <i class="fa fa-coins me-1"></i>Payments
                    <?php if ((int)$acSum['voided']): ?>
                    <span class="text-muted fw-normal">&middot; <?= (int)$acSum['voided'] ?> reversed</span>
                    <?php endif; ?>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0" style="font-size:12.5px">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th><th>Receipt</th><th>Method</th><th>Into</th>
                                <th class="text-end">Amount</th><th></th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach (array_reverse($acPays) as $cp):
                            $cpVoid = !empty($cp['voided_at']); ?>
                            <tr<?= $cpVoid ? ' class="text-muted"' : '' ?>>
                                <td><?= e(fmtDate((string)$cp['paid_on'], 'j M Y')) ?></td>
                                <td>
                                    <a href="charge_receipt.php?id=<?= (int)$cp['id'] ?>" target="_blank"
                                       <?= $cpVoid ? 'class="text-muted"' : '' ?>
                                       style="<?= $cpVoid ? 'text-decoration:line-through' : '' ?>">
                                        <?= e((string)$cp['receipt_number']) ?>
                                    </a>
                                </td>
                                <td>
                                    <?= e($acMeth[$cp['method']] ?? ucfirst((string)($cp['method'] ?: '—'))) ?>
                                    <?php if (!empty($cp['reference'])): ?>
                                    <div class="text-muted" style="font-size:11px"><?= e((string)$cp['reference']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($cpVoid): ?>
                                    <div style="font-size:11px;color:#b91c1c">
                                        Reversed <?= e(fmtDate((string)$cp['voided_at'], 'j M Y')) ?><?php
                                            if (!empty($cp['voided_by_name'])): ?> by <?= e((string)$cp['voided_by_name']) ?><?php endif; ?>
                                        <?php if (!empty($cp['void_reason'])): ?> &mdash; <?= e((string)$cp['void_reason']) ?><?php endif; ?>
                                    </div>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size:11.5px"><?= e(leadBankLabel((string)($cp['bank_key'] ?? '')) ?: '—') ?></td>
                                <td class="text-end" style="font-variant-numeric:tabular-nums;<?= $cpVoid ? 'text-decoration:line-through' : '' ?>">
                                    <?= money((float)$cp['amount']) ?>
                                </td>
                                <td class="text-end">
                                    <?php if (!$cpVoid && $acVoid): ?>
                                    <button type="button" class="btn btn-xs btn-outline-danger ac-void-btn"
                                            title="Reverse this payment"
                                            data-pay="<?= (int)$cp['id'] ?>"
                                            data-rcpt="<?= e((string)$cp['receipt_number']) ?>"
                                            data-amt="<?= e(money((float)$cp['amount'])) ?>">
                                        <i class="fa fa-rotate-left"></i>
                                    </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- ══ CREDIT SUMMARY ══════════════════════════════════════════════════
             Sits directly under the Reservation Summary. Before an agreement
             exists this is a single call to action; once saved it becomes the
             running account.

             Deliberately OUTSIDE the reserved-only block above. A credit sale is
             settled over months, so the running account has to survive delivery —
             while this sat inside that block, handing the vehicle over made the
             schedule, the balance and the Record Payment button all disappear,
             leaving no way to record the remaining installments.
             ═══════════════════════════════════════════════════════════════ -->
        <?php
        creditMigrate($db);
        $creditAgr = creditForLead($db, $id);
        $creditSum = $creditAgr ? creditSummary($db, (int)$creditAgr['id']) : null;
        $creditIns = $creditAgr ? creditInstallments($db, (int)$creditAgr['id']) : [];
        $creditLastPay = null;
        if ($creditAgr) {
            $__p = creditPayments($db, (int)$creditAgr['id']);
            $creditLastPay = $__p ? end($__p) : null;
        }

        // Shown while the deal is still being negotiated, and from then on
        // whenever this is a credit sale — either an agreement exists or Step 3
        // of the delivery protocol flagged it as purchased on credit.
        $showCredit = $lead['stage'] === 'reserved'
                   || $creditAgr
                   || !empty($dp['s3_on_credit']);
        ?>
        <?php if ($showCredit): ?>

        <?php if (!$creditAgr): ?>
        <div class="card mb-4" id="credit" style="border-color:#c084fc;border-width:2px">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center flex-wrap gap-2"
                 style="background:linear-gradient(135deg,#faf5ff,#f3e8ff);border-bottom-color:#e9d5ff">
                <span style="color:#7e22ce"><i class="fa fa-file-contract me-2"></i>Credit Agreement</span>
                <?php if (canWrite('crm')): ?>
                <button type="button" class="btn btn-sm" style="background:#7e22ce;color:#fff"
                        data-bs-toggle="modal" data-bs-target="#creditModal">
                    <i class="fa fa-plus me-1"></i>Set Up Credit Agreement
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <p class="text-muted mb-0" style="font-size:13px">
                    Selling this vehicle on credit? Set up the payment plan and the system will build the
                    installment schedule, work out the completion date, and produce the Credit Payment
                    Agreement, receipts and client statement.
                    <?php if ($balance > 0): ?>
                    <br><span class="text-dark">Balance available to finance:
                        <strong><?= money($balance) ?></strong></span>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <?php else: ?>
        <?php [$cStatL, $cStatC] = creditStatuses()[$creditAgr['status']] ?? ['Active', '#2563eb']; ?>
        <div class="card mb-4" id="credit" style="border-color:#c084fc;border-width:2px">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center flex-wrap gap-2"
                 style="background:linear-gradient(135deg,#faf5ff,#f3e8ff);border-bottom-color:#e9d5ff">
                <span style="color:#7e22ce">
                    <i class="fa fa-file-contract me-2"></i>Credit Summary
                    <span class="badge ms-2" style="background:<?= $cStatC ?>;font-size:10px"><?= $cStatL ?></span>
                    <span class="text-muted fw-normal" style="font-size:12px">
                        · <?= e($creditAgr['reference'] ?: '') ?></span>
                </span>
                <div class="d-flex gap-2 flex-wrap">
                    <?php /* Three versions of the same agreement. The two early-payment
                             ones are the standard document plus their clauses inserted
                             after 3(d); each stays disabled until its wording has been
                             added, so an incomplete contract can never be printed. */ ?>
                    <a href="credit_payment_agreement.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm" style="background:#7e22ce;color:#fff">
                        <i class="fa fa-file-signature me-1"></i>Credit Agreement
                    </a>
                    <?php /* These stay clickable even before their wording exists: the
                             document page then explains what is missing. A dead button
                             that does nothing on click just reads as broken. */ ?>
                    <?php foreach (['concession', 'recalc'] as $__vk):
                        [, $__v]   = creditVariant($__vk);
                        $__miss    = creditVariantMissing($__vk, $creditAgr);
                        $__ready   = creditVariantReady($__vk, $creditAgr);
                        $__why     = $__miss
                                   ? 'Needs the ' . implode(' and the ', $__miss) . ' — set it under Edit terms'
                                   : 'Clause wording for this version has not been added yet'; ?>
                    <a href="credit_payment_agreement.php?lead_id=<?= $id ?>&amp;variant=<?= $__vk ?>"
                       target="_blank" class="btn btn-sm btn-outline-primary"
                       <?= $__ready ? '' : 'title="' . e($__why) . '"' ?>>
                        <i class="fa <?= e($__v['icon']) ?> me-1"></i><?= e($__v['label']) ?>
                        <?php if (!$__ready): ?>
                        <i class="fa fa-triangle-exclamation ms-1 text-warning"
                           aria-label="<?= e($__why) ?>"></i>
                        <?php endif; ?>
                    </a>
                    <?php endforeach; ?>
                    <a href="credit_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-warning<?= $creditLastPay ? '' : ' disabled' ?>"
                       <?= $creditLastPay ? '' : 'tabindex="-1" aria-disabled="true" title="Record a payment first"' ?>>
                        <i class="fa fa-receipt me-1"></i>Deposit Receipt
                    </a>
                    <a href="credit_statement.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-info">
                        <i class="fa fa-file-lines me-1"></i>Client Statement
                    </a>
                    <?php if (canWrite('crm')): ?>
                    <button type="button" class="btn btn-sm btn-success"
                            data-bs-toggle="modal" data-bs-target="#creditPayModal">
                        <i class="fa fa-coins me-1"></i>Record Payment
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#faf5ff;border:1px solid #e9d5ff">
                            <div class="text-muted small mb-1">Credit Amount</div>
                            <div class="fw-bold" style="font-size:20px;color:#7e22ce">
                                <?= money((float)$creditAgr['principal']) ?></div>
                            <div class="text-muted" style="font-size:11px">
                                <?= (int)$creditAgr['installments'] ?> monthly payments</div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#f0fdf4;border:1px solid #bbf7d0">
                            <div class="text-muted small mb-1">Paid to Date</div>
                            <div class="fw-bold text-success" style="font-size:20px">
                                <?= money($creditSum['paid']) ?></div>
                            <div class="text-muted" style="font-size:11px">
                                <?= (int)$creditSum['paid_count'] ?> of <?= (int)$creditSum['count'] ?> installments</div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center"
                             style="background:<?= $creditSum['balance'] > 0 ? '#fff7ed' : '#f0fdf4' ?>;
                                    border:1px solid <?= $creditSum['balance'] > 0 ? '#fed7aa' : '#bbf7d0' ?>">
                            <div class="text-muted small mb-1">Balance</div>
                            <div class="fw-bold" style="font-size:20px;color:<?= $creditSum['balance'] > 0 ? '#c2410c' : '#15803d' ?>">
                                <?= money($creditSum['balance']) ?></div>
                            <div class="text-muted" style="font-size:11px">
                                <?= $creditSum['balance'] > 0 ? 'Still outstanding' : 'Settled in full' ?></div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center"
                             style="background:<?= $creditSum['overdue_count'] ? '#fef2f2' : '#f8fafc' ?>;
                                    border:1px solid <?= $creditSum['overdue_count'] ? '#fecaca' : '#e2e8f0' ?>">
                            <div class="text-muted small mb-1">
                                <?= $creditSum['overdue_count'] ? 'Overdue' : 'Expected Completion' ?></div>
                            <?php if ($creditSum['overdue_count']): ?>
                            <div class="fw-bold" style="font-size:20px;color:#b91c1c">
                                <?= money($creditSum['overdue_amount']) ?></div>
                            <div class="text-muted" style="font-size:11px">
                                <?= (int)$creditSum['overdue_count'] ?> installment<?= $creditSum['overdue_count'] === 1 ? '' : 's' ?> late</div>
                            <?php else: ?>
                            <div class="fw-bold" style="font-size:17px;color:#334155">
                                <?= $creditAgr['completion_date'] ? fmtDate($creditAgr['completion_date'], 'd M Y') : '—' ?></div>
                            <div class="text-muted" style="font-size:11px">
                                Monthly <?= money((float)$creditAgr['monthly_payment']) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if ($creditSum['next_due'] && $creditSum['balance'] > 0): ?>
                <div class="alert alert-<?= $creditSum['overdue_count'] ? 'danger' : 'light' ?> border py-2 mb-3"
                     style="font-size:13px">
                    <i class="fa fa-calendar-day me-1"></i>
                    Next payment <strong><?= money($creditSum['next_amount']) ?></strong>
                    due <strong><?= fmtDate($creditSum['next_due'], 'd M Y') ?></strong>.
                    Late fee: <?= e(creditPenaltyPhrase($creditAgr)) ?> per occurrence
                    &middot; interest <?= e(rtrim(rtrim(number_format((float)$creditAgr['interest_rate'], 2), '0'), '.')) ?>% p.a.
                </div>
                <?php endif; ?>

                <div class="border-top pt-2">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="text-muted small fw-semibold">
                            <i class="fa fa-list-ol me-1"></i>Installment Schedule</span>
                        <?php if (canWrite('crm')): ?>
                        <button type="button" class="btn btn-xs btn-outline-secondary"
                                data-bs-toggle="modal" data-bs-target="#creditModal">
                            <i class="fa fa-pen me-1"></i>Edit terms
                        </button>
                        <?php endif; ?>
                    </div>
                    <div class="table-responsive" style="max-height:260px;overflow-y:auto">
                        <table class="table table-sm mb-0" style="font-size:12.5px">
                            <thead><tr>
                                <th style="width:42px">#</th><th>Due</th>
                                <th class="text-end">Amount</th><th class="text-end">Paid</th><th>Status</th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($creditIns as $ins):
                                [$il, $ic] = creditInstallmentStatuses()[$ins['status']] ?? ['Pending', '#64748b']; ?>
                            <tr>
                                <td><?= (int)$ins['seq'] ?></td>
                                <td><?= fmtDate($ins['due_date'], 'd M Y') ?></td>
                                <td class="text-end"><?= money((float)$ins['amount']) ?></td>
                                <td class="text-end"><?= (float)$ins['amount_paid'] > 0 ? money((float)$ins['amount_paid']) : '—' ?></td>
                                <td><span class="badge" style="background:<?= $ic ?>1f;color:<?= $ic ?>;font-size:10px"><?= $il ?></span></td>
                            </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <?php // The credit agreement and its schedule, once one exists. Tied to
              // the agreement rather than the stage: a credit sale is settled
              // over months and the papers outlive the delivery. ?>
        <?php if (!empty($creditAgr)): ?>
        <?php // The papers the buyer sends in themselves, then the ones signed
              // in branch. Asking comes before filing, so it reads in that order. ?>
        <?php require_once __DIR__ . '/_kyc.php'; ?>
        <div class="card mb-3">
            <div class="card-body">
                <?php kycPanel($db, $id, (int)($creditAgr['id'] ?? 0), $lead, $__docW); ?>
            </div>
        </div>
        <?php if (leadDocsFor($db, $id, 'kyc')): ?>
        <div class="card mb-3">
            <div class="card-body">
                <?php leadDocsPanel($db, $id, 'kyc', $__docW); ?>
            </div>
        </div>
        <?php endif; ?>
        <div class="card mb-3">
            <div class="card-body">
                <?php leadDocsPanel($db, $id, 'credit', $__docW); ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Import Order Summary (shown only when stage = import_order) -->
        <?php if ($lead['stage'] === 'import_order'): ?>
        <?php
        $ioDepAmt   = (float)($lead['deposit_amount']       ?? 0);
        $ioDepDate  = $lead['deposit_date']                  ?? date('Y-m-d');
        $ioAgreed   = (float)($lead['agreed_sale_price']     ?? 0);
        $ioBalance  = max(0, $ioAgreed - $ioDepAmt);
        $ioVehicle  = $lead['import_vehicle_details']        ?? '';
        $ioArrival  = $lead['expected_arrival_date']         ?? '';
        $ioDueDate  = $lead['due_date']                      ?? '';
        ?>
        <div class="card mb-4" style="border-color:#d97706;border-width:2px">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center flex-wrap gap-2"
                 style="background:linear-gradient(135deg,#fffbeb,#fef3c7);border-bottom-color:#fde68a">
                <span style="color:#92400e">
                    <i class="fa fa-ship me-2"></i>Import Order Summary
                </span>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="proforma.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-primary">
                        <i class="fa fa-file-invoice me-1"></i>Proforma
                    </a>
                    <a href="sales_agreement.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-success">
                        <i class="fa fa-file-signature me-1"></i>Agreement
                    </a>
                    <a href="deposit_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-warning">
                        <i class="fa fa-receipt me-1"></i>Deposit Receipt
                    </a>
                    <a href="sales_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-info">
                        <i class="fa fa-file-invoice-dollar me-1"></i>Sales Receipt
                    </a>
                </div>
            </div>
            <div class="card-body">
                <?php if ($ioVehicle): ?>
                <div class="mb-3 p-3 rounded-3" style="background:#fffbeb;border:1px solid #fde68a">
                    <div class="text-muted small fw-semibold mb-1">
                        <i class="fa fa-car me-1"></i>Vehicle on Order
                    </div>
                    <div class="fw-bold" style="font-size:15px;color:#92400e"><?= e($ioVehicle) ?></div>
                </div>
                <?php endif; ?>
                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#eff6ff;border:1px solid #bfdbfe">
                            <div class="text-muted small mb-1">Agreed Sale Price</div>
                            <div class="fw-bold" style="font-size:20px;color:#1d4ed8">
                                <?= $ioAgreed > 0 ? money($ioAgreed) : '—' ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#f0fdf4;border:1px solid #bbf7d0">
                            <div class="text-muted small mb-1">Deposit Paid</div>
                            <div class="fw-bold text-success" style="font-size:20px"><?= money($ioDepAmt) ?></div>
                            <div class="text-muted" style="font-size:11px"><?= fmtDate($ioDepDate,'d M Y') ?></div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#fff7ed;border:1px solid #fed7aa">
                            <div class="text-muted small mb-1">Balance Due</div>
                            <div class="fw-bold" style="font-size:20px;color:#c2410c">
                                <?= $ioAgreed > 0 ? money($ioBalance) : '—' ?>
                            </div>
                            <?php if ($ioDueDate): ?>
                            <div class="text-muted" style="font-size:11px">by <?= fmtDate($ioDueDate,'d M Y') ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="rounded-3 p-3 text-center" style="background:#fffbeb;border:1px solid #fde68a">
                            <div class="text-muted small mb-1">
                                <i class="fa fa-calendar-check me-1"></i>Expected Arrival
                            </div>
                            <div class="fw-bold" style="font-size:16px;color:#92400e">
                                <?= $ioArrival ? fmtDate($ioArrival,'d M Y') : '—' ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php if ($lead['deposit_notes']): ?>
                <div class="text-muted small fst-italic border-top pt-2 mb-3">
                    <i class="fa fa-note-sticky me-1"></i><?= e($lead['deposit_notes']) ?>
                </div>
                <?php endif; ?>
                <div class="border-top pt-3 mt-2 d-flex gap-2 flex-wrap align-items-center">
                    <a href="proforma.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-outline-primary btn-sm">
                        <i class="fa fa-file-invoice me-1"></i>Proforma Invoice
                    </a>
                    <a href="sales_agreement.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-outline-success btn-sm">
                        <i class="fa fa-file-signature me-1"></i>Sales Agreement
                    </a>
                    <a href="deposit_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-warning btn-sm">
                        <i class="fa fa-receipt me-1"></i>Deposit Receipt
                    </a>
                    <a href="sales_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-info btn-sm text-white">
                        <i class="fa fa-file-invoice-dollar me-1"></i>Sales Receipt
                    </a>
                    <button type="button" class="btn btn-outline-secondary btn-sm ms-auto"
                            data-bs-toggle="modal" data-bs-target="#importOrderModal">
                        <i class="fa fa-pen me-1"></i>Update Import Order
                    </button>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php // Paperwork raised against an import order — the order form itself,
              // the proforma, and whatever the buyer signed to commit to a car
              // that is not here yet. ?>
        <?php if ($lead['stage'] === 'import_order' || leadDocsFor($db, $id, 'import_order')): ?>
        <div class="card mb-3">
            <div class="card-body">
                <?php leadDocsPanel($db, $id, 'import_order', $__docW); ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Delivery Summary (shown only when stage = delivered) -->
        <?php if ($lead['stage'] === 'delivered'): ?>
        <?php
        $dlvDate    = $lead['delivered_at']             ?? ($lead['converted_at'] ?? date('Y-m-d'));
        $dlvAgreed  = (float)($lead['agreed_sale_price'] ?? 0);
        $dlvVehicle = $lead['import_vehicle_details']   ?? '';
        ?>
        <div class="card mb-4" style="border-color:#16a34a;border-width:2px">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center flex-wrap gap-2"
                 style="background:linear-gradient(135deg,#f0fdf4,#dcfce7);border-bottom-color:#bbf7d0">
                <span style="color:#15803d">
                    <i class="fa fa-truck me-2"></i>Delivery Summary
                    <span class="badge ms-2" style="background:#16a34a;font-size:10px;letter-spacing:.3px">DELIVERED</span>
                </span>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="delivery_note.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-success">
                        <i class="fa fa-truck me-1"></i>Delivery Note
                    </a>
                    <a href="sales_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-info">
                        <i class="fa fa-file-invoice-dollar me-1"></i>Sales Receipt
                    </a>
                    <a href="proforma.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-primary">
                        <i class="fa fa-file-invoice me-1"></i>Proforma
                    </a>
                    <a href="sales_agreement.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-sm btn-outline-secondary">
                        <i class="fa fa-file-signature me-1"></i>Agreement
                    </a>
                </div>
            </div>
            <div class="card-body">
                <?php if ($dlvVehicle): ?>
                <div class="mb-3 p-3 rounded-3" style="background:#f0fdf4;border:1px solid #bbf7d0">
                    <div class="text-muted small fw-semibold mb-1"><i class="fa fa-car me-1"></i>Vehicle Delivered</div>
                    <div class="fw-bold" style="font-size:15px;color:#15803d"><?= e($dlvVehicle) ?></div>
                </div>
                <?php elseif ($pinnedCar): ?>
                <div class="mb-3 p-3 rounded-3" style="background:#f0fdf4;border:1px solid #bbf7d0">
                    <div class="text-muted small fw-semibold mb-1"><i class="fa fa-car me-1"></i>Vehicle Delivered</div>
                    <div class="fw-bold" style="font-size:15px;color:#15803d">
                        <?= e(trim(($pinnedCar['year']??'').' '.($pinnedCar['make']??'').' '.($pinnedCar['model']??''))) ?>
                        <?php if ($pinnedCar['registration_number']): ?>
                        <span class="text-muted fw-normal" style="font-size:13px"> — <?= e($pinnedCar['registration_number']) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <div class="rounded-3 p-3 text-center" style="background:#eff6ff;border:1px solid #bfdbfe">
                            <div class="text-muted small mb-1">Total Sale Price</div>
                            <div class="fw-bold" style="font-size:20px;color:#1d4ed8">
                                <?= $dlvAgreed > 0 ? money($dlvAgreed) : '—' ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="rounded-3 p-3 text-center" style="background:#f0fdf4;border:1px solid #bbf7d0">
                            <div class="text-muted small mb-1"><i class="fa fa-calendar-check me-1"></i>Delivery Date</div>
                            <div class="fw-bold text-success" style="font-size:18px">
                                <?= $dlvDate ? fmtDate(substr($dlvDate,0,10),'d M Y') : '—' ?>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="rounded-3 p-3 text-center" style="background:#f0fdf4;border:1px solid #bbf7d0">
                            <div class="text-muted small mb-1">Deposit Paid</div>
                            <div class="fw-bold text-success" style="font-size:18px">
                                <?= money((float)($lead['deposit_amount'] ?? 0)) ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="border-top pt-3 mt-2 d-flex gap-2 flex-wrap align-items-center">
                    <a href="delivery_note.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-success btn-sm">
                        <i class="fa fa-truck me-1"></i>Print Delivery Note
                    </a>
                    <a href="sales_receipt.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-info btn-sm text-white">
                        <i class="fa fa-file-invoice-dollar me-1"></i>Sales Receipt
                    </a>
                    <a href="proforma.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-outline-primary btn-sm">
                        <i class="fa fa-file-invoice me-1"></i>Proforma Invoice
                    </a>
                    <a href="sales_agreement.php?lead_id=<?= $id ?>" target="_blank"
                       class="btn btn-outline-secondary btn-sm">
                        <i class="fa fa-file-signature me-1"></i>Sales Agreement
                    </a>
                    <button type="button" class="btn btn-outline-success btn-sm ms-auto"
                            data-bs-toggle="modal" data-bs-target="#deliveryProtocolModal">
                        <i class="fa fa-clipboard-check me-1"></i>Delivery Protocol
                    </button>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Activity Timeline -->
        <div class="card">
            <div class="card-header fw-semibold">
                <i class="fa fa-clock-rotate-left me-2 text-primary"></i>Activity Timeline
                <span class="badge bg-secondary ms-1"><?= count($activities) ?></span>
            </div>
            <?php if (empty($activities)): ?>
            <div class="card-body text-center py-4 text-muted">
                <i class="fa fa-clipboard fa-2x mb-2 d-block opacity-25"></i>No activities logged yet.
            </div>
            <?php else: ?>
            <div class="card-body p-0">
                <div class="timeline ps-3 pe-3 pt-3">
                <?php foreach ($activities as $act):
                    [$aLabel, $aIcon, $aClass] = $activityTypes[$act['type']] ?? ['Note','fa-note-sticky','text-secondary'];
                ?>
                <div class="d-flex gap-3 mb-3">
                    <div class="flex-shrink-0" style="width:32px;height:32px;border-radius:50%;background:#f1f5f9;display:flex;align-items:center;justify-content:center">
                        <i class="fa <?= $aIcon ?> <?= $aClass ?>"></i>
                    </div>
                    <div class="flex-grow-1 border-bottom pb-3">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <span class="badge bg-light text-dark border me-1" style="font-size:10px"><?= $aLabel ?></span>
                                <span class="fw-medium" style="font-size:13.5px"><?= e($act['summary']) ?></span>
                            </div>
                            <span class="text-muted small flex-shrink-0 ms-2"><?= fmtDate($act['created_at'],'d M Y, H:i') ?></span>
                        </div>
                        <?php if ($act['outcome']): ?>
                        <div class="text-muted mt-1" style="font-size:12.5px"><?= nl2br(e($act['outcome'])) ?></div>
                        <?php endif; ?>
                        <?php if ($act['follow_up_date']): ?>
                        <div class="mt-1">
                            <span class="badge bg-warning text-dark" style="font-size:10px">
                                <i class="fa fa-calendar me-1"></i>Follow-up: <?= fmtDate($act['follow_up_date'],'d M Y') ?>
                            </span>
                        </div>
                        <?php endif; ?>
                        <div class="text-muted mt-1" style="font-size:11px">
                            By <?= e($act['by_name'] ?? 'System') ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php
// Pre-compute prices for the modal
$_modalListPrice    = 0;
$_modalAskingPrice  = 0;
$_modalIsOffer      = false;
$_modalAgreedPrice  = (float)($lead['agreed_sale_price'] ?? 0);
if ($lead['pinned_car_id'] && !empty($availCarsForModal)) {
    foreach ($availCarsForModal as $_rc) {
        if ($_rc['id'] == $lead['pinned_car_id']) {
            $_modalIsOffer    = !empty($_rc['offer_price']) && (float)$_rc['offer_price'] > 0;
            $_modalAskingPrice= (float)$_rc['asking_price'];
            $_modalListPrice  = $_modalIsOffer ? (float)$_rc['offer_price'] : $_modalAskingPrice;
            break;
        }
    }
}
$_modalEffectiveSale = $_modalAgreedPrice > 0 ? $_modalAgreedPrice : $_modalListPrice;
$_modalDiscount      = ($_modalListPrice > 0 && $_modalAgreedPrice > 0 && $_modalAgreedPrice < $_modalListPrice)
    ? ($_modalListPrice - $_modalAgreedPrice) : 0;
$_modalBalance       = max(0, $_modalEffectiveSale - (float)($lead['deposit_amount'] ?? 0));
$_modalDiscPct       = ($_modalListPrice > 0 && $_modalDiscount > 0)
    ? number_format(($_modalDiscount / $_modalListPrice) * 100, 1) : 0;
?>
<!-- Reserve Vehicle Modal -->
<div class="modal fade" id="reserveModal" tabindex="-1" aria-labelledby="reserveModalLabel">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#1e3a8a,#2563eb);color:#fff">
                <h6 class="modal-title fw-bold" id="reserveModalLabel">
                    <i class="fa fa-bookmark me-2"></i>Reserve Vehicle — <?= e($lead['name']) ?>
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="reserve_lead">
                <div class="modal-body">
                    <div class="row g-3">

                        <!-- Vehicle selection -->
                        <div class="col-12">
                            <label class="form-label fw-semibold">
                                <i class="fa fa-car me-1 text-primary"></i>Select Vehicle to Reserve
                                <span class="text-danger">*</span>
                            </label>
                            <select name="reserve_car_id" id="reserveCarSelect" class="form-select" required>
                                <option value="">— Choose vehicle from inventory —</option>
                                <?php foreach ($availCarsForModal as $rc):
                                    $rcLabel    = trim(($rc['year'] ?? '') . ' ' . ($rc['make'] ?? '') . ' ' . ($rc['model'] ?? ''));
                                    if ($rc['registration_number']) $rcLabel .= ' (' . $rc['registration_number'] . ')';
                                    $rcIsOffer  = !empty($rc['offer_price']) && (float)$rc['offer_price'] > 0;
                                    $rcListP    = $rcIsOffer ? (float)$rc['offer_price'] : (float)$rc['asking_price'];
                                    $rcAskingP  = (float)$rc['asking_price'];
                                    $isPinned   = ($lead['pinned_car_id'] == $rc['id']);
                                ?>
                                <option value="<?= $rc['id'] ?>"
                                        data-list-price="<?= $rcListP ?>"
                                        data-asking-price="<?= $rcAskingP ?>"
                                        data-is-offer="<?= $rcIsOffer ? '1' : '0' ?>"
                                        data-label="<?= e($rcLabel) ?>"
                                        <?= $isPinned ? 'selected' : '' ?>>
                                    <?= e($rcLabel) ?>
                                    <?php if ($rcListP > 0): ?>
                                    — KES <?= number_format($rcListP) ?><?= $rcIsOffer ? ' [OFFER]' : '' ?>
                                    <?php endif; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (empty($availCarsForModal)): ?>
                            <div class="form-text text-warning">
                                <i class="fa fa-triangle-exclamation me-1"></i>
                                No inventory vehicles found. Add vehicles under All Cars first.
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Divider -->
                        <div class="col-12"><hr class="my-1"><small class="text-muted fw-semibold text-uppercase" style="letter-spacing:.06em">Pricing</small></div>

                        <!-- List Price (read-only, from inventory) -->
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">
                                List Price
                                <span id="offerBadge" class="badge bg-danger ms-1" style="font-size:10px;<?= $_modalIsOffer ? '' : 'display:none' ?>">OFFER</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text text-muted small">KES</span>
                                <input type="text" id="reserveListPrice" class="form-control bg-light"
                                       readonly placeholder="Select vehicle"
                                       data-raw="<?= $_modalListPrice ?>"
                                       value="<?= $_modalListPrice > 0 ? number_format($_modalListPrice) : '' ?>">
                            </div>
                            <div class="form-text" id="askingPriceNote" style="<?= ($_modalIsOffer && $_modalAskingPrice > 0) ? '' : 'display:none' ?>">
                                <s class="text-muted">KES <?= number_format($_modalAskingPrice) ?></s>
                                <span class="text-danger ms-1">Offer price active</span>
                            </div>
                        </div>

                        <!-- Agreed Sale Price (editable) -->
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">
                                Agreed Sale Price
                                <span class="text-muted fw-normal small">(client's negotiated price)</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text text-muted small">KES</span>
                                <input type="number" name="agreed_sale_price" id="reserveSalePrice"
                                       class="form-control" min="0" step="any"
                                       value="<?= $_modalAgreedPrice > 0 ? $_modalAgreedPrice : ($_modalListPrice > 0 ? $_modalListPrice : '') ?>"
                                       placeholder="Enter agreed price">
                            </div>
                            <div class="form-text text-muted">Leave blank to use list price.</div>
                        </div>

                        <!-- Discount (computed) -->
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Discount Given</label>
                            <input type="text" id="reserveDiscount" class="form-control bg-light fw-semibold"
                                   readonly placeholder="Auto-calculated"
                                   value="<?= $_modalDiscount > 0 ? 'KES ' . number_format($_modalDiscount) . ' (' . $_modalDiscPct . '%)' : '—' ?>"
                                   style="color:<?= $_modalDiscount > 0 ? '#16a34a' : '' ?>">
                        </div>

                        <!-- Divider -->
                        <div class="col-12"><hr class="my-1"><small class="text-muted fw-semibold text-uppercase" style="letter-spacing:.06em">Payment</small></div>

                        <!-- Deposit amount -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">
                                Deposit Amount <span class="text-danger">*</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text text-muted small">KES</span>
                                <input type="number" name="deposit_amount" id="reserveDepositAmt"
                                       class="form-control" min="0" step="any" required
                                       value="<?= (float)($lead['deposit_amount'] ?? 0) ?: '' ?>"
                                       placeholder="e.g. 200,000">
                            </div>
                        </div>

                        <!-- Balance (computed from Sale Price - Deposit) -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Balance Due</label>
                            <div class="input-group">
                                <span class="input-group-text text-muted small">KES</span>
                                <input type="text" id="reserveBalance" class="form-control bg-light fw-bold"
                                       readonly placeholder="Auto-calculated"
                                       value="<?= $_modalBalance > 0 ? number_format($_modalBalance) : '' ?>"
                                       style="color:#c2410c">
                            </div>
                            <div class="form-text text-muted">Agreed price minus deposit.</div>
                        </div>

                        <!-- Balance Due Date (manual entry) -->
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">
                                Balance Due Date
                                <span class="text-muted fw-normal small">(deadline for full payment)</span>
                            </label>
                            <input type="date" name="due_date" class="form-control"
                                   value="<?= e($lead['due_date'] ?? '') ?>">
                        </div>

                        <!-- Deposit Payment Received Date (manual entry) -->
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">
                                Deposit Payment Received
                                <span class="text-muted fw-normal small">(day deposit was paid)</span>
                            </label>
                            <input type="date" name="deposit_date" class="form-control"
                                   value="<?= e($lead['deposit_date'] ?? date('Y-m-d')) ?>">
                        </div>

                        <!-- Notes -->
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Deposit Notes <span class="text-muted fw-normal small">(optional)</span></label>
                            <input type="text" name="deposit_notes" class="form-control"
                                   placeholder="e.g. Cash deposit received, M-Pesa ref #…"
                                   value="<?= e($lead['deposit_notes'] ?? '') ?>">
                        </div>

                        <!-- Info banner -->
                        <div class="col-12">
                            <div class="d-flex align-items-start gap-2 p-3 rounded-3"
                                 style="background:#eff6ff;border:1px solid #bfdbfe;font-size:13px">
                                <i class="fa fa-circle-info text-primary mt-1 flex-shrink-0"></i>
                                <div>
                                    Saving this will mark the lead as <strong>Reserved</strong> and generate a
                                    <strong>Proforma Invoice</strong> and <strong>Sales Agreement</strong> based on the agreed sale price.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success">
                        <i class="fa fa-bookmark me-1"></i>Confirm Reservation &amp; Generate Documents
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var sel        = document.getElementById('reserveCarSelect');
    var listEl     = document.getElementById('reserveListPrice');
    var saleEl     = document.getElementById('reserveSalePrice');
    var discEl     = document.getElementById('reserveDiscount');
    var depEl      = document.getElementById('reserveDepositAmt');
    var balEl      = document.getElementById('reserveBalance');
    var offerBadge = document.getElementById('offerBadge');
    var askNote    = document.getElementById('askingPriceNote');
    if (!sel) return;

    function fmt(n) {
        return n > 0 ? n.toLocaleString('en-KE', {minimumFractionDigits:0, maximumFractionDigits:0}) : '';
    }

    function recompute() {
        var list = parseFloat(listEl.dataset.raw || 0) || 0;
        var sale = parseFloat(saleEl.value)           || 0;
        var dep  = parseFloat(depEl.value)            || 0;

        // Effective sale = agreed price if entered, else fall back to list price
        var effective = sale > 0 ? sale : list;

        // Discount
        var disc    = (list > 0 && sale > 0 && sale < list) ? (list - sale) : 0;
        var discPct = (list > 0 && disc > 0) ? ((disc / list) * 100).toFixed(1) : 0;
        if (disc > 0) {
            discEl.value = 'KES ' + fmt(disc) + ' (' + discPct + '%)';
            discEl.style.color = '#16a34a';
        } else {
            discEl.value = '—';
            discEl.style.color = '';
        }

        // Balance = effective sale price - deposit
        var bal = Math.max(0, effective - dep);
        balEl.value = fmt(bal);
        balEl.style.color = bal > 0 ? '#c2410c' : '#16a34a';
    }

    sel.addEventListener('change', function () {
        var opt      = sel.options[sel.selectedIndex];
        var listP    = parseFloat(opt.dataset.listPrice   || 0);
        var askingP  = parseFloat(opt.dataset.askingPrice || 0);
        var isOffer  = opt.dataset.isOffer === '1';

        listEl.dataset.raw = listP;
        listEl.value       = listP > 0 ? fmt(listP) : '';

        // Offer badge
        if (offerBadge) offerBadge.style.display = isOffer ? '' : 'none';
        if (askNote) {
            if (isOffer && askingP > 0 && askingP !== listP) {
                askNote.innerHTML = '<s class="text-muted">KES ' + fmt(askingP) + '</s> <span class="text-danger ms-1">Offer price active</span>';
                askNote.style.display = '';
            } else {
                askNote.style.display = 'none';
            }
        }

        // Auto-fill sale price with list price so balance calculates immediately
        if (!saleEl.value || parseFloat(saleEl.value) === 0) {
            saleEl.value = listP > 0 ? listP : '';
        }

        recompute();
    });

    saleEl.addEventListener('input', recompute);
    depEl.addEventListener('input',  recompute);
    recompute(); // init on page load
}());
</script>

<!-- Import Order Modal -->
<div class="modal fade" id="importOrderModal" tabindex="-1" aria-labelledby="importOrderModalLabel">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#78350f,#d97706);color:#fff">
                <h6 class="modal-title fw-bold" id="importOrderModalLabel">
                    <i class="fa fa-ship me-2"></i>Import Order — <?= e($lead['name']) ?>
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="action" value="import_order_lead">
                <div class="modal-body">
                    <div class="row g-3">

                        <!-- Vehicle Description -->
                        <div class="col-12">
                            <label class="form-label fw-semibold">
                                <i class="fa fa-car me-1 text-warning"></i>Vehicle Details
                                <span class="text-danger">*</span>
                            </label>
                            <textarea name="import_vehicle_details" id="ioVehicleDetails"
                                      class="form-control" rows="2" required
                                      placeholder="e.g. 2024 Toyota Land Cruiser 300 GR Sport, White, Petrol, 3.5L Twin Turbo"><?= e($lead['import_vehicle_details'] ?? '') ?></textarea>
                            <div class="form-text text-muted">Describe the vehicle being ordered — make, model, year, specs, colour.</div>
                        </div>

                        <!-- Divider -->
                        <div class="col-12"><hr class="my-1"><small class="text-muted fw-semibold text-uppercase" style="letter-spacing:.06em">Pricing</small></div>

                        <!-- Agreed Sale Price -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">
                                Agreed Sale Price <span class="text-danger">*</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text text-muted small">KES</span>
                                <input type="number" name="agreed_sale_price" id="ioSalePrice"
                                       class="form-control" min="0" step="any" required
                                       value="<?= (float)($lead['agreed_sale_price'] ?? 0) ?: '' ?>"
                                       placeholder="e.g. 8,500,000">
                            </div>
                        </div>

                        <!-- Deposit Amount -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">
                                Deposit Amount <span class="text-danger">*</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text text-muted small">KES</span>
                                <input type="number" name="deposit_amount" id="ioDepositAmt"
                                       class="form-control" min="0" step="any" required
                                       value="<?= (float)($lead['deposit_amount'] ?? 0) ?: '' ?>"
                                       placeholder="e.g. 500,000">
                            </div>
                        </div>

                        <!-- Balance (computed) -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Balance Due</label>
                            <div class="input-group">
                                <span class="input-group-text text-muted small">KES</span>
                                <input type="text" id="ioBalance" class="form-control bg-light fw-bold"
                                       readonly placeholder="Auto-calculated" style="color:#c2410c">
                            </div>
                            <div class="form-text text-muted">Agreed price minus deposit.</div>
                        </div>

                        <!-- Balance Due Date -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">
                                Balance Due Date
                                <span class="text-muted fw-normal small">(deadline for full payment)</span>
                            </label>
                            <input type="date" name="due_date" class="form-control"
                                   value="<?= e($lead['due_date'] ?? '') ?>">
                        </div>

                        <!-- Divider -->
                        <div class="col-12"><hr class="my-1"><small class="text-muted fw-semibold text-uppercase" style="letter-spacing:.06em">Import Details</small></div>

                        <!-- Expected Arrival Date -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">
                                <i class="fa fa-calendar-check me-1 text-warning"></i>Expected Arrival Date
                                <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="expected_arrival_date" class="form-control" required
                                   value="<?= e($lead['expected_arrival_date'] ?? '') ?>">
                            <div class="form-text text-muted">Estimated date the vehicle arrives in the country.</div>
                        </div>

                        <!-- Deposit Notes -->
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Payment Notes <span class="text-muted fw-normal small">(optional)</span></label>
                            <input type="text" name="deposit_notes" class="form-control"
                                   placeholder="e.g. M-Pesa ref #, bank transfer ref…"
                                   value="<?= e($lead['deposit_notes'] ?? '') ?>">
                        </div>

                        <!-- Info banner -->
                        <div class="col-12">
                            <div class="d-flex align-items-start gap-2 p-3 rounded-3"
                                 style="background:#fffbeb;border:1px solid #fde68a;font-size:13px">
                                <i class="fa fa-circle-info text-warning mt-1 flex-shrink-0"></i>
                                <div>
                                    Saving this will mark the lead as <strong>Import Order</strong> and
                                    make the deposit receipt, proforma, and sales agreement available
                                    with the vehicle and pricing details entered above.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning">
                        <i class="fa fa-ship me-1"></i>Save Import Order
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var saleEl = document.getElementById('ioSalePrice');
    var depEl  = document.getElementById('ioDepositAmt');
    var balEl  = document.getElementById('ioBalance');
    if (!saleEl || !depEl || !balEl) return;

    function fmt(n) {
        return n > 0 ? n.toLocaleString('en-KE', {minimumFractionDigits:0, maximumFractionDigits:0}) : '';
    }

    function recompute() {
        var sale = parseFloat(saleEl.value) || 0;
        var dep  = parseFloat(depEl.value)  || 0;
        var bal  = Math.max(0, sale - dep);
        balEl.value = fmt(bal);
        balEl.style.color = bal > 0 ? '#c2410c' : '#16a34a';
    }

    saleEl.addEventListener('input', recompute);
    depEl.addEventListener('input',  recompute);
    recompute();
}());
</script>

<!-- ═══════════ DELIVERY PROTOCOL MODAL — 6 gated steps ═══════════ -->
<?php
$dpStep1 = !empty($dp['s1_approved_at']) || in_array($lead['stage'], ['reserved','delivered']);
$dpStep2 = !empty($dp['s2_workshop_done_at']);
$dpStep3 = !empty($dp['s3_completed_at']);
$dpStep4 = !empty($dp['s4_completed_at']);
$dpStep5 = !empty($dp['s5_confirmed_at']);
$dpStep6 = !empty($dp['s6_approved_at']);
$dpIsCR    = in_array($me['role'], ['customer_relations','super_admin','admin']);
$dpIsSales = in_array($me['role'], ['sales_person','super_admin','admin']);
$dpNeed20  = $dpPrice > 0 ? $dpPrice * 0.20 : 0;
// Small helpers for step chrome
function dpBadge(bool $done, bool $open): string {
    if ($done) return '<span class="badge bg-success"><i class="fa fa-check me-1"></i>Done</span>';
    if ($open) return '<span class="badge bg-primary">In Progress</span>';
    return '<span class="badge bg-secondary"><i class="fa fa-lock me-1"></i>Locked</span>';
}
?>
<div class="modal fade" id="deliveryProtocolModal" tabindex="-1" aria-labelledby="deliveryProtocolLabel">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header" style="background:linear-gradient(135deg,#14532d,#16a34a);color:#fff">
                <h6 class="modal-title fw-bold" id="deliveryProtocolLabel">
                    <i class="fa fa-clipboard-check me-2"></i>Delivery Protocol — <?= e($lead['name']) ?>
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="list-group list-group-flush">

                    <!-- STEP 1: B3 Reservation -->
                    <div class="list-group-item py-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong>1 · B3 Reservation <span class="text-muted fw-normal small">(client pays 20% of vehicle value)</span></strong>
                            <?= dpBadge($dpStep1, !empty($dp['s1_moved_at'])) ?>
                        </div>
                        <?php if ($dpStep1): ?>
                        <div class="small text-success"><i class="fa fa-check me-1"></i>Vehicle reserved<?= !empty($dp['s1_approved_at']) ? ' — approved ' . fmtDate($dp['s1_approved_at'],'d M Y H:i') : '' ?>.</div>
                        <?php else: ?>
                        <div class="small text-muted mb-2">
                            Value: <?= $dpPrice > 0 ? money($dpPrice) : '<span class="text-danger">not set</span>' ?>
                            · 20% required: <?= $dpNeed20 > 0 ? money($dpNeed20) : '—' ?>
                            · Deposits recorded: <strong class="<?= ($dpNeed20 > 0 && $totalDeposit >= $dpNeed20) ? 'text-success' : 'text-danger' ?>"><?= money($totalDeposit) ?></strong>
                        </div>
                            <?php if (empty($dp['s1_moved_at'])): ?>
                                <?php if (canWrite('crm')): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="move_b3">
                                    <button class="btn btn-sm btn-primary" <?= ($dpNeed20 <= 0 || $totalDeposit < $dpNeed20) ? 'disabled title="20% deposit not yet recorded"' : '' ?>>
                                        <i class="fa fa-arrow-right me-1"></i>Move to B3 Reservation
                                    </button>
                                </form>
                                <span class="small text-muted ms-2">Notifies Super Admin, Supervisor &amp; Sales Office.</span>
                                <?php endif; ?>
                            <?php else: ?>
                            <div class="small text-warning mb-2"><i class="fa fa-hourglass-half me-1"></i>Moved <?= fmtDate($dp['s1_moved_at'],'d M Y H:i') ?> — awaiting Super Admin approval.</div>
                                <?php if ($isSuperAdmin): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="approve_b3">
                                    <button class="btn btn-sm btn-success"><i class="fa fa-check me-1"></i>Approve — Move Car to Reserved</button>
                                </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <!-- STEP 2: Service -->
                    <div class="list-group-item py-3 <?= $dpStep1 ? '' : 'opacity-50' ?>">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong>2 · Service <span class="text-muted fw-normal small">(workshop preparation)</span></strong>
                            <?= dpBadge($dpStep2, !empty($dp['s2_service_at'])) ?>
                        </div>
                        <?php if ($dpStep1 && !$dpStep2): ?>
                            <?php if (empty($dp['s2_service_at'])): ?>
                                <?php if ($dpIsCR): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="proceed_service">
                                    <button class="btn btn-sm btn-primary"><i class="fa fa-wrench me-1"></i>Proceed to Service</button>
                                </form>
                                <span class="small text-muted ms-2">Notifies the Sales Person.</span>
                                <?php else: ?><span class="small text-muted">Waiting for Customer Relations to proceed to service.</span><?php endif; ?>
                            <?php elseif (empty($dp['s2_confirmed_at'])): ?>
                                <div class="small text-muted mb-2">Service requested <?= fmtDate($dp['s2_service_at'],'d M Y H:i') ?>.</div>
                                <?php if ($dpIsSales): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="confirm_workshop">
                                    <button class="btn btn-sm btn-primary"><i class="fa fa-check me-1"></i>Confirm &amp; Move to Workshop</button>
                                </form>
                                <?php else: ?><span class="small text-muted">Waiting for the Sales Person to confirm the move to workshop.</span><?php endif; ?>
                            <?php else: ?>
                                <div class="small text-muted mb-2">In workshop since <?= fmtDate($dp['s2_confirmed_at'],'d M Y H:i') ?>.</div>
                                <?php if ($dpIsSales || $me['role'] === 'workshop_manager'): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="workshop_done">
                                    <button class="btn btn-sm btn-success"><i class="fa fa-car-on me-1"></i>Vehicle Checked Out of Workshop</button>
                                </form>
                                <?php else: ?><span class="small text-muted">Waiting for workshop checkout.</span><?php endif; ?>
                            <?php endif; ?>
                        <?php elseif ($dpStep2): ?>
                        <div class="small text-success"><i class="fa fa-check me-1"></i>Workshop complete — checked out <?= fmtDate($dp['s2_workshop_done_at'],'d M Y H:i') ?>.</div>
                        <?php endif; ?>
                    </div>

                    <!-- STEP 3: Registration & full payment -->
                    <div class="list-group-item py-3 <?= $dpStep2 ? '' : 'opacity-50' ?>">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong>3 · Vehicle Registration &amp; Full Payment</strong>
                            <?= dpBadge($dpStep3, !empty($dp['s3_requested_at'])) ?>
                        </div>
                        <?php if ($dpStep2 && !$dpStep3): ?>
                            <?php if (empty($dp['s3_requested_at'])): ?>
                                <?php if ($dpIsCR): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="request_reg">
                                    <button class="btn btn-sm btn-primary"><i class="fa fa-id-card me-1"></i>Vehicle Registration &amp; Full Payment Confirmation</button>
                                </form>
                                <span class="small text-muted ms-2">Notifies Super Admin.</span>
                                <?php else: ?><span class="small text-muted">Waiting for Customer Relations to request registration.</span><?php endif; ?>
                            <?php else: ?>
                                <div class="small text-muted mb-2">Requested <?= fmtDate($dp['s3_requested_at'],'d M Y H:i') ?> — Super Admin registers the vehicle.</div>
                                <?php if ($isSuperAdmin): ?>
                                <form method="POST" class="d-flex gap-2 align-items-center flex-wrap" id="dpRegForm">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="complete_reg">
                                    <input type="text" name="reg_number" class="form-control form-control-sm" style="max-width:180px;text-transform:uppercase"
                                           placeholder="Reg No. e.g. KDS 001A" required oninput="this.value=this.value.toUpperCase()">
                                    <div class="form-check m-0">
                                        <input class="form-check-input" type="checkbox" name="payment_confirmed" value="1" id="dpPayConfirm">
                                        <label class="form-check-label small" for="dpPayConfirm">Full payment confirmed</label>
                                    </div>
                                    <!-- A credit sale is settled over time, so "full payment confirmed"
                                         can't be ticked. Flagging it here keeps the credit summary and
                                         the Record Payment action available after delivery. -->
                                    <div class="form-check m-0">
                                        <input class="form-check-input" type="checkbox" name="on_credit" value="1" id="dpOnCredit"
                                               <?= !empty($dp['s3_on_credit']) ? 'checked' : '' ?>>
                                        <label class="form-check-label small" for="dpOnCredit">
                                            <i class="fa fa-file-contract me-1" style="color:#7e22ce"></i>Purchased on credit
                                        </label>
                                    </div>
                                    <button class="btn btn-sm btn-success"><i class="fa fa-check me-1"></i>Save Registration</button>
                                    <div class="w-100 small text-muted mt-1">
                                        Tick <strong>Full payment confirmed</strong> for a cash sale, or
                                        <strong>Purchased on credit</strong> when the balance is being paid in installments.
                                    </div>
                                </form>
                                <script>
                                /* The two boxes describe mutually exclusive settlements, and exactly
                                   one must be chosen — enforced server-side too. */
                                (function () {
                                    var f = document.getElementById('dpRegForm');
                                    if (!f) return;
                                    var pay = document.getElementById('dpPayConfirm');
                                    var cr  = document.getElementById('dpOnCredit');
                                    pay.addEventListener('change', function () { if (this.checked) cr.checked = false; });
                                    cr.addEventListener('change',  function () { if (this.checked) pay.checked = false; });
                                    f.addEventListener('submit', function (e) {
                                        if (!pay.checked && !cr.checked) {
                                            e.preventDefault();
                                            alert('Tick either "Full payment confirmed" or "Purchased on credit".');
                                        }
                                    });
                                }());
                                </script>
                                <?php else: ?><span class="small text-muted">Waiting for Super Admin to register &amp; confirm payment.</span><?php endif; ?>
                            <?php endif; ?>
                        <?php elseif ($dpStep3): ?>
                        <div class="small text-success">
                            <i class="fa fa-check me-1"></i>Registered as <strong><?= e($dp['s3_reg_number']) ?></strong>,
                            <?= !empty($dp['s3_on_credit'])
                                ? 'sold <strong>on credit</strong>'
                                : 'full payment confirmed' ?>
                            <?= fmtDate($dp['s3_completed_at'],'d M Y H:i') ?>.
                            <?php if (!empty($dp['s3_on_credit'])): ?>
                            <a href="#credit" class="ms-1"><i class="fa fa-file-contract me-1"></i>Credit summary</a>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- STEP 4: PDI -->
                    <div class="list-group-item py-3 <?= $dpStep3 ? '' : 'opacity-50' ?>">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong>4 · PDI <span class="text-muted fw-normal small">(Pre-Delivery Inspection)</span></strong>
                            <?= dpBadge($dpStep4, !empty($dp['s4_requested_at'])) ?>
                        </div>
                        <?php if ($dpStep3 && !$dpStep4): ?>
                            <?php if (empty($dp['s4_requested_at'])): ?>
                                <?php if ($dpIsCR): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="request_pdi">
                                    <button class="btn btn-sm btn-primary"><i class="fa fa-magnifying-glass me-1"></i>Proceed to PDI</button>
                                </form>
                                <span class="small text-muted ms-2">Notifies the Sales Person.</span>
                                <?php else: ?><span class="small text-muted">Waiting for Customer Relations to proceed to PDI.</span><?php endif; ?>
                            <?php elseif (empty($dp['s4_confirmed_at'])): ?>
                                <div class="small text-muted mb-2">PDI requested <?= fmtDate($dp['s4_requested_at'],'d M Y H:i') ?>.</div>
                                <?php if ($dpIsSales): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="confirm_pdi">
                                    <button class="btn btn-sm btn-primary"><i class="fa fa-check me-1"></i>Confirm PDI</button>
                                </form>
                                <?php else: ?><span class="small text-muted">Waiting for the Sales Person to confirm PDI.</span><?php endif; ?>
                            <?php else: ?>
                                <div class="small text-muted mb-2">PDI in progress since <?= fmtDate($dp['s4_confirmed_at'],'d M Y H:i') ?>.</div>
                                <?php if ($dpIsSales): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="pdi_done">
                                    <button class="btn btn-sm btn-success"><i class="fa fa-clipboard-check me-1"></i>PDI Completed</button>
                                </form>
                                <?php else: ?><span class="small text-muted">Waiting for the Sales Person to complete PDI.</span><?php endif; ?>
                            <?php endif; ?>
                        <?php elseif ($dpStep4): ?>
                        <div class="small text-success"><i class="fa fa-check me-1"></i>PDI completed <?= fmtDate($dp['s4_completed_at'],'d M Y H:i') ?>.</div>
                        <?php endif; ?>
                    </div>

                    <!-- STEP 5: Delivery Experience -->
                    <div class="list-group-item py-3 <?= $dpStep4 ? '' : 'opacity-50' ?>">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong>5 · Delivery Experience</strong>
                            <?= dpBadge($dpStep5, false) ?>
                        </div>
                        <?php if ($dpStep4 && !$dpStep5): ?>
                            <?php if ($dpIsCR): ?>
                            <form method="POST" class="row g-2">
                                <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="delivery_exp">
                                <div class="col-12">
                                    <label class="form-label small fw-semibold mb-1">Items needed for the delivery experience *</label>
                                    <textarea name="items" class="form-control form-control-sm" rows="3" required
                                              placeholder="e.g. Ribbon &amp; bow, flowers, branded key holder, gift hamper, camera crew…"></textarea>
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label small fw-semibold mb-1">Delivery location *</label>
                                    <input type="text" name="location" class="form-control form-control-sm" required
                                           placeholder="e.g. Showroom — Spring Valley, or client's address">
                                </div>
                                <div class="col-md-4 d-flex align-items-end">
                                    <button class="btn btn-sm btn-success w-100"><i class="fa fa-check me-1"></i>Confirm</button>
                                </div>
                            </form>
                            <?php else: ?><span class="small text-muted">Waiting for Customer Relations to plan the delivery experience.</span><?php endif; ?>
                        <?php elseif ($dpStep5): ?>
                        <div class="small text-success"><i class="fa fa-check me-1"></i>Confirmed <?= fmtDate($dp['s5_confirmed_at'],'d M Y H:i') ?> — location: <strong><?= e($dp['s5_location']) ?></strong></div>
                        <div class="small text-muted mt-1" style="white-space:pre-line"><?= e($dp['s5_items']) ?></div>
                        <?php endif; ?>
                    </div>

                    <!-- STEP 6: Delivery Note -->
                    <div class="list-group-item py-3 <?= $dpStep5 ? '' : 'opacity-50' ?>">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <strong>6 · Generate Delivery Note</strong>
                            <?= dpBadge($dpStep6, !empty($dp['s6_requested_at'])) ?>
                        </div>
                        <?php if ($dpStep5 && !$dpStep6): ?>
                            <?php if (empty($dp['s6_requested_at'])): ?>
                                <?php if ($dpIsCR): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="request_note">
                                    <button class="btn btn-sm btn-primary"><i class="fa fa-file-lines me-1"></i>Generate Delivery Note</button>
                                </form>
                                <span class="small text-muted ms-2">Notifies Super Admin &amp; Supervisor to confirm.</span>
                                <?php else: ?><span class="small text-muted">Waiting for Customer Relations to generate the delivery note.</span><?php endif; ?>
                            <?php else: ?>
                                <div class="small text-muted mb-2">Requested <?= fmtDate($dp['s6_requested_at'],'d M Y H:i') ?> — awaiting confirmation.</div>
                                <?php if ($isSuperAdmin || $me['role'] === 'supervisor'): ?>
                                <form method="POST" class="d-inline">
                                    <input type="hidden" name="action" value="dp_action"><input type="hidden" name="dp" value="approve_note">
                                    <button class="btn btn-sm btn-success"><i class="fa fa-check me-1"></i>Confirm Delivery Note</button>
                                </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php elseif ($dpStep6): ?>
                        <div class="small text-success mb-2"><i class="fa fa-check me-1"></i>Confirmed <?= fmtDate($dp['s6_approved_at'],'d M Y H:i') ?>. The vehicle is marked Delivered.</div>
                        <a href="delivery_note.php?lead_id=<?= $id ?>" target="_blank" class="btn btn-sm btn-success">
                            <i class="fa fa-print me-1"></i>Print Delivery Note
                        </a>
                        <?php endif; ?>
                    </div>

                </div>
            </div>
            <div class="modal-footer py-2">
                <span class="small text-muted me-auto"><i class="fa fa-circle-info me-1"></i>Each step unlocks only when the previous one is completed.</span>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Add Deposit Modal -->
<!-- ══ CREDIT AGREEMENT SET-UP ═══════════════════════════════════════════════ -->
<?php
$__cAgr  = creditForLead($db, $id);
$__cPaid = $__cAgr ? creditSummary($db, (int)$__cAgr['id'])['paid'] : 0.0;
$__cPrincipal = $__cAgr ? (float)$__cAgr['principal'] : (float)($balance ?? 0);

// Must mirror $showCredit above. Gating these modals on stage = 'reserved' meant
// that after delivery the Record Payment button in the credit summary opened
// nothing — the modal it targets no longer existed on the page.
$__showCreditModals = $lead['stage'] === 'reserved'
                   || $__cAgr
                   || !empty($dp['s3_on_credit']);
?>
<?php if (canWrite('crm') && $__showCreditModals): ?>
<div class="modal fade" id="creditModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <input type="hidden" name="action" value="save_credit">
                <div class="modal-header" style="background:linear-gradient(135deg,#faf5ff,#f3e8ff)">
                    <h6 class="modal-title fw-bold" style="color:#7e22ce">
                        <i class="fa fa-file-contract me-2"></i>
                        <?= $__cAgr ? 'Edit Credit Terms' : 'Set Up Credit Agreement' ?>
                    </h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <?php if ($__cAgr && $__cPaid > 0): ?>
                    <div class="alert alert-warning py-2 small">
                        <i class="fa fa-triangle-exclamation me-1"></i>
                        <strong><?= money($__cPaid) ?></strong> has already been paid against this schedule.
                        The terms can be corrected, but the schedule itself will be left as it is so those
                        payments are not lost.
                    </div>
                    <?php endif; ?>

                    <div class="row g-3">
                        <!-- Principal -->
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">
                                Principal Amount <span class="text-danger">*</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text">KSh</span>
                                <input type="number" step="0.01" min="1" name="principal" id="cdPrincipal"
                                       class="form-control" required value="<?= $__cPrincipal > 0 ? $__cPrincipal : '' ?>">
                            </div>
                            <div class="form-text" style="font-size:11px">
                                Auto-populated from balance after deposit<?= ($balance ?? 0) > 0 ? ' (' . money($balance) . ')' : '' ?>.
                            </div>
                        </div>

                        <!-- Annual Interest Rate (%) -->
                        <?php /* Per annum, because that is what the printed agreement and
                                 the client statement have always said, and what a lender
                                 quotes. 24 is the default because it is the 2% a month this
                                 field used to default to, so an agreement written without
                                 touching it comes out exactly as it did before. */ ?>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">
                                Annual Interest <span class="text-danger">*</span>
                            </label>
                            <div class="input-group">
                                <input type="number" step="0.01" min="0" max="100" name="interest_rate" id="cdInterestRate"
                                       class="form-control" value="<?= $__cAgr ? (float)$__cAgr['interest_rate'] : '24' ?>" required>
                                <span class="input-group-text">% p.a.</span>
                            </div>
                            <div class="form-text" style="font-size:11px">
                                Per annum, on the reducing balance. 24% p.a. is 2% a month.
                            </div>
                        </div>

                        <!-- Number of Months (Tenor) -->
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">
                                Duration (Months) <span class="text-danger">*</span>
                            </label>
                            <input type="number" step="1" min="1" max="120" name="months" id="cdMonths"
                                   class="form-control" value="<?= $__cAgr ? (int)$__cAgr['installments'] : '6' ?>" required>
                            <div class="form-text" style="font-size:11px">Number of months</div>
                        </div>

                        <!-- Monthly Payment (Auto-Calculated) -->
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">
                                Monthly Payment (Calculated) <span class="text-danger">*</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text">KSh</span>
                                <input type="number" step="0.01" min="1" name="monthly_payment" id="cdMonthly"
                                       class="form-control" required
                                       value="<?= $__cAgr ? (float)$__cAgr['monthly_payment'] : '' ?>">
                            </div>
                            <div class="form-text" style="font-size:11px" id="cdMonthlyHelp">
                                Auto-calculated: (Principal + Total Interest) ÷ Months
                            </div>
                        </div>

                        <!-- First payment due date -->
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">First payment due <span class="text-danger">*</span></label>
                            <input type="date" name="first_due_date" id="cdFirstDue" class="form-control" required
                                   value="<?= e($__cAgr ? $__cAgr['first_due_date'] : date('Y-m-d', strtotime('+1 month'))) ?>">
                        </div>

                        <!-- Agreement date -->
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">Agreement date</label>
                            <input type="date" name="agreement_date" class="form-control"
                                   value="<?= e($__cAgr ? $__cAgr['agreement_date'] : date('Y-m-d')) ?>">
                        </div>

                        <div class="col-12"><hr class="my-1"></div>

                        <!-- Late penalty & Sale agreement date -->
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Late payment penalty</label>
                            <div class="btn-group w-100 mb-2" role="group">
                                <input type="radio" class="btn-check" name="penalty_type" id="cdPenFixed" value="fixed"
                                       <?= (!$__cAgr || $__cAgr['penalty_type'] === 'fixed') ? 'checked' : '' ?>>
                                <label class="btn btn-outline-secondary btn-sm" for="cdPenFixed">Fixed amount</label>
                                <input type="radio" class="btn-check" name="penalty_type" id="cdPenPct" value="percent"
                                       <?= ($__cAgr && $__cAgr['penalty_type'] === 'percent') ? 'checked' : '' ?>>
                                <label class="btn btn-outline-secondary btn-sm" for="cdPenPct">Percentage</label>
                            </div>
                            <div class="input-group">
                                <span class="input-group-text" id="cdPenUnit">KSh</span>
                                <input type="number" step="0.01" min="0" name="penalty_value" id="cdPenValue"
                                       class="form-control"
                                       value="<?= $__cAgr ? (float)$__cAgr['penalty_value'] : '30000' ?>">
                            </div>
                            <div class="form-text" style="font-size:11px" id="cdPenHelp">
                                Charged per late installment.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Sale agreement dated</label>
                            <input type="date" name="sale_agreement_date" class="form-control"
                                   value="<?= e($__cAgr['sale_agreement_date'] ?? ($lead['deposit_date'] ?? '')) ?>">
                        </div>

                        <!-- Early Payment Concession — only used by that version of the
                             agreement. Both values go into its clause 3(e) wording, so
                             the version stays unavailable until both are filled in. -->
                        <div class="col-12"><hr class="my-1"></div>
                        <div class="col-12">
                            <div class="small fw-semibold mb-1" style="color:#7e22ce">
                                <i class="fa fa-handshake me-1"></i>Early Payment Concession
                                <span class="text-muted fw-normal">— optional</span>
                            </div>
                            <div class="form-text mb-2" style="font-size:11px">
                                If the buyer settles in full by the date below, this amount is refunded.
                                Fill both in to enable the Early Payment Concession agreement.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Settle in full on or before</label>
                            <input type="date" name="concession_date" class="form-control"
                                   value="<?= e($__cAgr['concession_date'] ?? '') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Refund if settled early</label>
                            <div class="input-group">
                                <span class="input-group-text">KSh</span>
                                <input type="number" step="0.01" min="0" name="concession_amount"
                                       class="form-control"
                                       value="<?= $__cAgr && (float)$__cAgr['concession_amount'] > 0
                                                 ? (float)$__cAgr['concession_amount'] : '' ?>">
                            </div>
                        </div>

                        <!-- Real-time calculation preview -->
                        <div class="col-12">
                            <div class="rounded-3 p-3" id="cdPreview"
                                 style="background:#faf5ff !important;border:1px solid #d8b4fe !important;color:#1e293b !important">
                                <div class="row text-center g-2">
                                    <div class="col-md-3 col-6">
                                        <div style="font-size:11px;color:#64748b !important;font-weight:500">First month's interest</div>
                                        <div class="fw-bold" style="font-size:14px;color:#7e22ce !important" id="cdMonthlyIntCharge">—</div>
                                    </div>
                                    <div class="col-md-3 col-6">
                                        <div style="font-size:11px;color:#64748b !important;font-weight:500">Total Interest</div>
                                        <div class="fw-bold" style="font-size:14px;color:#7e22ce !important" id="cdTotalInterest">—</div>
                                    </div>
                                    <div class="col-md-3 col-6">
                                        <div style="font-size:11px;color:#64748b !important;font-weight:500">Total Repayable</div>
                                        <div class="fw-bold" style="font-size:15px;color:#0f172a !important" id="cdTotalRepayable">—</div>
                                    </div>
                                    <div class="col-md-3 col-6">
                                        <div style="font-size:11px;color:#64748b !important;font-weight:500">Expected Completion</div>
                                        <div class="fw-bold" style="font-size:14px;color:#15803d !important" id="cdDone">—</div>
                                    </div>
                                </div>
                                <div class="mt-2 pt-2 border-top" style="font-size:11.5px;color:#475569 !important;border-top-color:#e9d5ff !important" id="cdNote">
                                    Enter Principal, Annual Interest % and Duration to calculate.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn" style="background:#7e22ce;color:#fff">
                        <i class="fa fa-floppy-disk me-1"></i>Save Credit Agreement
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ══ RECORD A MONTHLY PAYMENT ══════════════════════════════════════════════ -->
<div class="modal fade" id="creditPayModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" onsubmit="var b=this.querySelector('[type=submit]');if(b){b.disabled=true;}">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="record_credit_payment">
                <div class="modal-header">
                    <h6 class="modal-title fw-bold"><i class="fa fa-coins me-2 text-success"></i>Record Monthly Payment</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <?php if ($__cAgr):
                        $__cSum = creditSummary($db, (int)$__cAgr['id']); ?>
                    <div class="alert alert-light border py-2 small mb-3">
                        Balance outstanding <strong><?= money($__cSum['balance']) ?></strong>.
                        <?php if ($__cSum['next_due']): ?>
                        Next installment <strong><?= money($__cSum['next_amount']) ?></strong>
                        due <?= fmtDate($__cSum['next_due'], 'd M Y') ?>.
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Amount received <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text">KSh</span>
                                <input type="number" step="0.01" min="0.01" name="amount" class="form-control" required
                                       value="<?= $__cAgr && !empty($__cSum['next_amount']) ? (float)$__cSum['next_amount'] : '' ?>">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Date received</label>
                            <input type="date" name="paid_on" class="form-control" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Paid by</label>
                            <input type="text" name="method" class="form-control" placeholder="M-Pesa / Bank / Cash">
                        </div>
                        <?php require_once __DIR__ . '/../finance/_accounts.php';
                              $__accSel = acctSelect($db); if ($__accSel !== ''): ?>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Into which account</label>
                            <?= $__accSel ?>
                        </div>
                        <?php endif; ?>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Reference</label>
                            <input type="text" name="reference" class="form-control" placeholder="Transaction code">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Notes</label>
                            <input type="text" name="notes" class="form-control">
                        </div>
                    </div>
                    <div class="form-text mt-2" style="font-size:11px">
                        The payment is applied to the oldest unpaid installment first, then carries onto the next.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fa fa-check me-1"></i>Record Payment</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var principal    = document.getElementById('cdPrincipal');
    var interestRate = document.getElementById('cdInterestRate');
    var months       = document.getElementById('cdMonths');
    var monthly      = document.getElementById('cdMonthly');
    var firstDue     = document.getElementById('cdFirstDue');
    if (!principal || !monthly || !firstDue) return;

    var fmt = new Intl.NumberFormat('en-KE', { maximumFractionDigits: 0 });

    function addMonths(d, n) {
        var day = d.getDate();
        var x = new Date(d.getFullYear(), d.getMonth() + n, 1);
        var last = new Date(x.getFullYear(), x.getMonth() + 1, 0).getDate();
        x.setDate(Math.min(day, last));
        return x;
    }
    function fmtDate(d) {
        return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
    }

    var isManualMonthly = false;
    monthly.addEventListener('input', function() { isManualMonthly = true; });

    function recalc() {
        var p = parseFloat(principal.value) || 0;
        var i = parseFloat(interestRate ? interestRate.value : 0) || 0;
        var n = parseInt(months ? months.value : 1) || 1;
        var s = firstDue.value ? new Date(firstDue.value + 'T00:00:00') : null;

        var mChargeEl = document.getElementById('cdMonthlyIntCharge'),
            tIntEl    = document.getElementById('cdTotalInterest'),
            tRepEl    = document.getElementById('cdTotalRepayable'),
            done      = document.getElementById('cdDone'),
            note      = document.getElementById('cdNote');

        if (p <= 0 || n <= 0) {
            if (mChargeEl) mChargeEl.textContent = '—';
            if (tIntEl) tIntEl.textContent = '—';
            if (tRepEl) tRepEl.textContent = '—';
            if (done) done.textContent = '—';
            if (note) note.textContent = 'Enter Principal, Annual Interest % and Duration to calculate.';
            return;
        }

        // Annual nominal, compounded monthly: the same conversion that
        // creditCalculateReducingBalance() makes.
        var r = i / 12 / 100;
        var calcMonthly = 0;
        if (r <= 0) {
            calcMonthly = p / n;
        } else {
            var pow = Math.pow(1 + r, n);
            calcMonthly = p * (r * pow) / (pow - 1);
        }

        // Month 1 interest charge (on starting principal)
        var month1Interest = p * r;
        var totalRepayable = calcMonthly * n;
        var totalInterest  = totalRepayable - p;

        if (!isManualMonthly || !monthly.value) {
            monthly.value = calcMonthly.toFixed(2);
        }
        var mVal = parseFloat(monthly.value) || calcMonthly;

        var endDate = s && !isNaN(s.getTime()) ? addMonths(s, n - 1) : null;

        if (mChargeEl) mChargeEl.textContent = 'KSh ' + fmt.format(Math.round(month1Interest));
        if (tIntEl) tIntEl.textContent = 'KSh ' + fmt.format(Math.round(totalInterest));
        if (tRepEl) tRepEl.textContent = 'KSh ' + fmt.format(Math.round(totalRepayable));
        if (done) done.textContent = endDate ? fmtDate(endDate) : '—';

        if (note) {
            note.style.color = '#334155';
            note.innerHTML = '<strong style="color:#0f172a !important">' + n + '</strong> monthly payment' + (n === 1 ? '' : 's') +
                ' of <strong style="color:#7e22ce !important">KSh ' + fmt.format(Math.round(mVal)) + '</strong>' +
                ' <span style="color:#475569 !important">(Reducing balance @ ' + i + '% p.a. · Total Interest: <strong style="color:#0f172a !important">KSh ' + fmt.format(Math.round(totalInterest)) + '</strong>)</span>' +
                (endDate ? ', starting ' + fmtDate(s) + ' to ' + fmtDate(endDate) + '.' : '.');
        }
    }

    [principal, interestRate, months, firstDue].forEach(function (el) {
        if (!el) return;
        el.addEventListener('input', function() {
            if (el === principal || el === interestRate || el === months) isManualMonthly = false;
            recalc();
        });
        el.addEventListener('change', function() {
            if (el === principal || el === interestRate || el === months) isManualMonthly = false;
            recalc();
        });
    });

    // Penalty unit follows the chosen basis.
    var fixed = document.getElementById('cdPenFixed'),
        pct   = document.getElementById('cdPenPct'),
        unit  = document.getElementById('cdPenUnit'),
        help  = document.getElementById('cdPenHelp'),
        pval  = document.getElementById('cdPenValue');
    function syncPenalty() {
        var isPct = pct && pct.checked;
        unit.textContent = isPct ? '%' : 'KSh';
        help.textContent = isPct
            ? 'A percentage of each late installment.'
            : 'A flat charge per late installment.';
        if (pval) { pval.max = isPct ? 100 : ''; }
    }
    if (fixed) fixed.addEventListener('change', syncPenalty);
    if (pct)   pct.addEventListener('change', syncPenalty);
    syncPenalty();
    recalc();

    var modal = document.getElementById('creditModal');
    if (modal) modal.addEventListener('shown.bs.modal', recalc);
}());
</script>
<?php endif; ?>

<div class="modal fade" id="addDepositModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="fa fa-coins me-2 text-success"></i>Add Deposit — <?= e($lead['name']) ?></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <?php /* Written out rather than left to the stamp in the footer.
                         A form that takes money should not be one script error
                         away from refusing the customer in front of you. */ ?>
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add_deposit">
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Amount (KES) <span class="text-danger">*</span></label>
                            <input type="number" name="amount" class="form-control" min="1" step="any" required placeholder="e.g. 150,000">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Date Received <span class="text-danger">*</span></label>
                            <input type="date" name="deposit_date" class="form-control" required value="<?= date('Y-m-d') ?>">
                        </div>
                        <?php require_once __DIR__ . '/../finance/_accounts.php';
                              $__depAcc = acctSelect($db); if ($__depAcc !== ''): ?>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Received into</label>
                            <?= $__depAcc ?>
                            <div class="form-text">Which company account the deposit went into.</div>
                        </div>
                        <?php endif; ?>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Notes <span class="text-muted fw-normal small">(optional)</span></label>
                            <input type="text" name="notes" class="form-control" placeholder="e.g. M-Pesa ref, bank transfer…">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fa fa-plus me-1"></i>Record Deposit</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php /* Correcting a top-up. One dialog serves every row: the figures are
         carried in on the button that opened it, which is why these are wired
         through show.bs.modal rather than constructed up front -- the bootstrap
         bundle is not loaded yet at this point in the page. */ ?>
<?php if (leadDepositCanManage()): ?>
<div class="modal fade" id="editDepositModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="fa fa-pen me-2 text-primary"></i>Correct Deposit</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="edit_deposit">
                <input type="hidden" name="deposit_id" id="edDepId">
                <div class="modal-body">
                    <div class="alert alert-warning py-2 px-3 mb-3" style="font-size:12.5px">
                        <i class="fa fa-triangle-exclamation me-1"></i>
                        This figure is already on the proforma, the deposit receipt and any
                        signed agreement. Correcting it changes the balance due and every
                        document reprinted from now on.
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Amount (KES) <span class="text-danger">*</span></label>
                            <input type="number" name="amount" id="edDepAmount" class="form-control"
                                   min="1" step="any" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Date Received <span class="text-danger">*</span></label>
                            <input type="date" name="deposit_date" id="edDepDate" class="form-control" required>
                        </div>
                        <?php $__edAcc = acctSelect($db, 'account_id', 0, 'form-select'); if ($__edAcc !== ''): ?>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Received into</label>
                            <?= $__edAcc ?>
                            <div class="form-text">Moving this moves the deposit on the account statements too.</div>
                        </div>
                        <?php endif; ?>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Notes <span class="text-muted fw-normal small">(optional)</span></label>
                            <input type="text" name="notes" id="edDepNotes" class="form-control"
                                   placeholder="e.g. M-Pesa ref, bank transfer…">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fa fa-check me-1"></i>Save Correction</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="voidDepositModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title fw-bold"><i class="fa fa-rotate-left me-2 text-danger"></i>Reverse Deposit</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="void_deposit">
                <input type="hidden" name="deposit_id" id="vdDepId">
                <div class="modal-body">
                    <p class="mb-3" style="font-size:13.5px">
                        Reversing <strong id="vdDepLabel"></strong> takes it out of the deposit
                        total, the balance due and the account it was paid into. The entry stays
                        on the lead, struck through, so the correction can be seen.
                    </p>
                    <label class="form-label fw-semibold">Why is it being reversed? <span class="text-danger">*</span></label>
                    <input type="text" name="reason" class="form-control" required maxlength="200"
                           placeholder="e.g. entered twice, wrong lead, amount keyed wrong">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger"><i class="fa fa-rotate-left me-1"></i>Reverse Deposit</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Each dialog is filled from the row whose button opened it.
(function () {
    var ed = document.getElementById('editDepositModal');
    if (ed) ed.addEventListener('show.bs.modal', function (ev) {
        var b = ev.relatedTarget; if (!b) return;
        document.getElementById('edDepId').value     = b.dataset.depId     || '';
        document.getElementById('edDepAmount').value = b.dataset.depAmount || '';
        document.getElementById('edDepDate').value   = b.dataset.depDate   || '';
        document.getElementById('edDepNotes').value  = b.dataset.depNotes  || '';
        var acc = ed.querySelector('[name="account_id"]');
        if (acc) acc.value = b.dataset.depAccount || '';
    });

    var vd = document.getElementById('voidDepositModal');
    if (vd) vd.addEventListener('show.bs.modal', function (ev) {
        var b = ev.relatedTarget; if (!b) return;
        document.getElementById('vdDepId').value = b.dataset.depId || '';
        var amt = parseFloat(b.dataset.depAmount || '0');
        document.getElementById('vdDepLabel').textContent =
            'KES ' + amt.toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            + ' dated ' + (b.dataset.depDate || '');
    });
})();
</script>
<?php endif; ?>

<!-- Lost Reason Modal -->
<div class="modal fade" id="lostModal" tabindex="-1">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header py-2 border-0">
                <h6 class="modal-title fw-bold"><i class="fa fa-circle-xmark me-2 text-danger"></i>Mark as Lost</h6>
                <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body py-2">
                <label class="form-label small fw-semibold">Reason (optional)</label>
                <input type="text" id="lostReasonField" class="form-control form-control-sm"
                       placeholder="e.g. Price too high, bought elsewhere…"
                       value="<?= e($lead['lost_reason'] ?? '') ?>">
                <div class="form-text">This will be recorded on the lead for analysis.</div>
            </div>
            <div class="modal-footer py-2 border-0">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-danger" id="confirmLost">
                    <i class="fa fa-circle-xmark me-1"></i>Mark Lost
                </button>
            </div>
        </div>
    </div>
</div>
<script>
document.getElementById('confirmLost') && document.getElementById('confirmLost').addEventListener('click', function () {
    document.getElementById('stageInput').value    = 'lost';
    document.getElementById('lostReasonInput').value = document.getElementById('lostReasonField').value;
    document.getElementById('stageForm').submit();
});
</script>

<!-- Schedule Test Drive Modal -->
<div class="modal fade" id="scheduleTdModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header">
        <h6 class="modal-title"><i class="fa fa-car-side me-2 text-primary"></i>Schedule Test Drive — <?= e($lead['name']) ?></h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <input type="hidden" name="action" value="schedule_test_drive">
        <div class="modal-body">
          <div class="row g-3">

            <!-- ── Vehicle ─────────────────────────────────────────── -->
            <div class="col-12">
              <label class="form-label fw-semibold">Vehicle <span class="text-danger">*</span></label>
              <select name="td_car_id" id="tdCarSelect" class="form-select form-select-sm" required>
                <option value="">— Select from inventory —</option>
                <?php
                try {
                    $availCars = $db->query("
                        SELECT id, make, model, year, color, registration_number,
                               chassis_number, COALESCE(entry_number,'') AS entry_number
                        FROM cars WHERE status IN ('completed','arrived') ORDER BY make, model LIMIT 200
                    ")->fetchAll();
                    foreach ($availCars as $ac):
                        $sel = ($lead['pinned_car_id'] == $ac['id']) ? 'selected' : '';
                        $label = e(trim($ac['make'].' '.$ac['model'].' '.($ac['year']??'')) . ($ac['registration_number'] ? ' ('.$ac['registration_number'].')' : ''));
                ?>
                <option value="<?= $ac['id'] ?>" <?= $sel ?>
                        data-chassis="<?= e($ac['chassis_number'] ?? '') ?>"
                        data-entry="<?= e($ac['entry_number'] ?? '') ?>"
                        data-reg="<?= e($ac['registration_number'] ?? '') ?>">
                  <?= $label ?>
                </option>
                <?php endforeach; } catch (\Throwable $_) {} ?>
              </select>
            </div>

            <!-- ── Auto-filled vehicle details ────────────────────── -->
            <div class="col-md-6">
              <label class="form-label fw-semibold">Chassis Number</label>
              <input type="text" name="td_chassis_number" id="tdChassisNum"
                     class="form-control form-control-sm" readonly
                     placeholder="Auto-filled from vehicle">
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold">Entry Number</label>
              <input type="text" name="td_entry_number" id="tdEntryNum"
                     class="form-control form-control-sm" readonly
                     placeholder="Auto-filled from vehicle">
            </div>

            <!-- ── Date / Time / Duration ──────────────────────────── -->
            <div class="col-md-4">
              <label class="form-label fw-semibold">Date <span class="text-danger">*</span></label>
              <input type="date" name="td_date" class="form-control form-control-sm"
                     min="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="col-md-4">
              <label class="form-label fw-semibold">Time <span class="text-danger">*</span></label>
              <input type="time" name="td_time" class="form-control form-control-sm" required value="10:00">
            </div>
            <div class="col-md-4">
              <label class="form-label fw-semibold">Duration</label>
              <select name="td_duration" class="form-select form-select-sm">
                <option value="30">30 minutes</option>
                <option value="60" selected>1 hour</option>
                <option value="90">1.5 hours</option>
                <option value="120">2 hours</option>
              </select>
            </div>

            <!-- ── Driver details ──────────────────────────────────── -->
            <div class="col-12"><hr class="my-0"><small class="text-muted fw-semibold text-uppercase" style="font-size:10px;letter-spacing:.06em">Driver Details</small></div>
            <div class="col-md-6">
              <label class="form-label fw-semibold">Driver National ID No <span class="text-danger">*</span></label>
              <input type="text" name="td_driver_id_no" class="form-control form-control-sm"
                     placeholder="e.g. 12345678" required>
            </div>
            <div class="col-md-6">
              <label class="form-label fw-semibold">KD Number (Driver's Licence) <span class="text-danger">*</span></label>
              <input type="text" name="td_kd_number" class="form-control form-control-sm"
                     placeholder="e.g. KD12345678A" required>
            </div>

            <!-- ── Notes ───────────────────────────────────────────── -->
            <div class="col-12">
              <label class="form-label fw-semibold">Notes</label>
              <textarea name="td_notes" class="form-control form-control-sm" rows="2"
                        placeholder="Any special notes for the test drive…"></textarea>
            </div>

          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary btn-sm">
            <i class="fa fa-calendar-check me-1"></i>Schedule &amp; Save
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
// Auto-fill chassis + entry number when vehicle is selected
(function () {
    var sel     = document.getElementById('tdCarSelect');
    var chassis = document.getElementById('tdChassisNum');
    var entry   = document.getElementById('tdEntryNum');
    if (!sel) return;
    function fill() {
        var opt = sel.options[sel.selectedIndex];
        chassis.value = opt ? (opt.dataset.chassis || '') : '';
        entry.value   = opt ? (opt.dataset.entry   || '') : '';
    }
    sel.addEventListener('change', fill);
    fill(); // fill on load if car pre-selected
}());
</script>

<!-- WhatsApp Templates Modal -->
<?php if ($lead['phone']): ?>
<?php
// Load templates
$waTemplates = [];
try {
    $waTemplates = $db->query("SELECT * FROM crm_wa_templates WHERE is_active=1 ORDER BY sort_order, category, name")->fetchAll();
} catch (\Throwable $_) {}
$waNum = preg_replace('/[^0-9]/', '', $lead['phone']);
if (str_starts_with($lead['phone'], '0')) $waNum = '254' . substr($waNum, 1);
$agentNameWa = $me['name'] ?? '';
$companyWa = getSetting('company_name', 'us');
?>
<div class="modal fade" id="waTemplateModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header bg-success text-white">
        <h6 class="modal-title"><i class="fab fa-whatsapp me-2"></i>WhatsApp — <?= e($lead['name']) ?></h6>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <?php if ($waTemplates): ?>
        <div class="mb-3">
          <label class="form-label fw-semibold small">Select Template:</label>
          <div class="row g-2">
            <?php foreach ($waTemplates as $tpl): ?>
            <div class="col-md-6">
              <button type="button" class="btn btn-outline-secondary btn-sm w-100 text-start wa-tpl-btn"
                      style="white-space:normal;font-size:12px"
                      data-body="<?= e($tpl['body']) ?>">
                <span class="badge bg-secondary me-1" style="font-size:9px"><?= e(str_replace('_',' ',ucfirst($tpl['category']))) ?></span>
                <?= e($tpl['name']) ?>
              </button>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>
        <div class="mb-2">
          <label class="form-label fw-semibold small">Message:</label>
          <textarea id="waMessageBox" class="form-control" rows="5"
                    placeholder="Type your message or select a template above…"><?php
            // Default pre-filled message
            $defMsg = "Hello {$lead['name']}!";
            if ($lead['interested_in']) $defMsg .= " Following up on your interest in the {$lead['interested_in']}.";
            $defMsg .= " — {$agentNameWa}";
            echo e($defMsg);
          ?></textarea>
          <div class="d-flex justify-content-between mt-1">
            <span class="text-muted" style="font-size:11px">Placeholders are auto-filled with lead details</span>
            <span id="waCharCount" class="text-muted" style="font-size:11px">0 chars</span>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
        <a id="waOpenBtn" href="#" target="_blank" class="btn btn-success btn-sm">
          <i class="fab fa-whatsapp me-1"></i>Open in WhatsApp
        </a>
      </div>
    </div>
  </div>
</div>
<script>
(function(){
  var box   = document.getElementById('waMessageBox');
  var btn   = document.getElementById('waOpenBtn');
  var count = document.getElementById('waCharCount');
  var waNum = '<?= $waNum ?>';
  var replacements = {
    '{name}'   : '<?= addslashes($lead['name']) ?>',
    '{agent}'  : '<?= addslashes($agentNameWa) ?>',
    '{company}': '<?= addslashes($companyWa) ?>',
    '{car}'    : '<?= addslashes($lead['interested_in'] ?? '') ?>',
    '{price}'  : '<?= $lead['budget'] ? 'KES ' . number_format((float)$lead['budget']) : '' ?>',
    '{date}'   : '<?= date('d M Y') ?>',
  };

  function fillPlaceholders(text) {
    Object.keys(replacements).forEach(function(k){ text = text.split(k).join(replacements[k]); });
    return text;
  }

  var WA_INBOX = <?= (function_exists('waConfigured') && waConfigured())
      ? json_encode(rtrim(BASE_URL, '/') . '/modules/whatsapp/index.php') : 'null' ?>;

  function updateBtn() {
    var msg = fillPlaceholders(box.value);
    // Into the system inbox when the company WhatsApp is connected, so the
    // message goes out on the company number and stays on the customer's
    // record — not out through whichever handset the agent is holding.
    btn.href = WA_INBOX
        ? WA_INBOX + '?phone=' + encodeURIComponent(waNum) + '&draft=' + encodeURIComponent(msg)
        : 'https://wa.me/' + waNum + '?text=' + encodeURIComponent(msg);
    count.textContent = msg.length + ' chars';
  }

  box.addEventListener('input', updateBtn);

  document.querySelectorAll('.wa-tpl-btn').forEach(function(b){
    b.addEventListener('click', function(){
      box.value = b.getAttribute('data-body');
      document.querySelectorAll('.wa-tpl-btn').forEach(function(x){ x.classList.remove('btn-success','text-white'); x.classList.add('btn-outline-secondary'); });
      b.classList.remove('btn-outline-secondary'); b.classList.add('btn-success','text-white');
      updateBtn();
    });
  });

  updateBtn();

  document.getElementById('waTemplateModal').addEventListener('show.bs.modal', function(){
    document.querySelectorAll('.wa-tpl-btn').forEach(function(x){ x.classList.remove('btn-success','text-white'); x.classList.add('btn-outline-secondary'); });
    updateBtn();
  });
}());
</script>
<?php endif; ?>

<script>
// Move modals to <body> so they escape the page-body animation compositing layer
document.addEventListener('DOMContentLoaded', function () {
    ['scheduleTdModal', 'waTemplateModal', 'lostModal', 'reserveModal', 'importOrderModal', 'deliveryProtocolModal', 'addDepositModal'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el && el.parentNode !== document.body) document.body.appendChild(el);
    });
});
</script>

<script>
// Delivery-protocol deep link: a notification may send the user here with ?dp_open=1 —
// auto-open the Delivery Protocol modal, or scroll the pending-approval banner into view.
document.addEventListener('DOMContentLoaded', function () {
    var dpOpen = new URLSearchParams(window.location.search).get('dp_open');
    if (dpOpen === '1') {
        var dpModalEl = document.getElementById('deliveryProtocolModal');
        if (dpModalEl) {
            bootstrap.Modal.getOrCreateInstance(dpModalEl).show();
        }
        var approvalBanner = document.getElementById('reservationApprovalBanner');
        if (approvalBanner) {
            approvalBanner.scrollIntoView({behavior: 'smooth', block: 'center'});
        }
    }
});
</script>

<script>
// Copying the KYC link. Written here rather than inline on the button so the
// markup stays readable and the clipboard fallback is not repeated per lead.
(function () {
    document.querySelectorAll('.kyc-copy').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var el = document.getElementById(btn.getAttribute('data-target'));
            if (!el) return;
            el.select();
            var done = function () {
                btn.innerHTML = '<i class="fa fa-check"></i>';
                setTimeout(function () { btn.innerHTML = '<i class="fa fa-copy"></i>'; }, 1600);
            };
            if (navigator.clipboard) {
                navigator.clipboard.writeText(el.value).then(done, function () {
                    try { document.execCommand('copy'); done(); } catch (e) {}
                });
            } else {
                try { document.execCommand('copy'); done(); } catch (e) {}
            }
        });
    });
}());
</script>

<?php if ($acW): ?>
<!-- ══ Ancillary charges: the items ════════════════════════════════════════
     A list the operator edits as a whole. Rows are added and removed in the
     browser and the lot is posted together, which is why the handler replaces
     rather than diffs: what is submitted IS the list.
     ═══════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="chargesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" id="acItemsForm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_charges">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title" style="color:#075985">
                        <i class="fa fa-receipt me-2"></i>Ancillary Charges
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted mb-3" style="font-size:12.5px">
                        Items charged on top of the car &mdash; plates, registration, transfer,
                        insurance. Type an item or pick one of the usual ones. A row left blank
                        is ignored, and emptying every row clears the charges.
                    </p>
                    <div class="alert alert-light border py-2 mb-3" style="font-size:12px">
                        <i class="fa fa-car me-1 text-muted"></i>
                        These are saved against the <strong>vehicle</strong>, not this lead, so
                        they stay with the car and appear on any deal for it. Editing here edits
                        what inventory holds.
                    </div>

                    <?php chargesRowsTable($acItems); ?>

                    <?php if ((float)$acSum['paid'] > 0.009): ?>
                    <div class="alert alert-warning py-2 mt-3 mb-0" style="font-size:12.5px">
                        <i class="fa fa-circle-info me-1"></i>
                        <?= money((float)$acSum['paid']) ?> has already been paid against these
                        charges. Lowering the total below that will leave an overpayment to sort
                        out; the payments themselves are not changed here.
                    </div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm" style="background:#0ea5e9;color:#fff">
                        <i class="fa fa-check me-1"></i>Save charges
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ══ Ancillary charges: taking a payment ═════════════════════════════════
     The bank is one of the company's own accounts from _banks.php — the same
     list the proforma prints — so the receipt can name where the money
     actually landed, which is what a bank statement is reconciled against.
     ═══════════════════════════════════════════════════════════════════════ -->
<div class="modal fade" id="chargePayModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="charge_payment">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title" style="color:#15803d">
                        <i class="fa fa-coins me-2"></i>Record a charges payment
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">
                            Amount received <span class="text-danger">*</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text">KSh</span>
                            <input type="text" inputmode="decimal" name="amount" required
                                   autocomplete="off" class="form-control"
                                   placeholder="<?= e(number_format((float)$acSum['balance'], 0, '.', '')) ?>">
                        </div>
                        <div class="form-text" style="font-size:11.5px">
                            <?= money((float)$acSum['balance']) ?> outstanding of
                            <?= money((float)$acSum['total']) ?> charged.
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-7">
                            <label class="form-label small fw-semibold">Date received</label>
                            <input type="date" name="paid_on" class="form-control"
                                   value="<?= e((string)$db->query('SELECT CURDATE()')->fetchColumn()) ?>"
                                   max="<?= e((string)$db->query('SELECT CURDATE()')->fetchColumn()) ?>">
                        </div>
                        <div class="col-5">
                            <label class="form-label small fw-semibold">Paid by</label>
                            <select name="method" class="form-select">
                                <?php foreach ($acMeth as $mk => $ml): ?>
                                <option value="<?= e($mk) ?>"><?= e($ml) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Which of our accounts did it come into?</label>
                        <select name="bank_key" class="form-select">
                            <option value="">Not recorded</option>
                            <?php foreach ($acBanks as $bk => $ba): ?>
                            <option value="<?= e($bk) ?>"<?= (string)($lead['proforma_bank'] ?? '') === $bk ? ' selected' : '' ?>>
                                <?= e((string)$ba['label']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text" style="font-size:11.5px">
                            The same accounts the proforma prints. It appears on the receipt, in full,
                            so the payment can be matched against a bank statement.
                            <?php if (!empty($lead['proforma_bank'])): ?>
                            The one quoted on this lead's invoice is pre-selected.
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Reference</label>
                        <input type="text" name="reference" class="form-control"
                               placeholder="M-Pesa code, slip or cheque number">
                    </div>
                    <?php require_once __DIR__ . '/../finance/_accounts.php';
                          $acAccSel = acctSelect($db, 'account_id', 0, 'form-select'); ?>
                    <?php if ($acAccSel !== ''): ?>
                    <div class="mb-2">
                        <label class="form-label small fw-semibold">Post to which cash account</label>
                        <?= $acAccSel ?>
                        <div class="form-text" style="font-size:11.5px">For the account's own statement.</div>
                    </div>
                    <?php endif; ?>
                    <div class="mb-0">
                        <label class="form-label small fw-semibold">Note <span class="text-muted fw-normal">(optional)</span></label>
                        <input type="text" name="notes" class="form-control" maxlength="255">
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success btn-sm">
                        <i class="fa fa-check me-1"></i>Record &amp; print receipt
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($acVoid): ?>
<!-- Reversing one. Kept and marked rather than deleted, so the trail still
     shows the entry was made and who took it back. -->
<div class="modal fade" id="acVoidModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="void_charge_payment">
                <input type="hidden" name="payment_id" id="acVoidId" value="">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title text-danger">
                        <i class="fa fa-rotate-left me-2"></i>Reverse this payment
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-2">You are about to take back:</p>
                    <p class="fw-bold fs-5 mb-3" id="acVoidWhat"></p>
                    <div class="alert alert-warning py-2 mb-3" style="font-size:12.5px">
                        <i class="fa fa-triangle-exclamation me-1"></i>
                        The entry is kept and marked reversed, not deleted, so the trail still
                        shows it was made. Its receipt will print as reversed. The balance on
                        the charges goes back up.
                    </div>
                    <label class="form-label small fw-semibold">
                        Why is it being reversed? <span class="text-danger">*</span>
                    </label>
                    <textarea name="reason" class="form-control form-control-sm" rows="2" required
                              placeholder="e.g. entered twice, or the amount was wrong"></textarea>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger btn-sm">
                        <i class="fa fa-rotate-left me-1"></i>Reverse it
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($acW && $acCar) chargesRowsScript(); ?>

<script>
// The reversal modal, filled from whichever row opened it. show.bs.modal is a
// plain DOM event and relatedTarget is the button, so this needs no bootstrap
// global either.
(function () {
    var m = document.getElementById('acVoidModal');
    if (!m) return;
    m.addEventListener('show.bs.modal', function (ev) {
        var b = ev.relatedTarget;
        if (!b || !b.dataset.pay) return;
        m.querySelector('#acVoidId').value = b.dataset.pay;
        m.querySelector('#acVoidWhat').textContent = b.dataset.rcpt + ' \u2014 ' + b.dataset.amt;
        var why = m.querySelector('[name="reason"]');
        if (why) why.value = '';
    });
    // The buttons are plain, so they need the toggle wiring the modal expects.
    document.querySelectorAll('.ac-void-btn').forEach(function (b) {
        b.setAttribute('data-bs-toggle', 'modal');
        b.setAttribute('data-bs-target', '#acVoidModal');
    });
})();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
