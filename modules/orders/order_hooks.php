<?php
/**
 * Order Hooks - Functions that run after order operations
 * This file contains functions that automatically create invoices and payments when orders are created or updated
 *
 * Paid state is derived from the payments table only
 * (includes/order_payment_state.php). An order being 'completed' does NOT make
 * its invoice paid, and no payment row is fabricated for it.
 */
require_once __DIR__ . '/../../includes/order_payment_state.php';

/**
 * Create an invoice for a new order
 * 
 * @param int $order_id The order ID
 * @param array $order_data The order data
 * @return int|false The invoice ID or false on failure
 */
function create_invoice_for_order($order_id, $order_data) {
    global $db;
    
    try {
        // Check if invoice already exists for this order
        $check_stmt = $db->prepare("SELECT id FROM customer_invoices WHERE order_id = ?");
        $check_stmt->execute([$order_id]);
        if ($check_stmt->fetchColumn()) {
            // Invoice already exists
            return false;
        }
        
        // Generate invoice number
        $invoice_number = 'INV-' . date('Ymd') . '-' . sprintf('%04d', $order_id);
        
        // Same amounts as includes/auto_generate_helpers.php: the invoice total
        // is the order final_amount (shipping included), tax 0. The old 15%
        // tax on total_amount made the invoice total disagree with the order.
        $amount = $order_data['subtotal_amount'] ?? ($order_data['total_amount'] ?? 0);
        $tax_amount = 0;
        $total_amount = $order_data['final_amount'] ?? ($order_data['total_amount'] ?? 0);
        $paid_amount = (float)($order_data['paid_amount'] ?? 0);
        $remaining_amount = round((float)$total_amount - $paid_amount, 2);
        
        // Set due date (15 days from order date)
        $due_date = date('Y-m-d', strtotime($order_data['created_at'] . ' + 15 days'));
        
        // Status from money, not from the order status. 'completed' is not paid.
        if (($order_data['status'] ?? '') == 'cancelled') {
            $status = 'cancelled';
        } else {
            $derived = yaman_payment_state((float)$total_amount, $paid_amount);
            $status = yaman_invoice_status_value($db, $derived['state']);
            $remaining_amount = $derived['remaining'];
        }

        // Insert invoice
        $stmt = $db->prepare("INSERT INTO customer_invoices
                             (invoice_number, customer_id, order_id, amount, tax_amount, total_amount, paid_amount, remaining_amount, status, due_date, created_at, updated_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");

        $stmt->execute([
            $invoice_number,
            $order_data['customer_id'],
            $order_id,
            $amount,
            $tax_amount,
            $total_amount,
            $paid_amount,
            $remaining_amount,
            $status,
            $due_date
        ]);

        $invoice_id = $db->lastInsertId();

        return $invoice_id;
    } catch (PDOException $e) {
        error_log('Error creating invoice for order #' . $order_id . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Create a payment for an invoice
 * 
 * @param int $invoice_id The invoice ID
 * @param array $order_data The order data
 * @return int|false The payment ID or false on failure
 */
function create_payment_for_invoice($invoice_id, $order_data) {
    global $db;
    
    try {
        // Get invoice data
        $invoice_stmt = $db->prepare("SELECT * FROM customer_invoices WHERE id = ?");
        $invoice_stmt->execute([$invoice_id]);
        $invoice = $invoice_stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$invoice) {
            return false;
        }
        
        // Check if payment already exists for this invoice
        $check_stmt = $db->prepare("SELECT id FROM customer_payments WHERE invoice_id = ?");
        $check_stmt->execute([$invoice_id]);
        if ($check_stmt->fetchColumn()) {
            // Payment already exists
            return false;
        }
        
        // Generate payment number
        $payment_number = 'PAY-' . date('Ymd') . '-' . sprintf('%04d', $invoice_id);
        
        // Insert payment
        $stmt = $db->prepare("INSERT INTO customer_payments 
                             (payment_number, customer_id, invoice_id, amount, payment_method, payment_date, created_at, updated_at) 
                             VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())");
        
        $stmt->execute([
            $payment_number,
            $invoice['customer_id'],
            $invoice_id,
            $invoice['total_amount'],
            $order_data['payment_method'] ?? 'cash',
            date('Y-m-d', strtotime($order_data['updated_at'] ?? 'now'))
        ]);
        
        // Recompute paid/remaining/status from the payments table.
        yaman_recompute_invoice_payment_state($db, (int)$invoice_id);
        
        return $db->lastInsertId();
    } catch (PDOException $e) {
        error_log('Error creating payment for invoice #' . $invoice_id . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Update invoice status when order status changes
 * 
 * @param int $order_id The order ID
 * @param string $new_status The new order status
 * @return bool True on success, false on failure
 */
function update_invoice_for_order_status($order_id, $new_status) {
    global $db;
    
    try {
        // Get invoice for this order
        $invoice_stmt = $db->prepare("SELECT id, status FROM customer_invoices WHERE order_id = ?");
        $invoice_stmt->execute([$order_id]);
        $invoice = $invoice_stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$invoice) {
            return false;
        }
        
        // Only an explicit cancellation is mirrored onto the invoice.
        // Every other order status leaves the payment state to be derived
        // from total - paid: 'completed' must not read as paid when money is
        // still remaining, and no payment row is fabricated.
        if ($new_status == 'cancelled') {
            $update_stmt = $db->prepare("UPDATE customer_invoices SET status = 'cancelled', updated_at = NOW() WHERE id = ?");
            $update_stmt->execute([$invoice['id']]);
        } elseif ($invoice['status'] != 'cancelled') {
            yaman_recompute_order_payment_state($db, (int)$order_id);
        }
        
        return true;
    } catch (PDOException $e) {
        error_log('Error updating invoice for order #' . $order_id . ': ' . $e->getMessage());
        return false;
    }
}
?>
