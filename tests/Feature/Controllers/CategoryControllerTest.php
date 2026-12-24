<?php

use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function categoryFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

function fakeCategory(?array $streams = null, bool $known = true): void
{
    $streams ??= categoryFixture('category_streams_filtered');

    Http::fake(['gql.twitch.tv/*' => function ($request) use ($streams, $known) {
        $body = $request->body();
        if (str_contains($body, 'game(slug')) {
            return Http::response($known ? categoryFixture('category_by_slug') : ['data' => ['game' => null]]);
        }
        if (str_contains($body, 'game(name')) {
            return Http::response(categoryFixture('category_by_slug'));
        }

        return Http::response($streams);
    }]);
}

function streamRequests(): int
{
    return Http::recorded(fn ($request) => str_contains($request->body(), 'broadcasterLanguages'))->count();
}

beforeEach(fn () => Cache::flush());

test('renders the category with relayed images', function () {
    fakeCategory();

    $response = $this->get('/category/just-chatting')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Category')
            ->where('twitchUrl', 'https://www.twitch.tv/directory/category/just-chatting')
            ->where('category.name', 'Just Chatting')
            ->where('category.followers', 53395071)
            ->where('followed', null)
            ->missing('tracked')
            ->missing('trackedId')
            ->where('filters.languages', [])
            ->where('filters.tag', null)
            ->has('availableLanguages')
            ->has('streams.items', 30)
            ->where('streams.items.0.login', 'klupatwins')
        );

    expect($response->inertiaProps('category.box_art_url'))->toStartWith('/relay/img/');
    expect($response->inertiaProps('streams.items.0.profile_image_url'))->toStartWith('/relay/img/');
    expect($response->inertiaProps('streams.items.0.thumbnail_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('filters out blacklisted channels, keywords and tags', function () {
    fakeCategory();
    BlacklistRule::factory()->channel('KlupaTwins')->create();
    BlacklistRule::factory()->create(['type' => 'keyword', 'value' => 'DEAL-STREAM']);
    BlacklistRule::factory()->create(['type' => 'tag', 'value' => 'metzger']);

    $response = $this->get('/category/just-chatting')->assertOk();
    $logins = collect($response->inertiaProps('streams.items'))->pluck('login');

    expect($logins)->not->toContain('klupatwins', 'mydealz', 'metzgermeisterroegele')
        ->and($logins)->toContain('torimiisu');
});

test('All live counts the whole list without blocked streams, and says when Twitch has more', function (bool $more) {
    $streams = categoryFixture('category_streams_filtered');
    $edges = $streams['data']['game']['streams']['edges'];
    foreach (range(1, 40) as $i) {
        $edge = $edges[1];
        $edge['node']['id'] = "extra-{$i}";
        $edges[] = $edge;
    }
    $streams['data']['game']['streams'] = ['pageInfo' => ['hasNextPage' => $more], 'edges' => $edges];
    fakeCategory($streams);
    BlacklistRule::factory()->channel('KlupaTwins')->create();

    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page->where('streams.total', ['count' => 69, 'more' => $more]));

    expect(streamRequests())->toBe(1);
})->with([true, false]);

test('All live shows every language, whatever the account default languages are', function () {
    setAccountSetting('global_languages', json_encode(['de', 'pl']));
    fakeCategory();

    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page->where('filters.languages', []));

    Http::assertNotSent(fn ($r) => str_contains($r->body(), 'broadcasterLanguages') && ! empty($r['variables']['languages']));
});

test('languages in the query are validated', function () {
    setAccountSetting('global_languages', json_encode(['de']));
    fakeCategory();

    $this->get('/category/just-chatting?languages[]=en&languages[]=ASL&languages[]=x&languages[]=toolong&languages[]=1a')
        ->assertInertia(fn ($page) => $page->where('filters.languages', ['en', 'asl']));

    Http::assertSent(fn ($r) => str_contains($r->body(), 'broadcasterLanguages') && $r['variables']['languages'] === ['EN', 'ASL']);
});

test('an empty language selection in the query means every language', function () {
    setAccountSetting('global_languages', json_encode(['de']));
    fakeCategory();

    $this->get('/category/just-chatting?languages[]=')
        ->assertInertia(fn ($page) => $page->where('filters.languages', []));
});

test('the tag is passed to Twitch and over-long tags are ignored', function () {
    fakeCategory();

    $this->get('/category/just-chatting?tag='.urlencode('  Speedrun '))
        ->assertInertia(fn ($page) => $page->where('filters.tag', 'Speedrun'));
    Http::assertSent(fn ($r) => str_contains($r->body(), 'broadcasterLanguages') && ($r['variables']['tags'] ?? null) === ['Speedrun']);

    $this->get('/category/just-chatting?tag='.str_repeat('a', 51))
        ->assertInertia(fn ($page) => $page->where('filters.tag', null));
});

