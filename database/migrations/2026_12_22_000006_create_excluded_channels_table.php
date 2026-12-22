<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('excluded_channels', function (Blueprint $table) {
            $table->string('login')->primary();
            $table->string('twitch_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excluded_channels');
    }
};
