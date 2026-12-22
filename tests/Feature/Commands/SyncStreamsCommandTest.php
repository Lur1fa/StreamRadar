<?php

use App\Models\Category;
use App\Models\Setting;
use App\Models\User;
use App\Services\Twitch\TwitchGqlService;
use Illuminate\Console\Scheduling\Schedule;

test('skips when auto_sync_enabled is disabled without --force', function () {
    Setting::set('auto_sync_enabled', '0');

    $this->mock(TwitchGqlService::class, function ($mock) {});

    $this->artisan('streams:sync')
        ->assertSuccessful();
});

test('runs sync with --force regardless of frequency', function () {
    Setting::set('last_sync_at', now()->toIso8601String());
    Setting::set('sync_frequency_minutes', '60');

    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->artisan('streams:sync --force')
        ->assertSuccessful();
});

function mockIdleTwitch(): void
{
    test()->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
}

test('skips until the frequency has passed since the last scan started', function () {
    Setting::set('sync_frequency_minutes', '5');
    Setting::set('last_sync_at', '2026-11-19T12:00:01+00:00');
    $this->travelTo(now()->parse('2026-11-19T12:04:59+00:00'));
    mockIdleTwitch();

    $this->artisan('streams:sync')
        ->expectsOutputToContain('Skipping')
        ->doesntExpectOutputToContain('Starting stream sync')
        ->assertSuccessful();
});

test('scans on the scheduler tick the frequency is reached, even if the last scan started late in its minute', function () {
    Setting::set('sync_frequency_minutes', '5');
    Setting::set('last_sync_at', '2026-11-19T12:00:01+00:00');
    $this->travelTo(now()->parse('2026-11-19T12:05:00+00:00'));
    mockIdleTwitch();

    $this->artisan('streams:sync')
        ->expectsOutputToContain('Starting stream sync')
        ->assertSuccessful();
});

test('a killed sync blocks the schedule for at most half an hour', function () {
    $sync = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'streams:sync'));

    expect($sync->withoutOverlapping)->toBeTrue()
        ->and($sync->expiresAt)->toBe(30);
});

test('fails when Twitch did not answer, so a script can tell', function () {
    Category::factory()->create(['is_active' => true, 'owner_id' => User::factory()->create()->id]);
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andThrow(new RuntimeException('down'));
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->artisan('streams:sync --force')
        ->expectsOutputToContain('Not fetched: 1 category')
        ->assertFailed();
});
