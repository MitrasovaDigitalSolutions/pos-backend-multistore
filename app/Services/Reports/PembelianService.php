<?php

namespace App\Services\Reports;

use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnSettlement;
use App\Models\StockReceiving;
use App\Models\SupplierPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PembelianService
{
    public function getPembelianData(Request $request, bool $paginate = false): array
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        $query = StockReceiving::where('status', 'completed')
            ->whereDate('tanggal_terima', '>=', $from->toDateString())
            ->whereDate('tanggal_terima', '<=', $to->toDateString());

        // Optimize aggregate sum calculations by plucking IDs to avoid model instances loading
        $receivingIds = (clone $query)->pluck('uid');

        $totalOriginal = (int) (clone $query)->sum('nilai_faktur');
        $totalRetur = 0;
        $totalPaid = 0;
        $totalRefunds = 0;

        if (!$receivingIds->isEmpty()) {
            $totalRetur = (int) PurchaseReturn::where('status', 'completed')
                ->whereIn('stock_receiving_uid', $receivingIds)
                ->sum('total_nominal');

            $totalPaid = (int) SupplierPayment::where('status', '!=', 'void')
                ->whereIn('stock_receiving_uid', $receivingIds)
                ->sum('jumlah_bayar');

            $totalRefunds = (int) PurchaseReturnSettlement::where('status', '!=', 'void')
                ->where('resolution_type', 'refund')
                ->whereHas('purchaseReturn', function ($q) use ($receivingIds) {
                    $q->whereIn('stock_receiving_uid', $receivingIds);
                })
                ->sum('amount');
        }

        $totalNet = $totalOriginal - $totalRetur;
        $totalHutang = max(0, $totalOriginal - $totalRetur - $totalPaid + $totalRefunds);

        $includeItems = filter_var($request->input('include_items', true), FILTER_VALIDATE_BOOLEAN);
        $includePayments = filter_var($request->input('include_payments', true), FILTER_VALIDATE_BOOLEAN);

        // Define eager load relationships conditionally
        $eagerLoads = ['user', 'supplier_relationship'];
        if ($includeItems) {
            $eagerLoads[] = 'items.product';
        }
        if ($includePayments) {
            $eagerLoads['purchaseReturns'] = fn($q) => $q->where('status', 'completed')->with([
                'items.product',
                'settlements' => fn($sq) => $sq->where('status', '!=', 'void')->with('cashAccount')
            ]);
            $eagerLoads['payments'] = fn($q) => $q->where('status', '!=', 'void')->with('cashAccount');
            $eagerLoads['creditSettlements'] = fn($q) => $q->where('status', '!=', 'void')->with('purchaseReturn');
        }

        $sortBy = $request->input('sort_by', 'tanggal_terima');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['tanggal_terima', 'nilai_faktur', 'nomor_penerimaan'];
        if (!in_array($sortBy, $allowedSort)) {
            $sortBy = 'tanggal_terima';
        }

        $query->orderBy($sortBy, $sortOrder)->orderBy('uid', $sortOrder);

        if ($paginate) {
            $perPage = (int) $request->input('per_page', 15);
            $receivings = $query->with($eagerLoads)
                ->paginate($perPage);
        } else {
            $receivings = $query->with($eagerLoads)
                ->get();
        }

        return [
            'from' => $from,
            'to' => $to,
            'receivings' => $receivings,
            'totalAmount' => $totalOriginal,
            'totalRetur' => $totalRetur,
            'totalNet' => $totalNet,
            'totalHutang' => $totalHutang,
            'includeItems' => $includeItems,
            'includePayments' => $includePayments,
        ];
    }

    public function pembelian(Request $request): JsonResponse
    {
        $paginate = $request->has('per_page');
        $data = $this->getPembelianData($request, $paginate);

        $collection = $paginate ? $data['receivings']->getCollection() : $data['receivings'];

        $formattedReceivings = $collection->map(function ($row, $index) use ($data, $paginate) {
            $rowReturned = (int) $row->purchaseReturns->sum('total_nominal');
            $rowNet = (int) ($row->nilai_faktur - $rowReturned);
            $rowHutang = (int) $row->sisa_hutang;

            $offset = 0;
            if ($paginate && $data['receivings'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
                $offset = ($data['receivings']->currentPage() - 1) * $data['receivings']->perPage();
            }

            $formattedRow = [
                'no' => $offset + $index + 1,
                'tanggal' => $row->tanggal_terima->format('d/m/Y'),
                'tanggal_raw' => $row->tanggal_terima->toDateString(),
                'no_faktur' => $row->nomor_faktur ?? $row->nomor_penerimaan,
                'supplier' => $row->supplier ?: ($row->supplier_relationship->nama ?? '-'),
                'operator' => $row->user->name ?? '-',
                'pembayaran' => $row->status_pembayaran === 'paid' ? 'LUNAS' : 'TEMPO',
                'jumlah' => (int) $row->nilai_faktur,
                'retur' => $rowReturned,
                'total_net' => $rowNet,
                'hutang' => $rowHutang,
            ];

            if ($data['includeItems']) {
                $returnedQuantities = [];
                foreach ($row->purchaseReturns as $ret) {
                    foreach ($ret->items as $retItem) {
                        $returnedQuantities[$retItem->product_uid] = ($returnedQuantities[$retItem->product_uid] ?? 0) + $retItem->kuantitas;
                    }
                }

                $formattedRow['daftar_barang'] = $row->items->map(function ($item) use ($returnedQuantities) {
                    $retQty = $returnedQuantities[$item->product_uid] ?? 0;
                    $netQty = max(0, $item->kuantitas - $retQty);
                    return [
                        'nama_barang' => $item->product->nama ?? 'Produk Dihapus',
                        'satuan' => 'PCS',
                        'qty_beli' => (float) $item->kuantitas,
                        'qty_retur' => (float) $retQty,
                        'net_qty' => (float) $netQty,
                        'harga_beli' => (int) $item->harga_beli,
                        'subtotal_net' => (int) ($netQty * $item->harga_beli),
                    ];
                })->all();
            }

            if ($data['includePayments']) {
                $refundSettlements = [];
                foreach ($row->purchaseReturns as $ret) {
                    foreach ($ret->settlements as $settlement) {
                        if ($settlement->resolution_type === 'refund') {
                            $refundSettlements[] = $settlement;
                        }
                    }
                }

                $history = [];
                foreach ($row->payments as $payment) {
                    $history[] = [
                        'tanggal' => $payment->tanggal_bayar->format('d/m/Y'),
                        'no_pembayaran_ref' => $payment->nomor_pembayaran,
                        'metode_akun' => strtoupper($payment->metode_pembayaran) . ($payment->cashAccount ? ' (' . $payment->cashAccount->nama . ')' : ''),
                        'keterangan' => $payment->catatan ?? 'Pembayaran Supplier',
                        'jumlah_bayar' => (int) $payment->jumlah_bayar,
                    ];
                }
                foreach ($row->creditSettlements as $settlement) {
                    $history[] = [
                        'tanggal' => $settlement->created_at->format('d/m/Y'),
                        'no_pembayaran_ref' => $settlement->nomor_transaksi ?? '-',
                        'metode_akun' => 'POTONG RETUR',
                        'keterangan' => 'Penyelesaian Retur: ' . ($settlement->purchaseReturn->nomor_retur ?? '-'),
                        'jumlah_bayar' => (int) $settlement->amount,
                    ];
                }
                foreach ($refundSettlements as $settlement) {
                    $history[] = [
                        'tanggal' => $settlement->created_at->format('d/m/Y'),
                        'no_pembayaran_ref' => $settlement->nomor_transaksi ?? '-',
                        'metode_akun' => 'REFUND' . ($settlement->cashAccount ? ' (' . $settlement->cashAccount->nama . ')' : ''),
                        'keterangan' => 'Pengembalian Uang (Retur: ' . ($settlement->purchaseReturn->nomor_retur ?? '-') . ')',
                        'jumlah_bayar' => -(int) $settlement->amount,
                    ];
                }

                $totalPaid = (int) $row->payments->sum('jumlah_bayar');
                $totalCredits = (int) $row->creditSettlements->sum('amount');
                $totalGrossPaid = $totalPaid + $totalCredits;
                $totalRefunds = (int) collect($refundSettlements)->sum('amount');
                $totalNetPaid = $totalGrossPaid - $totalRefunds;
                $sisaHutang = (int) $row->sisa_hutang;

                $formattedRow['riwayat_pembayaran'] = [
                    'history' => $history,
                    'total_dibayar_kotor' => $totalGrossPaid,
                    'pengembalian_dana_refund' => -$totalRefunds,
                    'total_dibayar_bersih' => $totalNetPaid,
                    'sisa_hutang' => $sisaHutang,
                ];
            }

            return $formattedRow;
        });

        if ($paginate && $data['receivings'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
            $receivingsOutput = [
                'data' => $formattedReceivings->all(),
                'meta' => [
                    'current_page' => $data['receivings']->currentPage(),
                    'last_page' => $data['receivings']->lastPage(),
                    'per_page' => $data['receivings']->perPage(),
                    'total' => $data['receivings']->total(),
                ]
            ];
        } else {
            $receivingsOutput = $formattedReceivings;
        }

        return response()->json([
            'data' => [
                'from' => $data['from']->toDateString(),
                'to' => $data['to']->toDateString(),
                'receivings' => $receivingsOutput,
                'total_amount' => $data['totalAmount'],
                'total_retur' => $data['totalRetur'],
                'total_net' => $data['totalNet'],
                'total_hutang' => $data['totalHutang'],
                'include_items' => $data['includeItems'],
                'include_payments' => $data['includePayments'],
            ],
            'message' => 'Data pembelian berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
