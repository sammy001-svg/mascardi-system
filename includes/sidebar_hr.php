<?php
/**
 * The HR portal's sidebar, worn by the HR manager on every page and by an
 * administrator who has stepped into the portal.
 *
 * The menu itself lives in modules/hr/_shell.php (hrpSidebar). The live chat
 * and mail counts come from the same pollers the Sales & CRM menu uses: they
 * only fill in the badges that are on the page.
 */
require_once __DIR__ . '/../modules/hr/_shell.php';
require_once __DIR__ . '/../modules/crm/_shell.php';
hrpSidebar();
crmSidebarPollers();
