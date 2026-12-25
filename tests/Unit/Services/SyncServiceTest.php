<?php

use App\DTOs\SyncResult;
use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\Setting;
use App\Models\Stream;
use App\Models\StreamAlertTracking;
use App\Models\TrackedChannel;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Services\TwitchTrackerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function makeTwitchStream(array $overrides = []): array
{
    return array_merge([
        'id' => (string) fake()->unique()->numberBetween(100000, 9999999),
        'user_id' => '12345',
        'user_login' => 'teststreamer',
        'user_name' => 'TestStreamer',
        'game_id' => '12345',
        'game_name' => 'Test Game',
        'title' => 'Test stream title',
        'viewer_count' => 500,
        'language' => 'en',
        'thumbnail_url' => 'https://example.com/thumb.jpg',
        'started_at' => now()->subHour()->toIso8601String(),
        'tags' => ['English'],
        'is_mature' => false,
    ], $overrides);
}

// syncCategory()

test('syncCategory creates new streams from Twitch data', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->with($category->twitch_id, [])->andReturn([makeTwitchStream()]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $result = $sync->syncCategory($category);

    expect($result['new'])->toBe(1)
        ->and(Stream::count())->toBe(1);
});

test('streams are stored while no other sync of the account can store any', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([makeTwitchStream()]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $free = null;
    Stream::created(function () use ($category, &$free) {
        $free = Cache::lock(SyncService::storeLockKey((int) $category->owner_id), 5)->get();
    });

    app(SyncService::class)->syncCategory($category);

    expect($free)->toBeFalse()
        ->and(Cache::lock(SyncService::storeLockKey((int) $category->owner_id), 5)->get())->toBeTrue();
});

test('syncCategory updates existing streams', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    $stream = Stream::factory()->forCategory($category)->create(['twitch_id' => '999']);

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([
        makeTwitchStream(['id' => '999', 'title' => 'Updated title']),
    ]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $result = $sync->syncCategory($category);

    expect($result['updated'])->toBe(1)
        ->and($stream->fresh()->title)->toBe('Updated title');
});

test('syncCategory skips streams below min_viewers filter', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->withLocalFilters(minViewers: 1000)->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([
        makeTwitchStream(['viewer_count' => 50]),
    ]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $result = $sync->syncCategory($category);

    expect($result['new'])->toBe(0)
        ->and(Stream::count())->toBe(0);
});

test('syncCategory skips streams with wrong language', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->withLocalFilters(0, ['en'])->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([
        makeTwitchStream(['language' => 'pl']),
    ]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $result = $sync->syncCategory($category);

    expect(Stream::count())->toBe(0);
});

test('syncCategory skips streams with offline thumbnail', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([
        makeTwitchStream(['thumbnail_url' => 'https://static-cdn.jtvnw.net/ttv-static/404_preview-440x248.jpg']),
    ]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $sync->syncCategory($category);

    expect(Stream::count())->toBe(0);
});

test('syncCategory skips blacklisted channels', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    BlacklistRule::factory()->channel('badstreamer')->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([
        makeTwitchStream(['user_login' => 'badstreamer']),
    ]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $sync->syncCategory($category);

    expect(Stream::count())->toBe(0);
});

test('syncCategory skips blacklisted keywords in title', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    BlacklistRule::factory()->keyword('gambling')->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([
        makeTwitchStream(['title' => 'Come watch gambling streams']),
    ]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $sync->syncCategory($category);

    expect(Stream::count())->toBe(0);
});

test('syncCategory skips blacklisted tags', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    BlacklistRule::factory()->tag('gambling')->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([
        makeTwitchStream(['tags' => ['Gambling', 'English']]),
    ]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $sync->syncCategory($category);

    expect(Stream::count())->toBe(0);
});

test('syncCategory creates stream_online HistoryEvent for new streams', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([makeTwitchStream()]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $sync->syncCategory($category);

    $this->assertDatabaseHas('history_events', ['type' => 'stream_online']);
});

