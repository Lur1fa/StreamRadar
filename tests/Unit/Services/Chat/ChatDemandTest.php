<?php

use App\Services\Chat\ChatDemand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(fn () => Cache::flush());
afterEach(fn () => Carbon::setTestNow());

test('touch records channels and wanted lists them', function () {
    $demand = new ChatDemand;
    $demand->touch('alpha');
    $demand->touch('beta');

    expect($demand->wanted())->toEqualCanonicalizing(['alpha', 'beta']);
});

test('entries older than max age expire', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $demand = new ChatDemand;
    $demand->touch('old');

    Carbon::setTestNow('2026-01-01 12:01:30');
    $demand->touch('fresh');
    expect($demand->wanted())->toEqualCanonicalizing(['old', 'fresh']);

    Carbon::setTestNow('2026-01-01 12:02:30');
    expect($demand->wanted())->toBe(['fresh']);
    expect($demand->wanted(10))->toBe([]);
});

test('touching again refreshes the entry', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $demand = new ChatDemand;
    $demand->touch('x');
    Carbon::setTestNow('2026-01-01 12:01:30');
    $demand->touch('x');
    Carbon::setTestNow('2026-01-01 12:03:00');

    expect($demand->wanted())->toBe(['x']);
});
