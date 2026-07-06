<?php
/**
 * phase2_transactions.php
 * ------------------------------------------------------------------
 * Phase 2: transactional data (depends on phase1_master.php maps).
 *   penjualan / itempenjualan -> sales / sale_items
 *   pembelian / itempembelian -> stock_receivings / stock_receiving_items
 *
 * IMPORTANT: uses raw chunked bulk INSERT, which bypasses Eloquent model
 * observers. This is intentional so that NO cash_ledger rows are created and
 * stock is NOT deducted again (stock came as a snapshot from barang.toko).
 * Cash is reset by design (legacy app had no cash ledger).
 *
 * - All sales are imported as status='completed', metode_pembayaran='cash'.
 * - sales.user_uid / stock_receivings.user_uid are set to the seeded admin.
 * - Items referencing an unknown product code are routed to a placeholder product.
 */

const ENV_PATH  = __DIR__ . '/../../.env';
const PG_HOST   = '127.0.0.1';
const PG_PORT   = '5433';
const PG_SCHEMA = 'migrasi_test';
const MY_DSN    = 'mysql:host=127.0.0.1;port=33061;dbname=toko_1_3;charset=utf8mb4';
const MY_USER   = 'root';
const MY_PASS   = 'migrate123';
const MAP_FILE  = __DIR__ . '/_mig_maps.json';

$env = [];
foreach (file(ENV_PATH) as $l) {
    if (preg_match("/^\s*([A-Z_]+)\s*=\s*(.*)$/", $l, $m)) $env[$m[1]] = trim($m[2], " \"'\r\n");
}
$maps = json_decode(file_get_contents(MAP_FILE), true);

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
function cleanTs($v): ?string {
    if (!$v || str_starts_with((string)$v, '0000') || str_starts_with((string)$v, '1899')) return null;
    return $v . ' 00:00:00';
}
function bulkInsert(PDO $pg, string $table, array $cols, array $rows, int $chunk = 500): void {
    if (!$rows) return;
    $colSql = implode(',', array_map(fn($c) => '"' . $c . '"', $cols));
    foreach (array_chunk($rows, $chunk) as $batch) {
        $place = implode(',', array_fill(0, count($batch), '(' . implode(',', array_fill(0, count($cols), '?')) . ')'));
        $flat = [];
        foreach ($batch as $r) foreach ($cols as $c) $flat[] = $r[$c];
        $pg->prepare("INSERT INTO \"$table\" ($colSql) VALUES $place")->execute($flat);
    }
}
$now = date('Y-m-d H:i:s');

$adminUid = $pg->query("SELECT uid FROM users WHERE username='admin_pos'")->fetchColumn();
if (!$adminUid) { fwrite(STDERR, "admin user not found\n"); exit(1); }

