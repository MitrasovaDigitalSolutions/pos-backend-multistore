<?php
/**
 * phase1_master.php
 * ------------------------------------------------------------------
 * Phase 1 of the legacy migration (toko_1_3 MySQL -> POS Postgres).
 * Migrates MASTER data and builds kode->uid maps (saved to JSON for phase 2):
 *   kategori  -> categories
 *   supplier  -> suppliers   (+ 1 placeholder for orphan references)
 *   barang    -> products    (no brand; barcode deduped; decimals->int)
 *   pelanggan -> members     (phone deduped; placeholder dates -> null)
 *
 * Source : temporary MySQL container holding the legacy dump.
 * Target : an EMPTY Postgres schema (see clone_structure.php) reached via tunnel.
 *
 * Adjust the constants below to your environment. No secrets hard-coded
 * for Postgres (read from .env); MySQL creds are for the throwaway container.
 */

const ENV_PATH   = __DIR__ . '/../../.env';
const PG_HOST    = '127.0.0.1';
const PG_PORT    = '5433';
const PG_SCHEMA  = 'migrasi_test';
const MY_DSN     = 'mysql:host=127.0.0.1;port=33061;dbname=toko_1_3;charset=utf8mb4';
const MY_USER    = 'root';
const MY_PASS    = 'migrate123';
const MAP_FILE   = __DIR__ . '/_mig_maps.json';

$env = [];
foreach (file(ENV_PATH) as $l) {
    if (preg_match("/^\s*([A-Z_]+)\s*=\s*(.*)$/", $l, $m)) $env[$m[1]] = trim($m[2], " \"'\r\n");
}

$my = new PDO(MY_DSN, MY_USER, MY_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pg = new PDO("pgsql:host=" . PG_HOST . ";port=" . PG_PORT . ";dbname=" . $env["DB_DATABASE"],
    $env["DB_USERNAME"], $env["DB_PASSWORD"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 60]);
$pg->exec('SET search_path TO ' . $pg->quote(PG_SCHEMA));

function uuid(): string {
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}
function money($v): int { return (int) round((float) $v); }
function cleanDate($v): ?string {
    if (!$v || $v === '0000-00-00' || $v === '1899-12-30') return null;
    return $v;
}
$now = date('Y-m-d H:i:s');
$maps = ['kategori' => [], 'supplier' => [], 'barang' => [], 'pelanggan' => []];

// 1. kategori -> categories
$pg->beginTransaction();
$ins = $pg->prepare('INSERT INTO categories (uid, nama, created_at, updated_at) VALUES (?,?,?,?)');
$n = 0;
foreach ($my->query("SELECT kode, title FROM kategori") as $r) {
    $nama = trim((string)($r['title'] ?? '')) !== '' ? $r['title'] : $r['kode'];
    if (trim((string)$nama) === '') continue;
    $uid = uuid();
    $ins->execute([$uid, $nama, $now, $now]);
    $maps['kategori'][$r['kode']] = $uid;
    $n++;
}
$pg->commit();
echo "categories: $n\n";

// 2. supplier -> suppliers (+ placeholder)
$pg->beginTransaction();
$ins = $pg->prepare('INSERT INTO suppliers (uid, nama, email, nomor_telepon, alamat, created_at, updated_at) VALUES (?,?,?,?,?,?,?)');
$n = 0;
foreach ($my->query("SELECT kode, nama, email, telp, alamat FROM supplier") as $r) {
    $nama = trim((string)($r['nama'] ?? '')) !== '' ? $r['nama'] : ('Supplier ' . $r['kode']);
    $uid = uuid();
    $ins->execute([$uid, $nama, ($r['email'] ?: null), ($r['telp'] ?: null), ($r['alamat'] ?: null), $now, $now]);
    $maps['supplier'][$r['kode']] = $uid;
    $n++;
}
$placeholderSupplier = uuid();
$ins->execute([$placeholderSupplier, 'Supplier Migrasi', null, null, null, $now, $now]);
$maps['supplier']['__PLACEHOLDER__'] = $placeholderSupplier;
$pg->commit();
echo "suppliers: $n (+1 placeholder)\n";

// 3. barang -> products (no brand; dedupe barcode)
$pg->beginTransaction();
$ins = $pg->prepare('INSERT INTO products (uid, nama, merek, barcode, stok, harga_jual, harga_beli, margin, status, is_jasa, category_uid, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
$seenBarcode = [];
$n = 0;
foreach ($my->query("SELECT kode, nama, kategori, kode_barcode, harga_toko, hpp, toko, jenis FROM barang") as $r) {
    $nama = trim((string)($r['nama'] ?? '')) !== '' ? $r['nama'] : $r['kode'];
    $bc = trim((string)($r['kode_barcode'] ?? ''));
    if ($bc === '' || isset($seenBarcode[$bc])) { $bc = null; } else { $seenBarcode[$bc] = true; }
    $catUid = $maps['kategori'][$r['kategori']] ?? null;
    $isJasa = (strtoupper(trim((string)$r['jenis'])) === 'JASA');
    $uid = uuid();
    $hargaJual = money($r['harga_toko']);
    $hargaBeli = money($r['hpp']);
    // Markup-on-cost % mirroring Product::saving(); jasa or missing cost/price -> 0.
    // Clamp to the numeric(5,2) column ceiling (999.99) for extreme low-cost outliers.
    $margin = (!$isJasa && $hargaBeli > 0 && $hargaJual > 0)
        ? min(round((($hargaJual - $hargaBeli) / $hargaBeli) * 100, 2), 999.99)
        : 0.00;
    $ins->execute([$uid, $nama, null, $bc, money($r['toko']), $hargaJual, $hargaBeli,
        $margin, 'active', $isJasa ? 't' : 'f', $catUid, $now, $now]);
    $maps['barang'][$r['kode']] = $uid;
    $n++;
}
$pg->commit();
echo "products: $n\n";

// 4. pelanggan -> members (dedupe phone; kode required & unique)
$pg->beginTransaction();
$ins = $pg->prepare('INSERT INTO members (uid, kode, nama, email, nomor_telepon, alamat, tanggal_lahir, poin, hutang, status, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
$seenPhone = [];
$n = 0;
foreach ($my->query("SELECT kode, nama, email, telp, alamat, tgllahir, point, saldo_piutang FROM pelanggan") as $r) {
    $kode = trim((string)$r['kode']);
    if ($kode === '') continue;
    $nama = trim((string)($r['nama'] ?? '')) !== '' ? $r['nama'] : $kode;
    $phone = trim((string)($r['telp'] ?? ''));
    if ($phone === '' || isset($seenPhone[$phone])) { $phone = null; } else { $seenPhone[$phone] = true; }
    $uid = uuid();
    $ins->execute([$uid, $kode, $nama, ($r['email'] ?: null), $phone, ($r['alamat'] ?: null),
        cleanDate($r['tgllahir']), money($r['point']), money($r['saldo_piutang']), 'active', $now, $now]);
    $maps['pelanggan'][$kode] = $uid;
    $n++;
}
$pg->commit();
echo "members: $n\n";

file_put_contents(MAP_FILE, json_encode($maps));
echo "maps saved to " . MAP_FILE . "\n";
