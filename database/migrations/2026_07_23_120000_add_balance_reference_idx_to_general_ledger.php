<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('general_ledger', function (Blueprint $table) {
            $table->index(['balance_reference_uid', 'reference_type', 'reference_uid'], 'gl_balance_ref_idx');
        });
    }

    public function down(): void
    {
        Schema::table('general_ledger', function (Blueprint $table) {
            $table->dropIndex('gl_balance_ref_idx');
        });
    }
};