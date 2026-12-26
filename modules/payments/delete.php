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
require_once '../../includes/order_accounting.php';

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

    // Negative rows are customer-credit settlements, not deletable payments.
    if ((float)($payment['amount'] ?? 0) < 0) {
        $db->rollBack();
        $_SESSION['error_message'] = 'هذه دفعة تسوية رصيد مستحق للعميل (مبلغ سالب) ولا يمكن حذفها من هنا. احذف المصروف المرتبط بها من صفحة المصروفات وسيتم عكس التسوية.';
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
    
    // 5) Reverse accounting entries. No swallow: failure rolls the whole
    // deletion back via the outer catch and is shown to the user.
    delete_journal_entry_by_source($db, 'payments', $payment_id);
    
    // 6) Delete the payment itself
    $del_stmt = $db->prepare('DELETE FROM customer_payments WHERE id = ?');
    $del_stmt->execute([$payment_id]);

    // 7) Recompute order + invoice paid state without this payment.
    if (!empty($invoice_id)) {
        yaman_recompute_invoice_payment_state($db, (int)$invoice_id);

        // Re-sync the customer credit liability (2200): deleting an
        // overpayment reduces / removes the excess owed to the customer.
        $order_stmt = $db->prepare("SELECT order_id FROM customer_invoices WHERE id = ?");
        $order_stmt->execute([(int)$invoice_id]);
        $payment_order_id = (int)($order_stmt->fetchColumn() ?: 0);
        if ($payment_order_id > 0) {
            yaman_sync_order_credit_liability($db, $payment_order_id, (int)$_SESSION['user_id']);
        }
    }

    $db->commit();

    $_SESSION['success_message'] = 'تم حذف الدفعة وتحديث مبلغ الطلب المدفوع بنجاح';

} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $_SESSION['error_message'] = 'فشل في حذف الدفعة وتم التراجع عن الحذف: ' . $e->getMessage();
}

$redirect = $_GET['redirect'] ?? 'index.php';
header('Location: ' . $redirect);
exit();