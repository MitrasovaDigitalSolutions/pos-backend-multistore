<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PurchaseOrderBulkRequest extends FormRequest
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
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_uid' => 'nullable|string',
            'supplier_name' => 'nullable|string',
            'tanggal_po' => 'required|date',
            'catatan' => 'nullable|string',
            'items' => 'required|array',
            'items.*.product_uid' => 'required|exists:products,uid',
            'items.*.kuantitas' => 'required|numeric|min:0.1',
            'items.*.harga_estimasi' => 'required|numeric|min:0',
        ];
    }
}
