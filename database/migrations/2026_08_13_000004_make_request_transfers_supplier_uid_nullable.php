<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_transfers', function (Blueprint $table) {
            $table->uuid('supplier_uid')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('request_transfers', function (Blueprint $table) {
            $table->uuid('supplier_uid')->nullable(false)->change();
        });
    }
};
