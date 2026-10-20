<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockAdjustmentRequest;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\ActivityLog;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockAdjustmentController extends Controller
{
    public function store(StockAdjustmentRequest $request): JsonResponse
    {
        abort_unless(
            AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_MANUAL_STOCK_ADJUSTMENT, false),
            403,
            'Penyesuaian stok manual di toko cabang tidak diizinkan.'
        );

        $validated = $request->validated();

        $movement = DB::transaction(function () use ($validated, $request) {
            $product = Product::where('uid', $validated['product_uid'])->lockForUpdate()->first();

            if (!$product) {
                throw ValidationException::withMessages([
                    'product_uid' => ['Produk tidak ditemukan.'],
                ]);
            }

            $rec = $product->stockPriceRecord(StoreContext::uid());
            $stokSebelum = (float) $rec->stok;
            $stokSesudah = $stokSebelum + $validated['kuantitas'];

            if ($stokSesudah < 0) {
                throw ValidationException::withMessages([
                    'kuantitas' => ["Penyesuaian membuat stok menjadi negatif. Sisa stok: {$stokSebelum}."],
                ]);
            }

            // Update stock on the per-store record (product_stores in multistore, Product itself otherwise)
            $rec->stok = $stokSesudah;
            $rec->save();

            // Log stock movement
            $movement = StockMovement::create([
                'store_uid' => StoreContext::uid(),
                'product_uid' => $product->uid,
                'tipe' => 'adjustment',
                'kuantitas' => $validated['kuantitas'],
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'referensi_uid' => null,
                'referensi_tipe' => 'manual',
                'alasan' => $validated['alasan'],
                'user_uid' => $request->user()->uid,
            ]);

            return $movement->load('product');
        });

        ActivityLog::log('create_adjustment', "Manual stock adjustment for Product '{$movement->product->nama}' (Qty: {$movement->kuantitas}) was saved.", $movement, ['new' => $movement->toArray()]);

        return $this->responseSuccess($movement, 'Penyesuaian stok berhasil disimpan.', 201);
    }
}

