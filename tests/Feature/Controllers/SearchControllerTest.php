<?php

use App\Models\BlacklistRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function searchFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

/** @param  list<string>  $failing  sections whose Twitch call answers with an error */
function fakeSearch(array $failing = [], ?array $streams = null): void
{
    Http::fake(['gql.twitch.tv/*' => function ($request) use ($failing, $streams) {
        $body = $request->body();
        $section = match (true) {
            str_contains($body, 'searchUsers') => 'channels',
            str_contains($body, 'searchCategories') => 'categories',
            str_contains($body, 'searchStreams') => 'streams',
            default => 'users',
        };
        if (in_array($section, $failing, true)) {
            return Http::response('nope', 500);
        }

        return Http::response(match ($section) {
            'channels' => searchFixture('search_users'),
            'categories' => searchFixture('search_categories_page'),
            'streams' => $streams ?? searchFixture('search_streams'),
            'users' => searchFixture('users_by_login'),
        });
    }]);
}

beforeEach(fn () => Cache::flush());

test('guests are redirected', function () {
    auth()->logout();
    $this->get('/search?q=minecraft')->assertRedirect();
    $this->get('/search/more?q=minecraft&section=channels&cursor=x')->assertRedirect();
});

test('empty and whitespace queries send nothing to Twitch', function (string $q) {
    Http::fake();

    $this->get('/search?q='.urlencode($q))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Search')
            ->where('q', '')
            ->where('exactChannel', null)
            ->where('channels.items', [])
            ->where('categories.items', [])
            ->where('streams.items', [])
            ->where('streams.cursor', null));

    Http::assertNothingSent();
})->with(['', '   ', "  \t "]);

test('a missing q behaves like an empty one', function () {
    Http::fake();
    $this->get('/search')->assertOk()->assertInertia(fn ($page) => $page->where('q', ''));
    Http::assertNothingSent();
});

test('renders the three sections with relayed images', function () {
    fakeSearch();

    $response = $this->get('/search?q=minecraft')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Search')
            ->where('q', 'minecraft')
            ->has('channels.items')
            ->has('categories.items')
            ->has('streams.items')
            ->where('channels.unavailable', false)
            ->where('categories.unavailable', false)
            ->where('streams.unavailable', false));

    expect($response->inertiaProps('channels.items'))->not->toBeEmpty();
    expect($response->inertiaProps('categories.items.0.box_art_url'))->toStartWith('/relay/img/');
    expect($response->inertiaProps('streams.items.0.thumbnail_url'))->toStartWith('/relay/img/');
    expect($response->inertiaProps('channels.items.0.profile_image_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('q is trimmed and truncated to 100 characters', function () {
    fakeSearch();

    $this->get('/search?q='.urlencode('  '.str_repeat('a', 150).'  '))
        ->assertInertia(fn ($page) => $page->where('q', str_repeat('a', 100)));
});

test('blacklisted channels are removed from channels and streams', function () {
    BlacklistRule::factory()->channel('OldestMinecraft')->create();
    BlacklistRule::factory()->channel('JoseCristo_')->create();
    fakeSearch();

    $response = $this->get('/search?q=minecraft')->assertOk();

    expect(collect($response->inertiaProps('channels.items'))->pluck('login'))
        ->not->toContain('oldestminecraft')->toContain('minecraft');
    expect(collect($response->inertiaProps('streams.items'))->pluck('login'))
        ->not->toContain('josecristo_')->not->toBeEmpty();
});

test('keyword and tag rules filter streams', function () {
    BlacklistRule::factory()->create(['type' => 'keyword', 'value' => 'JOSELANDIA']);
    BlacklistRule::factory()->create(['type' => 'tag', 'value' => 'Анархия']);
    fakeSearch();

    $response = $this->get('/search?q=minecraft')->assertOk();
    $titles = collect($response->inertiaProps('streams.items'))->pluck('title')->implode('|');

    expect($titles)->not->toContain('JOSELANDIA')->not->toContain('SuroLand');
    expect($response->inertiaProps('streams.items'))->not->toBeEmpty();
});

test('exactChannel is set for an existing login', function () {
    fakeSearch();

    $this->get('/search?q=twitch')
        ->assertInertia(fn ($page) => $page
            ->where('exactChannel.login', 'twitch')
            ->where('exactChannel.display_name', 'Twitch'));
});

test('exactChannel is null when the login does not exist or q is no login', function () {
    Http::fake(['gql.twitch.tv/*' => fn ($r) => Http::response(
        str_contains($r->body(), 'users(logins') ? ['data' => ['users' => [null]]] : ['data' => []],
    )]);

    $this->get('/search?q=nosuchchannel')->assertInertia(fn ($page) => $page->where('exactChannel', null));
    $this->get('/search?q='.urlencode('two words'))->assertInertia(fn ($page) => $page->where('exactChannel', null));
});

test('each section fails on its own', function () {
    fakeSearch(failing: ['channels']);

    $this->get('/search?q=minecraft')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('channels.items', [])
            ->where('channels.cursor', null)
            ->where('channels.unavailable', true)
            ->where('categories.unavailable', false)
            ->where('streams.unavailable', false)
            ->has('categories.items')
            ->has('streams.items'));
});

