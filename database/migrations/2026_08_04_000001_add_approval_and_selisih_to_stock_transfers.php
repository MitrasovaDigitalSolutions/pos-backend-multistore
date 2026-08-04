<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->enum('status', ['received', 'rejected'])->nullable()->after('keterangan');
            $table->enum('jenis_selisih', ['salah_input', 'rusak', 'hilang'])->nullable()->after('status');
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->boolean('perlu_review')->default(false)->after('keterangan');
            $table->timestamp('direview_at')->nullable()->after('perlu_review');
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropColumn(['perlu_review', 'direview_at']);
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn(['status', 'jenis_selisih']);
        });
    }
};
