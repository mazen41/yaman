<?php
// includes/customer_refund_save.php (P8) - the one place that pays a customer
// from a bank account. Everything happens in ONE transaction; any error
// rolls back all of it.
//
// Unified with the expense settlement path (slice 3): each allocation also
// writes a NEGATIVE customer_payments settlement row on that order (linked
// via customer_refund_allocations.settlement_payment_id), recomputes the
// order paid state (المتبقي moves, reaching 0 when fully settled) and syncs
// the 2200 credit liability. The payout journal stays ONE entry
// Dr2200 / Cr bank chart account, source ('customer_refund', refund_id) —
// so the per-allocation rows are written directly here instead of via
// yaman_record_customer_credit_settlement(), which would post its own
// Dr2200 journal per allocation and double-debit 2200.

require_once __DIR__ . '/accounting_functions.php';
require_once __DIR__ . '/account_helpers.php';
require_once __DIR__ . '/customer_refund_helpers.php';
require_once __DIR__ . '/order_accounting.php';
require_once __DIR__ . '/order_payment_state.php';

/**
 * Pays $amount to customer $customer_id from bank $bank_id.
 * Returns the new refund id. Throws Exception with an Arabic message on refusal.
 */
function crSavePayout(PDO $db, int $bank_id, int $customer_id, float $amount, string $note, int $user_id): int
{
    if ($amount <= 0) {
        throw new Exception('المبلغ يجب أن يكون أكبر من صفر.');
    }
    $amount = round($amount, 3);
    $isMysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $today = date('Y-m-d');

    // Settlement-link columns BEFORE the transaction (MySQL DDL commits).
    yaman_ensure_expense_settlement_columns($db);

    $db->beginTransaction();
    try {
        // 1) Lock the bank row and read its balance.
        $lock = $isMysql ? ' FOR UPDATE' : '';
        $st = $db->prepare("SELECT * FROM bank_accounts WHERE id = ?{$lock}");
        $st->execute([$bank_id]);
        $bank = $st->fetch(PDO::FETCH_ASSOC);
        if (!$bank) {
            throw new Exception('الحساب البنكي غير موجود.');
        }
        $bank_before = (float)$bank['current_balance'];

        // 2) Lock the owed orders of this customer and check the amount.
        //    Owed excludes allocations that already have a settlement row
        //    (their negative payment row already reduced paid_net).
        $owed = crOwedOrders($db, $customer_id, true);
        $total_owed = 0.0;
        foreach ($owed as $o) $total_owed += (float)$o['owed'];
        $total_owed = round($total_owed, 3);

        if ($total_owed <= CR_THRESHOLD) {
            throw new Exception('لا توجد مبالغ مستحقة لهذا العميل.');
        }
        if ($amount > $total_owed + 0.0005) {
            throw new Exception('المبلغ أكبر من المستحق للعميل (' . number_format($total_owed, 3) . ').');
        }
        if ($amount > $bank_before + 0.0005) {
            throw new Exception('الرصيد البنكي غير كافٍ. الرصيد ' . number_format($bank_before, 3) . '.');
        }

        // 3) Refund header (refund_number is unique, a second save with the same number fails).
        $refund_number = 'CR-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
        $st = $db->prepare("INSERT INTO customer_refunds
            (refund_number, customer_id, bank_account_id, amount, refund_date, note, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $st->execute([$refund_number, $customer_id, $bank_id, $amount, $today, $note, $user_id]);
        $refund_id = (int)$db->lastInsertId();

        // 4) Allocations, oldest order first; per allocation a negative
        //    settlement payment row + recompute + credit-liability sync.
        $alloc = crAllocate($owed, $amount);
        $sum_alloc = 0.0;
        $paymentColumns = yaman_oa_columns($db, 'customer_payments');
        $invoiceStatusGuard = yaman_oa_column_exists($db, 'customer_invoices', 'status')
            ? " AND COALESCE(status, '') <> 'cancelled'" : '';
        foreach ($alloc as $a) {
            $orderId = (int)$a['order_id'];
            $allocAmount = round((float)$a['amount'], 2);
            $st = $db->prepare("INSERT INTO customer_refund_allocations (refund_id, order_id, amount) VALUES (?, ?, ?)");
            $st->execute([$refund_id, $orderId, $a['amount']]);
            $allocationId = (int)$db->lastInsertId();
            $sum_alloc += $a['amount'];

            $invStmt = $db->prepare(
                "SELECT id FROM customer_invoices WHERE order_id = ?{$invoiceStatusGuard} ORDER BY id ASC LIMIT 1"
            );
            $invStmt->execute([$orderId]);
            $invoiceId = $invStmt->fetchColumn();
            if (!$invoiceId) {
                throw new Exception('لا توجد فاتورة غير ملغاة للطلب رقم ' . $orderId . ' لتسجيل التسوية عليها.');
            }

            $paymentData = [
                'payment_number' => 'SET-' . date('Ymd') . '-' . bin2hex(random_bytes(3)),
                'customer_id' => $customer_id,
                'invoice_id' => (int)$invoiceId,
                'amount' => -$allocAmount,
                'currency' => 'YER',
                // 'cash' avoids ENUM risk (same as the core recorder); the
                // money leg is the Dr2200/Cr bank journal below.
                'payment_method' => 'cash',
                'bank_account_id' => null,
                'customer_card_id' => null,
                'payment_date' => $today,
                'reference_number' => 'SETTLE-CR-' . $refund_id . '-' . $orderId,
                'notes' => 'تسوية رصيد مستحق للعميل - دفع مستحقات رقم ' . $refund_id . ' - طلب رقم ' . $orderId,
                'receipt_image_path' => null,
                'created_by' => $user_id,
                'added_by' => $user_id,
            ];
            $cols = [];
            $params = [];
            foreach ($paymentData as $col => $value) {
                if (in_array($col, $paymentColumns, true)) {
                    $cols[] = $col;
                    $params[] = $value;
                }
            }
            $db->prepare("INSERT INTO customer_payments (" . implode(',', $cols) . ") VALUES ("
                . implode(',', array_fill(0, count($cols), '?')) . ")")->execute($params);
            $settlementPaymentId = (int)$db->lastInsertId();

            $db->prepare("UPDATE customer_refund_allocations SET settlement_payment_id = ? WHERE id = ?")
               ->execute([$settlementPaymentId, $allocationId]);

            yaman_recompute_order_payment_state($db, $orderId, false);
            yaman_sync_order_credit_liability($db, $orderId, $user_id, $today);
        }
        if (abs($sum_alloc - $amount) > 0.0005) {
            throw new Exception('خطأ في توزيع المبلغ على الطلبات.');
        }

        // 5) Deduct from the bank, only if the balance still covers it.
        $bankColumns = yaman_oa_columns($db, 'bank_accounts');
        $updatedAt = in_array('updated_at', $bankColumns, true) ? ', updated_at = ?' : '';
        $st = $db->prepare("UPDATE bank_accounts SET current_balance = current_balance - ?{$updatedAt}
                            WHERE id = ? AND current_balance >= ?");
        $params = [$amount];
        if ($updatedAt !== '') $params[] = date('Y-m-d H:i:s');
        $params[] = $bank_id;
        $params[] = $amount;
        $st->execute($params);
        if ($st->rowCount() !== 1) {
            throw new Exception('الرصيد البنكي تغيّر ولم يعد كافياً. لم يتم الحفظ.');
        }
        $bank_after = round($bank_before - $amount, 3);

        // 6) Bank ledger row.
        $desc = 'دفع مستحقات عميل #' . $refund_id;
        $st = $db->prepare("INSERT INTO bank_account_transactions
            (account_id, transaction_type, amount, balance_before, balance_after, description, created_by)
            VALUES (?, 'withdrawal', ?, ?, ?, ?, ?)");
        $st->execute([$bank_id, $amount, $bank_before, $bank_after, $desc, $user_id]);
        $bank_tx_id = (int)$db->lastInsertId();

        // 7) Balanced journal entry: Dr 2200 (we owe less), Cr bank's chart
        //    account (linked chart_account_id, else 1202 — the existing
        //    resolveBankChartAccountId rule, probed here so it also works
        //    off MySQL). 2200 is ensured by the core helper.
        $acc_2200 = yaman_ensure_customer_due_account_id($db, $user_id);
        $bank_chart_id = !empty($bank['chart_account_id'])
            ? (int)$bank['chart_account_id']
            : yaman_resolve_account_id($db, null, '1202', 'asset');
        if (!$bank_chart_id) {
            throw new Exception('الحساب البنكي غير مرتبط بحساب محاسبي ولا يوجد حساب بنك 1202 في دليل الحسابات.');
        }
        $je_id = create_journal_entry(
            $db,
            $today,
            $desc,
            [
                ['account_id' => $acc_2200, 'type' => 'debit', 'amount' => $amount],
                ['account_id' => $bank_chart_id, 'type' => 'credit', 'amount' => $amount],
            ],
            'customer_refund',
            $refund_id,
            $user_id
        );

        // 8) Link the rows together.
        $db->prepare("UPDATE customer_refunds SET bank_transaction_id = ?, journal_entry_id = ? WHERE id = ?")
           ->execute([$bank_tx_id, $je_id, $refund_id]);

        $db->commit();
        return $refund_id;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
