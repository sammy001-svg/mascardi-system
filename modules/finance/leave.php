<?php
/** Leave the finance portal view and return to the main system menu. */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_shell.php';
requireLogin();
finLeaveWorkspace();
redirect(BASE_URL . '/index.php');

