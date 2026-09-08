<?php

namespace App\Rules;

use App\Models\ChartOfAccount;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class NotParentAccount implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  \Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (ChartOfAccount::where('parent_uid', $value)->exists()) {
            $fail('Akun induk tidak boleh digunakan untuk transaksi. Silakan pilih sub-akun.');
        }
    }
}
