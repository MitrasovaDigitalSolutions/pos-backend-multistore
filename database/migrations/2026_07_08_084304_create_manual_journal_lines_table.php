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
        Schema::create('manual_journal_lines', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('manual_journal_uid');
            $table->uuid('chart_of_account_uid');
            $table->string('description')->nullable();
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('manual_journal_uid')->references('uid')->on('manual_journals')->onDelete('cascade');
            $table->foreign('chart_of_account_uid')->references('uid')->on('chart_of_accounts')->onDelete('restrict');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('manual_journal_lines');
    }
};
