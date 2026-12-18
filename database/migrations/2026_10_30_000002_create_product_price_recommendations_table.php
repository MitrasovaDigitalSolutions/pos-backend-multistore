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
        Schema::create('product_price_recommendations', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('store_uid', 36)->nullable();
            $table->uuid('product_uid');
            $table->unsignedSmallInteger('lookback_days')->default(30);
            $table->date('window_start');
            $table->date('window_end');
            $table->string('margin_mode', 32)->default('preserve_net_margin');
            $table->decimal('total_store_production_qty', 14, 3)->default(0);
            $table->decimal('product_production_qty', 14, 3)->default(0);
            $table->bigInteger('raw_material_hpp')->default(0);
            $table->bigInteger('direct_production_cost_per_unit')->default(0);
            $table->bigInteger('general_overhead_per_unit')->default(0);
            $table->bigInteger('full_cost_per_unit')->default(0);
            $table->bigInteger('previous_raw_material_hpp')->nullable();
            $table->bigInteger('previous_full_cost_per_unit')->nullable();
            $table->bigInteger('current_selling_price')->default(0);
            $table->decimal('master_margin_percent', 10, 2)->default(0);
            $table->decimal('actual_net_margin_percent', 10, 2)->default(0);
            $table->decimal('target_margin_percent', 10, 2)->default(0);
            $table->integer('rounding_step')->default(500);
            $table->integer('min_change_threshold')->default(1000);
            $table->bigInteger('raw_recommended_price')->default(0);
            $table->bigInteger('recommended_selling_price')->default(0);
            $table->bigInteger('applied_selling_price')->nullable();
            $table->bigInteger('price_delta')->default(0);
            $table->decimal('price_delta_percent', 10, 2)->default(0);
            $table->string('action_suggestion', 20)->default('stable');
            $table->string('status', 20)->default('calculated');
            $table->json('warnings_json')->nullable();
            $table->json('breakdown_json')->nullable();
            $table->uuid('calculated_by_uid')->nullable();
            $table->uuid('applied_by_uid')->nullable();
            $table->timestamp('calculated_at');
            $table->timestamp('expires_at');
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->foreign('store_uid')
                ->references('uid')
                ->on('stores')
                ->nullOnDelete();
            $table->foreign('product_uid')
                ->references('uid')
                ->on('products')
                ->cascadeOnDelete();
            $table->foreign('calculated_by_uid')
                ->references('uid')
                ->on('users')
                ->nullOnDelete();
            $table->foreign('applied_by_uid')
                ->references('uid')
                ->on('users')
                ->nullOnDelete();

            $table->index(['store_uid', 'product_uid', 'calculated_at'], 'ppr_store_product_calc_idx');
            $table->index(['store_uid', 'status', 'expires_at'], 'ppr_store_status_exp_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_price_recommendations');
    }
};
