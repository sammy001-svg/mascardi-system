<?php
/**
 * Finance Income Report download: Excel or PDF (Income section alone).
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../workshop/_report_export_lib.php';
requireLogin();

$hasFinAccess = canAccess('reports')
    && (canAccess('invoices') || canAccess('quotations') || canAccess('lpo') || canAccess('expenses') || canAccess('payments'));

$allowed = $hasFinAccess ? ['income' => wkrCatalog()['income']] : [];
wkrHandleExport(BASE_URL . '/modules/finance/reports.php', $allowed, 'income');

