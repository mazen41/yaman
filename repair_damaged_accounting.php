<?php
/**
 * repair_damaged_accounting.php — Part C repair CLI (damaged-accounting slice 6).
 *
 * Repairs, idempotently, the books left behind by the old order-edit bug
 * (damaged items deducted from final_amount but never debited, so the sale
 * journal entry was rejected and silently deleted) and by the legacy
 * damaged-refund expense path (journal Dr AR / Cr cash, no settlement row):
 *
 *   ensure  settlement columns + damaged-expense account + 2200 due account
 *           (apply only; dry-run reports what WOULD be created/added)
 *   A       damaged orders whose sale entry ('orders', id) is missing or
 *           incorrect, or whose payment collection entries are missing:
 *           yaman_sync_order_accounting() per order (adjustment, never delete)
 *   C       legacy damaged-refund expenses (flagged/damaged category, journal
 *           ('expenses', id) debiting AR, no settlement_payment_id):
 *             - unique exact customer+amount match to an order's credit owed
 *               -> negative settlement payment row + expense link +
 *                  reclass journal Dr2200/Cr1230 ('expense_reclass', expense_id)
 *                  + recompute order + sync credit. The recorder
 *                  (yaman_record_customer_credit_settlement) is deliberately
 *                  NOT used: it would post Dr2200/Cr cash a second time —
 *                  the cash already left in the legacy journal.
 *             - no/ambiguous match -> reclass journal only, listed as
 *               unmatched/manual. The expense row is never deleted.
 *           Double-count guard: the damaged expense is recognised once, at
 *           the order, in step A; the legacy expense row becomes a
 *           settlement of the customer credit only, never a second expense.
 *   B       customer credits: every non-cancelled order with credit_owed
 *           > 0.01 or a stale 'order_credit' reclass:
 *           yaman_sync_order_credit_liability() per order (Dr1230/Cr2200).
 *   D       trial balance before/after, 2200 balance, damaged-expense
 *           balance, balance-sheet customer-credit total, damaged orders
 *           with no sale entry, P&L expense figure before/after.
 *
 * Execution order is ensure -> A -> C -> B -> D (not A -> B -> C) because
 * step C settlements reduce the credit owed, and step B must reclassify
 * only what remains owed after those settlements (its desired reclass
 * already includes settled amounts, so the 2200 balance nets to the
 * remaining owed). Step A runs first so the sale/AR position exists
 * before any settlement or reclass touches AR/2200.
 *
 * Usage (CLI only; web access is refused):
 *   php repair_damaged_accounting.php                 dry-run (default)
 *   php repair_damaged_accounting.php --dry-run
 *   php repair_damaged_accounting.php --apply
 *   php repair_damaged_accounting.php --apply --created-by=<user_id>
 *
 * --created-by defaults to the first admin/active user (users.is_admin /
 * role='admin', is_active when those columns exist); if none can be
 * determined, --apply requires the flag. Dry-run writes NOTHING — no
 * journal entries, no settlement rows, no DDL, no account/setting creation;
 * it prints the same plan with projected after-figures.
 *
 * Database bootstrap: config/database.php (provides $db), exactly like the
 * other root scripts. Test override: when the environment variable
 * YAMAN_REPAIR_TEST_DSN is set (non-empty), that PDO DSN is used instead
 * and config/database.php is not loaded. That is the only override; with
 * the variable unset the production path is unchanged. Credentials are
 * never printed.
 *
 * Apply is transactional per order/expense: one item failing rolls back
 * only that item, is reported, and makes the exit code non-zero.
 * Re-running --apply after a successful run changes nothing (CHANGES: 0).
 */

if (php_sapi_name() !== 'cli') {
    if (function_exists('http_response_code')) {
        http_response_code(403);
    }
    echo "This repair script runs from the command line only.\n";
    exit(1);
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

/* ------------------------------------------------------------------ */
/* Arguments                                                           */
/* ------------------------------------------------------------------ */

$repairApply = false;
$repairDryRunFlag = false;
$repairCreatedByFlag = null;
$repairUsage = "Usage: php repair_damaged_accounting.php [--dry-run|--apply] [--created-by=<user_id>]\n"
    . "  --dry-run          report only, write nothing (default)\n"
    . "  --apply            perform the repair (transactional per order/expense)\n"
    . "  --created-by=<id>  journal created_by user id (default: first admin/active user)\n";
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--apply') {
        $repairApply = true;
    } elseif ($arg === '--dry-run') {
        $repairDryRunFlag = true;
    } elseif (strpos($arg, '--created-by=') === 0) {
        $repairCreatedByFlag = (int)substr($arg, strlen('--created-by='));
    } elseif ($arg === '--created-by') {
        fwrite(STDERR, "--created-by needs a value: --created-by=<user_id>\n" . $repairUsage);
        exit(2);
    } elseif ($arg === '--help' || $arg === '-h') {
        echo $repairUsage;
        exit(0);
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n" . $repairUsage);
        exit(2);
    }
}
if ($repairApply && $repairDryRunFlag) {
    fwrite(STDERR, "--dry-run and --apply cannot be combined.\n" . $repairUsage);
    exit(2);
}
if ($repairCreatedByFlag !== null && $repairCreatedByFlag <= 0) {
    fwrite(STDERR, "--created-by must be a positive user id.\n" . $repairUsage);
    exit(2);
}
$repairMode = $repairApply ? 'APPLY' : 'DRY-RUN';

/* ------------------------------------------------------------------ */
/* Bootstrap                                                           */
/* ------------------------------------------------------------------ */

