<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\StockReceivingItem;
use App\Models\StockMovement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecalculateAvgCost extends Command
{
    protected $signature = 'inventory:recalculate-avg-cost';
    protected $description = 'Recalculate weighted average cost (harga_beli_avg) for all products based on stock receiving history';

    public function handle(): int
    {
        $this->info('Recalculating average cost for all products...');

        $products = Product::where('is_jasa', false)->orWhereNull('is_jasa')->get();
        $bar = $this->output->createProgressBar($products->count());
        $bar->start();

        foreach ($products as $product) {
            // Get all receiving items for this product, ordered by creation date (oldest first)
            $receivings = StockReceivingItem::where('product_uid', $product->uid)
                ->whereHas('receiving', function ($q) {
                    $q->whereIn('status', ['received', 'completed']);
                })
                ->orderBy('created_at', 'asc')
                ->get();

            // Get all stock movements for this product, ordered by creation date
            // We need to replay the stock movements to know the running stock at each point
            $movements = StockMovement::where('product_uid', $product->uid)
                ->where('tipe', 'sale')
                ->orderBy('created_at', 'asc')
                ->get();

            // Weighted average cost calculation:
            // Start with 0 stock and 0 cost
            // For each receiving: new_avg = (current_stock * current_avg + received_qty * received_price) / (current_stock + received_qty)
            // For each sale: stock decreases, avg stays the same
            // For purchase returns: stock decreases, avg stays the same (returns use current avg)
            // For stock adjustments: avg stays the same

            $runningStock = 0.0;
            $runningAvg = 0.0;

            // Simple approach: merge all events chronologically and replay
            // But we only have harga_beli on receiving items, not on movements
            // So: iterate through receivings, and between receivings, subtract sales that happened

            $receivingIndex = 0;
            $movementIndex = 0;
            $totalReceivings = $receivings->count();
            $totalMovements = $movements->count();

            // Build a merged timeline
            $events = [];

            foreach ($receivings as $r) {
                $events[] = [
                    'date' => $r->created_at,
                    'type' => 'receiving',
                    'qty' => (float) $r->kuantitas,
                    'price' => (int) $r->harga_beli,
                ];
            }

            foreach ($movements as $m) {
                $events[] = [
                    'date' => $m->created_at,
                    'type' => 'sale',
                    'qty' => abs((float) $m->kuantitas), // sales are negative in movements
                ];
            }

            // Sort by date
            usort($events, function ($a, $b) {
                return $a['date'] <=> $b['date'];
            });

            foreach ($events as $event) {
                if ($event['type'] === 'receiving') {
                    $qty = $event['qty'];
                    $price = $event['price'];

                    if ($qty > 0) {
                        $totalValue = ($runningStock * $runningAvg) + ($qty * $price);
                        $runningStock += $qty;
                        $runningAvg = $runningStock > 0 ? ($totalValue / $runningStock) : $price;
                    }
                } elseif ($event['type'] === 'sale') {
                    $qty = $event['qty'];
                    $runningStock = max(0, $runningStock - $qty);
                    // avg cost stays the same when selling
                }
            }

            // For purchase returns and adjustments, we don't have price data in movements
            // So we approximate: if current stock > 0, use the calculated avg
            // If current stock is 0, set avg to the last known harga_beli

            $finalAvg = (int) round($runningAvg);

            // If we have no receiving history at all, fall back to current harga_beli
            if ($totalReceivings === 0) {
                $finalAvg = (int) ($product->harga_beli ?? 0);
            }

            // Update directly bypassing model events to avoid side effects
            DB::table('products')->where('uid', $product->uid)->update([
                'harga_beli_avg' => $finalAvg,
            ]);

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info('Average cost recalculation completed!');

        return Command::SUCCESS;
    }
}
