<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->string('status_penerimaan')->nullable()->after('status');
        });

        // Rename nilai status lama -> skema 2 kolom (lifecycle)
        DB::table('stock_transfers')->where('status', 'in_transit')->update(['status' => 'sent']);
        DB::table('stock_transfers')->where('status', 'partially_received')->update(['status' => 'sent']);
        DB::table('stock_transfers')->where('status', 'return_pending')->update(['status' => 'retur']);
        DB::table('stock_transfers')->where('status', 'received')->update(['status' => 'finished']);
        // draft & cancelled tetap; status_penerimaan data lama dibiarkan null
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropColumn('status_penerimaan');
        });
    }
};
