<?php
/**
 * Order / invoice paid-state: ONE place that decides paid, remaining and status.
 *
 * Source of truth (never the cached fields):
 *   total     = customer_orders.final_amount (the total the order page shows:
 *               subtotal - damaged - coupon/automatic discount - additional
 *               discount + shipping). For an invoice with no order, its own
 *               customer_invoices.total_amount.
 *   paid      = SUM(customer_payments.amount) over the order's invoices,
 *               plus the legacy order_payments / payments rows for the same
 *               order/invoice when those tables exist.
 *   remaining = total - paid. NEGATIVE IS ALLOWED: it is money owed back to
 *               the customer (customer credit), never clamped to zero.
 *   state     = 'paid'           remaining == 0
 *               'partially_paid' paid > 0 and remaining > 0
 *               'pending'        paid == 0 and remaining > 0
 *               'credit'         remaining < 0 (owed back to the customer)
 *
 * Stored caches updated by the recompute functions, and nothing else:
 *   customer_orders.paid_amount
 *   customer_invoices.paid_amount / remaining_amount / status
 * (plus, only when $sync_invoice_total is true, the invoice total cache
 *  total_amount/tax_amount/amount/discount_amount, mirroring how the invoice
 *  is created in includes/auto_generate_helpers.php: total = final_amount,
 *  tax = 0.)
 *
 * Cancelled orders and cancelled invoices are never touched and never
 * resurrected. An 'overdue' invoice that still has money remaining stays
 * 'overdue' (that is a due-date state, not a payment state).
 *
 * Status vocabulary: the codebase uses pending / paid / partially_paid /
 * cancelled / overdue (modules/customers/edit_invoice.php allowed list).
 * There is no existing credit value. If customer_invoices.status is a
 * VARCHAR/TEXT (or an ENUM that already contains 'credit'), the credit state
 * is stored as 'credit'. If it is an ENUM without 'credit', storing it would
 * fail/truncate, so the least-wrong existing value 'partially_paid' is stored
 * and the negative remaining_amount is the credit signal; every label and
 * picker in the patched pages derives from remaining, so it still reads as
 * owed-to-customer and is never offered for payment. To store 'credit'
 * properly on such a database run once:
 *   ALTER TABLE customer_invoices MODIFY status
 *     ENUM('pending','paid','partially_paid','cancelled','overdue','credit')
 *     NOT NULL DEFAULT 'pending';
 * (adjust the ENUM list to the column's current definition first).
 */

if (!function_exists('yaman_payment_state')) {

function yaman_payment_state(float $total, float $paid): array
{
    $total = round($total, 2);
    $paid = round($paid, 2);
    $remaining = round($total - $paid, 2);
    if (abs($remaining) <= 0.01) {
        $remaining = 0.0;
        $state = 'paid';
    } elseif ($remaining < 0) {
        $state = 'credit';
    } elseif ($paid > 0.01) {
        $state = 'partially_paid';
    } else {
        $state = 'pending';
    }
    return ['total' => $total, 'paid' => $paid, 'remaining' => $remaining, 'state' => $state];
}

function yaman_payment_state_label(string $state): string
{
    $labels = [
        'paid' => 'مدفوعة',
        'partially_paid' => 'مدفوعة جزئياً',
        'pending' => 'غير مدفوعة',
        'unpaid' => 'غير مدفوعة',
        'credit' => 'رصيد مستحق للعميل',
        'overdue' => 'متأخرة',
        'cancelled' => 'ملغاة',
    ];
    return $labels[$state] ?? $state;
}

/** Can the status column store 'credit'? Probed once per request. */
function yaman_invoice_status_can_store_credit(PDO $db): bool
{
    static $can = null;
    if ($can !== null) {
        return $can;
    }
    $can = true;
    try {
        $row = $db->query("SHOW COLUMNS FROM customer_invoices LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if ($row && isset($row['Type'])) {
            $type = strtolower((string)$row['Type']);
            if (strpos($type, 'enum(') === 0 && strpos($type, "'credit'") === false) {
                $can = false;
            }
        }
    } catch (Throwable $e) {
        // Non-MySQL (tests) or no permission to inspect: assume it can.
        $can = true;
    }
    return $can;
}

/** Map a derived state to the value actually stored in customer_invoices.status. */
function yaman_invoice_status_value(PDO $db, string $state, ?string $current_status = null): string
{
    if ($current_status === 'overdue' && ($state === 'pending' || $state === 'partially_paid')) {
        return 'overdue';
    }
    if ($state === 'credit' && !yaman_invoice_status_can_store_credit($db)) {
        return 'partially_paid'; // negative remaining_amount carries the credit signal
    }
    return $state;
}

function yaman_legacy_sum(PDO $db, string $sql, array $params): float
{
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return (float)($stmt->fetchColumn() ?? 0);
    } catch (Throwable $e) {
        return 0.0; // legacy table does not exist in this database
    }
}

