<?php
/**
 * Open somebody's account, or hand it back.
 *
 * Both directions are POSTs with a token. A GET would mean a link in an email,
 * or an <img> on a page somebody is tricked into opening, could put a super
 * administrator inside another account without them touching anything — which
 * is the sort of thing that only has to work once.
 */
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();

$db = getDB();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(BASE_URL . '/modules/users/index.php');
}

$action = (string)($_POST['action'] ?? '');

if ($action === 'stop') {
    $r = impersonateStop($db);
    if (!$r['ok'] && str_contains($r['error'], 'sign in again')) {
        setFlash('error', $r['error']);
        redirect(BASE_URL . '/login.php');
    }
    setFlash($r['ok'] ? 'success' : 'error',
             $r['ok'] ? 'You are yourself again.' : $r['error']);
    redirect(BASE_URL . '/modules/users/index.php');
}

if ($action === 'start') {
    $targetId = (int)($_POST['user_id'] ?? 0);
    $r = impersonateStart($db, $targetId);
    if (!$r['ok']) {
        setFlash('error', $r['error']);
        redirect(BASE_URL . '/modules/users/index.php');
    }
    $who = authUser();
    setFlash('success', 'You are now in ' . ($who['name'] ?? 'that account')
           . '\'s account. Everything you do is recorded under your own name.');
    redirect(BASE_URL . '/index.php');
}

redirect(BASE_URL . '/modules/users/index.php');
