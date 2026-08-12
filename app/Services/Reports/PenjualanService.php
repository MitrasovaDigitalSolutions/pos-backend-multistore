<?php

namespace App\Services\Reports;

use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PenjualanService
{
    public function getPenjualanData(Request $request, bool $paginate = false): array
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        $query = Sale::where('status', 'completed')
            ->whereDate('created_at', '>=', $from->toDateString())
            ->whereDate('created_at', '<=', $to->toDateString());

        $totalOriginal = (int) (clone $query)->sum('total');

        $includeItems = filter_var($request->input('include_items', true), FILTER_VALIDATE_BOOLEAN);

        $eagerLoads = ['user'];
        if ($includeItems) {
            $eagerLoads[] = 'items.product';
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['created_at', 'total', 'nomor_transaksi'];
        if (!in_array($sortBy, $allowedSort)) {
            $sortBy = 'created_at';
        }

        $query->orderBy($sortBy, $sortOrder)->orderBy('uid', $sortOrder);

        if ($paginate) {
            $perPage = (int) $request->input('per_page', 15);
            $sales = $query->with($eagerLoads)
                ->paginate($perPage);
        } else {
            $sales = $query->with($eagerLoads)
                ->get();
        }

        return [
            'from' => $from,
            'to' => $to,
            'sales' => $sales,
            'totalAmount' => $totalOriginal,
            'includeItems' => $includeItems,
        ];
    }

    public function penjualan(Request $request): JsonResponse
    {
        $paginate = $request->has('per_page');
        $data = $this->getPenjualanData($request, $paginate);

        $collection = $paginate ? $data['sales']->getCollection() : $data['sales'];

        $formattedSales = $collection->map(function ($row, $index) use ($data, $paginate) {
            $offset = 0;
            if ($paginate && $data['sales'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
                $offset = ($data['sales']->currentPage() - 1) * $data['sales']->perPage();
            }

            $formattedRow = [
                'no' => $offset + $index + 1,
                'tanggal' => $row->created_at->format('d/m/Y'),
                'tanggal_raw' => $row->created_at->toDateString(),
                'no_faktur' => $row->nomor_transaksi,
                'operator' => $row->user->name ?? '-',
                'jumlah' => (int) $row->total,
            ];

            if ($data['includeItems']) {
                $formattedRow['daftar_barang'] = $row->items->map(function ($item) {
                    return [
                        'nama_barang' => $item->nama_produk ?? ($item->product->nama ?? 'Produk Dihapus'),
                        'satuan' => 'PCS',
                        'qty' => (float) $item->kuantitas,
                        'harga_jual' => (int) $item->harga_satuan,
                        'subtotal' => (int) ($item->subtotal - $item->diskon_item),
                    ];
                })->all();
            }

            return $formattedRow;
        });

        if ($paginate && $data['sales'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
            $paginationWrapper = [
                'data' => $formattedSales->all(),
                'meta' => [
                    'current_page' => $data['sales']->currentPage(),
                    'last_page' => $data['sales']->lastPage(),
                    'per_page' => $data['sales']->perPage(),
                    'total' => $data['sales']->total(),
                ]
            ];
            $salesOutput = $paginationWrapper;
        } else {
            $salesOutput = $formattedSales;
        }

        return response()->json([
            'data' => [
                'from' => $data['from']->toDateString(),
                'to' => $data['to']->toDateString(),
                'sales' => $salesOutput,
                'total_amount' => $data['totalAmount'],
                'include_items' => $data['includeItems'],
            ],
            'message' => 'Data penjualan berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