$repairTestDsn = getenv('YAMAN_REPAIR_TEST_DSN');
$repairDbSource = 'config/database.php';
if ($repairTestDsn !== false && trim((string)$repairTestDsn) !== '') {
    // Test-only override (see header). DSN value itself is never printed.
    $db = new PDO(trim((string)$repairTestDsn), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $repairDbSource = 'YAMAN_REPAIR_TEST_DSN env override (test)';
} else {
    $repairConfig = __DIR__ . '/config/database.php';
    if (!is_file($repairConfig)) {
        fwrite(STDERR, "config/database.php not found next to this script; cannot bootstrap the database.\n");
        exit(2);
    }
    require_once $repairConfig;
    if (!isset($db) || !($db instanceof PDO)) {
        fwrite(STDERR, "config/database.php did not provide a PDO \$db.\n");
        exit(2);
    }
}
try {
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    // Attributes are a convenience here; queries below still surface errors.
}

require_once __DIR__ . '/includes/order_payment_state.php';
require_once __DIR__ . '/includes/order_accounting.php';
if (is_file(__DIR__ . '/includes/financial_calc.php')) {
    require_once __DIR__ . '/includes/financial_calc.php';
}

/* ------------------------------------------------------------------ */
/* Small helpers                                                       */
/* ------------------------------------------------------------------ */

function repair_out($line = '')
{
    echo $line . "\n";
}

function repair_money($amount)
{
    return number_format((float)$amount, 2, '.', ',');
}

function repair_round($amount)
{
    return round((float)$amount, 2);
}

function repair_is_cancelled($status)
{
    return in_array(strtolower(trim((string)$status)), ['cancelled', 'canceled'], true);
}

/** Run $fn in its own transaction (savepoint when already inside one). */
function repair_txn(PDO $db, callable $fn)
{
    if ($db->inTransaction()) {
        $db->exec('SAVEPOINT repair_item');
        try {
            $result = $fn();
            $db->exec('RELEASE SAVEPOINT repair_item');
            return $result;
        } catch (Throwable $e) {
            try {
                $db->exec('ROLLBACK TO SAVEPOINT repair_item');
                $db->exec('RELEASE SAVEPOINT repair_item');
            } catch (Throwable $ignored) {
            }
            throw $e;
        }
    }
    $db->beginTransaction();
    try {
        $result = $fn();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/** Account row by id from a cache built once (plus placeholders). */
function repair_account_label(array $accountsById, $accountId)
{
    $accountId = (int)$accountId;
    if (isset($accountsById[$accountId])) {
        $row = $accountsById[$accountId];
        return trim((string)($row['code'] ?? '')) . ' ' . trim((string)($row['name'] ?? ''))
            . ' (#' . $accountId . ')';
    }
    if ($accountId === -101) {
        return '(would-create damaged-expense account المنتجات التالفة)';
    }
    if ($accountId === -102) {
        return '(would-create 2200 مبالغ مستحقة للعملاء)';
    }
    return 'account #' . $accountId;
}

/** Signed map as "Dr 1230 العملاء (#3)=1,000.00; Cr ..." for printing. */
function repair_signed_text(array $accountsById, array $signedByAccount)
{
    $parts = [];
    foreach ($signedByAccount as $accountId => $signed) {
        $signed = repair_round($signed);
        if (abs($signed) <= 0.005) {
            continue;
        }
        $parts[] = ($signed > 0 ? 'Dr ' : 'Cr ')
            . repair_account_label($accountsById, $accountId)
            . '=' . repair_money(abs($signed));
    }
    return $parts ? implode('; ', $parts) : '(none)';
}

repair_out('=== repair_damaged_accounting.php ===');
repair_out('MODE: ' . $repairMode . ($repairApply ? '' : ' (default; nothing will be written)'));
repair_out('DB source: ' . $repairDbSource);
repair_out('STEP ORDER: ensure -> A -> C -> B -> D');
repair_out('  Rationale: A first so the sale/AR position exists; C settlements then');
repair_out('  reduce the credit owed; B reclassifies only the remaining owed into');
repair_out('  2200 (desired includes settled amounts, so 2200 nets to remaining owed).');
repair_out('Double-count guard: damaged expense is recognised once at the order (A);');
repair_out('  a legacy refund expense becomes a customer-credit settlement only (C).');

$repairErrors = [];
$repairChanges = 0;       // actual state changes (apply)
$repairWouldChange = 0;   // projected state changes (dry-run)
$repairLedger = [];       // dry-run projected journal delta: account_id => signed (Dr +)
$repairLedgerGross = [];  // dry-run projected postings, un-netted, for TB Dr/Cr totals
$repairPlJournalDelta = 0.0; // dry-run projected P&L journal-expense delta (step A)

function repair_ledger_add(array &$ledger, array $signedByAccount)
{
    $GLOBALS['repairLedgerGross'][] = $signedByAccount;
    foreach ($signedByAccount as $accountId => $signed) {
        $ledger[(int)$accountId] = repair_round(($ledger[(int)$accountId] ?? 0) + (float)$signed);
    }
}

/* ------------------------------------------------------------------ */
/* Preflight: tables, account resolution (read-only), created_by       */
/* ------------------------------------------------------------------ */

foreach (['accounts', 'journal_entries', 'journal_entry_items', 'customer_orders'] as $requiredTable) {
    if (!yaman_oa_table_exists($db, $requiredTable)) {
        fwrite(STDERR, "Required table {$requiredTable} does not exist; aborting before any write.\n");
        exit(2);
    }
}

$repairAccountsById = [];
foreach ($db->query("SELECT * FROM accounts")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $repairAccountsById[(int)$row['id']] = $row;
}
// Placeholders for accounts an apply would create (dry-run projection only;
// never written). Negative ids cannot collide with real account ids.
$repairAccountsById[-101] = ['id' => -101, 'code' => '(new 5001-5099)', 'name' => 'المنتجات التالفة', 'type' => 'expense'];
$repairAccountsById[-102] = ['id' => -102, 'code' => '2200', 'name' => 'مبالغ مستحقة للعملاء', 'type' => 'liability'];

try {
    $repairArId = yaman_require_account_id($db, 'default_accounts_receivable_id', '1230', 'asset', 'حساب العملاء (الذمم المدينة)');
    $repairSalesId = yaman_require_account_id($db, 'default_sales_revenue_id', '4100', 'revenue', 'حساب إيرادات المبيعات');
    $repairDiscountId = yaman_resolve_account_id($db, 'default_sales_discount_id', '4900', null);
    $repairShippingId = yaman_resolve_account_id($db, 'default_shipping_revenue_id', null, null);
    $repairCashId = yaman_resolve_account_id($db, 'default_cash_account_id', '1201', 'asset');
    $repairDepositId = yaman_resolve_account_id($db, 'default_customer_deposit_liability_id', null, 'liability');
} catch (Throwable $e) {
    fwrite(STDERR, 'Preflight account resolution failed, aborting before any write: ' . $e->getMessage() . "\n");
    exit(2);
}

/**
 * Read-only mirror of yaman_ensure_damaged_expense_account_id(): what it
 * would use/create, without creating anything.
 * Returns [accountIdOrPlaceholder, statusText, wouldCreateCount, wouldPersistSetting]
 * or throws the same blocking errors the ensure would throw.
 */
function repair_damaged_account_plan(PDO $db)
{
    $fromSetting = yaman_resolve_account_id($db, 'default_damaged_expense_account_id', null, 'expense');
    if ($fromSetting !== null) {
        return [$fromSetting, 'setting default_damaged_expense_account_id -> #' . $fromSetting, 0, false];
    }
    $parents = yaman_oa_accounts_by_code($db, '5000');
    if (count($parents) > 1) {
        $ids = implode(', ', array_map(function ($r) { return (int)$r['id']; }, $parents));
        throw new Exception("Duplicate account code 5000 (ids: {$ids}).");
    }
    $wouldCreate = 0;
    $parentId = null;
    if (count($parents) === 1) {
        if ((string)$parents[0]['type'] !== 'expense') {
            throw new Exception("Account 5000 exists with type {$parents[0]['type']}, expected expense; damaged account cannot be created under it.");
        }
        $parentId = (int)$parents[0]['id'];
    } else {
        $wouldCreate++; // parent 5000 المصروفات
    }
    if ($parentId !== null) {
        $stmt = $db->prepare("SELECT * FROM accounts WHERE parent_id = ? AND name = ? AND type = 'expense' ORDER BY id ASC");
        $stmt->execute([$parentId, 'المنتجات التالفة']);
        $child = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($child) {
            $reactivate = array_key_exists('is_active', $child) && (int)$child['is_active'] !== 1;
            return [(int)$child['id'],
                'existing child المنتجات التالفة #' . (int)$child['id'] . ' under 5000'
                . ($reactivate ? ' (would reactivate)' : '') . '; setting would be persisted',
                $reactivate ? 1 : 0, true];
        }
    }
    $wouldCreate++; // the damaged child itself
    return [-101, 'would create ' . ($parentId === null ? 'parent 5000 المصروفات and ' : '')
        . 'child المنتجات التالفة (first free code 5001-5099) and persist the setting',
        $wouldCreate, true];
}

/** Read-only mirror of yaman_ensure_customer_due_account_id(). */
function repair_due_account_plan(PDO $db)
{
    $resolved = yaman_resolve_account_id($db, 'default_customer_due_liability_id', '2200', 'liability');
    if ($resolved !== null) {
        $settingId = yaman_oa_setting_id($db, 'default_customer_due_liability_id');
        return [$resolved, 'resolved 2200 liability #' . $resolved
            . ($settingId === $resolved ? '' : '; setting would be persisted'),
            0, $settingId !== $resolved];
    }
    $existing = yaman_oa_accounts_by_code($db, '2200');
    if (count($existing) > 0) {
        $types = implode(', ', array_map(function ($r) {
            return '#' . (int)$r['id'] . ':' . (string)$r['type'];
        }, $existing));
        throw new Exception("Account 2200 exists but is not a liability: {$types}.");
    }
    return [-102, 'would create 2200 مبالغ مستحقة للعملاء (liability) and persist the setting', 1, true];
}

try {
    list($repairDamagedId, $repairDamagedPlan, $repairDamagedWouldCreate, $repairDamagedWouldPersist)
        = repair_damaged_account_plan($db);
    list($repairDueId, $repairDuePlan, $repairDueWouldCreate, $repairDueWouldPersist)
        = repair_due_account_plan($db);
} catch (Throwable $e) {
    fwrite(STDERR, 'Preflight ensure-plan failed, aborting before any write: ' . $e->getMessage() . "\n");
    exit(2);
}

/* created_by: flag, else first admin/active user, else require flag on apply. */
$repairCreatedBy = $repairCreatedByFlag;
$repairCreatedBySource = $repairCreatedByFlag !== null ? '--created-by flag' : null;
if (yaman_oa_table_exists($db, 'users')) {
    $userCols = yaman_oa_columns($db, 'users');
    if ($repairCreatedBy !== null) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM users WHERE id = ?");
        $stmt->execute([$repairCreatedBy]);
        if ((int)$stmt->fetchColumn() === 0) {
            fwrite(STDERR, "--created-by={$repairCreatedBy} does not exist in users; aborting.\n");
            exit(2);
        }
    } else {
        $adminConds = [];
        if (in_array('is_admin', $userCols, true)) {
            $adminConds[] = 'COALESCE(is_admin, 0) = 1';
        }
        if (in_array('role', $userCols, true)) {
            $adminConds[] = "LOWER(COALESCE(role, '')) = 'admin'";
        }
        $activeCond = in_array('is_active', $userCols, true) ? 'COALESCE(is_active, 1) = 1' : '1 = 1';
        $attempts = [];
        if ($adminConds) {
            $attempts[] = ['(' . implode(' OR ', $adminConds) . ") AND {$activeCond}", 'first admin/active user'];
            $attempts[] = ['(' . implode(' OR ', $adminConds) . ')', 'first admin user'];
        }
        foreach ($attempts as $attempt) {
            $row = $db->query("SELECT id FROM users WHERE {$attempt[0]} ORDER BY id ASC LIMIT 1")
                ->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $repairCreatedBy = (int)$row['id'];
                $repairCreatedBySource = $attempt[1];
                break;
            }
        }
    }
}
if ($repairCreatedBy !== null) {
    repair_out("created_by: {$repairCreatedBy} ({$repairCreatedBySource})");
} elseif ($repairApply) {
    fwrite(STDERR, "No admin/active user could be determined and no --created-by flag was given; "
        . "re-run --apply with --created-by=<user_id>. Nothing was written.\n");
    exit(2);
} else {
    repair_out('created_by: undetermined (dry-run continues; --apply will require --created-by=<user_id>)');
    $repairCreatedBy = 0; // never used for writes in dry-run
}

/* ------------------------------------------------------------------ */
/* Snapshots: trial balance / BS credit / P&L / damaged-no-entry       */
/* ------------------------------------------------------------------ */

function repair_trial_balance(PDO $db)
{
    $rows = $db->query(
        "SELECT COALESCE(a.type, '(missing account)') AS account_type,
                SUM(CASE WHEN jei.type = 'debit' THEN jei.amount ELSE 0 END) AS dr,
                SUM(CASE WHEN jei.type = 'credit' THEN jei.amount ELSE 0 END) AS cr
         FROM journal_entry_items jei
         LEFT JOIN accounts a ON a.id = jei.account_id
         GROUP BY COALESCE(a.type, '(missing account)')"
    )->fetchAll(PDO::FETCH_ASSOC);
    $byType = [];
    $totalDr = 0.0;
    $totalCr = 0.0;
    foreach ($rows as $row) {
        $byType[(string)$row['account_type']] = [
            'dr' => repair_round($row['dr']),
            'cr' => repair_round($row['cr']),
        ];
        $totalDr += (float)$row['dr'];
        $totalCr += (float)$row['cr'];
    }
    ksort($byType);
    return ['by_type' => $byType, 'dr' => repair_round($totalDr), 'cr' => repair_round($totalCr)];
}

/** Signed journal net (Dr +) for one account id; placeholder/absent = 0. */
function repair_account_signed_net(PDO $db, $accountId)
{
    if ((int)$accountId <= 0) {
        return 0.0;
    }
    $stmt = $db->prepare(
        "SELECT COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0)
         FROM journal_entry_items WHERE account_id = ?"
    );
    $stmt->execute([(int)$accountId]);
    return repair_round($stmt->fetchColumn());
}

function repair_print_trial_balance($label, array $tb)
{
    repair_out("  Trial balance {$label}:");
    if (!$tb['by_type']) {
        repair_out('    (no journal lines)');
    }
    foreach ($tb['by_type'] as $type => $sums) {
        repair_out(sprintf('    %-18s Dr %16s   Cr %16s', $type, repair_money($sums['dr']), repair_money($sums['cr'])));
    }
    $diff = repair_round($tb['dr'] - $tb['cr']);
    repair_out(sprintf('    %-18s Dr %16s   Cr %16s   Dr-Cr %s %s',
        'TOTAL', repair_money($tb['dr']), repair_money($tb['cr']),
        repair_money($diff), abs($diff) <= 0.01 ? '(balanced)' : '(NOT BALANCED)'));
    return $diff;
}

/** Projected TB = before TB + dry-run ledger deltas (by account type). */
function repair_project_trial_balance(array $before, array $grossPostings, array $accountsById)
{
    $tb = $before;
    foreach ($grossPostings as $signedByAccount) {
      foreach ($signedByAccount as $accountId => $signed) {
        $signed = repair_round($signed);
        if (abs($signed) <= 0.005) {
            continue;
        }
        $type = (string)($accountsById[(int)$accountId]['type'] ?? '(missing account)');
        if (!isset($tb['by_type'][$type])) {
            $tb['by_type'][$type] = ['dr' => 0.0, 'cr' => 0.0];
        }
        if ($signed > 0) {
            $tb['by_type'][$type]['dr'] = repair_round($tb['by_type'][$type]['dr'] + $signed);
            $tb['dr'] = repair_round($tb['dr'] + $signed);
        } else {
            $tb['by_type'][$type]['cr'] = repair_round($tb['by_type'][$type]['cr'] + abs($signed));
            $tb['cr'] = repair_round($tb['cr'] + abs($signed));
        }
      }
    }
    ksort($tb['by_type']);
    return $tb;
}

/**
 * BS customer-credit figures, same formula as financial_calc.php
 * calcCustomerDueLiability(): total = journal2200 + max(owed - journal2200, 0).
 */
function repair_bs_credit($owedTotal, $journal2200)
{
    $excess = max(repair_round($owedTotal - $journal2200), 0.0);
    return [
        'owed_total' => repair_round($owedTotal),
        'journal_2200' => repair_round($journal2200),
        'unreconciled_excess' => $excess,
        'total' => repair_round($journal2200 + $excess),
    ];
}

function repair_print_bs_credit($label, array $bs)
{
    repair_out("  BS customer credit {$label}: owed_total=" . repair_money($bs['owed_total'])
        . ' journal_2200=' . repair_money($bs['journal_2200'])
        . ' unreconciled_excess=max(owed-journal_2200,0)=' . repair_money($bs['unreconciled_excess'])
        . ' total=journal_2200+excess=' . repair_money($bs['total']));
}

/** All-time P&L expense breakdown via financial_calc, or null if unavailable. */
function repair_pl_expenses(PDO $db)
{
    if (!function_exists('getPlExpenseBreakdown')
        || !yaman_oa_table_exists($db, 'expenses')
        || !yaman_oa_column_exists($db, 'expenses', 'expense_date')
        || !yaman_oa_column_exists($db, 'expenses', 'status')
        || !yaman_oa_column_exists($db, 'expenses', 'amount')) {
        return null;
    }
    try {
        $b = getPlExpenseBreakdown($db, '1970-01-01', '2999-12-31');
        return [
            'journal' => repair_round($b['journal_expenses']),
            'unposted' => repair_round($b['unposted_approved_expenses']),
            'total' => repair_round($b['total']),
        ];
    } catch (Throwable $e) {
        return null;
    }
}

function repair_print_pl($label, $pl)
{
    if ($pl === null) {
        repair_out("  P&L expenses {$label}: unavailable (financial_calc/expenses schema not usable)");
        return;
    }
    repair_out("  P&L expenses {$label} (all-time): journal_expense_accounts=" . repair_money($pl['journal'])
        . ' + unposted_approved_rows=' . repair_money($pl['unposted'])
        . ' = total ' . repair_money($pl['total']));
}

/* ------------------------------------------------------------------ */
/* Order state + sale/payment plans (read-only mirrors of the core)    */
/* ------------------------------------------------------------------ */

/**
 * Load every order with damaged/paid/owed/settled/current-reclass figures.
 * $dueId may be the -102 placeholder (current reclass then reads as 0,
 * which is exact: a not-yet-created account has no journal lines).
 */
function repair_load_order_states(PDO $db, $dueId)
{
    $damagedByOrder = [];
    if (yaman_oa_table_exists($db, 'order_damaged_items')) {
        $rows = $db->query(
            "SELECT order_id, COALESCE(SUM(price), 0) AS total FROM order_damaged_items GROUP BY order_id"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $damagedByOrder[(int)$row['order_id']] = repair_round($row['total']);
        }
    }
    $states = [];
    $orders = $db->query("SELECT * FROM customer_orders ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($orders as $order) {
        $orderId = (int)$order['id'];
        $cancelled = repair_is_cancelled($order['status'] ?? '');
        $owed = yaman_order_credit_owed($db, $order);
        $settled = yaman_order_settled_total($db, $orderId);
        $creditNet = yaman_oa_journal_net_by_source($db, 'order_credit', $orderId);
        $currentCredit = (int)$dueId > 0
            ? repair_round(-($creditNet['net'][(int)$dueId] ?? 0))
            : 0.0;
        $states[$orderId] = [
            'order' => $order,
            'id' => $orderId,
            'number' => trim((string)($order['order_number'] ?? '')) !== ''
                ? (string)$order['order_number'] : (string)$orderId,
            'customer_id' => isset($order['customer_id']) && $order['customer_id'] !== null
                ? (int)$order['customer_id'] : null,
            'status' => (string)($order['status'] ?? ''),
            'cancelled' => $cancelled,
            'date' => substr((string)($order['order_date'] ?? $order['created_at'] ?? ''), 0, 10),
            'subtotal' => repair_round($order['subtotal_amount'] ?? $order['subtotal'] ?? 0),
            'shipping' => repair_round($order['shipping_cost'] ?? 0),
            'final' => repair_round($order['final_amount'] ?? 0),
            'damaged' => $damagedByOrder[$orderId] ?? 0.0,
            'paid_net' => yaman_order_paid_net($db, $orderId),
            'owed' => $owed,
            'settled' => $settled,
            // Desired reclass mirrors yaman_sync_order_credit_liability().
            'desired_credit' => repair_round(($cancelled ? 0.0 : $owed) + $settled),
            'current_credit' => $currentCredit,
            'credit_entries' => $creditNet['entries'],
        ];
        $states[$orderId]['remaining'] = repair_round($states[$orderId]['final'] - $states[$orderId]['paid_net']);
    }
    return $states;
}

function repair_owed_total(array $states)
{
    $total = 0.0;
    foreach ($states as $state) {
        if (!$state['cancelled'] && $state['owed'] > 0.01) {
            $total += $state['owed'];
        }
    }
    return repair_round($total);
}

function repair_damaged_no_entry_count(PDO $db, array $states)
{
    $count = 0;
    foreach ($states as $state) {
        if ($state['damaged'] > 0.005
            && !yaman_oa_journal_exists($db, 'orders', $state['id'])) {
            $count++;
        }
    }
    return $count;
}

/**
 * Read-only mirror of yaman_sync_order_sale_entry()'s desired/current/diff,
 * including the discount plug and the legacy-partial imbalance plug, so a
 * dry-run shows exactly what the apply would post.
 */
function repair_sale_plan(PDO $db, array $state, array $accountIds)
{
    $order = $state['order'];
    $subtotal = $state['subtotal'];
    $shipping = $state['shipping'];
    $final = $state['final'];
    $damaged = $state['damaged'];
    $discount = repair_round((float)($order['discount_amount'] ?? 0) + (float)($order['additional_discount'] ?? 0));
    if (abs($subtotal - $damaged - $discount + $shipping - $final) > 0.01) {
        $discount = repair_round($subtotal - $damaged + $shipping - $final);
    }
    $blocking = [];
    $desired = [];
    $add = function ($accountId, $signed) use (&$desired) {
        if ($accountId === null) {
            return;
        }
        $desired[(int)$accountId] = repair_round(($desired[(int)$accountId] ?? 0) + (float)$signed);
    };
    $add($accountIds['ar'], $final);
    if ($accountIds['discount'] !== null) {
        $add($accountIds['discount'], $discount);
    } elseif (abs($discount) > 0.005) {
        $blocking[] = 'discount account unresolved (default_sales_discount_id/4900) but discount is '
            . repair_money($discount);
    }
    if ($damaged > 0.01) {
        $add($accountIds['damaged'], $damaged);
    }
    if ($accountIds['shipping'] !== null) {
        $add($accountIds['sales'], -$subtotal);
        $add($accountIds['shipping'], -$shipping);
    } else {
        $add($accountIds['sales'], -($subtotal + $shipping));
    }

    $current = yaman_oa_journal_net_by_source($db, 'orders', $state['id']);
    $diff = [];
    foreach (array_unique(array_merge(array_keys($desired), array_keys($current['net']))) as $accountId) {
        $delta = repair_round(($desired[$accountId] ?? 0) - ($current['net'][$accountId] ?? 0));
        if (abs($delta) > 0.005) {
            $diff[(int)$accountId] = $delta;
        }
    }
    $plug = 0.0;
    if ($diff) {
        $imbalance = repair_round(array_sum($diff));
        if (abs($imbalance) > 0.005) {
            if ($accountIds['discount'] === null) {
                $blocking[] = 'legacy partial sale entry is unbalanced by ' . repair_money($imbalance)
                    . ' and no discount account exists to plug it into';
            } else {
                $plug = $imbalance;
                $discountId = (int)$accountIds['discount'];
                $diff[$discountId] = repair_round(($diff[$discountId] ?? 0) - $imbalance);
                if (abs($diff[$discountId]) <= 0.005) {
                    unset($diff[$discountId]);
                }
            }
        }
    }
    return [
        'desired' => $desired,
        'current' => $current['net'],
        'entries' => $current['entries'],
        'diff' => $diff,
        'plug' => $plug,
        'discount' => $discount,
        'blocking' => $blocking,
    ];
}

/**
 * Read-only mirror of yaman_ensure_order_payment_entries(): positive
 * customer_payments rows with no ('payments', id) journal, and the
 * receiving account each would debit.
 */
function repair_payment_plan(PDO $db, array $state, array $accountIds)
{
    $missing = [];
    $blocking = [];
    if (!yaman_oa_table_exists($db, 'customer_payments') || !yaman_oa_table_exists($db, 'customer_invoices')) {
        return ['missing' => [], 'blocking' => []];
    }
    $stmt = $db->prepare(
        "SELECT cp.* FROM customer_payments cp
         JOIN customer_invoices ci ON ci.id = cp.invoice_id
         WHERE ci.order_id = ? AND cp.amount > 0.01
         ORDER BY cp.id ASC"
    );
    $stmt->execute([$state['id']]);
    $bankColumns = yaman_oa_table_exists($db, 'bank_accounts') ? yaman_oa_columns($db, 'bank_accounts') : [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $payment) {
        if (yaman_oa_journal_exists($db, 'payments', (int)$payment['id'])) {
            continue;
        }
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
                            $blocking[] = "bank linked account {$candidate} ({$linkColumn}) does not exist";
                        } else {
                            $receivingId = $candidate;
                        }
                        break;
                    }
                }
            }
            if ($receivingId === null && !$blocking) {
                $receivingId = $accountIds['cash'];
            }
        } elseif ($method === 'customer_card') {
            $receivingId = $accountIds['deposit'] !== null ? $accountIds['deposit'] : $accountIds['cash'];
        } else {
            $receivingId = $accountIds['cash'];
        }
        if ($receivingId === null) {
            $blocking[] = 'cash account unresolved (default_cash_account_id/1201) but payment #'
                . (int)$payment['id'] . ' has no collection entry';
        }
        $missing[] = [
            'payment_id' => (int)$payment['id'],
            'amount' => repair_round($payment['amount']),
            'method' => $method,
            'receiving_id' => $receivingId,
        ];
    }
    return ['missing' => $missing, 'blocking' => $blocking];
}

