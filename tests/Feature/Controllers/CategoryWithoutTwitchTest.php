<?php

use App\Models\Category;
use App\Models\Stream;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

// A followed category is the radar's own record: it stays manageable when Twitch can't describe it.

beforeEach(fn () => Cache::flush());

function twitchDown(): void
{
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);
}

/** Twitch answers, but knows no category by that slug or name; streams by id still work. */
function twitchUnknownCategory(): void
{
    Http::fake(['gql.twitch.tv/*' => function ($request) {
        $body = $request->body();
        if (str_contains($body, 'game(slug') || str_contains($body, 'game(name')) {
            return Http::response(['data' => ['game' => null]]);
        }

        return Http::response(categoryFixture('category_streams_filtered'));
    }]);
}

function followedOffline(array $state = []): Category
{
    return Category::factory()->create([
        'twitch_id' => '509658',
        'name' => 'Just Chatting',
        'box_art_url' => 'https://static-cdn.jtvnw.net/ttv-boxart/509658-{width}x{height}.jpg',
        ...$state,
    ]);
}

test('a followed category shows its matches while Twitch is down', function () {
    twitchDown();
    $category = followedOffline(['min_viewers' => 5]);
    Stream::factory()->forCategory($category)->create(['user_login' => 'here']);

    $this->get('/category/just-chatting?name='.urlencode('Just Chatting').'&view=matches')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Category')
            ->where('view', 'matches')
            ->where('tracked', true)
            ->where('trackedId', $category->id)
            ->where('followed.id', $category->id)
            ->where('followed.min_viewers', 5)
            ->where('category.id', '509658')
            ->where('category.name', 'Just Chatting')
            ->where('category.slug', 'just-chatting')
            ->where('category.viewers', null)
            ->where('category.followers', null)
            ->where('category.box_art_url', fn (string $url) => str_starts_with($url, '/relay/img/'))
            ->where('fromRadar', true)
            ->has('matches.items', 1)
            ->where('matches.items.0.user_login', 'here')
            ->has('tagFilters')
            ->has('availableTags')
            ->has('globalFilters')
            ->where('unavailable', false));
});

test('the followed category is found by slug alone while Twitch is down', function () {
    twitchDown();
    $category = followedOffline();

    $this->get('/category/just-chatting')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('view', 'matches')->where('followed.id', $category->id));
});

test('a followed category Twitch no longer resolves shows its matches', function () {
    twitchUnknownCategory();
    $category = followedOffline();
    Stream::factory()->forCategory($category)->create(['user_login' => 'here']);

    $this->get('/category/just-chatting?name='.urlencode('Just Chatting'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('view', 'matches')
            ->where('followed.id', $category->id)
            ->where('category.viewers', null)
            ->has('matches.items', 1)
            ->where('unavailable', false));
});

test('all live of an unresolved followed category lists streams by its stored id', function () {
    twitchUnknownCategory();
    followedOffline();

    $this->get('/category/just-chatting?view=live')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('view', 'live')
            ->has('followed')
            ->has('streams.items', 30)
            ->where('unavailable', false));

    Http::assertSent(fn ($r) => str_contains($r->body(), 'broadcasterLanguages') && str_contains($r->body(), '509658'));
});

test('all live and clips say Twitch is unavailable but keep the follow', function (string $query) {
    twitchDown();
    $category = followedOffline();

    $this->get('/category/just-chatting'.$query)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tracked', true)
            ->where('followed.id', $category->id)
            ->where('category.name', 'Just Chatting')
            ->where('unavailable', true));
})->with(['?view=live', '?tab=clips']);

test('the follow is managed while Twitch is down', function () {
    twitchDown();
    $category = followedOffline();

    $this->from('/category/just-chatting')->put(route('tracking.update-category', $category), [
        'is_active' => false,
        'notifications_enabled' => false,
        'filter_source' => 'custom',
        'min_viewers' => 250,
        'languages' => [],
        'keywords' => [],
        'tags' => [],
    ])->assertRedirect('/category/just-chatting');

    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page
            ->where('followed.is_active', false)
            ->where('followed.min_viewers', 250)
            ->where('matches.paused', true));

    $this->from('/category/just-chatting')->delete(route('tracking.destroy-category', $category))->assertRedirect();
    expect(Category::find($category->id))->toBeNull();
});

test('an unfollowed category while Twitch is down keeps the unavailable page', function () {
    twitchDown();

    $this->get('/category/just-chatting?name='.urlencode('Just Chatting'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('category', null)
            ->where('followed', null)
            ->where('tracked', false)
            ->where('unavailable', true));
});

test('an unfollowed category Twitch does not know is still a 404', function () {
    twitchUnknownCategory();

    $this->get('/category/just-chatting')->assertNotFound();
});

test('another account\'s follow is not used when Twitch is down', function () {
    twitchDown();
    followedOffline(['owner_id' => User::factory()->create()->id]);

    $this->get('/category/just-chatting')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('category', null)->where('followed', null));
});
