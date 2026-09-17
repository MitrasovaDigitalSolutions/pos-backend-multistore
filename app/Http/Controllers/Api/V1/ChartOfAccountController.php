<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChartOfAccountController extends Controller
{
    public function index(): JsonResponse
    {
        $accounts = ChartOfAccount::with('childrenRecursive')
            ->whereNull('parent_uid')
            ->orderBy('kode')
            ->get();

        return response()->json(['data' => $accounts]);
    }

    public function flat(Request $request): JsonResponse
    {
        $query = ChartOfAccount::query();

        if ($request->has('is_postable')) {
            $isPostable = filter_var($request->input('is_postable'), FILTER_VALIDATE_BOOLEAN);
            if ($isPostable) {
                $query->whereDoesntHave('children');
            } else {
                $query->whereHas('children');
            }
        }

        $accounts = $query->orderBy('kode')->get();
        return response()->json(['data' => $accounts]);
    }

    public function byType(string $tipe): JsonResponse
    {
        $accounts = ChartOfAccount::where('tipe', $tipe)->orderBy('kode')->get();
        return response()->json(['data' => $accounts]);
    }

    public function show(string $chart_of_account_uid): JsonResponse
    {
        $account = ChartOfAccount::with(['children', 'parent'])->find($chart_of_account_uid);
        if (!$account) {
            return response()->json(['message' => 'Akun tidak ditemukan.'], 404);
        }
        return response()->json(['data' => $account]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kode' => ['required', 'string', 'max:20', 'unique:chart_of_accounts,kode'],
            'nama' => ['required', 'string', 'max:200'],
            'tipe' => ['required', 'string', 'in:asset,liability,equity,revenue,expense'],
            'saldo_normal' => ['nullable', 'string', 'in:debit,kredit'],
            'parent_uid' => ['nullable', 'exists:chart_of_accounts,uid'],
            'is_active' => ['nullable', 'boolean'],
            'keterangan' => ['nullable', 'string'],
        ]);

        $account = ChartOfAccount::create($validated);
        return response()->json(['data' => $account], 201);
    }

    public function update(Request $request, string $chart_of_account_uid): JsonResponse
    {
        $account = ChartOfAccount::find($chart_of_account_uid);
        if (!$account) {
            return response()->json(['message' => 'Akun tidak ditemukan.'], 404);
        }

        $validated = $request->validate([
            'kode' => ['sometimes', 'required', 'string', 'max:20', "unique:chart_of_accounts,kode,{$chart_of_account_uid},uid"],
            'nama' => ['sometimes', 'required', 'string', 'max:200'],
            'tipe' => ['sometimes', 'required', 'string', 'in:asset,liability,equity,revenue,expense'],
            'saldo_normal' => ['nullable', 'string', 'in:debit,kredit'],
            'parent_uid' => ['nullable', 'exists:chart_of_accounts,uid'],
            'is_active' => ['nullable', 'boolean'],
            'keterangan' => ['nullable', 'string'],
        ]);

        // ponytail: prevent parent_uid circular reference
        if (!empty($validated['parent_uid']) && $validated['parent_uid'] === $chart_of_account_uid) {
            return response()->json(['message' => 'Akun tidak dapat menjadi induk dari dirinya sendiri.'], 422);
        }

        $account->update($validated);
        return response()->json(['data' => $account]);
    }

    public function destroy(string $chart_of_account_uid): JsonResponse
    {
        $account = ChartOfAccount::find($chart_of_account_uid);
        if (!$account) {
            return response()->json(['message' => 'Akun tidak ditemukan.'], 404);
        }

        if ($account->children()->exists()) {
            return response()->json(['message' => 'Akun tidak dapat dihapus karena masih memiliki sub-akun.'], 422);
        }

        // Cek apakah akun masih aktif dipakai di konfigurasi mapping / setting sistem
        $isMapped = \App\Models\TransactionCoaMapping::where('chart_of_account_uid', $chart_of_account_uid)->exists()
            || \App\Models\ExpenseCategory::where('chart_of_account_uid', $chart_of_account_uid)->exists()
            || \App\Models\AssetCategory::where('coa_asset_uid', $chart_of_account_uid)
                ->orWhere('coa_akumulasi_penyusutan_uid', $chart_of_account_uid)
                ->orWhere('coa_beban_penyusutan_uid', $chart_of_account_uid)
                ->exists();

        if ($isMapped) {
            return response()->json([
                'message' => 'Akun tidak dapat dihapus karena masih digunakan sebagai pemetaan transaksi / kategori aktif. Ubah pemetaan ke akun lain terlebih dahulu.'
            ], 422);
        }

        // Cek apakah akun masih memiliki transaksi non-reconciled dengan saldo riil tidak nol
        $mjCount = \App\Models\ManualJournalLine::where('chart_of_account_uid', $chart_of_account_uid)->count();
        $clCount = \App\Models\CashLedger::where('chart_of_account_uid', $chart_of_account_uid)->count();

        // Cek GL yang tidak memiliki mapping atau saldo akun tidak nol
        $glDirect = \Illuminate\Support\Facades\DB::table('general_ledger')
            ->where('chart_of_account_uid', $chart_of_account_uid)
            ->whereNull('transaction_coa_mapping_uid')
            ->count();

        if ($mjCount > 0 || $clCount > 0 || $glDirect > 0) {
            // Hitung saldo riil
            $glNet = (float) \Illuminate\Support\Facades\DB::table('general_ledger')
                ->where('chart_of_account_uid', $chart_of_account_uid)
                ->selectRaw('SUM(debit - credit) as net')
                ->value('net');

            if (abs($glNet) >= 1) {
                return response()->json([
                    'message' => 'Akun tidak dapat dihapus karena masih memiliki saldo transaksi sebesar Rp ' . number_format($glNet, 0, ',', '.') . '.'
                ], 422);
            }
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($account, $chart_of_account_uid) {
            // Bersihkan atau re-route referensi GL historis yang sudah dimapping ke akun lain
            $glMappedRows = \Illuminate\Support\Facades\DB::table('general_ledger')
                ->where('chart_of_account_uid', $chart_of_account_uid)
                ->whereNotNull('transaction_coa_mapping_uid')
                ->get();

            if ($glMappedRows->isNotEmpty()) {
                $mappingMap = \App\Models\TransactionCoaMapping::pluck('chart_of_account_uid', 'uid')->toArray();
                foreach ($glMappedRows as $row) {
                    $activeCoaUid = $mappingMap[$row->transaction_coa_mapping_uid] ?? null;
                    if ($activeCoaUid && $activeCoaUid !== $chart_of_account_uid) {
                        \Illuminate\Support\Facades\DB::table('general_ledger')
                            ->where('uid', $row->uid)
                            ->update(['chart_of_account_uid' => $activeCoaUid]);
                    }
                }
            }

            // Hapus sisa opening balance atau record 0 yang menunjuk langsung jika ada
            \Illuminate\Support\Facades\DB::table('general_ledger')
                ->where('chart_of_account_uid', $chart_of_account_uid)
                ->where('debit', 0)
                ->where('credit', 0)
                ->delete();

            // Null-kan foreign key opsional
            \Illuminate\Support\Facades\DB::table('cash_ledger')
                ->where('chart_of_account_uid', $chart_of_account_uid)
                ->update(['chart_of_account_uid' => null]);

            \Illuminate\Support\Facades\DB::table('assets')
                ->where('offset_coa_uid', $chart_of_account_uid)
                ->update(['offset_coa_uid' => null]);

            \Illuminate\Support\Facades\DB::table('coa_counterpart_mappings')
                ->where('coa_uid', $chart_of_account_uid)
                ->orWhere('counterpart_coa_uid', $chart_of_account_uid)
                ->delete();

            $account->delete();
        });

        return response()->json(['message' => 'Akun berhasil dihapus.']);
    }
}