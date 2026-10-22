<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_licenses', function (Blueprint $table) {
            $table->string('business_type', 30)->default('retail')->after('subscription_type');
        });
    }

    public function down(): void
    {
        Schema::table('app_licenses', function (Blueprint $table) {
            $table->dropColumn('business_type');
        });
    }
};
