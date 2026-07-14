<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ManualJournalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'transaction_date' => ['required', 'date'],
            'description' => ['nullable', 'string'],
            'status' => ['required', 'string', 'in:draft,posted,voided'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.chart_of_account_uid' => ['required', 'uuid', 'exists:chart_of_accounts,uid'],
            'lines.*.description' => ['nullable', 'string'],
            'lines.*.debit' => ['required', 'numeric'],
            'lines.*.credit' => ['required', 'numeric'],
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            $lines = $this->input('lines', []);
            $totalDebit = 0;
            $totalCredit = 0;

            foreach ($lines as $line) {
                $totalDebit += (float) ($line['debit'] ?? 0);
                $totalCredit += (float) ($line['credit'] ?? 0);
            }

            if (round($totalDebit, 2) !== round($totalCredit, 2)) {
                $validator->errors()->add('lines', 'The sum of all debit must match the sum of all credit.');
            }
            
            // ponytail: allow correction journals (negative/zero-net lines) as long as
            // they balance; only reject a fully-zero journal (no meaningful amount).
            if (round($totalDebit, 2) == 0 && round($totalCredit, 2) == 0) {
                 $validator->errors()->add('lines', 'Total amount must not be zero.');
            }
        });
    }
}
