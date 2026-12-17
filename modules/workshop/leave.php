<?php
/**
 * Stepping out of the workshop, back into the rest of the system.
 *
 * Opening the workshop dashboard puts somebody in the workshop, and every page
 * they open after that wears the workshop's interface until they leave it here.
 * Leaving has to be a deliberate act and not a side effect of a click. That is
 * the whole point, because the old behaviour (out of the workshop the moment
 * the address stopped saying /modules/workshop/) is what made the first menu
 * click land on the office screen.
 *
 * It only changes which screen the person's own session wears, so a plain
 * link is enough and there is nothing here for a forged request to gain.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_shell.php';
requireLogin();

wkLeaveWorkspace();
redirect(BASE_URL . '/index.php');
