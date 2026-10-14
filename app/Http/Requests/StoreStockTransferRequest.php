<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_uid_destination' => ['required', 'string', 'max:36'],
            'tipe_transfer' => ['nullable', 'string', 'in:reguler,konsinyasi_internal'],
            'catatan' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_uid' => ['required', 'string', 'uuid'],
            'items.*.kuantitas' => ['required', 'numeric', 'min:0.001'],
            'items.*.harga_pasok_pusat' => ['nullable', 'numeric', 'min:0'],
            'items.*.harga_jual_pusat' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
