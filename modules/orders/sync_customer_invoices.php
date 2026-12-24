<?php
/**
 * Sync Invoices and Payments for a specific customer
 */
session_start();

// Only allow access to authenticated users
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

require_once '../../config/database.php';
require_once 'order_hooks.php';
require_once '../../includes/order_payment_state.php';

// Get customer ID from query string
$customer_id = isset($_GET['customer_id']) ? intval($_GET['customer_id']) : 0;
$redirect_url = isset($_GET['redirect']) ? $_GET['redirect'] : '../customers/index.php';

if ($customer_id <= 0) {
    header("Location: $redirect_url?error=" . urlencode('معرف العميل غير صالح'));
    exit();
}

// Check if customer exists
try {
    $customer_stmt = $db->prepare("SELECT * FROM customers WHERE id = ? AND is_active = 1");
    $customer_stmt->execute([$customer_id]);
    $customer = $customer_stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$customer) {
        header("Location: $redirect_url?error=" . urlencode('العميل غير موجود'));
        exit();
    }
    
    $results = [
        'orders_processed' => 0,
        'invoices_created' => 0,
        'payments_created' => 0
    ];
    
    // Get all orders for this customer that don't have invoices
    $orders_stmt = $db->prepare("
        SELECT co.* 
        FROM customer_orders co 
        LEFT JOIN customer_invoices ci ON co.id = ci.order_id 
        WHERE co.customer_id = ? AND ci.id IS NULL
    ");
    $orders_stmt->execute([$customer_id]);
    $orders = $orders_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $results['orders_processed'] = count($orders);
    
    // Create invoices for each order
    foreach ($orders as $order) {
        $invoice_id = create_invoice_for_order($order['id'], $order);
        if ($invoice_id) {
            $results['invoices_created']++;
            
        }
    }
    
    // Recompute this customer's orders' paid state from source
    // (total - payments). The old code forced invoice status from the order
    // status (completed => paid, anything else => pending) and fabricated
    // payment rows for completed orders. Cancelled orders/invoices are skipped.
    $cust_orders_stmt = $db->prepare("SELECT id FROM customer_orders WHERE customer_id = ?");
    $cust_orders_stmt->execute([$customer_id]);
    foreach ($cust_orders_stmt->fetchAll(PDO::FETCH_COLUMN) as $oid) {
        yaman_recompute_order_payment_state($db, (int)$oid);
    }

    // Redirect back with success message
    $success_message = "تمت المزامنة بنجاح: {$results['invoices_created']} فاتورة جديدة و {$results['payments_created']} دفعة جديدة";
    header("Location: $redirect_url?success=" . urlencode($success_message));
    exit();
    
} catch (PDOException $e) {
    $error_message = 'حدث خطأ أثناء مزامنة الفواتير والمدفوعات: ' . $e->getMessage();
    header("Location: $redirect_url?error=" . urlencode($error_message));
    exit();
}
?>
