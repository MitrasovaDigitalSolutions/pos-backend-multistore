<?php

use App\Models\ChartOfAccount;
use App\Models\TransactionCoaMapping;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $coaGain = ChartOfAccount::updateOrCreate(
            ['kode' => '4-2400'],
            [
                'nama' => 'Pendapatan Selisih Pembulatan Produksi',
                'tipe' => 'revenue',
                'saldo_normal' => 'kredit',
            ]
        );

        $coaLoss = ChartOfAccount::updateOrCreate(
            ['kode' => '5-6400'],
            [
                'nama' => 'Beban Selisih Pembulatan Produksi',
                'tipe' => 'expense',
                'saldo_normal' => 'debit',
            ]
        );

        // Parent linking
        $parent4200 = ChartOfAccount::where('kode', '4-2000')->first();
        if ($parent4200) {
            $coaGain->update(['parent_uid' => $parent4200->uid]);
        }

        $parent5600 = ChartOfAccount::where('kode', '5-6000')->first();
        if ($parent5600) {
            $coaLoss->update(['parent_uid' => $parent5600->uid]);
        }

        TransactionCoaMapping::updateOrCreate(
            ['transaction_type' => 'production', 'slot' => 'production_rounding_gain'],
            ['chart_of_account_uid' => $coaGain->uid]
        );

        TransactionCoaMapping::updateOrCreate(
            ['transaction_type' => 'production', 'slot' => 'production_rounding_loss'],
            ['chart_of_account_uid' => $coaLoss->uid]
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        TransactionCoaMapping::where('transaction_type', 'production')
            ->whereIn('slot', ['production_rounding_gain', 'production_rounding_loss'])
            ->delete();

        ChartOfAccount::whereIn('kode', ['4-2400', '5-6400'])->delete();
    }
};
