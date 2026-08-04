<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropColumn(['perlu_review', 'direview_at']);
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->boolean('perlu_review')->default(false)->after('keterangan');
            $table->timestamp('direview_at')->nullable()->after('perlu_review');
        });
    }
};
