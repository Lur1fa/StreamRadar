<?php

use App\Models\AlertRule;
use App\Models\Category;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use App\Services\TwitchTrackerService;

function twitchStreamWithoutAvatar(string $id, string $login): array
{
    return [
        'id' => $id, 'user_id' => "u{$id}", 'user_login' => $login, 'user_name' => $login,
        'game_id' => '1', 'game_name' => 'Game', 'title' => 'Title', 'viewer_count' => 10,
        'language' => 'en', 'thumbnail_url' => 'https://example.com/t.jpg', 'tags' => [],
    ];
}

test('a full sync looks up missing avatars once, not after every category', function () {
    $user = regularUser();
    $first = Category::factory()->for($user, 'owner')->create();
    $second = Category::factory()->for($user, 'owner')->create();

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getAllStreamsForCategory')->with($first->twitch_id, [])->andReturn([twitchStreamWithoutAvatar('1', 'one')]);
    $twitch->shouldReceive('getAllStreamsForCategory')->with($second->twitch_id, [])->andReturn([twitchStreamWithoutAvatar('2', 'two')]);
    $twitch->shouldReceive('getUsersByIds')->once()->andReturn([
        ['id' => 'u1', 'profile_image_url' => 'https://static-cdn.jtvnw.net/one.png'],
        ['id' => 'u2', 'profile_image_url' => 'https://static-cdn.jtvnw.net/two.png'],
    ]);

    app(SyncService::class)->syncAccount($user);

    expect(Stream::ownedBy($user)->whereNull('profile_image_url')->count())->toBe(0);
});

test('channels Twitch gives no avatar for do not keep new ones from getting theirs', function () {
    $user = regularUser();
    Stream::factory()->count(100)->for($user, 'owner')->create(['profile_image_url' => null]);
    TrackedChannel::factory()->for($user, 'owner')->create(['user_login' => 'fav']);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([twitchStreamWithoutAvatar('new', 'fav')]);
    $twitch->shouldReceive('getUsersByIds')->andReturnUsing(fn (array $ids) => in_array('unew', $ids, true)
        ? [['id' => 'unew', 'profile_image_url' => 'https://static-cdn.jtvnw.net/new.png']]
        : []);

    app(SyncService::class)->syncTrackedChannels($user);

    expect(Stream::where('user_id', 'unew')->value('profile_image_url'))->toBe('https://static-cdn.jtvnw.net/new.png');
});

test('tracked channels skip average-viewer lookups unless an alert rule needs them', function () {
    $user = regularUser();
    TrackedChannel::factory()->for($user, 'owner')->create(['user_login' => 'fav']);

    $twitch = $this->mock(TwitchGqlService::class);
    $tracker = $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([twitchStreamWithoutAvatar('9', 'fav')]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $tracker->shouldNotReceive('getAvgViewersBulk');
    $tracker->shouldNotReceive('getAvgViewers');

    app(SyncService::class)->syncTrackedChannels($user);

    expect(Stream::ownedBy($user)->value('avg_viewers'))->toBeNull();
});

test('tracked channels get average viewers in one bulk lookup when an alert rule needs them', function () {
    $user = regularUser();
    TrackedChannel::factory()->for($user, 'owner')->create(['user_login' => 'fav']);
    AlertRule::factory()->for($user, 'owner')->create(['min_avg_viewers' => 50]);

    $twitch = $this->mock(TwitchGqlService::class);
    $tracker = $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([twitchStreamWithoutAvatar('9', 'fav')]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $tracker->shouldReceive('getAvgViewersBulk')->once()->with(['fav'])->andReturn(['fav' => 120]);

    app(SyncService::class)->syncTrackedChannels($user);

    expect(Stream::ownedBy($user)->value('avg_viewers'))->toBe(120);
});

test('accounts tracking a category with different languages each get their own fetch', function () {
    $first = Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['de'])->create(['filter_source' => 'custom']);
    $second = Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['fr'])->create(['filter_source' => 'custom', 'twitch_id' => $first->twitch_id]);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getAllStreamsForCategory')->once()->with($first->twitch_id, ['de'])->andReturn([]);
    $twitch->shouldReceive('getAllStreamsForCategory')->once()->with($first->twitch_id, ['fr'])->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);

    app(SyncService::class)->sync();
});

test('accounts tracking a category with the same languages share one fetch, whatever their order', function () {
    $first = Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['de', 'fr'])->create(['filter_source' => 'custom']);
    Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['fr', 'de'])->create(['filter_source' => 'custom', 'twitch_id' => $first->twitch_id]);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getAllStreamsForCategory')->once()->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);

    app(SyncService::class)->sync();
});

test('more than ten languages in different orders that cap to different sets are fetched separately', function () {
    $a = ['de', 'en', 'fr', 'es', 'it', 'pt', 'ru', 'ja', 'ko', 'nl', 'pl'];
    $b = ['pl', 'nl', 'ko', 'ja', 'ru', 'pt', 'it', 'es', 'fr', 'en', 'de'];
    $first = Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, $a)->create(['filter_source' => 'custom']);
    Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, $b)->create(['filter_source' => 'custom', 'twitch_id' => $first->twitch_id]);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getAllStreamsForCategory')->twice()->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);

    app(SyncService::class)->sync();
});

test('the same capped set in another order, with unknown codes, shares one fetch', function () {
    $first = Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['de', 'xx', 'fr'])->create(['filter_source' => 'custom']);
    Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['FR', 'de'])->create(['filter_source' => 'custom', 'twitch_id' => $first->twitch_id]);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getAllStreamsForCategory')->once()->andReturn([]);
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);

    app(SyncService::class)->sync();
});

test('a category whose languages Twitch does not know is not fetched', function () {
    Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['xx'])->create(['filter_source' => 'custom']);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldNotReceive('getAllStreamsForCategory');
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);

    app(SyncService::class)->sync();
});