$placeholderProduct = $pg->query("SELECT uid FROM products WHERE nama='Produk Migrasi (Tidak Dikenal)'")->fetchColumn();
if (!$placeholderProduct) {
    $placeholderProduct = uuid();
    $pg->prepare('INSERT INTO products (uid, nama, stok, harga_jual, harga_beli, margin, status, is_jasa, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
       ->execute([$placeholderProduct, 'Produk Migrasi (Tidak Dikenal)', 0, 0, 0, 0, 'active', 'f', $now, $now]);
    echo "placeholder product created\n";
}
$placeholderSupplier = $maps['supplier']['__PLACEHOLDER__'];

// ===== SALES =====
$saleUidByKode = [];
$saleRows = [];
$genSeq = 0;
foreach ($my->query("SELECT kode, tanggal, pelanggan, subtotal, diskon_rupiah, tax_rupiah, jumlah, bayar, kembali FROM penjualan") as $r) {
    $uid = uuid();
    $kode = trim((string)$r['kode']);
    $nomor = $kode !== '' ? $kode : ('MIG-S-' . str_pad((string)(++$genSeq), 6, '0', STR_PAD_LEFT));
    // Key by the raw (possibly empty) kode so items — which reference the raw kode —
    // still match. Legacy data has at most one empty-kode sale, so no key collision.
    $saleUidByKode[$kode] = $uid;
    $ts = cleanTs($r['tanggal']) ?? $now;
    $saleRows[] = [
        'uid' => $uid, 'user_uid' => $adminUid,
        'member_uid' => ($maps['pelanggan'][$r['pelanggan']] ?? null),
        'nomor_transaksi' => $nomor, 'status' => 'completed', 'metode_pembayaran' => 'cash',
        'subtotal' => money($r['subtotal']), 'diskon' => money($r['diskon_rupiah']),
        'pajak' => money($r['tax_rupiah']), 'total' => money($r['jumlah']),
        'nominal_bayar' => money($r['bayar']), 'kembalian' => money($r['kembali']),
        'debt_amount' => 0, 'is_offline' => 'f', 'created_at' => $ts, 'updated_at' => $ts,
    ];
}
$pg->beginTransaction();
bulkInsert($pg, 'sales', ['uid','user_uid','member_uid','nomor_transaksi','status','metode_pembayaran','subtotal','diskon','pajak','total','nominal_bayar','kembalian','debt_amount','is_offline','created_at','updated_at'], $saleRows);
$pg->commit();
echo "sales inserted: " . count($saleRows) . "\n";

// ===== SALE ITEMS =====
$itemRows = [];
$skipNoSale = 0;
foreach ($my->query("SELECT kode, kode_barang, nama_barang, qty, harga, subtotal, hpp FROM itempenjualan") as $r) {
    $saleUid = $saleUidByKode[trim((string)$r['kode'])] ?? null;
    if (!$saleUid) { $skipNoSale++; continue; }
    $prodUid = $maps['barang'][$r['kode_barang']] ?? $placeholderProduct;
    $itemRows[] = [
        'uid' => uuid(), 'sale_uid' => $saleUid, 'product_uid' => $prodUid,
        'nama_produk' => ($r['nama_barang'] ?: '(tanpa nama)'),
        'harga_satuan' => money($r['harga']), 'kuantitas' => (int) round((float)$r['qty']),
        'subtotal' => money($r['subtotal']), 'is_taxable' => 't', 'diskon_item' => 0,
        // harga_beli = COGS snapshot from legacy hpp (needed for gross-profit reports).
        'harga_beli' => money($r['hpp']), 'created_at' => $now, 'updated_at' => $now,
    ];
}
$pg->beginTransaction();
bulkInsert($pg, 'sale_items', ['uid','sale_uid','product_uid','nama_produk','harga_satuan','kuantitas','subtotal','is_taxable','diskon_item','harga_beli','created_at','updated_at'], $itemRows);
$pg->commit();
echo "sale_items inserted: " . count($itemRows) . " (skipped orphan: $skipNoSale)\n";

// ===== STOCK RECEIVINGS =====
$rcvUidByKode = [];
$rcvRows = [];
$genSeq = 0;
foreach ($my->query("SELECT kode, tanggal, supplier, jumlah FROM pembelian") as $r) {
    $uid = uuid();
    $kode = trim((string)$r['kode']);
    $nomor = $kode !== '' ? $kode : ('MIG-R-' . str_pad((string)(++$genSeq), 6, '0', STR_PAD_LEFT));
    $rcvUidByKode[$kode !== '' ? $kode : $nomor] = $uid;
    $supUid = $maps['supplier'][$r['supplier']] ?? $placeholderSupplier;
    $ts = cleanTs($r['tanggal']);
    $rcvRows[] = [
        'uid' => $uid, 'user_uid' => $adminUid, 'supplier_uid' => $supUid,
        'nomor_penerimaan' => $nomor, 'nomor_faktur' => ($kode !== '' ? $kode : $nomor),
        'status' => 'completed', 'status_pembayaran' => 'paid', 'nilai_faktur' => money($r['jumlah']),
        'tanggal_terima' => (cleanTs($r['tanggal']) ? $r['tanggal'] : null),
        'created_at' => $ts ?? $now, 'updated_at' => $ts ?? $now,
    ];
}
$pg->beginTransaction();
bulkInsert($pg, 'stock_receivings', ['uid','user_uid','supplier_uid','nomor_penerimaan','nomor_faktur','status','status_pembayaran','nilai_faktur','tanggal_terima','created_at','updated_at'], $rcvRows);
$pg->commit();
echo "stock_receivings inserted: " . count($rcvRows) . "\n";

// ===== SUPPLIER PAYMENTS =====
$paymentRows = [];
$cashAccountUid = $pg->query("SELECT uid FROM cash_accounts ORDER BY created_at ASC LIMIT 1")->fetchColumn();

foreach ($rcvRows as $rcv) {
    if ($rcv['status_pembayaran'] === 'paid') {
        $paymentRows[] = [
            'uid' => uuid(),
            'stock_receiving_uid' => $rcv['uid'],
            'user_uid' => $rcv['user_uid'],
            'cash_account_uid' => $cashAccountUid,
            'nomor_pembayaran' => 'TX-PAY-' . date('Ymd', strtotime($rcv['tanggal_terima'] ?? date('Y-m-d'))) . '-' . strtoupper(substr(md5(uniqid()), 0, 4)),
            'jumlah_bayar' => $rcv['nilai_faktur'],
            'metode_pembayaran' => 'Cash',
            'status' => 'completed',
            'tanggal_bayar' => $rcv['tanggal_terima'] ?? date('Y-m-d'),
            'created_at' => $rcv['created_at'],
            'updated_at' => $rcv['updated_at'],
        ];
    }
}
$pg->beginTransaction();
bulkInsert($pg, 'supplier_payments', ['uid','stock_receiving_uid','user_uid','cash_account_uid','nomor_pembayaran','jumlah_bayar','metode_pembayaran','status','tanggal_bayar','created_at','updated_at'], $paymentRows);
$pg->commit();
echo "supplier_payments inserted: " . count($paymentRows) . "\n";

// ===== STOCK RECEIVING ITEMS =====
$rcvItemRows = [];
$skipNoRcv = 0;
foreach ($my->query("SELECT kode, kode_barang, qty, harga_beli FROM itempembelian") as $r) {
    $rcvUid = $rcvUidByKode[trim((string)$r['kode'])] ?? null;
    if (!$rcvUid) { $skipNoRcv++; continue; }
    $prodUid = $maps['barang'][$r['kode_barang']] ?? $placeholderProduct;
    $rcvItemRows[] = [
        'uid' => uuid(), 'stock_receiving_uid' => $rcvUid, 'product_uid' => $prodUid,
        'kuantitas' => (int) round((float)$r['qty']), 'harga_beli' => money($r['harga_beli']),
        'update_harga_jual' => 'f', 'created_at' => $now, 'updated_at' => $now,
    ];
}
$pg->beginTransaction();
bulkInsert($pg, 'stock_receiving_items', ['uid','stock_receiving_uid','product_uid','kuantitas','harga_beli','update_harga_jual','created_at','updated_at'], $rcvItemRows);
$pg->commit();
echo "stock_receiving_items inserted: " . count($rcvItemRows) . " (skipped orphan: $skipNoRcv)\n";
echo "DONE\n";
