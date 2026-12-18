<?php
/**
 * The workshop report moved into the workshop.
 *
 * This page used to be the workshop tab of the company reports: a mechanic
 * league table, jobs by weekday and priority, parts usage and overdue jobs,
 * under the company's own report navigation, with nothing to download but two
 * CSVs. It was also where the workshop menu's "Reports" pointed, so the
 * workshop manager opened their reports into a row of tabs for Financial,
 * Sales, CRM and the rest of a business that was not theirs.
 *
 * The workshop's reports are now modules/workshop/reports.php: VIP, PDI, MQC,
 * CS and workshop income, each downloadable as Excel or PDF. This address
 * forwards there, keeping the period it was asked for where the two agree,
 * so a bookmark or the company reports' Workshop tab still lands somewhere
 * useful. (The old page is in the repository history should any of its
 * figures be wanted again.)
 */
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();

$q = [];
switch ((string)($_GET['period'] ?? '')) {
    case 'last_month': $q = ['period' => 'last_month']; break;
    case 'this_year':  $q = ['period' => 'this_year'];  break;
    case 'custom':
        $q = ['period' => 'custom',
              'from'   => (string)($_GET['date_from'] ?? ''),
              'to'     => (string)($_GET['date_to'] ?? '')];
        break;
}
redirect(BASE_URL . '/modules/workshop/reports.php' . ($q ? '?' . http_build_query($q) : ''));
