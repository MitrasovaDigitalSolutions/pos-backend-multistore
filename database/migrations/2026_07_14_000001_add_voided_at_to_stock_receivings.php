<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ponytail: soft-void support for stock receivings (mirrors supplier_payments/member_payments).
        Schema::table('stock_receivings', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('stock_receivings', function (Blueprint $table) {
            $table->dropColumn('voided_at');
        });
    }
};
