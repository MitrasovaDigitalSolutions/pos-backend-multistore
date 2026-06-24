<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReceivingPaymentRequest extends FormRequest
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
            'stock_receiving_uid' => 'required_without:receiving_uid|exists:stock_receivings,uid',
            'receiving_uid' => 'required_without:stock_receiving_uid|exists:stock_receivings,uid',
            'nominal' => 'required_without:jumlah_bayar|integer|min:1',
            'jumlah_bayar' => 'required_without:nominal|integer|min:1',
            'tanggal_bayar' => 'required|date',
            'cash_account_uid' => 'required|exists:cash_accounts,uid',
            'metode_pembayaran' => 'required|string|max:50',
            'catatan' => 'nullable|string',
        ];
    }
}
