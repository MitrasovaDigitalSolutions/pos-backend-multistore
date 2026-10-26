<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StockReceivingBulkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'supplier_uid' => ['required', 'string', 'exists:suppliers,uid'],
            'purchase_order_uid' => ['nullable', 'string', 'exists:purchase_orders,uid'],
            'nomor_faktur' => ['nullable', 'string', 'max:255'],
            'tanggal_terima' => ['nullable', 'date'],
            'catatan' => ['nullable', 'string'],
            'nilai_faktur' => ['nullable', 'integer', 'min:0'],
            'status_pembayaran' => ['nullable', 'string', 'in:pending,paid'],
            'metode_transaksi' => ['nullable', 'string', 'in:cash,credit'],
            'cash_account_uid' => ['nullable', 'string', 'exists:cash_accounts,uid'],
            'nominal_bayar' => ['nullable', 'integer', 'min:0'],
            
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required', 'exists:products,uid'],
            'items.*.kuantitas' => ['required', 'numeric', 'min:0.1'],
            'items.*.harga_beli' => ['required', 'integer', 'min:0'],
            'items.*.update_harga_jual' => ['nullable', 'boolean'],
            'items.*.harga_jual_baru' => ['nullable', 'integer', 'min:0'],
            'items.*.margin_baru' => ['nullable', 'numeric', 'min:0'],
            'items.*.batch_number' => ['nullable', 'string'],
            'items.*.expired_date' => ['nullable', 'date'],
        ];
    }
}
