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

function withoutTwitchFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

/** Twitch answers, but knows no category by that slug or name; streams by id still work. */
function twitchUnknownCategory(): void
{
    Http::fake(['gql.twitch.tv/*' => function ($request) {
        $body = $request->body();
        if (str_contains($body, 'game(slug') || str_contains($body, 'game(name')) {
            return Http::response(['data' => ['game' => null]]);
        }
        if (str_contains($body, 'clips(')) {
            return Http::response(withoutTwitchFixture('category_clips'));
        }

        return Http::response(withoutTwitchFixture('category_streams_filtered'));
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
            ->missing('tracked')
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

// Names without Latin letters all route as "/category/-": only the exact name tells them apart.

function followedNonLatin(): array
{
    return [
        Category::factory()->create(['twitch_id' => '513181', 'name' => '原神']),
        Category::factory()->create(['twitch_id' => '1678052513', 'name' => '崩壊：スターレイル']),
    ];
}

test('each followed non-Latin category opens by its own name while Twitch is down', function () {
    twitchDown();
    [$genshin, $starRail] = followedNonLatin();

    $this->get('/category/-?name='.urlencode('原神'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('followed.id', $genshin->id)->where('category.name', '原神'));

    $this->get('/category/-?name='.urlencode('崩壊：スターレイル'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('followed.id', $starRail->id)->where('category.name', '崩壊：スターレイル'));
});

test('a non-Latin name matches its follow regardless of case', function () {
    twitchDown();
    $athena = Category::factory()->create(['twitch_id' => '777', 'name' => 'ΑΘΗΝΑ']);

    $this->get('/category/-?name='.urlencode('αθηνα'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('followed.id', $athena->id));
});

test('a non-Latin slug never opens another followed category while Twitch is down', function (string $query) {
    twitchDown();
    followedNonLatin();

    $this->get('/category/-'.$query)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('category', null)->where('followed', null)->where('unavailable', true));
})->with([
    'an unknown name' => '?name='.urlencode('ファイナルファンタジー'),
    'no name' => '',
]);

test('a non-Latin slug Twitch does not know never opens another followed category', function () {
    twitchUnknownCategory();
    followedNonLatin();

    $this->get('/category/-?name='.urlencode('ファイナルファンタジー'))->assertNotFound();
});

// Load more continues an unresolved followed category's lists by its stored id, as the first page does.

test('load more lists streams of an unresolved followed category by its stored id', function (string $query) {
    twitchUnknownCategory();
    followedOffline();

    $this->getJson('/category/just-chatting/more?cursor=0'.$query)
        ->assertOk()
        ->assertJsonStructure(['items' => [['id', 'login']], 'cursor']);

    Http::assertSent(fn ($r) => str_contains($r->body(), 'broadcasterLanguages') && ($r['variables']['id'] ?? null) === '509658');
})->with(['by name' => '&name='.urlencode('Just Chatting'), 'by slug' => '']);

test('load more lists clips of an unresolved followed category by its stored id', function (string $query) {
    twitchUnknownCategory();
    followedOffline();

    $this->getJson('/category/just-chatting/clips?cursor=0'.$query)
        ->assertOk()
        ->assertJsonStructure(['items' => [['id', 'thumbnail_url']], 'cursor']);

    Http::assertSent(fn ($r) => str_contains($r->body(), 'clips(') && ($r['variables']['id'] ?? null) === '509658');
})->with(['by name' => '&name='.urlencode('Just Chatting'), 'by slug' => '']);

test('load more on an unresolved category is a 404 without the account\'s own follow', function (string $endpoint, bool $otherAccount) {
    twitchUnknownCategory();
    if ($otherAccount) {
        followedOffline(['owner_id' => User::factory()->create()->id]);
    }

    $this->getJson("/category/just-chatting/{$endpoint}?cursor=0&name=".urlencode('Just Chatting'))->assertNotFound();
    Http::assertNotSent(fn ($r) => str_contains($r->body(), 'game(id'));
})->with(['more', 'clips'])->with(['unfollowed' => false, 'followed by another account' => true]);

test('load more of a followed category still reports Twitch being down', function (string $endpoint) {
    twitchDown();
    followedOffline();

    $this->getJson("/category/just-chatting/{$endpoint}?cursor=0")->assertStatus(503);
})->with(['more', 'clips']);
