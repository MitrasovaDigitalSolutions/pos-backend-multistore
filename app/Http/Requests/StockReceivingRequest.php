<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StockReceivingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'purchase_order_uid' => ['nullable', 'string', 'exists:purchase_orders,uid'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'supplier_uid' => ['nullable', 'string', 'exists:suppliers,uid'],
            'nomor_faktur' => ['nullable', 'string', 'max:255'],
            'tanggal_terima' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string'],
            'status' => ['nullable', 'string', 'in:draft,completed'],
            'nilai_faktur' => ['nullable', 'integer', 'min:0'],
            'status_pembayaran' => ['nullable', 'string', 'in:pending,paid'],
            'metode_transaksi' => ['nullable', 'string', 'in:cash,credit'],
            'cash_account_uid' => ['nullable', 'string', 'exists:cash_accounts,uid'],
            'nominal_bayar' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
