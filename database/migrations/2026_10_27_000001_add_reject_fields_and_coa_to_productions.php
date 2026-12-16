<?php

use App\Models\ChartOfAccount;
use App\Models\TransactionCoaMapping;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('production_materials', function (Blueprint $table) {
            $table->string('keterangan', 255)->nullable()->after('subtotal');
        });

        Schema::table('production_additional_costs', function (Blueprint $table) {
            $table->string('tipe_hitung', 20)->default('total')->after('nama_biaya');
            $table->bigInteger('tarif')->nullable()->after('tipe_hitung');
        });

        Schema::table('production_outputs', function (Blueprint $table) {
            $table->decimal('reject_kuantitas', 12, 3)->default(0)->after('kuantitas');
            $table->bigInteger('nilai_reject')->default(0)->after('subtotal_hpp');
        });

        Schema::table('productions', function (Blueprint $table) {
            $table->decimal('total_qty_reject', 12, 3)->default(0)->after('total_qty_output');
            $table->bigInteger('total_nilai_reject')->default(0)->after('total_qty_reject');
        });

        $coaReject = ChartOfAccount::updateOrCreate(
            ['kode' => '5-6500'],
            [
                'nama' => 'Beban Kerugian Reject Produksi',
                'tipe' => 'expense',
                'saldo_normal' => 'debit',
            ]
        );

        $parent5600 = ChartOfAccount::where('kode', '5-6000')->first();
        if ($parent5600) {
            $coaReject->update(['parent_uid' => $parent5600->uid]);
        }

        TransactionCoaMapping::updateOrCreate(
            ['transaction_type' => 'production', 'slot' => 'production_reject_loss'],
            ['chart_of_account_uid' => $coaReject->uid]
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        TransactionCoaMapping::where('transaction_type', 'production')
            ->where('slot', 'production_reject_loss')
            ->delete();

        ChartOfAccount::where('kode', '5-6500')->delete();

        Schema::table('productions', function (Blueprint $table) {
            $table->dropColumn([
                'total_qty_reject',
                'total_nilai_reject',
            ]);
        });

        Schema::table('production_additional_costs', function (Blueprint $table) {
            $table->dropColumn(['tipe_hitung', 'tarif']);
        });

        Schema::table('production_materials', function (Blueprint $table) {
            $table->dropColumn('keterangan');
        });

        Schema::table('production_outputs', function (Blueprint $table) {
            $table->dropColumn([
                'reject_kuantitas',
                'nilai_reject',
            ]);
        });
    }
};
