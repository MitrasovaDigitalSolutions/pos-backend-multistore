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
        // Drop old tables first due to FK constraints
        Schema::dropIfExists('transaction_items');
        Schema::dropIfExists('transactions');

        // 1. Create sales table
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');
            $table->foreignId('cash_drawer_session_id')->nullable()->constrained('cash_drawer_sessions')->onDelete('set null');
            $table->string('nomor_transaksi', 30)->unique();
            $table->unsignedBigInteger('subtotal')->default(0);
            $table->unsignedBigInteger('pajak')->default(0);
            $table->unsignedBigInteger('diskon')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->string('metode_pembayaran', 10)->nullable();
            $table->unsignedBigInteger('nominal_bayar')->nullable();
            $table->unsignedBigInteger('kembalian')->nullable();
            
            // Split payment details
            $table->unsignedBigInteger('cash_amount')->nullable();
            $table->unsignedBigInteger('card_amount')->nullable();

            // Card payment details
            $table->string('jenis_kartu', 10)->nullable();
            $table->string('nomor_kartu_akhir', 4)->nullable();
            $table->string('referensi_edc', 50)->nullable();
            $table->string('status', 15)->default('draft');
            $table->text('catatan_void')->nullable();
            $table->foreignId('void_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('voided_at')->nullable();
            $table->boolean('is_offline')->default(false);
            $table->uuid('offline_id')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->index('store_id');
            $table->index('user_id');
            $table->index('status');
            $table->index('created_at');
        });

        // 2. Create sale_items table
        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->onDelete('cascade');
            $table->foreignId('product_id')->constrained('products')->onDelete('restrict');
            $table->string('nama_produk', 200);
            $table->string('barcode', 50)->nullable();
            $table->unsignedBigInteger('harga_satuan');
            $table->integer('kuantitas');
            $table->unsignedBigInteger('subtotal');
            $table->boolean('is_taxable')->default(true);
            $table->unsignedBigInteger('diskon_item')->default(0);
            $table->timestamps();

            $table->index('sale_id');
            $table->index('product_id');
        });

        // 3. Create supplier_payments table
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->foreignId('stock_receiving_id')->constrained('stock_receivings')->onDelete('restrict');
            $table->foreignId('user_id')->constrained('users')->onDelete('restrict');
            $table->string('nomor_pembayaran', 30)->unique();
            $table->unsignedBigInteger('jumlah_bayar');
            $table->string('metode_pembayaran', 50);
            $table->foreignId('cash_account_id')->constrained('cash_accounts')->onDelete('restrict');
            $table->date('tanggal_bayar');
            $table->text('catatan')->nullable();
            $table->string('status', 15)->default('completed');
            $table->text('catatan_void')->nullable();
            $table->foreignId('void_by')->nullable()->constrained('users')->onDelete('set null');
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->index('stock_receiving_id');
            $table->index('user_id');
        });

        // 4. Create purchase_return_settlements table
        Schema::create('purchase_return_settlements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->foreignId('purchase_return_id')->constrained('purchase_returns')->onDelete('restrict');
            $table->string('resolution_type', 30);
            $table->unsignedBigInteger('amount');
            $table->foreignId('cash_account_id')->nullable()->constrained('cash_accounts')->onDelete('restrict');
            $table->foreignId('target_receiving_id')->nullable()->constrained('stock_receivings')->onDelete('restrict');
            $table->string('nomor_transaksi', 30)->unique();
            $table->string('status', 15)->default('completed');
            $table->timestamps();

            $table->index('purchase_return_id');
        });

        // 5. Create cash_ledger table
        Schema::create('cash_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_account_id')->constrained('cash_accounts')->onDelete('cascade');
            $table->integer('amount');
            $table->string('tipe', 15); // 'inflow', 'outflow', 'transfer'
            $table->string('kategori', 50);
            
            // Nullable relations
            $table->foreignId('sale_id')->nullable()->constrained('sales')->onDelete('cascade');
            $table->foreignId('supplier_payment_id')->nullable()->constrained('supplier_payments')->onDelete('cascade');
            $table->foreignId('purchase_return_settlement_id')->nullable()->constrained('purchase_return_settlements')->onDelete('cascade');
            $table->foreignId('stock_receiving_id')->nullable()->constrained('stock_receivings')->onDelete('cascade');
            $table->foreignId('cash_drawer_session_id')->nullable()->constrained('cash_drawer_sessions')->onDelete('cascade');
            $table->foreignId('cash_drawer_movement_id')->nullable()->constrained('cash_drawer_movements')->onDelete('cascade');
            $table->timestamps();

            $table->index('cash_account_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cash_ledger');
        Schema::dropIfExists('purchase_return_settlements');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
    }
};
