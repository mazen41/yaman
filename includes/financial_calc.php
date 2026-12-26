<?php
// Shared financial calculations for P&L, financial index and report cards (P4).
// Read-only: these functions never change stored data.
//
// Owner decisions (27-11-2026), expenses revised by slice 5 (A5, damaged accounting):
//   REVENUE  = paid_amount of ALL orders in the period, any status (cancelled/pending included), by order_date.
//              Basis UNCHANGED by A5: damaged items do not reduce revenue directly; revenue only
//              moves when paid_amount itself moves (e.g. a settlement's negative payment row).
//   EXPENSES = (a) journal net (debit - credit) of expense-type accounts in the period
//              (journal_entries.entry_date), PLUS (b) approved expenses rows in the period
//              (expense_date) that have NO journal entry ('expenses', id) and are not customer
//              settlement / damaged-refund records. So a damaged expense debited at order time
//              counts exactly once (through the journal), a settlement Dr2200 never counts
//              (2200 is a liability, and its expenses row is excluded), and a legacy refund
//              row whose journal debits 1230 (asset) does not count as an expense either.
//              calcApprovedExpenses() below keeps the old rows-only total for reconciliation
//              against modules/expenses/index.php "معتمد"; it is no longer the P&L total.
//   BASKET PROFIT = sale value (final_amount of the basket's orders) minus purchase cost, per basket.
//   COUPONS  = show both the discount given and the profit after coupons.
//
// Reports are read-only: settlement columns are PROBED here, never created. We deliberately
// do NOT call yaman_ensure_expense_settlement_columns() from a report GET (no DDL on read);
// the write paths / repair create those columns, and every query below works without them.
//
// Decisions still to confirm with the owner (default used, change here if needed):
//   - Basket cost excludes baskets with status 'cancelled' or 'rejected'.
//   - Basket period uses purchase_date, falling back to created_at.

const PL_BASKET_EXCLUDED_STATUSES = ['cancelled', 'rejected'];

