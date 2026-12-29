<?php
/**
 * Leave the HR portal and return to the main system.
 *
 * Called exit.php rather than leave.php, as the other portals' are, because
 * hr/leave.php is the leave register.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_shell.php';
requireLogin();
hrpLeaveWorkspace();
redirect(BASE_URL . '/index.php');
