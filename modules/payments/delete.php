<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/check_permissions.php';
require_once '../../includes/accounting_functions.php';
require_once '../../includes/order_payment_state.php';

// Enforce permission: only users with payments_edit can delete
if (!hasPermission($_SESSION['user_id'], 'payments', 'edit')) {
    $_SESSION['error_message'] = 'ليس لديك صلاحية لحذف المدفوعات';
    header('Location: index.php');
    exit();
}

$payment_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($payment_id <= 0) {
    header('Location: index.php');
    exit();
}

try {
    $db->beginTransaction();

    // Load payment row
    $stmt = $db->prepare("SELECT * FROM customer_payments WHERE id = ? FOR UPDATE");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        $db->rollBack();
        $_SESSION['error_message'] = 'الدفعة غير موجودة';
        header('Location: index.php');
        exit();
    }

    $invoice_id      = $payment['invoice_id'] ?? null;
    $bank_account_id = $payment['payment_method'] === 'transfer' ? ($payment['bank_account_id'] ?? null) : null;
    $amount          = (float)($payment['amount'] ?? 0);

    // Paid state is recomputed after the payment row is deleted (below),
    // from total - SUM(payments). The old GREATEST(0,...) decrement and the
    // status comparison against customer_invoices.total_amount are gone.

    // 4) Reverse bank account balance for transfer
    if (!empty($bank_account_id) && $amount > 0) {
        $bank_stmt = $db->prepare('UPDATE bank_accounts SET current_balance = COALESCE(current_balance,0) - ? WHERE id = ?');
        $bank_stmt->execute([$amount, $bank_account_id]);
    }
    
    // 5) Reverse accounting entries
    // Safely delete the associated journal entry.
    // This will not stop the payment deletion if the accounting part fails.
    try {
        delete_journal_entry_by_source($db, 'payments', $payment_id);
    } catch (Exception $acc_e) {
        error_log("Accounting cleanup failed for deleted Payment ID $payment_id: " . $acc_e->getMessage());
    }
    
    // 6) Delete the payment itself
    $del_stmt = $db->prepare('DELETE FROM customer_payments WHERE id = ?');
    $del_stmt->execute([$payment_id]);

    // 7) Recompute order + invoice paid state without this payment.
    if (!empty($invoice_id)) {
        yaman_recompute_invoice_payment_state($db, (int)$invoice_id);
    }

    $db->commit();

    $_SESSION['success_message'] = 'تم حذف الدفعة وتحديث مبلغ الطلب المدفوع بنجاح';

} catch (PDOException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $_SESSION['error_message'] = 'فشل في حذف الدفعة: ' . $e->getMessage();
}

$redirect = $_GET['redirect'] ?? 'index.php';
header('Location: ' . $redirect);
exit();