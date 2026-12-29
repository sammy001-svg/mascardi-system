<?php
/**
 * The HR dashboard's figures.
 *
 * Everything the front door shows, read once: who works here and where, who
 * is in today and who is away, what leave is waiting for a decision, which
 * contracts, probations and papers are coming due, and where payroll stands.
 *
 * Dates come from the database (Nairobi time); PHP runs UTC here, so after
 * midnight date() would still say yesterday. Every query is guarded: a table
 * an install has not created yet reads as nothing rather than an error.
 */

if (!function_exists('hrpDashData')) {

/** KES 1.25M, KES 350K, KES 900. */
function hrpdShort(float $v): string
{
    $a = abs($v);
    if ($a >= 1e6) return 'KES ' . rtrim(rtrim(number_format($v / 1e6, 2), '0'), '.') . 'M';
    if ($a >= 1e3) return 'KES ' . rtrim(rtrim(number_format($v / 1e3, 1), '0'), '.') . 'K';
    return 'KES ' . number_format($v, 0);
}

/** 1.5, 2, 0.5: days without the trailing zeros. */
function hrpdDays(float $d): string
{
    return rtrim(rtrim(number_format($d, 1), '0'), '.');
}

/** "today", "tomorrow", "in 4 days", "2 days ago". */
function hrpdWhen(int $days): string
{
    if ($days === 0)  return 'today';
    if ($days === 1)  return 'tomorrow';
    if ($days === -1) return 'yesterday';
    return $days > 0 ? 'in ' . $days . ' days' : abs($days) . ' days ago';
}

/** Rows from a query, or [] when it cannot run. */
function hrpdRows(PDO $db, string $sql, array $args = []): array
{
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
}

/** One number from a query, or 0. */
function hrpdOne(PDO $db, string $sql, array $args = []): float
{
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        return (float)$st->fetchColumn();
    } catch (\Throwable $e) {
        return 0.0;
    }
}

function hrpLeaveTypeLabel(string $t): string
{
    return [
        'annual' => 'Annual', 'sick' => 'Sick', 'emergency' => 'Emergency', 'maternity' => 'Maternity',
        'paternity' => 'Paternity', 'unpaid' => 'Unpaid', 'study' => 'Study',
    ][$t] ?? ucwords(str_replace('_', ' ', $t));
}