/* ------------------------------------------------------------------ */
/* Before snapshot (taken before ensure / any step)                    */
/* ------------------------------------------------------------------ */

$repairAccountIds = [
    'ar' => $repairArId,
    'sales' => $repairSalesId,
    'discount' => $repairDiscountId,
    'shipping' => $repairShippingId,
    'cash' => $repairCashId,
    'deposit' => $repairDepositId,
    'damaged' => $repairDamagedId,
    'due' => $repairDueId,
];

$repairStates = repair_load_order_states($db, $repairDueId);
$repairTbBefore = repair_trial_balance($db);
$repairJournal2200Before = repair_round(-repair_account_signed_net($db, $repairDueId));
$repairDamagedBalanceBefore = repair_account_signed_net($db, $repairDamagedId);
$repairOwedBefore = repair_owed_total($repairStates);
$repairBsBefore = repair_bs_credit($repairOwedBefore, $repairJournal2200Before);
$repairPlBefore = repair_pl_expenses($db);
$repairDamagedNoEntryBefore = repair_damaged_no_entry_count($db, $repairStates);

repair_out('');
repair_out('--- Before ---');
repair_print_trial_balance('before', $repairTbBefore);
repair_out('  2200 balance before (Cr-Dr): ' . repair_money($repairJournal2200Before)
    . ($repairDueId < 0 ? ' (account does not exist yet)' : ''));
