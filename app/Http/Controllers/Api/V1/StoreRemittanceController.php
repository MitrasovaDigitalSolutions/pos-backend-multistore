<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\StoreRemittance;
use App\Services\StoreRemittanceService;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StoreRemittanceController extends Controller
{
    public function __construct(
        protected StoreRemittanceService $service
    ) {}

    public function unsettled(): JsonResponse
    {
        $storeUid = StoreContext::uid();
        if (! $storeUid) {
            abort(400, 'Konteks toko (X-Store-UID) wajib disertakan.');
        }

        $data = $this->service->getUnsettled($storeUid);

        return $this->responseSuccess($data, 'Ringkasan unsettled remittance berhasil diambil.');
    }

    public function unsettledItems(Request $request): JsonResponse
    {
        $storeUid = StoreContext::uid();
        if (! $storeUid) {
            abort(400, 'Konteks toko (X-Store-UID) wajib disertakan.');
        }

        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'search' => ['nullable', 'string', 'max:100'],
            'all' => ['nullable', 'boolean'],
        ]);

        $data = $this->service->getUnsettledItems($storeUid, $validated);

        if ($data instanceof \Illuminate\Pagination\LengthAwarePaginator) {
            return $this->responsePaginated($data);
        }

        return $this->responseSuccess($data, 'Daftar unsettled items berhasil diambil.');
    }

    public function consignmentStock(Request $request): JsonResponse
    {
        $store = StoreContext::current();
        $isCentral = (bool) ($store?->is_central ?? false);
        $storeUid = StoreContext::uid() ?? '';

        $validated = $request->validate([
            'store_uid' => ['nullable', 'string', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
            'search' => ['nullable', 'string', 'max:100'],
            'all' => ['nullable', 'boolean'],
        ]);

        $data = $this->service->getConsignmentStock($storeUid, $isCentral, $validated);

        if ($data instanceof \Illuminate\Pagination\LengthAwarePaginator) {
            return $this->responsePaginated($data);
        }

        return $this->responseSuccess($data, 'Daftar stok konsinyasi internal berhasil diambil.');
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,verified,rejected'],
            'store_uid' => ['nullable', 'string', 'uuid'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $store = StoreContext::current();
        $isCentral = (bool) ($store?->is_central ?? false);
        $storeUid = StoreContext::uid() ?? '';

        $data = $this->service->index($validated, $storeUid, $isCentral);

        return $this->responsePaginated($data);
    }

    public function show(string $uid): JsonResponse
    {
        $remittance = $this->service->show($uid);

        return $this->responseSuccess($remittance, 'Detail setoran toko berhasil diambil.');
    }

    public function store(Request $request): JsonResponse
    {
        // Normalisasi sale_item_uids jika dikirim sebagai string (comma-separated atau JSON string)
        if ($request->has('sale_item_uids') && is_string($request->input('sale_item_uids'))) {
            $raw = trim($request->input('sale_item_uids'));
            if ($raw === '') {
                $request->merge(['sale_item_uids' => null]);
            } elseif (str_starts_with($raw, '[') && str_ends_with($raw, ']')) {
                $decoded = json_decode($raw, true);
                $request->merge(['sale_item_uids' => is_array($decoded) ? $decoded : []]);
            } else {
                $items = array_values(array_filter(array_map('trim', explode(',', $raw))));
                $request->merge(['sale_item_uids' => $items]);
            }
        }

        $validated = $request->validate([
            'sale_item_uids' => ['nullable', 'array', 'min:1'],
            'sale_item_uids.*' => ['required', 'string', 'uuid'],
            'cash_account_source_uid' => ['nullable', 'string', 'uuid'],
            'cash_account_dest_uid' => ['nullable', 'string', 'uuid'],
            'nominal_disetor' => ['nullable', 'numeric', 'min:1'],
            'bukti_transfer' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $storeUid = StoreContext::uid();
        if (! $storeUid) {
            abort(400, 'Konteks toko (X-Store-UID) wajib disertakan.');
        }

        $remittance = $this->service->create(
            $validated,
            $request->file('bukti_transfer'),
            Auth::id() ?? '',
            $storeUid
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Pengajuan setoran toko berhasil dibuat.',
            'data' => $remittance,
        ], 201);
    }

    public function verify(StoreRemittance $remittance): JsonResponse
    {
        $currentStore = StoreContext::current();
        if (! $currentStore || ! $currentStore->is_central) {
            abort(403, 'Hanya Toko Pusat yang dapat memverifikasi setoran cabang.');
        }

        $verified = $this->service->verify($remittance, Auth::id() ?? '');

        return $this->responseSuccess($verified, 'Setoran toko berhasil diverifikasi.');
    }

    public function reject(Request $request, StoreRemittance $remittance): JsonResponse
    {
        $currentStore = StoreContext::current();
        if (! $currentStore || ! $currentStore->is_central) {
            abort(403, 'Hanya Toko Pusat yang dapat menolak setoran cabang.');
        }

        $validated = $request->validate([
            'alasan' => ['required', 'string', 'max:500'],
        ]);

        $rejected = $this->service->reject($remittance, $validated['alasan'], Auth::id() ?? '');

        return $this->responseSuccess($rejected, 'Setoran toko berhasil ditolak.');
    }
}
