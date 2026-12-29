<?php
/**
 * Who may open a printable document (invoice, quotation, inspection report).
 *
 * These pages used to answer anybody who had the address, signed in or not, so
 * changing the number at the end showed somebody else's invoice: their name,
 * phone, KRA PIN and what they paid. They now open for:
 *   · a member of staff who is signed in (as before), or
 *   · the customer the document belongs to, signed in to the client portal.
 * Anybody else is sent to sign in; a customer asking for a document that is not
 * theirs is told so, without anything about the document being shown.
 */

/**
 * @param callable $isTheirs fn(int $clientId): bool — whether the signed-in
 *                           customer owns this document.
 */
function docAccessGuard(callable $isTheirs): void
{
    if (function_exists('isLoggedIn') && isLoggedIn()) return;     // staff

    $client = $_SESSION['_client'] ?? null;
    if (is_array($client) && !empty($client['id'])) {
        if ($isTheirs((int)$client['id'])) return;
        http_response_code(403);
        exit('This document is not on your account.');
    }

    $back = urlencode($_SERVER['REQUEST_URI'] ?? '');
    header('Location: ' . BASE_URL . '/login.php' . ($back !== '' ? '?next=' . $back : ''));
    exit;
}
