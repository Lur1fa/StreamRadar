<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_destinations', function (Blueprint $table) {
            $table->timestamp('failed_at')->nullable();
            $table->string('failure', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notification_destinations', function (Blueprint $table) {
            $table->dropColumn(['failed_at', 'failure']);
        });
    }
};
