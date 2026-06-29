<?php

use App\Models\Product;
use App\Models\StockReceiving;
use App\Models\StockReceivingItem;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\V1\StockReceivingController;

$user = User::whereHas('roles', function($q) { $q->where('name', 'manager'); })->first() ?? User::first();
$request = Request::create('/api/v1/inventory/receiving/complete', 'POST');
$request->setUserResolver(function () use ($user) { return $user; });

// Get 50 products
$products = Product::limit(50)->get();
if ($products->count() === 0) {
    echo "No products found to benchmark.\n";
    exit;
}

$receiving = StockReceiving::create([
    'nomor_penerimaan' => 'BM-BENCHMARK-' . time(),
    'status' => 'draft',
    'status_pembayaran' => 'unpaid',
    'tanggal' => now(),
    'store_uid' => $user->store_uid ?? \App\Models\Store::first()->uid,
]);

foreach ($products as $product) {
    StockReceivingItem::create([
        'stock_receiving_uid' => $receiving->uid,
        'product_uid' => $product->uid,
        'kuantitas' => 5,
        'harga_beli' => 10000,
    ]);
}

DB::enableQueryLog();
$start = microtime(true);

$controller = new StockReceivingController();
try {
    $controller->complete($receiving->uid, $request);
} catch (\Exception $e) {
    echo "Error during execution: " . $e->getMessage() . "\n";
}

$time = microtime(true) - $start;
$queries = count(DB::getQueryLog());
DB::disableQueryLog();

echo "---------------------------------\n";
echo "Queries executed: " . $queries . "\n";
echo "Execution time: " . round($time * 1000, 2) . " ms\n";
echo "---------------------------------\n";

// rollback dummy data
\App\Models\StockMovement::where('referensi_uid', $receiving->uid)->delete();
$receiving->items()->delete();
$receiving->delete();
