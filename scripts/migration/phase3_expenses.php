<?php
/**
 * phase3_expenses.php
 * ------------------------------------------------------------------
 * Phase 3: expense data.
 *   biaya       -> expense_categories
 *   pengeluaran -> expenses
 *
 * Raw INSERT bypasses the Expense model observer, so NO cash_ledger rows
 * are created and account balances are untouched (expenses are records only;
 * cash is reset by design).
 *
 * expenses.cash_account_uid is NOT NULL, so it is pointed at the existing
 * 'cash' (Kas Utama) account purely to satisfy the constraint -- with the
 * observer bypassed there is no ledger/balance side effect.
 *
 * This script targets the schema in PG_SCHEMA directly (additive: INSERT only).
 */

const ENV_PATH  = __DIR__ . '/../../.env';
const PG_HOST   = '127.0.0.1';
const PG_PORT   = '5433';
const PG_SCHEMA = 'pos-bengkel';
const MY_DSN    = 'mysql:host=127.0.0.1;port=33061;dbname=toko_1_3;charset=utf8mb4';
const MY_USER   = 'root';
const MY_PASS   = 'migrate123';

$env = [];
foreach (file(ENV_PATH) as $l) {
    if (preg_match("/^\s*([A-Z_]+)\s*=\s*(.*)$/", $l, $m)) $env[$m[1]] = trim($m[2], " \"'\r\n");
}
$my = new PDO(MY_DSN, MY_USER, MY_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pg = new PDO("pgsql:host=" . PG_HOST . ";port=" . PG_PORT . ";dbname=" . $env["DB_DATABASE"],
    $env["DB_USERNAME"], $env["DB_PASSWORD"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 120]);
$pg->exec('SET search_path TO ' . $pg->quote(PG_SCHEMA));

function uuid(): string {
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}
function money($v): int { return (int) round((float) $v); }
function cleanDate($v): ?string {
    if (!$v || str_starts_with((string)$v, '0000') || str_starts_with((string)$v, '1899')) return null;
    return $v;
}
$now = date('Y-m-d H:i:s');

$adminUid = $pg->query("SELECT uid FROM users WHERE username='admin_pos'")->fetchColumn();
$cashUid  = $pg->query("SELECT uid FROM cash_accounts WHERE tipe='cash' LIMIT 1")->fetchColumn();
if (!$adminUid || !$cashUid) { fwrite(STDERR, "missing admin or cash account\n"); exit(1); }

$pg->beginTransaction();
try {
    // 1. biaya -> expense_categories (map kode -> uid)
    $catMap = [];
    $insCat = $pg->prepare('INSERT INTO expense_categories (uid, nama, is_recurring, created_at, updated_at) VALUES (?,?,?,?,?)');
    $nc = 0;
    foreach ($my->query("SELECT kode, nama FROM biaya") as $r) {
        $nama = trim((string)($r['nama'] ?? '')) !== '' ? $r['nama'] : $r['kode'];
        $uid = uuid();
        $insCat->execute([$uid, $nama, 'f', $now, $now]);
        $catMap[$r['kode']] = $uid;
        $nc++;
    }
    $fallbackCat = $catMap[array_key_first($catMap)] ?? null;
    echo "expense_categories inserted: $nc\n";

    // 2. pengeluaran -> expenses (raw insert, bypass observer)
    $insExp = $pg->prepare('INSERT INTO expenses (uid, nomor_pengeluaran, nama, expense_category_uid, cash_account_uid, amount, catatan, tanggal, user_uid, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $ne = 0; $seq = 0;
    foreach ($my->query("SELECT kode, tanggal, kd_biaya, keterangan, jumlah FROM pengeluaran") as $r) {
        $catUid = $catMap[$r['kd_biaya']] ?? $fallbackCat;
        $tgl = cleanDate($r['tanggal']) ?? date('Y-m-d');
        $kode = trim((string)$r['kode']);
        $nomor = $kode !== '' ? $kode : ('MIG-EXP-' . str_pad((string)(++$seq), 5, '0', STR_PAD_LEFT));
        $datePrefix = date('dmy', strtotime($tgl));
        $nama = trim((string)($r['keterangan'] ?? '')) !== '' ? $r['keterangan'] : ($datePrefix . '#Pengeluaran');
        $insExp->execute([uuid(), $nomor, $nama, $catUid, $cashUid,
            money($r['jumlah']), ($r['keterangan'] ?: null), $tgl, $adminUid, $now, $now]);
        $ne++;
    }
    echo "expenses inserted: $ne\n";

    $pg->commit();
    echo "COMMITTED\n";
} catch (Throwable $e) {
    $pg->rollBack();
    echo "ROLLED BACK -- " . $e->getMessage() . "\n";
    exit(1);
}
