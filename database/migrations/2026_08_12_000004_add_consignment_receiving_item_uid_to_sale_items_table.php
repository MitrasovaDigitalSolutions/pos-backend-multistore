<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->uuid('consignment_receiving_item_uid')->nullable()->after('harga_beli');
            $table->index('consignment_receiving_item_uid');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropIndex(['consignment_receiving_item_uid']);
            $table->dropColumn('consignment_receiving_item_uid');
        });
    }
};
