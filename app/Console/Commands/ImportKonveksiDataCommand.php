<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CashAccount;
use App\Models\CashLedger;
use App\Models\Category;
use App\Models\ChartOfAccount;
use App\Models\Product;
use App\Models\ProductStore;
use App\Models\Production;
use App\Models\ProductionMaterial;
use App\Models\ProductionOutput;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Services\LedgerPostingService;
use App\Support\StoreContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportKonveksiDataCommand extends Command
{
    protected $signature = 'konveksi:import {--dry-run : Jalankan simulasi tanpa commit ke database}';
    protected $description = 'Import data master produk, bahan baku, modal awal, aset, dan riwayat produksi konveksi ke POS';

    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        if ($isDryRun) {
            $this->warn('=== MODE SIMULASI (DRY-RUN) - TIDAK ADA DATA YANG DIUBAH ===');
        }

        // 1. Resolve Target Store & User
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

        $this->info("Target Store: {$store->nama} ({$store->uid})");
        $this->info("Operator User: {$user->name} ({$user->uid})");

        DB::beginTransaction();

        try {
            // 2. Kategori Produk
            $this->info('1. Membuat Kategori Produk Konveksi...');
            $catKaos = Category::firstOrCreate(['nama' => 'Kaos']);
            $catKain = Category::firstOrCreate(['nama' => 'Kain']);
            $catJahit = Category::firstOrCreate(['nama' => 'Perlengkapan Jahit']);

            // 3. Cash Account Kas Utama
            $this->info('2. Menyiapkan Akun Kas...');
            $cashAccount = CashAccount::firstOrCreate(
                ['store_uid' => $store->uid, 'nama' => 'Kas Konveksi'],
                ['tipe' => 'cash', 'deskripsi' => 'Kas Operasional Unit Konveksi', 'saldo' => 0, 'is_active' => true]
            );

            // 4. Master Produk (44 SKU)
            $this->info('3. Membuat Master Data 44 SKU Produk & Bahan Baku...');
            $products = $this->createMasterProducts($catKaos, $catKain, $catJahit, $store, $user);

            // 5. Modal & Arus Kas Awal
            $this->info('4. Mencatat Modal Awal & Arus Kas...');
            $this->recordCashFlowAndCapital($store, $cashAccount, $user);

            // 6. Master Aset Tetap
            $this->info('5. Mencatat Aset Mesin & Peralatan...');
            $this->recordAssets($store, $cashAccount, $user);

            // 7. Pembelian Bahan Baku (Kain, Rib, Benang)
            $this->info('6. Mencatat Stok Awal & Pembelian Bahan Baku...');
            $this->recordRawMaterialPurchases($products, $store, $user);

            // 8. Transaksi Produksi Kaos Jadi
            $this->info('7. Mencatat Transaksi Produksi Kaos Jadi...');
            $this->recordProductions($products, $store, $user);

            // 9. Pemakaian Benang Habis
            $this->info('8. Mencatat Pemakaian Benang Habis...');
            $this->recordConsumedThreads($products, $store, $user);

            if ($isDryRun) {
                DB::rollBack();
                $this->warn('Simulasi selesai. Semua perubahan di-rollback.');
            } else {
                DB::commit();
                $this->info('=== MIGRASI DATA KONVEKSI BERHASIL 100% ===');
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Terjadi kesalahan: ' . $e->getMessage());
            $this->error($e->getTraceAsString());
            return self::FAILURE;
        }
    }

    private function createMasterProducts($catKaos, $catKain, $catJahit, Store $store, User $user): array
    {
        $items = [
            // Kaos Jadi (Finished Goods)
            'A001' => ['nama' => 'Kaos 30s Hitam S', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.90, 'harga_beli' => 25500, 'harga_jual' => 45000],
            'A002' => ['nama' => 'Kaos 30s Hitam M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 26800, 'harga_jual' => 45000],
            'A003' => ['nama' => 'Kaos 30s Hitam L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 27500, 'harga_jual' => 45000],
            'A004' => ['nama' => 'Kaos 30s Hitam XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 28900, 'harga_jual' => 48000],
            'A005' => ['nama' => 'Kaos 30s Donker M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 26800, 'harga_jual' => 45000],
            'A006' => ['nama' => 'Kaos 30s Donker L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 27500, 'harga_jual' => 45000],
            'A007' => ['nama' => 'Kaos 30s Donker XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 28900, 'harga_jual' => 48000],
            'A008' => ['nama' => 'Kaos 30s Biru Muda S', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.90, 'harga_beli' => 25500, 'harga_jual' => 45000],
            'A009' => ['nama' => 'Kaos 30s Biru Muda M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 26800, 'harga_jual' => 45000],
            'A010' => ['nama' => 'Kaos 30s Biru Muda L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 27500, 'harga_jual' => 45000],
            'A011' => ['nama' => 'Kaos 30s Biru Muda XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 28900, 'harga_jual' => 48000],
            'A012' => ['nama' => 'Kaos 30S Biru Muda 2XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.15, 'harga_beli' => 31500, 'harga_jual' => 52000],
            'A013' => ['nama' => 'Kaos 24s Hitam M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 29300, 'harga_jual' => 45000],
            'A014' => ['nama' => 'Kaos 24s Hitam L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 30800, 'harga_jual' => 45000],
            'A015' => ['nama' => 'Kaos 24s Hitam XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 32400, 'harga_jual' => 48000],
            'A016' => ['nama' => 'Kaos 24s Donker S', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.90, 'harga_beli' => 27800, 'harga_jual' => 45000],
            'A017' => ['nama' => 'Kaos 24s Donker M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 29300, 'harga_jual' => 45000],
            'A018' => ['nama' => 'Kaos 24s Donker L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 30800, 'harga_jual' => 45000],
            'A019' => ['nama' => 'Kaos 24s Donker XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 32400, 'harga_jual' => 48000],
            'A020' => ['nama' => 'Kaos 24s Donker 2XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.15, 'harga_beli' => 35500, 'harga_jual' => 52000],
            'A021' => ['nama' => 'Kaos 24s Kopi S', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.90, 'harga_beli' => 27800, 'harga_jual' => 45000],
            'A022' => ['nama' => 'Kaos 24s Kopi M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 29300, 'harga_jual' => 45000],
            'A023' => ['nama' => 'Kaos 24s Kopi L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 30800, 'harga_jual' => 45000],
            'A024' => ['nama' => 'Kaos 24s Kopi XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 32400, 'harga_jual' => 48000],
            'A025' => ['nama' => 'Kaos 24s Kopi 2XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.15, 'harga_beli' => 35500, 'harga_jual' => 52000],
            'A026' => ['nama' => 'Kaos 24s Almond S', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.90, 'harga_beli' => 27800, 'harga_jual' => 45000],
            'A027' => ['nama' => 'Kaos 24s Almond M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 29300, 'harga_jual' => 45000],
            'A028' => ['nama' => 'Kaos 24s Almond L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 30800, 'harga_jual' => 45000],
            'A029' => ['nama' => 'Kaos 24s Almond XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 32400, 'harga_jual' => 48000],
            'A030' => ['nama' => 'Kaos 24s Almond 2XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.15, 'harga_beli' => 35500, 'harga_jual' => 52000],
            'A031' => ['nama' => 'Kaos 24s Marun Tua S', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.90, 'harga_beli' => 27800, 'harga_jual' => 45000],
            'A032' => ['nama' => 'Kaos 24s Marun Tua M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 29300, 'harga_jual' => 45000],
            'A033' => ['nama' => 'Kaos 24s Marun Tua L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 30800, 'harga_jual' => 45000],
            'A034' => ['nama' => 'Kaos 24s Marun Tua XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 32400, 'harga_jual' => 48000],
            'A035' => ['nama' => 'Kaos 24s Marun Tua 2XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.15, 'harga_beli' => 35500, 'harga_jual' => 52000],
            'A036' => ['nama' => 'Kaos 20s Biru Navy M', 'cat' => $catKaos, 'raw' => false, 'ratio' => 0.95, 'harga_beli' => 31500, 'harga_jual' => 48000],
            'A037' => ['nama' => 'Kaos 20s Biru Navy L', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.00, 'harga_beli' => 33000, 'harga_jual' => 48000],
            'A038' => ['nama' => 'Kaos 20s Biru Navy XL', 'cat' => $catKaos, 'raw' => false, 'ratio' => 1.05, 'harga_beli' => 34800, 'harga_jual' => 50000],

            // Benang Obras (Raw Material)
            'B001' => ['nama' => 'Benang obras Hitam', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 10789, 'harga_jual' => 0],
            'B002' => ['nama' => 'Benang obras Donker 398', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 10789, 'harga_jual' => 0],
            'B003' => ['nama' => 'Benang obras Biru Muda 542', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 10789, 'harga_jual' => 0],
            'B004' => ['nama' => 'Benang obras Marun Tua 111B', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 10789, 'harga_jual' => 0],
            'B005' => ['nama' => 'Benang obras Kopi 778 292', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 10789, 'harga_jual' => 0],
            'B006' => ['nama' => 'Benang obras Almond 263', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 10789, 'harga_jual' => 0],

            // Benang Kecil (Raw Material)
            'B007' => ['nama' => 'Benang kecil Hitam', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 2167, 'harga_jual' => 0],
            'B008' => ['nama' => 'Benang kecil Donker 187', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 2167, 'harga_jual' => 0],
            'B009' => ['nama' => 'Benang Kecil Biru Muda 190', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 2167, 'harga_jual' => 0],
            'B010' => ['nama' => 'Benang Kecil Marun Tua 141', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 2167, 'harga_jual' => 0],
            'B011' => ['nama' => 'Benang Kecil Kopi 292', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 2167, 'harga_jual' => 0],
            'B012' => ['nama' => 'Benang Kecil Almond 263', 'cat' => $catJahit, 'raw' => true, 'harga_beli' => 2167, 'harga_jual' => 0],

            // Kain Roll 24s (Raw Material)
            'C001' => ['nama' => 'Kain 1 Roll Kopi 24s', 'cat' => $catKain, 'raw' => true, 'harga_beli' => 2749400, 'harga_jual' => 0],
            'C002' => ['nama' => 'Kain 1 Roll Almond 24s', 'cat' => $catKain, 'raw' => true, 'harga_beli' => 2931200, 'harga_jual' => 0],
            'C003' => ['nama' => 'Kain 1 Roll Marun Tua 24s', 'cat' => $catKain, 'raw' => true, 'harga_beli' => 2959100, 'harga_jual' => 0],
            'C004' => ['nama' => 'Kain 1 Roll Donker 24s', 'cat' => $catKain, 'raw' => true, 'harga_beli' => 2994050, 'harga_jual' => 0],

            // Rib 24s (Raw Material)
            'C005' => ['nama' => 'Rib 1kg 24s Kopi', 'cat' => $catKain, 'raw' => true, 'harga_beli' => 156770, 'harga_jual' => 0],
            'C006' => ['nama' => 'Rib 1kg 24s Almond', 'cat' => $catKain, 'raw' => true, 'harga_beli' => 128500, 'harga_jual' => 0],
            'C007' => ['nama' => 'Rib 1kg 24s Marun tua', 'cat' => $catKain, 'raw' => true, 'harga_beli' => 143920, 'harga_jual' => 0],
            'C008' => ['nama' => 'Rib 1kg 24s Dongker', 'cat' => $catKain, 'raw' => true, 'harga_beli' => 124645, 'harga_jual' => 0],
        ];

        $productMap = [];

        foreach ($items as $code => $data) {
            $product = Product::where('nama', $data['nama'])->first();

            if (!$product) {
                $barcode = Product::generateUniqueBarcode();
                $product = Product::create([
                    'category_uid' => $data['cat']->uid,
                    'nama' => $data['nama'],
                    'barcode' => $barcode,
                    'harga_beli' => $data['harga_beli'],
                    'harga_beli_avg' => $data['harga_beli'],
                    'harga_jual' => $data['harga_jual'],
                    'stok' => 0,
                    'status' => 'active',
                    'is_raw_material' => $data['raw'],
                    'created_by_user' => $user->uid,
                    'created_by_toko' => $store->uid,
                ]);
            }

            // Hubungkan ke Store
            ProductStore::firstOrCreate(
                ['product_uid' => $product->uid, 'store_uid' => $store->uid],
                [
                    'stok' => 0,
                    'harga_beli' => $data['harga_beli'],
                    'harga_beli_avg' => $data['harga_beli'],
                    'harga_jual' => $data['harga_jual'],
                    'status' => 'active',
                ]
            );

            $productMap[$code] = $product;
        }

        return $productMap;
    }

    private function recordCashFlowAndCapital(Store $store, CashAccount $cashAccount, User $user): void
    {
        // 1. Modal Awal 24 Agt: Rp 5.000.000
        $this->addCashMovement($store, $cashAccount, $user, 5000000, 'in', 'Setoran Modal Awal Pak Budi', '2026-08-24');

        // 2. Belanja Awal Meja & Kursi (Rp 1.268.500) + Benang (Rp 269.500) + Alat (Rp 100.488) = Rp 1.638.488
        $this->addCashMovement($store, $cashAccount, $user, -1638488, 'out', 'Belanja Meja, Kursi, Benang Awal, LED Magnet & Alat', '2026-08-24');

        // 3. Tambahan Modal 28 Agt: Rp 12.188.000
        $this->addCashMovement($store, $cashAccount, $user, 12188000, 'in', 'Tambahan Modal Pembelian Kain & Rib (P. Budi)', '2026-08-28');

        // 4. Pembayaran Kain & Rib 28 Agt: Rp 12.188.000
        $this->addCashMovement($store, $cashAccount, $user, -12188000, 'out', 'Pembayaran 4 Roll Kain 24s + 4 Rib (P. Budi)', '2026-08-28');

        // 5. Tambahan Modal 29 Agt: Rp 6.100.000
        $this->addCashMovement($store, $cashAccount, $user, 6100000, 'in', 'Tambahan Modal Mesin Obras Jack F4s-4', '2026-08-29');

        // 6. Pembayaran Mesin Obras + Perlengkapan 29 Agt: Rp 6.282.892
        $this->addCashMovement($store, $cashAccount, $user, -6282892, 'out', 'Pembelian Mesin Obras Jack F4s-4, LED Magnet, Silica, Sikat', '2026-08-29');

        // 7. Belanja 31 Agt: Rp 554.715
        $this->addCashMovement($store, $cashAccount, $user, -554715, 'out', 'Belanja Benang Jahit/Obras, Plastik Packing 200pcs, Jarum, Corong MH', '2026-08-31');

        // 8. Belanja 5 Sep: Rp 119.000
        $this->addCashMovement($store, $cashAccount, $user, -119000, 'out', 'Belanja Benang Galaxy Poly, Benang SE, Meteran, Cekris', '2026-09-05');

        // 9. Belanja 8 Sep: Rp 36.000
        $this->addCashMovement($store, $cashAccount, $user, -36000, 'out', 'Belanja Operasional Olor 3M L5', '2026-09-08');
    }

    private function addCashMovement(Store $store, CashAccount $cashAccount, User $user, int $amount, string $tipe, string $keterangan, string $tanggal): void
    {
        CashLedger::withoutEvents(function () use ($store, $cashAccount, $user, $amount, $tipe, $tanggal) {
            CashLedger::create([
                'store_uid' => $store->uid,
                'cash_account_uid' => $cashAccount->uid,
                'amount' => $amount,
                'tipe' => $tipe,
                'kategori' => $tipe === 'in' ? 'modal' : 'operasional',
                'chart_of_account_uid' => $tipe === 'in'
                    ? ChartOfAccount::where('kode', '3-1100')->value('uid')
                    : ChartOfAccount::where('kode', '5-6300')->value('uid'),
                'user_uid' => $user->uid,
                'created_at' => Carbon::parse($tanggal)->setTime(10, 0),
                'updated_at' => Carbon::parse($tanggal)->setTime(10, 0),
            ]);
        });
        $cashAccount->increment('saldo', $amount);
    }

    private function recordAssets(Store $store, CashAccount $cashAccount, User $user): void
    {
        $catInventaris = AssetCategory::where('kode', 'KAT-AST-03')->first()
            ?? AssetCategory::first();

        // 1. Mesin Obras Jack F4s-4
        if (!Asset::where('nama', 'Mesin Obras Jack F4s-4')->exists()) {
            Asset::create([
                'store_uid' => $store->uid,
                'nomor_aset' => 'AST-' . date('Ymd') . '-0001',
                'asset_category_uid' => $catInventaris->uid,
                'nama' => 'Mesin Obras Jack F4s-4',
                'kode_aset' => 'AST-OBRAS-01',
                'tanggal_perolehan' => '2026-08-29',
                'harga_perolehan' => 6100000,
                'nilai_residu' => 0,
                'akumulasi_penyusutan_awal' => 0,
                'total_penyusutan' => 0,
                'nilai_buku' => 6100000,
                'sumber_perolehan' => 'kas',
                'cash_account_uid' => $cashAccount->uid,
                'status' => 'aktif',
                'created_by' => $user->uid,
            ]);
        }

        // 2. Meja Galant MTO 120 + Kursi Saporo
        if (!Asset::where('nama', 'Meja Galant MTO 120 Rakit')->exists()) {
            Asset::create([
                'store_uid' => $store->uid,
                'nomor_aset' => 'AST-' . date('Ymd') . '-0002',
                'asset_category_uid' => $catInventaris->uid,
                'nama' => 'Meja Galant MTO 120 Rakit',
                'kode_aset' => 'AST-MEJA-01',
                'tanggal_perolehan' => '2026-08-24',
                'harga_perolehan' => 968500,
                'nilai_residu' => 0,
                'nilai_buku' => 968500,
                'sumber_perolehan' => 'kas',
                'cash_account_uid' => $cashAccount->uid,
                'status' => 'aktif',
                'created_by' => $user->uid,
            ]);
        }

        if (!Asset::where('nama', 'Kursi Saporo')->exists()) {
            Asset::create([
                'store_uid' => $store->uid,
                'nomor_aset' => 'AST-' . date('Ymd') . '-0003',
                'asset_category_uid' => $catInventaris->uid,
                'nama' => 'Kursi Saporo',
                'kode_aset' => 'AST-KURSI-01',
                'tanggal_perolehan' => '2026-08-24',
                'harga_perolehan' => 300000,
                'nilai_residu' => 0,
                'nilai_buku' => 300000,
                'sumber_perolehan' => 'kas',
                'cash_account_uid' => $cashAccount->uid,
                'status' => 'aktif',
                'created_by' => $user->uid,
            ]);
        }
    }

    private function recordRawMaterialPurchases(array $products, Store $store, User $user): void
    {
        $purchases = [
            // 24 Agt
            ['code' => 'B001', 'qty' => 3, 'date' => '2026-08-24', 'alasan' => 'Kulak Benang obras Hitam'],
            ['code' => 'B002', 'qty' => 5, 'date' => '2026-08-24', 'alasan' => 'Kulak Benang obras Donker 398'],
            ['code' => 'B003', 'qty' => 5, 'date' => '2026-08-24', 'alasan' => 'Kulak Benang obras Biru Muda 542'],
            ['code' => 'B007', 'qty' => 24, 'date' => '2026-08-24', 'alasan' => 'Kulak Benang kecil Hitam'],
            ['code' => 'B008', 'qty' => 24, 'date' => '2026-08-24', 'alasan' => 'Kulak Benang kecil Donker 187'],
            ['code' => 'B009', 'qty' => 12, 'date' => '2026-08-24', 'alasan' => 'Kulak Benang Kecil Biru Muda 190'],

            // 28 Agt (Kain 4 Roll & Rib 4 Kg dari P. Budi)
            ['code' => 'C001', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Beli Kain 1 Roll Kopi 24s (23.6kg) P. Budi'],
            ['code' => 'C002', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Beli Kain 1 Roll Almond 24s (25.6kg) P. Budi'],
            ['code' => 'C003', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Beli Kain 1 Roll Marun Tua 24s (25.4kg) P. Budi'],
            ['code' => 'C004', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Beli Kain 1 Roll Donker 24s (25.7kg) P. Budi'],
            ['code' => 'C005', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Beli Rib 24s Kopi (1.22kg) P. Budi'],
            ['code' => 'C006', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Beli Rib 24s Almond (1.0kg) P. Budi'],
            ['code' => 'C007', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Beli Rib 24s Marun Tua (1.12kg) P. Budi'],
            ['code' => 'C008', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Beli Rib 24s Dongker (0.97kg) P. Budi'],

            // 31 Agt
            ['code' => 'B008', 'qty' => 12, 'date' => '2026-08-31', 'alasan' => 'Kulak Benang kecil Donker 187'],
            ['code' => 'B010', 'qty' => 24, 'date' => '2026-08-31', 'alasan' => 'Kulak Benang Kecil Marun Tua 141'],
            ['code' => 'B011', 'qty' => 12, 'date' => '2026-08-31', 'alasan' => 'Kulak Benang Kecil Kopi'],
            ['code' => 'B002', 'qty' => 6, 'date' => '2026-08-31', 'alasan' => 'Kulak Benang obras Donker 398'],
            ['code' => 'B004', 'qty' => 7, 'date' => '2026-08-31', 'alasan' => 'Kulak Benang obras Marun Tua 111B'],
            ['code' => 'B005', 'qty' => 6, 'date' => '2026-08-31', 'alasan' => 'Kulak Benang obras Kopi 778'],

            // 5 Sep
            ['code' => 'B011', 'qty' => 12, 'date' => '2026-09-05', 'alasan' => 'Kulak Benang Kecil Kopi 292'],
            ['code' => 'B012', 'qty' => 12, 'date' => '2026-09-05', 'alasan' => 'Kulak Benang Kecil Almond 263'],
            ['code' => 'B005', 'qty' => 6, 'date' => '2026-09-05', 'alasan' => 'Kulak Benang obras Kopi 778 292'],
            ['code' => 'B006', 'qty' => 6, 'date' => '2026-09-05', 'alasan' => 'Kulak Benang obras Almond 263'],
        ];

        foreach ($purchases as $p) {
            $prod = $products[$p['code']];
            $pivot = ProductStore::where('product_uid', $prod->uid)->where('store_uid', $store->uid)->first();

            $stokSebelum = (float) $pivot->stok;
            $stokSesudah = $stokSebelum + $p['qty'];
            $pivot->update(['stok' => $stokSesudah]);
            $prod->update(['stok' => $stokSesudah]);

            StockMovement::create([
                'store_uid' => $store->uid,
                'product_uid' => $prod->uid,
                'tipe' => 'stock_in',
                'kuantitas' => $p['qty'],
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'alasan' => $p['alasan'],
                'user_uid' => $user->uid,
                'created_at' => Carbon::parse($p['date'])->setTime(11, 0),
                'updated_at' => Carbon::parse($p['date'])->setTime(11, 0),
            ]);
        }
    }

    private function recordProductions(array $products, Store $store, User $user): void
    {
        // Kloter Produksi Kaos Sesuai Log Excel
        $batches = [
            // Batch 1: Kaos 24s Hitam M (3 pcs), L (20 pcs), XL (10 pcs) & 30s Hitam (S:36, M:12, L:12, XL:12)
            [
                'tanggal' => '2026-08-28',
                'catatan' => 'Kloter Kaos Hitam (30s & 24s)',
                'materials' => [],
                'outputs' => [
                    ['code' => 'A001', 'qty' => 36, 'hpp' => 25500],
                    ['code' => 'A002', 'qty' => 12, 'hpp' => 26800],
                    ['code' => 'A003', 'qty' => 12, 'hpp' => 27500],
                    ['code' => 'A004', 'qty' => 12, 'hpp' => 28900],
                    ['code' => 'A013', 'qty' => 3, 'hpp' => 29300],
                    ['code' => 'A014', 'qty' => 20, 'hpp' => 30800],
                    ['code' => 'A015', 'qty' => 10, 'hpp' => 32400],
                ],
            ],
            // Batch 2: Kaos 20s Biru Navy (M: 7, L: 9, XL: 14)
            [
                'tanggal' => '2026-08-29',
                'catatan' => 'Kloter Kaos 20s Biru Navy',
                'materials' => [],
                'outputs' => [
                    ['code' => 'A036', 'qty' => 7, 'hpp' => 31500],
                    ['code' => 'A037', 'qty' => 9, 'hpp' => 33000],
                    ['code' => 'A038', 'qty' => 14, 'hpp' => 34800],
                ],
            ],
            // Batch 3: Kaos 30s Biru Muda (S:6, M:12, L:12, XL:12, 2XL:10)
            [
                'tanggal' => '2026-09-02',
                'catatan' => 'Kloter Kaos 30s Biru Muda',
                'materials' => [],
                'outputs' => [
                    ['code' => 'A008', 'qty' => 6, 'hpp' => 25500],
                    ['code' => 'A009', 'qty' => 12, 'hpp' => 26800],
                    ['code' => 'A010', 'qty' => 12, 'hpp' => 27500],
                    ['code' => 'A011', 'qty' => 12, 'hpp' => 28900],
                    ['code' => 'A012', 'qty' => 10, 'hpp' => 31500],
                ],
            ],
            // Batch 4: Kaos 24s Donker (S:12, M:30, L:27, XL:24, 2XL:12) - 105 Pcs
            [
                'tanggal' => '2026-09-07',
                'catatan' => 'Kloter Kaos 24s Donker (1 Roll Kain 25.7kg + 1kg Rib)',
                'materials' => [
                    ['code' => 'C004', 'qty' => 1, 'harga' => 2994050],
                    ['code' => 'C008', 'qty' => 1, 'harga' => 124645],
                ],
                'outputs' => [
                    ['code' => 'A016', 'qty' => 12, 'hpp' => 27800],
                    ['code' => 'A017', 'qty' => 30, 'hpp' => 29300],
                    ['code' => 'A018', 'qty' => 27, 'hpp' => 30800],
                    ['code' => 'A019', 'qty' => 24, 'hpp' => 32400],
                    ['code' => 'A020', 'qty' => 12, 'hpp' => 35500],
                ],
            ],
            // Batch 5: Kaos 24s Kopi 2XL (12 pcs)
            [
                'tanggal' => '2026-09-07',
                'catatan' => 'Kloter Kaos 24s Kopi 2XL',
                'materials' => [],
                'outputs' => [
                    ['code' => 'A025', 'qty' => 12, 'hpp' => 35500],
                ],
            ],
        ];

        $batchNum = 1;
        foreach ($batches as $b) {
            $totalBiaya = 0;
            $matRows = [];
            foreach ($b['materials'] as $m) {
                $p = $products[$m['code']];
                $subtotal = $m['qty'] * $m['harga'];
                $totalBiaya += $subtotal;
                $matRows[] = [
                    'uid' => (string) Str::uuid(),
                    'product_uid' => $p->uid,
                    'kuantitas' => $m['qty'],
                    'harga_satuan' => $m['harga'],
                    'subtotal' => $subtotal,
                ];

                // Kurangi stok bahan
                $pivot = ProductStore::where('product_uid', $p->uid)->where('store_uid', $store->uid)->first();
                $stokSebelum = (float) $pivot->stok;
                $stokSesudah = $stokSebelum - $m['qty'];
                $pivot->update(['stok' => $stokSesudah]);
                $p->update(['stok' => $stokSesudah]);

                StockMovement::create([
                    'store_uid' => $store->uid,
                    'product_uid' => $p->uid,
                    'tipe' => 'production_out',
                    'kuantitas' => -$m['qty'],
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'alasan' => 'Pemakaian bahan baku produksi ' . $b['catatan'],
                    'user_uid' => $user->uid,
                    'created_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
                    'updated_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
                ]);
            }

            $totalQty = array_sum(array_column($b['outputs'], 'qty'));

            $production = Production::create([
                'store_uid' => $store->uid,
                'nomor_produksi' => 'PRD-' . Carbon::parse($b['tanggal'])->format('Ymd') . '-' . str_pad($batchNum++, 4, '0', STR_PAD_LEFT),
                'tanggal' => $b['tanggal'],
                'total_biaya_bahan' => $totalBiaya,
                'total_qty_output' => $totalQty,
                'catatan' => $b['catatan'],
                'status' => 'completed',
                'created_by_user' => $user->uid,
                'created_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
                'updated_at' => Carbon::parse($b['tanggal'])->setTime(14, 0),
            ]);

            foreach ($matRows as &$mr) {
                $mr['production_uid'] = $production->uid;
            }
            unset($mr);
            $production->materials()->createMany($matRows);

            $outRows = [];
            foreach ($b['outputs'] as $o) {
                $p = $products[$o['code']];
                $subtotalHpp = $o['qty'] * $o['hpp'];
                $outRows[] = [
                    'uid' => (string) Str::uuid(),
                    'production_uid' => $production->uid,
                    'product_uid' => $p->uid,
                    'kuantitas' => $o['qty'],
                    'hpp_satuan' => $o['hpp'],
                    'subtotal_hpp' => $subtotalHpp,
                    'update_harga_jual' => false,
                    'harga_jual_lama' => $p->harga_jual,
                    'harga_jual_baru' => $p->harga_jual,
                    'margin_baru' => 0,
                ];

                // Tambah stok kaos
                $pivot = ProductStore::where('product_uid', $p->uid)->where('store_uid', $store->uid)->first();
                $stokSebelum = (float) $pivot->stok;
                $stokSesudah = $stokSebelum + $o['qty'];
                $pivot->update(['stok' => $stokSesudah, 'harga_beli' => $o['hpp'], 'harga_beli_avg' => $o['hpp']]);
                $p->update(['stok' => $stokSesudah, 'harga_beli' => $o['hpp'], 'harga_beli_avg' => $o['hpp']]);

                StockMovement::create([
                    'store_uid' => $store->uid,
                    'product_uid' => $p->uid,
                    'tipe' => 'production_in',
                    'kuantitas' => $o['qty'],
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'referensi_uid' => $production->uid,
                    'referensi_tipe' => 'production',
                    'alasan' => 'Hasil produksi ' . $b['catatan'],
                    'user_uid' => $user->uid,
                    'created_at' => Carbon::parse($b['tanggal'])->setTime(15, 0),
                    'updated_at' => Carbon::parse($b['tanggal'])->setTime(15, 0),
                ]);
            }

            $production->outputs()->createMany($outRows);
        }
    }

    private function recordConsumedThreads(array $products, Store $store, User $user): void
    {
        $consumptions = [
            ['code' => 'B008', 'qty' => 1, 'date' => '2026-08-28', 'alasan' => 'Benang kecil Donker 187 habis kloter 1'],
            ['code' => 'B002', 'qty' => 1, 'date' => '2026-08-29', 'alasan' => 'Benang obras Donker 398 habis kloter 1'],
            ['code' => 'B008', 'qty' => 5, 'date' => '2026-09-07', 'alasan' => 'Benang kecil Donker 187 habis kloter 2'],
        ];

        foreach ($consumptions as $c) {
            $p = $products[$c['code']];
            $pivot = ProductStore::where('product_uid', $p->uid)->where('store_uid', $store->uid)->first();

            $stokSebelum = (float) $pivot->stok;
            $stokSesudah = $stokSebelum - $c['qty'];
            $pivot->update(['stok' => $stokSesudah]);
            $p->update(['stok' => $stokSesudah]);

            StockMovement::create([
                'store_uid' => $store->uid,
                'product_uid' => $p->uid,
                'tipe' => 'stock_out',
                'kuantitas' => -$c['qty'],
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'alasan' => $c['alasan'],
                'user_uid' => $user->uid,
                'created_at' => Carbon::parse($c['date'])->setTime(17, 0),
                'updated_at' => Carbon::parse($c['date'])->setTime(17, 0),
            ]);
        }
    }
}
