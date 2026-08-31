<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Pastikan akun 3-1200 ada dengan nama SHU Tahun Lalu
        $exists31200 = DB::table('chart_of_accounts')->where('kode', '3-1200')->exists();
        if ($exists31200) {
            DB::table('chart_of_accounts')
                ->where('kode', '3-1200')
                ->update(['nama' => 'SHU Tahun Lalu']);
        } else {
            // Jika ada 3-3300 SHU Tahun Lalu yang dibuat manual, ubah kodenya jadi 3-1200
            $exists3300 = DB::table('chart_of_accounts')->where('kode', '3-3300')->exists();
            if ($exists3300) {
                DB::table('chart_of_accounts')
                    ->where('kode', '3-3300')
                    ->update(['kode' => '3-1200', 'nama' => 'SHU Tahun Lalu']);
            } else {
                DB::table('chart_of_accounts')->insert([
                    'uid' => (string) \Illuminate\Support\Str::uuid(),
                    'kode' => '3-1200',
                    'nama' => 'SHU Tahun Lalu',
                    'tipe' => 'equity',
                    'saldo_normal' => 'kredit',
                    'parent_uid' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // Pastikan mapping default shu_prior_years terisi
        $coa31200 = DB::table('chart_of_accounts')->where('kode', '3-1200')->first();
        if ($coa31200 && Schema::hasTable('transaction_coa_mappings')) {
            $existsMapping = DB::table('transaction_coa_mappings')
                ->where('transaction_type', 'equity')
                ->where('slot', 'shu_prior_years')
                ->exists();

            if (!$existsMapping) {
                DB::table('transaction_coa_mappings')->insert([
                    'uid' => (string) \Illuminate\Support\Str::uuid(),
                    'transaction_type' => 'equity',
                    'slot' => 'shu_prior_years',
                    'chart_of_account_uid' => $coa31200->uid,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('chart_of_accounts')
            ->where('kode', '3-1200')
            ->update(['nama' => 'Laba Ditahan']);
    }
};
