<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

function pruneEvent(): ?object
{
    return collect(app(Schedule::class)->events())
        ->first(fn ($event) => $event->description === 'cache:prune-expired');
}

test('the expired cache rows are pruned hourly when the cache is the database store', function () {
    config(['cache.default' => 'database']);

    $event = pruneEvent();

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 * * * *')
        ->and($event->filtersPass(app()))->toBeTrue();
});

test('pruning deletes expired rows and keeps live ones', function () {
    config(['cache.default' => 'database']);
    $table = config('cache.stores.database.table', 'cache');

    DB::table($table)->insert([
        ['key' => 'old', 'value' => 'x', 'expiration' => now()->subMinute()->timestamp],
        ['key' => 'live', 'value' => 'x', 'expiration' => now()->addHour()->timestamp],
    ]);

    pruneEvent()->run(app());

    expect(DB::table($table)->pluck('key')->all())->toBe(['live']);
});

test('nothing runs for other cache stores', function () {
    config(['cache.default' => 'array']);

    expect(pruneEvent()->filtersPass(app()))->toBeFalse();
});
