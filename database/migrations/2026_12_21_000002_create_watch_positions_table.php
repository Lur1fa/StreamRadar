<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watch_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('video_id', 20);
            $table->unsignedInteger('position');
            $table->unsignedInteger('length');
            $table->string('title', 500);
            $table->string('channel_login', 50);
            $table->string('channel_name', 100);
            $table->string('thumbnail_url', 500)->nullable();
            $table->timestamps();
            $table->unique(['owner_id', 'video_id']);
            $table->index(['owner_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watch_positions');
    }
};
