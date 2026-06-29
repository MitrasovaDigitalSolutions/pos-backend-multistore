<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Http\Controllers\Api\V1\ReportController;
use App\Models\User;
use App\Models\Supplier;
use App\Models\Product;
use App\Models\StockReceiving;
use App\Models\PurchaseReturn;
use App\Models\SupplierPayment;
use App\Models\PurchaseReturnSettlement;
use App\Models\CashAccount;

DB::beginTransaction();
try {
    // 1. Get or create user
    $user = User::first();
    if (!$user) {
        $user = User::create([
            'name' => 'Admin POS',
            'email' => 'admin@mitrabuamotor.com',
            'password' => bcrypt('password'),
            'store_id' => 1,
        ]);
    }

    // 2. Create cash account
    $cashAccount = CashAccount::firstOrCreate(
        ['nama' => 'Kas Utama'],
        ['tipe' => 'cash', 'saldo' => 10000000]
    );

    // 3. Setup suppliers
    $supplierPusat = Supplier::create([
        'nama' => 'PUSAT',
        'telepon' => '021',
        'alamat' => 'Jakarta',
    ]);
    
    $supplierBrt = Supplier::create([
        'nama' => 'BRT GARAGE',
        'telepon' => '022',
        'alamat' => 'Bandung',
    ]);

    // 4. Setup products
    $productBan60014 = Product::create([
        'nama' => 'BAN DALAM ASPIRA 60014',
        'barcode' => 'ASP60014',
        'harga_beli' => 90000,
        'harga_jual' => 120000,
        'stok' => 100,
        'status' => 'active',
    ]);

    $productBan70015 = Product::create([
        'nama' => 'BAN DALAM ASPIRA 70015 (TR13)',
        'barcode' => 'ASP70015',
        'harga_beli' => 120000,
        'harga_jual' => 160000,
        'stok' => 100,
        'status' => 'active',
    ]);

    $productCaltex530 = Product::create([
        'nama' => 'CALTEX HAVOLINE 530 1LT',
        'barcode' => 'CAL530',
        'harga_beli' => 86300,
        'harga_jual' => 110000,
        'stok' => 100,
        'status' => 'active',
    ]);

    $productCaltex2050 = Product::create([
        'nama' => 'CALTEX HAVOLINE 2050 4LT',
        'barcode' => 'CAL2050',
        'harga_beli' => 216200,
        'harga_jual' => 270000,
        'stok' => 100,
        'status' => 'active',
    ]);

    // 5. Setup Receiving 1 (FAK-020230203) - paid / LUNAS
    $receiving1 = StockReceiving::create([
        'store_id' => 1,
        'nomor_penerimaan' => 'RCV-20260619-R1',
        'nomor_faktur' => 'FAK-020230203',
        'supplier_id' => $supplierPusat->id,
        'supplier' => $supplierPusat->nama,
        'tanggal_terima' => '2026-06-19',
        'nilai_faktur' => 2100000,
        'status' => 'completed',
        'status_pembayaran' => 'paid',
        'user_id' => $user->id,
    ]);

    $receiving1->items()->create([
        'product_id' => $productBan60014->id,
        'kuantitas' => 10,
        'harga_beli' => 90000,
    ]);

    $receiving1->items()->create([
        'product_id' => $productBan70015->id,
        'kuantitas' => 10,
        'harga_beli' => 120000,
    ]);

    // Create 2 cash payments for RCV 1
    SupplierPayment::create([
        'store_id' => 1,
        'user_id' => $user->id,
        'nomor_pembayaran' => 'TX-PAY-20260619-C2BE',
        'stock_receiving_id' => $receiving1->id,
        'jumlah_bayar' => 1000000,
        'metode_pembayaran' => 'cash',
        'cash_account_id' => $cashAccount->id,
        'tanggal_bayar' => '2026-06-19',
        'status' => 'completed',
    ]);

    SupplierPayment::create([
        'store_id' => 1,
        'user_id' => $user->id,
        'nomor_pembayaran' => 'TX-PAY-20260619-M8WN',
        'stock_receiving_id' => $receiving1->id,
        'jumlah_bayar' => 1100000,
        'metode_pembayaran' => 'cash',
        'cash_account_id' => $cashAccount->id,
        'tanggal_bayar' => '2026-06-19',
        'status' => 'completed',
    ]);

    // Create Return 1 for RCV 1
    $return1 = PurchaseReturn::create([
        'store_id' => 1,
        'nomor_retur' => 'PRT-20260619-AG5O',
        'stock_receiving_id' => $receiving1->id,
        'supplier_id' => $supplierPusat->id,
        'tanggal_retur' => '2026-06-19',
        'total_nominal' => 1050000,
        'status' => 'completed',
        'user_id' => $user->id,
    ]);

    $return1->items()->create([
        'product_id' => $productBan60014->id,
        'kuantitas' => 5,
        'harga_beli' => 90000,
    ]);

    $return1->items()->create([
        'product_id' => $productBan70015->id,
        'kuantitas' => 5,
        'harga_beli' => 120000,
    ]);

    // Create Refund settlement for Return 1
    PurchaseReturnSettlement::create([
        'store_id' => 1,
        'purchase_return_id' => $return1->id,
        'resolution_type' => 'refund',
        'amount' => 1050000,
        'cash_account_id' => $cashAccount->id,
        'nomor_transaksi' => 'TX-RET-20260619-RKYA',
        'status' => 'completed',
    ]);

    // 6. Setup Receiving 2 (FAK-020230205) - TEMPO / unpaid
    $receiving2 = StockReceiving::create([
        'store_id' => 1,
        'nomor_penerimaan' => 'RCV-20260619-R2',
        'nomor_faktur' => 'FAK-020230205',
        'supplier_id' => $supplierBrt->id,
        'supplier' => $supplierBrt->nama,
        'tanggal_terima' => '2026-06-19',
        'nilai_faktur' => 1210000,
        'status' => 'completed',
        'status_pembayaran' => 'partial', // unpaid / TEMPO
        'user_id' => $user->id,
    ]);

    $receiving2->items()->create([
        'product_id' => $productCaltex530->id,
        'kuantitas' => 4,
        'harga_beli' => 86300,
    ]);

    $receiving2->items()->create([
        'product_id' => $productCaltex2050->id,
        'kuantitas' => 4,
        'harga_beli' => 216200,
    ]);

    // Create Return 2 for RCV 2 (unpaid, not resolved yet)
    $return2 = PurchaseReturn::create([
        'store_id' => 1,
        'nomor_retur' => 'PRT-20260619-AUTO-DEBT',
        'stock_receiving_id' => $receiving2->id,
        'supplier_id' => $supplierBrt->id,
        'tanggal_retur' => '2026-06-19',
        'total_nominal' => 345200,
        'status' => 'completed',
        'user_id' => $user->id,
    ]);

    $return2->items()->create([
        'product_id' => $productCaltex530->id,
        'kuantitas' => 4,
        'harga_beli' => 86300,
    ]);

    // 7. Render Laporan Pembelian PDF
    $request = Request::create('/api/v1/reports/print/pembelian', 'GET', [
        'paper_size' => 'A4',
        'orientation' => 'landscape', // Landscape is better for 10 columns!
        'from' => '2026-06-18',
        'to' => '2026-06-20'
    ]);

    $controller = app(ReportController::class);
    $response = $controller->printPembelian($request);

    ob_start();
    $response->sendContent();
    $content = ob_get_clean();

    $artifactDir = 'C:\Users\Hanung Addi\.gemini\antigravity\brain\0233e701-bc27-463f-84ba-2a44bd4a4ab0';
    $outputPath = $artifactDir . '\preview_laporan_pembelian.pdf';
    file_put_contents($outputPath, $content);

    echo "Preview PDF generated successfully at:\n$outputPath\n";
    echo "File size: " . strlen($content) . " bytes\n";
} catch (\Exception $e) {
    echo "Error generating PDF: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
} finally {
    // ALWAYS rollback to keep database clean!
    DB::rollBack();
    echo "Database changes rolled back. Database is clean!\n";
}
