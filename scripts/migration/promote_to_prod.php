<?php
/**
 * promote_to_prod.php
 * ------------------------------------------------------------------
 * Promote migrated data from a sandbox schema (SRC, e.g. migrasi_test)
 * into the production schema (DST, e.g. pos-bengkel), preserving the
 * production users / roles / permissions / cash_accounts / app_settings.
 *
 *   - Backup DST first with clone_full.php (rollback point)!
 *   - TRUNCATE the master + transaction tables in DST (keep auth & accounts).
 *   - Copy those tables from SRC, keeping uids intact (so cross-table FKs
 *     still match), but REMAP user_uid on sales / stock_receivings to the
 *     DST admin user.
 *   - Wipe the operational/test transaction tables (cash is reset).
 *
 * DESTRUCTIVE on DST. Runs in a single transaction.
 */

const ENV_PATH = __DIR__ . '/../../.env';
const PG_HOST  = '127.0.0.1';
const PG_PORT  = '5433';
const SRC      = 'migrasi_test';
const DST      = 'pos-bengkel';

$env = [];
foreach (file(ENV_PATH) as $l) {
    if (preg_match("/^\s*([A-Z_]+)\s*=\s*(.*)$/", $l, $m)) $env[$m[1]] = trim($m[2], " \"'\r\n");
}
$pg = new PDO("pgsql:host=" . PG_HOST . ";port=" . PG_PORT . ";dbname=" . $env["DB_DATABASE"],
    $env["DB_USERNAME"], $env["DB_PASSWORD"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 180]);
function qi($s){ return '"' . str_replace('"', '""', $s) . '"'; }

$adminDst = $pg->query("SELECT uid FROM " . qi(DST) . ".users WHERE username='admin_pos'")->fetchColumn();
if (!$adminDst) { fwrite(STDERR, "admin_pos not found in " . DST . "\n"); exit(1); }
echo DST . " admin=$adminDst\n";

$colStmt = $pg->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema=:s AND table_name=:t AND is_generated='NEVER' ORDER BY ordinal_position");
function cols($colStmt, $s, $t){ $colStmt->execute([':s' => $s, ':t' => $t]); return $colStmt->fetchAll(PDO::FETCH_COLUMN); }

// Tables copied wholesale from SRC (uids preserved).
$replace = ['categories','suppliers','products','members','sales','sale_items','stock_receivings','stock_receiving_items'];
// Operational/test tables emptied in DST (cash reset).
$wipe = ['cash_drawer_movements','cash_drawer_sessions','cash_ledger','stock_movements','expenses','expense_categories',
    'product_price_logs','purchase_order_items','purchase_orders','purchase_return_items',
    'purchase_return_settlements','purchase_returns','supplier_payments','supplier_credits',
    'stock_opname_items','stock_opnames','activity_logs'];

$pg->beginTransaction();
try {
    $all = array_merge($replace, $wipe);
    $list = implode(', ', array_map(fn($t) => qi(DST) . '.' . qi($t), $all));
    $pg->exec("TRUNCATE $list CASCADE");
    echo "truncated " . count($all) . " tables\n";

    foreach ($replace as $t) {
        $c = cols($colStmt, SRC, $t);
        $selectCols = [];
        foreach ($c as $col) {
            if (($t === 'sales' || $t === 'stock_receivings') && $col === 'user_uid') {
                $selectCols[] = $pg->quote($adminDst) . "::uuid";
            } else {
                $selectCols[] = qi($col);
            }
        }
        $insCols = implode(', ', array_map('qi', $c));
        $selSql = implode(', ', $selectCols);
        $n = $pg->exec("INSERT INTO " . qi(DST) . "." . qi($t) . " ($insCols) SELECT $selSql FROM " . qi(SRC) . "." . qi($t));
        echo "  copied $t: $n\n";
    }

    $pg->commit();
    echo "COMMITTED\n";
} catch (Throwable $e) {
    $pg->rollBack();
    echo "ROLLED BACK -- " . $e->getMessage() . "\n";
    exit(1);
}
