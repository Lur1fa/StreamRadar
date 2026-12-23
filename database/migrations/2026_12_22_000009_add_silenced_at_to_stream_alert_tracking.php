<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stream_alert_tracking', function (Blueprint $table) {
            $table->timestamp('silenced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stream_alert_tracking', function (Blueprint $table) {
            $table->dropColumn('silenced_at');
        });
    }
};
