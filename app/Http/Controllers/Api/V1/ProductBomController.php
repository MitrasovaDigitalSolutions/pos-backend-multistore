<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBom;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductBomController extends Controller
{
    public function index(string $product_uid): JsonResponse
    {
        $product = Product::with(['boms.materialProduct', 'boms.componentType'])->find($product_uid);

        if (! $product) {
            return $this->responseError('Produk tidak ditemukan.', 404);
        }

        return $this->responseSuccess([
            'product_uid' => $product->uid,
            'product_nama' => $product->nama,
            'is_raw_material' => (bool) $product->is_raw_material,
            'boms' => $product->boms,
        ], 'Daftar BOM produk berhasil dimuat.');
    }

    public function store(string $product_uid, Request $request): JsonResponse
    {
        $product = Product::find($product_uid);
        if (! $product) {
            return $this->responseError('Produk tidak ditemukan.', 404);
        }

        if ($product->is_raw_material) {
            throw ValidationException::withMessages([
                'product_uid' => ['Bahan baku tidak dapat memiliki Bill of Materials (BOM).'],
            ]);
        }

        $validated = $request->validate([
            'boms' => ['required', 'array'],
            'boms.*.material_product_uid' => ['required', 'string', 'exists:products,uid'],
            'boms.*.component_type_uid' => ['nullable', 'string', 'exists:bom_component_types,uid'],
            'boms.*.kuantitas_standar' => ['required', 'numeric', 'gt:0'],
            'boms.*.tipe_komponen' => ['nullable', 'string', 'max:50'],
            'boms.*.toleransi_waste_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'boms.*.catatan' => ['nullable', 'string', 'max:255'],
        ]);

        $materialUids = collect($validated['boms'])->pluck('material_product_uid')->all();
        if (count($materialUids) !== count(array_unique($materialUids))) {
            throw ValidationException::withMessages([
                'boms' => ['Terdapat duplikasi bahan baku di dalam daftar BOM.'],
            ]);
        }

        $materials = Product::whereIn('uid', $materialUids)->get()->keyBy('uid');
        foreach ($validated['boms'] as $idx => $item) {
            $mat = $materials->get($item['material_product_uid']);
            if (! $mat || ! $mat->is_raw_material) {
                throw ValidationException::withMessages([
                    "boms.{$idx}.material_product_uid" => ["Produk '{$mat?->nama}' bukan bahan baku."],
                ]);
            }
        }

        DB::transaction(function () use ($product, $validated) {
            $product->boms()->delete();

            $insertData = [];
            foreach ($validated['boms'] as $item) {
                $insertData[] = [
                    'uid' => (string) \Illuminate\Support\Str::uuid(),
                    'product_uid' => $product->uid,
                    'material_product_uid' => $item['material_product_uid'],
                    'component_type_uid' => $item['component_type_uid'] ?? null,
                    'kuantitas_standar' => (float) $item['kuantitas_standar'],
                    'tipe_komponen' => $item['tipe_komponen'] ?? 'kain_utama',
                    'toleransi_waste_pct' => (float) ($item['toleransi_waste_pct'] ?? 0),
                    'catatan' => $item['catatan'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            ProductBom::insert($insertData);
        });

        $product->load(['boms.materialProduct', 'boms.componentType']);

        return $this->responseSuccess([
            'product_uid' => $product->uid,
            'product_nama' => $product->nama,
            'boms' => $product->boms,
        ], 'Bill of Materials (BOM) berhasil disimpan.');
    }

    public function destroy(string $product_uid, string $bom_uid): JsonResponse
    {
        $bom = ProductBom::where('product_uid', $product_uid)
            ->where('uid', $bom_uid)
            ->first();

        if (! $bom) {
            return $this->responseError('Item BOM tidak ditemukan.', 404);
        }

        $bom->delete();

        return $this->responseSuccess(null, 'Item BOM berhasil dihapus.');
    }

    public function copy(string $product_uid, Request $request): JsonResponse
    {
        $targetProduct = Product::find($product_uid);
        if (! $targetProduct) {
            return $this->responseError('Produk tujuan tidak ditemukan.', 404);
        }

        if ($targetProduct->is_raw_material) {
            throw ValidationException::withMessages([
                'product_uid' => ['Bahan baku tidak dapat memiliki Bill of Materials (BOM).'],
            ]);
        }

        $validated = $request->validate([
            'source_product_uid' => ['required', 'string', 'exists:products,uid'],
            'ratio' => ['nullable', 'numeric', 'gt:0'],
        ]);

        $sourceProduct = Product::with('boms')->find($validated['source_product_uid']);
        if (! $sourceProduct || $sourceProduct->boms->isEmpty()) {
            throw ValidationException::withMessages([
                'source_product_uid' => ['Produk sumber tidak memiliki BOM untuk disalin.'],
            ]);
        }

        $ratio = (float) ($validated['ratio'] ?? 1.0);

        DB::transaction(function () use ($targetProduct, $sourceProduct, $ratio) {
            $targetProduct->boms()->delete();

            $insertData = [];
            foreach ($sourceProduct->boms as $bom) {
                $insertData[] = [
                    'uid' => (string) \Illuminate\Support\Str::uuid(),
                    'product_uid' => $targetProduct->uid,
                    'material_product_uid' => $bom->material_product_uid,
                    'component_type_uid' => $bom->component_type_uid,
                    'kuantitas_standar' => round((float) $bom->kuantitas_standar * $ratio, 4),
                    'tipe_komponen' => $bom->tipe_komponen,
                    'toleransi_waste_pct' => (float) $bom->toleransi_waste_pct,
                    'catatan' => $bom->catatan ? "Salinan dari {$sourceProduct->nama} (Rasio {$ratio}x): " . $bom->catatan : "Salinan dari {$sourceProduct->nama}",
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            ProductBom::insert($insertData);
        });

        $targetProduct->load(['boms.materialProduct', 'boms.componentType']);

        return $this->responseSuccess([
            'product_uid' => $targetProduct->uid,
            'product_nama' => $targetProduct->nama,
            'boms' => $targetProduct->boms,
        ], "BOM berhasil disalin dari '{$sourceProduct->nama}'.");
    }
}
