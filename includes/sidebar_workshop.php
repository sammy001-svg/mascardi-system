<?php
/**
 * The workshop manager's sidebar.
 *
 * This used to be a menu of its own — seven sections and some two dozen links,
 * a cut-down version of the general staff menu. It has been replaced by the
 * workshop's own menu, the nine things on the workshop's list, so that the
 * sidebar on a module page and the sidebar on the workshop dashboard are the
 * same sidebar rather than two that resemble each other.
 *
 * Included from sidebar.php, which is included from header.php inside
 * #appShell — exactly where the old .app-sidebar went, so nothing above or
 * below it has to know this happened.
 */
require_once __DIR__ . '/../modules/workshop/_shell.php';
wkSidebar();
