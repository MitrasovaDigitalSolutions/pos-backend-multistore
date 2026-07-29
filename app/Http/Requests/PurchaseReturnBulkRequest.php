<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PurchaseReturnBulkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'receiving_uid' => 'required|string|exists:stock_receivings,uid',
            'supplier_uid' => 'required|string',
            'tanggal_retur' => 'required|date',
            'catatan' => 'nullable|string',
            
            'items' => 'required|array|min:1',
            'items.*.product_uid' => 'required|string',
            'items.*.kuantitas' => 'required|numeric|min:0.1',
            'items.*.harga_beli' => 'required|numeric|min:0',
            'items.*.alasan' => 'nullable|string',
            
            'resolution_type' => 'required|string|in:refund,credit,credit_note,exchange',
            'cash_account_uid' => 'required_if:resolution_type,refund,credit|nullable|string',
            'catatan_penyelesaian' => 'nullable|string',
        ];
    }
}
