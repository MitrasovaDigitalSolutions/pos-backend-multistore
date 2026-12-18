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
        Schema::create('pricing_cost_component_mappings', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('store_uid', 36)->nullable();
            $table->uuid('expense_category_uid');
            $table->string('cost_component', 40);
            $table->boolean('is_active')->default(true);
            $table->text('catatan')->nullable();
            $table->uuid('created_by_uid')->nullable();
            $table->uuid('updated_by_uid')->nullable();
            $table->timestamps();

            $table->foreign('store_uid')
                ->references('uid')
                ->on('stores')
                ->nullOnDelete();
            $table->foreign('expense_category_uid')
                ->references('uid')
                ->on('expense_categories')
                ->cascadeOnDelete();
            $table->foreign('created_by_uid')
                ->references('uid')
                ->on('users')
                ->nullOnDelete();
            $table->foreign('updated_by_uid')
                ->references('uid')
                ->on('users')
                ->nullOnDelete();

            $table->unique(['store_uid', 'expense_category_uid'], 'pccm_store_category_unique');
            $table->index(['store_uid', 'cost_component', 'is_active'], 'pccm_store_component_active_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pricing_cost_component_mappings');
    }
};
