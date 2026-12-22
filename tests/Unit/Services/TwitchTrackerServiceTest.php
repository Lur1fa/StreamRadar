<?php

use App\Models\ChannelStats;
use App\Services\TwitchTrackerService;
use Illuminate\Support\Facades\Http;

test('fetches avg_viewers from TwitchTracker API', function () {
    Http::fake([
        'twitchtracker.com/*' => Http::response(['avg_viewers' => 1500], 200),
    ]);

    $service = new TwitchTrackerService;
    $avg = $service->getAvgViewers('teststreamer');

    expect($avg)->toBe(1500);
    $this->assertDatabaseHas('channel_stats', ['user_login' => 'teststreamer', 'avg_viewers' => 1500]);
});

test('returns cached value when fresh', function () {
    ChannelStats::create(['user_login' => 'cached', 'avg_viewers' => 300, 'fetched_at' => now()]);

    Http::fake(); // Should NOT be called

    $service = new TwitchTrackerService;
    $avg = $service->getAvgViewers('cached');

    expect($avg)->toBe(300);
    Http::assertNothingSent();
});

test('refetches when cache is stale (older than 24h)', function () {
    ChannelStats::create(['user_login' => 'stale', 'avg_viewers' => 100, 'fetched_at' => now()->subHours(25)]);

    Http::fake([
        'twitchtracker.com/*' => Http::response(['avg_viewers' => 200], 200),
    ]);

    $service = new TwitchTrackerService;
    $avg = $service->getAvgViewers('stale');

    expect($avg)->toBe(200);
});

test('returns cached value on HTTP error (404/500)', function () {
    ChannelStats::create(['user_login' => 'error', 'avg_viewers' => 50, 'fetched_at' => now()->subHours(25)]);

    Http::fake([
        'twitchtracker.com/*' => Http::response(null, 404),
    ]);

    $service = new TwitchTrackerService;
    $avg = $service->getAvgViewers('error');

    // Falls back to cached value
    expect($avg)->toBe(50);
});

test('returns null when no cache and API fails', function () {
    Http::fake([
        'twitchtracker.com/*' => Http::response(null, 500),
    ]);

    $service = new TwitchTrackerService;
    $avg = $service->getAvgViewers('unknown');

    expect($avg)->toBeNull();
});

test('returns null when API response has no avg_viewers key', function () {
    Http::fake([
        'twitchtracker.com/*' => Http::response(['some_other_field' => 123], 200),
    ]);

    $service = new TwitchTrackerService;
    $avg = $service->getAvgViewers('nodata');

    expect($avg)->toBeNull();
    $this->assertDatabaseHas('channel_stats', ['user_login' => 'nodata', 'avg_viewers' => null]);
});

test('returns cached value on connection exception', function () {
    ChannelStats::create(['user_login' => 'timeout', 'avg_viewers' => 75, 'fetched_at' => now()->subHours(25)]);

    Http::fake([
        'twitchtracker.com/*' => fn () => throw new Exception('Connection timeout'),
    ]);

    $service = new TwitchTrackerService;
    $avg = $service->getAvgViewers('timeout');

    expect($avg)->toBe(75);
});

test('getAvgViewersBulk fetches only stale entries', function () {
    ChannelStats::create(['user_login' => 'fresh', 'avg_viewers' => 100, 'fetched_at' => now()]);
    // 'stale' has no entry

    Http::fake([
        'twitchtracker.com/api/channels/summary/stale' => Http::response(['avg_viewers' => 50], 200),
    ]);

    $service = new TwitchTrackerService;
    $result = $service->getAvgViewersBulk(['fresh', 'stale']);

    expect($result['fresh'])->toBe(100)
        ->and($result['stale'])->toBe(50);

    // Only 1 HTTP call (for 'stale', not 'fresh')
    Http::assertSentCount(1);
});

test('normalizes login to lowercase', function () {
    Http::fake([
        'twitchtracker.com/*' => Http::response(['avg_viewers' => 999], 200),
    ]);

    $service = new TwitchTrackerService;
    $service->getAvgViewers('MixedCase');

    $this->assertDatabaseHas('channel_stats', ['user_login' => 'mixedcase']);
});

test('stops asking for a while after three failures in a row', function () {
    Http::fake(['twitchtracker.com/*' => Http::response(null, 503)]);
    $logins = array_map(fn ($i) => "streamer{$i}", range(1, 10));

    $result = (new TwitchTrackerService)->getAvgViewersBulk($logins);
    (new TwitchTrackerService)->getAvgViewersBulk($logins);

    expect($result)->toBe(array_fill_keys($logins, null));
    Http::assertSentCount(3);
});

test('uses the last known value while it is not asking', function () {
    ChannelStats::create(['user_login' => 'known', 'avg_viewers' => 80, 'fetched_at' => now()->subHours(25)]);
    Http::fake(['twitchtracker.com/*' => Http::response(null, 503)]);

    $result = (new TwitchTrackerService)->getAvgViewersBulk(['a', 'b', 'c', 'known']);

    expect($result['known'])->toBe(80);
    Http::assertSentCount(3);
});

test('asks again after ten minutes', function () {
    Http::fake(['twitchtracker.com/*' => Http::sequence()->pushStatus(503)->pushStatus(503)->pushStatus(503)->push(['avg_viewers' => 40])]);
    (new TwitchTrackerService)->getAvgViewersBulk(['a', 'b', 'c']);

    $this->travel(11)->minutes();

    expect((new TwitchTrackerService)->getAvgViewers('a'))->toBe(40);
});

test('an answer resets the count of failures', function () {
    Http::fake(['twitchtracker.com/*' => Http::sequence()
        ->pushStatus(503)->pushStatus(503)->push(['avg_viewers' => 1])->pushStatus(503)->push(['avg_viewers' => 2])]);

    $result = (new TwitchTrackerService)->getAvgViewersBulk(['a', 'b', 'c', 'd', 'e']);

    expect($result)->toBe(['a' => null, 'b' => null, 'c' => 1, 'd' => null, 'e' => 2]);
});

test('a channel TwitchTracker does not know is asked about once a day', function () {
    Http::fake(['twitchtracker.com/*' => Http::response(null, 404)]);

    (new TwitchTrackerService)->getAvgViewersBulk(['a', 'b', 'c', 'd']);
    (new TwitchTrackerService)->getAvgViewersBulk(['a', 'b', 'c', 'd']);

    Http::assertSentCount(4);
});
