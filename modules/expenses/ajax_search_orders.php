<?php
/**
 * ajax_search_orders.php
 * AJAX endpoint: search orders carrying customer credit by customer name,
 * order number, customer code or phone (mobile/whatsapp).
 * Used by expenses/add.php when a customer-refund (damaged) category is picked.
 *
 * Shows ALL such orders: credit still owed > 0 OR already settled
 * (fully/partially refunded orders stay visible, marked with the settled
 * amount and the remaining credit). credit_amount = remaining credit owed
 * = max(paid_net - final_amount, 0) - refund allocations without a
 * settlement payment row (negative settlement rows already reduce paid_net),
 * exactly yaman_order_credit_owed() in includes/order_accounting.php.
 *
 * GET ?q=<search term>
 * Returns JSON array: order_id, order_number, customer_id, customer_name,
 * customer_code, customer_phone, final_amount, paid_net, credit_amount,
 * remaining_credit, settled_amount, is_refunded, is_fully_refunded.
 */

session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

require_once '../../config/database.php';
require_once '../../includes/order_accounting.php';

// Settlement columns before the query (allocations.settlement_payment_id).
yaman_ensure_expense_settlement_columns($db);

$q = trim($_GET['q'] ?? '');

if (mb_strlen($q) < 1) {
    echo json_encode([]);
    exit;
}

$search = "%{$q}%";

try {
    // Phone columns differ per install; probe a whitelist (orders/view.php
    // uses mobile_number + whatsapp_number; schema.sql also had phone).
    $customerColumns = yaman_oa_columns($db, 'customers');
    $phoneColumns = array_values(array_filter(
        ['mobile_number', 'whatsapp_number', 'phone', 'mobile'],
        function ($col) use ($customerColumns) { return in_array($col, $customerColumns, true); }
    ));
    $phoneSelect = '';
    $phoneSearch = '';
    $searchParams = [$search, $search];
    if (in_array('customer_code', $customerColumns, true)) {
        $phoneSearch .= ' OR c.customer_code LIKE ?';
        $searchParams[] = $search;
    }
    foreach ($phoneColumns as $col) {
        $phoneSelect .= ", c.{$col} AS phone_{$col}";
        $phoneSearch .= " OR c.{$col} LIKE ?";
        $searchParams[] = $search;
    }
    $customerCodeSelect = in_array('customer_code', $customerColumns, true)
        ? 'c.customer_code' : "'' AS customer_code";

    // paid_net mirrors yaman_order_paid_net(): customer_payments over
    // non-cancelled invoices + legacy payments/order_payments when present.
    $invoiceStatusGuard = yaman_oa_column_exists($db, 'customer_invoices', 'status')
        ? " AND COALESCE(ci.status, '') <> 'cancelled'" : '';
    $paidParts = ["COALESCE((SELECT SUM(cp.amount) FROM customer_payments cp
                     JOIN customer_invoices ci ON ci.id = cp.invoice_id
                     WHERE ci.order_id = co.id{$invoiceStatusGuard}), 0)"];
    if (yaman_oa_table_exists($db, 'payments')) {
        $paidParts[] = "COALESCE((SELECT SUM(p.amount) FROM payments p
                     JOIN customer_invoices ci ON ci.id = p.invoice_id
                     WHERE ci.order_id = co.id{$invoiceStatusGuard}), 0)";
    }
    if (yaman_oa_table_exists($db, 'order_payments')) {
        $paidParts[] = "COALESCE((SELECT SUM(op.amount) FROM order_payments op
                     WHERE op.order_id = co.id), 0)";
    }
    $paidNetExpr = '(' . implode(' + ', $paidParts) . ')';

    // Already settled = ABS(negative settlement payment rows) + P8 refund
    // allocations that have no settlement payment row (core settled total).
    $settledParts = ["COALESCE((SELECT ABS(SUM(cp.amount)) FROM customer_payments cp
                     JOIN customer_invoices ci ON ci.id = cp.invoice_id
                     WHERE ci.order_id = co.id AND cp.amount < 0{$invoiceStatusGuard}), 0)"];
    $allocNoSettlementExpr = '0';
    if (yaman_oa_table_exists($db, 'customer_refund_allocations')) {
        $allocGuard = yaman_oa_column_exists($db, 'customer_refund_allocations', 'settlement_payment_id')
            ? ' AND settlement_payment_id IS NULL' : '';
        $allocNoSettlementExpr = "COALESCE((SELECT SUM(amount) FROM customer_refund_allocations
                     WHERE order_id = co.id{$allocGuard}), 0)";
        $settledParts[] = $allocNoSettlementExpr;
    }
    $settledExpr = '(' . implode(' + ', $settledParts) . ')';

    $stmt = $db->prepare("
        SELECT * FROM (
            SELECT
                co.id AS order_id,
                co.order_number,
                co.order_date,
                co.final_amount,
                c.id AS customer_id,
                c.name AS customer_name,
                {$customerCodeSelect}
                {$phoneSelect},
                {$paidNetExpr} AS paid_net,
                {$settledExpr} AS settled_amount,
                {$allocNoSettlementExpr} AS alloc_without_settlement
            FROM customer_orders co
            JOIN customers c ON co.customer_id = c.id
            WHERE COALESCE(co.status, '') NOT IN ('cancelled', 'returned')
              AND (
                  c.name LIKE ?
                  OR co.order_number LIKE ?
                  {$phoneSearch}
              )
        ) t
        WHERE (
            (t.paid_net - t.final_amount - t.alloc_without_settlement) > 0.01
            OR t.settled_amount > 0.01
        )
        ORDER BY t.customer_name ASC, t.order_date DESC
        LIMIT 30
    ");
    $stmt->execute($searchParams);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $output = [];
    foreach ($results as $row) {
        $paidNet = round((float)$row['paid_net'], 2);
        $final = round((float)$row['final_amount'], 2);
        $settled = round((float)$row['settled_amount'], 2);
        $owed = round(max(max($paidNet - $final, 0.0)
            - (float)$row['alloc_without_settlement'], 0.0), 2);
        if ($owed <= 0.01 && $settled <= 0.01) {
            continue;
        }
        $phone = '';
        foreach ($phoneColumns as $col) {
            if (!empty($row['phone_' . $col])) {
                $phone = (string)$row['phone_' . $col];
                break;
            }
        }
        $output[] = [
            'order_id'          => (int)$row['order_id'],
            'order_number'      => $row['order_number'],
            'customer_id'       => (int)$row['customer_id'],
            'customer_name'     => $row['customer_name'],
            'customer_code'     => $row['customer_code'] ?? '',
            'customer_phone'    => $phone,
            'final_amount'      => $final,
            'paid_net'          => $paidNet,
            'credit_amount'     => $owed,
            'remaining_credit'  => $owed,
            'settled_amount'    => $settled,
            'is_refunded'       => $settled > 0.01,
            'is_fully_refunded' => $settled > 0.01 && $owed <= 0.01,
        ];
    }

    echo json_encode($output, JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    error_log("ajax_search_orders error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Database error']);
}
