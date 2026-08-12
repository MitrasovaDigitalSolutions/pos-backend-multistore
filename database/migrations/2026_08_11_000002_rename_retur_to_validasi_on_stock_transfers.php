<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->renameColumn('return_validated_at', 'validated_at');
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->string('jenis_validasi')->nullable()->after('validated_at');
            $table->decimal('kuantitas_koreksi', 15, 3)->nullable()->after('kuantitas_return');
        });

        DB::table('stock_transfers')->where('status', 'retur')->update(['status' => 'menunggu_validasi']);
    }

    public function down(): void
    {
        DB::table('stock_transfers')->where('status', 'menunggu_validasi')->update(['status' => 'retur']);

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn('jenis_validasi');
            $table->dropColumn('kuantitas_koreksi');
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->renameColumn('validated_at', 'return_validated_at');
        });
    }
};
