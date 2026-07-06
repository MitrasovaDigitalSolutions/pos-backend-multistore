<?php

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
        // the columns void_reason, void_by, voided_at, catatan_void, void_by_uid are already mostly there or close
        // voided_at exists. void_by exists. void_reason exists.
        // Let's ensure voided_by exists (sometimes we see void_by, sometimes voided_by)
        Schema::table('sales', function (Blueprint $table) {
            if (!Schema::hasColumn('sales', 'void_reason')) {
                $table->string('void_reason')->nullable();
            }
            if (!Schema::hasColumn('sales', 'voided_at')) {
                $table->timestamp('voided_at')->nullable();
            }
            if (!Schema::hasColumn('sales', 'voided_by')) {
                $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            //
        });
    }
};
