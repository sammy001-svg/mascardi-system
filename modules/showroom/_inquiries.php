<?php
/**
 * Website inquiries: what the inbox page (index.php) reads and does.
 *
 * An inquiry is what a visitor sends from a car's page on the website: a
 * question, or a request to come and see the car (request_type 'viewing').
 * The public side writes them (showroom/inquiry.php, showroom/viewing.php)
 * and usually makes a CRM lead at the same time (showroomCreateLead). From
 * here the team answers them, by e-mail or WhatsApp from the page itself,
 * records the client's number when one is missing, turns them into a lead
 * (or finds the lead the client already has) and hands the lead to somebody.
 *
 * Every answer sent from here is kept (showroom_inquiry_replies), so the page
 * can show what was said, by whom and when, and whether it went.
 *
 * Times are the database's (Nairobi); PHP's clock runs on UTC.
 */

if (!function_exists('siqMigrate')) {

require_once __DIR__ . '/../../showroom/_leads_bootstrap.php';

function siqMigrate(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    showroomLeadsMigrate($db);
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS showroom_inquiry_replies (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            inquiry_id  INT NOT NULL,
            channel     VARCHAR(16) NOT NULL,
            subject     VARCHAR(200) NULL,
            body        TEXT NULL,
            ok          TINYINT(1) NOT NULL DEFAULT 1,
            error       VARCHAR(300) NULL,
            user_id     INT NULL,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_inq (inquiry_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (\Throwable $_) {}
}

/** Status key => [label, tone]. */
function siqStatuses(): array
{
    return [
        'new'       => ['New',       'coral'],
        'contacted' => ['Contacted', 'sapphire'],
        'confirmed' => ['Confirmed', 'emerald'],
        'closed'    => ['Closed',    'slate'],
    ];
}

/** "2019 Toyota Prado", without stray spaces. */
function siqCarLabel(array $r): string
{
    return trim(preg_replace('/\s+/', ' ', ((string)($r['year'] ?? '')) . ' ' . ($r['make'] ?? '') . ' ' . ($r['model'] ?? '')));
}

function siqFirstName(string $name): string
{
    $f = trim(explode(' ', trim($name))[0] ?? '');
    return $f !== '' ? $f : 'there';
}

/** "just now", "25 min ago", "3 h ago", "yesterday", "4 days ago", "12 Mar". */
function siqAgo(?int $mins, string $date = ''): string
{
    if ($mins === null) return '';
    if ($mins < 1)    return 'just now';
    if ($mins < 60)   return $mins . ' min ago';
    if ($mins < 1440) return intdiv($mins, 60) . ' h ago';
    $d = intdiv($mins, 1440);
    if ($d === 1)  return 'yesterday';
    if ($d < 7)    return $d . ' days ago';
    return $date !== '' ? date('j M', strtotime($date)) : $d . ' days ago';
}

/** Who may answer, convert and assign from this page. */
function siqCanAct(): bool
{
    return canWrite('crm') || hasRole(['admin', 'super_admin', 'general_manager']);
}

/** Customer relations work their own leads; everybody else may hand one over. */
function siqCanAssign(): bool
{
    return authRole() !== 'customer_relations' && siqCanAct();
}

/** The people a lead can be given to: those who work leads, CR first. */
function siqAgents(PDO $db): array
{
    try {
        return $db->query("SELECT id, name, role FROM users
                            WHERE status = 'active'
                              AND role IN ('customer_relations','sales_manager','sales_officer','sales_person','general_manager','supervisor')
                         ORDER BY role = 'customer_relations' DESC, name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $_) { return []; }
}

/* ── The figures above the inbox ───────────────────────────────────────── */
function siqStats(PDO $db): array
{
    $S = ['new' => 0, 'toConfirm' => 0, 'week' => 0, 'total' => 0, 'leads' => 0, 'avgReply' => null, 'byStatus' => []];
    try {
        $r = $db->query("SELECT COUNT(*) total,
                                SUM(status = 'new') AS new_n,
                                SUM(request_type = 'viewing' AND confirmed_at IS NULL AND status <> 'closed') AS to_confirm,
                                SUM(created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)) AS week_n,
                                SUM(lead_id IS NOT NULL) AS leads_n
                           FROM showroom_inquiries")->fetch(PDO::FETCH_ASSOC);
        $S['total']     = (int)$r['total'];
        $S['new']       = (int)$r['new_n'];
        $S['toConfirm'] = (int)$r['to_confirm'];
        $S['week']      = (int)$r['week_n'];
        $S['leads']     = (int)$r['leads_n'];
        $S['byStatus']  = $db->query("SELECT status, COUNT(*) FROM showroom_inquiries GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
        // How long the first answer took, over the last 90 days of inquiries
        // that have been answered from this page.
        $v = $db->query("SELECT AVG(TIMESTAMPDIFF(MINUTE, i.created_at, f.first_at))
                           FROM showroom_inquiries i
                           JOIN (SELECT inquiry_id, MIN(created_at) first_at FROM showroom_inquiry_replies
                                  WHERE ok = 1 GROUP BY inquiry_id) f ON f.inquiry_id = i.id
                          WHERE i.created_at >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)")->fetchColumn();
        $S['avgReply'] = $v !== null && $v !== false ? (float)$v : null;
    } catch (\Throwable $e) { error_log('siqStats: ' . $e->getMessage()); }
    return $S;
}

/** "45 min", "3 h 20 min", "2 days". */
function siqDuration(?float $mins): string
{
    if ($mins === null) return '—';
    $m = (int)round($mins);
    if ($m < 60)   return $m . ' min';
    if ($m < 1440) return intdiv($m, 60) . ' h' . ($m % 60 ? ' ' . ($m % 60) . ' min' : '');
    $d = round($m / 1440, 1);
    return rtrim(rtrim(number_format($d, 1), '0'), '.') . ' days';
}

/* ── The list ──────────────────────────────────────────────────────────── */
function siqFilters(array $q): array
{
    $st = (string)($q['status'] ?? '');
    $ty = (string)($q['type'] ?? '');
    return [
        'status' => array_key_exists($st, siqStatuses()) ? $st : '',
        'type'   => in_array($ty, ['enquiry', 'viewing'], true) ? $ty : '',
        'q'      => trim((string)($q['q'] ?? '')),
        'p'      => max(1, (int)($q['p'] ?? 1)),
    ];
}

/** @return array{rows:array, total:int, pages:int, page:int} */
function siqList(PDO $db, array $f, int $per = 30): array
{
    $w = ['1=1']; $a = [];
    if ($f['status'] !== '') { $w[] = 'i.status = ?'; $a[] = $f['status']; }
    if ($f['type'] === 'viewing') $w[] = "i.request_type = 'viewing'";
    if ($f['type'] === 'enquiry') $w[] = "(i.request_type IS NULL OR i.request_type <> 'viewing')";
    if ($f['q'] !== '') {
        $like = '%' . $f['q'] . '%';
        $w[] = "(i.inquiry_name LIKE ? OR i.inquiry_phone LIKE ? OR i.inquiry_email LIKE ? OR i.message LIKE ?
                 OR CONCAT_WS(' ', c.year, c.make, c.model) LIKE ? OR c.registration_number LIKE ?)";
        array_push($a, $like, $like, $like, $like, $like, $like);
    }
    $where = implode(' AND ', $w);
    $out = ['rows' => [], 'total' => 0, 'pages' => 1, 'page' => 1];
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM showroom_inquiries i LEFT JOIN cars c ON c.id = i.car_id WHERE $where");
        $st->execute($a);
        $out['total'] = (int)$st->fetchColumn();
        $out['pages'] = max(1, (int)ceil($out['total'] / $per));
        $out['page']  = min($out['pages'], $f['p']);
        $off = ($out['page'] - 1) * $per;
        $st = $db->prepare("SELECT i.*, c.make, c.model, c.year, c.registration_number,
                                   (SELECT file_path FROM car_images ci WHERE ci.car_id = i.car_id
                                     ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) AS photo,
                                   l.id AS lead_exists, l.stage AS lead_stage, lu.name AS lead_owner,
                                   (SELECT COUNT(*) FROM showroom_inquiry_replies r WHERE r.inquiry_id = i.id AND r.ok = 1) AS replies,
                                   (SELECT r.channel FROM showroom_inquiry_replies r WHERE r.inquiry_id = i.id AND r.ok = 1
                                     ORDER BY r.id DESC LIMIT 1) AS last_channel,
                                   TIMESTAMPDIFF(MINUTE, i.created_at, NOW()) AS mins
                              FROM showroom_inquiries i
                         LEFT JOIN cars c       ON c.id = i.car_id
                         LEFT JOIN crm_leads l  ON l.id = i.lead_id
                         LEFT JOIN users lu     ON lu.id = l.assigned_to
                             WHERE $where
                          ORDER BY i.status = 'new' DESC, i.created_at DESC, i.id DESC
                             LIMIT $per OFFSET $off");
        $st->execute($a);
        $out['rows'] = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { error_log('siqList: ' . $e->getMessage()); }
    return $out;
}

/* ── One inquiry ───────────────────────────────────────────────────────── */
function siqDetail(PDO $db, int $id): ?array
{
    try {
        $st = $db->prepare("SELECT i.*, c.make, c.model, c.year, c.asking_price, c.offer_price, c.on_offer,
                                   c.registration_number, c.chassis_number, c.location_id AS car_location_id,
                                   cl.name AS car_location,
                                   (SELECT file_path FROM car_images ci WHERE ci.car_id = i.car_id
                                     ORDER BY ci.is_primary DESC, ci.id ASC LIMIT 1) AS photo,
                                   u.name AS responded_by_name, cb.name AS confirmed_by_name, rl.name AS location_name,
                                   l.id AS lead_exists, l.name AS lead_name, l.stage AS lead_stage,
                                   l.assigned_to AS lead_owner_id, lu.name AS lead_owner, l.created_at AS lead_created,
                                   TIMESTAMPDIFF(MINUTE, i.created_at, NOW()) AS mins
                              FROM showroom_inquiries i
                         LEFT JOIN cars c       ON c.id = i.car_id
                         LEFT JOIN locations cl ON cl.id = c.location_id
                         LEFT JOIN users u      ON u.id = i.responded_by
                         LEFT JOIN users cb     ON cb.id = i.confirmed_by
                         LEFT JOIN locations rl ON rl.id = i.location_id
                         LEFT JOIN crm_leads l  ON l.id = i.lead_id
                         LEFT JOIN users lu     ON lu.id = l.assigned_to
                             WHERE i.id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (\Throwable $e) {
        // An older install without offer_price/on_offer: the plainer read.
        error_log('siqDetail: ' . $e->getMessage());
        try {
            $st = $db->prepare("SELECT i.*, c.make, c.model, c.year, c.asking_price, c.registration_number,
                                       l.id AS lead_exists, l.stage AS lead_stage, l.assigned_to AS lead_owner_id,
                                       TIMESTAMPDIFF(MINUTE, i.created_at, NOW()) AS mins
                                  FROM showroom_inquiries i LEFT JOIN cars c ON c.id = i.car_id
                             LEFT JOIN crm_leads l ON l.id = i.lead_id WHERE i.id = ?");
            $st->execute([$id]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $_) { return null; }
    }
}

function siqReplies(PDO $db, int $id): array
{
    try {
        $st = $db->prepare("SELECT r.*, u.name AS user_name FROM showroom_inquiry_replies r
                         LEFT JOIN users u ON u.id = r.user_id WHERE r.inquiry_id = ? ORDER BY r.id DESC");
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $_) { return []; }
}

/* ── Ready-made answers ────────────────────────────────────────────────── */
/**
 * @return array{wa: array<string,array{0:string,1:string}>,
 *               email: array<string,array{0:string,1:string,2:string}>}
 *         wa: key => [label, text]; email: key => [label, subject, body]
 */
function siqTemplates(array $iq, array $me): array
{
    $first   = siqFirstName((string)$iq['inquiry_name']);
    $car     = siqCarLabel($iq) ?: 'car';
    $agent   = siqFirstName((string)($me['name'] ?? ''));
    $agent   = $agent === 'there' ? 'the team' : $agent;
    $company = getSetting('company_name', 'Mascardi');
    $phone   = trim((string)(companyContact()['phone'] ?? ''));
    $where   = trim((string)($iq['car_location'] ?? '')) !== '' ? 'our ' . $iq['car_location'] . ' showroom' : 'our showroom';
    $offer   = (float)($iq['offer_price'] ?? 0);
    $ask     = (float)($iq['asking_price'] ?? 0);
    $price   = !empty($iq['on_offer']) && $offer > 0 ? 'KES ' . number_format($offer) . ' (on offer)'
             : ($ask > 0 ? 'KES ' . number_format($ask) : '');
    $sign    = "\n\nKind regards,\n" . ($agent === 'the team' ? $company : ($me['name'] ?? $agent)) . "\n" . $company . ($phone !== '' ? "\n" . $phone : '');

    return [
        'wa' => [
            'thanks'    => ['Thank you', "Hello {$first}, this is {$agent} from {$company}. Thank you for your enquiry about the {$car}. I'd be glad to help. When is a good time to call you?"],
            'viewing'   => ['Invite to view', "Hello {$first}, thank you for your interest in the {$car}. It is ready to view at {$where}. Which day suits you to come and see it?"],
            'price'     => ['Price & finance', "Hello {$first}, the {$car} is " . ($price !== '' ? "offered at {$price}" : 'available') . ". We can also arrange finance and take your current car as a trade-in. Shall I send you the full details?"],
            'available' => ['Still available', "Hello {$first}, good news: the {$car} you asked about is still available. Would you like to book a time to see it before it goes?"],
        ],
        'email' => [
            'thanks'  => ['Thank you', "Your enquiry about the {$car}",
                "Hello {$first},\n\nThank you for your enquiry about the {$car} on our website. I would be glad to answer any questions you have about it.\n\nWhen would be a good time to call you? You can also reply to this e-mail or reach us on WhatsApp." . $sign],
            'viewing' => ['Invite to view', "Come and see the {$car}",
                "Hello {$first},\n\nThank you for your interest in the {$car}. It is ready to view at {$where}, and we would be happy to show it to you and arrange a test drive.\n\nWhich day and time suit you? Reply to this e-mail and we will have it ready." . $sign],
            'price'   => ['Price & finance', "The {$car}: price and finance",
                "Hello {$first},\n\nThank you for asking about the {$car}. " . ($price !== '' ? "It is offered at {$price}." : 'Its price is available on request.') . "\n\nWe can arrange finance and take your current car as a trade-in, so let us know if either would help and we will prepare the figures for you." . $sign],
        ],
    ];
}

/** The e-mail as sent: the message, and a button to the car on the website. */
function siqEmailHtml(PDO $db, array $iq, string $subject, string $text): string
{
    $body = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES)) . '</p>';
    if (!empty($iq['car_id'])) {
        try {
            require_once __DIR__ . '/../cars/_slug.php';
            $url = carUrl($db, (int)$iq['car_id']);
            if ($url !== '') {
                $body .= '<p style="margin-top:22px"><a class="btn" href="' . htmlspecialchars($url, ENT_QUOTES) . '">VIEW THE '
                       . htmlspecialchars(strtoupper(siqCarLabel($iq)), ENT_QUOTES) . '</a></p>';
            }
        } catch (\Throwable $_) {}
    }
    return mailTemplate($subject, $body);
}

/* ── Doing things ──────────────────────────────────────────────────────── */
function siqLogReply(PDO $db, int $id, string $channel, ?string $subject, ?string $body, bool $ok, string $error = ''): void
{
    try {
        $db->prepare("INSERT INTO showroom_inquiry_replies (inquiry_id, channel, subject, body, ok, error, user_id)
                      VALUES (?,?,?,?,?,?,?)")
           ->execute([$id, $channel, $subject !== null ? mb_substr($subject, 0, 200) : null, $body,
                      $ok ? 1 : 0, $error !== '' ? mb_substr($error, 0, 300) : null, (int)(authUser()['id'] ?? 0) ?: null]);
    } catch (\Throwable $e) { error_log('siqLogReply: ' . $e->getMessage()); }
}

/** Answered: a new inquiry becomes contacted; whoever answered is recorded. */
function siqMarkContacted(PDO $db, int $id): void
{
    try {
        $db->prepare("UPDATE showroom_inquiries
                         SET status = IF(status = 'new', 'contacted', status), responded_by = ?, responded_at = NOW()
                       WHERE id = ?")
           ->execute([(int)(authUser()['id'] ?? 0) ?: null, $id]);
    } catch (\Throwable $_) {}
}

/** A line on the lead's timeline, written as the person who did it. */
function siqLeadNote(PDO $db, ?int $leadId, string $text): void
{
    if (!$leadId) return;
    try {
        $db->prepare("INSERT INTO crm_activities (lead_id, type, summary, created_by, created_at) VALUES (?, 'note', ?, ?, NOW())")
           ->execute([$leadId, mb_substr($text, 0, 300), (int)(authUser()['id'] ?? 0) ?: null]);
    } catch (\Throwable $_) {
        try {
            $db->prepare("INSERT INTO crm_activities (lead_id, type, summary, created_at) VALUES (?, 'note', ?, NOW())")
               ->execute([$leadId, mb_substr($text, 0, 300)]);
        } catch (\Throwable $_) {}
    }
}

/** The lead an inquiry points at, if it still exists. */
function siqLiveLeadId(array $iq): ?int
{
    return !empty($iq['lead_exists']) ? (int)$iq['lead_exists'] : null;
}

/**
 * Record the client's phone number on the inquiry, and on its lead when the
 * lead has none.
 * @return array{ok:bool, error:string, phone:string}
 */
function siqSavePhone(PDO $db, array $iq, string $raw): array
{
    require_once __DIR__ . '/../../includes/sms.php';
    $phone = trim($raw);
    if ($phone === '')               return ['ok' => false, 'error' => 'Type the client\'s phone number.', 'phone' => ''];
    if (!smsNormalizePhone($phone))  return ['ok' => false, 'error' => 'That phone number does not look right. Check it and try again.', 'phone' => ''];
    try {
        $db->prepare("UPDATE showroom_inquiries SET inquiry_phone = ? WHERE id = ?")->execute([$phone, (int)$iq['id']]);
        if ($lid = siqLiveLeadId($iq)) {
            $db->prepare("UPDATE crm_leads SET phone = ? WHERE id = ? AND (phone IS NULL OR phone = '')")->execute([$phone, $lid]);
        }
    } catch (\Throwable $e) {
        error_log('siqSavePhone: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'The number could not be saved.', 'phone' => ''];
    }
    return ['ok' => true, 'error' => '', 'phone' => $phone];
}

/**
 * Turn an inquiry into a lead, or find the lead the client already has.
 *
 * One customer, one lead (modules/crm/_dupes.php): if the phone number or the
 * e-mail is already on the books, the inquiry is linked to that lead and the
 * enquiry goes on its timeline, instead of a second lead being made.
 *
 * @param array $in name, phone, email, stage, assigned_to, follow_up
 * @return array{ok:bool, error:string, lead_id:int, linked:bool, owner:string, owner_id:int}
 */
function siqConvert(PDO $db, array $iq, array $in): array
{
    $out = ['ok' => false, 'error' => '', 'lead_id' => 0, 'linked' => false, 'owner' => '', 'owner_id' => 0];
    require_once __DIR__ . '/../crm/_dupes.php';
    require_once __DIR__ . '/../../includes/sms.php';

    $name  = trim((string)($in['name'] ?? '')) ?: trim((string)$iq['inquiry_name']);
    $phone = trim((string)($in['phone'] ?? ''));
    $email = trim((string)($in['email'] ?? ''));
    if ($name === '')  { $out['error'] = 'The lead needs a name.'; return $out; }
    if ($phone === '' && $email === '') { $out['error'] = 'Add the client\'s phone number (or an e-mail) so the lead can be followed up.'; return $out; }
    if ($phone !== '' && !smsNormalizePhone($phone)) { $out['error'] = 'That phone number does not look right.'; return $out; }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $out['error'] = 'That e-mail address does not look right.'; return $out; }

    $stage = in_array($in['stage'] ?? '', ['new', 'hot', 'lukewarm', 'cold'], true) ? $in['stage'] : 'new';
    $me    = authUser();
    $owner = authRole() === 'customer_relations' ? (int)$me['id'] : ((int)($in['assigned_to'] ?? 0) ?: null);
    $fu    = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($in['follow_up'] ?? '')) ? $in['follow_up'] : null;
    $car   = siqCarLabel($iq);
    $what  = (($iq['request_type'] ?? '') === 'viewing' ? 'Website viewing request' : 'Website enquiry')
           . ($car !== '' ? ' for the ' . $car : '');

    try {
        $dup = crmFindDuplicateLead($db, $phone ?: null, $email ?: null);
        if ($dup) {
            $leadId = (int)$dup['id'];
            $out['linked']   = true;
            $out['owner']    = (string)($dup['assigned_name'] ?? '');
            $out['owner_id'] = (int)($dup['assigned_to'] ?? 0);
            // A client who comes back after being marked lost is back in play.
            if (($dup['stage'] ?? '') === 'lost') {
                $db->prepare("UPDATE crm_leads SET stage = 'new', updated_at = NOW() WHERE id = ?")->execute([$leadId]);
            }
        } else {
            $db->prepare("INSERT INTO crm_leads (name, phone, email, source, interested_in, stage, assigned_to, notes, follow_up_date)
                          VALUES (?,?,?,'website',?,?,?,?,?)")
               ->execute([$name, $phone ?: null, $email ?: null, $car ?: null, $stage, $owner, $iq['message'] ?: null, $fu]);
            $leadId = (int)$db->lastInsertId();
            try { $db->prepare("UPDATE crm_leads SET pinned_car_id = ? WHERE id = ?")->execute([(int)$iq['car_id'] ?: null, $leadId]); } catch (\Throwable $_) {}
            require_once __DIR__ . '/../crm/_compliance.php';
            crmcStampCreatedBy($db, $leadId);
            logActivity('create', 'crm_leads', $leadId, 'Lead made from website inquiry #' . (int)$iq['id'] . ': ' . $name);
            if ($owner && $owner !== (int)$me['id']) {
                require_once __DIR__ . '/../../includes/notifications.php';
                createNotification($owner, 'info', 'Lead assigned: ' . $name, $what,
                                   BASE_URL . '/modules/crm/view_lead.php?id=' . $leadId);
            }
            $out['owner_id'] = (int)$owner;
        }
        $db->prepare("UPDATE showroom_inquiries SET lead_id = ?, inquiry_phone = COALESCE(NULLIF(inquiry_phone, ''), ?),
                             inquiry_email = COALESCE(NULLIF(inquiry_email, ''), ?) WHERE id = ?")
           ->execute([$leadId, $phone ?: null, $email ?: null, (int)$iq['id']]);
        siqLeadNote($db, $leadId, $what . (trim((string)$iq['message']) !== '' ? ' — ' . trim((string)$iq['message']) : ''));
        $out['ok'] = true;
        $out['lead_id'] = $leadId;
    } catch (\Throwable $e) {
        error_log('siqConvert: ' . $e->getMessage());
        $out['error'] = 'The lead could not be made.';
    }
    return $out;
}

/** Hand the inquiry's lead to somebody. */
function siqAssign(PDO $db, array $iq, int $userId): array
{
    $leadId = siqLiveLeadId($iq);
    if (!$leadId) return ['ok' => false, 'error' => 'This inquiry is not a lead yet.'];
    $me = authUser();
    if (authRole() === 'customer_relations') {
        // Customer relations may take an unclaimed lead, not move one.
        if (!empty($iq['lead_owner_id']) && (int)$iq['lead_owner_id'] !== (int)$me['id']) {
            return ['ok' => false, 'error' => 'This lead already belongs to ' . ($iq['lead_owner'] ?: 'somebody else') . '.'];
        }
        $userId = (int)$me['id'];
    }
    try {
        $st = $db->prepare("SELECT name FROM users WHERE id = ? AND status = 'active'");
        $st->execute([$userId]);
        $who = (string)$st->fetchColumn();
        if ($who === '') return ['ok' => false, 'error' => 'Choose who the lead goes to.'];
        $db->prepare("UPDATE crm_leads SET assigned_to = ?, updated_at = NOW() WHERE id = ?")->execute([$userId, $leadId]);
        siqLeadNote($db, $leadId, 'Assigned to ' . $who . ' from the website inquiries.');
        if ($userId !== (int)$me['id']) {
            require_once __DIR__ . '/../../includes/notifications.php';
            createNotification($userId, 'info', 'Lead assigned: ' . ($iq['lead_name'] ?: $iq['inquiry_name']),
                               'Website ' . (($iq['request_type'] ?? '') === 'viewing' ? 'viewing request' : 'enquiry')
                               . ' for the ' . siqCarLabel($iq),
                               BASE_URL . '/modules/crm/view_lead.php?id=' . $leadId);
        }
        return ['ok' => true, 'error' => '', 'who' => $who];
    } catch (\Throwable $e) {
        error_log('siqAssign: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'The lead could not be assigned.'];
    }
}

} // function_exists('siqMigrate')
