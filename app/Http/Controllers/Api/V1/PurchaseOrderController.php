<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PurchaseOrderBulkRequest;
use App\Http\Requests\PurchaseOrderRequest;
use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\PurchaseOrder;
use App\Models\StockReceiving;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = PurchaseOrder::query()->with(['user', 'supplier']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->input('supplier_uid'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('tanggal_po', '>=', $request->string('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('tanggal_po', '<=', $request->string('end_date'));
        }

        $search = $request->input('search') ?? $request->input('q');
        if (! empty($search)) {
            $keyword = (string) $search;
            $query->where(function ($q) use ($keyword) {
                $q->where('nomor_po', 'ilike', "%{$keyword}%")
                    ->orWhere('supplier_name', 'ilike', "%{$keyword}%")
                    ->orWhereHas('supplier', function ($supQuery) use ($keyword) {
                        $supQuery->where('nama', 'ilike', "%{$keyword}%");
                    });
            });
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSortColumns = ['created_at', 'nomor_po', 'tanggal_po', 'nilai_estimasi'];

        if (in_array($sortBy, $allowedSortColumns)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        $pos = $query->paginate($request->integer('per_page', 15));

        return $this->responsePaginated($pos);
    }

    public function store(PurchaseOrderRequest $request): JsonResponse
    {
        abort_unless(
            AppSetting::isBranchActionAllowed(AppSetting::BRANCH_CAN_DIRECT_PURCHASE, false),
            403,
            'Pembelian langsung ke supplier luar dari toko cabang tidak diizinkan.'
        );

        $validated = $request->validated();

        $po = DB::transaction(function () use ($validated, $request) {
            $nomorPo = $this->generateNomorPo();

            $po = PurchaseOrder::create([
                'store_uid' => StoreContext::uid(),
                'nomor_po' => $nomorPo,
                'supplier_uid' => $validated['supplier_uid'] ?? null,
                'supplier_name' => $validated['supplier_name'] ?? null,
                'tanggal_po' => $validated['tanggal_po'],
                'status' => 'draft',
                'nilai_estimasi' => 0,
                'catatan' => $validated['catatan'] ?? null,
                'user_uid' => $request->user()->uid,
            ]);

            return $po->load(['items.product', 'user', 'supplier']);
        });

        ActivityLog::log(
            'create_purchase_order_draft',
            "Draft Purchase Order '{$po->nomor_po}' was created.",
            $po,
            ['new' => $po->toArray()]
        );

        return $this->responseSuccess($po, 'Draft Purchase Order berhasil disimpan.', 201);
    }

    public function bulkStore(PurchaseOrderBulkRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $po = DB::transaction(function () use ($validated, $request) {
            $nomorPo = $this->generateNomorPo();
            $nilaiEstimasi = 0;

            foreach ($validated['items'] as $itemData) {
                $nilaiEstimasi += $itemData['kuantitas'] * $itemData['harga_estimasi'];
            }

            $po = PurchaseOrder::create([
                'store_uid' => StoreContext::uid(),
                'nomor_po' => $nomorPo,
                'supplier_uid' => $validated['supplier_uid'] ?? null,
                'supplier_name' => $validated['supplier_name'] ?? null,
                'tanggal_po' => $validated['tanggal_po'],
                'status' => 'ordered',
                'nilai_estimasi' => $nilaiEstimasi,
                'catatan' => $validated['catatan'] ?? null,
                'user_uid' => $request->user()->uid,
            ]);

            $now = now();
            $rows = collect($validated['items'])->map(fn ($itemData) => [
                'uid' => (string) Str::uuid(),
                'store_uid' => StoreContext::uid(),
                'purchase_order_uid' => $po->uid,
                'product_uid' => $itemData['product_uid'],
                'kuantitas' => $itemData['kuantitas'],
                'kuantitas_diterima' => 0,
                'harga_estimasi' => $itemData['harga_estimasi'],
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            $po->items()->insert($rows);

            return $po->load(['items.product', 'user', 'supplier']);
        });

        ActivityLog::log(
            'bulk_create_purchase_order',
            "Purchase Order '{$po->nomor_po}' was bulk created.",
            $po,
            ['new' => $po->toArray()]
        );

        return $this->responseSuccess($po, 'Purchase Order berhasil disimpan.', 201);
    }

    public function show(string $purchase_order_uid): JsonResponse
    {
        $po = PurchaseOrder::with(['items.product', 'user', 'supplier'])->find($purchase_order_uid);

        if (! $po) {
            return response()->json(['message' => 'Purchase Order tidak ditemukan.'], 404);
        }

        $po->receivings_count = StockReceiving::where('purchase_order_uid', $purchase_order_uid)->count();

        foreach ($po->items as $item) {
            $item->sisa_belum_diterima = max(0, $item->kuantitas - $item->kuantitas_diterima);
        }

        return $this->responseSuccess($po, 'Detail Purchase Order.');
    }

    public function update(PurchaseOrderRequest $request, string $purchase_order_uid): JsonResponse
    {
        $po = PurchaseOrder::find($purchase_order_uid);

        if (! $po) {
            return response()->json(['message' => 'Purchase Order tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($po);

        if ($po->status !== 'draft') {
            return response()->json(['message' => 'Hanya Purchase Order dengan status draft yang dapat diubah.'], 422);
        }

        $validated = $request->validated();

        $updatedPo = DB::transaction(function () use ($validated, $po) {
            $po->update([
                'supplier_uid' => $validated['supplier_uid'] ?? $po->supplier_uid,
                'supplier_name' => $validated['supplier_name'] ?? $po->supplier_name,
                'tanggal_po' => $validated['tanggal_po'] ?? $po->tanggal_po,
                'catatan' => $validated['catatan'] ?? $po->catatan,
            ]);

            return $po->load(['items.product', 'user', 'supplier']);
        });

        ActivityLog::log(
            'update_purchase_order_draft',
            "Draft Purchase Order '{$po->nomor_po}' was updated.",
            $updatedPo,
            ['new' => $updatedPo->toArray()]
        );

        return $this->responseSuccess($updatedPo, 'Purchase Order berhasil diperbarui.');
    }

    public function updateItems(Request $request, string $purchase_order_uid): JsonResponse
    {
        $po = PurchaseOrder::find($purchase_order_uid);

        if (! $po) {
            return response()->json(['message' => 'Purchase Order tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($po);

        if ($po->status !== 'draft') {
            return response()->json(['message' => 'Hanya Purchase Order dengan status draft yang dapat diubah.'], 422);
        }

        $validated = $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_uid' => 'required|exists:products,uid',
            'items.*.kuantitas' => 'required|numeric|min:1',
            'items.*.harga_estimasi' => 'required|integer|min:0',
        ]);

        $updatedPo = DB::transaction(function () use ($validated, $po) {
            // Calculate estimated value
            $nilaiEstimasi = 0;
            foreach ($validated['items'] as $itemData) {
                $nilaiEstimasi += $itemData['kuantitas'] * $itemData['harga_estimasi'];
            }

            $po->update(['nilai_estimasi' => $nilaiEstimasi]);
            $po->items()->delete();

            $now = now();
            $rows = collect($validated['items'])->map(fn ($itemData) => [
                'uid' => (string) Str::uuid(),
                'store_uid' => StoreContext::uid(),
                'purchase_order_uid' => $po->uid,
                'product_uid' => $itemData['product_uid'],
                'kuantitas' => $itemData['kuantitas'],
                'kuantitas_diterima' => 0,
                'harga_estimasi' => $itemData['harga_estimasi'],
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
            $po->items()->insert($rows);

            return $po->load(['items.product', 'user', 'supplier']);
        });

        ActivityLog::log(
            'update_purchase_order_items',
            "Items for Purchase Order '{$po->nomor_po}' were updated.",
            $updatedPo,
            ['new' => $updatedPo->toArray()]
        );

        return $this->responseSuccess($updatedPo, 'Item Purchase Order berhasil diperbarui.');
    }

    public function destroy(string $purchase_order_uid): JsonResponse
    {
        $po = PurchaseOrder::find($purchase_order_uid);

        if (! $po) {
            return response()->json(['message' => 'Purchase Order tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($po);

        if ($po->status !== 'draft') {
            return response()->json(['message' => 'Hanya Purchase Order dengan status draft yang dapat dihapus.'], 422);
        }

        $nomorPo = $po->nomor_po;
        $oldData = $po->toArray();

        DB::transaction(function () use ($po) {
            $po->items()->delete();
            $po->delete();
        });

        ActivityLog::log(
            'delete_purchase_order_draft',
            "Draft Purchase Order '{$nomorPo}' was deleted.",
            null,
            ['old' => $oldData]
        );

        return $this->responseSuccess(null, 'Draft Purchase Order berhasil dihapus.');
    }

    public function finalize(string $purchase_order_uid): JsonResponse
    {
        $po = PurchaseOrder::find($purchase_order_uid);

        if (! $po) {
            return response()->json(['message' => 'Purchase Order tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($po);

        if ($po->status !== 'draft') {
            return response()->json(['message' => 'Hanya Purchase Order dengan status draft yang dapat difinalisasi.'], 422);
        }

        if ($po->items()->count() === 0) {
            return response()->json(['message' => 'Tidak dapat memfinalisasi Purchase Order tanpa item.'], 422);
        }

        $po->update(['status' => 'ordered']);

        ActivityLog::log(
            'finalize_purchase_order',
            "Purchase Order '{$po->nomor_po}' was finalized to 'ordered'.",
            $po,
            ['new' => $po->toArray()]
        );

        return $this->responseSuccess($po->load(['items.product', 'user', 'supplier']), 'Purchase Order berhasil difinalisasi.');
    }

    public function cancel(string $purchase_order_uid): JsonResponse
    {
        $po = PurchaseOrder::find($purchase_order_uid);

        if (! $po) {
            return response()->json(['message' => 'Purchase Order tidak ditemukan.'], 404);
        }

        StoreContext::assertOwns($po);

        if ($po->status === 'received') {
            return response()->json(['message' => 'Purchase Order yang sudah diterima tidak dapat dibatalkan.'], 422);
        }

        if ($po->status === 'cancelled') {
            return response()->json(['message' => 'Purchase Order sudah dibatalkan.'], 422);
        }

        $hasReceiving = StockReceiving::where('purchase_order_uid', $purchase_order_uid)->exists();
        if ($hasReceiving) {
            return response()->json(['message' => 'Tidak dapat membatalkan Purchase Order yang memiliki penerimaan terkait.'], 422);
        }

        $po->update(['status' => 'cancelled']);

        ActivityLog::log(
            'cancel_purchase_order',
            "Purchase Order '{$po->nomor_po}' was cancelled.",
            $po,
            ['new' => $po->toArray()]
        );

        return $this->responseSuccess($po->load(['items.product', 'user', 'supplier']), 'Purchase Order berhasil dibatalkan.');
    }

    public function outstanding(Request $request): JsonResponse
    {
        $query = PurchaseOrder::query()
            ->with(['supplier'])
            ->whereIn('status', ['ordered', 'partially_received']);

        if ($request->filled('supplier_uid')) {
            $query->where('supplier_uid', $request->input('supplier_uid'));
        }

        $pos = $query->latest()->get();

        return $this->responseSuccess($pos, 'Outstanding Purchase Orders.');
    }

    public function receivings(string $purchase_order_uid): JsonResponse
    {
        $po = PurchaseOrder::find($purchase_order_uid);
        if (! $po) {
            return response()->json(['message' => 'Purchase Order tidak ditemukan.'], 404);
        }

        $receivings = StockReceiving::with(['user', 'supplier_relationship'])
            ->where('purchase_order_uid', $purchase_order_uid)
            ->latest()
            ->get();

        return $this->responseSuccess($receivings, 'List penerimaan terkait Purchase Order.');
    }

    private function generateNomorPo(): string
    {
        do {
            $number = 'PO-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        } while (PurchaseOrder::withoutGlobalScopes()->where('nomor_po', $number)->exists());

        return $number;
    }
}
