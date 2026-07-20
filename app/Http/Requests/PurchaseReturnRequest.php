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
            'receiving_uid' => 'required|exists:stock_receivings,uid',
            'supplier_uid' => 'required|exists:suppliers,uid',
            'tanggal_retur' => 'required|date',
            'catatan' => 'nullable|string',
        ];
    }
}
