<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\Production;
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

    /**
     * Buat produksi harian (create + complete dalam satu transaksi):
     * kurangi stok bahan baku, tambah stok barang jadi, hitung HPP, update harga jual,
     * dan posting jurnal GL (postProduction).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tanggal' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string'],
            'materials' => ['required', 'array', 'min:1'],
            'materials.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'materials.*.kuantitas' => ['required', 'numeric', 'gt:0'],
            'materials.*.harga_satuan' => ['nullable', 'integer', 'min:0'],
            'outputs' => ['required', 'array', 'min:1'],
            'outputs.*.product_uid' => ['required', 'string', 'exists:products,uid'],
            'outputs.*.kuantitas' => ['required', 'numeric', 'gt:0'],
            'outputs.*.hpp_satuan' => ['nullable', 'integer', 'min:0'],
            'outputs.*.update_harga_jual' => ['nullable', 'boolean'],
            'outputs.*.harga_jual_baru' => ['nullable', 'integer', 'min:0'],
            'outputs.*.margin_baru' => ['nullable', 'numeric', 'min:0'],
        ]);

        $storeUid = StoreContext::uid();

        $production = DB::transaction(function () use ($validated, $request, $storeUid) {
            $productUids = collect($validated['materials'])->pluck('product_uid')
                ->merge(collect($validated['outputs'])->pluck('product_uid'))
                ->unique()
                ->all();

            $products = Product::with('productStores')->whereIn('uid', $productUids)->get()->keyBy('uid');

            // 1) Bahan baku: validasi jenis & stok, hitung subtotal & total biaya bahan.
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
                if ((float) $rec->stok < $kuantitas) {
                    throw ValidationException::withMessages(['materials' => ["Stok bahan baku {$product->nama} tidak cukup."]]);
                }

                $hargaSatuan = $item['harga_satuan'] ?? (int) ($rec->harga_beli_avg ?: $rec->harga_beli ?: 0);
                $subtotal = (int) round($kuantitas * $hargaSatuan);

                $totalBiayaBahan += $subtotal;
                $materialRows[] = [
                    'uid' => (string) Str::uuid(),
                    'production_uid' => null, // diisi setelah production di-create
                    'product_uid' => $product->uid,
                    'kuantitas' => $kuantitas,
                    'harga_satuan' => $hargaSatuan,
                    'subtotal' => $subtotal,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                // Simpan referensi utk mutasi stok.
                $stockMaterials[] = ['product' => $product, 'rec' => $rec, 'kuantitas' => $kuantitas];
            }

            // 2) Barang jadi: hitung rekomendasi HPP (bobot HPP lama), izinkan override manual.
            $totalQtyOutput = (float) array_sum(array_map(fn ($o) => (float) $o['kuantitas'], $validated['outputs']));
            $outputRows = [];
            $stockOutputs = [];

            // Bobot dasar per output = qty × (harga_beli lama). Nilai 0 → semua dianggap bobot 1.
            $weights = [];
            $weightSum = 0.0;
            foreach ($validated['outputs'] as $item) {
                $product = $products->get($item['product_uid']);
                $rec = $product ? $product->stockPriceRecord($storeUid) : null;
                $oldCost = (int) ($rec->harga_beli_avg ?: $rec->harga_beli ?: 0);
                $weight = max(1, $oldCost) * (float) $item['kuantitas'];
                $weights[] = $weight;
                $weightSum += $weight;
            }

            foreach ($validated['outputs'] as $idx => $item) {
                $product = $products->get($item['product_uid']);
                if (! $product) {
                    throw ValidationException::withMessages(['outputs' => ["Barang jadi pada baris " . ($idx + 1) . " tidak ditemukan."]]);
                }
                if ($product->is_raw_material) {
                    throw ValidationException::withMessages(['outputs' => ["Produk {$product->nama} adalah bahan baku dan tidak bisa jadi hasil produksi."]]);
                }

                $kuantitas = (float) $item['kuantitas'];
                $rec = $product->stockPriceRecord($storeUid);

                // Rekomendasi HPP berbasis bobot HPP lama; user boleh override.
                $hpp = $item['hpp_satuan'] ?? $this->recommendHpp($totalBiayaBahan, $kuantitas, $weights[$idx], $weightSum, $totalQtyOutput);

                $subtotalHpp = (int) round($kuantitas * $hpp);

                $outputRows[] = [
                    'uid' => (string) Str::uuid(),
                    'production_uid' => null, // diisi setelah production di-create
                    'product_uid' => $product->uid,
                    'kuantitas' => $kuantitas,
                    'hpp_satuan' => $hpp,
                    'subtotal_hpp' => $subtotalHpp,
                    'update_harga_jual' => $item['update_harga_jual'] ?? false,
                    'harga_jual_lama' => (int) ($rec->harga_jual ?? 0),
                    'harga_jual_baru' => $item['harga_jual_baru'] ?? null,
                    'margin_baru' => $item['margin_baru'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                $stockOutputs[] = ['product' => $product, 'rec' => $rec, 'kuantitas' => $kuantitas, 'data' => $outputRows[array_key_last($outputRows)]];
            }

            // 3) Buat record production.
            $production = Production::create([
                'store_uid' => $storeUid,
                'nomor_produksi' => $this->generateNomorProduksi(),
                'tanggal' => $validated['tanggal'] ?? now()->toDateString(),
                'total_biaya_bahan' => $totalBiayaBahan,
                'total_qty_output' => $totalQtyOutput,
                'catatan' => $validated['catatan'] ?? null,
                'status' => 'completed',
                'created_by_user' => $request->user()->uid,
            ]);

            // Isi FK production_uid untuk material & output rows.
            foreach ($materialRows as &$r) {
                $r['production_uid'] = $production->uid;
            }
            unset($r);
            foreach ($outputRows as &$r) {
                $r['production_uid'] = $production->uid;
            }
            unset($r);

            $production->materials()->insert($materialRows);
            $production->outputs()->insert($outputRows);

            // 4) Mutasi stok bahan baku (production_out).
            $now = now();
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
                    'user_uid' => $request->user()->uid,
                ]);
            }

            // 5) Mutasi stok barang jadi (production_in) + update HPP/harga jual.
            foreach ($stockOutputs as $o) {
                $rec = $o['rec'];
                $data = $o['data'];
                $stokSebelum = (float) $rec->stok;
                $stokSesudah = $stokSebelum + $o['kuantitas'];

                // Moving weighted average HPP.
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
                            $rec->harga_jual = 0; // force Product observer recalculation
                        }
                    }
                }

                // Tag price log source so ProductObserver logs the change.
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
                    'user_uid' => $request->user()->uid,
                ]);
            }

            // 6) Posting GL (balanced, value = total_biaya_bahan).
            app(LedgerPostingService::class)->postProduction($production);

            return $production->load('materials.product', 'outputs.product', 'user');
        });

        ActivityLog::log(
            'create_production',
            "Produksi '{$production->nomor_produksi}' selesai.",
            $production,
            ['new' => $production->toArray()]
        );

        return response()->json([
            'data' => $production,
            'message' => 'Produksi berhasil dibuat.',
            'status' => 'success',
        ], 201);
    }

    /**
     * Rekomendasi HPP satuan untuk satu output.
     * - Bobot HPP lama tersedia (> total bobot > 0): alokasikan proporsional.
     * - Jika tidak punya bobot (produk baru, harga beli 0): bagi rata.
     */
    private function recommendHpp(int $totalBiayaBahan, float $qty, float $weight, float $weightSum, float $totalQty): int
    {
        if ($qty <= 0) {
            return 0;
        }
        if ($weightSum > 0 && $weight > 0) {
            return (int) round(($weight / $weightSum) * $totalBiayaBahan / $qty);
        }
        if ($totalQty > 0) {
            return (int) round($totalBiayaBahan / $totalQty);
        }

        return 0;
    }

    private function generateNomorProduksi(): string
    {
        do {
            $number = 'PRD-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4));
        } while (Production::withoutGlobalScopes()->where('nomor_produksi', $number)->exists());

        return $number;
    }
}
