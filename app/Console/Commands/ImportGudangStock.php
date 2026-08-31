<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import stok dan harga untuk Gudang Pusat dari file master barang HTML-Excel.
 *
 * Idempotent: Menggunakan nilai absolut (stok = stock_akhir), aman dijalankan ulang.
 *
 * Usage:
 *   php artisan import:gudang-stock "G:\Data Master Barang-GUDANG MSG periode 2026-08-18 09_52_34.xls" --dry-run
 *   php artisan import:gudang-stock "G:\Data Master Barang-GUDANG MSG periode 2026-08-18 09_52_34.xls"
 *   php artisan import:gudang-stock "path/to/file.xls" --store=d956239c-b3df-46f0-8b79-04714d941644
 */
class ImportGudangStock extends Command
{
    protected $signature = 'import:gudang-stock
        {file : Path file Excel HTML (.xls)}
        {--store= : UID toko target (default: auto-detect Gudang)}
        {--dry-run : Simulasi tanpa menyimpan ke database}';

    protected $description = 'Import stok akhir dan harga ke product_stores untuk Gudang Pusat dari file master gudang';

    public function handle(): int
    {
        $filePath = $this->argument('file');
        if (!file_exists($filePath)) {
            $this->error("File tidak ditemukan: {$filePath}");
            return self::FAILURE;
        }

        $isDryRun = (bool) $this->option('dry-run');
        if ($isDryRun) {
            $this->warn('=== MODE SIMULASI (DRY-RUN) - Tidak ada data yang diubah ===');
        }

        // 1. Resolve Store Target
        $storeUid = $this->option('store');
        $store = null;
        if ($storeUid) {
            $store = Store::where('uid', $storeUid)->first();
        } else {
            $store = Store::where('nama', 'ILIKE', '%Gudang%')->first()
                ?? Store::where('nama', 'LIKE', '%Gudang%')->first();
        }

        if (!$store) {
            $this->error('Store target tidak ditemukan. Harap tentukan dengan opsi --store=<uid>');
            return self::FAILURE;
        }

        $this->info("Target Store: {$store->nama} ({$store->uid})");

        // 2. Load Mapping DB Products (Barcode & Nama)
        $this->info('Memuat data master produk dari database...');
        $products = DB::table('products')
            ->select(['uid', 'barcode', 'nama', 'harga_beli', 'harga_jual'])
            ->get();
        
        $productsByBarcode = [];
        $productsByName = [];
        foreach ($products as $p) {
            if (!empty($p->barcode)) {
                $productsByBarcode[trim((string) $p->barcode)] = $p;
            }
            if (!empty($p->nama)) {
                $productsByName[mb_strtolower(trim((string) $p->nama))] = $p;
            }
        }
        $this->info("Total master produk dimuat: " . count($products) . " produk.");

        // 3. Load Existing ProductStores Pivot for Target Store
        $this->info('Memuat data pivot toko yang sudah ada...');
        $existingPivots = DB::table('product_stores')
            ->where('store_uid', $store->uid)
            ->select(['id', 'product_uid', 'stok', 'harga_jual', 'harga_beli', 'harga_grosir', 'min_qty_grosir', 'is_grosir'])
            ->get()
            ->keyBy('product_uid');
        $this->info("Total pivot dimuat: " . count($existingPivots) . " record.");

        // 4. Stream HTML Table File
        $this->info("Membaca dan memproses file: {$filePath} ...");
        $handle = fopen($filePath, 'r');
        if (!$handle) {
            $this->error("Gagal membuka file: {$filePath}");
            return self::FAILURE;
        }

        $totalRows = 0;
        $matchedBarcode = 0;
        $matchedName = 0;
        $unmatched = 0;
        $withStockCount = 0;
        $toUpdate = [];
        $toInsert = [];
        $now = now();

        while (($line = fgets($handle)) !== false) {
            if (strpos($line, '<tr>') !== false) {
                $rowStr = $line;
                while (strpos($rowStr, '</tr>') === false && ($nextLine = fgets($handle)) !== false) {
                    $rowStr .= $nextLine;
                }

                if (preg_match_all('/<td[^>]*>(.*?)<\/td>/is', $rowStr, $matches)) {
                    $cols = $matches[1];
                    if (count($cols) < 12) {
                        continue;
                    }

                    $totalRows++;
                    $sku = trim(strip_tags($cols[0]));
                    $nama = trim(strip_tags($cols[2]));
                    $hargaBeli = floatval(trim(strip_tags($cols[3])));
                    $hargaJual = floatval(trim(strip_tags($cols[4])));
                    $hargaGrosir = !empty($cols[6]) ? floatval(trim(strip_tags($cols[6]))) : 0;
                    $minQtyGrosir = !empty($cols[10]) ? intval(trim(strip_tags($cols[10]))) : 0;
                    $stockAkhir = floatval(trim(strip_tags($cols[11])));

                    if ($stockAkhir > 0) {
                        $withStockCount++;
                    }

                    // Matching Logic
                    $product = null;
                    if ($sku !== '' && isset($productsByBarcode[$sku])) {
                        $product = $productsByBarcode[$sku];
                        $matchedBarcode++;
                    } elseif ($nama !== '' && isset($productsByName[mb_strtolower($nama)])) {
                        $product = $productsByName[mb_strtolower($nama)];
                        $matchedName++;
                    } else {
                        $unmatched++;
                        continue;
                    }

                    // Check if pivot exists
                    $pivot = $existingPivots->get($product->uid);

                    $stokVal = (int) round($stockAkhir);
                    $hargaJualVal = (int) round($hargaJual > 0 ? $hargaJual : ($product->harga_jual ?? 0));
                    $hargaBeliVal = (int) round($hargaBeli > 0 ? $hargaBeli : ($product->harga_beli ?? 0));
                    $hargaGrosirVal = (int) round($hargaGrosir);
                    $minGrosirVal = (int) $minQtyGrosir;
                    $isGrosirVal = ($hargaGrosirVal > 0 && $minGrosirVal > 0);

                    if ($pivot) {
                        // Cek apakah ada perubahan nilai (idempotency check)
                        $isChanged = (
                            (int)$pivot->stok !== $stokVal ||
                            (int)$pivot->harga_jual !== $hargaJualVal ||
                            (int)$pivot->harga_beli !== $hargaBeliVal ||
                            (int)$pivot->harga_grosir !== $hargaGrosirVal ||
                            (int)$pivot->min_qty_grosir !== $minGrosirVal
                        );

                        if ($isChanged) {
                            $toUpdate[] = [
                                'id' => $pivot->id,
                                'stok' => $stokVal,
                                'harga_jual' => $hargaJualVal,
                                'harga_beli' => $hargaBeliVal,
                                'harga_beli_avg' => $hargaBeliVal,
                                'harga_grosir' => $hargaGrosirVal,
                                'min_qty_grosir' => $minGrosirVal,
                                'is_grosir' => $isGrosirVal,
                                'updated_at' => $now,
                            ];
                        }
                    } else {
                        $toInsert[] = [
                            'product_uid' => $product->uid,
                            'store_uid' => $store->uid,
                            'stok' => $stokVal,
                            'harga_jual' => $hargaJualVal,
                            'harga_beli' => $hargaBeliVal,
                            'harga_beli_avg' => $hargaBeliVal,
                            'harga_grosir' => $hargaGrosirVal,
                            'min_qty_grosir' => $minGrosirVal,
                            'is_grosir' => $isGrosirVal,
                            'status' => 'active',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }
            }
        }
        fclose($handle);

        // 5. Reporting Summary
        $this->newLine();
        $this->info("=== HASIL PARSING & MATCHING ===");
        $this->line("Total Baris Excel Diproses   : " . number_format($totalRows));
        $this->line("Produk dengan Stok > 0 di File: " . number_format($withStockCount));
        $this->line("Matched via Barcode (SKU)     : " . number_format($matchedBarcode));
        $this->line("Matched via Nama Produk       : " . number_format($matchedName));
        $this->line("Total Berhasil Dicocokkan     : " . number_format($matchedBarcode + $matchedName));
        $this->line("Unmatched (Tidak Ditemukan)   : " . number_format($unmatched));
        $this->line("Pivot Memerlukan Update       : " . number_format(count($toUpdate)));
        $this->line("Pivot Baru Memerlukan Insert  : " . number_format(count($toInsert)));

        if ($isDryRun) {
            $this->warn("\nSimulasi selesai. Jalankan tanpa --dry-run untuk menyimpan perubahan ke database.");
            return self::SUCCESS;
        }

        // 6. Database Execution (Chunked Transaction)
        $this->newLine();
        $this->info("Menyimpan perubahan ke database...");

        // Insert new pivots if any
        if (!empty($toInsert)) {
            $insertChunks = array_chunk($toInsert, 500);
            foreach ($insertChunks as $chunk) {
                ProductStore::withoutGlobalScope('store')->insertOrIgnore($chunk);
            }
            $this->info("+ " . count($toInsert) . " pivot baru berhasil di-insert.");
        }

        // Batch update existing pivots using efficient CASE SQL
        if (!empty($toUpdate)) {
            $updateChunks = array_chunk($toUpdate, 500);
            $bar = $this->output->createProgressBar(count($toUpdate));
            $bar->start();

            foreach ($updateChunks as $chunk) {
                DB::transaction(function () use ($chunk, $now) {
                    $ids = array_column($chunk, 'id');
                    $stokCases = '';
                    $jualCases = '';
                    $beliCases = '';
                    $grosirCases = '';
                    $minGrosirCases = '';
                    $isGrosirCases = '';

                    foreach ($chunk as $row) {
                        $id = (int) $row['id'];
                        $stokCases .= "WHEN id = {$id} THEN {$row['stok']} ";
                        $jualCases .= "WHEN id = {$id} THEN {$row['harga_jual']} ";
                        $beliCases .= "WHEN id = {$id} THEN {$row['harga_beli']} ";
                        $grosirCases .= "WHEN id = {$id} THEN {$row['harga_grosir']} ";
                        $minGrosirCases .= "WHEN id = {$id} THEN {$row['min_qty_grosir']} ";
                        $isGrosirBool = $row['is_grosir'] ? 'TRUE' : 'FALSE';
                        $isGrosirCases .= "WHEN id = {$id} THEN {$isGrosirBool} ";
                    }

                    $idList = implode(',', $ids);
                    $nowStr = $now->toDateTimeString();

                    $sql = "UPDATE product_stores SET
                        stok = CASE {$stokCases} ELSE stok END,
                        harga_jual = CASE {$jualCases} ELSE harga_jual END,
                        harga_beli = CASE {$beliCases} ELSE harga_beli END,
                        harga_beli_avg = CASE {$beliCases} ELSE harga_beli_avg END,
                        harga_grosir = CASE {$grosirCases} ELSE harga_grosir END,
                        min_qty_grosir = CASE {$minGrosirCases} ELSE min_qty_grosir END,
                        is_grosir = CASE {$isGrosirCases} ELSE is_grosir END,
                        updated_at = '{$nowStr}'
                    WHERE id IN ({$idList})";

                    DB::statement($sql);
                });

                $bar->advance(count($chunk));
            }
            $bar->finish();
            $this->newLine();
            $this->info("✓ " . count($toUpdate) . " pivot berhasil di-update.");
        }

        $this->newLine();
        $this->info("Selesai! Stok dan harga untuk {$store->nama} berhasil diimpor.");
        return self::SUCCESS;
    }
}
