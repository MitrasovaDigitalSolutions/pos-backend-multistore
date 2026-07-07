<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_uid' => [
                'required',
                'string',
                \Illuminate\Validation\Rule::exists('products', 'uid')->where('is_jasa', 0)
            ],
            'kuantitas' => ['required', 'numeric', 'not_in:0'], // Can be positive (incoming) or negative (outgoing/loss)
            'alasan' => ['required', 'string', 'max:1000'],
        ];
    }
}
