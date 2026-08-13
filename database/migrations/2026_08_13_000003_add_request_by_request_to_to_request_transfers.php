<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_transfers', function (Blueprint $table) {
            $table->string('request_by', 36)->nullable()->after('supplier_sales_uid');
            $table->foreign('request_by')->references('uid')->on('stores')->onDelete('restrict');
            $table->string('request_to', 36)->nullable()->after('request_by');
            $table->foreign('request_to')->references('uid')->on('stores')->onDelete('restrict');
        });

        // Backfill: request lama → request_by dari store item, request_to = pusat.
        DB::table('request_transfers')
            ->whereNull('request_by')
            ->update([
                'request_by' => DB::raw('(SELECT store_uid FROM request_transfer_items WHERE request_transfer_items.request_transfer_uid = request_transfers.uid LIMIT 1)'),
            ]);

        $pusat = DB::table('stores')->where('is_central', true)->value('uid');
        if ($pusat) {
            DB::table('request_transfers')
                ->whereNull('request_to')
                ->update(['request_to' => $pusat]);
        }

        Schema::table('request_transfers', function (Blueprint $table) {
            $table->index('request_by');
            $table->index('request_to');
        });
    }

    public function down(): void
    {
        Schema::table('request_transfers', function (Blueprint $table) {
            $table->dropIndex(['request_by']);
            $table->dropIndex(['request_to']);
            $table->dropForeign(['request_by']);
            $table->dropForeign(['request_to']);
            $table->dropColumn(['request_by', 'request_to']);
        });
    }
};