/** Paid amount of all orders in the period (owner rule: revenue = paid, any status). */
function calcOrdersRevenue(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(paid_amount), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Final amount (after discounts) of all orders in the period. Info only. */
function calcOrdersFinalTotal(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(final_amount), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Manual + additional discounts in the period. Info only. */
function calcOrdersDiscounts(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(discount_amount + additional_discount), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Coupon discount given in the period. */
function calcCouponDiscounts(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(coupon_discount_amount), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Shipping charged on orders in the period. Info only (not added to revenue). */
function calcShippingRevenue(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(shipping_cost), 0) FROM customer_orders WHERE order_date BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Approved expenses rows in the period. Same total as the "معتمد" card on modules/expenses/index.php.
 *  Reconciliation figure only since A5 — the P&L expense total is getPlExpenseBreakdown()['total']. */
function calcApprovedExpenses(PDO $db, string $from, string $to): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE expense_date BETWEEN ? AND ? AND status = 'approved'");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/* ------------------------------------------------------------------ */
/* Probe-only schema checks (no DDL from reports). Table/column names  */
/* passed in are internal literals, never user input.                  */
/* ------------------------------------------------------------------ */

/** Column names of $table, or [] when the table does not exist. */
function fcProbeColumns(PDO $db, string $table): array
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

function fcTableExists(PDO $db, string $table): bool
{
    return fcProbeColumns($db, $table) !== [];
}

/** Arabic-Indic / Persian digits -> Western, so a legacy '٢٢٠٠' code still matches '2200'. */
function fcNormalizeDigits($value): string
{
    $value = (string)$value;
    $map = [];
    foreach (['٠١٢٣٤٥٦٧٨٩', '۰۱۲۳۴۵۶۷۸۹'] as $digits) {
        foreach (mb_str_split($digits) as $i => $ch) {
            $map[$ch] = (string)$i;
        }
    }
    return strtr(trim($value), $map);
}

/**
 * Journal expenses in the period: net (debit - credit) over expense-type
 * accounts, by journal entry_date. This is where the damaged expense debited
 * at order time lands, exactly once. A settlement entry (Dr2200 / Cr cash)
 * contributes nothing: neither account is expense-type.
 */
function calcJournalExpenses(PDO $db, string $from, string $to): float
{
    if (!fcTableExists($db, 'journal_entries')
        || !fcTableExists($db, 'journal_entry_items')
        || !fcTableExists($db, 'accounts')) {
        return 0.0;
    }
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(CASE WHEN jei.type = 'debit' THEN jei.amount ELSE -jei.amount END), 0)
        FROM journal_entry_items jei
        JOIN journal_entries je ON je.id = jei.entry_id
        JOIN accounts a ON a.id = jei.account_id
        WHERE a.type = 'expense'
          AND je.entry_date BETWEEN ? AND ?
    ");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/**
 * WHERE fragments (alias e = expenses, ec = expense_categories) that keep an
 * approved expenses row in the "unposted" bucket: no journal entry of its own
 * (otherwise it is already inside calcJournalExpenses, or is a settlement /
 * legacy-refund entry debiting 2200/1230), and not a customer-settlement or
 * damaged-category record. Settlement columns are probed; when absent the
 * category name/code patterns still exclude damaged/refund categories.
 * Returns [conditions, needsCategoryJoin].
 */
function fcUnpostedExpenseConditions(PDO $db): array
{
    $conditions = [];
    $expenseCols = fcProbeColumns($db, 'expenses');

    if (fcTableExists($db, 'journal_entries')) {
        $conditions[] = "NOT EXISTS (
            SELECT 1 FROM journal_entries je
            WHERE je.source_module = 'expenses' AND je.source_id = e.id
        )";
    }
    if (in_array('is_customer_refund', $expenseCols, true)) {
        $conditions[] = "COALESCE(e.is_customer_refund, 0) = 0";
    }
    if (in_array('settlement_payment_id', $expenseCols, true)) {
        $conditions[] = "e.settlement_payment_id IS NULL";
    }
    if (in_array('refund_order_id', $expenseCols, true)) {
        $conditions[] = "e.refund_order_id IS NULL";
    }

    $needsCategoryJoin = false;
    $categoryCols = fcProbeColumns($db, 'expense_categories');
    if ($categoryCols !== [] && in_array('category_id', $expenseCols, true)) {
        $needsCategoryJoin = true;
        if (in_array('is_customer_refund', $categoryCols, true)) {
            $conditions[] = "COALESCE(ec.is_customer_refund, 0) = 0";
        }
        // Legacy guard, also covers a damaged category the flagging pass missed
        // (live columns are category_name/category_code, older copies name/code).
        $nameCol = in_array('category_name', $categoryCols, true) ? 'category_name'
            : (in_array('name', $categoryCols, true) ? 'name' : null);
        if ($nameCol !== null) {
            $conditions[] = "COALESCE(ec.{$nameCol}, '') NOT LIKE '%تالف%'";
            $conditions[] = "COALESCE(ec.{$nameCol}, '') <> 'المنتجات التالفة'";
        }
        $codeCol = in_array('category_code', $categoryCols, true) ? 'category_code'
            : (in_array('code', $categoryCols, true) ? 'code' : null);
        if ($codeCol !== null) {
            $conditions[] = "COALESCE(ec.{$codeCol}, '') NOT IN ('DAMAGED', 'REFUND')";
        }
    }

    return [$conditions, $needsCategoryJoin];
}

/** Approved expenses rows in the period with no journal entry and not settlements (see above). */
function calcUnpostedApprovedExpenses(PDO $db, string $from, string $to): float
{
    if (!fcTableExists($db, 'expenses')) {
        return 0.0;
    }
    [$conditions, $needsCategoryJoin] = fcUnpostedExpenseConditions($db);
    $join = $needsCategoryJoin ? "LEFT JOIN expense_categories ec ON ec.id = e.category_id" : "";
    $extra = $conditions ? " AND " . implode(" AND ", $conditions) : "";
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(e.amount), 0)
        FROM expenses e {$join}
        WHERE e.expense_date BETWEEN ? AND ? AND e.status = 'approved'{$extra}
    ");
    $stmt->execute([$from, $to]);
    return (float)$stmt->fetchColumn();
}

/** Unposted approved expenses by category — the rows behind calcUnpostedApprovedExpenses(). */
function getUnpostedApprovedExpensesByCategory(PDO $db, string $from, string $to): array
{
    if (!fcTableExists($db, 'expenses')) {
        return [];
    }
    [$conditions, $needsCategoryJoin] = fcUnpostedExpenseConditions($db);
    $categoryCols = fcProbeColumns($db, 'expense_categories');
    $nameCol = in_array('category_name', $categoryCols, true) ? 'category_name'
        : (in_array('name', $categoryCols, true) ? 'name' : null);
    $nameExpr = ($needsCategoryJoin && $nameCol !== null) ? "ec.{$nameCol}" : "NULL";
    $join = $needsCategoryJoin ? "LEFT JOIN expense_categories ec ON ec.id = e.category_id" : "";
    $extra = $conditions ? " AND " . implode(" AND ", $conditions) : "";
    $stmt = $db->prepare("
        SELECT {$nameExpr} AS category_name, COALESCE(SUM(e.amount), 0) AS category_total
        FROM expenses e {$join}
        WHERE e.expense_date BETWEEN ? AND ? AND e.status = 'approved'{$extra}
        GROUP BY e.category_id, {$nameExpr}
        ORDER BY category_total DESC
    ");
    $stmt->execute([$from, $to]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * P&L expense breakdown for one period, so screen vs ledger is visible:
 * journal expense accounts + unposted approved rows = P&L total, with the
 * old approved-rows total alongside for reconciliation with the expenses page.
 */
function getPlExpenseBreakdown(PDO $db, string $from, string $to): array
{
    $journal = calcJournalExpenses($db, $from, $to);
    $unposted = calcUnpostedApprovedExpenses($db, $from, $to);
    return [
        'journal_expenses' => $journal,
        'unposted_approved_expenses' => $unposted,
        'total' => $journal + $unposted,
        'approved_expense_rows' => calcApprovedExpenses($db, $from, $to),
    ];
}

/** P&L expenses total for one period (journal + unposted approved, settlements excluded). */
function calcPlExpenses(PDO $db, string $from, string $to): float
{
    return getPlExpenseBreakdown($db, $from, $to)['total'];
}

/* ------------------------------------------------------------------ */
/* Balance sheet: customer-credit liability (account 2200 + excess).   */
/* ------------------------------------------------------------------ */

/**
 * Journal balance (credit - debit) of the customer-due liability account
 * 2200, active liability accounts only — the same rows the balance sheet
 * lists. 0 when the account or journal tables do not exist yet.
 */
function calcJournalCustomerDueBalance(PDO $db): float
{
    $accountCols = fcProbeColumns($db, 'accounts');
    if ($accountCols === []
        || !fcTableExists($db, 'journal_entries')
        || !fcTableExists($db, 'journal_entry_items')) {
        return 0.0;
    }
    $activeGuard = in_array('is_active', $accountCols, true) ? " AND a.is_active = 1" : "";
    $rows = $db->query("
        SELECT a.code,
               COALESCE(SUM(CASE WHEN jei.type = 'credit' THEN jei.amount ELSE -jei.amount END), 0) AS balance
        FROM accounts a
        LEFT JOIN journal_entry_items jei ON jei.account_id = a.id
        WHERE a.type = 'liability'{$activeGuard}
        GROUP BY a.id, a.code
    ")->fetchAll(PDO::FETCH_ASSOC);
    $total = 0.0;
    foreach ($rows as $r) {
        if (fcNormalizeDigits($r['code']) === '2200') {
            $total += (float)$r['balance'];
        }
    }
    return $total;
}

/**
 * Customer-credit liability for the balance sheet, given the order-derived
 * owed total (core definition, see customer_refund_helpers.php):
 *   total = journal 2200 balance + max(owed_total - journal_2200, 0)
 * Before the repair posts the reclass entries journal_2200 is 0 and the
 * excess line carries the full owed amount; after repair the excess is 0
 * and 2200 carries it — same total, never double-counted. A settlement
 * reduces owed and 2200 by the same amount, so the total drops once.
 * NOTE for the balance-sheet page: its journal-liabilities sum already
 * includes 2200, so the page adds ONLY 'unreconciled_excess' on top.
 */
function calcCustomerDueLiability(PDO $db, float $owedTotal): array
{
    $journal2200 = calcJournalCustomerDueBalance($db);
    $excess = max($owedTotal - $journal2200, 0.0);
    return [
        'owed_total' => $owedTotal,
        'journal_2200' => $journal2200,
        'unreconciled_excess' => $excess,
        'total' => $journal2200 + $excess,
    ];
}

/**
 * Per-basket profit rows: sale value (orders linked to the basket) minus purchase cost.
 * Purchase cost = grand_total_yer, falling back to final_amount.
 */
function getBasketProfitRows(PDO $db, string $from, string $to): array
{
    $excluded = PL_BASKET_EXCLUDED_STATUSES;
    $placeholders = implode(',', array_fill(0, count($excluded), '?'));
    $sql = "
        SELECT
            pb.id,
            pb.basket_code,
            pb.basket_name,
            pb.status,
            COALESCE(pb.purchase_date, DATE(pb.created_at)) AS basket_date,
            COALESCE(sales.sale_value, 0) AS sale_value,
            COALESCE(pb.grand_total_yer, pb.final_amount, 0) AS purchase_cost
        FROM purchase_baskets pb
        LEFT JOIN (
            SELECT basket_id, SUM(final_amount) AS sale_value
            FROM customer_orders
            WHERE basket_id IS NOT NULL
            GROUP BY basket_id
        ) sales ON sales.basket_id = pb.id
        WHERE COALESCE(pb.purchase_date, DATE(pb.created_at)) BETWEEN ? AND ?
          AND pb.status NOT IN ($placeholders)
        ORDER BY basket_date DESC, pb.id DESC
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute(array_merge([$from, $to], $excluded));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$r) {
        $r['sale_value'] = (float)$r['sale_value'];
        $r['purchase_cost'] = (float)$r['purchase_cost'];
        $r['profit'] = $r['sale_value'] - $r['purchase_cost'];
    }
    unset($r);
    return $rows;
}

/** Sum of basket profit rows. */
function calcBasketsProfit(PDO $db, string $from, string $to): float
{
    return array_sum(array_column(getBasketProfitRows($db, $from, $to), 'profit'));
}

/**
 * Per-coupon rows: orders used, discount given, and the final amount after the coupon.
 */
function getCouponRows(PDO $db, string $from, string $to): array
{
    $stmt = $db->prepare("
        SELECT
            coupon_code,
            COUNT(*) AS orders_affected,
            COALESCE(SUM(coupon_discount_amount), 0) AS discount_given,
            COALESCE(SUM(final_amount), 0) AS final_after_coupon
        FROM customer_orders
        WHERE order_date BETWEEN ? AND ?
          AND coupon_code IS NOT NULL AND coupon_code <> ''
        GROUP BY coupon_code
        ORDER BY discount_given DESC
    ");
    $stmt->execute([$from, $to]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['discount_given'] = (float)$r['discount_given'];
        $r['final_after_coupon'] = (float)$r['final_after_coupon'];
    }
    unset($r);
    return $rows;
}

/**
 * Full P&L numbers for one period. Every page that shows revenue, expenses or profit should use this.
 * Net profit = paid revenue (basis unchanged) - P&L expenses (journal expense accounts
 * + unposted approved rows, settlements excluded; see getPlExpenseBreakdown).
 * Basket profit and coupons are shown as detail, not added again, so nothing is counted twice.
 */
function getProfitReport(PDO $db, string $from, string $to): array
{
    $revenue = calcOrdersRevenue($db, $from, $to);
    $expenseBreakdown = getPlExpenseBreakdown($db, $from, $to);
    $expenses = $expenseBreakdown['total'];
    $net = $revenue - $expenses;

    // Second reading (owner confirmed): net profit minus the purchase cost of the baskets in the period.
    $basket_rows = getBasketProfitRows($db, $from, $to);
    $basket_cost = array_sum(array_column($basket_rows, 'purchase_cost'));

    return [
        'from' => $from,
        'to' => $to,
        'revenue' => $revenue,
        'expenses' => $expenses,
        'journal_expenses' => $expenseBreakdown['journal_expenses'],
        'unposted_approved_expenses' => $expenseBreakdown['unposted_approved_expenses'],
        'approved_expense_rows' => $expenseBreakdown['approved_expense_rows'],
        'net_profit' => $net,
        'margin' => $revenue > 0 ? ($net / $revenue) * 100 : 0.0,
        'basket_cost' => $basket_cost,
        'net_after_basket_cost' => $net - $basket_cost,
        'orders_final_total' => calcOrdersFinalTotal($db, $from, $to),
        'discounts' => calcOrdersDiscounts($db, $from, $to),
        'coupon_discounts' => calcCouponDiscounts($db, $from, $to),
        'shipping' => calcShippingRevenue($db, $from, $to),
        'baskets_profit' => array_sum(array_column($basket_rows, 'profit')),
    ];
}
