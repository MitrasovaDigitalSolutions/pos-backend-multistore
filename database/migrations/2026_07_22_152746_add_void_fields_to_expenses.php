<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->string('status')->default('completed')->after('user_uid');
            $table->text('catatan_void')->nullable()->after('status');
            $table->uuid('void_by_uid')->nullable()->after('catatan_void');
            $table->timestamp('voided_at')->nullable()->after('void_by_uid');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropColumn(['status', 'catatan_void', 'void_by_uid', 'voided_at']);
        });
    }
};