function hrpDashData(PDO $db): array
{
    try { $now = new DateTimeImmutable((string)$db->query('SELECT NOW()')->fetchColumn()); }
    catch (\Throwable $e) { $now = new DateTimeImmutable('now'); }
    $today = $now->setTime(0, 0);
    $year  = (int)$today->format('Y');
    $month = (int)$today->format('n');

    /* ── The people ─────────────────────────────────────────────────────── */
    $all   = hrStaffDirectory($db, ['include_exited' => true]);
    $staff = array_filter($all, fn($s) => $s['emp_status'] !== 'exited');
    $head  = count($staff);
    $name  = fn(string $type, int $id, string $fallback = '') =>
                 $all[hrKey($type, $id)]['name'] ?? ($fallback !== '' ? $fallback : 'Former employee');
    $known = fn(string $type, int $id) => isset($all[hrKey($type, $id)]);

    $byType   = ['user' => 0, 'mechanic' => 0, 'driver' => 0];
    $byStatus = ['active' => 0, 'probation' => 0, 'suspended' => 0];
    $depts    = [];
    $noRecord = $noSalary = 0;
    $bill     = 0.0;
    $joiners  = [];
    $anniv    = [];
    foreach ($staff as $k => $s) {
        $byType[$s['staff_type']] = ($byType[$s['staff_type']] ?? 0) + 1;
        $byStatus[$s['emp_status']] = ($byStatus[$s['emp_status']] ?? 0) + 1;
        $d = $s['department'] !== '' ? $s['department'] : 'Unassigned';
        $depts[$d] = ($depts[$d] ?? 0) + 1;
        if (!$s['has_hr_record']) $noRecord++;
        if (!$s['salary'])        $noSalary++;
        $bill += (float)$s['gross'];

        if (!$s['hire_date']) continue;
        try { $h = new DateTimeImmutable((string)$s['hire_date']); } catch (\Throwable $e) { continue; }
        if ($h > $today) continue;
        $gap = $h->diff($today);
        if ((int)$gap->days <= 90) $joiners[] = $s + ['since' => (int)$gap->days];
        // The next work anniversary, and how many years it completes.
        $yrs  = (int)$gap->y;
        $next = $h->modify('+' . $yrs . ' years');
        if ($next < $today) { $yrs++; $next = $h->modify('+' . $yrs . ' years'); }
        $in = (int)$today->diff($next)->days;
        if ($yrs >= 1 && $in <= 30) $anniv[] = $s + ['years' => $yrs, 'in' => $in, 'on' => $next];
    }
    usort($joiners, fn($a, $b) => $a['since'] <=> $b['since']);
    usort($anniv, fn($a, $b) => $a['in'] <=> $b['in']);

    // Departments for the donut: five slices at most, the rest as "Other".
    arsort($depts);
    $deptRows = [];
    foreach ($depts as $lbl => $n) $deptRows[] = ['label' => (string)$lbl, 'n' => (int)$n];
    if (count($deptRows) > 5) {
        $rest = array_slice($deptRows, 4);
        $deptRows = array_slice($deptRows, 0, 4);
        $deptRows[] = ['label' => 'Other (' . count($rest) . ')', 'n' => array_sum(array_column($rest, 'n'))];
    }

    $exits12 = (int)hrpdOne($db, "SELECT COUNT(*) FROM hr_employees
                                  WHERE employment_status = 'exited' AND exit_date IS NOT NULL
                                    AND exit_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)");

    /* ── Today's register ───────────────────────────────────────────────── */
    $att = ['present' => 0, 'late' => 0, 'half_day' => 0, 'leave' => 0, 'absent' => 0];
    foreach (hrpdRows($db, "SELECT status, COUNT(*) n FROM attendance_records
                            WHERE attendance_date = CURDATE() GROUP BY status") as $r) {
        if (isset($att[$r['status']])) $att[$r['status']] = (int)$r['n'];
    }
    $marked    = array_sum($att);
    $notMarked = max(0, $head - $marked);
    $inToday   = $att['present'] + $att['late'] + $att['half_day'];
    $expected  = $marked - $att['leave'];
    $rate      = $expected > 0 ? (int)round($inToday / $expected * 100) : null;

    $absent = [];
    foreach (hrpdRows($db, "SELECT staff_type, staff_id, notes FROM attendance_records
                            WHERE attendance_date = CURDATE() AND status = 'absent' LIMIT 12") as $r) {
        $absent[] = ['name' => $name($r['staff_type'], (int)$r['staff_id']),
                     'key'  => $known($r['staff_type'], (int)$r['staff_id']) ? hrKey($r['staff_type'], (int)$r['staff_id']) : '',
                     'note' => trim((string)($r['notes'] ?? ''))];
    }

    /* ── The last fortnight ─────────────────────────────────────────────── */
    $trend = ['labels' => [], 'dates' => [], 'present' => [], 'late' => [], 'half_day' => [], 'leave' => [], 'absent' => [], 'total' => 0];
    $ix = [];
    for ($i = 13; $i >= 0; $i--) {
        $d = $today->modify('-' . $i . ' days');
        $ix[$d->format('Y-m-d')] = 13 - $i;
        $trend['labels'][] = $d->format('D j');
        $trend['dates'][]  = $d->format('j M');
        foreach (['present', 'late', 'half_day', 'leave', 'absent'] as $st) $trend[$st][] = 0;
    }
    foreach (hrpdRows($db, "SELECT attendance_date d, status, COUNT(*) n FROM attendance_records
                            WHERE attendance_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 13 DAY) AND CURDATE()
                            GROUP BY attendance_date, status") as $r) {
        $at = $ix[substr((string)$r['d'], 0, 10)] ?? null;
        if ($at === null || !isset($trend[$r['status']]) || !is_array($trend[$r['status']])) continue;
        $trend[$r['status']][$at] = (int)$r['n'];
        $trend['total'] += (int)$r['n'];
    }

    /* ── Leave ──────────────────────────────────────────────────────────── */
    $pending = hrpdRows($db, "SELECT id, staff_type, staff_id, user_name, leave_type, start_date, end_date, days_count,
                                     DATEDIFF(start_date, CURDATE()) AS starts_in
                              FROM leave_requests WHERE status = 'pending'
                              ORDER BY start_date ASC LIMIT 6");
    $pendingN      = (int)hrpdOne($db, "SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'");
    $pendingUrgent = (int)hrpdOne($db, "SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'
                                        AND start_date <= DATE_ADD(CURDATE(), INTERVAL 3 DAY)");

    $awayToday = hrpdRows($db, "SELECT staff_type, staff_id, user_name, leave_type, start_date, end_date,
                                       DATEDIFF(end_date, CURDATE()) AS left_days
                                FROM leave_requests
                                WHERE status = 'approved' AND CURDATE() BETWEEN start_date AND end_date
                                ORDER BY end_date ASC LIMIT 8");
    $awayN = (int)hrpdOne($db, "SELECT COUNT(*) FROM leave_requests
                                WHERE status = 'approved' AND CURDATE() BETWEEN start_date AND end_date");
    $soon  = hrpdRows($db, "SELECT staff_type, staff_id, user_name, leave_type, start_date, end_date, days_count,
                                   DATEDIFF(start_date, CURDATE()) AS starts_in
                            FROM leave_requests
                            WHERE status = 'approved' AND start_date > CURDATE()
                              AND start_date <= DATE_ADD(CURDATE(), INTERVAL 14 DAY)
                            ORDER BY start_date ASC LIMIT 4");

    $taken = [];
    foreach (hrpdRows($db, "SELECT leave_type, SUM(days_count) d FROM leave_requests
                            WHERE status = 'approved' AND YEAR(start_date) = YEAR(CURDATE())
                            GROUP BY leave_type ORDER BY d DESC") as $r) {
        $taken[] = ['label' => hrpLeaveTypeLabel((string)$r['leave_type']), 'd' => (float)$r['d']];
    }

    /* ── Contracts, probations, papers ──────────────────────────────────── */
    $renew = [];
    $cnt   = ['contractEnded' => 0, 'contractSoon' => 0, 'probOver' => 0, 'probSoon' => 0,
              'docsExpired' => 0, 'docsSoon' => 0];
    foreach (hrpdRows($db, "SELECT staff_type, staff_id, contract_end, probation_end, employment_status,
                                   DATEDIFF(contract_end, CURDATE())  AS c_days,
                                   DATEDIFF(probation_end, CURDATE()) AS p_days
                            FROM hr_employees
                            WHERE employment_status <> 'exited'
                              AND ((contract_end IS NOT NULL AND contract_end <= DATE_ADD(CURDATE(), INTERVAL 45 DAY))
                                OR (employment_status = 'probation' AND probation_end IS NOT NULL
                                    AND probation_end <= DATE_ADD(CURDATE(), INTERVAL 45 DAY)))") as $r) {
        $t = (string)$r['staff_type']; $id = (int)$r['staff_id'];
        if (!$known($t, $id)) continue;
        $who = ['name' => $name($t, $id), 'key' => hrKey($t, $id)];
        if ($r['contract_end'] !== null && $r['c_days'] !== null && (int)$r['c_days'] <= 45) {
            $dd = (int)$r['c_days'];
            if ($dd < 0) $cnt['contractEnded']++; elseif ($dd <= 30) $cnt['contractSoon']++;
            $renew[] = $who + ['kind' => 'contract', 'what' => 'Contract ends', 'icon' => 'fa-file-signature',
                               'date' => (string)$r['contract_end'], 'days' => $dd];
        }
        if ($r['employment_status'] === 'probation' && $r['probation_end'] !== null && $r['p_days'] !== null) {
            $dd = (int)$r['p_days'];
            if ($dd < 0) $cnt['probOver']++; elseif ($dd <= 30) $cnt['probSoon']++;
            $renew[] = $who + ['kind' => 'probation', 'what' => 'Probation review', 'icon' => 'fa-user-clock',
                               'date' => (string)$r['probation_end'], 'days' => $dd];
        }
    }
    // The same windows the Documents page and the menu badge count in.
    $cnt['docsExpired'] = (int)hrpdOne($db, "SELECT COUNT(*) FROM hr_documents
                                             WHERE expiry_date IS NOT NULL AND expiry_date < CURDATE()");
    $cnt['docsSoon']    = (int)hrpdOne($db, "SELECT COUNT(*) FROM hr_documents
                                             WHERE expiry_date IS NOT NULL
                                               AND expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)");
    foreach (hrpdRows($db, "SELECT staff_type, staff_id, title, doc_type, expiry_date,
                                   DATEDIFF(expiry_date, CURDATE()) AS d
                            FROM hr_documents
                            WHERE expiry_date IS NOT NULL AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 60 DAY)
                            ORDER BY expiry_date ASC LIMIT 10") as $r) {
        $t = (string)$r['staff_type']; $id = (int)$r['staff_id'];
        $renew[] = ['name' => $name($t, $id), 'key' => $known($t, $id) ? hrKey($t, $id) : '',
                    'kind' => 'document',
                    'what' => (string)($r['title'] ?: (hrDocumentTypes()[$r['doc_type']] ?? 'Document')),
                    'icon' => 'fa-file-contract', 'date' => (string)$r['expiry_date'], 'days' => (int)$r['d']];
    }
    usort($renew, fn($a, $b) => $a['days'] <=> $b['days']);
    $renew = array_slice($renew, 0, 7);

    /* ── Payroll ────────────────────────────────────────────────────────── */
    $runs = array_reverse(hrpdRows($db, "SELECT id, run_number, period_year, period_month, status,
                                                total_gross, total_deductions, total_net, paid_at
                                         FROM payroll_runs
                                         ORDER BY period_year DESC, period_month DESC LIMIT 6"));
    $thisRun = null;
    foreach ($runs as $r) {
        if ((int)$r['period_year'] === $year && (int)$r['period_month'] === $month) $thisRun = $r;
    }
    if (!$thisRun) {
        $thisRun = hrpdRows($db, "SELECT id, run_number, period_year, period_month, status,
                                         total_gross, total_deductions, total_net, paid_at
                                  FROM payroll_runs WHERE period_year = ? AND period_month = ? LIMIT 1",
                            [$year, $month])[0] ?? null;
    }
    $unpaid = (int)hrpdOne($db, "SELECT COUNT(*) FROM payroll_runs WHERE status IN ('draft','approved')");
    $drafts = (int)hrpdOne($db, "SELECT COUNT(*) FROM payroll_runs WHERE status = 'draft'");

    /* ── Biometric ──────────────────────────────────────────────────────── */
    $zkPending  = (int)hrpdOne($db, "SELECT COUNT(*) FROM zk_devices WHERE status = 'pending'");
    $zkUnlinked = (int)hrpdOne($db, "SELECT COUNT(DISTINCT device_pin) FROM zk_punches WHERE staff_id IS NULL");

    return [
        'now' => $now, 'today' => $today, 'year' => $year, 'month' => $month,
        'head' => $head, 'byType' => $byType, 'byStatus' => $byStatus, 'depts' => $deptRows,
        'noRecord' => $noRecord, 'noSalary' => $noSalary, 'bill' => $bill,
        'joiners' => array_slice($joiners, 0, 5), 'joined90' => count($joiners),
        'anniv' => array_slice($anniv, 0, 4), 'exits12' => $exits12,
        'att' => $att, 'marked' => $marked, 'notMarked' => $notMarked, 'inToday' => $inToday,
        'rate' => $rate, 'absent' => $absent, 'trend' => $trend,
        'pending' => $pending, 'pendingN' => $pendingN, 'pendingUrgent' => $pendingUrgent,
        'awayToday' => $awayToday, 'awayN' => $awayN, 'soon' => $soon, 'taken' => $taken,
        'renew' => $renew, 'cnt' => $cnt,
        'runs' => $runs, 'thisRun' => $thisRun, 'unpaid' => $unpaid, 'drafts' => $drafts,
        'zkPending' => $zkPending, 'zkUnlinked' => $zkUnlinked,
        'known' => $known,
    ];
}

} // function_exists('hrpDashData')
