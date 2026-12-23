<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blacklist_rules', function (Blueprint $table) {
            $table->boolean('whole_word')->default(false);
            $table->boolean('case')->default(false);
            $table->boolean('regex')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('blacklist_rules', function (Blueprint $table) {
            $table->dropColumn(['whole_word', 'case', 'regex']);
        });
    }
};
