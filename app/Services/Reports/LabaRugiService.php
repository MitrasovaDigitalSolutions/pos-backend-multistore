<?php

namespace App\Services\Reports;

use App\Models\Expense;
use App\Models\Sale;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LabaRugiService
{
    public function getLabaRugiData(Request $request): array
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();
        $interval = $request->input('interval', 'daily'); // daily, weekly, monthly

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            if ($interval === 'weekly') {
                $dateExpression = "date(created_at, 'weekday 0', '-6 days')";
            } elseif ($interval === 'monthly') {
                $dateExpression = "strftime('%Y-%m-01', created_at)";
            } else {
                $dateExpression = "date(created_at)";
            }
        } else {
            // postgresql
            if ($interval === 'weekly') {
                $dateExpression = "DATE(date_trunc('week', created_at))";
            } elseif ($interval === 'monthly') {
                $dateExpression = "DATE(date_trunc('month', created_at))";
            } else {
                $dateExpression = "DATE(created_at)";
            }
        }

        // 1. Grouped Sales
        $sales = Sale::where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->select(DB::raw("{$dateExpression} as date"))
            ->selectRaw('SUM(subtotal) as subtotal')
            ->selectRaw('SUM(diskon) as diskon')
            ->groupBy('date')
            ->get()
            ->map(function ($s) use ($dateExpression, $interval) {
                // Fetch COGS of transactions completed on this date block
                $salesCreatedDateExpression = str_replace('created_at', 'sales.created_at', $dateExpression);
                $cogsQuery = DB::table('sale_items')
                    ->join('sales', 'sale_items.sale_uid', '=', 'sales.uid')
                    ->where('sales.status', 'completed')
                    ->where(DB::raw($salesCreatedDateExpression), $s->date);

                // ponytail: scope COGS to the active store (sales Eloquent query is
                // already scoped via BelongsToStore, but this raw DB query is not).
                if ($storeUid = StoreContext::uid()) {
                    $cogsQuery->where('sales.store_uid', $storeUid);
                }

                $cogs = $cogsQuery
                    ->selectRaw('SUM(sale_items.harga_beli * sale_items.kuantitas) as total_cogs')
                    ->value('total_cogs') ?: 0;

                $carbonDate = \Carbon\Carbon::parse($s->date);
                if ($interval === 'weekly') {
                    $tanggalLabel = $carbonDate->format('d/m/Y') . ' s/d ' . $carbonDate->copy()->endOfWeek()->format('d/m/Y');
                    $noFaktur = 'W-' . $carbonDate->format('Y') . '-W' . $carbonDate->week;
                    $keterangan = 'PENJUALAN BARANG (MINGGUAN)';
                } elseif ($interval === 'monthly') {
                    $tanggalLabel = $carbonDate->translatedFormat('F Y');
                    $noFaktur = 'M-' . $carbonDate->format('Ym');
                    $keterangan = 'PENJUALAN BARANG (BULANAN)';
                } else {
                    $tanggalLabel = $carbonDate->format('d/m/Y');
                    $noFaktur = 'R43-' . $carbonDate->format('dmy') . '001';
                    $keterangan = 'PENJUALAN BARANG';
                }

                return [
                    'tanggal' => $tanggalLabel,
                    'date_raw' => $s->date,
                    'no_faktur' => $noFaktur,
                    'keterangan' => $keterangan,
                    'tipe' => 'sale',
                    'h_jual' => (int) $s->subtotal,
                    'hpp' => (int) $cogs,
                    'diskon' => (int) $s->diskon,
                    'laba_rugi' => (int) $s->subtotal - (int) $s->diskon - (int) $cogs,
                ];
            });

        // 2. Grouped Expenses
        $expenseDateExpression = str_replace('created_at', 'tanggal', $dateExpression);
        $expenses = Expense::whereDate('tanggal', '>=', $from->toDateString())
            ->whereDate('tanggal', '<=', $to->toDateString())
            ->select(DB::raw("{$expenseDateExpression} as date"))
            ->selectRaw('SUM(amount) as total_amount')
            ->groupBy('date')
            ->get()
            ->map(function ($e) use ($interval) {
                $dateStr = \Carbon\Carbon::parse($e->date)->toDateString();
                $carbonDate = \Carbon\Carbon::parse($e->date);

                if ($interval === 'weekly') {
                    $tanggalLabel = $carbonDate->format('d/m/Y') . ' s/d ' . $carbonDate->copy()->endOfWeek()->format('d/m/Y');
                    $noFaktur = 'W-EXP-' . $carbonDate->format('Y') . '-W' . $carbonDate->week;
                    $keterangan = 'PENGELUARAN / BIAYA (MINGGUAN)';
                } elseif ($interval === 'monthly') {
                    $tanggalLabel = $carbonDate->translatedFormat('F Y');
                    $noFaktur = 'M-EXP-' . $carbonDate->format('Ym');
                    $keterangan = 'PENGELUARAN / BIAYA (BULANAN)';
                } else {
                    $tanggalLabel = $carbonDate->format('d/m/Y');
                    $noFaktur = 'R31-' . $carbonDate->format('dmy') . '013';
                    $keterangan = 'PENGELUARAN / BIAYA';
                }

                return [
                    'tanggal' => $tanggalLabel,
                    'date_raw' => $dateStr,
                    'no_faktur' => $noFaktur,
                    'keterangan' => $keterangan,
                    'tipe' => 'expense',
                    'h_jual' => 0,
                    'hpp' => -(int) $e->total_amount,
                    'diskon' => 0,
                    'laba_rugi' => -(int) $e->total_amount,
                ];
            });

        // 3. Merge & Sort Chronologically
        $reportData = $sales->concat($expenses)
            ->sortBy(function ($item) {
                return $item['date_raw'] . ($item['tipe'] === 'sale' ? '0' : '1');
            })
            ->values();

        $totalHJual = $sales->sum('h_jual');
        $totalHpp = $sales->sum('hpp');
        $totalDiskon = $sales->sum('diskon');
        $totalLabaRugi = $reportData->sum('laba_rugi');

        $totalPendapatan = $totalHJual - $totalDiskon;
        $totalLabaPenjualan = (int) $sales->sum('laba_rugi');
        $totalExpensesAmount = - (int) $expenses->sum('hpp');

        return [
            'from' => $from,
            'to' => $to,
            'interval' => $interval,
            'reportData' => $reportData,
            'totalHJual' => $totalHJual,
            'totalHpp' => $totalHpp,
            'totalDiskon' => $totalDiskon,
            'totalLabaRugi' => $totalLabaRugi,
            'totalPendapatan' => $totalPendapatan,
            'totalLabaPenjualan' => $totalLabaPenjualan,
            'totalPengeluaran' => $totalExpensesAmount,
        ];
    }

    public function labaRugi(Request $request): JsonResponse
    {
        $data = $this->getLabaRugiData($request);
        return response()->json([
            'data' => [
                'from' => $data['from']->toDateString(),
                'to' => $data['to']->toDateString(),
                'interval' => $data['interval'],
                'report_data' => $data['reportData'],
                'total_h_jual' => $data['totalHJual'],
                'total_hpp' => $data['totalHpp'],
                'total_diskon' => $data['totalDiskon'],
                'total_laba_rugi' => $data['totalLabaRugi'],
                'total_laba_penjualan' => $data['totalLabaPenjualan'],
                'total_pengeluaran' => $data['totalPengeluaran'],
            ],
            'message' => 'Data laba rugi berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