test('syncCategory handles Twitch API exception gracefully', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();

    $twitch->shouldReceive('getAllStreamsForCategory')->andThrow(new Exception('API error'));

    $sync = app(SyncService::class);
    $result = $sync->syncCategory($category);

    expect($result['new'])->toBe(0)
        ->and($result['updated'])->toBe(0);
});

// sync()

test('sync marks missing streams with missing_since on first absence', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    Stream::factory()->forCategory($category)->create(['twitch_id' => 'old_stream']);

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([
        makeTwitchStream(['id' => 'new_stream']),
    ]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $result = $sync->sync();

    // Grace period: stream still in DB but marked missing
    expect($result->endedStreams)->toBe(0);
    $this->assertDatabaseHas('streams', ['twitch_id' => 'old_stream']);
    expect(Stream::where('twitch_id', 'old_stream')->first()->missing_since)->not->toBeNull();
});

test('sync removes streams after grace period expires', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    Stream::factory()->forCategory($category)->create([
        'twitch_id' => 'old_stream',
        'missing_since' => now()->subMinutes(20),
    ]);

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $result = $sync->sync();

    expect($result->endedStreams)->toBe(1);
    $this->assertDatabaseHas('history_events', ['type' => 'stream_offline', 'stream_twitch_id' => 'old_stream']);
    $this->assertDatabaseMissing('streams', ['twitch_id' => 'old_stream']);
});

test('sync creates sync_completed HistoryEvent', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    Category::factory()->create(); // the event is recorded for every account that tracks something

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $sync->sync();

    $this->assertDatabaseHas('history_events', ['type' => 'sync_completed']);
});

test('sync updates last_sync_at setting', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $sync->sync();

    expect(Setting::get('last_sync_at'))->not->toBeNull();
});

test('sync records when the scan started, not when it ended', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    Category::factory()->create();
    $this->travelTo(now()->parse('2026-11-19T12:00:00+00:00'));

    // The scan takes 20 seconds; that must not delay the next one.
    $twitch->shouldReceive('getAllStreamsForCategory')->andReturnUsing(function () {
        $this->travel(20)->seconds();

        return [];
    });
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    app(SyncService::class)->sync();

    expect(Setting::get('last_sync_at'))->toBe('2026-11-19T12:00:00+00:00');
});

test('sync returns SyncResult DTO', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $result = $sync->sync();

    expect($result)->toBeInstanceOf(SyncResult::class)
        ->and($result->durationSeconds)->toBeFloat();
});

// syncTrackedChannels()

test('syncTrackedChannels returns empty result when no channels are followed', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $sync = app(SyncService::class);

    $result = $sync->syncTrackedChannels(testOwner());

    expect($result['new'])->toBe(0);
});

test('syncTrackedChannels creates streams for tracked channels', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $tracker = $this->mock(TwitchTrackerService::class);
    $tracker->shouldReceive('getAvgViewers')->andReturn(null);
    TrackedChannel::factory()->create(['user_login' => 'trackeduser']);

    $twitch->shouldReceive('getStreamsByUsers')->with(['trackeduser'], Mockery::any())->andReturn([
        makeTwitchStream(['user_login' => 'trackeduser']),
    ]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $sync = app(SyncService::class);
    $result = $sync->syncTrackedChannels(testOwner());

    expect($result['new'])->toBe(1)
        ->and(Stream::count())->toBe(1);
});

