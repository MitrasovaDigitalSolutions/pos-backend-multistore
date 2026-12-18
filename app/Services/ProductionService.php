<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\ProductBom;
use App\Models\Production;
use App\Models\ProductionAdditionalCost;
use App\Models\ProductionMaterial;
use App\Models\ProductionOutput;
use App\Models\StockMovement;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductionService
{
    private const MOVEMENT_TIPE_OUT = 'production_out';
    private const MOVEMENT_TIPE_IN = 'production_in';
    private const MOVEMENT_TIPE_VOID_IN = 'production_void_in';
    private const MOVEMENT_TIPE_VOID_OUT = 'production_void_out';
    private const DETAIL_RELATIONS = [
        'materials.product',
        'outputs.product',
        'additionalCosts.expenseCategory.coa',
        'additionalCosts.expense',
        'cashAccount',
        'user',
    ];

    /**
     * Rekomendasi kebutuhan bahan baku berdasarkan BOM dari daftar barang jadi yang akan diproduksi.
     */
    public function calculateBom(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'outputs' => ['required', 'array', 'min:1'],
            'outputs.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'outputs.*.kuantitas' => ['required', 'numeric', 'gt:0'],
        ]);

        $storeUid = StoreContext::uid();
        $productUids = collect($validated['outputs'])->pluck('product_uid')->unique()->all();

        $products = Product::with(['boms.materialProduct.productStores'])
            ->whereIn('uid', $productUids)
            ->get()
            ->keyBy('uid');

        $aggregatedMaterials = [];

        foreach ($validated['outputs'] as $output) {
            $product = $products->get($output['product_uid']);
            if (! $product || $product->boms->isEmpty()) {
                continue;
            }

            $outputQty = (float) $output['kuantitas'];

            foreach ($product->boms as $bom) {
                $mat = $bom->materialProduct;
                if (! $mat) {
                    continue;
                }

                $matUid = $mat->uid;
                $wasteMultiplier = 1 + ((float) $bom->toleransi_waste_pct / 100);
                $neededQty = $outputQty * (float) $bom->kuantitas_standar * $wasteMultiplier;

                if (! isset($aggregatedMaterials[$matUid])) {
                    $rec = $mat->stockPriceRecord($storeUid);
                    $aggregatedMaterials[$matUid] = [
                        'material_product_uid' => $matUid,
                        'nama' => $mat->nama,
                        'satuan' => $mat->satuan ?? 'Pcs',
                        'barcode' => $mat->barcode,
                        'tipe_komponen' => $bom->tipe_komponen,
                        'stok_tersedia' => (float) ($rec->stok ?? 0),
                        'harga_satuan' => (int) ($rec->harga_beli_avg ?: $rec->harga_beli ?: 0),
                        'total_kebutuhan' => 0.0,
                    ];
                }

                $aggregatedMaterials[$matUid]['total_kebutuhan'] += $neededQty;
            }
        }

        // Format and round
        $result = array_values(array_map(function ($item) {
            $item['total_kebutuhan'] = round($item['total_kebutuhan'], 4);
            $item['estimasi_subtotal'] = (int) round($item['total_kebutuhan'] * $item['harga_satuan']);
            $item['stok_cukup'] = $item['stok_tersedia'] >= $item['total_kebutuhan'];
            return $item;
        }, $aggregatedMaterials));

        return response()->json([
            'status' => 'success',
            'message' => 'Kalkulasi kebutuhan bahan baku berdasarkan BOM berhasil.',
            'data' => [
                'materials' => $result,
                'total_estimasi_biaya' => array_sum(array_column($result, 'estimasi_subtotal')),
            ],
        ]);
    }

    /**
     * Preview kalkulasi biaya produksi & pengeluaran kas langsung sebelum disimpan.
     */
    public function calculatePreview(Request $request): JsonResponse
    {
        $validated = $this->validateProductionPayload($request);
        $this->assertCanManageBatchExpenses($request, ! empty($validated['additional_costs']));
        $storeUid = StoreContext::uid();

        $prepared = $this->prepareMaterialsAndOutputs($validated, $storeUid, false, true);

        return response()->json([
            'status' => 'success',
            'message' => 'Simulasi alokasi HPP berhasil dihitung.',
            'data' => [
                'metode_alokasi' => $validated['metode_alokasi'] ?? 'sales_value',
                'cash_account_uid' => $validated['cash_account_uid'] ?? null,
                'total_biaya_bahan' => $prepared['total_biaya_bahan'],
                'total_biaya_tambahan' => $prepared['total_biaya_tambahan'],
                'total_biaya_bersih' => $prepared['total_biaya_bersih'],
                'total_qty_output' => $prepared['total_qty_output'],
                'total_qty_reject' => $prepared['total_qty_reject'],
                'total_alokasi_hpp' => array_sum(array_column($prepared['output_rows'], 'subtotal_hpp')),
                'total_nilai_reject' => $prepared['total_nilai_reject'],
                'outputs' => $prepared['output_rows'],
                'materials' => $prepared['material_rows'],
                'additional_costs' => $prepared['additional_cost_rows'],
            ],
        ]);
    }

    /**
     * Buat produksi baru (draft atau langsung completed jika requested).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateProductionPayload($request);
        $this->assertCanManageBatchExpenses($request, ! empty($validated['additional_costs']));
        $storeUid = StoreContext::uid();
        $isFinalize = ($validated['status'] ?? null) === 'completed' || $request->boolean('finalize');

        $production = DB::transaction(function () use ($validated, $request, $storeUid, $isFinalize) {
            $prepared = $this->prepareMaterialsAndOutputs($validated, $storeUid, $isFinalize);
            $cashAccountUid = $validated['cash_account_uid'] ?? null;
            $this->validateCashAccountForExpenses($cashAccountUid, $isFinalize, $prepared['total_biaya_tambahan']);

            $tanggalMulai = $validated['tanggal_mulai'] ?? $validated['tanggal'] ?? now()->toDateString();
            $tanggalSelesai = $validated['tanggal_selesai'] ?? ($isFinalize ? $tanggalMulai : null);

            $production = Production::create([
                'store_uid' => $storeUid,
                'cash_account_uid' => $cashAccountUid,
                'nomor_produksi' => $this->generateNomorProduksi(),
                'tanggal' => $tanggalMulai,
                'tanggal_mulai' => $tanggalMulai,
                'tanggal_selesai' => $tanggalSelesai,
                'total_biaya_bahan' => $prepared['total_biaya_bahan'],
                'total_biaya_tambahan' => $prepared['total_biaya_tambahan'],
                'total_biaya_bersih' => $prepared['total_biaya_bersih'],
                'metode_alokasi' => $validated['metode_alokasi'] ?? 'sales_value',
                'total_qty_output' => $prepared['total_qty_output'],
                'total_qty_reject' => $prepared['total_qty_reject'],
                'total_nilai_reject' => $prepared['total_nilai_reject'],
                'catatan' => $validated['catatan'] ?? null,
                'status' => $isFinalize ? 'completed' : 'draft',
                'created_by_user' => $request->user()->uid,
            ]);

            foreach ($prepared['material_rows'] as &$r) {
                $r['production_uid'] = $production->uid;
            }
            unset($r);

            foreach ($prepared['output_rows'] as &$r) {
                $r['production_uid'] = $production->uid;
            }
            unset($r);

            foreach ($prepared['additional_cost_rows'] as &$r) {
                $r['production_uid'] = $production->uid;
            }
            unset($r);

            $dbOutputRows = array_map(function ($row) {
                unset($row['product_nama'], $row['satuan'], $row['recommended_hpp_satuan']);
                return $row;
            }, $prepared['output_rows']);

            $production->materials()->insert($prepared['material_rows']);
            $production->outputs()->insert($dbOutputRows);
            if (! empty($prepared['additional_cost_rows'])) {
                $production->additionalCosts()->insert($prepared['additional_cost_rows']);
            }

            if ($isFinalize) {
                $this->executeStockAndGlPosting($production, $prepared['stock_materials'], $prepared['stock_outputs'], $request->user()->uid);
            }

            return $production->load(self::DETAIL_RELATIONS);
        });

        $action = $isFinalize ? 'create_production' : 'create_production_draft';
        $message = $isFinalize ? "Produksi '{$production->nomor_produksi}' selesai." : "Draft produksi '{$production->nomor_produksi}' berhasil dibuat.";

        ActivityLog::log(
            $action,
            $message,
            $production,
            ['new' => $production->toArray()]
        );

        return response()->json([
            'data' => $production,
            'message' => $isFinalize ? 'Produksi berhasil dibuat dan diselesaikan.' : 'Draft produksi berhasil dibuat.',
            'status' => 'success',
        ], 201);
    }

    /**
     * Update draft produksi.
     */
    public function update(string $productionUid, Request $request): JsonResponse
    {
        $production = Production::find($productionUid);
        if (! $production) {
            return response()->json(['message' => 'Produksi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($production);

        if ($production->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => ['Hanya produksi berstatus draft yang dapat diperbarui.'],
            ]);
        }

        $validated = $this->validateProductionPayload($request);
        $this->assertCanManageBatchExpenses($request, ! empty($validated['additional_costs']));
        $storeUid = StoreContext::uid();
        $isFinalize = ($validated['status'] ?? null) === 'completed' || $request->boolean('finalize');

        $production = DB::transaction(function () use ($production, $validated, $request, $storeUid, $isFinalize) {
            $prepared = $this->prepareMaterialsAndOutputs($validated, $storeUid, $isFinalize);
            $cashAccountUid = array_key_exists('cash_account_uid', $validated)
                ? $validated['cash_account_uid']
                : $production->cash_account_uid;
            $this->validateCashAccountForExpenses($cashAccountUid, $isFinalize, $prepared['total_biaya_tambahan']);

            $tanggalMulai = $validated['tanggal_mulai'] ?? $validated['tanggal'] ?? $production->tanggal_mulai ?? now()->toDateString();
            $tanggalSelesai = $validated['tanggal_selesai'] ?? ($isFinalize ? ($production->tanggal_selesai ?? now()->toDateString()) : null);

            $production->update([
                'cash_account_uid' => $cashAccountUid,
                'tanggal' => $tanggalMulai,
                'tanggal_mulai' => $tanggalMulai,
                'tanggal_selesai' => $tanggalSelesai,
                'total_biaya_bahan' => $prepared['total_biaya_bahan'],
                'total_biaya_tambahan' => $prepared['total_biaya_tambahan'],
                'total_biaya_bersih' => $prepared['total_biaya_bersih'],
                'metode_alokasi' => $validated['metode_alokasi'] ?? $production->metode_alokasi ?? 'sales_value',
                'total_qty_output' => $prepared['total_qty_output'],
                'total_qty_reject' => $prepared['total_qty_reject'],
                'total_nilai_reject' => $prepared['total_nilai_reject'],
                'catatan' => $validated['catatan'] ?? null,
                'status' => $isFinalize ? 'completed' : 'draft',
            ]);

            // Replace items
            $production->materials()->delete();
            $production->outputs()->delete();
            $production->additionalCosts()->delete();

            foreach ($prepared['material_rows'] as &$r) {
                $r['production_uid'] = $production->uid;
            }
            unset($r);

            foreach ($prepared['output_rows'] as &$r) {
                $r['production_uid'] = $production->uid;
            }
            unset($r);

            foreach ($prepared['additional_cost_rows'] as &$r) {
                $r['production_uid'] = $production->uid;
            }
            unset($r);

            $dbOutputRows = array_map(function ($row) {
                unset($row['product_nama'], $row['satuan'], $row['recommended_hpp_satuan']);
                return $row;
            }, $prepared['output_rows']);

            $production->materials()->insert($prepared['material_rows']);
            $production->outputs()->insert($dbOutputRows);
            if (! empty($prepared['additional_cost_rows'])) {
                $production->additionalCosts()->insert($prepared['additional_cost_rows']);
            }

            if ($isFinalize) {
                $this->executeStockAndGlPosting($production, $prepared['stock_materials'], $prepared['stock_outputs'], $request->user()->uid);
            }

            return $production->fresh()->load(self::DETAIL_RELATIONS);
        });

        ActivityLog::log(
            'update_production',
            "Produksi '{$production->nomor_produksi}' diperbarui.",
            $production,
            ['new' => $production->toArray()]
        );

        return response()->json([
            'data' => $production,
            'message' => $isFinalize ? 'Produksi berhasil diperbarui dan diselesaikan.' : 'Draft produksi berhasil diperbarui.',
            'status' => 'success',
        ]);
    }

    /**
     * Finalisasi draft produksi: mutasi stok bahan & barang jadi, buat Expense kas langsung, dan posting GL.
     */
    public function finalize(string $productionUid, Request $request): JsonResponse
    {
        $production = Production::with(['materials.product', 'outputs.product', 'additionalCosts.expenseCategory'])->find($productionUid);
        if (! $production) {
            return response()->json(['message' => 'Produksi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($production);

        if ($production->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => ["Produksi tidak dapat difinalisasi karena berstatus '{$production->status}'."],
            ]);
        }

        $validated = $request->validate([
            'tanggal_selesai' => ['nullable', 'date'],
            'cash_account_uid' => ['nullable', 'string', 'exists:cash_accounts,uid'],
        ]);

        $hasBatchExpenses = $production->additionalCosts->isNotEmpty() && (int) $production->total_biaya_tambahan > 0;
        $this->assertCanManageBatchExpenses($request, $hasBatchExpenses);

        $storeUid = StoreContext::uid();

        $production = DB::transaction(function () use ($production, $validated, $request, $storeUid) {
            $cashAccountUid = $validated['cash_account_uid'] ?? $production->cash_account_uid;
            $this->validateCashAccountForExpenses($cashAccountUid, true, (int) $production->total_biaya_tambahan);

            $materials = $production->materials;
            $outputs = $production->outputs;

            if ($materials->isEmpty() || $outputs->isEmpty()) {
                throw ValidationException::withMessages([
                    'materials' => ['Produksi harus memiliki minimal 1 bahan baku dan 1 barang jadi untuk difinalisasi.'],
                ]);
            }

            $productUids = $materials->pluck('product_uid')->merge($outputs->pluck('product_uid'))->unique()->all();
            $products = Product::with('productStores')->whereIn('uid', $productUids)->lockForUpdate()->get()->keyBy('uid');

            $stockMaterials = [];
            foreach ($materials as $m) {
                $product = $products->get($m->product_uid);
                if (! $product) {
                    throw ValidationException::withMessages(['materials' => ["Bahan baku {$m->product_uid} tidak ditemukan."]]);
                }
                $rec = $product->stockPriceRecord($storeUid);
                $kuantitas = (float) $m->kuantitas;

                if ((float) $rec->stok < $kuantitas) {
                    throw ValidationException::withMessages(['materials' => ["Stok bahan baku {$product->nama} tidak cukup (tersedia: {$rec->stok}, dibutuhkan: {$kuantitas})."]]);
                }
                $stockMaterials[] = [
                    'product' => $product,
                    'rec' => $rec,
                    'kuantitas' => $kuantitas,
                ];
            }

            $stockOutputs = [];
            foreach ($outputs as $o) {
                $product = $products->get($o->product_uid);
                if (! $product) {
                    throw ValidationException::withMessages(['outputs' => ["Barang jadi {$o->product_uid} tidak ditemukan."]]);
                }
                $rec = $product->stockPriceRecord($storeUid);
                $stockOutputs[] = [
                    'product' => $product,
                    'rec' => $rec,
                    'kuantitas' => (float) $o->kuantitas,
                    'data' => [
                        'hpp_satuan' => (int) $o->hpp_satuan,
                        'subtotal_hpp' => (int) $o->subtotal_hpp,
                        'update_harga_jual' => (bool) $o->update_harga_jual,
                        'harga_jual_baru' => $o->harga_jual_baru ? (int) $o->harga_jual_baru : null,
                        'margin_baru' => $o->margin_baru !== null ? (float) $o->margin_baru : null,
                    ],
                ];
            }

            $tanggalSelesai = $validated['tanggal_selesai'] ?? $production->tanggal_selesai ?? now()->toDateString();
            $production->update([
                'cash_account_uid' => $cashAccountUid,
                'status' => 'completed',
                'tanggal_selesai' => $tanggalSelesai,
            ]);

            $this->executeStockAndGlPosting($production, $stockMaterials, $stockOutputs, $request->user()->uid);

            return $production->fresh()->load(self::DETAIL_RELATIONS);
        });

        ActivityLog::log(
            'finalize_production',
            "Produksi '{$production->nomor_produksi}' berhasil difinalisasi.",
            $production,
            ['new' => $production->toArray()]
        );

        return response()->json([
            'data' => $production,
            'message' => 'Produksi berhasil difinalisasi.',
            'status' => 'success',
        ]);
    }

    /**
     * Hapus draft produksi.
     */
    public function destroy(string $productionUid): JsonResponse
    {
        $production = Production::find($productionUid);
        if (! $production) {
            return response()->json(['message' => 'Produksi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($production);

        if ($production->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => ['Hanya draft produksi yang dapat dihapus.'],
            ]);
        }

        DB::transaction(function () use ($production) {
            $production->materials()->delete();
            $production->outputs()->delete();
            $production->additionalCosts()->delete();
            $production->delete();
        });

        ActivityLog::log(
            'delete_production',
            "Draft produksi '{$production->nomor_produksi}' dihapus.",
            null,
            ['old' => $production->toArray()]
        );

        return response()->json([
            'message' => 'Draft produksi berhasil dihapus.',
            'status' => 'success',
        ]);
    }

    /**
     * Batalkan (void) produksi yang sudah selesai: balik mutasi stok, void Expense kas, dan hapus jurnal GL.
     */
    public function void(string $productionUid, Request $request): JsonResponse
    {
        $production = Production::with(['materials.product', 'outputs.product', 'additionalCosts.expense'])->find($productionUid);
        if (! $production) {
            return response()->json(['message' => 'Produksi tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($production);

        if ($production->status === 'void') {
            throw ValidationException::withMessages([
                'status' => ['Produksi sudah dibatalkan sebelumnya.'],
            ]);
        }

        if ($production->status !== 'completed') {
            throw ValidationException::withMessages([
                'status' => ['Hanya produksi yang sudah selesai (completed) yang dapat dibatalkan (void).'],
            ]);
        }

        $hasBatchExpenses = $production->additionalCosts->isNotEmpty() && (int) $production->total_biaya_tambahan > 0;
        $this->assertCanManageBatchExpenses($request, $hasBatchExpenses);

        $storeUid = StoreContext::uid();
        $userUid = $request->user()->uid;

        $production = DB::transaction(function () use ($production, $storeUid, $userUid) {
            $productUids = $production->materials->pluck('product_uid')
                ->merge($production->outputs->pluck('product_uid'))
                ->unique()
                ->all();

            $products = Product::with('productStores')->whereIn('uid', $productUids)->lockForUpdate()->get()->keyBy('uid');

            // 1. Balikkan stok bahan baku (tambah kembali)
            foreach ($production->materials as $m) {
                $product = $products->get($m->product_uid);
                if (! $product) {
                    continue;
                }

                $rec = $product->stockPriceRecord($storeUid);
                $stokSebelum = (float) $rec->stok;
                $rec->stok = $stokSebelum + (float) $m->kuantitas;
                $rec->save();

                StockMovement::create([
                    'store_uid' => $storeUid,
                    'product_uid' => $product->uid,
                    'tipe' => self::MOVEMENT_TIPE_VOID_IN,
                    'kuantitas' => (float) $m->kuantitas,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $rec->stok,
                    'referensi_uid' => $production->uid,
                    'referensi_tipe' => 'production',
                    'alasan' => 'Pembatalan produksi ' . $production->nomor_produksi . ' (pengembalian bahan baku)',
                    'user_uid' => $userUid,
                ]);
            }

            // 2. Kurangi stok barang jadi bagus yang pernah ditambahkan
            foreach ($production->outputs as $o) {
                $qtyGood = (float) $o->kuantitas;
                if ($qtyGood <= 0) {
                    continue;
                }

                $product = $products->get($o->product_uid);
                if (! $product) {
                    continue;
                }

                $rec = $product->stockPriceRecord($storeUid);
                $stokSebelum = (float) $rec->stok;
                $rec->stok = $stokSebelum - $qtyGood;
                $rec->save();

                StockMovement::create([
                    'store_uid' => $storeUid,
                    'product_uid' => $product->uid,
                    'tipe' => self::MOVEMENT_TIPE_VOID_OUT,
                    'kuantitas' => -$qtyGood,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $rec->stok,
                    'referensi_uid' => $production->uid,
                    'referensi_tipe' => 'production',
                    'alasan' => 'Pembatalan produksi ' . $production->nomor_produksi . ' (penarikan hasil jadi)',
                    'user_uid' => $userUid,
                ]);
            }

            // 3. Void seluruh Expense tertaut (membalik saldo kas + jurnal kas_ledger reversal)
            foreach ($production->additionalCosts as $cost) {
                $expense = $cost->expense;
                if ($expense && $expense->status !== 'void') {
                    $expense->update([
                        'status' => 'void',
                        'catatan_void' => 'Pembatalan produksi ' . $production->nomor_produksi,
                        'void_by_uid' => $userUid,
                        'voided_at' => now(),
                    ]);
                }
            }

            // 4. Clear jurnal GL produksi
            app(LedgerPostingService::class)->clear('production', $production->uid);

            // 5. Update status void
            $production->update([
                'status' => 'void',
                'voided_at' => now(),
            ]);

            return $production->fresh()->load(self::DETAIL_RELATIONS);
        });

        ActivityLog::log(
            'void_production',
            "Produksi '{$production->nomor_produksi}' dibatalkan (void).",
            $production,
            ['new' => $production->toArray()]
        );

        return response()->json([
            'data' => $production,
            'message' => 'Produksi berhasil dibatalkan.',
            'status' => 'success',
        ]);
    }

    private function validateProductionPayload(Request $request): array
    {
        return $request->validate([
            'tanggal' => ['nullable', 'date'],
            'tanggal_mulai' => ['nullable', 'date'],
            'tanggal_selesai' => ['nullable', 'date'],
            'cash_account_uid' => ['nullable', 'string', 'exists:cash_accounts,uid'],
            'status' => ['nullable', 'string', 'in:draft,completed'],
            'metode_alokasi' => ['nullable', 'string', 'in:actual_hybrid,sales_value,flat_average,standard'],
            'catatan' => ['nullable', 'string'],
            'materials' => ['required', 'array', 'min:1'],
            'materials.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'materials.*.kuantitas' => ['required', 'numeric', 'gt:0'],
            'materials.*.harga_satuan' => ['nullable', 'integer', 'min:0'],
            'materials.*.keterangan' => ['nullable', 'string', 'max:255'],
            'additional_costs' => ['nullable', 'array'],
            'additional_costs.*.expense_category_uid' => ['required', 'string', 'exists:expense_categories,uid'],
            'additional_costs.*.nama_biaya' => ['nullable', 'string', 'max:150'],
            'additional_costs.*.tipe_hitung' => ['nullable', 'string', 'in:total,per_unit'],
            'additional_costs.*.tarif' => ['nullable', 'integer', 'min:0'],
            'additional_costs.*.nominal' => ['nullable', 'integer', 'min:0'],
            'outputs' => ['required', 'array', 'min:1'],
            'outputs.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'outputs.*.kuantitas' => ['required', 'numeric', 'min:0'],
            'outputs.*.reject_kuantitas' => ['nullable', 'numeric', 'min:0'],
            'outputs.*.hpp_satuan' => ['nullable', 'integer', 'min:0'],
            'outputs.*.update_harga_jual' => ['nullable', 'boolean'],
            'outputs.*.harga_jual_baru' => ['nullable', 'integer', 'min:0'],
            'outputs.*.margin_baru' => ['nullable', 'numeric', 'min:0'],
        ]);
    }

    private function prepareMaterialsAndOutputs(array $validated, string $storeUid, bool $isFinalize, bool $isPreview = false): array
    {
        $productUids = collect($validated['materials'])->pluck('product_uid')
            ->merge(collect($validated['outputs'])->pluck('product_uid'))
            ->unique()
            ->all();

        $productsQuery = Product::with(['productStores', 'boms.materialProduct', 'boms.componentType'])->whereIn('uid', $productUids);
        if ($isFinalize) {
            $productsQuery->lockForUpdate();
        }
        $products = $productsQuery->get()->keyBy('uid');

        // 1. Bahan Baku Terpakai
        $totalBiayaBahan = 0;
        $materialRows = [];
        $stockMaterials = [];

        foreach ($validated['materials'] as $idx => $item) {
            $product = $products->get($item['product_uid']);
            if (! $product) {
                throw ValidationException::withMessages(['materials' => ["Bahan baku pada baris " . ($idx + 1) . " tidak ditemukan."]]);
            }
            if (! $product->is_raw_material) {
                throw ValidationException::withMessages(['materials' => ["Produk {$product->nama} bukan bahan baku."]]);
            }

            $rec = $product->stockPriceRecord($storeUid);
            $kuantitas = (float) $item['kuantitas'];

            if ($isFinalize && (float) $rec->stok < $kuantitas) {
                throw ValidationException::withMessages(['materials' => ["Stok bahan baku {$product->nama} tidak cukup."]]);
            }

            $hargaSatuan = $item['harga_satuan'] ?? (int) ($rec->harga_beli_avg ?: $rec->harga_beli ?: 0);
            $subtotal = (int) round($kuantitas * $hargaSatuan);

            $totalBiayaBahan += $subtotal;

            $materialRows[] = [
                'uid' => (string) Str::uuid(),
                'production_uid' => null,
                'product_uid' => $product->uid,
                'kuantitas' => $kuantitas,
                'harga_satuan' => $hargaSatuan,
                'subtotal' => $subtotal,
                'keterangan' => isset($item['keterangan']) && trim((string) $item['keterangan']) !== ''
                    ? trim((string) $item['keterangan'])
                    : null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $stockMaterials[] = [
                'product' => $product,
                'rec' => $rec,
                'kuantitas' => $kuantitas,
            ];
        }

        // 2. Validasi output (bagus + reject) terlebih dahulu agar $totalQtyKotor tersedia untuk biaya per_unit
        $totalQtyGood = 0.0;
        $totalQtyReject = 0.0;
        $outputEntries = [];

        foreach ($validated['outputs'] as $idx => $item) {
            $product = $products->get($item['product_uid']);
            if (! $product) {
                throw ValidationException::withMessages(['outputs' => ["Barang jadi pada baris " . ($idx + 1) . " tidak ditemukan."]]);
            }
            if ($product->is_raw_material) {
                throw ValidationException::withMessages(['outputs' => ["Produk {$product->nama} adalah bahan baku dan tidak bisa jadi hasil produksi."]]);
            }

            $qtyGood = (float) ($item['kuantitas'] ?? 0);
            $qtyReject = (float) ($item['reject_kuantitas'] ?? 0);
            $qtyKotor = $qtyGood + $qtyReject;

            if ($qtyKotor <= 0) {
                throw ValidationException::withMessages([
                    'outputs' => ["Barang jadi {$product->nama} harus memiliki kuantitas bagus atau reject lebih dari 0."],
                ]);
            }

            $totalQtyGood += $qtyGood;
            $totalQtyReject += $qtyReject;

            $outputEntries[$idx] = [
                'item' => $item,
                'product' => $product,
                'rec' => $product->stockPriceRecord($storeUid),
                'qty_good' => $qtyGood,
                'qty_reject' => $qtyReject,
                'qty_kotor' => $qtyKotor,
            ];
        }

        $totalQtyKotor = $totalQtyGood + $totalQtyReject;

        // 3. Biaya Tambahan Langsung (ambil dari Master Kategori Pengeluaran; tidak masuk HPP)
        $totalBiayaTambahan = 0;
        $additionalCostRows = [];

        if (! empty($validated['additional_costs'])) {
            $categoryUids = collect($validated['additional_costs'])
                ->pluck('expense_category_uid')
                ->filter()
                ->unique()
                ->all();
            $expenseCategories = $categoryUids
                ? ExpenseCategory::whereIn('uid', $categoryUids)->get()->keyBy('uid')
                : collect();

            foreach ($validated['additional_costs'] as $idx => $cost) {
                $category = $expenseCategories->get($cost['expense_category_uid']);
                if (! $category) {
                    throw ValidationException::withMessages([
                        "additional_costs.{$idx}.expense_category_uid" => ['Kategori pengeluaran tidak ditemukan.'],
                    ]);
                }
                StoreContext::assertOwns($category);

                $namaBiaya = isset($cost['nama_biaya']) && trim((string) $cost['nama_biaya']) !== ''
                    ? trim((string) $cost['nama_biaya'])
                    : $category->nama;

                $tipeHitung = $cost['tipe_hitung'] ?? 'total';
                if ($tipeHitung === 'per_unit') {
                    if (! array_key_exists('tarif', $cost) || $cost['tarif'] === null || $cost['tarif'] === '') {
                        throw ValidationException::withMessages([
                            "additional_costs.{$idx}.tarif" => ["Tarif per baju wajib diisi untuk biaya '{$namaBiaya}'."],
                        ]);
                    }
                    $tarif = (int) $cost['tarif'];
                    $nominal = (int) round($tarif * $totalQtyKotor);
                } else {
                    if (! array_key_exists('nominal', $cost) || $cost['nominal'] === null || $cost['nominal'] === '') {
                        throw ValidationException::withMessages([
                            "additional_costs.{$idx}.nominal" => ["Nominal total wajib diisi untuk biaya '{$namaBiaya}'."],
                        ]);
                    }
                    $tarif = null;
                    $nominal = (int) $cost['nominal'];
                }

                $totalBiayaTambahan += $nominal;

                $additionalCostRows[] = [
                    'uid' => (string) Str::uuid(),
                    'production_uid' => null,
                    'expense_category_uid' => $category->uid,
                    'expense_uid' => null,
                    'nama_biaya' => $namaBiaya,
                    'tipe_hitung' => $tipeHitung,
                    'tarif' => $tarif,
                    'nominal' => $nominal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        $metodeAlokasi = $validated['metode_alokasi'] ?? 'sales_value';
        $hasAnyBom = collect($outputEntries)->contains(fn ($e) => $e['product']->boms->isNotEmpty());

        $allocatedTotals = $this->allocateCostsForOutputs(
            $metodeAlokasi,
            $hasAnyBom,
            $materialRows,
            $outputEntries,
            $products,
            $totalBiayaBahan,
            $totalQtyKotor
        );

        // 4. Bangun baris output & pisahkan nilai stok bagus vs rugi reject (murni dari HPP Bahan Baku; Keputusan 6.1 & 6.5)
        $outputRows = [];
        $stockOutputs = [];

        foreach ($outputEntries as $idx => $entry) {
            $item = $entry['item'];
            $product = $entry['product'];
            $rec = $entry['rec'];
            $qtyGood = $entry['qty_good'];
            $qtyReject = $entry['qty_reject'];
            $qtyKotor = $entry['qty_kotor'];

            $recommendedHpp = $qtyKotor > 0 ? (int) round(($allocatedTotals[$idx] ?? 0) / $qtyKotor) : 0;

            // Pada preview ($isPreview = true) selalu pakai HPP rekomendasi terbaru
            $rawHppInput = $item['hpp_satuan'] ?? null;
            $hpp = (! $isPreview && $rawHppInput !== null && $rawHppInput !== '' && (int) $rawHppInput > 0)
                ? (int) $rawHppInput
                : $recommendedHpp;

            $subtotalHpp = (int) round($qtyGood * $hpp);
            $nilaiReject = (int) round($qtyReject * $hpp);

            $outputRows[] = [
                'uid' => (string) Str::uuid(),
                'production_uid' => null,
                'product_uid' => $product->uid,
                'product_nama' => $product->nama,
                'satuan' => $product->satuan ?? $product->unit?->simbol ?? 'Pcs',
                'kuantitas' => $qtyGood,
                'reject_kuantitas' => $qtyReject,
                'recommended_hpp_satuan' => $recommendedHpp,
                'hpp_satuan' => $hpp,
                'subtotal_hpp' => $subtotalHpp,
                'nilai_reject' => $nilaiReject,
                'update_harga_jual' => $item['update_harga_jual'] ?? false,
                'harga_jual_lama' => (int) ($rec->harga_jual ?: $product->harga_jual ?: 0),
                'harga_jual_baru' => isset($item['harga_jual_baru']) ? (int) $item['harga_jual_baru'] : null,
                'margin_baru' => isset($item['margin_baru']) ? (float) $item['margin_baru'] : null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $stockOutputs[] = [
                'product' => $product,
                'rec' => $rec,
                'kuantitas' => $qtyGood,
                'data' => $outputRows[array_key_last($outputRows)],
            ];
        }

        // HPP produksi = murni bahan baku (total_biaya_tambahan langsung dicatat sebagai Expense kas, bukan penambah HPP)
        $totalBiayaBersih = $totalBiayaBahan;
        $totalNilaiReject = array_sum(array_column($outputRows, 'nilai_reject'));

        return [
            'total_biaya_bahan' => $totalBiayaBahan,
            'total_biaya_tambahan' => $totalBiayaTambahan,
            'total_biaya_bersih' => $totalBiayaBersih,
            'total_qty_output' => $totalQtyGood,
            'total_qty_reject' => $totalQtyReject,
            'total_nilai_reject' => $totalNilaiReject,
            'material_rows' => $materialRows,
            'additional_cost_rows' => $additionalCostRows,
            'output_rows' => $outputRows,
            'stock_materials' => $stockMaterials,
            'stock_outputs' => $stockOutputs,
        ];
    }

    /**
     * Hitung total biaya teralokasi (murni bahan baku; biaya tambahan dipisah ke Expense kas) sebelum dibagi qty kotor per baris output.
     */
    private function allocateCostsForOutputs(
        string $metodeAlokasi,
        bool $hasAnyBom,
        array $materialRows,
        array $outputEntries,
        $products,
        int $totalBiayaBahan,
        float $totalQtyKotor
    ): array {
        $allocated = [];

        // Mode A: BoM Hybrid existing (hanya aktif jika metode_alokasi=actual_hybrid dan minimal 1 output punya BOM)
        if ($metodeAlokasi === 'actual_hybrid' && $hasAnyBom) {
            $totalBiayaBahanDriver = 0;
            $nonDriverMaterialCosts = [];

            foreach ($materialRows as $mRow) {
                $matUid = $mRow['product_uid'];
                $subtotal = $mRow['subtotal'];
                $isDriverForAnyOutput = false;

                foreach ($outputEntries as $entry) {
                    $p = $entry['product'];
                    $mainBom = $p->boms->first(fn ($b) => $b->componentType?->is_main_driver)
                        ?: $p->boms->first(fn ($b) => in_array($b->tipe_komponen, ['kain_utama', 'bahan_utama', 'bahan_dasar_fnb', 'kertas_media', 'komponen_utama'], true));
                    if ($mainBom && $mainBom->material_product_uid === $matUid) {
                        $isDriverForAnyOutput = true;
                        break;
                    }
                }

                if ($isDriverForAnyOutput) {
                    $totalBiayaBahanDriver += $subtotal;
                } else {
                    $nonDriverMaterialCosts[$matUid] = ($nonDriverMaterialCosts[$matUid] ?? 0) + $subtotal;
                }
            }

            $driverWeights = [];
            $totalDriverWeight = 0.0;
            foreach ($outputEntries as $idx => $entry) {
                $p = $entry['product'];
                $mainBom = $p->boms->first(fn ($b) => $b->componentType?->is_main_driver)
                    ?: $p->boms->first(fn ($b) => in_array($b->tipe_komponen, ['kain_utama', 'bahan_utama', 'bahan_dasar_fnb', 'kertas_media', 'komponen_utama'], true))
                    ?: $p->boms->first();

                $bomQty = $mainBom ? (float) $mainBom->kuantitas_standar : 1.0;
                $weight = $bomQty * $entry['qty_kotor'];
                $driverWeights[$idx] = $weight;
                $totalDriverWeight += $weight;
            }

            foreach ($outputEntries as $idx => $entry) {
                $product = $entry['product'];
                $qtyKotor = $entry['qty_kotor'];

                $allocatedDriver = 0.0;
                if ($totalDriverWeight > 0) {
                    $allocatedDriver = ($driverWeights[$idx] / $totalDriverWeight) * $totalBiayaBahanDriver;
                } elseif ($totalQtyKotor > 0) {
                    $allocatedDriver = ($qtyKotor / $totalQtyKotor) * $totalBiayaBahanDriver;
                }

                $allocatedNonDriver = 0.0;
                foreach ($nonDriverMaterialCosts as $matUid => $costAmount) {
                    $bomMatch = $product->boms->firstWhere('material_product_uid', $matUid);
                    if (! $bomMatch) {
                        continue;
                    }

                    $totalMatUsageInBatch = 0.0;
                    foreach ($outputEntries as $otherEntry) {
                        $otherBom = $otherEntry['product']->boms->firstWhere('material_product_uid', $matUid);
                        if ($otherBom) {
                            $totalMatUsageInBatch += ((float) $otherBom->kuantitas_standar * $otherEntry['qty_kotor']);
                        }
                    }

                    if ($totalMatUsageInBatch > 0) {
                        $myUsage = (float) $bomMatch->kuantitas_standar * $qtyKotor;
                        $allocatedNonDriver += ($myUsage / $totalMatUsageInBatch) * $costAmount;
                    }
                }

                $allocated[$idx] = $allocatedDriver + $allocatedNonDriver;
            }

            return $allocated;
        }

        // Mode B: Rasio Harga Jual (Keputusan 6.2 DIKUNCI — murni biaya bahan baku)
        if ($metodeAlokasi === 'sales_value') {
            $salesWeights = [];
            $totalSalesWeight = 0.0;

            foreach ($outputEntries as $idx => $entry) {
                $item = $entry['item'];
                $rec = $entry['rec'];
                $product = $entry['product'];

                $hargaJualBasis = (! empty($item['update_harga_jual']) && ! empty($item['harga_jual_baru']) && (int) $item['harga_jual_baru'] > 0)
                    ? (int) $item['harga_jual_baru']
                    : (int) ($rec->harga_jual ?: $product->harga_jual ?: 0);

                $weight = $entry['qty_kotor'] * $hargaJualBasis;
                $salesWeights[$idx] = $weight;
                $totalSalesWeight += $weight;
            }

            foreach ($outputEntries as $idx => $entry) {
                $qtyKotor = $entry['qty_kotor'];
                $allocated[$idx] = $totalSalesWeight > 0
                    ? ($salesWeights[$idx] / $totalSalesWeight) * $totalBiayaBahan
                    : ($totalQtyKotor > 0 ? ($qtyKotor / $totalQtyKotor) * $totalBiayaBahan : 0.0);
            }

            return $allocated;
        }

        // Mode C: Flat Average (tanpa BOM atau eksplisit flat_average / standard)
        foreach ($outputEntries as $idx => $entry) {
            $allocated[$idx] = $totalQtyKotor > 0
                ? ($entry['qty_kotor'] / $totalQtyKotor) * $totalBiayaBahan
                : 0.0;
        }

        return $allocated;
    }

    private function executeStockAndGlPosting(Production $production, array $stockMaterials, array $stockOutputs, string $userUid): void
    {
        $storeUid = $production->store_uid;

        // Mutasi stok bahan baku (production_out)
        foreach ($stockMaterials as $m) {
            $rec = $m['rec'];
            $stokSebelum = (float) $rec->stok;
            $rec->stok = $stokSebelum - $m['kuantitas'];
            $rec->save();

            StockMovement::create([
                'store_uid' => $storeUid,
                'product_uid' => $m['product']->uid,
                'tipe' => self::MOVEMENT_TIPE_OUT,
                'kuantitas' => -$m['kuantitas'],
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $rec->stok,
                'referensi_uid' => $production->uid,
                'referensi_tipe' => 'production',
                'alasan' => 'Pemakaian bahan baku produksi ' . $production->nomor_produksi,
                'user_uid' => $userUid,
            ]);
        }

        // Mutasi stok barang jadi (hanya kuantitas bagus — Keputusan 6.5) + update HPP/harga jual
        foreach ($stockOutputs as $o) {
            $qtyGood = (float) $o['kuantitas'];
            if ($qtyGood <= 0) {
                continue;
            }

            $rec = $o['rec'];
            $data = $o['data'];
            $stokSebelum = (float) $rec->stok;
            $stokSesudah = $stokSebelum + $qtyGood;

            $currentAvg = (int) ($rec->harga_beli_avg ?: $rec->harga_beli ?: 0);
            $totalValue = ($stokSebelum * $currentAvg) + ($data['subtotal_hpp']);
            $rec->harga_beli_avg = $stokSesudah > 0 ? (int) round($totalValue / $stokSesudah) : $data['hpp_satuan'];
            $rec->harga_beli = (int) $data['hpp_satuan'];
            $rec->stok = $stokSesudah;

            if ($data['update_harga_jual']) {
                if (! empty($data['harga_jual_baru'])) {
                    $rec->harga_jual = (int) $data['harga_jual_baru'];
                    $rec->margin = $rec->harga_beli > 0
                        ? round((($rec->harga_jual - $rec->harga_beli) / $rec->harga_beli) * 100, 2)
                        : 0.00;
                } elseif (isset($data['margin_baru']) && $data['margin_baru'] !== null && $data['margin_baru'] !== '') {
                    $rec->margin = (float) $data['margin_baru'];
                    if ($rec instanceof \App\Models\ProductStore) {
                        $rec->harga_jual = (int) round($rec->harga_beli * (1 + $rec->margin / 100));
                    } else {
                        $rec->harga_jual = 0;
                    }
                }
            }

            $rec->price_log_sumber = 'production';
            $rec->price_log_referensi_uid = $production->uid;
            $rec->price_log_catatan = 'Hasil produksi ' . $production->nomor_produksi;
            $rec->save();

            StockMovement::create([
                'store_uid' => $storeUid,
                'product_uid' => $o['product']->uid,
                'tipe' => self::MOVEMENT_TIPE_IN,
                'kuantitas' => $qtyGood,
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $rec->stok,
                'referensi_uid' => $production->uid,
                'referensi_tipe' => 'production',
                'alasan' => 'Hasil produksi ' . $production->nomor_produksi,
                'user_uid' => $userUid,
            ]);
        }

        // Posting GL produksi (Persediaan Bahan Baku -> Persediaan Barang Jadi + Rugi Reject)
        app(LedgerPostingService::class)->postProduction($production);

        // Catat biaya tambahan langsung batch sebagai Expense resmi (potong saldo Kas/Bank + posting GL beban/COA kategori)
        $production->load(['additionalCosts.expenseCategory']);
        $totalExpense = (int) $production->additionalCosts->sum('nominal');

        if ($totalExpense > 0) {
            $cashAccount = CashAccount::where('uid', $production->cash_account_uid)->lockForUpdate()->first();
            if (! $cashAccount) {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ['Akun Kas/Bank wajib dipilih dan valid untuk mencatat pengeluaran biaya produksi.'],
                ]);
            }

            StoreContext::assertOwns($cashAccount);

            if ($cashAccount->tipe === 'register') {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ['Akun Kas Kasir tidak dapat digunakan untuk pengeluaran biaya produksi. Gunakan Kas Utama atau Bank.'],
                ]);
            }

            if ((int) $cashAccount->saldo < $totalExpense) {
                throw ValidationException::withMessages([
                    'cash_account_uid' => ["Saldo akun kas {$cashAccount->nama} tidak mencukupi (tersedia: {$cashAccount->saldo}, dibutuhkan: {$totalExpense})."],
                ]);
            }

            $totalQtyKotor = (float) $production->total_qty_output + (float) $production->total_qty_reject;
            $expenseDate = $production->tanggal_selesai ?? $production->tanggal_mulai ?? $production->tanggal ?? now()->toDateString();

            foreach ($production->additionalCosts as $cost) {
                $amount = (int) $cost->nominal;
                if ($amount <= 0) {
                    continue;
                }

                $catatanExpense = $cost->tipe_hitung === 'per_unit'
                    ? "Biaya produksi {$production->nomor_produksi} ({$cost->tarif}/pcs x {$totalQtyKotor} pcs)"
                    : "Biaya produksi {$production->nomor_produksi} (Total batch)";

                $expense = Expense::create([
                    'store_uid' => $storeUid,
                    'expense_category_uid' => $cost->expense_category_uid,
                    'cash_account_uid' => $cashAccount->uid,
                    'amount' => $amount,
                    'nama' => Str::limit("{$production->nomor_produksi} — {$cost->nama_biaya}", 255, ''),
                    'catatan' => $catatanExpense,
                    'tanggal' => $expenseDate,
                    'user_uid' => $userUid,
                    'status' => 'active',
                ]);

                $cost->update(['expense_uid' => $expense->uid]);
            }
        }
    }

    private function assertCanManageBatchExpenses(Request $request, bool $hasBatchExpenses): void
    {
        if (! $hasBatchExpenses) {
            return;
        }

        $user = $request->user();
        if (! $user || (! $user->can('manage_expenses') && ! $user->can('manage_cash_accounts'))) {
            abort(403, 'Anda tidak memiliki izin (manage_expenses / manage_cash_accounts) untuk mencatat biaya pengeluaran kas pada produksi.');
        }
    }

    private function validateCashAccountForExpenses(?string $cashAccountUid, bool $isFinalize, int $totalBiayaTambahan): void
    {
        if ($isFinalize && $totalBiayaTambahan > 0 && empty($cashAccountUid)) {
            throw ValidationException::withMessages([
                'cash_account_uid' => ['Akun Kas/Bank wajib dipilih jika terdapat biaya pengeluaran produksi.'],
            ]);
        }

        if (empty($cashAccountUid)) {
            return;
        }

        $account = CashAccount::find($cashAccountUid);
        if (! $account) {
            throw ValidationException::withMessages([
                'cash_account_uid' => ['Akun Kas/Bank tidak ditemukan.'],
            ]);
        }

        StoreContext::assertOwns($account);

        if ($account->tipe === 'register') {
            throw ValidationException::withMessages([
                'cash_account_uid' => ['Akun Kas Kasir tidak dapat digunakan untuk pengeluaran biaya produksi. Gunakan Kas Utama atau Bank.'],
            ]);
        }
    }

    private function generateNomorProduksi(): string
    {
        do {
            $number = 'PRD-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (Production::withoutGlobalScopes()->where('nomor_produksi', $number)->exists());

        return $number;
    }
}
