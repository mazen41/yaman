<?php
// includes/customer_refund_helpers.php (P8, aligned to core in slice 5 / A5)
// ONE place for "how much do we owe a customer".
//
// owed(order) = max(paid_net - final_amount, 0)
//               - SUM(customer_refund_allocations WITHOUT a settlement payment row)
// paid_net is the core definition (includes/order_accounting.php
// yaman_order_paid_net): customer_payments over the order's non-cancelled
// invoices, plus legacy payments / order_payments when those tables exist.
// Negative settlement payment rows are already inside paid_net, so an
// allocation linked to one (settlement_payment_id set) must NOT subtract a
// second time; only allocations with no settlement row (legacy payouts)
// subtract separately. When no payment tables exist at all, paid_net falls
// back to the stored paid_amount column.
// An order counts only if owed > 0.01 and its status is not cancelled.
// Revenue is NOT changed by this: revenue stays = paid_amount.
// The status "تم الفرز" is a normal status and stays included.
//
// Read-only probing: settlement_payment_id is probed, never created here.

const CR_THRESHOLD = 0.01;

/** Column names of $table, or [] when the table does not exist. Internal literals only. */
function crProbeColumns(PDO $db, string $table): array
{
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $stmt = $db->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
        );
        $stmt->execute([$table]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }
    if ($driver === 'sqlite') {
        $rows = $db->query("PRAGMA table_info(" . $table . ")")->fetchAll(PDO::FETCH_ASSOC);
        return array_column($rows, 'name');
    }
    return [];
}

/**
 * Orders that we still owe money on, optionally for one customer.
 * Pass $lock = true (inside a transaction) to lock the order rows FOR UPDATE.
 * Returned 'paid_amount' is paid_net (negative settlement rows included);
 * the stored column is returned as 'paid_amount_stored'. 'allocated' is the
 * allocations-without-settlement-row total that was subtracted.
 */
function crOwedOrders(PDO $db, ?int $customer_id = null, bool $lock = false): array
{
    $invoiceCols = crProbeColumns($db, 'customer_invoices');
    $invoiceStatusGuard = in_array('status', $invoiceCols, true)
        ? " AND COALESCE(ci.status, '') <> 'cancelled'"
        : '';
    $legacyInvoiceStatusGuard = in_array('status', $invoiceCols, true)
        ? " AND COALESCE(lci.status, '') <> 'cancelled'"
        : '';

    $joins = [];
    $paidParts = [];
    if ($invoiceCols !== [] && crProbeColumns($db, 'customer_payments') !== []) {
        $joins[] = "LEFT JOIN (
            SELECT ci.order_id, SUM(cp.amount) AS s
            FROM customer_payments cp
            JOIN customer_invoices ci ON ci.id = cp.invoice_id
            WHERE 1 = 1{$invoiceStatusGuard}
            GROUP BY ci.order_id
        ) cpnet ON cpnet.order_id = o.id";
        $paidParts[] = "COALESCE(cpnet.s, 0)";
    }
    if ($invoiceCols !== [] && crProbeColumns($db, 'payments') !== []) {
        $joins[] = "LEFT JOIN (
            SELECT lci.order_id, SUM(lp.amount) AS s
            FROM payments lp
            JOIN customer_invoices lci ON lci.id = lp.invoice_id
            WHERE 1 = 1{$legacyInvoiceStatusGuard}
            GROUP BY lci.order_id
        ) lpnet ON lpnet.order_id = o.id";
        $paidParts[] = "COALESCE(lpnet.s, 0)";
    }
    if (crProbeColumns($db, 'order_payments') !== []) {
        $joins[] = "LEFT JOIN (
            SELECT order_id, SUM(amount) AS s
            FROM order_payments
            GROUP BY order_id
        ) opnet ON opnet.order_id = o.id";
        $paidParts[] = "COALESCE(opnet.s, 0)";
    }
    // No payment tables at all: fall back to the stored column (pre-core data).
    $paidNet = $paidParts ? "(" . implode(" + ", $paidParts) . ")" : "COALESCE(o.paid_amount, 0)";

    $allocCols = crProbeColumns($db, 'customer_refund_allocations');
    if ($allocCols !== []) {
        $settlementGuard = in_array('settlement_payment_id', $allocCols, true)
            ? " AND settlement_payment_id IS NULL"
            : '';
        $joins[] = "LEFT JOIN (
            SELECT order_id, SUM(amount) AS alloc
            FROM customer_refund_allocations
            WHERE 1 = 1{$settlementGuard}
            GROUP BY order_id
        ) a ON a.order_id = o.id";
        $allocated = "COALESCE(a.alloc, 0)";
    } else {
        $allocated = "0";
    }

    $owed = "(CASE WHEN ({$paidNet} - o.final_amount) > 0
                  THEN ({$paidNet} - o.final_amount) ELSE 0 END - {$allocated})";

    $sql = "
        SELECT o.id, o.order_number, o.customer_id, o.order_date, o.status,
               o.final_amount,
               {$paidNet} AS paid_amount,
               {$paidNet} AS paid_net,
               COALESCE(o.paid_amount, 0) AS paid_amount_stored,
               {$allocated} AS allocated,
               {$owed} AS owed
        FROM customer_orders o
        " . implode("\n        ", $joins) . "
        WHERE COALESCE(o.status, '') NOT IN ('cancelled', 'canceled')
          AND {$owed} > " . CR_THRESHOLD;
    $params = [];
    if ($customer_id !== null) {
        $sql .= " AND o.customer_id = ?";
        $params[] = $customer_id;
    }
    $sql .= " ORDER BY o.order_date ASC, o.id ASC";
    if ($lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $sql .= " FOR UPDATE";
    }
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Customers we owe money to, with their total owed. */
function crCustomersOwed(PDO $db): array
{
    $rows = crOwedOrders($db);
    $by = [];
    foreach ($rows as $r) {
        $cid = (int)$r['customer_id'];
        if (!isset($by[$cid])) $by[$cid] = ['customer_id' => $cid, 'total_owed' => 0.0, 'orders' => 0];
        $by[$cid]['total_owed'] += (float)$r['owed'];
        $by[$cid]['orders']++;
    }
    if (!$by) return [];
    $ids = array_keys($by);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id, name FROM customers WHERE id IN ($in)");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $by[(int)$c['id']]['name'] = $c['name'];
    }
    usort($by, fn($a, $b) => $b['total_owed'] <=> $a['total_owed']);
    return array_values($by);
}

/**
 * Spread $amount over the owed orders, oldest first.
 * Returns [ [order_id, amount], ... ]. Sum equals $amount when $amount <= total owed.
 */
function crAllocate(array $owed_orders, float $amount): array
{
    $out = [];
    $remaining = round($amount, 3);
    foreach ($owed_orders as $o) {
        if ($remaining <= 0) break;
        $take = round(min((float)$o['owed'], $remaining), 3);
        if ($take > 0) {
            $out[] = ['order_id' => (int)$o['id'], 'amount' => $take];
            $remaining = round($remaining - $take, 3);
        }
    }
    return $out;
}

/** Total of all amounts we still owe customers (positive number). */
function crTotalOwed(PDO $db): float
{
    $t = 0.0;
    foreach (crOwedOrders($db) as $r) $t += (float)$r['owed'];
    return round($t, 3);
}
