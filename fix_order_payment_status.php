<?php
/**
 * Repair cached order/invoice paid state.
 *
 * Recomputes, for every order, from source only:
 *   total     = customer_orders.final_amount (incl. shipping, discounts,
 *               coupons, damaged lines — the total the order page shows)
 *   paid      = SUM(customer_payments.amount) over the order's invoices
 *               (+ legacy order_payments / payments rows when present)
 *   remaining = total - paid (negative = credit owed to the customer)
 *   state     = paid / partially_paid / pending / credit
 * and compares it with the stored caches:
 *   customer_orders.paid_amount,
 *   customer_invoices.paid_amount / remaining_amount / status.
 *
 * Default view is a dry run. Applying updates ONLY those stored paid /
 * remaining / status fields, one transaction per order. It changes no line,
 * no total, no customer, no invoice amount and no date, and posts no journal
 * entries (the payments already posted their own). Idempotent: a second run
 * changes nothing. Cancelled orders and cancelled invoices are skipped and
 * never resurrected.
 *
 * Section 2 (separate list, separate apply button) repairs invoices whose
 * stored total_amount disagrees with the order final_amount (the old
 * order-edit sync wrote 1.15 x total excl. shipping): it sets
 * total_amount = order final_amount and tax_amount = 0, exactly as the
 * canonical invoice creation path does, and touches nothing else (not
 * paid, remaining or status). Cancelled invoices/orders are skipped.
 * One transaction per invoice, before/after printed, idempotent, no
 * journal entries.
 *
 * Section 3 shows the customer_invoices.status column type and, if it is
 * an ENUM without 'credit', offers its own apply button for the migration
 * that appends 'credit' preserving existing values, nullability, default
 * and collation exactly as read from the column definition.
 *
 * Admin session only (users.is_admin = 1). No password in the URL.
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

if (empty($_SESSION['fix_order_payment_status_csrf'])) {
    $_SESSION['fix_order_payment_status_csrf'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['fix_order_payment_status_csrf'];

$fmt = function ($n) {
    return number_format((float)$n, 2, '.', ',');
};
$esc = function ($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
};

// ---- collect current state (dry-run data) ----
$collect = function () use ($db) {
    $ids = $db->query("SELECT id FROM customer_orders ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
    $rows = [];
    $checked = 0;
    $wrong = 0;
    $fine = 0;
    $skipped_cancelled = 0;
    $total_mismatches = 0;
    foreach ($ids as $id) {
        $snap = yaman_order_payment_snapshot($db, (int)$id);
        if ($snap === null) {
            continue;
        }
        $checked++;
        foreach ($snap['invoices'] as $r) {
            if ($r['total_mismatch']) {
                $total_mismatches++;
            }
        }
        if ($snap['cancelled']) {
            $skipped_cancelled++;
            continue;
        }
        if ($snap['wrong']) {
            $wrong++;
            $rows[] = $snap;
        } else {
            $fine++;
        }
    }
    return [
        'rows' => $rows, 'checked' => $checked, 'wrong' => $wrong,
        'fine' => $fine, 'skipped_cancelled' => $skipped_cancelled,
        'total_mismatches' => $total_mismatches,
    ];
};

// ---- section 2: invoice totals vs order final_amount ----
$collect_invoice_totals = function () use ($db) {
    $rows = $db->query(
        "SELECT ci.id AS invoice_id, ci.invoice_number, ci.total_amount AS stored_total,
                ci.tax_amount AS stored_tax, ci.status AS invoice_status,
                co.id AS order_id, co.order_number, co.final_amount AS order_final,
                co.status AS order_status
         FROM customer_invoices ci
         JOIN customer_orders co ON co.id = ci.order_id
         ORDER BY ci.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    $wrong_rows = [];
    $checked = 0;
    $skipped_cancelled = 0;
    $largest_abs = 0.0;
    $largest_signed = 0.0;
    foreach ($rows as $r) {
        $checked++;
        $inv_cancelled = in_array(strtolower((string)$r['invoice_status']), ['cancelled', 'canceled'], true);
        $ord_cancelled = in_array(strtolower((string)$r['order_status']), ['cancelled', 'canceled'], true);
        if ($inv_cancelled || $ord_cancelled) {
            $skipped_cancelled++;
            continue;
        }
        $diff = round((float)$r['stored_total'] - (float)$r['order_final'], 2);
        if (abs($diff) > 0.01) {
            $r['difference'] = $diff;
            $wrong_rows[] = $r;
            if (abs($diff) > $largest_abs) {
                $largest_abs = abs($diff);
            }
            if ($diff > $largest_signed) {
                $largest_signed = $diff;
            }
        }
    }
    return [
        'rows' => $wrong_rows, 'checked' => $checked,
        'wrong' => count($wrong_rows), 'skipped_cancelled' => $skipped_cancelled,
        'largest_abs' => $largest_abs, 'largest_signed' => $largest_signed,
    ];
};

// ---- section 3: customer_invoices.status column type ----
$status_column_info = function () use ($db) {
    try {
        $row = $db->query("SHOW FULL COLUMNS FROM customer_invoices LIKE 'status'")
            ->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $row = false;
    }
    if (!$row || !isset($row['Type'])) {
        return ['known' => false, 'type' => '', 'is_enum' => false,
                'has_credit' => false, 'values' => [], 'row' => null];
    }
    $type = (string)$row['Type'];
    $is_enum = stripos($type, 'enum(') === 0;
    $values = [];
    if ($is_enum && preg_match_all("/'((?:[^']|'')*)'/", $type, $m)) {
        foreach ($m[1] as $v) {
            $values[] = str_replace("''", "'", $v);
        }
    }
    return [
        'known' => true, 'type' => $type, 'is_enum' => $is_enum,
        'has_credit' => in_array('credit', $values, true),
        'values' => $values, 'row' => $row,
    ];
};

$csrf_ok = function () use ($csrf_token) {
    if (!isset($_POST['csrf_token']) || !hash_equals($csrf_token, (string)$_POST['csrf_token'])) {
        http_response_code(403);
        echo "طلب غير صالح (CSRF). ارجع وحدّث الصفحة وحاول تاني.";
        exit;
    }
};

$applied_invoice_totals = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_invoice_totals'])) {
    $csrf_ok();
    $before = $collect_invoice_totals();
    $updated = 0;
    $details = [];
    foreach ($before['rows'] as $r) {
        $invoice_id = (int)$r['invoice_id'];
        $db->beginTransaction();
        try {
            // Re-read inside the transaction; only fix if still wrong.
            $stmt = $db->prepare(
                "SELECT ci.invoice_number, ci.total_amount AS stored_total,
                        ci.tax_amount AS stored_tax, ci.status AS invoice_status,
                        co.order_number, co.final_amount AS order_final,
                        co.status AS order_status
                 FROM customer_invoices ci
                 JOIN customer_orders co ON co.id = ci.order_id
                 WHERE ci.id = ?"
            );
            $stmt->execute([$invoice_id]);
            $fresh = $stmt->fetch(PDO::FETCH_ASSOC);
            $skip = !$fresh
                || in_array(strtolower((string)$fresh['invoice_status']), ['cancelled', 'canceled'], true)
                || in_array(strtolower((string)$fresh['order_status']), ['cancelled', 'canceled'], true)
                || abs(round((float)$fresh['stored_total'] - (float)$fresh['order_final'], 2)) <= 0.01;
            if (!$skip) {
                $db->prepare(
                    "UPDATE customer_invoices
                     SET total_amount = ?, tax_amount = 0, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([(float)$fresh['order_final'], $invoice_id]);
                $details[] = [
                    'invoice_number' => $fresh['invoice_number'],
                    'order_number' => $fresh['order_number'],
                    'before' => 'total_amount ' . $fresh['stored_total']
                        . ', tax_amount ' . $fresh['stored_tax'],
                    'after' => 'total_amount ' . $fresh['order_final'] . ', tax_amount 0',
                ];
                $updated++;
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $details[] = [
                'invoice_number' => $r['invoice_number'],
                'order_number' => $r['order_number'],
                'before' => 'خطأ: ' . $e->getMessage(),
                'after' => 'لم يتم التغيير (rollback)',
            ];
        }
    }
    $applied_invoice_totals = ['updated' => $updated, 'details' => $details];
}

$migration_result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_status_migration'])) {
    $csrf_ok();
    $info = $status_column_info();
    if ($info['known'] && $info['is_enum'] && !$info['has_credit']) {
        $row = $info['row'];
        $quote = function ($v) {
            return "'" . str_replace("'", "''", (string)$v) . "'";
        };
        $values = array_merge($info['values'], ['credit']);
        $sql = "ALTER TABLE customer_invoices MODIFY status ENUM("
            . implode(',', array_map($quote, $values)) . ")";
        if (!empty($row['Collation'])) {
            $sql .= " COLLATE " . preg_replace('/[^A-Za-z0-9_]/', '', (string)$row['Collation']);
        }
        $nullable = strtoupper((string)($row['Null'] ?? 'YES')) === 'YES';
        $sql .= $nullable ? " NULL" : " NOT NULL";
        if (($row['Default'] ?? null) !== null) {
            $sql .= " DEFAULT " . $quote($row['Default']);
        } elseif ($nullable) {
            $sql .= " DEFAULT NULL";
        }
        try {
            $db->exec($sql);
            $migration_result = ['ok' => true, 'sql' => $sql];
        } catch (Throwable $e) {
            $migration_result = ['ok' => false, 'sql' => $sql, 'error' => $e->getMessage()];
        }
    } else {
        $migration_result = ['ok' => false, 'sql' => '',
            'error' => 'لا توجد ترحيلة مطلوبة: العمود ليس ENUM بدون credit.'];
    }
}

$applied = null; // ['updated' => int, 'details' => [strings]]
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply'])) {
    $csrf_ok();
    $before = $collect();
    $updated = 0;
    $details = [];
    foreach ($before['rows'] as $snap) {
        $order_id = (int)$snap['order_id'];
        $db->beginTransaction();
        try {
            // Re-read inside the transaction; only fix if still wrong.
            $fresh = yaman_order_payment_snapshot($db, $order_id);
            if ($fresh !== null && $fresh['wrong']) {
                $stored_statuses = [];
                $expected_statuses = [];
                foreach ($fresh['invoices'] as $r) {
                    if ($r['cancelled']) {
                        continue;
                    }
                    $stored_statuses[] = '#' . (int)$r['invoice']['id'] . ': ' . $r['stored_status']
                        . ' (paid ' . $r['stored_paid'] . ', remaining ' . $r['stored_remaining'] . ')';
                    $expected_statuses[] = '#' . (int)$r['invoice']['id'] . ': ' . $r['expected_status']
                        . ' (paid ' . $r['expected_paid'] . ', remaining ' . $r['expected_remaining'] . ')';
                }
                yaman_recompute_order_payment_state($db, $order_id, false);
                $details[] = [
                    'order_id' => $order_id,
                    'order_number' => $fresh['order_number'],
                    'before' => 'order paid_amount ' . $fresh['stored_order_paid'] . '; invoice '
                        . (implode(' | ', $stored_statuses) ?: 'لا توجد فاتورة'),
                    'after' => 'order paid_amount ' . $fresh['paid'] . '; invoice '
                        . (implode(' | ', $expected_statuses) ?: 'لا توجد فاتورة'),
                    'changes' => $fresh['changes'],
                ];
                $updated++;
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $details[] = [
                'order_id' => $order_id,
                'order_number' => $snap['order_number'],
                'before' => 'خطأ: ' . $e->getMessage(),
                'after' => 'لم يتم التغيير (rollback)',
                'changes' => [],
            ];
        }
    }
    $applied = ['updated' => $updated, 'details' => $details];
}

$report = $collect();
$invoice_totals = $collect_invoice_totals();
$status_column = $status_column_info();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>إصلاح حالة دفع الطلبات</title>
<style>
body{font-family:system-ui,sans-serif;background:#f3f4f6;margin:0;padding:24px;color:#111827}
.card{background:#fff;border-radius:12px;padding:20px;max-width:1200px;margin:0 auto 16px;box-shadow:0 1px 4px rgba(0,0,0,.08)}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{border-bottom:1px solid #e5e7eb;padding:8px;text-align:right;vertical-align:top}
th{background:#f9fafb}
.num{direction:ltr;text-align:left;font-variant-numeric:tabular-nums}
button{padding:10px 18px;border:0;border-radius:8px;font-weight:700;cursor:pointer}
.apply{background:#4f46e5;color:#fff}
.print{background:#e5e7eb;color:#111827}
.warn{background:#fffbeb;border:1px solid #f59e0b;border-radius:8px;padding:12px}
.ok{background:#ecfdf5;border:1px solid #10b981;border-radius:8px;padding:12px}
@media print{button{display:none}body{background:#fff;padding:0}}
</style>
</head>
<body>
<div class="card">
<h1>إصلاح حالة دفع الطلبات</h1>
<p>تم فحص <strong><?php echo $report['checked']; ?></strong> طلب:
<strong><?php echo $report['wrong']; ?></strong> يحتاج إصلاح،
<strong><?php echo $report['fine']; ?></strong> سليم<?php if ($report['skipped_cancelled'] > 0): ?>،
<strong><?php echo $report['skipped_cancelled']; ?></strong> ملغي تم تخطيه (لا يتم لمس الطلبات أو الفواتير الملغاة)<?php endif; ?>.</p>
<?php if ($invoice_totals['wrong'] > 0): ?>
<p class="warn">تنبيه: توجد <strong><?php echo $invoice_totals['wrong']; ?></strong> فاتورة مبلغها الإجمالي المخزن (total_amount) مختلف عن إجمالي طلبها.
إصلاحها في القسم الثاني أسفل الصفحة (زر تطبيق مستقل)؛ هذا القسم الأول لا يغيّر مبلغ أي فاتورة.</p>
<?php endif; ?>

<?php if ($applied !== null): ?>
<div class="ok">
<p><strong>تم تطبيق الإصلاح: تم تحديث <?php echo $applied['updated']; ?> طلب.</strong></p>
<?php if ($applied['details']): ?>
<table>
<tr><th>الطلب</th><th>قبل</th><th>بعد</th></tr>
<?php foreach ($applied['details'] as $d): ?>
<tr>
<td>#<?php echo (int)$d['order_id']; ?> (<?php echo $esc($d['order_number']); ?>)</td>
<td class="num"><?php echo $esc($d['before']); ?></td>
<td class="num"><?php echo $esc($d['after']); ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
<p>إعادة الفحص بعد التطبيق: المتبقي للإصلاح <strong><?php echo $report['wrong']; ?></strong>.</p>
</div>
<?php endif; ?>

<?php if ($report['wrong'] === 0): ?>
<p class="ok">لا يوجد ما يحتاج إصلاح. كل الطلبات متفقة مع المدفوعات.</p>
<?php else: ?>
<h2><?php echo $applied !== null ? 'المتبقي بعد التطبيق' : 'تجربة جافة (dry run) — لم يتم تغيير أي شيء بعد'; ?></h2>
<table>
<tr>
<th>الطلب</th><th>الإجمالي</th><th>المدفوع</th><th>المتبقي</th>
<th>الحالة المخزنة</th><th>الحالة الصحيحة</th><th>ما سيتغير</th>
</tr>
<?php foreach ($report['rows'] as $snap): ?>
<?php
    $stored_statuses = [];
    $expected_statuses = [];
    foreach ($snap['invoices'] as $r) {
        if ($r['cancelled']) {
            continue;
        }
        $stored_statuses[] = '#' . (int)$r['invoice']['id'] . ': ' . $r['stored_status'];
        $expected_statuses[] = '#' . (int)$r['invoice']['id'] . ': ' . $r['expected_status']
            . ' (' . yaman_payment_state_label($r['expected_state']) . ')';
    }
    if (!$snap['has_invoice']) {
        $stored_statuses[] = 'لا توجد فاتورة';
        $expected_statuses[] = 'لا توجد فاتورة';
    }
?>
<tr>
<td>#<?php echo (int)$snap['order_id']; ?> (<?php echo $esc($snap['order_number']); ?>)</td>
<td class="num"><?php echo $fmt($snap['total']); ?></td>
<td class="num"><?php echo $fmt($snap['paid']); ?></td>
<td class="num"><?php echo $fmt($snap['remaining']); ?><?php echo $snap['remaining'] < -0.01 ? ' (مستحق للعميل)' : ''; ?></td>
<td class="num"><?php echo $esc(implode(' | ', $stored_statuses)); ?></td>
<td class="num"><?php echo $esc(implode(' | ', $expected_statuses)); ?></td>
<td class="num"><?php echo $esc(implode('؛ ', $snap['changes'])); ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<p style="margin-top:16px">
<button type="button" class="print" onclick="window.print()">طباعة القائمة كما هي</button>
<?php if ($report['wrong'] > 0): ?>
<form method="POST" style="display:inline" onsubmit="return confirm('تطبيق الإصلاح على <?php echo $report['wrong']; ?> طلب؟ سيتم تحديث المدفوع والمتبقي والحالة فقط، بدون أي قيود محاسبية.');">
<input type="hidden" name="csrf_token" value="<?php echo $esc($csrf_token); ?>">
<button type="submit" name="apply" value="1" class="apply">طبّق الإصلاح</button>
</form>
<?php endif; ?>
</p>
</div>

<div class="card">
<h2>القسم الثاني: إصلاح إجمالي الفواتير (total_amount)</h2>
<p>تم فحص <strong><?php echo $invoice_totals['checked']; ?></strong> فاتورة:
<strong><?php echo $invoice_totals['wrong']; ?></strong> إجماليها المخزن مختلف عن إجمالي طلبها<?php if ($invoice_totals['skipped_cancelled'] > 0): ?>،
<strong><?php echo $invoice_totals['skipped_cancelled']; ?></strong> ملغاة (فاتورة أو طلب) تم تخطيها<?php endif; ?>.
<?php if ($invoice_totals['wrong'] > 0): ?>
أكبر فرق (بالقيمة المطلقة): <strong class="num"><?php echo $fmt($invoice_totals['largest_abs']); ?></strong>
(أكبر فرق موجب: <span class="num"><?php echo $fmt($invoice_totals['largest_signed']); ?></span>).
<?php endif; ?></p>
<p>التطبيق يضبط <span class="num">total_amount</span> = إجمالي الطلب و<span class="num">tax_amount</span> = 0 فقط،
ولا يلمس المدفوع أو المتبقي أو الحالة، وبدون أي قيود محاسبية.</p>

<?php if ($applied_invoice_totals !== null): ?>
<div class="ok">
<p><strong>تم تطبيق إصلاح إجمالي الفواتير: تم تحديث <?php echo $applied_invoice_totals['updated']; ?> فاتورة.</strong></p>
<?php if ($applied_invoice_totals['details']): ?>
<table>
<tr><th>الطلب</th><th>الفاتورة</th><th>قبل</th><th>بعد</th></tr>
<?php foreach ($applied_invoice_totals['details'] as $d): ?>
<tr>
<td><?php echo $esc($d['order_number']); ?></td>
<td><?php echo $esc($d['invoice_number']); ?></td>
<td class="num"><?php echo $esc($d['before']); ?></td>
<td class="num"><?php echo $esc($d['after']); ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
<p>إعادة الفحص بعد التطبيق: المتبقي لإصلاح إجمالي الفواتير <strong><?php echo $invoice_totals['wrong']; ?></strong>.</p>
</div>
<?php endif; ?>

<?php if ($invoice_totals['wrong'] === 0): ?>
<p class="ok">لا توجد فواتير تحتاج إصلاح إجمالي. كل الفواتير متفقة مع إجمالي طلباتها.</p>
<?php else: ?>
<h3><?php echo $applied_invoice_totals !== null ? 'المتبقي بعد التطبيق' : 'تجربة جافة (dry run) — لم يتم تغيير أي شيء بعد'; ?></h3>
<table>
<tr>
<th>رقم الطلب</th><th>رقم الفاتورة</th><th>الإجمالي المخزن</th>
<th>إجمالي الطلب</th><th>الفرق</th>
</tr>
<?php foreach ($invoice_totals['rows'] as $r): ?>
<tr>
<td><?php echo $esc($r['order_number']); ?></td>
<td><?php echo $esc($r['invoice_number']); ?></td>
<td class="num"><?php echo $fmt($r['stored_total']); ?></td>
<td class="num"><?php echo $fmt($r['order_final']); ?></td>
<td class="num"><?php echo $fmt($r['difference']); ?></td>
</tr>
<?php endforeach; ?>
</table>
<?php endif; ?>

<p style="margin-top:16px">
<button type="button" class="print" onclick="window.print()">طباعة القائمة كما هي</button>
<?php if ($invoice_totals['wrong'] > 0): ?>
<form method="POST" style="display:inline" onsubmit="return confirm('تطبيق إصلاح إجمالي الفواتير على <?php echo $invoice_totals['wrong']; ?> فاتورة؟ سيتم ضبط total_amount على إجمالي الطلب و tax_amount على 0 فقط، بدون أي قيود محاسبية.');">
<input type="hidden" name="csrf_token" value="<?php echo $esc($csrf_token); ?>">
<button type="submit" name="apply_invoice_totals" value="1" class="apply">طبّق إصلاح إجمالي الفواتير</button>
</form>
<?php endif; ?>
</p>
</div>

<div class="card">
<h2>القسم الثالث: نوع عمود حالة الفاتورة (customer_invoices.status)</h2>
<?php if ($migration_result !== null): ?>
<?php if ($migration_result['ok']): ?>
<p class="ok"><strong>تم تطبيق ترحيلة عمود الحالة.</strong>
<span class="num"><?php echo $esc($migration_result['sql']); ?></span></p>
<?php else: ?>
<p class="warn"><strong>لم يتم تطبيق ترحيلة عمود الحالة:</strong>
<?php echo $esc($migration_result['error'] ?? ''); ?>
<?php if (!empty($migration_result['sql'])): ?><span class="num"><?php echo $esc($migration_result['sql']); ?></span><?php endif; ?></p>
<?php endif; ?>
<?php endif; ?>
<?php if (!$status_column['known']): ?>
<p class="warn">تعذّر قراءة نوع عمود <span class="num">customer_invoices.status</span> من قاعدة البيانات الحالية.</p>
<?php elseif (!$status_column['is_enum']): ?>
<p class="ok">نوع العمود: <span class="num"><?php echo $esc($status_column['type']); ?></span> — ليس ENUM،
لذلك تُحفظ حالة <span class="num">credit</span> مباشرة ولا توجد ترحيلة مطلوبة.</p>
<?php elseif ($status_column['has_credit']): ?>
<p class="ok">نوع العمود: <span class="num"><?php echo $esc($status_column['type']); ?></span> —
يحتوي بالفعل على <span class="num">credit</span>، ولا توجد ترحيلة مطلوبة.</p>
<?php else: ?>
<p class="warn">نوع العمود: <span class="num"><?php echo $esc($status_column['type']); ?></span> —
ENUM لا يحتوي على <span class="num">credit</span>، لذلك تُحفظ حالة الرصيد المستحق للعميل مؤقتًا
كـ <span class="num">partially_paid</span> مع متبقي سالب. الترحيلة التالية تضيف
<span class="num">credit</span> مع الحفاظ على القيم الحالية و<span class="num">NULL</span>/القيمة الافتراضية كما هي:</p>
<p class="num">ALTER TABLE customer_invoices MODIFY status ENUM(<?php echo $esc(implode(',', array_map(function ($v) { return "'" . $v . "'"; }, array_merge($status_column['values'], ['credit'])))); ?>) …</p>
<form method="POST" onsubmit="return confirm('تطبيق ترحيلة عمود الحالة لإضافة credit؟');">
<input type="hidden" name="csrf_token" value="<?php echo $esc($csrf_token); ?>">
<button type="submit" name="apply_status_migration" value="1" class="apply">طبّق ترحيلة عمود الحالة (إضافة credit)</button>
</form>
<?php endif; ?>
</div>
</body>
</html>
