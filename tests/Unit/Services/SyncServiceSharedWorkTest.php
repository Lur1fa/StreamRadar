<?php

use App\Models\AlertRule;
use App\Models\Category;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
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

test('accounts tracking a category share the fetch of each language they have in common', function () {
    $first = Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['de', 'fr'])->create(['filter_source' => 'custom']);
    Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['FR', 'xx', 'en'])->create(['filter_source' => 'custom', 'twitch_id' => $first->twitch_id]);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    foreach (['de', 'fr', 'en'] as $language) {
        $twitch->shouldReceive('getAllStreamsForCategory')->once()->with($first->twitch_id, [$language])->andReturn([]);
    }
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andReturn([]);

    app(SyncService::class)->sync();
});

test('of more than ten languages only the first ten are fetched', function () {
    Category::factory()->for(regularUser(), 'owner')->withLocalFilters(0, ['de', 'en', 'fr', 'es', 'it', 'pt', 'ru', 'ja', 'ko', 'nl', 'pl'])->create(['filter_source' => 'custom']);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getAllStreamsForCategory')->times(10)->andReturn([]);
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

test('one language Twitch does not answer for leaves its streams alone and the others are stored', function () {
    $user = regularUser();
    $category = Category::factory()->for($user, 'owner')->withLocalFilters(0, ['de', 'fr'])->create(['filter_source' => 'custom']);
    Stream::factory()->forCategory($category)->create(['owner_id' => $user->id, 'user_login' => 'francais', 'language' => 'fr']);

    $twitch = $this->mock(TwitchGqlService::class);
    $this->mock(TwitchTrackerService::class);
    $twitch->shouldReceive('getAllStreamsForCategory')->with($category->twitch_id, ['de'])
        ->andReturn([['id' => '1', 'user_id' => '1', 'user_login' => 'deutsch', 'language' => 'de', 'game_id' => $category->twitch_id]]);
    $twitch->shouldReceive('getAllStreamsForCategory')->with($category->twitch_id, ['fr'])->andThrow(new TwitchUnavailable('timeout'));
    $twitch->shouldReceive('getUsersByIds')->andReturn([]);
    $twitch->shouldReceive('getStreamsByUsers')->andThrow(new TwitchUnavailable('timeout'));

    $result = app(SyncService::class)->sync();

    expect(Stream::orderBy('user_login')->pluck('user_login')->all())->toBe(['deutsch', 'francais'])
        ->and($result->failures)->toHaveCount(1);
});
