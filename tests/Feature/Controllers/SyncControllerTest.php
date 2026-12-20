<?php

use App\Models\Category;
use App\Models\HistoryEvent;
use App\Models\Setting;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use Illuminate\Support\Carbon;

test('POST /sync triggers sync when Twitch configured', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->post('/sync')->assertRedirect();
});

test('GET /sync/status returns last sync info', function () {
    Setting::set('last_sync_at', '2026-03-26T12:00:00+00:00');
    Setting::set('sync_frequency_minutes', '10');

    $this->getJson('/sync/status')
        ->assertOk()
        ->assertJson([
            'last_sync_at' => '2026-03-26T12:00:00+00:00',
            'sync_frequency_minutes' => '10',
        ]);
});

test('sync status reports last, next and counts', function () {
    Setting::set('last_sync_at', now()->subMinutes(2)->toIso8601String());
    Setting::set('sync_frequency_minutes', '10');
    $category = Category::factory()->create(['is_active' => true]);
    Category::factory()->inactive()->create();
    TrackedChannel::factory()->create(['is_active' => true]);
    Stream::factory()->count(3)->create(['category_id' => $category->id]);
    HistoryEvent::createFor(testOwner(), [
        'type' => HistoryEvent::SYNC_COMPLETED,
        'metadata' => ['new' => 2, 'updated' => 1, 'ended' => 0, 'alerts' => 0, 'duration' => 1.5],
    ]);

    $json = $this->getJson('/sync/status')->assertOk()->json();

    expect($json['last_sync_at'])->toBeString()
        ->and($json['next_sync_at'])->toBeString()
        ->and(Carbon::parse($json['next_sync_at'])->isFuture())->toBeTrue()
        ->and($json['last_result'])->toMatchArray(['status' => 'ok'])
        ->and($json['last_result']['message'])->toBeString()
        ->and($json['categories_scanned'])->toBe(1)
        ->and($json['channels_scanned'])->toBe(1)
        ->and($json['streams_kept'])->toBe(3);
});

test('sync status is empty before the first sync', function () {
    $json = $this->getJson('/sync/status')->assertOk()->json();

    expect($json['last_sync_at'])->toBeNull()
        ->and($json['next_sync_at'])->toBeNull()
        ->and($json['last_result'])->toBeNull()
        ->and($json['streams_kept'])->toBe(0);
});

test('sync status reports a failed sync until a later success', function () {
    Category::factory()->create(['is_active' => true]);

    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andThrow(new RuntimeException('Twitch exploded'));
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    app(SyncService::class)->syncAccount(testOwner());

    $this->getJson('/sync/status')->assertOk()
        ->assertJsonPath('last_result.status', 'failed')
        ->assertJsonPath('last_result.message', 'Twitch exploded');

    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
    app(SyncService::class)->syncAccount(testOwner());

    $this->getJson('/sync/status')->assertOk()->assertJsonPath('last_result.status', 'ok');
});
