<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // ponytail: manual_journal.transaction_date becomes datetime so Buku Besar can sort
    // intra-day by real time (the date-only column made same-day entries order ambiguously).
    public function up(): void
    {
        Schema::table('manual_journals', function (Blueprint $table) {
            $table->dateTime('transaction_date')->change();
        });
    }

    public function down(): void
    {
        Schema::table('manual_journals', function (Blueprint $table) {
            $table->date('transaction_date')->change();
        });
    }
};
