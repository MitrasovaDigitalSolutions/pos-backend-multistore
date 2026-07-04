<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Partial Payments (Negative kembalian or partial nominal_bayar) -> Convert to Debt
        DB::statement("
            UPDATE sales 
            SET metode_pembayaran = 'debt', 
                cash_amount = nominal_bayar, 
                card_amount = 0, 
                debt_amount = (total - nominal_bayar), 
                kembalian = 0 
            WHERE cash_amount IS NULL 
              AND (kembalian < 0 OR (nominal_bayar > 0 AND nominal_bayar < total))
        ");

        // 2. Full Cash Payments (where nominal_bayar >= total)
        DB::statement("
            UPDATE sales 
            SET cash_amount = total, 
                card_amount = 0 
            WHERE cash_amount IS NULL 
              AND metode_pembayaran = 'cash' 
              AND nominal_bayar >= total
        ");

        // 3. Zero Nominal Bayar Cash Payments (cashier forgot to input nominal, but total > 0)
        DB::statement("
            UPDATE sales 
            SET cash_amount = total, 
                card_amount = 0 
            WHERE cash_amount IS NULL 
              AND metode_pembayaran = 'cash' 
              AND nominal_bayar = 0 
              AND total > 0
        ");

        // 4. Full Card Payments
        DB::statement("
            UPDATE sales 
            SET cash_amount = 0, 
                card_amount = total 
            WHERE card_amount IS NULL 
              AND metode_pembayaran = 'card'
        ");

        // 5. Catch all remaining NULLs (edge cases, total = 0, etc.)
        DB::statement("
            UPDATE sales 
            SET cash_amount = COALESCE(cash_amount, 0), 
                card_amount = COALESCE(card_amount, 0) 
            WHERE cash_amount IS NULL OR card_amount IS NULL
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Since this is a data backfill on existing rows, reverting it perfectly 
        // to NULL is difficult without knowing the exact previous state. 
        // But we can reset cash/card amounts to NULL for legacy rows.
        DB::statement("
            UPDATE sales 
            SET cash_amount = NULL, 
                card_amount = NULL 
            WHERE nomor_transaksi LIKE 'R43%'
        ");
    }
};
