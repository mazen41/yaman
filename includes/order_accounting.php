<?php
// includes/order_accounting.php
//
// Core order-accounting helper (damaged-items fix, slice 1).
//
// Contract for every public function here:
//   * Caller owns the transaction. These functions never begin/commit/roll
//     back; a failure throws and the caller's rollback undoes everything,
//     including any account/setting row an ensure function just created.
//   * Throw, never swallow. No inner catch turns a journal failure into an
//     error_log while the order save commits (the original data-loss bug:
//     edit.php deleted the revenue entry, create_journal_entry threw on the
//     missing damaged debit, the catch logged it, the delete committed).
//   * Resolve every account BEFORE posting anything, so a missing mapping
//     fails before a single journal line exists.
//   * Sale entries are synced by ADJUSTMENT, never delete-and-recreate:
//     the desired signed (debit-positive) net per account is compared with
//     the current net of source ('orders', order_id) entries and only the
//     difference is posted. History stays intact and re-running is a no-op.
//   * SQLite-testable: driver is probed, MySQL-only syntax (FOR UPDATE,
//     ON DUPLICATE KEY UPDATE, INFORMATION_SCHEMA) is guarded by driver,
//     and optional tables/columns are probed instead of assumed.
//
// Account map (setting first, code fallback):
//   AR        default_accounts_receivable_id / 1230  asset
//   sales     default_sales_revenue_id       / 4100  revenue
//   discount  default_sales_discount_id      / 4900  any type (expense/contra)
//   shipping  default_shipping_revenue_id    / (none; unresolved folds into sales)
//   cash      default_cash_account_id        / 1201  asset
//   due       default_customer_due_liability_id / 2200 liability (ensured)
//   damaged   default_damaged_expense_account_id / child of 5000 (ensured)
//
// Customer credit model:
//   paid_net   = SUM(customer_payments via the order's invoices)
//                + legacy payments/order_payments when those tables exist.
//                Negative settlement rows are included, so they reduce it.
//   owed       = max(paid_net - final_amount, 0)
//                - refund allocations that have no settlement payment row.
//   settled    = ABS(SUM(negative customer_payments))
//                + refund allocations that have no settlement payment row.
//   The 'order_credit' journal reclass keeps net Cr2200 = owed + settled,
//   so after the Dr2200 settlement entries the 2200 balance equals owed.

if (!function_exists('create_journal_entry')) {
    $yaman_oa_accounting_functions = __DIR__ . '/accounting_functions.php';
    if (is_file($yaman_oa_accounting_functions)) {
        require_once $yaman_oa_accounting_functions;
    }
    unset($yaman_oa_accounting_functions);
}

if (!function_exists('yaman_resolve_account_id')) {

/* ------------------------------------------------------------------ */
/* Small internal utilities                                            */
/* ------------------------------------------------------------------ */

/** Arabic-Indic (٠-٩) and Persian (۰-۹) digits -> Western 0-9. */
function yaman_oa_normalize_digits($value): string
{
    if (function_exists('normalizeArabicDigits')) {
        return normalizeArabicDigits($value);
    }
    return strtr((string)$value, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ]);
}

