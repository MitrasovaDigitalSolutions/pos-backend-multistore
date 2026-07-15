<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_stores', function (Blueprint $table) {
        $table->id();
        $table->string('user_uid', 36);
        $table->string('store_uid', 36);
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            
            $table->unique(['user_uid', 'store_uid']);
            $table->index('store_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_stores');
    }
};
