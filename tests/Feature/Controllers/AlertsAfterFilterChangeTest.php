<?php

use App\Models\AlertDelivery;
use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use App\Services\TwitchTrackerService;
use App\Services\TwitchUserLookup;

// A change to filters or followed channels fetches at once. It must not alert for streams that appear because of the
// change, and must not swallow the alert for one that went live since the last sync.

function justWentLive(string $login, array $attributes = []): array
{
    return [
        'id' => "stream-{$login}", 'user_id' => "user-{$login}", 'user_login' => $login, 'user_name' => $login,
        'game_id' => '100', 'game_name' => 'Chess', 'title' => 'Live', 'viewer_count' => 500, 'language' => 'en',
        'thumbnail_url' => 'https://example.com/t.jpg', 'started_at' => now()->toIso8601String(), 'tags' => [], 'is_mature' => false,
        ...$attributes,
    ];
}

/** Logins of the streams an alert is waiting for. */
function alertedLogins(): array
{
    return Stream::whereIn('id', AlertDelivery::pluck('stream_id'))->orderBy('user_login')->pluck('user_login')->all();
}

beforeEach(function () {
    $this->actingAs(testOwner());
    destination('discord', [], ['webhook_url' => 'https://discord.com/api/webhooks/1/abc'], testOwner());
    AlertRule::factory()->create(['owner_id' => testOwner()->id, 'notify_discord' => true]);
    $this->mock(TwitchTrackerService::class)->shouldReceive('getAvgViewersBulk')->andReturn([]);
    $this->twitch = $this->mock(TwitchGqlService::class);
    $this->twitch->shouldReceive('getUsersByIds')->andReturn([]);
});

test('following a channel alerts for another followed channel, not for the new one', function () {
    TrackedChannel::factory()->create(['owner_id' => testOwner()->id, 'user_login' => 'alpha']);
    $this->twitch->shouldReceive('getStreamsByUsers')->andReturn([justWentLive('alpha'), justWentLive('beta')]);
    $this->mock(TwitchUserLookup::class)->shouldReceive('find')
        ->andReturn(['id' => 'user-beta', 'login' => 'beta', 'display_name' => 'beta', 'profile_image_url' => null]);

    $this->post('/tracking/channels', ['user_login' => 'beta'])->assertSessionHas('success');

    expect(Stream::count())->toBe(2)->and(alertedLogins())->toBe(['alpha']);
});

test('following a category alerts only for channels that were followed before', function () {
    TrackedChannel::factory()->create(['owner_id' => testOwner()->id, 'user_login' => 'alpha']);
    $this->twitch->shouldReceive('getAllStreamsForCategory')->andReturn([justWentLive('alpha'), justWentLive('beta')]);

    $this->post('/tracking/categories', ['twitch_id' => '100', 'name' => 'Chess'])->assertSessionHas('success');

    expect(Stream::count())->toBe(2)->and(alertedLogins())->toBe(['alpha']);
});

test('changing the filters of a category alerts for what the old ones let through too', function () {
    $category = Category::factory()->create(['owner_id' => testOwner()->id, 'twitch_id' => '100', 'filter_source' => 'custom', 'use_global_filters' => false, 'min_viewers' => 300]);
    $this->twitch->shouldReceive('getAllStreamsForCategory')->andReturn([justWentLive('large'), justWentLive('small', ['viewer_count' => 50])]);

    $this->put("/tracking/categories/{$category->id}", ['min_viewers' => 10])->assertSessionHas('success');

    expect(Stream::count())->toBe(2)->and(alertedLogins())->toBe(['large']);
});

test('unblocking alerts for what was not blocked', function () {
    foreach (['alpha', 'beta'] as $login) {
        TrackedChannel::factory()->create(['owner_id' => testOwner()->id, 'user_login' => $login]);
    }
    $block = BlacklistRule::factory()->create(['owner_id' => testOwner()->id, 'type' => 'tag', 'value' => 'rerun']);
    $this->twitch->shouldReceive('getStreamsByUsers')->andReturn([justWentLive('alpha'), justWentLive('beta', ['tags' => ['Rerun']])]);

    $this->delete("/blacklist/{$block->id}")->assertSessionHas('success');

    expect(Stream::count())->toBe(2)->and(alertedLogins())->toBe(['alpha']);
});

test('a stream that appeared silently does not alert at the next sync either', function () {
    $this->twitch->shouldReceive('getStreamsByUsers')->andReturn([justWentLive('beta')]);
    $this->mock(TwitchUserLookup::class)->shouldReceive('find')
        ->andReturn(['id' => 'user-beta', 'login' => 'beta', 'display_name' => 'beta', 'profile_image_url' => null]);

    $this->post('/tracking/channels', ['user_login' => 'beta'])->assertSessionHas('success');

    expect(app(SyncService::class)->sync()->alertsTriggered)->toBe(0)->and(Stream::count())->toBe(1);
});
