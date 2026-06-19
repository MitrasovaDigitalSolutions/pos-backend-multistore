<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PurchaseReturnRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'stock_receiving_id' => 'required_without:receiving_id|exists:stock_receivings,id',
            'receiving_id' => 'required_without:stock_receiving_id|exists:stock_receivings,id',
            'supplier_id' => 'required|exists:suppliers,id',
            'tanggal_retur' => 'required|date',
            'catatan' => 'nullable|string',
        ];
    }
}
