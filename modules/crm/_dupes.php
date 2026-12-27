<?php
/**
 * One customer, one lead.
 *
 * A customer is the same customer when they share a phone number or an email
 * address with a lead already on the books, whatever stage that lead is at
 * (lost and delivered included: a returning buyer is reopened, not re-entered).
 * A name alone is not enough: two different people can be called John Kamau,
 * and refusing the second would turn a real customer away.
 *
 * Phone numbers are compared on their last nine digits, so 0712 345 678,
 * +254 712-345-678 and 254712345678 are all one number. The digits are pulled
 * out in SQL with REPLACE rather than REGEXP_REPLACE, which older MySQL lacks.
 *
 * Every way a lead comes into the system asks crmFindDuplicateLead() first:
 * the New Lead form, the walk-in capture, the CSV import, Karl, the website
 * and the visitors book. The ones a person is watching refuse with a link to
 * the lead that exists; the ones a customer started (the website, reception)
 * add what they said to that lead instead, so nothing they told us is lost.
 */

if (!function_exists('crmFindDuplicateLead')) {

/** The part of a phone number that identifies it: its last nine digits. */
function crmPhoneKey(?string $phone): string
{
    $d = preg_replace('/\D+/', '', (string)$phone);
    return strlen($d) >= 7 ? substr($d, -9) : '';
}

/** A stored phone column reduced to digits, in SQL. */
function crmPhoneDigitsSql(string $col): string
{
    return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($col,''),' ',''),'-',''),'+',''),'(',''),')',''),'.',''),'/','')";
}

/**
 * The lead already holding this phone number or email, or null.
 *
 * @param int $exceptId a lead to leave out: the one being edited
 * @return array|null   id, name, phone, email, stage, created_at, assigned_to,
 *                      assigned_name, and matched ('phone' | 'email')
 */
function crmFindDuplicateLead(PDO $db, ?string $phone, ?string $email, int $exceptId = 0): ?array
{
    $key  = crmPhoneKey($phone);
    $mail = strtolower(trim((string)$email));
    if ($key === '' && $mail === '') return null;

    $sel = "SELECT l.id, l.name, l.phone, l.email, l.stage, l.created_at, l.assigned_to, u.name AS assigned_name
              FROM crm_leads l LEFT JOIN users u ON u.id = l.assigned_to";
    try {
        if ($key !== '') {
            $st = $db->prepare("$sel WHERE RIGHT(" . crmPhoneDigitsSql('l.phone') . ", 9) = ? AND l.id <> ?
                                ORDER BY l.id ASC LIMIT 1");
            $st->execute([$key, $exceptId]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) { $row['matched'] = 'phone'; return $row; }
        }
        if ($mail !== '') {
            $st = $db->prepare("$sel WHERE LOWER(TRIM(l.email)) = ? AND l.id <> ? ORDER BY l.id ASC LIMIT 1");
            $st->execute([$mail, $exceptId]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) { $row['matched'] = 'email'; return $row; }
        }
    } catch (\Throwable $e) {
        error_log('crmFindDuplicateLead: ' . $e->getMessage());
    }
    return null;
}

/** The sentence a person is shown when the system refuses a duplicate. */
function crmDuplicateMessage(array $dup): string
{
    $by = $dup['matched'] === 'email' ? 'email address' : 'phone number';
    return 'This customer is already in the system: ' . $dup['name']
         . ' has the same ' . $by
         . ' (' . ucwords(str_replace('_', ' ', (string)$dup['stage'])) . ' lead'
         . ($dup['assigned_name'] ? ', with ' . $dup['assigned_name'] : '')
         . ', added ' . date('j M Y', strtotime((string)$dup['created_at'])) . ').'
         . ' Open that lead instead of adding a new one.';
}

/**
 * The duplicates already on the books, from before the rule: groups of leads
 * that share a phone number or an email. Read by the leads page's Duplicates
 * button. Each group: by, key, leads[id, name, phone, email, stage, created_at,
 * assigned_name].
 *
 * @param string $scopeSql  extra condition on l (an agent's or a location's leads)
 */
function crmDuplicateGroups(PDO $db, string $scopeSql = '1=1', array $args = [], int $limit = 50): array
{
    $groups = [];
    $digits = crmPhoneDigitsSql('l.phone');
    $sources = [
        'phone' => "SELECT RIGHT($digits, 9) k, GROUP_CONCAT(l.id ORDER BY l.id) ids
                      FROM crm_leads l
                     WHERE LENGTH($digits) >= 7 AND $scopeSql
                  GROUP BY k HAVING COUNT(*) > 1 LIMIT $limit",
        'email' => "SELECT LOWER(TRIM(l.email)) k, GROUP_CONCAT(l.id ORDER BY l.id) ids
                      FROM crm_leads l
                     WHERE l.email IS NOT NULL AND TRIM(l.email) <> '' AND $scopeSql
                  GROUP BY k HAVING COUNT(*) > 1 LIMIT $limit",
    ];
    $seen = [];
    foreach ($sources as $by => $sql) {
        try {
            $st = $db->prepare($sql);
            $st->execute($args);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ids = array_map('intval', explode(',', (string)$r['ids']));
                $sig = implode(',', $ids);
                if (isset($seen[$sig])) continue;      // the same leads matched on both
                $seen[$sig] = true;
                $groups[] = ['by' => $by, 'key' => (string)$r['k'], 'ids' => $ids];
            }
        } catch (\Throwable $e) {
            error_log('crmDuplicateGroups: ' . $e->getMessage());
        }
    }
    if (!$groups) return [];

    $all = array_unique(array_merge(...array_column($groups, 'ids')));
    $ph  = implode(',', array_fill(0, count($all), '?'));
    $rows = [];
    try {
        $st = $db->prepare("SELECT l.id, l.name, l.phone, l.email, l.stage, l.created_at, u.name AS assigned_name
                              FROM crm_leads l LEFT JOIN users u ON u.id = l.assigned_to
                             WHERE l.id IN ($ph)");
        $st->execute(array_values($all));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int)$r['id']] = $r;
    } catch (\Throwable $e) {
        error_log('crmDuplicateGroups rows: ' . $e->getMessage());
    }
    foreach ($groups as &$g) {
        $g['leads'] = array_values(array_filter(array_map(fn($id) => $rows[$id] ?? null, $g['ids'])));
    }
    unset($g);
    return array_values(array_filter($groups, fn($g) => count($g['leads']) > 1));
}

} // function_exists('crmFindDuplicateLead')
