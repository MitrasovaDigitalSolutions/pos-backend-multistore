<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->uuid('asset_uid')->nullable()->after('expense_uid');
            $table->foreign('asset_uid')->references('uid')->on('assets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cash_ledger', function (Blueprint $table) {
            $table->dropForeign(['asset_uid']);
            $table->dropColumn('asset_uid');
        });
    }
};
