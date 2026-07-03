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
        Schema::table('products', function (Blueprint $table) {
            // Stores the original barcode when a product is archived, so the
            // barcode column can be nulled (freeing the unique value) while
            // still preserving the historical barcode for audit purposes.
            $table->string('archived_barcode', 50)->nullable()->after('barcode');
            $table->timestamp('archived_at')->nullable()->after('archived_barcode');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['archived_barcode', 'archived_at']);
        });
    }
};
