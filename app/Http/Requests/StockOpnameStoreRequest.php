<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StockOpnameStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'catatan' => ['nullable', 'string'],
            'items' => ['nullable', 'array'],
            'items.*.product_uid' => [
                'required_with:items',
                'string',
                \Illuminate\Validation\Rule::exists('products', 'uid')->where('is_jasa', 0)
            ],
            'items.*.stok_fisik' => ['required_with:items', 'integer', 'min:0'],
            'items.*.alasan' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
