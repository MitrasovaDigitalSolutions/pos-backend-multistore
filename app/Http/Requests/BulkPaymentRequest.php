<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BulkPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'receiving_uids' => 'required|array|min:1|max:50',
            'receiving_uids.*' => 'required|string|distinct|exists:stock_receivings,uid',
            'cash_account_uid' => 'required|exists:cash_accounts,uid',
            'tanggal_bayar' => 'required|date',
            'metode_pembayaran' => 'required|string|max:50',
            'nomor_referensi' => 'nullable|string',
            'catatan' => 'nullable|string',
        ];
    }
}
