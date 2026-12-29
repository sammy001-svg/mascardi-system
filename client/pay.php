<?php
/**
 * Client portal: pay an invoice by M-Pesa.
 *
 * The customer picks an invoice of theirs, an amount (up to what is left on
 * it) and the phone to charge; this sends the M-Pesa prompt (STK push) to that
 * phone and records the payment as pending. Safaricom then calls
 * modules/payments/mpesa_callback.php, which confirms the payment, puts it on
 * the invoice and tells the customer. client/pay_status.php is what the page
 * asks while it waits.
 *
 * POST: csrf_token, invoice_id, amount, phone. Answers JSON.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
require_once __DIR__ . '/../includes/mpesa.php';

header('Content-Type: application/json; charset=utf-8');
$fail = static function (string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
};

if (!clientAuth()) $fail('Please sign in again.', 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail('Not allowed.', 405);
if (!hash_equals(csrfToken(), (string)($_POST['csrf_token'] ?? ''))) $fail('Your session has expired. Please refresh the page and try again.', 419);
if (!cpMpesaReady()) $fail('Paying online is not available right now. Please pay at our office or call us.');

$db  = getDB();
$cid = (int)clientAuth()['id'];
$client = cpClient($db, $cid);

// One prompt at a time: a second tap while the first is on the phone would
// charge twice if both were approved.
$last = (int)($_SESSION['_cp_pay_last'] ?? 0);
if (time() - $last < 30) $fail('A payment prompt was just sent. Please check your phone, or wait a moment before trying again.', 429);

$inv = cpRow($db, "SELECT * FROM invoices WHERE id = ? AND client_id = ? AND status IN ('unpaid','partial')", [(int)($_POST['invoice_id'] ?? 0), $cid]);
if (!$inv) $fail('That invoice is not open for payment.');
$left = cpInvoiceLeft($db, $inv);
if ($left < 1) $fail('That invoice is already paid. Thank you!');

$pending = (int)cpVal($db, "SELECT COUNT(*) FROM payments WHERE invoice_id = ? AND status = 'pending' AND created_at > NOW() - INTERVAL 3 MINUTE", [(int)$inv['id']], 0);
if ($pending) $fail('A payment for this invoice is already waiting on a phone. Please complete it there, or try again in a few minutes.', 429);

$amount = (int)ceil((float)($_POST['amount'] ?? 0));
if ($amount < 1) $fail('Enter the amount to pay.');
if ($amount > (int)ceil($left)) $fail('That is more than is left on this invoice (' . cpMoney($left) . ').');
if ($amount > 250000) $fail('M-Pesa takes up to KES 250,000 at a time. Please pay in parts.');

$phone = cpMpesaPhone((string)($_POST['phone'] ?? ''));
if ($phone === '') $fail('Enter a Safaricom number, like 0712 345 678.');

$_SESSION['_cp_pay_last'] = time();
$push = mpesaStkPush($phone, $amount, (string)$inv['invoice_number'], 'Inv ' . $inv['invoice_number']);
if (!$push['success']) {
    error_log('client portal pay: ' . $push['error']);
    unset($_SESSION['_cp_pay_last']);
    $fail('We could not reach M-Pesa just now. Please try again in a minute.', 502);
}

try {
    $payNumber = nextNumber('payments', 'payment_number', getSetting('payment_prefix', 'PAY'));
    $db->prepare("INSERT INTO payments (payment_number, payment_date, client_id, client_name, client_phone, invoice_id, description, amount,
                                        payment_method, status, mpesa_checkout_id, mpesa_phone, created_at)
                  VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, 'mpesa', 'pending', ?, ?, NOW())")
       ->execute([$payNumber, $cid, (string)$client['name'], (string)$client['phone'], (int)$inv['id'],
                  'Paid online from the client portal', $amount, $push['checkout_request_id'], $phone]);
    logActivity('mpesa_stk_push', 'payments', (int)$db->lastInsertId(),
                'Client portal: M-Pesa prompt for invoice ' . $inv['invoice_number'] . ', KES ' . number_format($amount) . ', client #' . $cid);
} catch (\Throwable $e) {
    error_log('client portal pay record: ' . $e->getMessage());
    $fail('The prompt was sent, but we could not record it. Please call us before paying.', 500);
}

echo json_encode([
    'success'  => true,
    'checkout' => $push['checkout_request_id'],
    'message'  => 'Check your phone (' . substr($phone, 0, 6) . '•••' . substr($phone, -3) . ') and enter your M-Pesa PIN to pay ' . cpMoney($amount) . '.',
]);
