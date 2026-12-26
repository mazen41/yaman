<?php
session_start();
// Ensure UTF-8 encoding
header('Content-Type: text/html; charset=utf-8');

// 1. Security: Redirect if not logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

// 2. Include Database Config + core accounting helper
require_once '../../config/database.php';
require_once '../../includes/order_accounting.php';
require_once '../../includes/order_payment_state.php';

// Settlement-link columns BEFORE the transaction (MySQL DDL commits).
yaman_ensure_expense_settlement_columns($db);

// 3. Validation: Check if request is valid
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['expense_id'])) {
    $_SESSION['error_message'] = 'طلب غير صالح.';
    header('Location: index.php');
    exit();
}

$expense_id = intval($_POST['expense_id']);

try {
    $db->beginTransaction();

    $stmt = $db->prepare("SELECT * FROM expenses WHERE id = ?");
    $stmt->execute([$expense_id]);
    $expense = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$expense) {
        throw new Exception('لم يتم العثور على المصروف المحدد/تم حذفه مسبقاً.');
    }

    $amount_to_refund = floatval($expense['amount']);
    $payment_method = $expense['payment_method'];
    $bank_account_id = $expense['bank_account_id'];
    $customer_id = $expense['customer_id'];
    $is_settlement = (int)($expense['is_customer_refund'] ?? 0) === 1;
    $refund_order_id = !empty($expense['refund_order_id']) ? (int)$expense['refund_order_id'] : null;

    // Settlement expenses moved money at creation (approved) regardless of a
    // later status flip, so their reversal is unconditional. Legacy/normal
    // expenses keep the old approved-only reversal.
    if ($is_settlement || $expense['status'] === 'approved') {

        // Return money to the source (bank row, or the الصندوق cash row).
        if ($payment_method === 'bank_transfer' && !empty($bank_account_id)) {
            $db->prepare("UPDATE bank_accounts SET current_balance = current_balance + ? WHERE id = ?")
               ->execute([$amount_to_refund, $bank_account_id]);
        } elseif ($payment_method === 'cash') {
            $db->prepare("UPDATE bank_accounts SET current_balance = current_balance + ? WHERE bank_name = 'الصندوق'")
               ->execute([$amount_to_refund]);
        }

        if ($is_settlement) {
            // Reverse the settlement on its OWN order (stored link — never
            // the latest-order guess): delete the negative settlement
            // payment row, delete the Dr2200 journal, recompute the order
            // paid state (credit owed comes back) and re-sync the 2200
            // credit liability.
            $settlement_payment_id = !empty($expense['settlement_payment_id'])
                ? (int)$expense['settlement_payment_id'] : null;
            if ($settlement_payment_id === null) {
                // Fallback link: recorder reference SETTLE-EXP-{expense_id}.
                $refStmt = $db->prepare(
                    "SELECT id FROM customer_payments WHERE reference_number = ? AND amount < 0 LIMIT 1"
                );
                $refStmt->execute(['SETTLE-EXP-' . $expense_id]);
                $found = $refStmt->fetchColumn();
                $settlement_payment_id = $found ? (int)$found : null;
            }
            if ($settlement_payment_id !== null) {
                $db->prepare("DELETE FROM customer_payments WHERE id = ? AND amount < 0")
                   ->execute([$settlement_payment_id]);
            }

            $db->prepare("DELETE FROM journal_entry_items WHERE entry_id IN
                    (SELECT id FROM journal_entries WHERE source_module = 'expenses' AND source_id = ?)")
               ->execute([$expense_id]);
            $db->prepare("DELETE FROM journal_entries WHERE source_module = 'expenses' AND source_id = ?")
               ->execute([$expense_id]);

            if ($refund_order_id !== null) {
                yaman_recompute_order_payment_state($db, $refund_order_id, false);
                yaman_sync_order_credit_liability(
                    $db, $refund_order_id, (int)$_SESSION['user_id']
                );
            }
        } else {
            // Legacy non-settlement expense carrying a customer_id (recorded
            // before refund_order_id existed): old behaviour restored
            // paid_amount on the customer's most recent order. Kept ONLY
            // for those legacy rows; settlement records never use it.
            if (!empty($customer_id)) {
                $db->prepare("
                    UPDATE customer_orders
                    SET paid_amount = paid_amount + ?
                    WHERE customer_id = ?
                    AND status NOT IN ('cancelled', 'returned')
                    ORDER BY id DESC
                    LIMIT 1
                ")->execute([$amount_to_refund, $customer_id]);
            }

            $db->prepare("DELETE FROM journal_entry_items WHERE entry_id IN
                    (SELECT id FROM journal_entries WHERE source_module = 'expenses' AND source_id = ?)")
               ->execute([$expense_id]);
            $db->prepare("DELETE FROM journal_entries WHERE source_module = 'expenses' AND source_id = ?")
               ->execute([$expense_id]);
        }
    }

    $db->prepare("DELETE FROM expenses WHERE id = ?")->execute([$expense_id]);

    $db->commit();

    $_SESSION['success_message'] = $is_settlement
        ? 'تم حذف تسوية رصيد العميل وإرجاع الرصيد المستحق على الطلب وإرجاع المبلغ للحساب بنجاح.'
        : 'تم حذف المصروف وإرجاع المبلغ للحساب بنجاح.';

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log("Expense Delete Error: " . $e->getMessage());
    $_SESSION['error_message'] = 'حدث خطأ أثناء الحذف: ' . $e->getMessage();
}

header('Location: index.php');
exit();
