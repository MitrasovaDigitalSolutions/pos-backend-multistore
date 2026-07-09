<?php

namespace App\Services\Reports;

use App\Models\Expense;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PengeluaranService
{
    public function getPengeluaranData(Request $request, bool $paginate = false): array
    {
        $from = $request->date('from') ? $request->date('from')->startOfDay() : now()->subDays(29)->startOfDay();
        $to = $request->date('to') ? $request->date('to')->endOfDay() : now()->endOfDay();

        $query = Expense::whereDate('tanggal', '>=', $from->toDateString())
            ->whereDate('tanggal', '<=', $to->toDateString());

        $totalAmount = (int) $query->sum('amount');

        $sortBy = $request->input('sort_by', 'tanggal');
        $sortOrder = strtolower($request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['tanggal', 'amount'];
        if (!in_array($sortBy, $allowedSort)) {
            $sortBy = 'tanggal';
        }

        $query->orderBy($sortBy, $sortOrder)->orderBy('uid', $sortOrder);

        if ($paginate) {
            $perPage = (int) $request->input('per_page', 15);
            $expenses = $query->with(['category', 'cashAccount', 'user'])
                ->paginate($perPage);
        } else {
            $expenses = $query->with(['category', 'cashAccount', 'user'])
                ->get();
        }

        return [
            'from' => $from,
            'to' => $to,
            'expenses' => $expenses,
            'totalAmount' => $totalAmount,
        ];
    }

    public function pengeluaran(Request $request): JsonResponse
    {
        $paginate = $request->has('per_page');
        $data = $this->getPengeluaranData($request, $paginate);

        $expensesOutput = $data['expenses'];
        if ($paginate && $data['expenses'] instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator) {
            $expensesOutput = [
                'data' => $data['expenses']->items(),
                'meta' => [
                    'current_page' => $data['expenses']->currentPage(),
                    'last_page' => $data['expenses']->lastPage(),
                    'per_page' => $data['expenses']->perPage(),
                    'total' => $data['expenses']->total(),
                ]
            ];
        }

        return response()->json([
            'data' => [
                'from' => $data['from']->toDateString(),
                'to' => $data['to']->toDateString(),
                'expenses' => $expensesOutput,
                'total_amount' => $data['totalAmount'],
            ],
            'message' => 'Data pengeluaran berhasil diambil.',
            'status' => 'success',
        ], 200);
    }
}
