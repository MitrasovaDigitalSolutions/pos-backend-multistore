<?php

namespace App\Services;

use App\Models\ActivityLog;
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
     * Preview kalkulasi Actual Hybrid Costing sebelum disimpan ke database.
     */
    public function calculatePreview(Request $request): JsonResponse
    {
        $validated = $this->validateProductionPayload($request);
        $storeUid = StoreContext::uid();

        $prepared = $this->prepareMaterialsAndOutputs($validated, $storeUid, false);

        return response()->json([
            'status' => 'success',
            'message' => 'Simulasi alokasi HPP berhasil dihitung.',
            'data' => [
                'total_biaya_bahan_kotor' => $prepared['total_biaya_bahan'],
                'total_kredit_restan' => $prepared['total_kredit_restan'],
                'total_biaya_bahan_bersih' => $prepared['total_biaya_bahan'] - $prepared['total_kredit_restan'],
                'total_biaya_tambahan' => $prepared['total_biaya_tambahan'],
                'total_biaya_bersih' => $prepared['total_biaya_bersih'],
                'total_qty_output' => $prepared['total_qty_output'],
                'total_alokasi_hpp' => array_sum(array_column($prepared['output_rows'], 'subtotal_hpp')),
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
        $storeUid = StoreContext::uid();
        $isFinalize = ($validated['status'] ?? null) === 'completed' || $request->boolean('finalize');

        $production = DB::transaction(function () use ($validated, $request, $storeUid, $isFinalize) {
            $prepared = $this->prepareMaterialsAndOutputs($validated, $storeUid, $isFinalize);

            $tanggalMulai = $validated['tanggal_mulai'] ?? $validated['tanggal'] ?? now()->toDateString();
            $tanggalSelesai = $validated['tanggal_selesai'] ?? ($isFinalize ? $tanggalMulai : null);

            $production = Production::create([
                'store_uid' => $storeUid,
                'nomor_produksi' => $this->generateNomorProduksi(),
                'tanggal' => $tanggalMulai,
                'tanggal_mulai' => $tanggalMulai,
                'tanggal_selesai' => $tanggalSelesai,
                'total_biaya_bahan' => $prepared['total_biaya_bahan'],
                'total_biaya_tambahan' => $prepared['total_biaya_tambahan'],
                'total_kredit_restan' => $prepared['total_kredit_restan'],
                'total_biaya_bersih' => $prepared['total_biaya_bersih'],
                'metode_alokasi' => $validated['metode_alokasi'] ?? 'actual_hybrid',
                'total_qty_output' => $prepared['total_qty_output'],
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

            $production->materials()->insert($prepared['material_rows']);
            $production->outputs()->insert($prepared['output_rows']);
            if (! empty($prepared['additional_cost_rows'])) {
                $production->additionalCosts()->insert($prepared['additional_cost_rows']);
            }

            if ($isFinalize) {
                $this->executeStockAndGlPosting($production, $prepared['stock_materials'], $prepared['stock_outputs'], $request->user()->uid);
            }

            return $production->load(['materials.product', 'outputs.product', 'additionalCosts', 'user']);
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
        $storeUid = StoreContext::uid();
        $isFinalize = ($validated['status'] ?? null) === 'completed' || $request->boolean('finalize');

        $production = DB::transaction(function () use ($production, $validated, $request, $storeUid, $isFinalize) {
            $prepared = $this->prepareMaterialsAndOutputs($validated, $storeUid, $isFinalize);

            $tanggalMulai = $validated['tanggal_mulai'] ?? $validated['tanggal'] ?? $production->tanggal_mulai ?? now()->toDateString();
            $tanggalSelesai = $validated['tanggal_selesai'] ?? ($isFinalize ? ($production->tanggal_selesai ?? now()->toDateString()) : null);

            $production->update([
                'tanggal' => $tanggalMulai,
                'tanggal_mulai' => $tanggalMulai,
                'tanggal_selesai' => $tanggalSelesai,
                'total_biaya_bahan' => $prepared['total_biaya_bahan'],
                'total_biaya_tambahan' => $prepared['total_biaya_tambahan'],
                'total_kredit_restan' => $prepared['total_kredit_restan'],
                'total_biaya_bersih' => $prepared['total_biaya_bersih'],
                'metode_alokasi' => $validated['metode_alokasi'] ?? 'actual_hybrid',
                'total_qty_output' => $prepared['total_qty_output'],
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

            $production->materials()->insert($prepared['material_rows']);
            $production->outputs()->insert($prepared['output_rows']);
            if (! empty($prepared['additional_cost_rows'])) {
                $production->additionalCosts()->insert($prepared['additional_cost_rows']);
            }

            if ($isFinalize) {
                $this->executeStockAndGlPosting($production, $prepared['stock_materials'], $prepared['stock_outputs'], $request->user()->uid);
            }

            return $production->fresh()->load(['materials.product', 'outputs.product', 'additionalCosts', 'user']);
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
     * Finalisasi draft produksi: mutasi stok bahan & barang jadi, hitung HPP, dan posting GL.
     */
    public function finalize(string $productionUid, Request $request): JsonResponse
    {
        $production = Production::with(['materials.product', 'outputs.product'])->find($productionUid);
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
        ]);

        $storeUid = StoreContext::uid();

        $production = DB::transaction(function () use ($production, $validated, $request, $storeUid) {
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
                $isUsed = ($m->tipe ?? 'bahan_terpakai') === 'bahan_terpakai';

                if ($isUsed && (float) $rec->stok < $kuantitas) {
                    throw ValidationException::withMessages(['materials' => ["Stok bahan baku {$product->nama} tidak cukup (tersedia: {$rec->stok}, dibutuhkan: {$kuantitas})."]]);
                }
                $stockMaterials[] = [
                    'product' => $product,
                    'rec' => $rec,
                    'kuantitas' => $kuantitas,
                    'tipe' => $m->tipe ?? 'bahan_terpakai',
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
                'status' => 'completed',
                'tanggal_selesai' => $tanggalSelesai,
            ]);

            $this->executeStockAndGlPosting($production, $stockMaterials, $stockOutputs, $request->user()->uid);

            return $production->fresh()->load(['materials.product', 'outputs.product', 'additionalCosts', 'user']);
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
     * Batalkan (void) produksi yang sudah selesai: balik mutasi stok dan hapus jurnal GL.
     */
    public function void(string $productionUid, Request $request): JsonResponse
    {
        $production = Production::with(['materials.product', 'outputs.product'])->find($productionUid);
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

        $storeUid = StoreContext::uid();
        $userUid = $request->user()->uid;

        $production = DB::transaction(function () use ($production, $storeUid, $userUid) {
            $productUids = $production->materials->pluck('product_uid')
                ->merge($production->outputs->pluck('product_uid'))
                ->unique()
                ->all();

            $products = Product::with('productStores')->whereIn('uid', $productUids)->lockForUpdate()->get()->keyBy('uid');

            // 1. Balikkan stok bahan baku
            foreach ($production->materials as $m) {
                $product = $products->get($m->product_uid);
                if (! $product) {
                    continue;
                }

                $rec = $product->stockPriceRecord($storeUid);
                $stokSebelum = (float) $rec->stok;
                $isUsed = ($m->tipe ?? 'bahan_terpakai') === 'bahan_terpakai';

                if ($isUsed) {
                    // Bahan terpakai dikembalikan ke gudang (+)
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
                } else {
                    // Restan yang tadinya masuk, kini ditarik kembali (-)
                    $rec->stok = $stokSebelum - (float) $m->kuantitas;
                    $rec->save();

                    StockMovement::create([
                        'store_uid' => $storeUid,
                        'product_uid' => $product->uid,
                        'tipe' => self::MOVEMENT_TIPE_VOID_OUT,
                        'kuantitas' => -(float) $m->kuantitas,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $rec->stok,
                        'referensi_uid' => $production->uid,
                        'referensi_tipe' => 'production',
                        'alasan' => 'Pembatalan produksi ' . $production->nomor_produksi . ' (penarikan kembali restan)',
                        'user_uid' => $userUid,
                    ]);
                }
            }

            // 2. Kurangi stok barang jadi yang pernah ditambahkan
            foreach ($production->outputs as $o) {
                $product = $products->get($o->product_uid);
                if (! $product) {
                    continue;
                }

                $rec = $product->stockPriceRecord($storeUid);
                $stokSebelum = (float) $rec->stok;
                $rec->stok = $stokSebelum - (float) $o->kuantitas;
                $rec->save();

                StockMovement::create([
                    'store_uid' => $storeUid,
                    'product_uid' => $product->uid,
                    'tipe' => self::MOVEMENT_TIPE_VOID_OUT,
                    'kuantitas' => -(float) $o->kuantitas,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $rec->stok,
                    'referensi_uid' => $production->uid,
                    'referensi_tipe' => 'production',
                    'alasan' => 'Pembatalan produksi ' . $production->nomor_produksi . ' (penarikan hasil jadi)',
                    'user_uid' => $userUid,
                ]);
            }

            // 3. Clear jurnal GL
            app(LedgerPostingService::class)->clear('production', $production->uid);

            // 4. Update status void
            $production->update([
                'status' => 'void',
                'voided_at' => now(),
            ]);

            return $production->fresh()->load(['materials.product', 'outputs.product', 'additionalCosts', 'user']);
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
            'status' => ['nullable', 'string', 'in:draft,completed'],
            'metode_alokasi' => ['nullable', 'string', 'in:actual_hybrid,flat_average,standard'],
            'catatan' => ['nullable', 'string'],
            'materials' => ['required', 'array', 'min:1'],
            'materials.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'materials.*.kuantitas' => ['required', 'numeric', 'gt:0'],
            'materials.*.harga_satuan' => ['nullable', 'integer', 'min:0'],
            'materials.*.tipe' => ['nullable', 'string', 'in:bahan_terpakai,restan_kembali'],
            'additional_costs' => ['nullable', 'array'],
            'additional_costs.*.nama_biaya' => ['required', 'string', 'max:150'],
            'additional_costs.*.nominal' => ['required', 'integer', 'min:0'],
            'outputs' => ['required', 'array', 'min:1'],
            'outputs.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'outputs.*.kuantitas' => ['required', 'numeric', 'gt:0'],
            'outputs.*.hpp_satuan' => ['nullable', 'integer', 'min:0'],
            'outputs.*.update_harga_jual' => ['nullable', 'boolean'],
            'outputs.*.harga_jual_baru' => ['nullable', 'integer', 'min:0'],
            'outputs.*.margin_baru' => ['nullable', 'numeric', 'min:0'],
        ]);
    }

    private function prepareMaterialsAndOutputs(array $validated, string $storeUid, bool $isFinalize): array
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

        // 1. Bahan Baku & Restan
        $totalBiayaBahanGross = 0;
        $totalKreditRestan = 0;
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
            $tipe = $item['tipe'] ?? 'bahan_terpakai';

            if ($isFinalize && $tipe === 'bahan_terpakai' && (float) $rec->stok < $kuantitas) {
                throw ValidationException::withMessages(['materials' => ["Stok bahan baku {$product->nama} tidak cukup."]]);
            }

            $hargaSatuan = $item['harga_satuan'] ?? (int) ($rec->harga_beli_avg ?: $rec->harga_beli ?: 0);
            $subtotal = (int) round($kuantitas * $hargaSatuan);

            if ($tipe === 'restan_kembali') {
                $totalKreditRestan += $subtotal;
            } else {
                $totalBiayaBahanGross += $subtotal;
            }

            $materialRows[] = [
                'uid' => (string) Str::uuid(),
                'production_uid' => null,
                'product_uid' => $product->uid,
                'kuantitas' => $kuantitas,
                'harga_satuan' => $hargaSatuan,
                'subtotal' => $subtotal,
                'tipe' => $tipe,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $stockMaterials[] = [
                'product' => $product,
                'rec' => $rec,
                'kuantitas' => $kuantitas,
                'tipe' => $tipe,
            ];
        }

        // 2. Biaya Tambahan Langsung (Bebas tanpa kategori)
        $totalBiayaTambahan = 0;
        $additionalCostRows = [];

        if (! empty($validated['additional_costs'])) {
            foreach ($validated['additional_costs'] as $cost) {
                $nominal = (int) ($cost['nominal'] ?? 0);
                $totalBiayaTambahan += $nominal;

                $additionalCostRows[] = [
                    'uid' => (string) Str::uuid(),
                    'production_uid' => null,
                    'nama_biaya' => $cost['nama_biaya'],
                    'nominal' => $nominal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        // 3. Total Net Batch Cost to Allocate
        // Net Batch Cost = (Gross Material - Restan Credit) + Total Additional Costs
        $totalBiayaBersih = max(0, ($totalBiayaBahanGross - $totalKreditRestan) + $totalBiayaTambahan);

        // 4. Alokasi ke Seluruh Barang Jadi Berdasarkan Bobot BOM Main Driver
        $totalQtyOutput = (float) array_sum(array_map(fn ($o) => (float) $o['kuantitas'], $validated['outputs']));
        $bomWeights = [];
        $totalBomWeight = 0.0;

        foreach ($validated['outputs'] as $idx => $item) {
            $product = $products->get($item['product_uid']);
            if (! $product) {
                throw ValidationException::withMessages(['outputs' => ["Barang jadi pada baris " . ($idx + 1) . " tidak ditemukan."]]);
            }
            if ($product->is_raw_material) {
                throw ValidationException::withMessages(['outputs' => ["Produk {$product->nama} adalah bahan baku dan tidak bisa jadi hasil produksi."]]);
            }

            $qty = (float) $item['kuantitas'];

            // Prioritas driver:
            // 1. BOM yang tipe komponennya ditandai `is_main_driver = true`
            // 2. BOM yang tipe_komponen string 'kain_utama' / 'bahan_utama'
            // 3. BOM pertama pada resep
            // 4. Default 1.0 jika tanpa BOM
            $mainBom = $product->boms->first(fn ($b) => $b->componentType?->is_main_driver)
                ?: $product->boms->first(fn ($b) => in_array($b->tipe_komponen, ['kain_utama', 'bahan_utama', 'bahan_dasar_fnb', 'kertas_media', 'komponen_utama'], true))
                ?: $product->boms->first();

            $bomQty = $mainBom ? (float) $mainBom->kuantitas_standar : 1.0;
            $weight = $bomQty * $qty;
            $bomWeights[$idx] = $weight;
            $totalBomWeight += $weight;
        }

        $outputRows = [];
        $stockOutputs = [];

        foreach ($validated['outputs'] as $idx => $item) {
            $product = $products->get($item['product_uid']);
            $kuantitas = (float) $item['kuantitas'];
            $rec = $product->stockPriceRecord($storeUid);

            if ($totalBomWeight > 0 && $kuantitas > 0) {
                $ratio = $bomWeights[$idx] / $totalBomWeight;
                $allocatedHppTotal = $ratio * $totalBiayaBersih;
                $recommendedHpp = (int) round($allocatedHppTotal / $kuantitas);
            } elseif ($totalQtyOutput > 0 && $kuantitas > 0) {
                $recommendedHpp = (int) round($totalBiayaBersih / $totalQtyOutput);
            } else {
                $recommendedHpp = 0;
            }

            // User override if provided in payload
            $hpp = isset($item['hpp_satuan']) && $item['hpp_satuan'] !== null && $item['hpp_satuan'] !== ''
                ? (int) $item['hpp_satuan']
                : $recommendedHpp;

            $subtotalHpp = (int) round($kuantitas * $hpp);

            $outputRows[] = [
                'uid' => (string) Str::uuid(),
                'production_uid' => null,
                'product_uid' => $product->uid,
                'kuantitas' => $kuantitas,
                'hpp_satuan' => $hpp,
                'subtotal_hpp' => $subtotalHpp,
                'update_harga_jual' => $item['update_harga_jual'] ?? false,
                'harga_jual_lama' => (int) ($rec->harga_jual ?? 0),
                'harga_jual_baru' => isset($item['harga_jual_baru']) ? (int) $item['harga_jual_baru'] : null,
                'margin_baru' => isset($item['margin_baru']) ? (float) $item['margin_baru'] : null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $stockOutputs[] = [
                'product' => $product,
                'rec' => $rec,
                'kuantitas' => $kuantitas,
                'data' => $outputRows[array_key_last($outputRows)],
            ];
        }

        return [
            'total_biaya_bahan' => $totalBiayaBahanGross,
            'total_kredit_restan' => $totalKreditRestan,
            'total_biaya_tambahan' => $totalBiayaTambahan,
            'total_biaya_bersih' => $totalBiayaBersih,
            'total_qty_output' => $totalQtyOutput,
            'material_rows' => $materialRows,
            'additional_cost_rows' => $additionalCostRows,
            'output_rows' => $outputRows,
            'stock_materials' => $stockMaterials,
            'stock_outputs' => $stockOutputs,
        ];
    }

    private function executeStockAndGlPosting(Production $production, array $stockMaterials, array $stockOutputs, string $userUid): void
    {
        $storeUid = $production->store_uid;

        // Mutasi stok bahan baku (bahan_terpakai -> OUT, restan_kembali -> IN)
        foreach ($stockMaterials as $m) {
            $rec = $m['rec'];
            $stokSebelum = (float) $rec->stok;
            $isUsed = ($m['tipe'] ?? 'bahan_terpakai') === 'bahan_terpakai';

            if ($isUsed) {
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
            } else {
                $rec->stok = $stokSebelum + $m['kuantitas'];
                $rec->save();

                StockMovement::create([
                    'store_uid' => $storeUid,
                    'product_uid' => $m['product']->uid,
                    'tipe' => self::MOVEMENT_TIPE_IN,
                    'kuantitas' => $m['kuantitas'],
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $rec->stok,
                    'referensi_uid' => $production->uid,
                    'referensi_tipe' => 'production',
                    'alasan' => 'Pengembalian sisa kain (restan) produksi ' . $production->nomor_produksi,
                    'user_uid' => $userUid,
                ]);
            }
        }

        // Mutasi stok barang jadi (production_in) + update HPP/harga jual
        foreach ($stockOutputs as $o) {
            $rec = $o['rec'];
            $data = $o['data'];
            $stokSebelum = (float) $rec->stok;
            $stokSesudah = $stokSebelum + $o['kuantitas'];

            $currentAvg = (int) ($rec->harga_beli_avg ?? 0);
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

            $o['product']->price_log_sumber = 'production';
            $o['product']->price_log_referensi_uid = $production->uid;
            $rec->save();

            StockMovement::create([
                'store_uid' => $storeUid,
                'product_uid' => $o['product']->uid,
                'tipe' => self::MOVEMENT_TIPE_IN,
                'kuantitas' => $o['kuantitas'],
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $rec->stok,
                'referensi_uid' => $production->uid,
                'referensi_tipe' => 'production',
                'alasan' => 'Hasil produksi ' . $production->nomor_produksi,
                'user_uid' => $userUid,
            ]);
        }

        // Posting GL
        app(LedgerPostingService::class)->postProduction($production);
    }

    private function generateNomorProduksi(): string
    {
        do {
            $number = 'PRD-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (Production::withoutGlobalScopes()->where('nomor_produksi', $number)->exists());

        return $number;
    }
}
