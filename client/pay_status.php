<?php
/**
 * Client portal: where an M-Pesa payment stands, while the page waits.
 *
 * GET ?checkout=ID → {status: pending|confirmed|failed|expired, message, receipt}
 *
 * Only the customer's own payment is answered. While it is pending, after the
 * first 40 seconds, M-Pesa is asked directly (at most every 20 seconds) so a
 * cancelled prompt or a wrong PIN shows as such without waiting for a callback
 * that may never come.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
require_once __DIR__ . '/../includes/mpesa.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!clientAuth()) { http_response_code(401); echo json_encode(['status' => 'error', 'message' => 'Please sign in again.']); exit; }

$db  = getDB();
$cid = (int)clientAuth()['id'];
$co  = (string)($_GET['checkout'] ?? '');
$p   = $co !== '' ? cpRow($db, "SELECT id, status, amount, mpesa_code, mpesa_result_desc, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age
                                   FROM payments WHERE mpesa_checkout_id = ? AND client_id = ? LIMIT 1", [$co, $cid]) : null;
if (!$p) { http_response_code(404); echo json_encode(['status' => 'error', 'message' => 'Payment not found.']); exit; }

if ($p['status'] === 'pending' && (int)$p['age'] >= 40) {
    $key = '_cp_pay_q_' . md5($co);
    if (time() - (int)($_SESSION[$key] ?? 0) >= 20) {
        $_SESSION[$key] = time();
        $q = mpesaStkQuery($co);
        $rc = $q['result_code'] ?? null;
        // 0 means paid: the callback will confirm it, so keep waiting. Anything
        // else that is a final answer (cancelled, wrong PIN, no money, timed
        // out) closes the payment so the page can say so.
        if ($q['success'] && $rc !== null && (string)$rc !== '0' && (string)$rc !== '') {
            $db->prepare("UPDATE payments SET status = 'failed', mpesa_result_desc = ? WHERE id = ? AND status = 'pending'")
               ->execute([mb_substr((string)$q['result_desc'] ?: 'Not completed', 0, 250), (int)$p['id']]);
            $p['status'] = 'failed'; $p['mpesa_result_desc'] = $q['result_desc'];
        }
    }
}

$out = ['status' => $p['status'], 'amount' => (float)$p['amount']];
if ($p['status'] === 'confirmed') {
    $out['message'] = 'Payment received: ' . cpMoney($p['amount']) . ($p['mpesa_code'] ? ' (M-Pesa ' . $p['mpesa_code'] . ')' : '') . '. Thank you!';
    $out['receipt'] = BASE_URL . '/modules/payments/print.php?id=' . (int)$p['id'];
} elseif ($p['status'] === 'failed') {
    $d = strtolower((string)$p['mpesa_result_desc']);
    $out['message'] = str_contains($d, 'cancel') ? 'The payment was cancelled on the phone.'
                    : (str_contains($d, 'insufficient') || str_contains($d, 'balance') ? 'The M-Pesa balance was not enough for this payment.'
                    : (str_contains($d, 'pin') || str_contains($d, 'initiator') ? 'The M-Pesa PIN was not accepted.'
                    : 'The payment did not go through' . ($p['mpesa_result_desc'] ? ': ' . $p['mpesa_result_desc'] : '') . '.'));
} elseif ((int)$p['age'] > 180) {
    $out['status']  = 'expired';
    $out['message'] = 'We have not heard back from M-Pesa. If you paid, it will show here shortly; if not, please try again.';
} else {
    $out['message'] = 'Waiting for you to enter your M-Pesa PIN…';
}
echo json_encode($out);
