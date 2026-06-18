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
            'product_id' => [
                'required',
                'integer',
                \Illuminate\Validation\Rule::exists('products', 'id')->where('is_jasa', 0)
            ],
            'kuantitas' => ['required', 'integer', 'not_in:0'], // Can be positive (incoming) or negative (outgoing/loss)
            'alasan' => ['required', 'string', 'max:1000'],
        ];
    }
}