/** Paid for one invoice, from the payments tables. */
function yaman_invoice_paid_from_payments(PDO $db, int $invoice_id): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM customer_payments WHERE invoice_id = ?");
    $stmt->execute([$invoice_id]);
    $paid = (float)($stmt->fetchColumn() ?? 0);
    $paid += yaman_legacy_sum($db, "SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id = ?", [$invoice_id]);
    return round($paid, 2);
}

/**
 * Read-only snapshot: expected values from source vs what is stored.
 * Returns null when the order does not exist.
 */
function yaman_order_payment_snapshot(PDO $db, int $order_id): ?array
{
    $stmt = $db->prepare("SELECT * FROM customer_orders WHERE id = ?");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return null;
    }

    $inv_stmt = $db->prepare("SELECT * FROM customer_invoices WHERE order_id = ? ORDER BY id ASC");
    $inv_stmt->execute([$order_id]);
    $invoices = $inv_stmt->fetchAll(PDO::FETCH_ASSOC);

    $order_cancelled = in_array(strtolower((string)($order['status'] ?? '')), ['cancelled', 'canceled'], true);
    $total = round((float)($order['final_amount'] ?? 0), 2);

    // Legacy order-level payments (modules/orders/add_payment.php) have no invoice.
    $legacy_order_paid = yaman_legacy_sum(
        $db,
        "SELECT COALESCE(SUM(amount),0) FROM order_payments WHERE order_id = ?",
        [$order_id]
    );

    $active = [];
    foreach ($invoices as $inv) {
        if (strtolower((string)($inv['status'] ?? '')) !== 'cancelled') {
            $active[] = $inv;
        }
    }

    // Allocate the order total across active invoices (normally exactly one).
    $allocations = [];
    if (count($active) === 1) {
        $allocations[(int)$active[0]['id']] = $total;
    } elseif (count($active) > 1) {
        $stored_sum = 0.0;
        foreach ($active as $inv) {
            $stored_sum += (float)($inv['total_amount'] ?? 0);
        }
        $allocated_so_far = 0.0;
        foreach ($active as $i => $inv) {
            if ($i === count($active) - 1) {
                $alloc = round($total - $allocated_so_far, 2);
            } elseif ($stored_sum > 0.01) {
                $alloc = round($total * ((float)$inv['total_amount'] / $stored_sum), 2);
            } else {
                $alloc = round($total / count($active), 2);
            }
            $allocations[(int)$inv['id']] = $alloc;
            $allocated_so_far = round($allocated_so_far + $alloc, 2);
        }
    }

    $paid = $legacy_order_paid;
    $invoice_rows = [];
    $first_active_id = $active ? (int)$active[0]['id'] : null;
    foreach ($invoices as $inv) {
        $inv_id = (int)$inv['id'];
        $is_cancelled = strtolower((string)($inv['status'] ?? '')) === 'cancelled';
        $inv_paid = $is_cancelled ? 0.0 : yaman_invoice_paid_from_payments($db, $inv_id);
        if (!$is_cancelled && $inv_id === $first_active_id) {
            $inv_paid = round($inv_paid + $legacy_order_paid, 2);
        }
        if (!$is_cancelled) {
            $paid = round($paid + yaman_invoice_paid_from_payments($db, $inv_id), 2);
        }
        $alloc_total = $allocations[$inv_id] ?? round((float)($inv['total_amount'] ?? 0), 2);
        $inv_state = yaman_payment_state($alloc_total, $inv_paid);
        $expected_status = $is_cancelled
            ? (string)$inv['status']
            : yaman_invoice_status_value($db, $inv_state['state'], (string)($inv['status'] ?? ''));
        $invoice_rows[] = [
            'invoice' => $inv,
            'cancelled' => $is_cancelled,
            'allocated_total' => $alloc_total,
            'expected_paid' => $inv_paid,
            'expected_remaining' => $inv_state['remaining'],
            'expected_state' => $inv_state['state'],
            'expected_status' => $expected_status,
            'stored_paid' => round((float)($inv['paid_amount'] ?? 0), 2),
            'stored_remaining' => round((float)($inv['remaining_amount'] ?? 0), 2),
            'stored_status' => (string)($inv['status'] ?? ''),
            'stored_total' => round((float)($inv['total_amount'] ?? 0), 2),
            'total_mismatch' => !$is_cancelled && abs(round((float)($inv['total_amount'] ?? 0), 2) - $alloc_total) > 0.01,
        ];
    }

    $state = yaman_payment_state($total, $paid);
    $stored_order_paid = round((float)($order['paid_amount'] ?? 0), 2);

    $changes = [];
    if (!$order_cancelled) {
        if (abs($stored_order_paid - $paid) > 0.01) {
            $changes[] = "customer_orders.paid_amount: {$stored_order_paid} -> {$paid}";
        }
        foreach ($invoice_rows as $r) {
            if ($r['cancelled']) {
                continue;
            }
            $inv_id = (int)$r['invoice']['id'];
            if (abs($r['stored_paid'] - $r['expected_paid']) > 0.01) {
                $changes[] = "invoice #{$inv_id} paid_amount: {$r['stored_paid']} -> {$r['expected_paid']}";
            }
            if (abs($r['stored_remaining'] - $r['expected_remaining']) > 0.01) {
                $changes[] = "invoice #{$inv_id} remaining_amount: {$r['stored_remaining']} -> {$r['expected_remaining']}";
            }
            if ($r['stored_status'] !== $r['expected_status']) {
                $changes[] = "invoice #{$inv_id} status: {$r['stored_status']} -> {$r['expected_status']}";
            }
        }
    }

    return [
        'order' => $order,
        'order_id' => $order_id,
        'order_number' => $order['order_number'] ?? $order_id,
        'cancelled' => $order_cancelled,
        'total' => $total,
        'paid' => $paid,
        'remaining' => $state['remaining'],
        'state' => $state['state'],
        'stored_order_paid' => $stored_order_paid,
        'invoices' => $invoice_rows,
        'has_invoice' => count($invoices) > 0,
        'changes' => $changes,
        'wrong' => !$order_cancelled && count($changes) > 0,
    ];
}

