<?php
/** Leave the Inventory portal and return to the main system. */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_shell.php';
requireLogin();
ivpLeaveWorkspace();
redirect(BASE_URL . '/index.php');
