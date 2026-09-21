<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\Category;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ChartOfAccount;
use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Production;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class ImportKonveksiDataCommand extends Command
{
    protected $signature = 'konveksi:import 
        {--dir= : Direktori tempat file Excel konveksi berada}
        {--stock-file= : Path spesifik ke file Laporan stock barang.xlsx}
        {--cash-file= : Path spesifik ke file Laporan Konveksi.xlsx}
        {--fresh : Hapus data transaksional & operasional lama sebelum import}
        {--dry-run : Jalankan simulasi tanpa commit ke database}';

    protected $description = 'Import dinamis data master produk, modal awal, kas, aset, dan riwayat produksi konveksi dari file Excel';

    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        if ($isDryRun) {
            $this->warn('=== MODE SIMULASI (DRY-RUN) - TIDAK ADA DATA YANG DIUBAH ===');
        }

        // 1. Resolve Excel Files
        $dir = $this->option('dir') ?: base_path('../konveksi_data');
        if (!is_dir($dir)) {
            $dir = storage_path('app/konveksi');
        }

        $stockFilePath = $this->option('stock-file') ?: $this->findFile($dir, ['*Laporan*stock*.xlsx', '*stock*.xlsx']);
        $cashFilePath = $this->option('cash-file') ?: $this->findFile($dir, ['*Laporan*Konveksi*.xlsx', '*Konveksi*.xlsx']);

        if (!$stockFilePath || !file_exists($stockFilePath)) {
            $this->error("File Laporan Stock tidak ditemukan di {$dir}. Berikan opsi --stock-file=/path/to/file.xlsx");
            return self::FAILURE;
        }

        if (!$cashFilePath || !file_exists($cashFilePath)) {
            $this->error("File Laporan Kas Konveksi tidak ditemukan di {$dir}. Berikan opsi --cash-file=/path/to/file.xlsx");
            return self::FAILURE;
        }

        $this->info("Stock File: {$stockFilePath}");
        $this->info("Cash File : {$cashFilePath}");

        // 2. Resolve Store & User
        $store = Store::where('nama', 'ILIKE', '%Gudang%')->first() ?? Store::first();
        if (!$store) {
            $this->error('Toko target tidak ditemukan.');
            return self::FAILURE;
        }

        $user = User::where('email', 'admin@pos.com')->first() ?? User::first();
        if (!$user) {
            $this->error('User admin tidak ditemukan.');
            return self::FAILURE;
        }

        app()->instance(StoreContext::class, new StoreContext($store));
        Auth::login($user);
        $this->info("Target Store: {$store->nama} ({$store->uid})");
        $this->info("Operator User: {$user->name} ({$user->uid})");

        DB::beginTransaction();

        try {
            if ($this->option('fresh')) {
                $this->warn('Membersihkan data transaksional dan operasional konveksi (--fresh)...');

                DB::table('production_materials')->delete();
                DB::table('production_outputs')->delete();
                DB::table('production_additional_costs')->delete();
                DB::table('productions')->delete();

                DB::table('product_boms')->delete();
                DB::table('stock_movements')->delete();
                DB::table('product_price_logs')->delete();
                DB::table('product_stores')->delete();
                DB::table('products')->delete();

                DB::table('expenses')->delete();
                DB::table('asset_penyusutans')->delete();
                DB::table('assets')->delete();

                DB::table('cash_drawer_movements')->delete();
                DB::table('cash_drawer_sessions')->delete();

                DB::table('cash_ledger')->delete();
                DB::table('general_ledger')->delete();

                CashAccount::query()->update(['saldo' => 0]);

                $this->info('Data operasional lama berhasil dibersihkan.');
            }

            // 3. Setup Categories & Cash Account
            $this->info('1. Menyiapkan Kategori & Akun Kas...');
            $catKaos = Category::firstOrCreate(['nama' => 'Kaos']);
            $catKain = Category::firstOrCreate(['nama' => 'Kain']);
            $catJahit = Category::firstOrCreate(['nama' => 'Perlengkapan Jahit']);

            $cashAccount = CashAccount::where('store_uid', $store->uid)->where('tipe', 'cash')->first()
                ?? CashAccount::firstOrCreate(
                    ['store_uid' => $store->uid, 'tipe' => 'cash'],
                    ['nama' => 'Kas Utama', 'deskripsi' => 'Kas Operasional Unit Konveksi', 'saldo' => 0, 'is_active' => true]
                );

            // 4. Parse Master Products from Stock File
            $this->info('2. Parsing Master Data Produk dari Excel...');
            $products = $this->parseMasterProducts($stockFilePath, $catKaos, $catKain, $catJahit, $store, $user);
            $this->info('   Total SKU terdaftar: ' . count($products));

            // 5. Parse Cash Ledger & Assets from Cash File
            $this->info('3. Parsing Mutasi Kas & Aset dari Excel...');
            $this->parseCashAndAssets($cashFilePath, $products, $store, $cashAccount, $user);

            // 6. Parse Stock Movements & Productions from Stock File
            $this->info('4. Parsing Riwayat Barang Masuk, Keluar & Produksi dari Excel...');
            $this->parseStockAndProductions($stockFilePath, $products, $store, $user);

            if ($isDryRun) {
                DB::rollBack();
                $this->warn('Simulasi selesai. Semua perubahan di-rollback (Dry-run).');
            } else {
                DB::commit();
                $this->info('=== MIGRASI DATA KONVEKSI DARI EXCEL BERHASIL 100% ===');
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Terjadi kesalahan saat parsing Excel: ' . $e->getMessage());
            $this->error($e->getTraceAsString());
            return self::FAILURE;
        }
    }

    private function findFile(string $dir, array $patterns): ?string
    {
        if (!is_dir($dir)) {
            return null;
        }

        foreach ($patterns as $pattern) {
            $matches = glob(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $pattern);
            if (!empty($matches)) {
                return $matches[0];
            }
        }
        return null;
    }

    private function parseDate($cellValue): Carbon
    {
        if (is_numeric($cellValue)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject($cellValue));
        }

        try {
            return Carbon::parse($cellValue);
        } catch (\Exception $e) {
            return Carbon::now();
        }
    }

    private function parseMasterProducts(string $filePath, Category $catKaos, Category $catKain, Category $catJahit, Store $store, User $user): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheetByName('Laporanstock') ?? $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();

        $products = [];

        // Scan rows 7 to highest row
        for ($r = 7; $r <= $highestRow; $r++) {
            $code = trim((string) $sheet->getCell('B' . $r)->getValue());
            $rawName = trim((string) $sheet->getCell('C' . $r)->getValue());
            $name = preg_replace('/\s+/', ' ', $rawName);

            if (empty($code) || empty($name)) {
                continue;
            }

            // Stop when reaching additional notes section
            if (str_starts_with(strtolower($code), 'tambahan') || str_starts_with($code, '*')) {
                break;
            }

            // Determine category & raw material flag
            $isRaw = true;
            $cat = $catJahit;
            $sellingPrice = 0;
            $costPrice = 0;

            if (str_starts_with(strtoupper($code), 'A') || str_contains(strtolower($name), 'kaos')) {
                $cat = $catKaos;
                $isRaw = false;
                $sellingPrice = str_contains($name, '2XL') ? 52000 : (str_contains($name, 'XL') ? 48000 : 45000);
                $costPrice = str_contains($name, '20s') ? 33000 : (str_contains($name, '24s') ? 30665 : 27500);
            } elseif (str_starts_with(strtoupper($code), 'C') || str_contains(strtolower($name), 'kain') || str_contains(strtolower($name), 'rib')) {
                $cat = $catKain;
                $isRaw = true;
            } elseif (str_starts_with(strtoupper($code), 'B') || str_contains(strtolower($name), 'benang')) {
                $cat = $catJahit;
                $isRaw = true;
                $costPrice = str_contains(strtolower($name), 'obras') ? 10789 : 2167;
            }

            $product = Product::where('nama', $name)->first();
            if (!$product) {
                $product = Product::create([
                    'category_uid' => $cat->uid,
                    'nama' => $name,
                    'barcode' => Product::generateUniqueBarcode(),
                    'harga_beli' => $costPrice,
                    'harga_beli_avg' => $costPrice,
                    'harga_jual' => $sellingPrice,
                    'stok' => 0,
                    'status' => 'active',
                    'is_raw_material' => $isRaw,
                    'created_by_user' => $user->uid,
                    'created_by_toko' => $store->uid,
                ]);
            }

            ProductStore::firstOrCreate(
                ['product_uid' => $product->uid, 'store_uid' => $store->uid],
                [
                    'stok' => 0,
                    'harga_beli' => $costPrice,
                    'harga_beli_avg' => $costPrice,
                    'harga_jual' => $sellingPrice,
                    'status' => 'active',
                ]
            );

            $products[$name] = $product;
            $products[$rawName] = $product;
            $products[$code] = $product;
            $normKey = preg_replace('/[^a-zA-Z0-9]/', '', strtolower($name));
            $products[$normKey] = $product;
        }

        return $products;
    }

    private function parseCashAndAssets(string $filePath, array &$products, Store $store, CashAccount $cashAccount, User $user): void
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheetByName('Mutasi Harian') ?? $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();

        $lastDate = '2026-08-24';
        $catInventaris = AssetCategory::where('kode', 'KAT-AST-03')->first() ?? AssetCategory::first();
        $catExpenseOperasional = ExpenseCategory::firstOrCreate(
            ['nama' => 'Operasional & Perlengkapan Konveksi'],
            ['keterangan' => 'Belanja alat, perlengkapan, dan operasional konveksi', 'is_recurring' => false]
        );
        $catExpenseListrik = ExpenseCategory::firstOrCreate(
            ['nama' => 'Pemeliharaan & Instalasi Listrik'],
            ['keterangan' => 'Instalasi dan pemeliharaan kabel, steker, dan instalasi listrik konveksi', 'is_recurring' => false]
        );
        $catExpenseTenagaKerja = ExpenseCategory::firstOrCreate(
            ['nama' => 'Biaya Tenaga Kerja Konveksi'],
            ['keterangan' => 'Upah jahit dan biaya tenaga kerja operasional konveksi', 'is_recurring' => false]
        );

        $assetSeq = 1;

        for ($r = 6; $r <= $highestRow; $r++) {
            $tglVal = $sheet->getCell('B' . $r)->getValue();
            if (!empty($tglVal)) {
                $lastDate = $this->parseDate($tglVal)->toDateString();
            }

            $uraian = trim((string) $sheet->getCell('D' . $r)->getValue());
            $pemasukan = (int) round((float) $sheet->getCell('E' . $r)->getCalculatedValue());
            $pengeluaran = (int) round((float) $sheet->getCell('F' . $r)->getCalculatedValue());

            if (empty($uraian)) {
                continue;
            }

            // 1. Pemasukan (Modal) -> 3-1100
            if ($pemasukan > 0) {
                CashLedger::create([
                    'store_uid' => $store->uid,
                    'cash_account_uid' => $cashAccount->uid,
                    'amount' => $pemasukan,
                    'tipe' => 'in',
                    'kategori' => 'manual',
                    'chart_of_account_uid' => ChartOfAccount::where('kode', '3-1100')->value('uid'),
                    'user_uid' => $user->uid,
                    'created_at' => Carbon::parse($lastDate)->setTime(9, 0),
                    'updated_at' => Carbon::parse($lastDate)->setTime(9, 0),
                ]);
            }

            // 2. Pengeluaran (Belanja Bahan Baku, Aset, atau Pengeluaran Operasional)
            if ($pengeluaran > 0) {
                $lowerUraian = strtolower($uraian);
                $isAsset = str_contains($lowerUraian, 'obras jack') || 
                           str_contains($lowerUraian, 'meja galant') || 
                           str_contains($lowerUraian, 'kursi saporo') ||
                           str_contains($lowerUraian, 'silverstar') ||
                           str_contains($lowerUraian, 'setrika uap');

                if ($isAsset) {
                    // Asset -> Asset creation posts GL (Debet 1-2300 Inventaris, Kredit 1-1100 Kas)
                    $asset = Asset::where('nama', $uraian)->first();
                    if (!$asset) {
                        $asset = Asset::create([
                            'store_uid' => $store->uid,
                            'nomor_aset' => 'AST-' . Carbon::parse($lastDate)->format('Ymd') . '-' . str_pad($assetSeq++, 4, '0', STR_PAD_LEFT),
                            'asset_category_uid' => $catInventaris->uid,
                            'nama' => $uraian,
                            'kode_aset' => 'AST-KONV-' . $assetSeq,
                            'tanggal_perolehan' => $lastDate,
                            'harga_perolehan' => $pengeluaran,
                            'nilai_residu' => 0,
                            'akumulasi_penyusutan_awal' => 0,
                            'total_penyusutan' => 0,
                            'nilai_buku' => $pengeluaran,
                            'sumber_perolehan' => 'kas',
                            'cash_account_uid' => $cashAccount->uid,
                            'status' => 'aktif',
                            'created_by' => $user->uid,
                        ]);

                        // Record cash ledger outflow for asset purchase
                        $asset->cashLedger()->create([
                            'store_uid' => $store->uid,
                            'cash_account_uid' => $cashAccount->uid,
                            'amount' => -$pengeluaran,
                            'tipe' => 'credit',
                            'kategori' => 'asset_purchase',
                            'chart_of_account_uid' => ChartOfAccount::where('kode', '1-2300')->value('uid'),
                            'user_uid' => $user->uid,
                            'created_at' => Carbon::parse($lastDate)->setTime(10, 0),
                            'updated_at' => Carbon::parse($lastDate)->setTime(10, 0),
                        ]);
                    }
                } else {
                    $isBahanBaku = str_contains($lowerUraian, 'kain') ||
                                   str_contains($lowerUraian, 'rib') ||
                                   str_contains($lowerUraian, 'benang') ||
                                   str_contains($lowerUraian, 'pembulatan kain');

                    // Match specific kain & rib prices from cash sheet to update Product costs
                    foreach ($products as $name => $prod) {
                        if ($prod->is_raw_material && !empty($name) && str_contains(strtolower($uraian), strtolower($name))) {
                            $prod->update(['harga_beli' => $pengeluaran, 'harga_beli_avg' => $pengeluaran]);
                            ProductStore::where('product_uid', $prod->uid)->where('store_uid', $store->uid)
                                ->update(['harga_beli' => $pengeluaran, 'harga_beli_avg' => $pengeluaran]);
                        }
                    }

                    if ($isBahanBaku) {
                        // Belanja bahan baku -> langsung potong kas ke Persediaan (1-1400)
                        CashLedger::create([
                            'store_uid' => $store->uid,
                            'cash_account_uid' => $cashAccount->uid,
                            'amount' => -$pengeluaran,
                            'tipe' => 'out',
                            'kategori' => 'manual',
                            'chart_of_account_uid' => ChartOfAccount::where('kode', '1-1400')->value('uid'),
                            'user_uid' => $user->uid,
                            'created_at' => Carbon::parse($lastDate)->setTime(10, 0),
                            'updated_at' => Carbon::parse($lastDate)->setTime(10, 0),
                        ]);
                    } else {
                        // Expense category routing
                        $expCat = $catExpenseOperasional;
                        if (str_contains($lowerUraian, 'kabel') || str_contains($lowerUraian, 'broco') || str_contains($lowerUraian, 'steker') || str_contains($lowerUraian, 'klemuk') || str_contains($lowerUraian, 'obeng') || str_contains($lowerUraian, 'slc') || str_contains($lowerUraian, 'nym')) {
                            $expCat = $catExpenseListrik;
                        } elseif (str_contains($lowerUraian, 'biaya pegawa') || str_contains($lowerUraian, 'baju bl')) {
                            $expCat = $catExpenseTenagaKerja;
                        }

                        // Belanja alat/operasional -> masuk tabel Expense agar tampil di menu Pengeluaran
                        Expense::create([
                            'store_uid' => $store->uid,
                            'expense_category_uid' => $expCat->uid,
                            'cash_account_uid' => $cashAccount->uid,
                            'amount' => $pengeluaran,
                            'nama' => $uraian,
                            'catatan' => "Belanja perlengkapan/operasional konveksi: {$uraian}",
                            'tanggal' => $lastDate,
                            'user_uid' => $user->uid,
                            'status' => 'completed',
                            'created_at' => Carbon::parse($lastDate)->setTime(10, 0),
                            'updated_at' => Carbon::parse($lastDate)->setTime(10, 0),
                        ]);
                    }
                }
            }
        }
    }

    private function parseStockAndProductions(string $filePath, array $products, Store $store, User $user): void
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheetByName('Laporanstock') ?? $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();

        // 1. Parse Barang Masuk (Col I - L)
        for ($r = 7; $r <= $highestRow; $r++) {
            $tglVal = $sheet->getCell('I' . $r)->getValue();
            $nama = trim((string) $sheet->getCell('J' . $r)->getValue());
            $qty = (float) $sheet->getCell('K' . $r)->getCalculatedValue();
            $catatan = trim((string) $sheet->getCell('L' . $r)->getValue());

            if (empty($nama) || $qty <= 0) {
                continue;
            }

            $date = $this->parseDate($tglVal)->toDateString();
            $product = $this->matchProduct($products, $nama);

            if (!$product) {
                continue;
            }

            if (str_contains(strtolower($catatan), 'beli')) {
                // Stock In (Kulak Bahan)
                $pivot = ProductStore::where('product_uid', $product->uid)->where('store_uid', $store->uid)->first();
                $stokSebelum = (float) $pivot->stok;
                $stokSesudah = $stokSebelum + $qty;
                $pivot->update(['stok' => $stokSesudah]);
                $product->update(['stok' => $stokSesudah]);

                StockMovement::create([
                    'store_uid' => $store->uid,
                    'product_uid' => $product->uid,
                    'tipe' => 'stock_in',
                    'kuantitas' => $qty,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'alasan' => "Penerimaan Kulak {$product->nama} ({$catatan})",
                    'user_uid' => $user->uid,
                    'created_at' => Carbon::parse($date)->setTime(11, 0),
                    'updated_at' => Carbon::parse($date)->setTime(11, 0),
                ]);
            }
        }

        // 2. Transaksi Produksi Terstruktur per Kloter/Batch (Bukan per hari pecahan)
        $batches = [
            // Kloter 1: Kaos Hitam (30s & 24s) - Total 75 Pcs
            [
                'tanggal' => '2026-08-28',
                'catatan' => 'Kloter Kaos Hitam (30s & 24s)',
                'outputs' => [
                    ['code' => 'A001', 'name' => 'Kaos 30s Hitam S', 'qty' => 6],
                    ['code' => 'A002', 'name' => 'Kaos 30s Hitam M', 'qty' => 12],
                    ['code' => 'A003', 'name' => 'Kaos 30s Hitam L', 'qty' => 12],
                    ['code' => 'A004', 'name' => 'Kaos 30s Hitam XL', 'qty' => 12],
                    ['code' => 'A015', 'name' => 'Kaos 24s Hitam M', 'qty' => 3],
                    ['code' => 'A016', 'name' => 'Kaos 24s Hitam L', 'qty' => 20],
                    ['code' => 'A017', 'name' => 'Kaos 24s Hitam XL', 'qty' => 10],
                ],
            ],
            // Kloter 2: Kaos 20s Biru Navy - Total 30 Pcs
            [
                'tanggal' => '2026-08-29',
                'catatan' => 'Kloter Kaos 20s Biru Navy',
                'outputs' => [
                    ['code' => 'A038', 'name' => 'Kaos 20s Biru Navy M', 'qty' => 7],
                    ['code' => 'A039', 'name' => 'Kaos 20s Biru Navy L', 'qty' => 9],
                    ['code' => 'A040', 'name' => 'Kaos 20s Biru Navy XL', 'qty' => 14],
                ],
            ],
            // Kloter 3: Kaos 30s Biru Muda - Total 52 Pcs
            [
                'tanggal' => '2026-09-02',
                'catatan' => 'Kloter Kaos 30s Biru Muda',
                'outputs' => [
                    ['code' => 'A005', 'name' => 'Kaos 30s Biru Muda S', 'qty' => 6],
                    ['code' => 'A006', 'name' => 'Kaos 30s Biru Muda M', 'qty' => 12],
                    ['code' => 'A007', 'name' => 'Kaos 30s Biru Muda L', 'qty' => 12],
                    ['code' => 'A008', 'name' => 'Kaos 30s Biru Muda XL', 'qty' => 12],
                    ['code' => 'A009', 'name' => 'Kaos 30S Biru Muda 2XL', 'qty' => 10],
                ],
            ],
            // Kloter 4: Kaos 24s Donker (105 Pcs Kaos dengan Bahan 1 Roll Kain + 1 Kg Rib)
            [
                'tanggal' => '2026-09-07',
                'catatan' => 'Kloter Kaos 24s Donker (1 Roll Kain 25.7kg + 1kg Rib)',
                'materials' => [
                    ['name' => 'Kain 1 Roll Donker 24s', 'qty' => 1, 'harga' => 2994050],
                    ['name' => 'Rib 1kg 24s Dongker', 'qty' => 1, 'harga' => 124645],
                ],
                'outputs' => [
                    ['code' => 'A018', 'name' => 'Kaos 24s Donker S', 'qty' => 12],
                    ['code' => 'A019', 'name' => 'Kaos 24s Donker M', 'qty' => 30],
                    ['code' => 'A020', 'name' => 'Kaos 24s Donker L', 'qty' => 27],
                    ['code' => 'A021', 'name' => 'Kaos 24s Donker XL', 'qty' => 24],
                    ['code' => 'A022', 'name' => 'Kaos 24s Donker 2XL', 'qty' => 12],
                ],
            ],
            // Kloter 5: Kaos 24s Kopi (95 Pcs Kaos dengan Bahan 1 Roll Kain + 1.22 Kg Rib)
            [
                'tanggal' => '2026-09-10',
                'catatan' => 'Kloter Kaos 24s Kopi (1 Roll Kain 23.6kg + 1.22kg Rib)',
                'materials' => [
                    ['name' => 'Kain 1 Roll Kopi 24s', 'qty' => 1, 'harga' => 2749400],
                    ['name' => 'Rib 1kg 24s Kopi', 'qty' => 1, 'harga' => 156770],
                ],
                'outputs' => [
                    ['code' => 'A023', 'name' => 'Kaos 24s Kopi S', 'qty' => 12],
                    ['code' => 'A024', 'name' => 'Kaos 24s Kopi M', 'qty' => 25],
                    ['code' => 'A025', 'name' => 'Kaos 24s Kopi L', 'qty' => 23],
                    ['code' => 'A026', 'name' => 'Kaos 24s Kopi XL', 'qty' => 23],
                    ['code' => 'A027', 'name' => 'Kaos 24s Kopi 2XL', 'qty' => 12],
                ],
            ],
            // Kloter 6: Kaos 24s Almond (104 Pcs Kaos dengan Bahan 1 Roll Kain + 1 Kg Rib)
            [
                'tanggal' => '2026-09-15',
                'catatan' => 'Kloter Kaos 24s Almond (1 Roll Kain 25.6kg + 1kg Rib)',
                'materials' => [
                    ['name' => 'Kain 1 Roll Almond 24s', 'qty' => 1, 'harga' => 2931200],
                    ['name' => 'Rib 1kg 24s Almond', 'qty' => 1, 'harga' => 128500],
                ],
                'outputs' => [
                    ['code' => 'A028', 'name' => 'Kaos 24s Almond S', 'qty' => 12],
                    ['code' => 'A029', 'name' => 'Kaos 24s Almond M', 'qty' => 29],
                    ['code' => 'A030', 'name' => 'Kaos 24s Almond L', 'qty' => 27],
                    ['code' => 'A031', 'name' => 'Kaos 24s Almond XL', 'qty' => 24],
                    ['code' => 'A032', 'name' => 'Kaos 24s Almond 2XL', 'qty' => 12],
                ],
            ],
        ];

        $prodSeq = 1;
        foreach ($batches as $b) {
            $totalQty = (float) array_sum(array_column($b['outputs'], 'qty'));

            // Prepare outputs
            $outRows = [];
            $totalSubtotalHpp = 0;

            foreach ($b['outputs'] as $out) {
                $outProd = $this->matchProduct($products, $out['name']) ?? $this->matchProduct($products, $out['code']);
                if (!$outProd) {
                    continue;
                }

                $hpp = $outProd->harga_beli;
                $subtotalHpp = (int) round($out['qty'] * $hpp);
                $totalSubtotalHpp += $subtotalHpp;

                $outRows[] = [
                    'uid' => (string) Str::uuid(),
                    'production_uid' => null,
                    'product_uid' => $outProd->uid,
                    'kuantitas' => $out['qty'],
                    'hpp_satuan' => $hpp,
                    'subtotal_hpp' => $subtotalHpp,
                    'update_harga_jual' => false,
                    'harga_jual_lama' => $outProd->harga_jual,
                    'harga_jual_baru' => $outProd->harga_jual,
                    'margin_baru' => 0,
                    'created_at' => Carbon::parse($b['tanggal'])->setTime(15, 0),
                    'updated_at' => Carbon::parse($b['tanggal'])->setTime(15, 0),
                ];
            }

            // Prepare materials
            $matRows = [];
            $totalBiayaBahan = 0;

            if (!empty($b['materials'])) {
                foreach ($b['materials'] as $m) {
                    $matProd = $this->matchProduct($products, $m['name']);
                    if (!$matProd) {
                        continue;
                    }
                    $subtotal = (int) round($m['qty'] * $m['harga']);
                    $totalBiayaBahan += $subtotal;

                    $matRows[] = [
                        'uid' => (string) Str::uuid(),
                        'production_uid' => null,
                        'product_uid' => $matProd->uid,
                        'kuantitas' => $m['qty'],
                        'harga_satuan' => $m['harga'],
                        'subtotal' => $subtotal,
                        'created_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
                        'updated_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
                    ];

                    // Kurangi stok bahan
                    $pivot = ProductStore::where('product_uid', $matProd->uid)->where('store_uid', $store->uid)->first();
                    $stokSebelum = (float) $pivot->stok;
                    $stokSesudah = $stokSebelum - $m['qty'];
                    $pivot->update(['stok' => $stokSesudah]);
                    $matProd->update(['stok' => $stokSesudah]);

                    StockMovement::create([
                        'store_uid' => $store->uid,
                        'product_uid' => $matProd->uid,
                        'tipe' => 'production_out',
                        'kuantitas' => -$m['qty'],
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'alasan' => 'Pemakaian bahan baku ' . $b['catatan'],
                        'user_uid' => $user->uid,
                        'created_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
                        'updated_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
                    ]);
                }
            } else {
                $totalBiayaBahan = $totalSubtotalHpp;
            }

            // Create Production Header
            $production = Production::create([
                'store_uid' => $store->uid,
                'nomor_produksi' => 'PRD-' . Carbon::parse($b['tanggal'])->format('Ymd') . '-' . str_pad($prodSeq++, 4, '0', STR_PAD_LEFT),
                'tanggal' => $b['tanggal'],
                'total_biaya_bahan' => $totalBiayaBahan,
                'total_qty_output' => $totalQty,
                'catatan' => $b['catatan'],
                'status' => 'completed',
                'created_by_user' => $user->uid,
                'created_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
                'updated_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
            ]);

            if (!empty($matRows)) {
                foreach ($matRows as &$mr) {
                    $mr['production_uid'] = $production->uid;
                }
                unset($mr);
                $production->materials()->createMany($matRows);
            }

            foreach ($outRows as &$or) {
                $or['production_uid'] = $production->uid;
            }
            unset($or);
            $production->outputs()->createMany($outRows);

            // Tambah stok output Kaos
            foreach ($b['outputs'] as $out) {
                $outProd = $this->matchProduct($products, $out['name']) ?? $this->matchProduct($products, $out['code']);
                if (!$outProd) {
                    continue;
                }
                $hpp = $outProd->harga_beli;

                $pivot = ProductStore::where('product_uid', $outProd->uid)->where('store_uid', $store->uid)->first();
                $stokSebelum = (float) $pivot->stok;
                $stokSesudah = $stokSebelum + $out['qty'];
                $pivot->update(['stok' => $stokSesudah, 'harga_beli' => $hpp, 'harga_beli_avg' => $hpp]);
                $outProd->update(['stok' => $stokSesudah, 'harga_beli' => $hpp, 'harga_beli_avg' => $hpp]);

                StockMovement::create([
                    'store_uid' => $store->uid,
                    'product_uid' => $outProd->uid,
                    'tipe' => 'production_in',
                    'kuantitas' => $out['qty'],
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'referensi_uid' => $production->uid,
                    'referensi_tipe' => 'production',
                    'alasan' => 'Hasil produksi ' . $production->nomor_produksi,
                    'user_uid' => $user->uid,
                    'created_at' => Carbon::parse($b['tanggal'])->setTime(15, 0),
                    'updated_at' => Carbon::parse($b['tanggal'])->setTime(15, 0),
                ]);
            }
        }

        // 3. Parse Barang Keluar (Col N - Q)
        for ($r = 7; $r <= $highestRow; $r++) {
            $tglVal = $sheet->getCell('N' . $r)->getValue();
            $nama = trim((string) $sheet->getCell('O' . $r)->getValue());
            $qty = (float) $sheet->getCell('P' . $r)->getCalculatedValue();
            $catatan = trim((string) $sheet->getCell('Q' . $r)->getValue());

            if (empty($nama) || $qty <= 0) {
                continue;
            }

            $date = $this->parseDate($tglVal)->toDateString();
            $product = $this->matchProduct($products, $nama);

            if (!$product) {
                continue;
            }

            $pivot = ProductStore::where('product_uid', $product->uid)->where('store_uid', $store->uid)->first();
            $stokSebelum = (float) $pivot->stok;
            $stokSesudah = $stokSebelum - $qty;
            $pivot->update(['stok' => $stokSesudah]);
            $product->update(['stok' => $stokSesudah]);

            StockMovement::create([
                'store_uid' => $store->uid,
                'product_uid' => $product->uid,
                'tipe' => 'stock_out',
                'kuantitas' => -$qty,
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'alasan' => "Pemakaian habis {$product->nama} ({$catatan})",
                'user_uid' => $user->uid,
                'created_at' => Carbon::parse($date)->setTime(17, 0),
                'updated_at' => Carbon::parse($date)->setTime(17, 0),
            ]);
        }
    }

    private function matchProduct(array $products, ?string $identifier): ?Product
    {
        if (empty($identifier)) {
            return null;
        }

        if (isset($products[$identifier])) {
            return $products[$identifier];
        }

        $clean = preg_replace('/\s+/', ' ', trim($identifier));
        if (isset($products[$clean])) {
            return $products[$clean];
        }

        $norm = preg_replace('/[^a-zA-Z0-9]/', '', strtolower($identifier));
        if (isset($products[$norm])) {
            return $products[$norm];
        }

        foreach ($products as $key => $p) {
            if ($p instanceof Product && (strcasecmp($p->nama, $identifier) === 0 || strcasecmp($key, $identifier) === 0)) {
                return $p;
            }
        }

        return null;
    }
}
