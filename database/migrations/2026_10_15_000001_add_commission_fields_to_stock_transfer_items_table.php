<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->string('tipe_komisi', 20)->nullable()->default('percentage')->after('harga_jual_pusat');
            $table->decimal('nilai_komisi', 15, 2)->default(0)->after('tipe_komisi');
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn(['tipe_komisi', 'nilai_komisi']);
        });
    }
};
