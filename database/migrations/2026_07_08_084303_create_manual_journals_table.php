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
        // SQLite skips making users.uid the PK (UUID migration guards that out),
        // so the FK below would fail with "foreign key mismatch". Ensure uid is unique-indexed.
        if (Schema::getConnection()->getDriverName() === 'sqlite'
            && !collect(Schema::getIndexes('users'))->contains(fn($i) => in_array('uid', $i['columns']) && ($i['unique'] || $i['primary']))) {
            Schema::table('users', fn(Blueprint $t) => $t->unique('uid'));
        }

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
