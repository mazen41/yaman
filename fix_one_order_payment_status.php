<?php
/**
 * Repair cached paid state for ONE order only.
 *
 * Built so a single order can be inspected and fixed, and proven, before
 * trusting the bulk repair page (fix_order_payment_status.php).
 *
 * Enter an exact order number (customer_orders.order_number) or a numeric
 * order id. Default view is a dry run for that one order only, including a
 * paid breakdown BY SOURCE TABLE (customer_payments vs the legacy payments
 * / order_payments tables) with every payment row listed, so duplicate
 * legacy rows can be spotted before applying.
 *
 * Applying runs ONE transaction for that order: each non-cancelled
 * invoice total_amount = order final_amount and tax_amount = 0, then
 * paid/remaining/status are recomputed from source via
 * includes/order_payment_state.php. Nothing else changes, no journal
 * entries are posted. Cancelled orders are refused; cancelled invoices
 * are skipped. Idempotent: a second apply changes nothing.
 *
 * Admin session only (users.is_admin = 1). No password in the URL.
 * This script never runs the status-column migration; if the expected
 * state is credit and the column is an ENUM without 'credit', it warns
 * that the state is stored as partially_paid with a negative remaining.
 */

session_start();

if (empty($_SESSION['user_id'])) {
    echo "سجل دخول كأدمن الأول";
    exit;
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/order_payment_state.php';

try {
    $admin_stmt = $db->prepare("SELECT is_admin FROM users WHERE id = ?");
    $admin_stmt->execute([$_SESSION['user_id']]);
    $is_admin = (int)($admin_stmt->fetchColumn() ?: 0) === 1;
} catch (Throwable $e) {
    $is_admin = false;
}
if (!$is_admin) {
    echo "سجل دخول كأدمن الأول";
    exit;
}

if (empty($_SESSION['fix_one_order_payment_status_csrf'])) {
    $_SESSION['fix_one_order_payment_status_csrf'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['fix_one_order_payment_status_csrf'];

$fmt = function ($n) {
    return number_format((float)$n, 2, '.', ',');
};
$esc = function ($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
};

// ---- payment rows by source table (mirrors the helper's paid sum) ----
$payment_breakdown = function (array $snap) use ($db) {
    $order_id = (int)$snap['order_id'];
    $active_invoice_ids = [];
    $cancelled_invoice_ids = [];
    foreach ($snap['invoices'] as $r) {
        if ($r['cancelled']) {
            $cancelled_invoice_ids[] = (int)$r['invoice']['id'];
        } else {
            $active_invoice_ids[] = (int)$r['invoice']['id'];
        }
    }
    $sources = [
        ['table' => 'customer_payments', 'label' => 'customer_payments (عبر الفواتير)', 'rows' => [], 'sum' => 0.0, 'exists' => true],
        ['table' => 'payments', 'label' => 'payments — legacy (عبر الفواتير)', 'rows' => [], 'sum' => 0.0, 'exists' => true],
        ['table' => 'order_payments', 'label' => 'order_payments — legacy (على الطلب مباشرة)', 'rows' => [], 'sum' => 0.0, 'exists' => true],
    ];
    $fetch_rows = function ($sql, $params) use ($db) {
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null; // table/columns do not exist in this database
        }
    };
    $normalize = function ($rows, $table, $excluded) {
        $out = [];
        foreach ((array)$rows as $row) {
            $out[] = [
                'table' => $table,
                'id' => $row['id'] ?? '',
                'number' => $row['payment_number'] ?? '',
                'amount' => round((float)($row['amount'] ?? 0), 2),
                'method' => $row['payment_method'] ?? '',
                'date' => $row['payment_date'] ?? ($row['created_at'] ?? ''),
                'invoice_id' => $row['invoice_id'] ?? '',
                'excluded' => $excluded,
            ];
        }
        return $out;
    };
    foreach ([0 => 'customer_payments', 1 => 'payments'] as $i => $table) {
        $all_ids = array_merge($active_invoice_ids, $cancelled_invoice_ids);
        if (!$all_ids) {
            // Probe existence so the page can say whether the table exists.
            $probe = $fetch_rows("SELECT id FROM {$table} LIMIT 1", []);
            $sources[$i]['exists'] = $probe !== null;
            continue;
        }
        $in = implode(',', array_fill(0, count($all_ids), '?'));
        $rows = $fetch_rows(
            "SELECT * FROM {$table} WHERE invoice_id IN ({$in}) ORDER BY invoice_id ASC, id ASC",
            $all_ids
        );
        if ($rows === null) {
            $sources[$i]['exists'] = false;
            continue;
        }
        foreach ($normalize($rows, $table, false) as $row) {
            $row['excluded'] = in_array((int)$row['invoice_id'], $cancelled_invoice_ids, true);
            $sources[$i]['rows'][] = $row;
            if (!$row['excluded']) {
                $sources[$i]['sum'] = round($sources[$i]['sum'] + $row['amount'], 2);
            }
        }
    }
    $rows = $fetch_rows(
        "SELECT * FROM order_payments WHERE order_id = ? ORDER BY id ASC",
        [$order_id]
    );
    if ($rows === null) {
        $sources[2]['exists'] = false;
    } else {
        foreach ($normalize($rows, 'order_payments', false) as $row) {
            $sources[2]['rows'][] = $row;
            $sources[2]['sum'] = round($sources[2]['sum'] + $row['amount'], 2);
        }
    }
    $legacy_sum = round($sources[1]['sum'] + $sources[2]['sum'], 2);
    $total_paid = round($sources[0]['sum'] + $legacy_sum, 2);
    return ['sources' => $sources, 'legacy_sum' => $legacy_sum, 'total_paid' => $total_paid];
};

// ---- exact change list for one snapshot (totals + paid state) ----
$change_list = function (array $snap) {
    $changes = [];
    if ($snap['cancelled']) {
        return $changes;
    }
    if (abs($snap['stored_order_paid'] - $snap['paid']) > 0.01) {
        $changes[] = "customer_orders.paid_amount: {$snap['stored_order_paid']} -> {$snap['paid']}";
    }
    foreach ($snap['invoices'] as $r) {
        if ($r['cancelled']) {
            continue;
        }
        $inv = $r['invoice'];
        $inv_id = (int)$inv['id'];
        $stored_tax = round((float)($inv['tax_amount'] ?? 0), 2);
        if (abs($r['stored_total'] - $snap['total']) > 0.01) {
            $changes[] = "invoice #{$inv_id} total_amount: {$r['stored_total']} -> {$snap['total']}";
        }
        if (abs($stored_tax) > 0.01) {
            $changes[] = "invoice #{$inv_id} tax_amount: {$stored_tax} -> 0";
        }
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
    return $changes;
};

// ---- resolve the requested order: exact number and/or numeric id ----
$query = '';
$matches = [];        // [['order'=>row,'via'=>'order_number'|'id'], ...]
$selected_id = 0;
$not_found = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_one'])) {
    $selected_id = (int)($_POST['order_id'] ?? 0);
    $query = (string)$selected_id;
} elseif (isset($_GET['order_id']) && trim((string)$_GET['order_id']) !== '') {
    $query = trim((string)$_GET['order_id']);
    $stmt = $db->prepare("SELECT id, order_number, status, final_amount, paid_amount FROM customer_orders WHERE id = ?");
    $stmt->execute([(int)$query]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $matches[] = ['order' => $row, 'via' => 'id'];
        $selected_id = (int)$row['id'];
    } else {
        $not_found = true;
    }
} elseif (isset($_GET['order_number']) && trim((string)$_GET['order_number']) !== '') {
    $query = trim((string)$_GET['order_number']);
    $stmt = $db->prepare(
        "SELECT id, order_number, status, final_amount, paid_amount
         FROM customer_orders WHERE order_number = ? ORDER BY id ASC"
    );
    $stmt->execute([$query]);
    $by_number = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($by_number as $row) {
        $matches[] = ['order' => $row, 'via' => 'order_number'];
    }
    if (ctype_digit($query)) {
        $stmt = $db->prepare("SELECT id, order_number, status, final_amount, paid_amount FROM customer_orders WHERE id = ?");
        $stmt->execute([(int)$query]);
        $by_id = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($by_id && !in_array((int)$by_id['id'], array_map(function ($m) {
            return (int)$m['order']['id'];
        }, $matches), true)) {
            $matches[] = ['order' => $by_id, 'via' => 'id'];
        }
    }
    if (count($matches) === 1) {
        $selected_id = (int)$matches[0]['order']['id'];
    } elseif (count($matches) === 0) {
        $not_found = true;
    }
}

// ---- apply: ONE transaction for the pinned order ----
$applied = null;
$apply_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_one'])) {
    if (!isset($_POST['csrf_token']) || !hash_equals($csrf_token, (string)$_POST['csrf_token'])) {
        http_response_code(403);
        echo "طلب غير صالح (CSRF). ارجع وحدّث الصفحة وحاول تاني.";
        exit;
    }
    if ($selected_id <= 0) {
        $apply_error = 'لم يتم تحديد طلب صالح للتطبيق.';
    } else {
        $db->beginTransaction();
        try {
            $is_mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if ($is_mysql) {
                $lock = $db->prepare("SELECT id FROM customer_orders WHERE id = ? FOR UPDATE");
                $lock->execute([$selected_id]);
                $lock->fetchColumn();
                $lock = $db->prepare("SELECT id FROM customer_invoices WHERE order_id = ? FOR UPDATE");
                $lock->execute([$selected_id]);
                $lock->fetchAll(PDO::FETCH_COLUMN);
            }
            $before = yaman_order_payment_snapshot($db, $selected_id);
            if ($before === null) {
                throw new Exception('الطلب غير موجود.');
            }
            if ($before['cancelled']) {
                throw new Exception('هذا الطلب ملغي — تم رفض التطبيق ولم يتم تغيير أي شيء.');
            }
            $before_changes = $change_list($before);
            foreach ($before['invoices'] as $r) {
                if ($r['cancelled']) {
                    continue;
                }
                $db->prepare(
                    "UPDATE customer_invoices
                     SET total_amount = ?, tax_amount = 0, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([$before['total'], (int)$r['invoice']['id']]);
            }
            yaman_recompute_order_payment_state($db, $selected_id, false);
            $after = yaman_order_payment_snapshot($db, $selected_id);
            $db->commit();
            $applied = [
                'before' => $before,
                'after' => $after,
                'changes' => $before_changes,
                'remaining_changes' => $after ? $change_list($after) : [],
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $apply_error = $e->getMessage();
        }
    }
}

$snap = $selected_id > 0 ? yaman_order_payment_snapshot($db, $selected_id) : null;
if ($selected_id > 0 && $snap === null) {
    $not_found = true;
}
$breakdown = $snap ? $payment_breakdown($snap) : null;
$changes = $snap ? $change_list($snap) : [];
$credit_enum_warning = false;
if ($snap && !$snap['cancelled']) {
    $expects_credit = $snap['state'] === 'credit';
    foreach ($snap['invoices'] as $r) {
        if (!$r['cancelled'] && $r['expected_state'] === 'credit') {
            $expects_credit = true;
        }
    }
    $credit_enum_warning = $expects_credit && !yaman_invoice_status_can_store_credit($db);
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>إصلاح حالة دفع طلب واحد</title>
<style>
body{font-family:system-ui,sans-serif;background:#f3f4f6;margin:0;padding:24px;color:#111827}
.card{background:#fff;border-radius:12px;padding:20px;max-width:1100px;margin:0 auto 16px;box-shadow:0 1px 4px rgba(0,0,0,.08)}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{border-bottom:1px solid #e5e7eb;padding:8px;text-align:right;vertical-align:top}
th{background:#f9fafb}
.num{direction:ltr;text-align:left;font-variant-numeric:tabular-nums}
button{padding:10px 18px;border:0;border-radius:8px;font-weight:700;cursor:pointer}
.apply{background:#4f46e5;color:#fff}
.search{background:#111827;color:#fff}
.print{background:#e5e7eb;color:#111827}
input[type=text]{padding:10px;border:1px solid #d1d5db;border-radius:8px;font-size:16px;min-width:260px}
.warn{background:#fffbeb;border:1px solid #f59e0b;border-radius:8px;padding:12px}
.err{background:#fef2f2;border:1px solid #ef4444;border-radius:8px;padding:12px}
.ok{background:#ecfdf5;border:1px solid #10b981;border-radius:8px;padding:12px}
@media print{button{display:none}body{background:#fff;padding:0}}
</style>
</head>
<body>
<div class="card">
<h1>إصلاح حالة دفع طلب واحد</h1>
<p>أدخل رقم الطلب بالضبط (order_number) أو رقم الـ ID. العرض الافتراضي تجربة جافة (dry run)
لهذا الطلب فقط — لا يتم تغيير أي شيء حتى تضغط زر التطبيق.</p>
<form method="GET">
<label>رقم الطلب أو ID:
<input type="text" name="order_number" value="<?php echo $esc($query); ?>" dir="ltr">
</label>
<button type="submit" class="search">فحص الطلب</button>
</form>

<?php if ($apply_error !== ''): ?>
<p class="err"><strong>لم يتم التطبيق:</strong> <?php echo $esc($apply_error); ?></p>
<?php endif; ?>

<?php if ($not_found): ?>
<p class="err">لا يوجد طلب مطابق لـ «<?php echo $esc($query); ?>» — لا برقم الطلب ولا بالـ ID. لم يتم تغيير أي شيء.</p>
<?php endif; ?>

<?php if (count($matches) > 1 && $selected_id === 0): ?>
<h2>يوجد أكثر من طلب مطابق — اختر واحدًا</h2>
<table>
<tr><th>ID</th><th>رقم الطلب</th><th>الحالة</th><th>الإجمالي</th><th>المطابقة</th><th></th></tr>
<?php foreach ($matches as $m): ?>
<tr>
<td class="num"><?php echo (int)$m['order']['id']; ?></td>
<td><?php echo $esc($m['order']['order_number']); ?></td>
<td class="num"><?php echo $esc($m['order']['status']); ?></td>
<td class="num"><?php echo $fmt($m['order']['final_amount']); ?></td>
<td class="num"><?php echo $esc($m['via']); ?></td>
<td><a href="?order_id=<?php echo (int)$m['order']['id']; ?>">فحص هذا الطلب</a></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
</div>

<?php if ($snap !== null): ?>
<div class="card">
<h2>الطلب #<?php echo (int)$snap['order_id']; ?> (<?php echo $esc($snap['order_number']); ?>)
— <?php echo $applied !== null ? 'بعد التطبيق' : 'تجربة جافة (dry run) — لم يتم تغيير أي شيء بعد'; ?></h2>
<table>
<tr><th>حالة الطلب</th><th>إجمالي الطلب (final_amount)</th><th>المدفوع المخزن على الطلب</th>
<th>المدفوع المحسوب من المدفوعات</th><th>المتبقي المحسوب</th><th>الحالة الصحيحة</th></tr>
<tr>
<td class="num"><?php echo $esc($snap['order']['status'] ?? ''); ?></td>
<td class="num"><?php echo $fmt($snap['total']); ?></td>
<td class="num"><?php echo $fmt($snap['stored_order_paid']); ?></td>
<td class="num"><?php echo $fmt($snap['paid']); ?></td>
<td class="num"><?php echo $fmt($snap['remaining']); ?><?php echo $snap['remaining'] < -0.01 ? ' (مستحق للعميل)' : ''; ?></td>
<td class="num"><?php echo $esc($snap['state']); ?> (<?php echo $esc(yaman_payment_state_label($snap['state'])); ?>)</td>
</tr>
</table>

<?php if ($snap['cancelled']): ?>
<p class="err">هذا الطلب ملغي. لن يتم لمسه ولن يظهر زر تطبيق.</p>
<?php endif; ?>

<h3>الفواتير</h3>
<?php if (!$snap['has_invoice']): ?>
<p class="warn">لا توجد فاتورة لهذا الطلب.</p>
<?php else: ?>
<table>
<tr><th>الفاتورة</th><th>الإجمالي المخزن</th><th>إجمالي الطلب</th><th>الفرق</th>
<th>المدفوع: مخزن ← صحيح</th><th>المتبقي: مخزن ← صحيح</th><th>الحالة: مخزنة ← صحيحة</th></tr>
<?php foreach ($snap['invoices'] as $r): ?>
<tr>
<td>#<?php echo (int)$r['invoice']['id']; ?> (<?php echo $esc($r['invoice']['invoice_number'] ?? ''); ?>)<?php echo $r['cancelled'] ? ' — ملغاة، يتم تخطيها' : ''; ?></td>
<td class="num"><?php echo $fmt($r['stored_total']); ?></td>
<td class="num"><?php echo $fmt($snap['total']); ?></td>
<td class="num"><?php echo $fmt(round($r['stored_total'] - $snap['total'], 2)); ?></td>
<td class="num"><?php echo $fmt($r['stored_paid']); ?> ← <?php echo $fmt($r['expected_paid']); ?></td>
<td class="num"><?php echo $fmt($r['stored_remaining']); ?> ← <?php echo $fmt($r['expected_remaining']); ?></td>
<td class="num"><?php echo $esc($r['stored_status']); ?> ← <?php echo $esc($r['expected_status']); ?>
(<?php echo $esc(yaman_payment_state_label($r['expected_state'])); ?>)</td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<h3>المدفوع مفصّلًا حسب جدول المصدر</h3>
<table>
<tr><th>المصدر</th><th>المجموع المحسوب في المدفوع</th></tr>
<?php foreach ($breakdown['sources'] as $src): ?>
<tr>
<td class="num"><?php echo $esc($src['label']); ?><?php echo $src['exists'] ? '' : ' — الجدول غير موجود في قاعدة البيانات'; ?></td>
<td class="num"><?php echo $fmt($src['sum']); ?></td>
</tr>
<?php endforeach; ?>
<tr>
<td><strong>الإجمالي</strong></td>
<td class="num"><strong><?php echo $fmt($breakdown['total_paid']); ?></strong></td>
</tr>
</table>
<?php if (abs($breakdown['total_paid'] - $snap['paid']) > 0.01): ?>
<p class="warn">تنبيه: مجموع التفصيل أعلاه (<?php echo $fmt($breakdown['total_paid']); ?>)
لا يطابق المدفوع المحسوب (<?php echo $fmt($snap['paid']); ?>). لا تطبّق قبل فهم السبب.</p>
<?php endif; ?>
<?php if ($breakdown['legacy_sum'] > 0.01 || $breakdown['legacy_sum'] < -0.01): ?>
<p class="warn"><strong>تحذير:</strong> توجد مدفوعات legacy بقيمة
<span class="num"><?php echo $fmt($breakdown['legacy_sum']); ?></span> محسوبة ضمن المدفوع.
قبل التطبيق، قارن صفوف <span class="num">payments</span> / <span class="num">order_payments</span>
أدناه بصفوف <span class="num">customer_payments</span> وتأكد أنها ليست نسخًا مكررة من نفس المدفوعات.</p>
<?php endif; ?>

<h3>كل صفوف المدفوعات لهذا الطلب</h3>
<?php $any_rows = false; foreach ($breakdown['sources'] as $src) { if ($src['rows']) { $any_rows = true; } } ?>
<?php if (!$any_rows): ?>
<p>لا توجد أي صفوف مدفوعات لهذا الطلب في أي جدول.</p>
<?php else: ?>
<table>
<tr><th>الجدول</th><th>ID</th><th>رقم الدفعة</th><th>المبلغ</th><th>الطريقة</th><th>التاريخ</th><th>الفاتورة</th><th>محسوبة؟</th></tr>
<?php foreach ($breakdown['sources'] as $src): ?>
<?php foreach ($src['rows'] as $row): ?>
<tr>
<td class="num"><?php echo $esc($row['table']); ?></td>
<td class="num"><?php echo $esc($row['id']); ?></td>
<td class="num"><?php echo $esc($row['number']); ?></td>
<td class="num"><?php echo $fmt($row['amount']); ?></td>
<td class="num"><?php echo $esc($row['method']); ?></td>
<td class="num"><?php echo $esc($row['date']); ?></td>
<td class="num"><?php echo $esc($row['invoice_id']); ?></td>
<td><?php echo $row['excluded'] ? 'لا — فاتورة ملغاة' : 'نعم'; ?></td>
</tr>
<?php endforeach; ?>
<?php endforeach; ?>
</table>
<?php endif; ?>

<?php if ($credit_enum_warning): ?>
<p class="warn"><strong>تحذير عمود الحالة:</strong> الحالة الصحيحة هي
<span class="num">credit</span> (رصيد مستحق للعميل)، لكن عمود
<span class="num">customer_invoices.status</span> من نوع ENUM لا يحتوي على
<span class="num">credit</span>، لذلك ستُحفظ الحالة كـ
<span class="num">partially_paid</span> مع متبقي سالب. هذا السكربت لا ينفّذ ترحيلة العمود.</p>
<?php endif; ?>

<?php if ($applied !== null): ?>
<div class="ok">
<p><strong>تم تطبيق الإصلاح على هذا الطلب فقط.</strong></p>
<?php if ($applied['changes']): ?>
<p>ما تغيّر:</p>
<ul>
<?php foreach ($applied['changes'] as $c): ?>
<li class="num"><?php echo $esc($c); ?></li>
<?php endforeach; ?>
</ul>
<?php else: ?>
<p>لم يتغير أي شيء — كان الطلب سليمًا بالفعل.</p>
<?php endif; ?>
<p>إعادة الفحص بعد التطبيق: المتبقي للإصلاح على هذا الطلب
<strong><?php echo count($applied['remaining_changes']); ?></strong>.
<?php if ($applied['remaining_changes']): ?>
<span class="num"><?php echo $esc(implode('؛ ', $applied['remaining_changes'])); ?></span>
<?php endif; ?></p>
</div>
<?php endif; ?>

<h3>ما سيتغير عند التطبيق</h3>
<?php if ($snap['cancelled']): ?>
<p class="err">طلب ملغي — التطبيق مرفوض.</p>
<?php elseif (!$changes): ?>
<p class="ok">لا يوجد ما يحتاج إصلاح في هذا الطلب. كل القيم المخزنة متفقة مع المدفوعات وإجمالي الطلب.</p>
<?php else: ?>
<ul>
<?php foreach ($changes as $c): ?>
<li class="num"><?php echo $esc($c); ?></li>
<?php endforeach; ?>
</ul>
<p>التطبيق يغيّر هذه الحقول فقط، في معاملة واحدة لهذا الطلب، وبدون أي قيود محاسبية.</p>
<?php endif; ?>

<p style="margin-top:16px">
<button type="button" class="print" onclick="window.print()">طباعة كما هي</button>
<?php if (!$snap['cancelled'] && $changes): ?>
<form method="POST" style="display:inline" onsubmit="return confirm('تطبيق الإصلاح على هذا الطلب فقط؟');">
<input type="hidden" name="csrf_token" value="<?php echo $esc($csrf_token); ?>">
<input type="hidden" name="order_id" value="<?php echo (int)$snap['order_id']; ?>">
<button type="submit" name="apply_one" value="1" class="apply">طبّق الإصلاح على هذا الطلب فقط</button>
</form>
<?php endif; ?>
</p>
</div>
<?php endif; ?>
</body>
</html>
