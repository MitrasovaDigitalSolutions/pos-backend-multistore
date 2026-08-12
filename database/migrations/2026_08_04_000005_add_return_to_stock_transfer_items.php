<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->decimal('kuantitas_return', 15, 3)->nullable()->after('kuantitas_diterima');
            $table->timestamp('return_validated_at')->nullable()->after('jenis_selisih');
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn(['kuantitas_return', 'return_validated_at']);
        });
    }
};
