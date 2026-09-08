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
        DB::statement('UPDATE manual_journal_lines SET debit = ROUND(debit), credit = ROUND(credit)');
        DB::statement('UPDATE general_ledger SET debit = ROUND(debit), credit = ROUND(credit)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Round operation is irreversible
    }
};
