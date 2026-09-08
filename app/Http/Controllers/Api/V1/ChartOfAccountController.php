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

        StoreContext::assertOwns($account);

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

        StoreContext::assertOwns($account);

        if ($account->children()->exists()) {
            return response()->json(['message' => 'Akun tidak dapat dihapus karena masih memiliki sub-akun.'], 422);
        }

        if ($account->ledgerEntries()->exists()) {
            return response()->json(['message' => 'Akun tidak dapat dihapus karena sudah memiliki transaksi.'], 422);
        }

        $account->delete();
        return response()->json(['message' => 'Akun berhasil dihapus.']);
    }
}