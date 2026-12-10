<?php
/**
 * The workshop floor board — retired, and kept as a signpost.
 *
 * This was a second dashboard for the workshop, sitting beside the first one in
 * the menu. Two dashboards for one room means two answers to "how is the
 * workshop doing" and a standing argument about which to believe, so the
 * workshop now has one: modules/workshop/index.php.
 *
 * Nothing was thrown away. The board's seven triage lists were each a window
 * onto a module that already has its own list page — job cards, parts requests,
 * bookings, inventory, faults — and the one thing it had that none of them has
 * is the sentence that tells you which of them to open. That is the dashboard's
 * "Needs attention" band now, built from the same counts, in the same order of
 * trouble. The full board is in the history at d46941f~1 if it is ever wanted
 * back.
 *
 * The file stays because the address is in people's bookmarks and in the
 * browser bars of the two screens on the wall, and a 404 teaches nobody where
 * the thing went.
 */

require_once __DIR__ . '/../../includes/functions.php';
requireLogin();

redirect(BASE_URL . '/modules/workshop/index.php');