repair_out('  Damaged-expense account balance before (Dr-Cr): ' . repair_money($repairDamagedBalanceBefore)
    . ($repairDamagedId < 0 ? ' (account does not exist yet)' : ''));
repair_print_bs_credit('before', $repairBsBefore);
repair_print_pl('before', $repairPlBefore);
repair_out('DAMAGED_NO_ENTRY_BEFORE: ' . $repairDamagedNoEntryBefore);

/* ------------------------------------------------------------------ */
/* Ensure step: columns + accounts (apply) / report only (dry-run)     */
/* ------------------------------------------------------------------ */

repair_out('');
repair_out('--- Ensure: settlement columns + damaged/2200 accounts ---');

/* Columns the core ensure would add (probe only; no DDL in dry-run). */
$repairWantedColumns = [
    'expenses' => ['refund_order_id', 'is_customer_refund', 'settlement_payment_id'],
    'expense_categories' => ['is_customer_refund'],
    'customer_refund_allocations' => ['settlement_payment_id'],
];
$repairMissingColumns = [];
foreach ($repairWantedColumns as $table => $columns) {
    if (!yaman_oa_table_exists($db, $table)) {
        repair_out("  {$table}: table absent, skipped");
        continue;
    }
    $existing = yaman_oa_columns($db, $table);
    foreach ($columns as $column) {
        if (!in_array($column, $existing, true)) {
            $repairMissingColumns[] = "{$table}.{$column}";
        }
    }
}
repair_out('  Settlement columns missing: '
    . ($repairMissingColumns ? implode(', ', $repairMissingColumns) : '(none)'));

function repair_category_name_code(array $category)
{
    $name = (string)($category['category_name'] ?? $category['name'] ?? '');
    $code = (string)($category['category_code'] ?? $category['code'] ?? '');
    return [$name, $code];
}

function repair_category_is_damaged_refund(array $category)
{
    list($name, $code) = repair_category_name_code($category);
    if (isset($category['is_customer_refund']) && (int)$category['is_customer_refund'] === 1) {
        return true;
    }
    if (in_array(strtoupper(trim($code)), ['DAMAGED', 'REFUND'], true)) {
        return true;
    }
    return mb_strpos($name, 'تالف') !== false || trim($name) === 'المنتجات التالفة';
}

