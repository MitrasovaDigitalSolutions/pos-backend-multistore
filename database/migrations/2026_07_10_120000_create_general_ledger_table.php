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
        Schema::create('general_ledger', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('chart_of_account_uid');
            $table->date('transaction_date');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->string('reference_type');
            $table->uuid('reference_uid')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();

            $table->foreign('chart_of_account_uid')->references('uid')->on('chart_of_accounts')->onDelete('restrict');
            $table->index(['chart_of_account_uid', 'transaction_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('general_ledger');
    }
};
