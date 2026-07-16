<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropUnique('members_email_unique');
            $table->dropUnique('members_nomor_telepon_unique');
        });

        Schema::table('members', function (Blueprint $table) {
            // ponytail: per-store unique — same email/phone allowed across different stores
            $table->unique(['email', 'store_uid']);
            $table->unique(['nomor_telepon', 'store_uid']);
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropUnique(['email', 'store_uid']);
            $table->dropUnique(['nomor_telepon', 'store_uid']);
        });

        Schema::table('members', function (Blueprint $table) {
            $table->unique('email');
            $table->unique('nomor_telepon');
        });
    }
};