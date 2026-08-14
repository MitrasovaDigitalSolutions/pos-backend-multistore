<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_balances', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uid');
            $table->foreign('store_uid')->references('uid')->on('stores')->onDelete('cascade');
            $table->uuid('chart_of_account_uid');
            $table->foreign('chart_of_account_uid')->references('uid')->on('chart_of_accounts')->onDelete('cascade');
            $table->bigInteger('debit')->default(0);
            $table->bigInteger('credit')->default(0);
            $table->timestamps();

            $table->unique(['store_uid', 'chart_of_account_uid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_balances');
    }
};
