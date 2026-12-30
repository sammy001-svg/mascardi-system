<?php
/**
 * M-Pesa Daraja STK Push callback endpoint.
 * Safaricom posts JSON to this URL after the customer completes (or cancels) payment.
 *
 * This file must be publicly accessible via HTTPS.
 * Register the URL in Admin → Settings → mpesa_callback_url.
 */
require_once __DIR__ . '/../../includes/functions.php';

// Allow only POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

// Acknowledge immediately — Safaricom requires a quick 200 response
header('Content-Type: application/json');
echo json_encode(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

// Read and parse the callback payload
$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);

if (empty($data)) {
    error_log('M-Pesa callback: empty or invalid payload');
    exit;
}

try {
    $stkCallback = $data['Body']['stkCallback'] ?? [];
    $resultCode  = (int)($stkCallback['ResultCode'] ?? -1);
    $checkoutId  = $stkCallback['CheckoutRequestID'] ?? '';
    $merchantId  = $stkCallback['MerchantRequestID'] ?? '';

    // Log raw callback for auditing
    $db = getDB();
    $db->prepare("INSERT INTO mpesa_callbacks (checkout_request_id, merchant_request_id, result_code, payload, created_at)
                  VALUES (?, ?, ?, ?, NOW())")
       ->execute([$checkoutId, $merchantId, $resultCode, $raw]);

    if ($resultCode !== 0) {
        // Payment failed or was cancelled — update any pending STK push records
        $db->prepare("UPDATE payments SET status='failed', mpesa_result_desc=? WHERE mpesa_checkout_id=? AND status='pending'")
           ->execute([$stkCallback['ResultDesc'] ?? 'Failed', $checkoutId]);
        exit;
    }

    // Extract metadata items
    $items = $stkCallback['CallbackMetadata']['Item'] ?? [];
    $meta  = [];
    foreach ($items as $item) {
        $meta[$item['Name']] = $item['Value'] ?? null;
    }

    $amount    = (float)($meta['Amount']         ?? 0);
    $mpesaCode = (string)($meta['MpesaReceiptNumber'] ?? '');
    $phone     = (string)($meta['PhoneNumber']   ?? '');

    if (!$checkoutId || !$mpesaCode) {
        error_log('M-Pesa callback: missing CheckoutRequestID or MpesaReceiptNumber');
        exit;
    }

    // Find and update the pending payment
    $stmt = $db->prepare("SELECT * FROM payments WHERE mpesa_checkout_id = ? AND status = 'pending' LIMIT 1");
    $stmt->execute([$checkoutId]);
    $payment = $stmt->fetch();

    if (!$payment) {
        error_log("M-Pesa callback: no pending payment found for CheckoutRequestID {$checkoutId}");
        exit;
    }

    $db->beginTransaction();

    // Confirm the payment
    $db->prepare("UPDATE payments SET status='confirmed', mpesa_code=?, mpesa_phone=?, amount=?, confirmed_at=NOW(), updated_at=NOW()
                  WHERE id=?")
       ->execute([$mpesaCode, $phone, $amount, $payment['id']]);

    // Update invoice balance if linked. (The invoices table has no updated_at:
    // naming it here used to fail the whole transaction, so an M-Pesa payment
    // on an invoice was never confirmed.)
    $inv = null;
    if ($payment['invoice_id']) {
        $inv = $db->prepare("SELECT id, invoice_number, client_id, customer_name, customer_phone, total, amount_paid FROM invoices WHERE id=?");
        $inv->execute([$payment['invoice_id']]);
        $inv = $inv->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($inv) {
            $newPaid   = (float)$inv['amount_paid'] + $amount;
            $newStatus = $newPaid >= (float)$inv['total'] - 0.5 ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
            $db->prepare("UPDATE invoices SET amount_paid=?, status=? WHERE id=?")
               ->execute([$newPaid, $newStatus, $payment['invoice_id']]);
            $inv['amount_paid'] = $newPaid;
            // A prompt sent by staff carries no client: take it from the invoice,
            // so the payment shows on the client's account and receipts.
            if (empty($payment['client_id']) && !empty($inv['client_id'])) {
                $db->prepare("UPDATE payments SET client_id = ?, client_name = COALESCE(NULLIF(client_name,''), ?), client_phone = COALESCE(NULLIF(client_phone,''), ?) WHERE id = ?")
                   ->execute([(int)$inv['client_id'], $inv['customer_name'], $inv['customer_phone'], $payment['id']]);
                $payment['client_id'] = (int)$inv['client_id'];
            }
        }
    }

    // Audit log
    $db->prepare("INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                  VALUES (NULL, 'mpesa_payment', 'payments', ?, ?, ?)")
       ->execute([$payment['id'], "M-Pesa {$mpesaCode}: KES {$amount} from {$phone}", $_SERVER['REMOTE_ADDR'] ?? '']);

    $db->commit();

    // Paid in full: the car's booking becomes Paid & Collected. Never allowed
    // to get in the way of the payment itself, which is already saved.
    if ($inv) {
        try {
            require_once __DIR__ . '/../../includes/booking_status.php';
            bkSyncForInvoice($db, (int)$inv['id'], 'M-Pesa payment ' . $mpesaCode);
        } catch (\Throwable $e) { error_log('M-Pesa callback booking status: ' . $e->getMessage()); }
    }

    // Thank the client, on their channels, with the receipt; and tell the team.
    // After the reply to Safaricom has gone, so a slow mail server cannot make
    // them think the callback failed and send it again.
    require_once __DIR__ . '/../../includes/client_notify.php';
    cnDefer(static function () use ($db, $payment, $inv, $amount, $mpesaCode, $phone): void {
    try {
        require_once __DIR__ . '/../../includes/notifications.php';
        $what = $inv ? 'invoice ' . $inv['invoice_number'] : 'your account';
        if (!empty($payment['client_id'])) {
            $cl = $db->prepare("SELECT * FROM clients WHERE id = ?");
            $cl->execute([(int)$payment['client_id']]);
            if ($client = $cl->fetch(PDO::FETCH_ASSOC)) {
                $left = $inv ? max(0, (float)$inv['total'] - (float)$inv['amount_paid']) : 0;
                $first = trim(explode(' ', trim((string)$client['name']))[0] ?? '') ?: 'there';
                $chs = array_values(array_filter(['portal', 'email', 'sms'], static fn($c) => cnAutoOn($c)));
                if ($chs) {
                    cnSend($db, $client, 'Payment received — thank you',
                        "Dear {$first},\n\nWe have received your M-Pesa payment of KES " . number_format($amount) . " (M-Pesa {$mpesaCode}) for {$what}. Thank you."
                        . ($inv ? ($left > 0.5 ? "\n\nThe balance on the invoice is now KES " . number_format($left, 2) . '.' : "\n\nThe invoice is now fully paid.") : '')
                        . "\n\nKind regards,\n" . getSetting('company_name', 'Mascardi'),
                        $chs, ['event' => 'payment', 'sent_by' => null,
                               'link_url' => rtrim(BASE_URL, '/') . '/modules/payments/print.php?id=' . (int)$payment['id'], 'link_label' => 'View my receipt']);
                }
            }
        }
        notifyRoles(['admin', 'general_manager', 'finance_manager', 'finance_officer'], 'payment', 'M-Pesa payment received',
                    'KES ' . number_format($amount) . " from {$phone} for {$what} (M-Pesa {$mpesaCode}).",
                    rtrim(BASE_URL, '/') . '/modules/payments/view.php?id=' . (int)$payment['id']);
    } catch (Throwable $e) {
        error_log('M-Pesa callback (notify): ' . $e->getMessage());
    }
    });

} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('M-Pesa callback exception: ' . $e->getMessage());
}
