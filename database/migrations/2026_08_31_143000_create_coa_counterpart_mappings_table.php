<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coa_counterpart_mappings', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('coa_uid');
            $table->uuid('counterpart_coa_uid');
            $table->text('keterangan')->nullable();
            $table->timestamps();

            $table->foreign('coa_uid')->references('uid')->on('chart_of_accounts')->restrictOnDelete();
            $table->foreign('counterpart_coa_uid')->references('uid')->on('chart_of_accounts')->restrictOnDelete();
            $table->unique(['coa_uid', 'counterpart_coa_uid']);
            $table->index('coa_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coa_counterpart_mappings');
    }
};
