<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_remittances', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('nomor_remittance', 50)->unique();
            $table->uuid('store_uid');
            $table->uuid('store_uid_dest');
            $table->uuid('user_uid');
            $table->uuid('cash_account_source_uid');
            $table->uuid('cash_account_dest_uid');
            $table->decimal('total_omzet', 15, 2)->default(0);
            $table->decimal('total_fee_komisi', 15, 2)->default(0);
            $table->decimal('total_wajib_setor', 15, 2)->default(0);
            $table->decimal('nominal_disetor', 15, 2)->default(0);
            $table->string('bukti_transfer_url', 255)->nullable();
            $table->string('status', 30)->default('pending'); // pending, verified, rejected
            $table->text('catatan')->nullable();
            $table->text('alasan_penolakan')->nullable();
            $table->uuid('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->foreign('store_uid')->references('uid')->on('stores')->cascadeOnDelete();
            $table->foreign('store_uid_dest')->references('uid')->on('stores')->cascadeOnDelete();
            $table->foreign('user_uid')->references('uid')->on('users')->cascadeOnDelete();
            $table->foreign('cash_account_source_uid')->references('uid')->on('cash_accounts')->cascadeOnDelete();
            $table->foreign('cash_account_dest_uid')->references('uid')->on('cash_accounts')->cascadeOnDelete();
            $table->foreign('verified_by')->references('uid')->on('users')->nullOnDelete();

            $table->index(['store_uid', 'status']);
            $table->index(['store_uid_dest', 'status']);
        });

        Schema::create('store_remittance_items', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->uuid('store_remittance_uid');
            $table->uuid('sale_item_uid');
            $table->decimal('nominal_pasok', 15, 2)->default(0);
            $table->decimal('nominal_komisi', 15, 2)->default(0);
            $table->timestamps();

            $table->foreign('store_remittance_uid')->references('uid')->on('store_remittances')->cascadeOnDelete();
            $table->foreign('sale_item_uid')->references('uid')->on('sale_items')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_remittance_items');
        Schema::dropIfExists('store_remittances');
    }
};
