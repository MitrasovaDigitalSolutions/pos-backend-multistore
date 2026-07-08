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
        Schema::create('manual_journals', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->date('transaction_date');
            $table->string('reference_number')->unique();
            $table->text('description')->nullable();
            $table->string('status')->default('draft'); // draft, posted, voided
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->foreign('created_by')->references('uid')->on('users')->onDelete('set null');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('manual_journals');
    }
};
