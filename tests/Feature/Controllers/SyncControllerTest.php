<?php

use App\DTOs\SyncResult;
use App\Models\Category;
use App\Models\HistoryEvent;
use App\Models\Setting;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Models\User;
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
    TrackedChannel::factory()->create();
    Stream::factory()->count(3)->create(['category_id' => $category->id]);
    // Not kept: a stream gone missing, and one of a paused category (the All categories badge leaves both out).
    Stream::factory()->create(['category_id' => $category->id, 'missing_since' => now()]);
    Stream::factory()->create(['category_id' => Category::factory()->inactive()->create()->id]);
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

test('sync status reports failed, then partial, then ok', function () {
    $this->travelTo(now()->startOfMinute());
    Category::factory()->create(['is_active' => true]);
    Category::factory()->create(['is_active' => true]);

    $gql = fn (callable $categories) => $this->mock(TwitchGqlService::class, function ($mock) use ($categories) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturnUsing($categories);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    // The sync itself throws: failed.
    $gql(fn () => throw new Error('Twitch exploded'));
    expect(fn () => app(SyncService::class)->syncAccount(testOwner()))->toThrow(Error::class);
    $this->getJson('/sync/status')->assertOk()
        ->assertJsonPath('last_result.status', 'failed')
        ->assertJsonPath('last_result.message', 'Twitch exploded');

    // Some fetches fail while the rest syncs: partial.
    $this->travel(5)->seconds();
    $gql(fn () => throw new RuntimeException('Twitch said no'));
    app(SyncService::class)->syncAccount(testOwner());
    $this->travel(5)->seconds();
    $this->getJson('/sync/status')->assertOk()
        ->assertJsonPath('last_result.status', 'partial')
        ->assertJsonPath('last_result.message', fn ($m) => str_contains($m, '2 categories could not be fetched') && str_contains($m, 'Twitch said no'));

    // A clean sync clears it.
    $this->travel(5)->seconds();
    $gql(fn () => []);
    app(SyncService::class)->syncAccount(testOwner());
    $this->getJson('/sync/status')->assertOk()->assertJsonPath('last_result.status', 'ok');
});

test('POST /sync answers JSON when asked to', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->postJson('/sync')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('message', 'Sync complete: 0 new, 0 updated, 0 ended.');
});

test('POST /sync says what Twitch did not answer for', function () {
    Category::factory()->create(['is_active' => true]);
    TrackedChannel::factory()->create();
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andThrow(new RuntimeException('down'));
        $mock->shouldReceive('getStreamsByUsers')->andThrow(new RuntimeException('down'));
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
    $message = 'Twitch did not answer for 1 category and the channel lookup. The rest is synced: 0 new, 0 updated, 0 ended.';

    $this->postJson('/sync')->assertOk()->assertExactJson(['ok' => false, 'message' => $message]);
    $this->post('/sync')->assertRedirect()->assertSessionHas('error', $message)->assertSessionMissing('success');
});

test('every account can sync its own streams and see how that went', function () {
    $this->actingAs(User::factory()->create());
    $this->mock(SyncService::class)->shouldReceive('syncAccount')->once()->andReturn(new SyncResult(1, 0, 0, 0, 0.1));

    $this->postJson('/sync')->assertOk()->assertJson(['ok' => true]);
    $this->getJson('/sync/status')->assertOk()->assertJsonPath('auto_sync_enabled', true);
});