$repairCategoriesById = [];
$repairCategoriesWouldFlag = [];
if (yaman_oa_table_exists($db, 'expense_categories')) {
    foreach ($db->query("SELECT * FROM expense_categories ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) as $category) {
        $repairCategoriesById[(int)$category['id']] = $category;
        $flagged = isset($category['is_customer_refund']) && (int)$category['is_customer_refund'] === 1;
        if (!$flagged && repair_category_is_damaged_refund($category)) {
            $repairCategoriesWouldFlag[] = $category;
        }
    }
}
repair_out('  Expense categories that would be flagged is_customer_refund=1: '
    . count($repairCategoriesWouldFlag)
    . ($repairCategoriesWouldFlag
        ? ' (' . implode(', ', array_map(function ($c) {
            list($name, $code) = repair_category_name_code($c);
            return '#' . (int)$c['id'] . ' ' . $name . '/' . $code;
        }, $repairCategoriesWouldFlag)) . ')'
        : ''));
repair_out('  Damaged-expense account: ' . $repairDamagedPlan);
repair_out('  Customer-due account: ' . $repairDuePlan);

if ($repairApply) {
    try {
        // DDL first, outside every per-item transaction (MySQL DDL commits).
        $addedColumns = yaman_ensure_expense_settlement_columns($db);
        // Case-insensitive flagging pass: the core ensure matches DAMAGED/
        // REFUND exactly; a legacy lower-case code must still be flagged so
        // P&L/report exclusions see it. Only rows counted above change.
        $categoryCols = yaman_oa_table_exists($db, 'expense_categories')
            ? yaman_oa_columns($db, 'expense_categories') : [];
        if ($repairCategoriesWouldFlag && in_array('is_customer_refund', $categoryCols, true)) {
            $flagStmt = $db->prepare("UPDATE expense_categories SET is_customer_refund = 1 WHERE id = ?");
            foreach ($repairCategoriesWouldFlag as $category) {
                $flagStmt->execute([(int)$category['id']]);
            }
        }
        $damagedIdAfter = yaman_ensure_damaged_expense_account_id($db, $repairCreatedBy);
        $dueIdAfter = yaman_ensure_customer_due_account_id($db, $repairCreatedBy);

        $ensureChanges = count($addedColumns) + count($repairCategoriesWouldFlag);
        if ($repairDamagedId < 0) {
            $ensureChanges += $repairDamagedWouldCreate;
        }
        if ($repairDamagedWouldPersist) {
            $ensureChanges++;
        }
        if ($repairDueId < 0) {
            $ensureChanges += $repairDueWouldCreate;
        }
        if ($repairDueWouldPersist) {
            $ensureChanges++;
        }
        $repairChanges += $ensureChanges;
        repair_out('  APPLIED ensure: columns added [' . implode(', ', $addedColumns) . '], '
            . 'categories flagged ' . count($repairCategoriesWouldFlag) . ', '
            . 'damaged account #' . $damagedIdAfter . ', due account #' . $dueIdAfter
            . ' (changes: ' . $ensureChanges . ')');

        // Refresh resolved ids / caches / states now that accounts exist.
        $repairDamagedId = $damagedIdAfter;
        $repairDueId = $dueIdAfter;
        $repairAccountIds['damaged'] = $repairDamagedId;
        $repairAccountIds['due'] = $repairDueId;
        foreach ([$repairDamagedId, $repairDueId] as $newId) {
            $row = yaman_oa_account_by_id($db, $newId);
            if ($row) {
                $repairAccountsById[$newId] = $row;
            }
        }
        $repairCategoriesById = [];
        if (yaman_oa_table_exists($db, 'expense_categories')) {
            foreach ($db->query("SELECT * FROM expense_categories ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) as $category) {
                $repairCategoriesById[(int)$category['id']] = $category;
            }
        }
        $repairStates = repair_load_order_states($db, $repairDueId);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ensure step failed; aborting before steps A/C/B: ' . $e->getMessage() . "\n");
        exit(1);
    }
} else {
    $repairWouldChange += count($repairMissingColumns)
        + count($repairCategoriesWouldFlag)
        + $repairDamagedWouldCreate + ($repairDamagedWouldPersist ? 1 : 0)
        + $repairDueWouldCreate + ($repairDueWouldPersist ? 1 : 0);
    repair_out('  DRY-RUN: no columns added, no accounts created, no settings persisted.');
}

/* ------------------------------------------------------------------ */
/* Step A: damaged orders — sale entry + payment collection entries    */
/* ------------------------------------------------------------------ */

repair_out('');
repair_out('--- Step A: damaged orders (sale entry / payment entries) ---');

$repairAList = [];
$repairACorrect = 0;
foreach ($repairStates as $state) {
    if ($state['damaged'] <= 0.005) {
        continue;
    }
    $salePlan = repair_sale_plan($db, $state, $repairAccountIds);
    $paymentPlan = repair_payment_plan($db, $state, $repairAccountIds);
    $saleWrong = !empty($salePlan['diff']) || !empty($salePlan['blocking']);
    if (!$saleWrong && !$paymentPlan['missing']) {
        $repairACorrect++;
        continue;
    }
    $repairAList[] = ['state' => $state, 'sale' => $salePlan, 'payments' => $paymentPlan];
}
repair_out('Damaged orders already correct (sale net = desired, no missing payment entries): '
    . $repairACorrect);
repair_out('Damaged orders needing repair: ' . count($repairAList));

$repairAProjectedFixedNoEntry = 0;
foreach ($repairAList as $item) {
    $state = $item['state'];
    $salePlan = $item['sale'];
    $paymentPlan = $item['payments'];
    $missingWhat = [];
    if ($salePlan['entries'] === 0 && $salePlan['diff']) {
        $missingWhat[] = 'sale entry MISSING';
    } elseif ($salePlan['diff']) {
        $missingWhat[] = 'sale entry INCORRECT (net != desired)';
    }
    if ($paymentPlan['missing']) {
        $missingWhat[] = count($paymentPlan['missing']) . ' payment collection entr'
            . (count($paymentPlan['missing']) === 1 ? 'y' : 'ies') . ' MISSING';
    }
    $blocking = array_merge($salePlan['blocking'], $paymentPlan['blocking']);

    repair_out(sprintf(
        'A order %s (id %d, %s, status %s, customer %s): subtotal=%s discount=%s damaged=%s final=%s paid_net=%s remaining=%s',
        $state['number'], $state['id'], $state['date'] !== '' ? $state['date'] : '-',
        $state['status'] !== '' ? $state['status'] : '-',
        $state['customer_id'] !== null ? (string)$state['customer_id'] : '-',
        repair_money($state['subtotal']), repair_money($salePlan['discount']),
        repair_money($state['damaged']), repair_money($state['final']),
        repair_money($state['paid_net']), repair_money($state['remaining'])
    ));
    repair_out('  missing: ' . implode('; ', $missingWhat));
    repair_out('  sale net before: ' . repair_signed_text($repairAccountsById, $salePlan['current'])
        . ' (' . $salePlan['entries'] . ' entr' . ($salePlan['entries'] === 1 ? 'y' : 'ies') . ')');
    repair_out('  sale desired:    ' . repair_signed_text($repairAccountsById, $salePlan['desired']));
    if ($salePlan['diff']) {
        repair_out('  sale adjustment to post: ' . repair_signed_text($repairAccountsById, $salePlan['diff'])
            . ($salePlan['plug'] != 0.0
                ? ' (includes legacy-partial imbalance plug ' . repair_money($salePlan['plug']) . ' into discount)'
                : ''));
    }
    foreach ($paymentPlan['missing'] as $missingPayment) {
        repair_out('  payment entry to post: payment #' . $missingPayment['payment_id']
            . ' (' . $missingPayment['method'] . ') Dr '
            . ($missingPayment['receiving_id'] !== null
                ? repair_account_label($repairAccountsById, $missingPayment['receiving_id'])
                : '(unresolved)')
            . ' / Cr ' . repair_account_label($repairAccountsById, $repairArId)
            . ' = ' . repair_money($missingPayment['amount']));
    }
    foreach ($blocking as $block) {
        repair_out('  BLOCKED: ' . $block);
    }

    if (!$repairApply) {
        if ($blocking) {
            $repairErrors[] = "A order {$state['number']}: " . implode('; ', $blocking);
            repair_out('  DRY-RUN: BLOCKED, would not be repaired until the mapping above is fixed.');
            continue;
        }
        // Project sale + payment postings, then the credit sync that
        // yaman_sync_order_accounting() also performs for this order.
        repair_ledger_add($repairLedger, $salePlan['diff']);
        foreach ($salePlan['diff'] as $accountId => $signed) {
            $type = (string)($repairAccountsById[(int)$accountId]['type'] ?? '');
            if ($type === 'expense') {
                $repairPlJournalDelta = repair_round($repairPlJournalDelta + (float)$signed);
            }
        }
        $wouldEntries = ($salePlan['diff'] ? 1 : 0);
        foreach ($paymentPlan['missing'] as $missingPayment) {
            repair_ledger_add($repairLedger, [
                $missingPayment['receiving_id'] => $missingPayment['amount'],
                $repairArId => -$missingPayment['amount'],
            ]);
            $wouldEntries++;
        }
        $creditDiff = repair_round($state['desired_credit'] - $state['current_credit']);
        if (abs($creditDiff) > 0.005) {
            repair_ledger_add($repairLedger, [
                $repairArId => $creditDiff,
                $repairDueId => -$creditDiff,
            ]);
            $wouldEntries++;
            repair_out('  credit reclass also synced by A: '
                . repair_signed_text($repairAccountsById, [$repairArId => $creditDiff, $repairDueId => -$creditDiff]));
        }
        $repairStates[$state['id']]['current_credit'] = $state['desired_credit'];
        $repairWouldChange += $wouldEntries;
        if ($salePlan['entries'] === 0) {
            $repairAProjectedFixedNoEntry++;
        }
        repair_out('  DRY-RUN after (projected): sale net = desired; entries to post: ' . $wouldEntries);
        continue;
    }

    if ($blocking) {
        $repairErrors[] = "A order {$state['number']}: " . implode('; ', $blocking);
        repair_out('  SKIPPED (blocked); fix the account mapping and re-run.');
        continue;
    }
    try {
        $sync = repair_txn($db, function () use ($db, $state, $repairCreatedBy) {
            return yaman_sync_order_accounting($db, $state['id'], $repairCreatedBy);
        });
        $entriesPosted = ($sync['sale']['entry_id'] !== null ? 1 : 0)
            + count($sync['payment_entry_ids'])
            + ($sync['credit']['entry_id'] !== null ? 1 : 0);
        $repairChanges += $entriesPosted;
        $afterNet = yaman_oa_journal_net_by_source($db, 'orders', $state['id']);
        repair_out('  APPLIED: sale action=' . $sync['sale']['action']
            . ' entry=' . ($sync['sale']['entry_id'] !== null ? '#' . $sync['sale']['entry_id'] : '-')
            . ', payment entries=[' . implode(',', $sync['payment_entry_ids']) . ']'
            . ', credit action=' . $sync['credit']['action']
            . ' entry=' . ($sync['credit']['entry_id'] !== null ? '#' . $sync['credit']['entry_id'] : '-'));
        repair_out('  sale net after: ' . repair_signed_text($repairAccountsById, $afterNet['net']));
    } catch (Throwable $e) {
        $repairErrors[] = "A order {$state['number']}: " . $e->getMessage();
        repair_out('  FAILED (rolled back): ' . $e->getMessage());
    }
}

/* ------------------------------------------------------------------ */
/* Step C: legacy damaged-refund expenses                              */
/* ------------------------------------------------------------------ */

repair_out('');
repair_out('--- Step C: legacy damaged-refund expenses ---');
repair_out('  (flagged/damaged category + journal (\'expenses\', id) debiting AR + no settlement_payment_id;');
repair_out('   matched = negative settlement row + link + Dr2200/Cr1230 reclass, never the recorder,');
repair_out('   so cash is not credited twice; unmatched = reclass only, manual follow-up)');

if ($repairApply) {
    $repairStates = repair_load_order_states($db, $repairDueId);
}

$repairCustomerNames = [];
if (yaman_oa_table_exists($db, 'customers') && yaman_oa_column_exists($db, 'customers', 'name')) {
    foreach ($db->query("SELECT id, name FROM customers")->fetchAll(PDO::FETCH_ASSOC) as $customer) {
        $repairCustomerNames[(int)$customer['id']] = (string)$customer['name'];
    }
}

$repairCList = [];
$repairCSkipped = [];
$repairCFlaggedNoArJournal = [];
if (!yaman_oa_table_exists($db, 'expenses')) {
    repair_out('  expenses table absent; nothing to do.');
} else {
    $expenseCols = yaman_oa_columns($db, 'expenses');
    $expenses = $db->query("SELECT * FROM expenses ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($expenses as $expense) {
        $expenseId = (int)$expense['id'];
        $category = isset($expense['category_id']) && $expense['category_id'] !== null
            ? ($repairCategoriesById[(int)$expense['category_id']] ?? null) : null;
        $expenseFlagged = in_array('is_customer_refund', $expenseCols, true)
            && isset($expense['is_customer_refund']) && (int)$expense['is_customer_refund'] === 1;
        $categoryFlagged = $category !== null && repair_category_is_damaged_refund($category);
        if (!$expenseFlagged && !$categoryFlagged) {
            continue;
        }
        $settlementPaymentId = in_array('settlement_payment_id', $expenseCols, true)
            && !empty($expense['settlement_payment_id'])
            ? (int)$expense['settlement_payment_id'] : null;
        $reclassExists = yaman_oa_journal_exists($db, 'expense_reclass', $expenseId);
        if ($settlementPaymentId !== null || $reclassExists) {
            $repairCSkipped[] = [
                'expense' => $expense,
                'reason' => $settlementPaymentId !== null
                    ? 'settlement_payment_id=' . $settlementPaymentId . ' already set'
                    : "('expense_reclass', {$expenseId}) journal already exists",
            ];
            continue;
        }
        $journalNet = yaman_oa_journal_net_by_source($db, 'expenses', $expenseId);
        $arDebit = repair_round($journalNet['net'][$repairArId] ?? 0);
        if ($journalNet['entries'] === 0 || $arDebit <= 0.01) {
            $repairCFlaggedNoArJournal[] = $expense;
            continue;
        }
        $repairCList[] = [
            'expense' => $expense,
            'category' => $category,
            'ar_debit' => $arDebit,
            'journal_entries' => $journalNet['entries'],
        ];
    }
}
repair_out('Legacy damaged-refund expenses to repair: ' . count($repairCList));
repair_out('Already repaired / settled (skipped, idempotent): ' . count($repairCSkipped));
foreach ($repairCSkipped as $skipped) {
    repair_out('  skip expense #' . (int)$skipped['expense']['id'] . ': ' . $skipped['reason']);
}
if ($repairCFlaggedNoArJournal) {
    repair_out('Flagged/damaged-category expenses WITHOUT an AR-debiting journal (manual check, untouched): '
        . count($repairCFlaggedNoArJournal)
        . ' [ids: ' . implode(', ', array_map(function ($e) { return (int)$e['id']; }, $repairCFlaggedNoArJournal)) . ']');
}

$repairCUnmatched = [];
foreach ($repairCList as $item) {
    $expense = $item['expense'];
    $expenseId = (int)$expense['id'];
    $amount = repair_round($expense['amount'] ?? 0);
    $expenseNumber = trim((string)($expense['expense_number'] ?? '')) !== ''
        ? (string)$expense['expense_number'] : (string)$expenseId;
    $expenseDate = substr((string)($expense['expense_date'] ?? ''), 0, 10);
    if ($expenseDate === '' || $expenseDate === '0000-00-00') {
        $expenseDate = date('Y-m-d');
    }
    $customerId = isset($expense['customer_id']) && $expense['customer_id'] !== null && (int)$expense['customer_id'] > 0
        ? (int)$expense['customer_id'] : null;
    $customerLabel = $customerId !== null
        ? $customerId . (isset($repairCustomerNames[$customerId]) ? ' ' . $repairCustomerNames[$customerId] : '')
        : '-';
    list($categoryName, $categoryCode) = $item['category'] !== null
        ? repair_category_name_code($item['category']) : ['', ''];

    repair_out(sprintf(
        'C expense %s (id %d, %s, category %s/%s, customer %s): amount=%s legacy journal Dr AR=%s',
        $expenseNumber, $expenseId, $expenseDate, $categoryName, $categoryCode,
        $customerLabel, repair_money($amount), repair_money($item['ar_debit'])
    ));
    if (abs($item['ar_debit'] - $amount) > 0.01) {
        repair_out('  WARNING: legacy AR debit ' . repair_money($item['ar_debit'])
            . ' != expense amount ' . repair_money($amount)
            . '; reclass will move the AR debit actually posted.');
    }

    /* Match: unique non-cancelled order, same customer, credit_owed == amount.
       A stored refund_order_id that qualifies wins over ambiguity; a stored
       link that does not qualify forces manual handling. */
    $match = null;
    $matchVia = null;
    $candidates = [];
    $linkedOrderId = isset($expense['refund_order_id']) && !empty($expense['refund_order_id'])
        ? (int)$expense['refund_order_id'] : null;
    if ($amount > 0.01 && $customerId !== null) {
        foreach ($repairStates as $state) {
            if ($state['cancelled'] || $state['customer_id'] !== $customerId) {
                continue;
            }
            if (abs($state['owed'] - $amount) <= 0.01) {
                $candidates[] = $state;
            }
        }
    }
    if ($linkedOrderId !== null) {
        foreach ($candidates as $candidate) {
            if ($candidate['id'] === $linkedOrderId) {
                $match = $candidate;
                $matchVia = 'stored refund_order_id link';
                break;
            }
        }
        if ($match === null) {
            repair_out('  stored refund_order_id=' . $linkedOrderId
                . ' does not qualify (cancelled/customer/owed mismatch); treating as unmatched/manual.');
        }
    } elseif (count($candidates) === 1) {
        $match = $candidates[0];
        $matchVia = 'unique customer+amount match';
    }

    $reclassAmount = $item['ar_debit'];
    if ($amount <= 0.01) {
        repair_out('  amount <= 0.01: no reclass posted; manual check required.');
        $repairCUnmatched[] = $expenseId;
        $repairErrors[] = "C expense {$expenseNumber}: non-positive amount " . repair_money($amount);
        continue;
    }

    if ($match !== null) {
        repair_out('  MATCH (' . $matchVia . '): order ' . $match['number'] . ' (id ' . $match['id']
            . ') credit_owed before=' . repair_money($match['owed'])
            . ' remaining before=' . repair_money($match['remaining']));
    } else {
        $reason = $customerId === null
            ? 'no customer_id on expense'
            : (count($candidates) > 1
                ? 'ambiguous: ' . count($candidates) . ' orders of this customer owe exactly '
                    . repair_money($amount) . ' [order ids: '
                    . implode(', ', array_map(function ($s) { return $s['id']; }, $candidates)) . ']'
                : 'no non-cancelled order of this customer owes exactly ' . repair_money($amount));
        repair_out('  UNMATCHED (' . $reason . '): reclass only, manual follow-up; '
            . '2200 will differ from remaining owed by this amount until resolved '
            . '(BS unreconciled excess covers the total).');
        $repairCUnmatched[] = $expenseId;
    }
    repair_out('  reclass to post: Dr ' . repair_account_label($repairAccountsById, $repairDueId)
        . ' / Cr ' . repair_account_label($repairAccountsById, $repairArId)
        . ' = ' . repair_money($reclassAmount)
        . " source ('expense_reclass', {$expenseId}) date {$expenseDate}");

    if (!$repairApply) {
        repair_ledger_add($repairLedger, [
            $repairDueId => $reclassAmount,
            $repairArId => -$reclassAmount,
        ]);
        $repairWouldChange++; // reclass entry
        if ($match !== null) {
            // Project the settlement: owed falls, settled rises, then the
            // credit sync (desired = owed + settled) may post a reclass.
            $orderId = $match['id'];
            $repairStates[$orderId]['owed'] = repair_round(max($match['owed'] - $amount, 0.0));
            $repairStates[$orderId]['settled'] = repair_round($match['settled'] + $amount);
            $repairStates[$orderId]['paid_net'] = repair_round($match['paid_net'] - $amount);
            $repairStates[$orderId]['remaining'] = repair_round(
                $repairStates[$orderId]['final'] - $repairStates[$orderId]['paid_net']);
            $repairStates[$orderId]['desired_credit'] = repair_round(
                $repairStates[$orderId]['owed'] + $repairStates[$orderId]['settled']);
            $creditDiff = repair_round(
                $repairStates[$orderId]['desired_credit'] - $repairStates[$orderId]['current_credit']);
            if (abs($creditDiff) > 0.005) {
                repair_ledger_add($repairLedger, [
                    $repairArId => $creditDiff,
                    $repairDueId => -$creditDiff,
                ]);
                $repairWouldChange++;
                repair_out('  credit sync after settlement would post: '
                    . repair_signed_text($repairAccountsById, [$repairArId => $creditDiff, $repairDueId => -$creditDiff]));
            }
            $repairStates[$orderId]['current_credit'] = $repairStates[$orderId]['desired_credit'];
            $repairWouldChange += 2; // settlement payment row + expense link
            repair_out('  DRY-RUN after (projected): settlement row -' . repair_money($amount)
                . ' on order ' . $match['number'] . ', credit_owed after='
                . repair_money($repairStates[$orderId]['owed'])
                . ' remaining after=' . repair_money($repairStates[$orderId]['remaining']));
        } else {
            repair_out('  DRY-RUN after (projected): reclass only; expense row kept, no settlement row.');
        }
        continue;
    }

    try {
        $result = repair_txn($db, function () use (
            $db, $expense, $expenseId, $amount, $expenseDate, $match, $reclassAmount,
            $repairDueId, $repairArId, $repairCreatedBy
        ) {
            $settlementPaymentId = null;
            $creditSync = null;
            if ($match !== null) {
                $orderId = $match['id'];
                // First non-cancelled invoice of the order (recorder mirror).
                $invoiceGuard = yaman_oa_column_exists($db, 'customer_invoices', 'status')
                    ? " AND COALESCE(status, '') <> 'cancelled'" : '';
                $stmt = $db->prepare(
                    "SELECT * FROM customer_invoices WHERE order_id = ?{$invoiceGuard} ORDER BY id ASC LIMIT 1"
                );
                $stmt->execute([$orderId]);
                $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$invoice) {
                    throw new Exception("Order {$match['number']} has no non-cancelled invoice for the settlement row.");
                }
                $note = "تسوية رصيد مستحق للعميل - طلب رقم {$match['number']} - مصروف رقم {$expenseId}"
                    . ' (إصلاح قيد قديم)';
                $paymentColumns = yaman_oa_columns($db, 'customer_payments');
                $paymentData = [
                    'payment_number' => 'SET-' . date('Ymd') . '-' . bin2hex(random_bytes(3)),
                    'customer_id' => $match['customer_id'],
                    'invoice_id' => (int)$invoice['id'],
                    'amount' => -$amount,
                    'currency' => 'YER',
                    'payment_method' => 'cash',
                    'bank_account_id' => null,
                    'customer_card_id' => null,
                    'payment_date' => $expenseDate,
                    'reference_number' => 'SETTLE-EXP-' . $expenseId,
                    'notes' => $note,
                    'receipt_image_path' => null,
                    'created_by' => $repairCreatedBy,
                    'added_by' => $repairCreatedBy,
                ];
                $cols = [];
                $params = [];
                foreach ($paymentData as $col => $value) {
                    if (in_array($col, $paymentColumns, true)) {
                        $cols[] = $col;
                        $params[] = $value;
                    }
                }
                $db->prepare(
                    "INSERT INTO customer_payments (" . implode(',', $cols) . ") VALUES ("
                    . implode(',', array_fill(0, count($cols), '?')) . ")"
                )->execute($params);
                $settlementPaymentId = (int)$db->lastInsertId();

                // Link the expense (columns ensured in the ensure step).
                $expenseColumns = yaman_oa_columns($db, 'expenses');
                $sets = [];
                $setParams = [];
                if (in_array('settlement_payment_id', $expenseColumns, true)) {
                    $sets[] = 'settlement_payment_id = ?';
                    $setParams[] = $settlementPaymentId;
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

            // Reclass the legacy AR debit into the customer-due liability.
            // This is the ONLY journal posted here: the legacy Dr1230/Cr1201
            // stays, cash is not credited again.
            $reclassEntryId = create_journal_entry(
                $db,
                $expenseDate,
                'إعادة تصنيف رد مبلغ للعميل إلى مبالغ مستحقة للعملاء - مصروف رقم ' . $expenseId
                    . ($match !== null ? ' - طلب رقم ' . $match['number'] : ' (بدون طلب مطابق)'),
                [
                    ['account_id' => $repairDueId, 'type' => 'debit', 'amount' => $reclassAmount],
                    ['account_id' => $repairArId, 'type' => 'credit', 'amount' => $reclassAmount],
                ],
                'expense_reclass',
                $expenseId,
                $repairCreatedBy
            );

            if ($match !== null) {
                if (function_exists('yaman_recompute_order_payment_state')) {
                    yaman_recompute_order_payment_state($db, $match['id'], false);
                }
                $creditSync = yaman_sync_order_credit_liability(
                    $db, $match['id'], $repairCreatedBy, $expenseDate);
            }
            return [
                'settlement_payment_id' => $settlementPaymentId,
                'reclass_entry_id' => $reclassEntryId,
                'credit_sync' => $creditSync,
            ];
        });
        $changesHere = 1; // reclass entry
        if ($result['settlement_payment_id'] !== null) {
            $changesHere += 2; // settlement row + expense link
        }
        if (!empty($result['credit_sync']['entry_id'])) {
            $changesHere++;
        }
        $repairChanges += $changesHere;
        repair_out('  APPLIED: reclass entry #' . $result['reclass_entry_id']
            . ($result['settlement_payment_id'] !== null
                ? ', settlement payment #' . $result['settlement_payment_id']
                    . ' (-' . repair_money($amount) . '), expense linked'
                : ', no settlement row (unmatched)')
            . (!empty($result['credit_sync'])
                ? ', credit sync action=' . $result['credit_sync']['action']
                : ''));
        if ($match !== null) {
            $owedAfter = yaman_order_credit_owed($db, $match['id']);
            $paidAfter = yaman_order_paid_net($db, $match['id']);
            repair_out('  order ' . $match['number'] . ' after: credit_owed=' . repair_money($owedAfter)
                . ' paid_net=' . repair_money($paidAfter)
                . ' remaining=' . repair_money($match['final'] - $paidAfter));
            // Keep the in-memory state exact for the next expense's matching.
            $repairStates[$match['id']]['owed'] = $owedAfter;
            $repairStates[$match['id']]['paid_net'] = $paidAfter;
            $repairStates[$match['id']]['remaining'] = repair_round($match['final'] - $paidAfter);
            $repairStates[$match['id']]['settled'] = yaman_order_settled_total($db, $match['id']);
        }
    } catch (Throwable $e) {
        $repairErrors[] = "C expense {$expenseNumber}: " . $e->getMessage();
        repair_out('  FAILED (rolled back): ' . $e->getMessage());
    }
}
if ($repairCUnmatched) {
    repair_out('Step C unmatched/manual expense ids: ' . implode(', ', $repairCUnmatched));
}

/* ------------------------------------------------------------------ */
/* Step B: customer credits — reclass remaining owed into 2200         */
/* ------------------------------------------------------------------ */

repair_out('');
repair_out('--- Step B: customer credits (reclass remaining owed Dr1230/Cr2200) ---');
repair_out('  (selection is taken after step C, so settled credits are no longer owed;');
repair_out('   desired reclass = credit_owed + settled, so 2200 nets to remaining owed)');

if ($repairApply) {
    $repairStates = repair_load_order_states($db, $repairDueId);
}

$repairBList = [];
$repairCancelledStaleReclass = [];
foreach ($repairStates as $state) {
    $diff = repair_round($state['desired_credit'] - $state['current_credit']);
    if ($state['cancelled']) {
        if (abs($diff) > 0.005) {
            $repairCancelledStaleReclass[] = $state;
        }
        continue;
    }
    if ($state['owed'] > 0.01 || abs($diff) > 0.005) {
        $state['credit_diff'] = $diff;
        $repairBList[] = $state;
    }
}
$repairBOwedTotal = 0.0;
foreach ($repairBList as $state) {
    $repairBOwedTotal += $state['owed'];
}
$repairBOwedTotal = repair_round($repairBOwedTotal);

foreach ($repairBList as $state) {
    repair_out(sprintf(
        'B order %s (id %d, %s, status %s, customer %s): final=%s paid_net=%s remaining=%s credit_owed=%s settled=%s desired_reclass_Cr2200=%s current_reclass_Cr2200=%s diff=%s',
        $state['number'], $state['id'], $state['date'] !== '' ? $state['date'] : '-',
        $state['status'] !== '' ? $state['status'] : '-',
        $state['customer_id'] !== null ? (string)$state['customer_id'] : '-',
        repair_money($state['final']), repair_money($state['paid_net']),
        repair_money($state['remaining']), repair_money($state['owed']),
        repair_money($state['settled']), repair_money($state['desired_credit']),
        repair_money($state['current_credit']), repair_money($state['credit_diff'])
    ));
    if (abs($state['credit_diff']) <= 0.005) {
        repair_out('  already reclassified correctly; no entry to post.');
        continue;
    }
    repair_out('  reclass to post: '
        . repair_signed_text($repairAccountsById, [
            $repairArId => $state['credit_diff'],
            $repairDueId => -$state['credit_diff'],
        ]));
    if (!$repairApply) {
        repair_ledger_add($repairLedger, [
            $repairArId => $state['credit_diff'],
            $repairDueId => -$state['credit_diff'],
        ]);
        $repairWouldChange++;
        $repairStates[$state['id']]['current_credit'] = $state['desired_credit'];
        repair_out('  DRY-RUN after (projected): current_reclass_Cr2200='
            . repair_money($state['desired_credit']));
        continue;
    }
    try {
        $sync = repair_txn($db, function () use ($db, $state, $repairCreatedBy) {
            return yaman_sync_order_credit_liability($db, $state['id'], $repairCreatedBy);
        });
        if ($sync['entry_id'] !== null) {
            $repairChanges++;
        }
        repair_out('  APPLIED: action=' . $sync['action']
            . ' entry=' . ($sync['entry_id'] !== null ? '#' . $sync['entry_id'] : '-')
            . ' current_reclass_Cr2200 after=' . repair_money($sync['desired_credit']));
    } catch (Throwable $e) {
        $repairErrors[] = "B order {$state['number']}: " . $e->getMessage();
        repair_out('  FAILED (rolled back): ' . $e->getMessage());
    }
}
repair_out('Step B orders listed: ' . count($repairBList));
repair_out('Step B total credit owed (sum of listed orders): ' . repair_money($repairBOwedTotal));
if ($repairCancelledStaleReclass) {
    repair_out('WARNING: cancelled orders with a stale order_credit reclass (not touched by step B, manual check): '
        . count($repairCancelledStaleReclass)
        . ' [order ids: ' . implode(', ', array_map(function ($s) { return $s['id']; }, $repairCancelledStaleReclass)) . ']');
}

/* ------------------------------------------------------------------ */
/* Step D: after / projected figures                                   */
/* ------------------------------------------------------------------ */

repair_out('');
repair_out('--- Step D: ' . ($repairApply ? 'after' : 'projected after (dry-run)') . ' ---');

/**
 * Dry-run P&L unposted-bucket delta from category flagging: approved rows
 * currently counted as unposted (no journal, not already excluded by
 * financial_calc's conditions) whose category the ensure step would flag.
 */
function repair_pl_flagging_delta(PDO $db, array $categoriesWouldFlag, array $categoriesById)
{
    if (!$categoriesWouldFlag || !yaman_oa_table_exists($db, 'expenses')) {
        return 0.0;
    }
    $wouldFlagIds = [];
    foreach ($categoriesWouldFlag as $category) {
        $wouldFlagIds[(int)$category['id']] = true;
    }
    $expenseCols = yaman_oa_columns($db, 'expenses');
    if (!in_array('category_id', $expenseCols, true)
        || !in_array('status', $expenseCols, true)
        || !in_array('amount', $expenseCols, true)) {
        return 0.0;
    }
    $delta = 0.0;
    $rows = $db->query("SELECT * FROM expenses WHERE status = 'approved'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $expense) {
        $categoryId = isset($expense['category_id']) && $expense['category_id'] !== null
            ? (int)$expense['category_id'] : null;
        if ($categoryId === null || !isset($wouldFlagIds[$categoryId])) {
            continue;
        }
        if (yaman_oa_journal_exists($db, 'expenses', (int)$expense['id'])) {
            continue; // already outside the unposted bucket
        }
        if (in_array('is_customer_refund', $expenseCols, true)
            && isset($expense['is_customer_refund']) && (int)$expense['is_customer_refund'] === 1) {
            continue;
        }
        if (in_array('settlement_payment_id', $expenseCols, true)
            && !empty($expense['settlement_payment_id'])) {
            continue;
        }
        if (in_array('refund_order_id', $expenseCols, true)
            && !empty($expense['refund_order_id'])) {
            continue;
        }
        $category = $categoriesById[$categoryId] ?? null;
        if ($category !== null) {
            list($name, $code) = repair_category_name_code($category);
            // financial_calc already excludes these exact patterns today.
            if (mb_strpos($name, 'تالف') !== false
                || trim($name) === 'المنتجات التالفة'
                || in_array(trim($code), ['DAMAGED', 'REFUND'], true)
                || (isset($category['is_customer_refund']) && (int)$category['is_customer_refund'] === 1)) {
                continue;
            }
        }
        $delta -= (float)$expense['amount'];
    }
    return repair_round($delta);
}

if ($repairApply) {
    $repairStatesAfter = repair_load_order_states($db, $repairDueId);
    $tbAfter = repair_trial_balance($db);
    $journal2200After = repair_round(-repair_account_signed_net($db, $repairDueId));
    $damagedBalanceAfter = repair_account_signed_net($db, $repairDamagedId);
    $owedAfter = repair_owed_total($repairStatesAfter);
    $bsAfter = repair_bs_credit($owedAfter, $journal2200After);
    $plAfter = repair_pl_expenses($db);
    $damagedNoEntryAfter = repair_damaged_no_entry_count($db, $repairStatesAfter);

    repair_print_trial_balance('after', $tbAfter);
    repair_out('  2200 balance after (Cr-Dr): ' . repair_money($journal2200After));
    repair_out('  Damaged-expense account balance after (Dr-Cr): ' . repair_money($damagedBalanceAfter));
    repair_print_bs_credit('after', $bsAfter);
    repair_print_pl('after', $plAfter);
    if ($repairPlBefore !== null && $plAfter !== null) {
        repair_out('  P&L expenses change: ' . repair_money($plAfter['total'] - $repairPlBefore['total'])
            . ' (damaged expense recognised at the order in step A; settlements are not expenses)');
    }
    repair_out('DAMAGED_NO_ENTRY_AFTER: ' . $damagedNoEntryAfter);
    if ($damagedNoEntryAfter !== 0) {
        $repairErrors[] = "damaged orders with no sale entry remain: {$damagedNoEntryAfter}";
    }
    if (abs(repair_round($tbAfter['dr'] - $tbAfter['cr'])) > 0.01) {
        $repairErrors[] = 'trial balance does not balance after repair (pre-existing imbalance or failed item)';
    }
} else {
    $tbProjected = repair_project_trial_balance($repairTbBefore, $repairLedgerGross, $repairAccountsById);
    $journal2200Projected = repair_round(
        $repairJournal2200Before - ($repairLedger[$repairDueId] ?? 0));
    $damagedBalanceProjected = repair_round(
        $repairDamagedBalanceBefore + ($repairLedger[$repairDamagedId] ?? 0));
    $owedProjected = repair_owed_total($repairStates);
    $bsProjected = repair_bs_credit($owedProjected, $journal2200Projected);
    $damagedNoEntryProjected = $repairDamagedNoEntryBefore - $repairAProjectedFixedNoEntry;

    repair_print_trial_balance('projected after', $tbProjected);
    repair_out('  2200 balance projected after (Cr-Dr): ' . repair_money($journal2200Projected));
    repair_out('  Damaged-expense account balance projected after (Dr-Cr): '
        . repair_money($damagedBalanceProjected));
    repair_print_bs_credit('projected after', $bsProjected);
    if ($repairPlBefore !== null) {
        $flaggingDelta = repair_pl_flagging_delta($db, $repairCategoriesWouldFlag, $repairCategoriesById);
        $plProjected = [
            'journal' => repair_round($repairPlBefore['journal'] + $repairPlJournalDelta),
            'unposted' => repair_round($repairPlBefore['unposted'] + $flaggingDelta),
            'total' => repair_round($repairPlBefore['total'] + $repairPlJournalDelta + $flaggingDelta),
        ];
        repair_print_pl('projected after', $plProjected);
        repair_out('  P&L expenses projected change: '
            . repair_money($plProjected['total'] - $repairPlBefore['total'])
            . ' (journal expense-account delta from step A ' . repair_money($repairPlJournalDelta)
            . '; unposted-bucket category-flagging delta ' . repair_money($flaggingDelta) . ')');
    } else {
        repair_print_pl('projected after', null);
    }
    repair_out('DAMAGED_NO_ENTRY_PROJECTED_AFTER: ' . $damagedNoEntryProjected
        . ' (current ' . $repairDamagedNoEntryBefore . ')');
}

/* ------------------------------------------------------------------ */
/* Summary                                                             */
/* ------------------------------------------------------------------ */

repair_out('');
repair_out('--- Summary ---');
repair_out('MODE: ' . $repairMode);
if ($repairApply) {
    repair_out('CHANGES: ' . $repairChanges);
} else {
    repair_out('CHANGES: 0 (dry-run; nothing written)');
    repair_out('WOULD CHANGE: ' . $repairWouldChange);
}
if ($repairCUnmatched) {
    repair_out('Unmatched legacy expenses needing manual follow-up (reclass posted/projected only): '
        . implode(', ', $repairCUnmatched));
}
if ($repairErrors) {
    repair_out('ERRORS: ' . count($repairErrors));
    foreach ($repairErrors as $error) {
        repair_out('  - ' . $error);
    }
    repair_out($repairApply
        ? 'Repair finished WITH ERRORS; fix the items above and re-run (idempotent).'
        : 'Dry-run found blocking problems above; fix them before --apply.');
    exit(1);
}
repair_out($repairApply
    ? 'Repair complete. Re-running --apply should report CHANGES: 0.'
    : 'Dry-run complete. Re-run with --apply to perform the repair.');
exit(0);
