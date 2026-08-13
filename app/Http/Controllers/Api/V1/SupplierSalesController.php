<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\SupplierSale;
use App\Models\SupplierSaleItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SupplierSalesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SupplierSale::query()->with(['supplier', 'items.product']);

        if ($request->filled('search')) {
            $search = $request->string('search');
            $query->where(function ($q) use ($search) {
                $q->where('nama', 'ilike', "%{$search}%")
                    ->orWhereHas('supplier', fn ($s) => $s->where('nama', 'ilike', "%{$search}%"));
            });
        }

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->string('supplier_uid'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $sortBy = $request->input('sort_by', 'nama');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['nama', 'created_at'];

        if (in_array($sortBy, $allowedSort)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('nama', 'asc');
        }

        $sales = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($sales);
    }

    public function all(): JsonResponse
    {
        $sales = SupplierSale::with(['supplier', 'items.product'])->orderBy('nama', 'asc')->get();

        return $this->responseSuccess($sales, 'List all supplier sales fetched.');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'supplier_uid' => 'required|string|exists:suppliers,uid',
            'nama' => 'required|string|max:255',
            'keterangan' => 'nullable|string',
            'status' => 'sometimes|string|in:active,inactive',
        ]);

        $sale = SupplierSale::create([
            'supplier_uid' => $validated['supplier_uid'],
            'nama' => $validated['nama'],
            'keterangan' => $validated['keterangan'] ?? null,
            'status' => $validated['status'] ?? 'active',
        ]);

        ActivityLog::log(
            'create_supplier_sale',
            "Katalog Sales Supplier '{$sale->nama}' dibuat.",
            $sale,
            ['new' => $sale->toArray()]
        );

        return $this->responseSuccess($sale->load('supplier', 'items.product'), 'Katalog berhasil dibuat.', 201);
    }

    public function show(string $supplier_sales_uid): JsonResponse
    {
        $sale = SupplierSale::with(['supplier', 'items.product'])->find($supplier_sales_uid);

        if (! $sale) {
            return response()->json(['message' => 'Katalog tidak ditemukan.'], 404);
        }

        return $this->responseSuccess($sale, 'Detail katalog fetched.');
    }

    public function update(Request $request, string $supplier_sales_uid): JsonResponse
    {
        $sale = SupplierSale::find($supplier_sales_uid);

        if (! $sale) {
            return response()->json(['message' => 'Katalog tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'supplier_uid' => 'sometimes|string|exists:suppliers,uid',
            'nama' => 'sometimes|string|max:255',
            'keterangan' => 'nullable|string',
            'status' => 'sometimes|string|in:active,inactive',
        ]);

        $sale->update($validated);

        ActivityLog::log(
            'update_supplier_sale',
            "Katalog Sales Supplier '{$sale->nama}' diperbarui.",
            $sale,
            ['new' => $sale->getChanges()]
        );

        return $this->responseSuccess($sale->load('supplier', 'items.product'), 'Katalog berhasil diperbarui.');
    }

    public function destroy(string $supplier_sales_uid): JsonResponse
    {
        $sale = SupplierSale::find($supplier_sales_uid);

        if (! $sale) {
            return response()->json(['message' => 'Katalog tidak ditemukan.'], 404);
        }

        $oldData = $sale->toArray();
        $nama = $sale->nama;

        $sale->delete();

        ActivityLog::log(
            'delete_supplier_sale',
            "Katalog Sales Supplier '{$nama}' dihapus.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Katalog berhasil dihapus.');
    }

    /** Tambah/update satu item katalog (harga_estimasi default product.harga_beli). */
    public function addItem(Request $request, string $supplier_sales_uid): JsonResponse
    {
        $sale = SupplierSale::find($supplier_sales_uid);

        if (! $sale) {
            return response()->json(['message' => 'Katalog tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'product_uid' => 'required|string|exists:products,uid',
            'harga_estimasi' => 'nullable|integer|min:0',
        ]);

        $product = Product::find($validated['product_uid']);

        $item = SupplierSaleItem::updateOrCreate(
            ['supplier_sales_uid' => $sale->uid, 'product_uid' => $product->uid],
            ['harga_estimasi' => $validated['harga_estimasi'] ?? (int) $product->harga_beli]
        );

        ActivityLog::log(
            'add_supplier_sale_item',
            "Produk '{$product->nama}' ditambahkan ke katalog '{$sale->nama}'.",
            $item,
            ['new' => $item->toArray()]
        );

        return $this->responseSuccess($item->load('product'), 'Produk ditambahkan ke katalog.');
    }

    /** Hapus satu item katalog. */
    public function removeItem(string $supplier_sales_uid, string $product_uid): JsonResponse
    {
        $sale = SupplierSale::find($supplier_sales_uid);

        if (! $sale) {
            return response()->json(['message' => 'Katalog tidak ditemukan.'], 404);
        }

        $item = SupplierSaleItem::where('supplier_sales_uid', $sale->uid)
            ->where('product_uid', $product_uid)
            ->first();

        if (! $item) {
            return response()->json(['message' => 'Produk tidak ada di katalog.'], 404);
        }

        $item->delete();

        ActivityLog::log(
            'remove_supplier_sale_item',
            "Produk '{$item->product_uid}' dihapus dari katalog '{$sale->nama}'.",
            $sale
        );

        return $this->responseSuccess(null, 'Produk dihapus dari katalog.');
    }

    /** Perbarui harga estimasi item katalog. */
    public function updateItem(Request $request, string $supplier_sales_uid, string $product_uid): JsonResponse
    {
        $sale = SupplierSale::find($supplier_sales_uid);

        if (! $sale) {
            return response()->json(['message' => 'Katalog tidak ditemukan.'], 404);
        }

        $item = SupplierSaleItem::where('supplier_sales_uid', $sale->uid)
            ->where('product_uid', $product_uid)
            ->first();

        if (! $item) {
            throw ValidationException::withMessages([
                'product_uid' => ['Produk tidak ada di katalog.'],
            ]);
        }

        $validated = $request->validate([
            'harga_estimasi' => 'required|integer|min:0',
        ]);

        $item->update(['harga_estimasi' => $validated['harga_estimasi']]);

        ActivityLog::log(
            'update_supplier_sale_item',
            "Harga estimasi produk '{$item->product_uid}' di katalog '{$sale->nama}' diperbarui.",
            $item,
            ['new' => $item->getChanges()]
        );

        return $this->responseSuccess($item->load('product'), 'Harga estimasi diperbarui.');
    }
}
