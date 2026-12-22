<?php

use App\Services\ChannelRefresh;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// A sync that is killed never releases its lock, and the default lock lasts a day.
Schedule::command('streams:sync')
    ->everyMinute()
    ->withoutOverlapping(30)
    ->runInBackground();

Schedule::call(fn () => app(ChannelRefresh::class)->run())
    ->name('channels:refresh')
    ->dailyAt('04:30');

// Laravel's database cache store deletes an expired row only when that same key
// is read again, so rows for keys that are never requested again (chat replay
// windows, playlists) would stay forever.
Schedule::call(function () {
    DB::connection(config('cache.stores.database.connection'))
        ->table(config('cache.stores.database.table', 'cache'))
        ->where('expiration', '<=', now()->timestamp)
        ->delete();
})
    ->name('cache:prune-expired')
    ->hourly()
    ->when(fn () => config('cache.default') === 'database');
