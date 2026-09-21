<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_licenses', function (Blueprint $table) {
            $table->uuid('uid')->primary();
            $table->string('license_key')->unique();
            $table->string('license_secret');
            $table->string('instance_name')->nullable();
            $table->string('domain_instance')->nullable();
            $table->string('subscription_type')->default('starter');
            $table->string('status')->default('active'); // active, grace_period, expired, suspended
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('grace_period_days')->default(7);
            $table->json('active_addons')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_licenses');
    }
};
