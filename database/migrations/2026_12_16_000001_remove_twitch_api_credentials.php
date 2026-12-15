<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * StreamRadar talks to Twitch's public website API and needs no account: the
 * stored Twitch API credentials are deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->whereIn('key', Setting::RETIRED_KEYS)->delete();

        foreach (Setting::RETIRED_KEYS as $key) {
            Cache::forget("setting.{$key}");
        }
    }

    public function down(): void
    {
        // The deleted credentials cannot be restored.
    }
};
