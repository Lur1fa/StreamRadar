<?php

use App\Services\AlertService;
use App\Services\SyncService;
use Illuminate\Support\Facades\Cache;

test('locks a killed sync left behind are free again after a start', function (string $store) {
    config(['cache.default' => $store]);
    $keys = [SyncService::storeLockKey(testOwner()->id), AlertService::sendLockKey(testOwner()->id)];
    foreach ($keys as $key) {
        expect(Cache::lock($key, 600)->get())->toBeTrue();
    }

    $this->artisan('locks:release')->assertSuccessful();

    foreach ($keys as $key) {
        expect(Cache::lock($key, 600)->get())->toBeTrue();
        Cache::lock($key)->forceRelease();
    }
})->with(['database', 'file']);