test('falls back to the name when the slug is unknown', function () {
    Http::fake(['gql.twitch.tv/*' => function ($request) {
        $body = $request->body();
        if (str_contains($body, 'game(slug')) {
            return Http::response(['data' => ['game' => null]]);
        }
        if (str_contains($body, 'game(name')) {
            return Http::response(categoryFixture('category_by_slug'));
        }

        return Http::response(categoryFixture('category_streams_filtered'));
    }]);

    $this->get('/category/pokemon?name='.urlencode('Pokémon'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('category.name', 'Just Chatting'));
});

test('an unknown category is a 404', function () {
    fakeCategory(known: false);

    $this->get('/category/nope')->assertNotFound();
});

test('an invalid slug is a 404', function () {
    Http::fake();

    $this->get('/category/Bad_Slug!')->assertNotFound();
    Http::assertNothingSent();
});

test('category with every stream blacklisted shows an empty state', function () {
    fakeCategory();
    BlacklistRule::factory()->create(['type' => 'tag', 'value' => 'deutsch']);

    $this->get('/category/just-chatting')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('streams.items', 0));

    expect(streamRequests())->toBeLessThanOrEqual(5);
});

test('twitch pages are cached and shared, the blacklist is per user', function () {
    fakeCategory();
    $other = User::factory()->create();
    BlacklistRule::factory()->channel('klupatwins')->create();

    $this->get('/category/just-chatting')->assertOk();
    $first = streamRequests();

    $this->actingAs($other)->get('/category/just-chatting')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('streams.items.0.login', 'klupatwins'));

    expect(streamRequests())->toBe($first);
});

test('more returns the next filtered page', function () {
    fakeCategory();
    BlacklistRule::factory()->channel('klupatwins')->create();

    $response = $this->getJson('/category/just-chatting/more?cursor=0&languages[]=de&tag=Cozy')
        ->assertOk()
        ->assertJsonStructure(['items' => [['id', 'login', 'name', 'title', 'viewers', 'language', 'started_at', 'tags', 'is_mature', 'category', 'thumbnail_url', 'profile_image_url']], 'cursor']);

    expect(collect($response->json('items'))->pluck('login'))->not->toContain('klupatwins');
    assertNoThirdPartyImageUrls($response->json());
    Http::assertSent(fn ($r) => str_contains($r->body(), 'streams(') && ! array_key_exists('after', $r['variables']) && $r['variables']['languages'] === ['DE'] && $r['variables']['tags'] === ['Cozy']);
});

test('more requires a cursor and a known category', function () {
    fakeCategory(known: false);

    $this->getJson('/category/just-chatting/more')->assertUnprocessable();
    $this->getJson('/category/just-chatting/more?cursor=abc')->assertNotFound();
});

test('more reports Twitch being unavailable', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);

    $this->getJson('/category/just-chatting/more?cursor=abc')->assertStatus(503);
});

test('followed reflects only this account', function () {
    fakeCategory();
    $other = User::factory()->create();
    Category::factory()->create(['twitch_id' => '509658', 'owner_id' => $other->id]);

    $this->get('/category/just-chatting')->assertInertia(fn ($page) => $page->where('followed', null));

    $mine = Category::factory()->create(['twitch_id' => '509658']);
    $this->get('/category/just-chatting')->assertInertia(fn ($page) => $page
        ->where('followed.id', $mine->id));
});

test('guests are redirected', function () {
    auth()->logout();

    $this->get('/category/just-chatting')->assertRedirect('/login');
    $this->getJson('/category/just-chatting/more?cursor=a')->assertUnauthorized();
});

test('a placeholder slug resolves the category by name', function () {
    fakeCategory(known: false);

    $this->get('/category/-?name='.urlencode('ポケモン'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('category.name', 'Just Chatting'));
});

test('language codes Twitch does not know never reach Twitch', function () {
    fakeCategory();

    $this->get('/category/just-chatting?languages[]=xx&languages[]=en&languages[]=he')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('filters.languages', ['en']));

    Http::assertNotSent(fn ($r) => str_contains($r->body(), 'broadcasterLanguages')
        && (in_array('US', $r['variables']['languages'] ?? []) || in_array('XX', $r['variables']['languages'] ?? []) || in_array('HE', $r['variables']['languages'] ?? [])));
});

test('only unknown language codes leave the filter empty', function () {
    fakeCategory();

    $this->get('/category/just-chatting?languages[]=xx')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('filters.languages', []));
});

test('the category page degrades when the category lookup fails', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);

    $this->get('/category/just-chatting?name='.urlencode('Just Chatting'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Category')
            ->where('category', null)
            ->where('slug', 'just-chatting')
            ->where('unavailable', true)
            ->where('streams.items', []));
});

test('a stream on two upstream pages is listed once', function () {
    $streams = categoryFixture('category_streams_filtered');
    $count = 0;
    Http::fake(['gql.twitch.tv/*' => function ($request) use ($streams, &$count) {
        $body = $request->body();
        if (str_contains($body, 'game(slug')) {
            return Http::response(categoryFixture('category_by_slug'));
        }
        $count++;

        return Http::response($streams);
    }]);
    BlacklistRule::factory()->create(['type' => 'tag', 'value' => 'deutsch']);

    $response = $this->get('/category/just-chatting')->assertOk();
    $ids = collect($response->inertiaProps('streams.items'))->pluck('id');

    expect($ids->unique()->count())->toBe($ids->count());
});