test('more returns one section as JSON', function (string $section) {
    fakeSearch();

    $json = $this->getJson('/search/more?q=minecraft&section='.$section.'&cursor=30')
        ->assertOk()
        ->assertJsonStructure(['items', 'cursor'])
        ->json();

    expect($json['items'])->not->toBeEmpty();
    assertNoThirdPartyImageUrls($json);
})->with(['channels', 'categories', 'streams']);

test('more applies the blacklist', function () {
    BlacklistRule::factory()->channel('minecraft')->create();
    fakeSearch();

    $logins = collect($this->getJson('/search/more?q=minecraft&section=channels&cursor=30')->json('items'))->pluck('login');

    expect($logins)->not->toContain('minecraft')->not->toBeEmpty();
});

test('more answers 503 when Twitch fails', function () {
    fakeSearch(failing: ['categories']);

    $this->getJson('/search/more?q=minecraft&section=categories&cursor=30')
        ->assertStatus(503)->assertJson(['error' => 'unavailable']);
});

test('more validates its input', function () {
    Http::fake();

    $this->getJson('/search/more?q=minecraft&section=bogus&cursor=30')->assertUnprocessable();
    $this->getJson('/search/more?q=minecraft&section=streams')->assertUnprocessable();
    $this->getJson('/search/more?q=&section=streams&cursor=30')->assertOk()->assertJson(['items' => [], 'cursor' => null]);
    Http::assertNothingSent();
});

test('raw results are cached for the same query and cursor', function () {
    fakeSearch();

    $this->get('/search?q=Minecraft')->assertOk();
    $this->get('/search?q=minecraft')->assertOk();

    expect(Http::recorded(fn ($r) => str_contains($r->body(), 'searchCategories'))->count())->toBe(1);
});

test('the phase-1 channel route still works', function () {
    $this->get('/channel?login=')->assertStatus(302);
});

test('search never sends searchFor or a cursor to Twitch and pages by offset', function () {
    fakeSearch();

    $page = $this->get('/search?q=minecraft')->assertOk();
    foreach (['channels', 'categories', 'streams'] as $section) {
        expect($page->inertiaProps("{$section}.cursor"))->toBe('30');
        $more = $this->getJson("/search/more?q=minecraft&section={$section}&cursor=30")->assertOk()->json();
        expect($more['items'])->not->toBeEmpty()->and($more['cursor'])->toBeNull();
    }

    expect(Http::recorded(fn ($r) => str_contains($r->body(), 'searchFor') || str_contains($r->body(), '$after') || isset($r['variables']['after']))->count())->toBe(0);
});

test('stream filters narrow the streams section only', function () {
    fakeSearch();

    $response = $this->get('/search?q=minecraft&languages[]=de&languages[]=fr&min_viewers=10&hide_mature=1')->assertOk();
    $streams = collect($response->inertiaProps('streams.items'));

    expect($streams)->not->toBeEmpty();
    expect($streams->pluck('language')->unique()->sort()->values()->all())->toBe(['de', 'fr']);
    expect($streams->every(fn ($s) => $s['viewers'] >= 10 && ! $s['is_mature']))->toBeTrue();
    expect($response->inertiaProps('filters'))->toBe(['languages' => ['de', 'fr'], 'min_viewers' => '10', 'hide_mature' => '1']);
    expect($response->inertiaProps('channels.items'))->not->toBeEmpty();
});

test('more applies the stream filters', function () {
    fakeSearch();
    $first = $this->get('/search?q=minecraft')->inertiaProps('streams.cursor');

    $page = $this->getJson('/search/more?q=minecraft&section=streams&cursor='.urlencode((string) $first).'&languages[]=en')->assertOk()->json('items');

    expect(collect($page)->pluck('language')->unique()->all())->toBeIn([['en'], []]);
});
