<?php
/**
 * Customer Invoices - Index Page
 * صفحة عرض فواتير العملاء مع حساب المبالغ المدفوعة والمتبقية
 */

// --- 1. INITIALIZATION & SECURITY ---
session_start();
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit();
}

// --- 2. DATABASE & CONFIGURATION ---
require_once '../../config/database.php';

$page_title = 'فواتير العملاء';
$error_message = '';
$invoices = [];

// --- 3. FETCH INVOICES FROM DATABASE (WITH CORRECTIONS) ---
try {
    // **FIXED**: The query now calculates paid and remaining amounts for each invoice.
   $sql = "
        SELECT 
            ci.id,
            ci.invoice_number,
            ci.total_amount,
            ci.status,
            ci.due_date,
            ci.created_at,
            c.name AS customer_name,
            u.username AS created_by_user,
            
            -- Total: the order final_amount when linked (same total as the
            -- order page), otherwise the invoice's own total.
            COALESCE(co.final_amount, ci.total_amount) as display_total,
            -- Paid: SUM(payments) only. The old query added co.paid_amount
            -- (itself the sum of payments) on top, double-counting every payment.
            COALESCE((SELECT SUM(cp.amount) FROM customer_payments cp WHERE cp.invoice_id = ci.id), 0) as paid_amount,
            -- Remaining: total - paid, negative = credit owed to the customer.
            (
                COALESCE(co.final_amount, ci.total_amount) -
                COALESCE((SELECT SUM(cp.amount) FROM customer_payments cp WHERE cp.invoice_id = ci.id), 0)
            ) as remaining_amount
            
        FROM 
            customer_invoices ci
        LEFT JOIN 
            customers c ON ci.customer_id = c.id
        LEFT JOIN 
            users u ON ci.created_by = u.id
        -- ADDED JOIN: This is necessary to get the initial paid amount from the order
        LEFT JOIN 
            customer_orders co ON ci.order_id = co.id
    ";

    // Handle search functionality
    $search_term = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
    $params = [];
    if (!empty($search_term)) {
        $sql .= " WHERE (ci.invoice_number LIKE :search OR c.name LIKE :search OR ci.status LIKE :search)";
        $params[':search'] = '%' . $search_term . '%';
    }

    $sql .= " ORDER BY ci.created_at DESC";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {
    $error_message = "حدث خطأ أثناء جلب البيانات: " . $e->getMessage();
}

// **UPDATED**: This function now considers the remaining amount for accurate status coloring.
function getStatusClass($status, $remaining_amount) {
    if ($status === 'cancelled') {
        return 'status-cancelled';
    }
    if ($remaining_amount < -0.01) {
        return 'status-cancelled'; // credit owed to customer (purple via inline label below)
    }
    if (abs($remaining_amount) <= 0.01) {
        return 'status-paid'; // Green if fully paid
    }
    switch (strtolower($status)) {
        case 'partially_paid':
            return 'status-partial'; // Orange for partial payments
        case 'overdue':
            return 'status-overdue'; // Red for overdue
        case 'cancelled':
            return 'status-cancelled'; // Gray for cancelled
        case 'pending':
        default:
            return 'status-pending'; // Yellow for pending
    }
}

// --- 4. RENDER THE PAGE ---
include '../../includes/header.php';
?>

<!-- Custom CSS styles for the invoices page -->
<style>
    :root {
        --primary-color: #4a90e2; --primary-hover: #357ABD;
        --green-color: #28a745; --orange-color: #fd7e14;
        --red-color: #dc3545; --yellow-color: #ffc107;
        --gray-color: #6c757d; --light-gray: #f8f9fa;
        --border-color: #e9ecef;
    }
    .card { background: white; border-radius: 12px; box-shadow: 0 4px 20px -5px rgba(0, 0, 0, 0.1); padding: 25px; margin-top: 20px; }
    .card-header { display: flex; justify-content: space-between; align-items: center; padding-bottom: 15px; border-bottom: 1px solid var(--border-color); margin-bottom: 20px; flex-wrap: wrap; gap: 15px; }
    .card-title { font-size: 24px; font-weight: 700; color: #2c3e50; margin: 0; }
    .btn { padding: 10px 18px; border-radius: 8px; font-weight: 600; font-size: 14px; cursor: pointer; transition: all 0.2s; border: none; display: inline-flex; align-items: center; gap: 8px; text-decoration: none !important; white-space: nowrap; }
    .btn-primary { background-color: var(--primary-color); color: white; }
    .btn-primary:hover { background-color: var(--primary-hover); }
    .btn-secondary { background: #e5e7eb; color: #374151; border: 1px solid #d1d5db; }
    .btn-secondary:hover { background: #d1d5db; }
    .btn-danger { background-color: var(--red-color); color: white; }
    .btn-danger:hover { background-color: #c82333; }
    .btn-sm { padding: 6px 12px; font-size: 12px; }
    .search-bar { display: flex; gap: 10px; }
    .form-control { width: 250px; padding: 10px 14px; border: 1px solid var(--border-color); border-radius: 8px; font-size: 14px; transition: all 0.2s; }
    .form-control:focus { outline: none; border-color: var(--primary-color); box-shadow: 0 0 0 3px rgba(74, 144, 226, 0.1); }
    .table-responsive { overflow-x: auto; }
    .modern-table { width: 100%; border-collapse: collapse; }
    .modern-table th { background: var(--light-gray); padding: 14px; text-align: right; font-weight: 600; color: #374151; border-bottom: 2px solid var(--border-color); font-size: 14px; }
    .modern-table td { padding: 14px; border-bottom: 1px solid var(--border-color); color: #4b5563; vertical-align: middle; }
    .modern-table tbody tr:hover { background: #fdfdfe; }
    .status-badge { padding: 5px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; text-transform: capitalize; }
    .status-paid { background-color: #d1fae5; color: #064e3b; } /* Green for Paid */
    .status-pending { background-color: #fef3c7; color: #92400e; } /* Yellow for Pending */
    .status-partial { background-color: #ffedd5; color: #9a3412; } /* Orange for Partial */
    .status-overdue { background-color: #fee2e2; color: #991b1b; } /* Red for Overdue */
    .status-cancelled { background-color: #e5e7eb; color: #4b5563; } /* Gray for Cancelled */
    .empty-state { text-align: center; padding: 60px 20px; color: #9ca3af; }
    .empty-state i { font-size: 50px; margin-bottom: 15px; }
    .empty-state h3 { font-size: 22px; font-weight: bold; color: #4b5563; }
    .alert-danger { padding: 15px; border-radius: 8px; margin-bottom: 20px; background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
</style>

<!-- Page Content Container -->
<div class="container-fluid">
    
    <?php if ($error_message): ?>
        <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?php echo $error_message; ?></div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="fas fa-file-invoice-dollar"></i> <?php echo $page_title; ?></h3>
            <div class="d-flex align-items-center gap-3">
                <form method="GET" action="" class="search-bar">
                    <input type="text" name="search" class="form-control" placeholder="ابحث برقم الفاتورة, اسم العميل..." value="<?php echo htmlspecialchars($search_term); ?>">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i></button>
                </form>
                <a href="create_invoice.php" class="btn btn-primary">
                    <i class="fas fa-plus"></i> إنشاء فاتورة جديدة
                </a>
            </div>
        </div>

        <div class="table-responsive">
            <?php if (empty($invoices) && !$error_message): ?>
                <div class="empty-state">
                    <i class="fas fa-folder-open"></i>
                    <h3>لا توجد فواتير لعرضها</h3>
                    <p>
                        <?php if(!empty($search_term)): ?>
                            لم يتم العثور على نتائج للبحث عن "<?php echo htmlspecialchars($search_term); ?>".
                        <?php else: ?>
                            ابدأ بإنشاء فاتورة جديدة لعرضها هنا.
                        <?php endif; ?>
                    </p>
                </div>
            <?php else: ?>
                <table class="modern-table">
                    <thead>
                        <tr>
                            <th>رقم الفاتورة</th>
                            <th>اسم العميل</th>
                            <th>الحالة</th>
                            <th>المبلغ الإجمالي</th>
                            <th class="text-amber-600">المدفوع</th>
                            <th class="text-red-600">المتبقي</th>
                            <th>تاريخ الاستحقاق</th>
                            <th style="width: 150px;">إجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($invoices as $invoice): 
                            // Status text derived from remaining, not stored status
                            if ($invoice['status'] === 'cancelled') {
                                $status_text = 'ملغاة';
                            } elseif ($invoice['remaining_amount'] < -0.01) {
                                $status_text = 'رصيد مستحق للعميل';
                            } elseif (abs($invoice['remaining_amount']) <= 0.01) {
                                $status_text = 'مدفوعة';
                            } elseif ($invoice['paid_amount'] > 0) {
                                $status_text = 'مدفوعة جزئياً';
                            } else {
                                $status_text = 'غير مدفوعة';
                            }
                        ?>
                            <tr class="hover:bg-gray-50">
                                <td><strong><?php echo htmlspecialchars($invoice['invoice_number'] ?? 'N/A'); ?></strong></td>
                                <td><?php echo htmlspecialchars($invoice['customer_name'] ?? 'عميل غير محدد'); ?></td>
                                <td>
                                    <span class="status-badge <?php echo getStatusClass($invoice['status'], $invoice['remaining_amount']); ?>">
                                        <?php echo htmlspecialchars(str_replace('_', ' ', $status_text)); ?>
                                    </span>
                                </td>
                                <td><strong><?php echo number_format($invoice['display_total'] ?? $invoice['total_amount'] ?? 0, 0, '', ''); ?> ر.س</strong></td>
                                <td class="font-semibold text-amber-600"><?php echo number_format($invoice['paid_amount'] ?? 0, 0, '', ''); ?> ر.س</td>
                                <td class="font-semibold text-red-600"><?php echo number_format($invoice['remaining_amount'] ?? 0, 0, '', ''); ?> ر.س</td>
                                <td><?php echo $invoice['due_date'] ? date('Y-m-d', strtotime($invoice['due_date'])) : '—'; ?></td>
                                <td>
                                    <a href="view_invoice.php?id=<?php echo $invoice['id']; ?>" class="btn btn-sm btn-primary" title="عرض"><i class="fas fa-eye"></i></a>
                                    <a href="edit_invoice.php?id=<?php echo $invoice['id']; ?>" class="btn btn-sm btn-secondary" title="تعديل"><i class="fas fa-edit"></i></a>
                                    <?php if ($invoice['remaining_amount'] > 0.01 && $invoice['status'] !== 'cancelled'): ?>
                                    <a href="../payments/add.php?invoice_id=<?php echo $invoice['id']; ?>" class="btn btn-sm" style="background-color: #28a745; color:white;" title="إضافة دفعة"><i class="fas fa-plus"></i></a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php
include '../../includes/footer.php'; 
?>