function yaman_oa_driver(PDO $db): string
{
    return (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function yaman_oa_round($amount): float
{
    return round((float)$amount, 2);
}

/** Probe a table without assuming MySQL. Throws only on real DB errors. */
function yaman_oa_table_exists(PDO $db, string $table): bool
{
    $driver = yaman_oa_driver($db);
    if ($driver === 'sqlite') {
        $stmt = $db->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }
    if ($driver === 'mysql') {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
        );
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }
    // Unknown driver: try a zero-row select and treat failure as absent.
    try {
        $db->query("SELECT 1 FROM {$table} WHERE 1 = 0");
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** @return string[] column names of $table (empty when the table is absent) */
function yaman_oa_columns(PDO $db, string $table): array
{
    $driver = yaman_oa_driver($db);
    if ($driver === 'sqlite') {
        $rows = $db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) { return (string)$r['name']; }, $rows);
    }
    if ($driver === 'mysql') {
        $stmt = $db->prepare(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
        );
        $stmt->execute([$table]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    try {
        $stmt = $db->query("SELECT * FROM {$table} WHERE 1 = 0");
        $cols = [];
        for ($i = 0; $i < $stmt->columnCount(); $i++) {
            $meta = $stmt->getColumnMeta($i);
            if (!empty($meta['name'])) {
                $cols[] = (string)$meta['name'];
            }
        }
        return $cols;
    } catch (Throwable $e) {
        return [];
    }
}

function yaman_oa_column_exists(PDO $db, string $table, string $column): bool
{
    return in_array($column, yaman_oa_columns($db, $table), true);
}

/** Setting value as a positive int id, or null. Absent table -> null. */
function yaman_oa_setting_id(PDO $db, string $key): ?int
{
    if (!yaman_oa_table_exists($db, 'accounting_settings')) {
        return null;
    }
    $stmt = $db->prepare("SELECT setting_value FROM accounting_settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    if ($value === false || $value === null || trim((string)$value) === '') {
        return null;
    }
    $id = (int)$value;
    return $id > 0 ? $id : null;
}

/**
 * Persist an accounting setting (upsert). No-op when the table is absent.
 * MySQL uses the same ON DUPLICATE KEY UPDATE as modules/accounting/settings.php
 * (which implies UNIQUE(setting_key)); other drivers select-then-write so a
 * missing unique constraint cannot break the upsert.
 */
function yaman_oa_persist_setting(PDO $db, string $key, int $accountId): void
{
    if (!yaman_oa_table_exists($db, 'accounting_settings')) {
        return;
    }
    if (yaman_oa_driver($db) === 'mysql') {
        $db->prepare(
            "INSERT INTO accounting_settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        )->execute([$key, (string)$accountId]);
        return;
    }
    $stmt = $db->prepare("SELECT COUNT(*) FROM accounting_settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    if ((int)$stmt->fetchColumn() > 0) {
        $db->prepare("UPDATE accounting_settings SET setting_value = ? WHERE setting_key = ?")
           ->execute([(string)$accountId, $key]);
    } else {
        $db->prepare("INSERT INTO accounting_settings (setting_key, setting_value) VALUES (?, ?)")
           ->execute([$key, (string)$accountId]);
    }
}

/** One account row by id, or null. */
function yaman_oa_account_by_id(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("SELECT * FROM accounts WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * All account rows whose normalized code equals $code (Arabic digits in the
 * stored code are normalized in PHP, so a legacy '٥٠٠٠' row still matches).
 */
function yaman_oa_accounts_by_code(PDO $db, string $code): array
{
    $wanted = trim(yaman_oa_normalize_digits($code));
    $rows = $db->query("SELECT * FROM accounts")->fetchAll(PDO::FETCH_ASSOC);
    $matches = [];
    foreach ($rows as $row) {
        if (trim(yaman_oa_normalize_digits($row['code'] ?? '')) === $wanted) {
            $matches[] = $row;
        }
    }
    return $matches;
}

/**
 * Insert an account using only the columns that exist (accounts DDL:
 * code/name/type/parent_id/currency/initial_balance/current_balance/
 * description/is_active/created_by). Returns the new id.
 */
function yaman_oa_insert_account(PDO $db, array $fields): int
{
    $available = yaman_oa_columns($db, 'accounts');
    $defaults = [
        'currency' => 'YER',
        'initial_balance' => 0,
        'current_balance' => 0,
        'is_active' => 1,
    ];
    $data = array_merge($defaults, $fields);
    $cols = [];
    $params = [];
    foreach ($data as $col => $value) {
        if (in_array($col, $available, true)) {
            $cols[] = $col;
            $params[] = $value;
        }
    }
    if (!$cols) {
        throw new Exception('جدول الحسابات (accounts) غير موجود أو بلا أعمدة معروفة.');
    }
    $placeholders = implode(',', array_fill(0, count($cols), '?'));
    $db->prepare("INSERT INTO accounts (" . implode(',', $cols) . ") VALUES ({$placeholders})")
       ->execute($params);
    return (int)$db->lastInsertId();
}

function yaman_oa_is_duplicate_key(Throwable $e): bool
{
    return (string)$e->getCode() === '23000'
        || stripos($e->getMessage(), 'duplicate') !== false
        || stripos($e->getMessage(), 'unique') !== false;
}

/** Fetch an order row or throw. */
function yaman_oa_fetch_order(PDO $db, int $orderId): array
{
    $stmt = $db->prepare("SELECT * FROM customer_orders WHERE id = ?");
    $stmt->execute([$orderId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new Exception("الطلب رقم {$orderId} غير موجود. / Order {$orderId} not found.");
    }
    return $order;
}

function yaman_oa_order_label(array $order): string
{
    $number = trim((string)($order['order_number'] ?? ''));
    return $number !== '' ? $number : (string)($order['id'] ?? '');
}

/* ------------------------------------------------------------------ */
/* Account resolution                                                  */
/* ------------------------------------------------------------------ */

/**
 * Resolve an account id: setting first (only when it points at an existing
 * account of the expected type), else exact code lookup with Arabic-digit
 * normalization. Returns null when neither resolves; throws only when the
 * code matches more than one account of the expected type (listing the ids)
 * instead of silently picking one.
 */
function yaman_resolve_account_id(PDO $db, ?string $settingKey = null, ?string $code = null, ?string $expectedType = null): ?int
{
    if ($settingKey !== null && $settingKey !== '') {
        $settingId = yaman_oa_setting_id($db, $settingKey);
        if ($settingId !== null) {
            $account = yaman_oa_account_by_id($db, $settingId);
            if ($account && ($expectedType === null || (string)$account['type'] === $expectedType)) {
                return $settingId;
            }
            // Stale id or wrong type: fall through to the code lookup.
        }
    }

    if ($code !== null && trim($code) !== '') {
        $matches = yaman_oa_accounts_by_code($db, $code);
        if ($expectedType !== null) {
            $matches = array_values(array_filter($matches, function ($row) use ($expectedType) {
                return (string)($row['type'] ?? '') === $expectedType;
            }));
        }
        if (count($matches) > 1) {
            $ids = implode(', ', array_map(function ($row) { return (int)$row['id']; }, $matches));
            throw new Exception(
                "يوجد أكثر من حساب بالرمز {$code} (المعرفات: {$ids})؛ صحّح دليل الحسابات أولاً. " .
                "/ Duplicate account code {$code} (ids: {$ids})."
            );
        }
        if (count($matches) === 1) {
            return (int)$matches[0]['id'];
        }
    }

    return null;
}

/** Like yaman_resolve_account_id, but throws a clear Arabic/English error. */
function yaman_require_account_id(PDO $db, ?string $settingKey = null, ?string $code = null, ?string $expectedType = null, ?string $label = null): int
{
    $id = yaman_resolve_account_id($db, $settingKey, $code, $expectedType);
    if ($id === null) {
        $what = $label !== null && $label !== '' ? $label : 'الحساب المحاسبي';
        $detail = [];
        if ($settingKey) {
            $detail[] = "setting {$settingKey}";
        }
        if ($code) {
            $detail[] = "code {$code}";
        }
        if ($expectedType) {
            $detail[] = "type {$expectedType}";
        }
        throw new Exception(
            "تعذّر تحديد {$what} (" . implode(', ', $detail) . ")؛ راجع إعدادات الربط المحاسبي ودليل الحسابات. " .
            "/ Could not resolve account (" . implode(', ', $detail) . ")."
        );
    }
    return $id;
}

/**
 * Idempotently ensure the damaged-products expense sub-account:
 * setting fast path, else parent 5000 المصروفات (created if absent, throw
 * if present with a wrong type), else reuse/reactivate the child named
 * المنتجات التالفة under that parent, else insert it at the first free
 * code 5001-5099 (is_active=1, currency YER) and persist the setting.
 */
function yaman_ensure_damaged_expense_account_id(PDO $db, ?int $userId = null): int
{
    $fromSetting = yaman_resolve_account_id($db, 'default_damaged_expense_account_id', null, 'expense');
    if ($fromSetting !== null) {
        return $fromSetting;
    }

    // Parent 5000: detect a wrong-type row instead of creating a duplicate.
    $parents = yaman_oa_accounts_by_code($db, '5000');
    if (count($parents) > 1) {
        $ids = implode(', ', array_map(function ($row) { return (int)$row['id']; }, $parents));
        throw new Exception("يوجد أكثر من حساب بالرمز 5000 (المعرفات: {$ids}). / Duplicate account code 5000 (ids: {$ids}).");
    }
    if (count($parents) === 1) {
        if ((string)$parents[0]['type'] !== 'expense') {
            throw new Exception(
                "الحساب 5000 موجود لكن نوعه {$parents[0]['type']} وليس مصروفات (expense)؛ لن يتم إنشاء حساب تالف تحته. " .
                "/ Account 5000 exists with type {$parents[0]['type']}, expected expense."
            );
        }
        $parentId = (int)$parents[0]['id'];
    } else {
        try {
            $parentId = yaman_oa_insert_account($db, [
                'code' => '5000',
                'name' => 'المصروفات',
                'type' => 'expense',
                'parent_id' => null,
                'description' => 'حساب المصروفات الرئيسي (أُنشئ تلقائياً لحساب المنتجات التالفة)',
                'created_by' => $userId,
            ]);
        } catch (Throwable $e) {
            if (!yaman_oa_is_duplicate_key($e)) {
                throw $e;
            }
            $parentId = yaman_require_account_id($db, null, '5000', 'expense', 'حساب المصروفات 5000');
        }
    }

    // Serialize concurrent ensures on the parent row (MySQL only).
    if (yaman_oa_driver($db) === 'mysql') {
        $stmt = $db->prepare("SELECT id FROM accounts WHERE id = ? FOR UPDATE");
        $stmt->execute([$parentId]);
        $stmt->fetchColumn();
    }

    $findChild = function () use ($db, $parentId) {
        $stmt = $db->prepare(
            "SELECT * FROM accounts WHERE parent_id = ? AND name = ? AND type = 'expense' ORDER BY id ASC"
        );
        $stmt->execute([$parentId, 'المنتجات التالفة']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    };

    $child = $findChild();
    if ($child) {
        $childId = (int)$child['id'];
        if (array_key_exists('is_active', $child) && (int)$child['is_active'] !== 1) {
            $db->prepare("UPDATE accounts SET is_active = 1 WHERE id = ?")->execute([$childId]);
        }
        yaman_oa_persist_setting($db, 'default_damaged_expense_account_id', $childId);
        return $childId;
    }

    $usedCodes = [];
    foreach ($db->query("SELECT code FROM accounts")->fetchAll(PDO::FETCH_COLUMN) as $existingCode) {
        $usedCodes[trim(yaman_oa_normalize_digits($existingCode))] = true;
    }
    $freeCode = null;
    for ($candidate = 5001; $candidate <= 5099; $candidate++) {
        if (!isset($usedCodes[(string)$candidate])) {
            $freeCode = (string)$candidate;
            break;
        }
    }
    if ($freeCode === null) {
        throw new Exception('لا يوجد رمز حر بين 5001 و5099 لحساب المنتجات التالفة. / No free code in 5001-5099 for the damaged-products account.');
    }

    try {
        $childId = yaman_oa_insert_account($db, [
            'code' => $freeCode,
            'name' => 'المنتجات التالفة',
            'type' => 'expense',
            'parent_id' => $parentId,
            'description' => 'مصروف المنتجات التالفة/المنتهية على الطلبات (أُنشئ تلقائياً)',
            'created_by' => $userId,
        ]);
    } catch (Throwable $e) {
        if (!yaman_oa_is_duplicate_key($e)) {
            throw $e;
        }
        $raced = $findChild();
        if (!$raced) {
            throw $e;
        }
        $childId = (int)$raced['id'];
    }

    yaman_oa_persist_setting($db, 'default_damaged_expense_account_id', $childId);
    return $childId;
}

/**
 * Idempotently ensure the customer-due liability account 2200
 * مبالغ مستحقة للعملاء (setting first, then code, else create + persist).
 */
function yaman_ensure_customer_due_account_id(PDO $db, ?int $userId = null): int
{
    $resolved = yaman_resolve_account_id($db, 'default_customer_due_liability_id', '2200', 'liability');
    if ($resolved !== null) {
        yaman_oa_persist_setting($db, 'default_customer_due_liability_id', $resolved);
        return $resolved;
    }

    $existing = yaman_oa_accounts_by_code($db, '2200');
    if (count($existing) > 0) {
        $types = implode(', ', array_map(function ($row) {
            return '#' . (int)$row['id'] . ':' . (string)$row['type'];
        }, $existing));
        throw new Exception(
            "الحساب 2200 موجود لكنه ليس التزاماً (liability): {$types}. " .
            "/ Account 2200 exists but is not a liability: {$types}."
        );
    }

    try {
        $id = yaman_oa_insert_account($db, [
            'code' => '2200',
            'name' => 'مبالغ مستحقة للعملاء',
            'type' => 'liability',
            'parent_id' => null,
            'description' => 'مبالغ مستحقة للعملاء عن زيادة الدفع/المنتجات التالفة',
            'created_by' => $userId,
        ]);
    } catch (Throwable $e) {
        if (!yaman_oa_is_duplicate_key($e)) {
            throw $e;
        }
        $id = yaman_require_account_id($db, null, '2200', 'liability', 'حساب مبالغ مستحقة للعملاء 2200');
    }

    yaman_oa_persist_setting($db, 'default_customer_due_liability_id', $id);
    return $id;
}

/**
 * Resolve the order account map. $needs flags: damaged, due, cash.
 * AR and sales are always required; discount/shipping resolve to null when
 * unmapped (callers decide whether that is fatal for the amounts at hand).
 */
function yaman_order_account_map(PDO $db, array $needs = [], ?int $userId = null): array
{
    $map = [
        'ar' => yaman_require_account_id($db, 'default_accounts_receivable_id', '1230', 'asset', 'حساب العملاء (الذمم المدينة)'),
        'sales' => yaman_require_account_id($db, 'default_sales_revenue_id', '4100', 'revenue', 'حساب إيرادات المبيعات'),
        'discount' => yaman_resolve_account_id($db, 'default_sales_discount_id', '4900', null),
        'shipping' => yaman_resolve_account_id($db, 'default_shipping_revenue_id', null, null),
        'cash' => null,
        'due' => null,
        'damaged' => null,
    ];
    if (!empty($needs['cash'])) {
        $map['cash'] = yaman_require_account_id($db, 'default_cash_account_id', '1201', 'asset', 'حساب الصندوق (الكاش)');
    }
    if (!empty($needs['due'])) {
        $map['due'] = yaman_ensure_customer_due_account_id($db, $userId);
    }
    if (!empty($needs['damaged'])) {
        $map['damaged'] = yaman_ensure_damaged_expense_account_id($db, $userId);
    }
    return $map;
}

/* ------------------------------------------------------------------ */
/* Order money figures                                                 */
/* ------------------------------------------------------------------ */

/** SUM(order_damaged_items.price) for the order; 0 when the table is absent. */
function yaman_order_damaged_total(PDO $db, int $orderId): float
{
    if (!yaman_oa_table_exists($db, 'order_damaged_items')) {
        return 0.0;
    }
    $stmt = $db->prepare("SELECT COALESCE(SUM(price), 0) FROM order_damaged_items WHERE order_id = ?");
    $stmt->execute([$orderId]);
    return yaman_oa_round($stmt->fetchColumn());
}

/**
 * Net paid for the order: customer_payments over its non-cancelled invoices
 * plus legacy payments (via invoice) and order_payments (via order) when
 * those tables exist — mirroring includes/order_payment_state.php.
 * Negative settlement rows subtract.
 */
function yaman_order_paid_net(PDO $db, int $orderId): float
{
    $paid = 0.0;
    $invoiceStatusGuard = yaman_oa_column_exists($db, 'customer_invoices', 'status')
        ? " AND COALESCE(ci.status, '') <> 'cancelled'"
        : '';

    if (yaman_oa_table_exists($db, 'customer_payments') && yaman_oa_table_exists($db, 'customer_invoices')) {
        $stmt = $db->prepare(
            "SELECT COALESCE(SUM(cp.amount), 0)
             FROM customer_payments cp
             JOIN customer_invoices ci ON ci.id = cp.invoice_id
             WHERE ci.order_id = ?{$invoiceStatusGuard}"
        );
        $stmt->execute([$orderId]);
        $paid += (float)$stmt->fetchColumn();
    }
    if (yaman_oa_table_exists($db, 'payments') && yaman_oa_table_exists($db, 'customer_invoices')) {
        $stmt = $db->prepare(
            "SELECT COALESCE(SUM(p.amount), 0)
             FROM payments p
             JOIN customer_invoices ci ON ci.id = p.invoice_id
             WHERE ci.order_id = ?{$invoiceStatusGuard}"
        );
        $stmt->execute([$orderId]);
        $paid += (float)$stmt->fetchColumn();
    }
    if (yaman_oa_table_exists($db, 'order_payments')) {
        $stmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM order_payments WHERE order_id = ?");
        $stmt->execute([$orderId]);
        $paid += (float)$stmt->fetchColumn();
    }
    return yaman_oa_round($paid);
}

/**
 * Refund allocations for the order that have NO settlement payment row
 * (column absent counts as none). These already paid the customer outside
 * the negative-payment mechanism, so they reduce what is still owed.
 */
function yaman_order_allocations_without_settlement(PDO $db, int $orderId): float
{
    if (!yaman_oa_table_exists($db, 'customer_refund_allocations')) {
        return 0.0;
    }
    $guard = yaman_oa_column_exists($db, 'customer_refund_allocations', 'settlement_payment_id')
        ? " AND settlement_payment_id IS NULL"
        : '';
    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM customer_refund_allocations WHERE order_id = ?{$guard}"
    );
    $stmt->execute([$orderId]);
    return yaman_oa_round($stmt->fetchColumn());
}

/**
 * Total already settled back to the customer for this order:
 * ABS(negative customer_payments) + allocations without a settlement row.
 */
function yaman_order_settled_total(PDO $db, int $orderId): float
{
    $settled = 0.0;
    if (yaman_oa_table_exists($db, 'customer_payments') && yaman_oa_table_exists($db, 'customer_invoices')) {
        $invoiceStatusGuard = yaman_oa_column_exists($db, 'customer_invoices', 'status')
            ? " AND COALESCE(ci.status, '') <> 'cancelled'"
            : '';
        $stmt = $db->prepare(
            "SELECT COALESCE(SUM(cp.amount), 0)
             FROM customer_payments cp
             JOIN customer_invoices ci ON ci.id = cp.invoice_id
             WHERE ci.order_id = ? AND cp.amount < 0{$invoiceStatusGuard}"
        );
        $stmt->execute([$orderId]);
        $settled += abs((float)$stmt->fetchColumn());
    }
    $settled += yaman_order_allocations_without_settlement($db, $orderId);
    return yaman_oa_round($settled);
}

/**
 * Credit still owed to the customer on this order.
 * $order may be an order row array or an order id.
 * owed = max(paid_net - final_amount, 0) - allocations_without_settlement_row,
 * floored at 0. (Negative settlement rows already reduced paid_net.)
 */
function yaman_order_credit_owed(PDO $db, $order): float
{
    if (is_array($order)) {
        $orderId = (int)($order['id'] ?? 0);
        $final = (float)($order['final_amount'] ?? 0);
        if ($orderId <= 0) {
            throw new Exception('بيانات الطلب ناقصة لحساب الرصيد المستحق. / Order row without id.');
        }
    } else {
        $orderId = (int)$order;
        $row = yaman_oa_fetch_order($db, $orderId);
        $final = (float)($row['final_amount'] ?? 0);
    }
    $owed = max(yaman_order_paid_net($db, $orderId) - $final, 0.0)
        - yaman_order_allocations_without_settlement($db, $orderId);
    return yaman_oa_round(max($owed, 0.0));
}

/* ------------------------------------------------------------------ */
/* Journal sync helpers                                                */
/* ------------------------------------------------------------------ */

/**
 * Current signed net (debit-positive) per account for one journal source,
 * plus the entry count: ['net' => [account_id => amount], 'entries' => n]
 */
function yaman_oa_journal_net_by_source(PDO $db, string $sourceModule, int $sourceId): array
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM journal_entries WHERE source_module = ? AND source_id = ?");
    $stmt->execute([$sourceModule, $sourceId]);
    $entries = (int)$stmt->fetchColumn();

    $stmt = $db->prepare(
        "SELECT jei.account_id,
                SUM(CASE WHEN jei.type = 'debit' THEN jei.amount ELSE -jei.amount END) AS net
         FROM journal_entry_items jei
         JOIN journal_entries je ON je.id = jei.entry_id
         WHERE je.source_module = ? AND je.source_id = ?
         GROUP BY jei.account_id"
    );
    $stmt->execute([$sourceModule, $sourceId]);
    $net = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $net[(int)$row['account_id']] = yaman_oa_round($row['net']);
    }
    return ['net' => $net, 'entries' => $entries];
}

function yaman_oa_journal_exists(PDO $db, string $sourceModule, int $sourceId): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM journal_entries WHERE source_module = ? AND source_id = ?");
    $stmt->execute([$sourceModule, $sourceId]);
    return (int)$stmt->fetchColumn() > 0;
}

/** Post one balanced entry from a signed debit-positive map. */
function yaman_oa_post_signed(PDO $db, string $date, string $description, array $signedByAccount, string $sourceModule, int $sourceId, int $userId): int
{
    $items = [];
    foreach ($signedByAccount as $accountId => $signed) {
        $signed = yaman_oa_round($signed);
        if (abs($signed) <= 0.005) {
            continue;
        }
        $items[] = [
            'account_id' => (int)$accountId,
            'type' => $signed > 0 ? 'debit' : 'credit',
            'amount' => abs($signed),
        ];
    }
    if (!$items) {
        throw new Exception('لا توجد سطور قيد للترحيل. / No journal lines to post.');
    }
    return create_journal_entry($db, $date, $description, $items, $sourceModule, $sourceId, $userId);
}

/* ------------------------------------------------------------------ */
/* Sale entry sync (adjustment, never delete)                          */
/* ------------------------------------------------------------------ */

/**
 * Sync the order revenue entry to the order's current figures.
 *
 * Desired signed map: Dr AR = final_amount, Dr discount, Dr damaged expense,
 * Cr sales = subtotal, Cr shipping = shipping (folded into sales when no
 * shipping account is mapped). Discount is discount_amount +
 * additional_discount, unless the identity
 * subtotal - damaged - discount + shipping != final, in which case discount
 * becomes the plug subtotal - damaged + shipping - final.
 *
 * No existing entry -> post the full desired entry ("إيراد الطلب رقم X").
 * Existing entries  -> post only the difference ("تعديل إيراد الطلب رقم X").
 * A legacy partial/unbalanced current net makes the difference unbalanced;
 * the imbalance is plugged into the discount line and noted in the text.
 */
function yaman_sync_order_sale_entry(PDO $db, int $orderId, int $userId, ?string $date = null): array
{
    $order = yaman_oa_fetch_order($db, $orderId);
    $date = $date ?: date('Y-m-d');

    $subtotal = yaman_oa_round($order['subtotal_amount'] ?? $order['subtotal'] ?? 0);
    $shipping = yaman_oa_round($order['shipping_cost'] ?? 0);
    $final = yaman_oa_round($order['final_amount'] ?? 0);
    $damaged = yaman_order_damaged_total($db, $orderId);
    $discount = yaman_oa_round(
        (float)($order['discount_amount'] ?? 0) + (float)($order['additional_discount'] ?? 0)
    );
    if (abs($subtotal - $damaged - $discount + $shipping - $final) > 0.01) {
        $discount = yaman_oa_round($subtotal - $damaged + $shipping - $final);
    }

    // Resolve everything before posting (damaged account only when used).
    $map = yaman_order_account_map($db, ['damaged' => $damaged > 0.01], $userId);

    $desired = [];
    $addDesired = function (?int $accountId, float $signed) use (&$desired) {
        if ($accountId === null) {
            return;
        }
        $desired[$accountId] = yaman_oa_round(($desired[$accountId] ?? 0) + $signed);
    };
    $addDesired($map['ar'], $final);
    if ($map['discount'] !== null) {
        $addDesired($map['discount'], $discount);
    } elseif (abs($discount) > 0.005) {
        // Needed for a non-zero discount: fail before posting anything.
        yaman_require_account_id($db, 'default_sales_discount_id', '4900', null, 'حساب الخصم المسموح به');
    }
    if ($damaged > 0.01) {
        $addDesired($map['damaged'], $damaged);
    }
    if ($map['shipping'] !== null) {
        $addDesired($map['sales'], -$subtotal);
        $addDesired($map['shipping'], -$shipping);
    } else {
        $addDesired($map['sales'], -($subtotal + $shipping));
    }

    $current = yaman_oa_journal_net_by_source($db, 'orders', $orderId);

    $diff = [];
    $accountIds = array_unique(array_merge(array_keys($desired), array_keys($current['net'])));
    foreach ($accountIds as $accountId) {
        $delta = yaman_oa_round(($desired[$accountId] ?? 0) - ($current['net'][$accountId] ?? 0));
        if (abs($delta) > 0.005) {
            $diff[(int)$accountId] = $delta;
        }
    }

    $result = [
        'action' => 'noop',
        'entry_id' => null,
        'order_id' => $orderId,
        'final_amount' => $final,
        'subtotal' => $subtotal,
        'discount' => $discount,
        'damaged_total' => $damaged,
        'shipping' => $shipping,
        'desired' => $desired,
        'current' => $current['net'],
        'diff' => $diff,
        'accounts' => $map,
    ];
    if (!$diff) {
        return $result;
    }

    $imbalance = yaman_oa_round(array_sum($diff));
    $plugNote = '';
    if (abs($imbalance) > 0.005) {
        $discountId = $map['discount']
            ?: yaman_require_account_id($db, 'default_sales_discount_id', '4900', null, 'حساب الخصم المسموح به (تسوية فرق قيد سابق)');
        $diff[$discountId] = yaman_oa_round(($diff[$discountId] ?? 0) - $imbalance);
        if (abs($diff[$discountId]) <= 0.005) {
            unset($diff[$discountId]);
        }
        $plugNote = ' (تسوية فرق قيد سابق ' . number_format($imbalance, 2) . ')';
        $result['diff'] = $diff;
        $result['plug'] = $imbalance;
        if (!$diff) {
            return $result;
        }
    }

    $label = yaman_oa_order_label($order);
    $isNew = $current['entries'] === 0;
    $description = ($isNew ? 'إيراد الطلب رقم ' : 'تعديل إيراد الطلب رقم ') . $label . $plugNote;
    $result['entry_id'] = yaman_oa_post_signed($db, $date, $description, $diff, 'orders', $orderId, $userId);
    $result['action'] = $isNew ? 'created' : 'adjustment';
    return $result;
}

/* ------------------------------------------------------------------ */
/* Payment collection entries                                          */
/* ------------------------------------------------------------------ */

/**
 * Ensure every positive customer_payments row of the order has its
 * collection entry Dr receiving / Cr AR, source ('payments', payment_id).
 * Existing entries are skipped; negative settlement rows are skipped
 * (their journal is the settlement entry). Receiving account: transfer +
 * bank -> bank chart_account_id ?? account_id ?? cash; customer_card ->
 * deposit liability setting ?? cash; anything else -> cash.
 *
 * @return int[] ids of journal entries created by this call
 */
function yaman_ensure_order_payment_entries(PDO $db, int $orderId, int $userId): array
{
    $order = yaman_oa_fetch_order($db, $orderId);
    if (!yaman_oa_table_exists($db, 'customer_payments') || !yaman_oa_table_exists($db, 'customer_invoices')) {
        return [];
    }

    $stmt = $db->prepare(
        "SELECT cp.* FROM customer_payments cp
         JOIN customer_invoices ci ON ci.id = cp.invoice_id
         WHERE ci.order_id = ? AND cp.amount > 0.01
         ORDER BY cp.id ASC"
    );
    $stmt->execute([$orderId]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $missing = [];
    foreach ($payments as $payment) {
        if (!yaman_oa_journal_exists($db, 'payments', (int)$payment['id'])) {
            $missing[] = $payment;
        }
    }
    if (!$missing) {
        return [];
    }

    // Resolve every receiving account before posting the first entry.
    $arId = yaman_require_account_id($db, 'default_accounts_receivable_id', '1230', 'asset', 'حساب العملاء (الذمم المدينة)');
    $cashId = null;
    $requireCash = function () use ($db, &$cashId) {
        if ($cashId === null) {
            $cashId = yaman_require_account_id($db, 'default_cash_account_id', '1201', 'asset', 'حساب الصندوق (الكاش)');
        }
        return $cashId;
    };
    $bankColumns = yaman_oa_table_exists($db, 'bank_accounts') ? yaman_oa_columns($db, 'bank_accounts') : [];

    $plan = [];
    foreach ($missing as $payment) {
        $method = strtolower(trim((string)($payment['payment_method'] ?? '')));
        $receivingId = null;
        if ($method === 'transfer' && !empty($payment['bank_account_id']) && $bankColumns) {
            $bankStmt = $db->prepare("SELECT * FROM bank_accounts WHERE id = ?");
            $bankStmt->execute([(int)$payment['bank_account_id']]);
            $bank = $bankStmt->fetch(PDO::FETCH_ASSOC);
            if ($bank) {
                foreach (['chart_account_id', 'account_id'] as $linkColumn) {
                    if (in_array($linkColumn, $bankColumns, true) && !empty($bank[$linkColumn])) {
                        $candidate = (int)$bank[$linkColumn];
                        if (!yaman_oa_account_by_id($db, $candidate)) {
                            throw new Exception(
                                "الحساب المحاسبي المرتبط بالبنك ({$linkColumn}={$candidate}) غير موجود في دليل الحسابات. " .
                                "/ Bank linked account {$candidate} does not exist."
                            );
                        }
                        $receivingId = $candidate;
                        break;
                    }
                }
            }
            if ($receivingId === null) {
                $receivingId = $requireCash();
            }
        } elseif ($method === 'customer_card') {
            $receivingId = yaman_resolve_account_id($db, 'default_customer_deposit_liability_id', null, 'liability')
                ?: $requireCash();
        } else {
            $receivingId = $requireCash();
        }
        $plan[] = ['payment' => $payment, 'receiving_id' => $receivingId];
    }

    $created = [];
    $label = yaman_oa_order_label($order);
    foreach ($plan as $step) {
        $payment = $step['payment'];
        $amount = yaman_oa_round($payment['amount']);
        $date = !empty($payment['payment_date']) ? substr((string)$payment['payment_date'], 0, 10) : date('Y-m-d');
        $paymentRef = trim((string)($payment['payment_number'] ?? '')) !== ''
            ? (string)$payment['payment_number']
            : (string)$payment['id'];
        $created[] = yaman_oa_post_signed(
            $db,
            $date,
            "تحصيل دفعة - طلب رقم {$label} (دفعة {$paymentRef})",
            [$step['receiving_id'] => $amount, $arId => -$amount],
            'payments',
            (int)$payment['id'],
            $userId
        );
    }
    return $created;
}

/* ------------------------------------------------------------------ */
/* Customer-credit liability reclass (2200)                            */
/* ------------------------------------------------------------------ */

/**
 * Sync the 'order_credit' reclass so net Cr2200 = owed + settled
 * (settlement Dr2200 entries then leave a 2200 balance equal to owed).
 * diff > 0 posts Dr AR / Cr 2200; diff < 0 posts the reverse.
 * Cancelled orders count owed as 0 here (desired = settled only).
 * The 2200 account is only ensured when there is credit to reclass or an
 * existing reclass to reverse.
 */
function yaman_sync_order_credit_liability(PDO $db, int $orderId, int $userId, ?string $date = null): array
{
    $order = yaman_oa_fetch_order($db, $orderId);
    $date = $date ?: date('Y-m-d');
    $cancelled = in_array(strtolower(trim((string)($order['status'] ?? ''))), ['cancelled', 'canceled'], true);
    $owed = $cancelled ? 0.0 : yaman_order_credit_owed($db, $order);
    $settled = yaman_order_settled_total($db, $orderId);
    $desiredCredit = yaman_oa_round($owed + $settled);

    $dueId = yaman_resolve_account_id($db, 'default_customer_due_liability_id', '2200', 'liability');
    $current = yaman_oa_journal_net_by_source($db, 'order_credit', $orderId);
    if ($dueId === null && $desiredCredit <= 0.005 && $current['entries'] === 0) {
        return [
            'action' => 'noop', 'entry_id' => null, 'order_id' => $orderId,
            'owed' => $owed, 'settled' => $settled,
            'desired_credit' => $desiredCredit, 'current_credit' => 0.0, 'diff' => 0.0,
            'due_account_id' => null,
        ];
    }
    if ($dueId === null) {
        $dueId = yaman_ensure_customer_due_account_id($db, $userId);
    } elseif ($desiredCredit > 0.005) {
        // Keep the setting persisted so later syncs hit the same account.
        yaman_oa_persist_setting($db, 'default_customer_due_liability_id', $dueId);
    }

    // Current net credit on the due account within order_credit entries
    // (signed map is debit-positive, so credit net = -signed).
    $currentCredit = yaman_oa_round(-($current['net'][$dueId] ?? 0));
    $diff = yaman_oa_round($desiredCredit - $currentCredit);

    $result = [
        'action' => 'noop', 'entry_id' => null, 'order_id' => $orderId,
        'owed' => $owed, 'settled' => $settled,
        'desired_credit' => $desiredCredit, 'current_credit' => $currentCredit,
        'diff' => $diff, 'due_account_id' => $dueId,
    ];
    if (abs($diff) <= 0.005) {
        return $result;
    }

    $arId = yaman_require_account_id($db, 'default_accounts_receivable_id', '1230', 'asset', 'حساب العملاء (الذمم المدينة)');
    $label = yaman_oa_order_label($order);
    // diff > 0: Dr AR / Cr 2200. diff < 0: Dr 2200 / Cr AR.
    $result['entry_id'] = yaman_oa_post_signed(
        $db,
        $date,
        "رصيد مستحق للعميل - طلب رقم {$label}",
        [$arId => $diff, $dueId => -$diff],
        'order_credit',
        $orderId,
        $userId
    );
    $result['action'] = $diff > 0 ? 'credit_increased' : 'credit_decreased';
    return $result;
}

/** Sale entry + payment collection entries + credit liability, in order. */
function yaman_sync_order_accounting(PDO $db, int $orderId, int $userId, ?string $date = null): array
{
    return [
        'sale' => yaman_sync_order_sale_entry($db, $orderId, $userId, $date),
        'payment_entry_ids' => yaman_ensure_order_payment_entries($db, $orderId, $userId),
        'credit' => yaman_sync_order_credit_liability($db, $orderId, $userId, $date),
    ];
}

/* ------------------------------------------------------------------ */
/* Expense settlement columns                                          */
/* ------------------------------------------------------------------ */

/**
 * Idempotently add the settlement-link columns:
 *   expenses.refund_order_id, expenses.is_customer_refund,
 *   expenses.settlement_payment_id,
 *   expense_categories.is_customer_refund (flagged =1 for DAMAGED/REFUND
 *     codes and تالف / المنتجات التالفة names; the real schema names those
 *     columns category_code/category_name, legacy schemas code/name —
 *     whichever of each pair exists is probed),
 *   customer_refund_allocations.settlement_payment_id (when table exists).
 * Probes INFORMATION_SCHEMA on MySQL and PRAGMA on SQLite; cached per PDO.
 * Note: MySQL DDL implicitly commits, so call this outside/before the
 * caller's transaction where possible.
 *
 * @return string[] "table.column" names added by this call
 */
function yaman_ensure_expense_settlement_columns(PDO $db): array
{
    static $done = [];
    $cacheKey = spl_object_id($db);
    if (isset($done[$cacheKey])) {
        return $done[$cacheKey];
    }

    $isMysql = yaman_oa_driver($db) === 'mysql';
    $intType = $isMysql ? 'INT NULL' : 'INTEGER';
    $flagType = $isMysql ? 'TINYINT(1) DEFAULT 0' : 'INTEGER DEFAULT 0';
    $wanted = [
        'expenses' => [
            'refund_order_id' => $intType,
            'is_customer_refund' => $flagType,
            'settlement_payment_id' => $intType,
        ],
        'expense_categories' => [
            'is_customer_refund' => $flagType,
        ],
        'customer_refund_allocations' => [
            'settlement_payment_id' => $intType,
        ],
    ];

    $added = [];
    foreach ($wanted as $table => $columns) {
        if (!yaman_oa_table_exists($db, $table)) {
            continue;
        }
        $existing = yaman_oa_columns($db, $table);
        foreach ($columns as $column => $type) {
            if (!in_array($column, $existing, true)) {
                $db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$type}");
                $added[] = "{$table}.{$column}";
            }
        }
    }

    if (yaman_oa_table_exists($db, 'expense_categories')) {
        $categoryColumns = yaman_oa_columns($db, 'expense_categories');
        $conditions = [];
        // Real schema: category_code/category_name. Legacy variant: code/name.
        // Probe both pairs and flag on whichever columns actually exist.
        foreach (['category_code', 'code'] as $codeColumn) {
            if (in_array($codeColumn, $categoryColumns, true)) {
                $conditions[] = "{$codeColumn} IN ('DAMAGED', 'REFUND')";
            }
        }
        foreach (['category_name', 'name'] as $nameColumn) {
            if (in_array($nameColumn, $categoryColumns, true)) {
                $conditions[] = "{$nameColumn} LIKE '%تالف%'";
                $conditions[] = "{$nameColumn} = 'المنتجات التالفة'";
            }
        }
        if ($conditions) {
            $db->exec(
                "UPDATE expense_categories SET is_customer_refund = 1 WHERE " . implode(' OR ', $conditions)
            );
        }
    }

    $done[$cacheKey] = $added;
    return $added;
}

/* ------------------------------------------------------------------ */
/* Customer-credit settlement recorder                                 */
/* ------------------------------------------------------------------ */

/**
 * Settle (pay back) part or all of the credit owed on an order.
 *
 * Guards (Arabic exceptions): amount must be > 0 and must not exceed the
 * credit currently owed. On success, inside the caller's transaction:
 *   1. inserts a NEGATIVE customer_payments row on the order's first
 *      non-cancelled invoice (method 'cash' to avoid ENUM risk,
 *      reference SETTLE-EXP-{expenseId} or SETTLE-{unique});
 *   2. posts Dr 2200 / Cr paying account (default cash), source
 *      ('expenses', expenseId) or ('customer_credit_settlement', paymentId);
 *   3. links the expense row when the settlement columns exist;
 *   4. recomputes the order payment state (remaining may reach 0);
 *   5. re-syncs the credit liability (a no-op when books were in sync).
 * Negative rows are the settlement marker: payment edit/delete paths must
 * refuse them and direct the user to delete the expense instead.
 *
 * @return array payment_id, journal_entry_id, amount, owed_before,
 *               owed_after, remaining, paid_net, credit_sync
 */
function yaman_record_customer_credit_settlement(
    PDO $db,
    int $orderId,
    float $amount,
    ?string $date,
    int $userId,
    ?int $expenseId = null,
    ?int $payingAccountId = null,
    string $notes = ''
): array {
    $amount = yaman_oa_round($amount);
    $date = $date ?: date('Y-m-d');
    if ($amount <= 0) {
        throw new Exception('مبلغ التسوية يجب أن يكون أكبر من صفر.');
    }

    $order = yaman_oa_fetch_order($db, $orderId);
    $owedBefore = yaman_order_credit_owed($db, $order);
    if ($owedBefore <= 0.01) {
        throw new Exception('لا يوجد رصيد مستحق للعميل على هذا الطلب لتسويته.');
    }
    if ($amount > $owedBefore + 0.01) {
        throw new Exception(
            'مبلغ التسوية (' . number_format($amount, 2) . ') أكبر من الرصيد المستحق للعميل (' .
            number_format($owedBefore, 2) . ') على هذا الطلب.'
        );
    }
    $amount = min($amount, $owedBefore);

    // Resolve everything before inserting/posting anything.
    $dueId = yaman_ensure_customer_due_account_id($db, $userId);
    if ($payingAccountId !== null) {
        if (!yaman_oa_account_by_id($db, $payingAccountId)) {
            throw new Exception("حساب الدفع المحدد ({$payingAccountId}) غير موجود في دليل الحسابات.");
        }
    } else {
        $payingAccountId = yaman_require_account_id($db, 'default_cash_account_id', '1201', 'asset', 'حساب الصندوق (الكاش)');
    }
    if ($expenseId !== null && yaman_oa_journal_exists($db, 'expenses', $expenseId)) {
        throw new Exception(
            "يوجد قيد محاسبي مسجل بالفعل للمصروف رقم {$expenseId}؛ لن يتم تسجيل التسوية مرتين."
        );
    }

    $invoiceStatusGuard = yaman_oa_column_exists($db, 'customer_invoices', 'status')
        ? " AND COALESCE(status, '') <> 'cancelled'"
        : '';
    $stmt = $db->prepare(
        "SELECT * FROM customer_invoices WHERE order_id = ?{$invoiceStatusGuard} ORDER BY id ASC LIMIT 1"
    );
    $stmt->execute([$orderId]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        throw new Exception('لا توجد فاتورة غير ملغاة لهذا الطلب لتسجيل التسوية عليها.');
    }

    $label = yaman_oa_order_label($order);
    $reference = $expenseId !== null
        ? 'SETTLE-EXP-' . $expenseId
        : 'SETTLE-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
    $settlementNote = "تسوية رصيد مستحق للعميل - طلب رقم {$label}";
    if ($expenseId !== null) {
        $settlementNote .= " - مصروف رقم {$expenseId}";
    }
    if (trim($notes) !== '') {
        $settlementNote .= ' - ' . trim($notes);
    }

    // 1. Negative payment row (only columns that exist).
    $paymentColumns = yaman_oa_columns($db, 'customer_payments');
    $paymentData = [
        'payment_number' => 'SET-' . date('Ymd') . '-' . bin2hex(random_bytes(3)),
        'customer_id' => isset($order['customer_id']) ? (int)$order['customer_id'] : null,
        'invoice_id' => (int)$invoice['id'],
        'amount' => -$amount,
        'currency' => 'YER',
        'payment_method' => 'cash',
        'bank_account_id' => null,
        'customer_card_id' => null,
        'payment_date' => $date,
        'reference_number' => $reference,
        'notes' => $settlementNote,
        'receipt_image_path' => null,
        'created_by' => $userId,
        'added_by' => $userId,
    ];
    $cols = [];
    $params = [];
    foreach ($paymentData as $col => $value) {
        if (in_array($col, $paymentColumns, true)) {
            $cols[] = $col;
            $params[] = $value;
        }
    }
    $placeholders = implode(',', array_fill(0, count($cols), '?'));
    $db->prepare("INSERT INTO customer_payments (" . implode(',', $cols) . ") VALUES ({$placeholders})")
       ->execute($params);
    $paymentId = (int)$db->lastInsertId();

    // 2. Settlement journal: Dr 2200 / Cr paying account.
    $journalEntryId = yaman_oa_post_signed(
        $db,
        $date,
        $settlementNote,
        [$dueId => $amount, $payingAccountId => -$amount],
        $expenseId !== null ? 'expenses' : 'customer_credit_settlement',
        $expenseId !== null ? $expenseId : $paymentId,
        $userId
    );

    // 3. Link the expense row when the settlement columns are present.
    if ($expenseId !== null && yaman_oa_table_exists($db, 'expenses')) {
        $expenseColumns = yaman_oa_columns($db, 'expenses');
        $sets = [];
        $setParams = [];
        if (in_array('settlement_payment_id', $expenseColumns, true)) {
            $sets[] = 'settlement_payment_id = ?';
            $setParams[] = $paymentId;
        }
        if (in_array('refund_order_id', $expenseColumns, true)) {
            $sets[] = 'refund_order_id = ?';
            $setParams[] = $orderId;
        }
        if (in_array('is_customer_refund', $expenseColumns, true)) {
            $sets[] = 'is_customer_refund = 1';
        }
        if ($sets) {
            $setParams[] = $expenseId;
            $db->prepare("UPDATE expenses SET " . implode(', ', $sets) . " WHERE id = ?")
               ->execute($setParams);
        }
    }

    // 4. Recompute paid/remaining/status caches (load the sibling helper
    //    when it is not already loaded; it has no side effects).
    if (!function_exists('yaman_recompute_order_payment_state')) {
        $stateHelper = __DIR__ . '/order_payment_state.php';
        if (is_file($stateHelper)) {
            require_once $stateHelper;
        }
    }
    if (function_exists('yaman_recompute_order_payment_state')) {
        yaman_recompute_order_payment_state($db, $orderId, false);
    }

    // 5. Credit liability re-sync (expected no-op: owed fell by $amount,
    //    settled rose by $amount, desired Cr2200 is unchanged).
    $creditSync = yaman_sync_order_credit_liability($db, $orderId, $userId, $date);

    $paidNet = yaman_order_paid_net($db, $orderId);
    return [
        'payment_id' => $paymentId,
        'journal_entry_id' => $journalEntryId,
        'amount' => $amount,
        'owed_before' => $owedBefore,
        'owed_after' => yaman_order_credit_owed($db, $order),
        'remaining' => yaman_oa_round((float)($order['final_amount'] ?? 0) - $paidNet),
        'paid_net' => $paidNet,
        'reference_number' => $reference,
        'credit_sync' => $creditSync,
    ];
}

}
