<?php
/**
 * A workshop report, downloaded: Excel or PDF.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_report_export_lib.php';
requireLogin();

$allowed = (canAccess('jobs') && canAccess('reports')) ? wkrAllowed() : [];
wkrHandleExport(BASE_URL . '/modules/workshop/reports.php', $allowed);
