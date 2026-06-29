<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\StockReceiving;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnSettlement;

$receiving = StockReceiving::latest()->first();

if (!$receiving) {
    echo "No receiving found" . PHP_EOL;
    exit;
}

echo "Receiving ID: " . $receiving->id . PHP_EOL;
echo "Nomor Penerimaan: " . $receiving->nomor_penerimaan . PHP_EOL;
echo "Nilai Faktur: " . $receiving->nilai_faktur . PHP_EOL;
echo "Status Pembayaran: " . $receiving->status_pembayaran . PHP_EOL;

$totalPaid = $receiving->payments()->where('status', '!=', 'void')->sum('jumlah_bayar');
echo "Total Paid: " . $totalPaid . PHP_EOL;

$totalReturns = $receiving->purchaseReturns()->where('status', 'completed')->sum('total_nominal');
echo "Total Returns: " . $totalReturns . PHP_EOL;

$receivingId = $receiving->id;
$totalRefunds = PurchaseReturnSettlement::whereHas('purchaseReturn', function ($q) use ($receivingId) {
    $q->where('stock_receiving_id', $receivingId);
})
    ->where('resolution_type', 'refund')
    ->where('status', '!=', 'void')
    ->sum('amount');
echo "Total Refunds: " . $totalRefunds . PHP_EOL;

echo "Computed Sisa Hutang: " . $receiving->sisa_hutang . PHP_EOL;
