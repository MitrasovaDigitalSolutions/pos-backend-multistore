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
            'items.*.harga_beli_cabang' => ['nullable', 'numeric', 'min:0'],
            'items.*.harga_jual_cabang' => ['nullable', 'numeric', 'min:0'],
            'items.*.tipe_komisi' => ['nullable', 'string', 'in:percentage,fixed'],
            'items.*.nilai_komisi' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->input('tipe_transfer') === 'konsinyasi_internal') {
                $items = $this->input('items', []);
                foreach ($items as $index => $item) {
                    $beliCabang = $item['harga_beli_cabang'] ?? $item['harga_pasok_pusat'] ?? null;
                    $jualCabang = $item['harga_jual_cabang'] ?? $item['harga_jual_pusat'] ?? null;

                    if ($beliCabang !== null && $jualCabang !== null && (float) $beliCabang > (float) $jualCabang) {
                        $validator->errors()->add(
                            "items.{$index}.harga_beli_cabang",
                            "Harga Beli Cabang / Harga Jual Pusat (Rp " . number_format($beliCabang, 0, ',', '.') . ") tidak boleh lebih besar dari Harga Jual Cabang (Rp " . number_format($jualCabang, 0, ',', '.') . ")."
                        );
                    }
                }
            }
        });
    }
}