test('a rule for any category fires for a followed channel in a category that is not followed', function () {
    $this->mock(TwitchTrackerService::class);
    $twitch = $this->mock(TwitchGqlService::class);
    $followed = Category::factory()->create(['twitch_id' => '1']);
    TrackedChannel::factory()->create(['user_login' => 'trackeduser']);
    $any = AlertRule::factory()->create();
    AlertRule::factory()->create(['category_ids' => [$followed->id]]);

    $twitch->shouldReceive('getStreamsByUsers')->andReturn([makeTwitchStream(['user_login' => 'trackeduser', 'game_id' => '999'])]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    $result = app(SyncService::class)->syncTrackedChannels(testOwner());

    expect($result['alerts'])->toBe(1)
        ->and(StreamAlertTracking::pluck('alert_rule_id')->all())->toBe([$any->id]);
});

// Streams that drop below the scanned depth of a category listing

function missingStreamSetup(array $confirmation, ?Throwable $throws = null): array
{
    $twitch = Mockery::mock(TwitchGqlService::class);
    app()->instance(TwitchGqlService::class, $twitch);
    app()->instance(TwitchTrackerService::class, Mockery::mock(TwitchTrackerService::class));
    $category = Category::factory()->create();
    Stream::factory()->forCategory($category)->create([
        'twitch_id' => 'deep_stream', 'user_login' => 'deepstreamer', 'missing_since' => now()->subMinutes(20),
    ]);

    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $expectation = $twitch->shouldReceive('getStreamsByUsers')->with(['deepstreamer'], Mockery::any());
    $throws ? $expectation->andThrow($throws) : $expectation->andReturn($confirmation);

    return [$category, app(SyncService::class)->sync()];
}

test('a missing stream still live in its category is kept without an offline event or alert', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    Stream::factory()->forCategory($category)->create(['twitch_id' => 'deep_stream', 'user_login' => 'deepstreamer', 'missing_since' => now()->subMinutes(20)]);
    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->once()->with(['deepstreamer'], Mockery::any())->andReturn([
        makeTwitchStream(['id' => 'deep_stream', 'user_login' => 'deepstreamer', 'game_id' => $category->twitch_id, 'viewer_count' => 42]),
    ]);

    $result = app(SyncService::class)->sync();

    expect($result->endedStreams)->toBe(0)->and($result->newStreams)->toBe(0)->and($result->alertsTriggered)->toBe(0);
    $kept = Stream::where('twitch_id', 'deep_stream')->first();
    expect($kept)->not->toBeNull()->and($kept->missing_since)->toBeNull()->and($kept->viewer_count)->toBe(42);
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
});

test('the offline event of a followed channel names what it played when that category is not followed', function () {
    $this->mock(TwitchTrackerService::class);
    $this->mock(TwitchGqlService::class)->shouldReceive('getStreamsByUsers')->andReturn([]);
    TrackedChannel::factory()->create(['user_login' => 'someone']);
    Stream::factory()->create(['category_id' => null, 'user_login' => 'someone', 'game_name' => 'Chess', 'missing_since' => now()->subMinutes(20)]);

    app(SyncService::class)->sync();

    $this->assertDatabaseHas('history_events', ['type' => 'stream_offline', 'category_name' => 'Chess']);
});

test('a missing stream that is really offline is ended', function () {
    [, $result] = missingStreamSetup([]);

    expect($result->endedStreams)->toBe(1);
    $this->assertDatabaseHas('history_events', ['type' => 'stream_offline', 'stream_twitch_id' => 'deep_stream']);
    $this->assertDatabaseMissing('streams', ['twitch_id' => 'deep_stream']);
});

test('a missing stream that moved to another category is removed without an offline event', function () {
    [, $result] = missingStreamSetup([
        makeTwitchStream(['id' => 'deep_stream', 'user_login' => 'deepstreamer', 'game_id' => 'another-game']),
    ]);

    expect($result->endedStreams)->toBe(1);
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
    $this->assertDatabaseMissing('streams', ['twitch_id' => 'deep_stream']);
});

test('when the confirmation lookup fails, nothing is ended', function () {
    [, $result] = missingStreamSetup([], new TwitchUnavailable('down'));

    expect($result->endedStreams)->toBe(0);
    $this->assertDatabaseHas('streams', ['twitch_id' => 'deep_stream']);
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
});

