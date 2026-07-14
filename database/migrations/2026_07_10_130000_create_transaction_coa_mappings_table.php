<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transaction_coa_mappings', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('transaction_type');
            $table->string('slot');
            $table->uuid('chart_of_account_uid');
            $table->foreign('chart_of_account_uid')->references('uid')->on('chart_of_accounts')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['transaction_type', 'slot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_coa_mappings');
    }
};