/**
 * Recompute and store the paid state for one order. Call inside the caller's
 * transaction when there is one. Returns the snapshot after the update
 * (or the pre-update snapshot with 'skipped' => 'cancelled').
 */
function yaman_recompute_order_payment_state(PDO $db, int $order_id, bool $sync_invoice_total = false): ?array
{
    $snap = yaman_order_payment_snapshot($db, $order_id);
    if ($snap === null) {
        return null;
    }
    if ($snap['cancelled']) {
        $snap['skipped'] = 'cancelled';
        return $snap;
    }

    $db->prepare("UPDATE customer_orders SET paid_amount = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
       ->execute([$snap['paid'], $order_id]);

    foreach ($snap['invoices'] as $r) {
        if ($r['cancelled']) {
            continue;
        }
        $inv_id = (int)$r['invoice']['id'];
        if ($sync_invoice_total) {
            $order = $snap['order'];
            $amount = isset($order['subtotal_amount']) ? (float)$order['subtotal_amount'] : $r['allocated_total'];
            $discount = isset($order['discount_amount']) ? (float)$order['discount_amount'] : 0.0;
            try {
                $db->prepare(
                    "UPDATE customer_invoices
                     SET amount = ?, discount_amount = ?, tax_amount = 0, total_amount = ?,
                         paid_amount = ?, remaining_amount = ?, status = ?, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([$amount, $discount, $r['allocated_total'], $r['expected_paid'],
                            $r['expected_remaining'], $r['expected_status'], $inv_id]);
            } catch (Throwable $e) {
                // Older schema without discount_amount on invoices: sync the rest.
                $db->prepare(
                    "UPDATE customer_invoices
                     SET amount = ?, tax_amount = 0, total_amount = ?,
                         paid_amount = ?, remaining_amount = ?, status = ?, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([$amount, $r['allocated_total'], $r['expected_paid'],
                            $r['expected_remaining'], $r['expected_status'], $inv_id]);
            }
        } else {
            $db->prepare(
                "UPDATE customer_invoices
                 SET paid_amount = ?, remaining_amount = ?, status = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            )->execute([$r['expected_paid'], $r['expected_remaining'], $r['expected_status'], $inv_id]);
        }
    }

    return yaman_order_payment_snapshot($db, $order_id);
}

/** Recompute one invoice; delegates to the order when the invoice has one. */
function yaman_recompute_invoice_payment_state(PDO $db, int $invoice_id, bool $sync_invoice_total = false): ?array
{
    $stmt = $db->prepare("SELECT * FROM customer_invoices WHERE id = ?");
    $stmt->execute([$invoice_id]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$inv) {
        return null;
    }
    if (!empty($inv['order_id'])) {
        return yaman_recompute_order_payment_state($db, (int)$inv['order_id'], $sync_invoice_total);
    }
    if (strtolower((string)($inv['status'] ?? '')) === 'cancelled') {
        return ['skipped' => 'cancelled', 'invoice' => $inv];
    }
    $total = round((float)($inv['total_amount'] ?? 0), 2);
    $paid = yaman_invoice_paid_from_payments($db, $invoice_id);
    $state = yaman_payment_state($total, $paid);
    $status = yaman_invoice_status_value($db, $state['state'], (string)($inv['status'] ?? ''));
    $db->prepare(
        "UPDATE customer_invoices SET paid_amount = ?, remaining_amount = ?, status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?"
    )->execute([$paid, $state['remaining'], $status, $invoice_id]);
    return ['total' => $total, 'paid' => $paid, 'remaining' => $state['remaining'],
            'state' => $state['state'], 'status' => $status, 'invoice_id' => $invoice_id];
}

}