function belowDepthSetup(array $streamAttrs = [], array $categoryAttrs = []): array
{
    $twitch = Mockery::mock(TwitchGqlService::class);
    app()->instance(TwitchGqlService::class, $twitch);
    app()->instance(TwitchTrackerService::class, Mockery::mock(TwitchTrackerService::class));
    $category = Category::factory()->create($categoryAttrs);
    Stream::factory()->forCategory($category)->create(array_merge(
        ['twitch_id' => 'deep_stream', 'user_login' => 'deepstreamer', 'language' => 'de', 'missing_since' => null],
        $streamAttrs,
    ));
    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    return [$twitch, $category];
}

test('a restarted broadcast (new stream id) ends the old row as offline', function () {
    [$twitch, $category] = belowDepthSetup(['missing_since' => now()->subMinutes(20)]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([
        makeTwitchStream(['id' => 'new_broadcast', 'user_login' => 'deepstreamer', 'game_id' => $category->twitch_id]),
    ]);

    $result = app(SyncService::class)->sync();

    expect($result->endedStreams)->toBe(1);
    $this->assertDatabaseMissing('streams', ['twitch_id' => 'deep_stream']);
    $this->assertDatabaseHas('history_events', ['type' => 'stream_offline', 'stream_twitch_id' => 'deep_stream']);
});

test('a missing stream the language filter no longer allows is removed without an offline event', function () {
    [$twitch, $category] = belowDepthSetup(categoryAttrs: ['use_global_filters' => false, 'filter_source' => 'custom', 'languages' => ['fr']]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([
        makeTwitchStream(['id' => 'deep_stream', 'user_login' => 'deepstreamer', 'game_id' => $category->twitch_id, 'language' => 'de']),
    ]);

    $result = app(SyncService::class)->sync();

    expect($result->endedStreams)->toBe(1);
    $this->assertDatabaseMissing('streams', ['twitch_id' => 'deep_stream']);
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
});

test('a missing stream of a paused category is removed without an offline event', function () {
    $twitch = Mockery::mock(TwitchGqlService::class);
    app()->instance(TwitchGqlService::class, $twitch);
    app()->instance(TwitchTrackerService::class, Mockery::mock(TwitchTrackerService::class));
    $active = Category::factory()->create();
    $paused = Category::factory()->create(['is_active' => false]);
    Stream::factory()->forCategory($paused)->create(['twitch_id' => 'paused_stream', 'user_login' => 'pausedstreamer']);
    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([
        makeTwitchStream(['id' => 'paused_stream', 'user_login' => 'pausedstreamer', 'game_id' => $paused->twitch_id]),
    ]);

    app(SyncService::class)->sync();

    $this->assertDatabaseMissing('streams', ['twitch_id' => 'paused_stream']);
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
});

test('a below-depth live stream that passes the filters stays visible on every run', function () {
    [$twitch, $category] = belowDepthSetup();
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([
        makeTwitchStream(['id' => 'deep_stream', 'user_login' => 'deepstreamer', 'game_id' => $category->twitch_id, 'language' => 'de', 'viewer_count' => 7]),
    ]);

    foreach (range(1, 4) as $run) {
        app(SyncService::class)->sync();
        $stream = Stream::where('twitch_id', 'deep_stream')->first();
        expect($stream)->not->toBeNull()->and($stream->missing_since)->toBeNull()->and($stream->viewer_count)->toBe(7);
    }
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
});

test('when Twitch cannot confirm a first miss, the stream stays visible', function () {
    [$twitch] = belowDepthSetup();
    $twitch->shouldReceive('getStreamsByUsers')->andThrow(new TwitchUnavailable('down'));

    $result = app(SyncService::class)->sync();

    expect($result->endedStreams)->toBe(0);
    expect(Stream::where('twitch_id', 'deep_stream')->first()->missing_since)->toBeNull();
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
});

test('a followed channel outside the categories stays visible when the channel lookup fails', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    TrackedChannel::factory()->create(['user_login' => 'loosestreamer']);
    Stream::factory()->create(['twitch_id' => 'loose_stream', 'user_login' => 'loosestreamer', 'category_id' => null, 'missing_since' => null]);
    $twitch->shouldReceive('getStreamsByUsers')->andThrow(new TwitchUnavailable('down'));
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);

    app(SyncService::class)->sync();

    expect(Stream::where('twitch_id', 'loose_stream')->first()->missing_since)->toBeNull();
});

test('an uncategorised stream past grace is kept when the confirmation lookup fails', function () {
    $twitch = Mockery::mock(TwitchGqlService::class);
    app()->instance(TwitchGqlService::class, $twitch);
    app()->instance(TwitchTrackerService::class, Mockery::mock(TwitchTrackerService::class));
    Stream::factory()->create(['twitch_id' => 'loose_stream', 'user_login' => 'loosestreamer', 'category_id' => null, 'missing_since' => now()->subMinutes(20)]);
    $twitch->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andThrow(new TwitchUnavailable('down'));

    $result = app(SyncService::class)->sync();

    expect($result->endedStreams)->toBe(0);
    $this->assertDatabaseHas('streams', ['twitch_id' => 'loose_stream']);
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
});

test('a below-depth stream whose title is now blacklisted is removed without an offline event', function () {
    [$twitch, $category] = belowDepthSetup();
    BlacklistRule::factory()->keyword('gambling')->create();
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([
        makeTwitchStream(['id' => 'deep_stream', 'user_login' => 'deepstreamer', 'game_id' => $category->twitch_id, 'language' => 'de', 'title' => 'gambling night']),
    ]);

    $result = app(SyncService::class)->sync();

    expect($result->endedStreams)->toBe(1);
    $this->assertDatabaseMissing('streams', ['twitch_id' => 'deep_stream']);
    $this->assertDatabaseMissing('history_events', ['type' => 'stream_offline']);
});

test('a channel that Twitch could not look up stays as it is while the rest of the answer counts', function (mixed $entry, array $path) {
    $this->mock(TwitchTrackerService::class);
    $gone = ['category_id' => null, 'missing_since' => now()->subMinutes(20)];
    foreach (['failed', 'offline'] as $login) {
        TrackedChannel::factory()->create(['user_login' => $login]);
        Stream::factory()->create(['twitch_id' => "{$login}_new", 'user_login' => $login, 'category_id' => null, 'missing_since' => null]);
        Stream::factory()->create(['twitch_id' => "{$login}_old", 'user_login' => $login, ...$gone]);
    }
    Http::fake(['gql.twitch.tv/*' => function ($request) use ($entry, $path) {
        $logins = $request['variables']['logins'] ?? [];
        $at = array_search('failed', $logins, true);

        return Http::response([
            'data' => ['users' => array_map(fn (string $login) => $login === 'failed' ? $entry : ['id' => '1', 'login' => $login, 'stream' => null], $logins)],
            'errors' => $at === false ? [] : [['message' => 'service timeout', 'path' => ['users', $at, ...$path]]],
        ]);
    }]);

    app(SyncService::class)->sync();

    expect(Stream::where('twitch_id', 'failed_new')->sole()->missing_since)->toBeNull()
        ->and(Stream::where('twitch_id', 'failed_old')->exists())->toBeTrue()
        ->and(Stream::where('twitch_id', 'offline_new')->sole()->missing_since)->not->toBeNull()
        ->and(Stream::where('twitch_id', 'offline_old')->exists())->toBeFalse();
})->with([
    'its account' => [null, []],
    'its stream' => [['id' => '2', 'login' => 'failed', 'stream' => null], ['stream']],
    'a part of its stream' => [['id' => '2', 'login' => 'failed', 'stream' => null], ['stream', 'id']],
]);
