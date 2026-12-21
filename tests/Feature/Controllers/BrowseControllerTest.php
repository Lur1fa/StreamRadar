<?php

use App\Models\BlacklistRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function browsePageFixture(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/top_categories.json')), true);
}

beforeEach(fn () => Cache::flush());

test('renders top categories with relayed box art', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(browsePageFixture())]);

    $response = $this->get('/browse')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Browse')
            ->where('unavailable', false)
            ->where('categories.items.0.name', 'Just Chatting')
            ->where('categories.items.0.slug', 'just-chatting')
            ->where('categories.items.0.viewers', 157002)
            ->has('categories.cursor')
        );

    expect($response->inertiaProps('categories.items.0.box_art_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('caches the first page for a minute', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(browsePageFixture())]);

    $this->get('/browse')->assertOk();
    $this->get('/browse')->assertOk();

    Http::assertSentCount(1);
    expect(Cache::has('browse:top:first'))->toBeTrue();
});

test('more returns the next page for a cursor', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(browsePageFixture())]);

    $response = $this->getJson('/browse/more?cursor=0')->assertOk()
        ->assertJsonStructure(['items' => [['id', 'name', 'slug', 'viewers', 'box_art_url']], 'cursor']);

    expect($response->json('items.0.box_art_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->json());
    Http::assertSent(fn ($request) => str_contains($request->body(), 'games(') && ! array_key_exists('after', $request['variables']));
});

test('a pre-deploy Twitch cursor ends the list instead of failing', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(browsePageFixture())]);

    $this->getJson('/browse/more?cursor=eyJzIjozMCwiZCI6ZmFsc2UsInQiOnRydWV9')
        ->assertOk()
        ->assertExactJson(['items' => [], 'cursor' => null]);
});

test('more without a cursor is a validation error', function () {
    Http::fake();

    $this->getJson('/browse/more')->assertUnprocessable();
    Http::assertNothingSent();
});

test('guests are redirected', function () {
    auth()->logout();

    $this->get('/browse')->assertRedirect('/login');
    $this->getJson('/browse/more?cursor=0')->assertUnauthorized();
});

test('page renders as unavailable when Twitch is down', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);

    $this->get('/browse')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Browse')
            ->where('unavailable', true)
            ->where('categories.items', [])
            ->where('categories.cursor', null)
        );
    expect(Cache::has('browse:top:first'))->toBeFalse();
});

test('more answers 503 when Twitch is down', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);

    $this->getJson('/browse/more?cursor=0')->assertStatus(503)->assertExactJson(['error' => 'unavailable']);
});

function topStreamsFixture(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/top_streams.json')), true);
}

test('live tab lists the top streams without a cursor', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(topStreamsFixture())]);

    $this->get('/browse?tab=live')->assertOk()->assertInertia(fn ($page) => $page
        ->component('Browse')
        ->where('tab', 'live')
        ->where('unavailable', false)
        ->where('streams.items.0.login', 'xisuma')
        ->where('streams.cursor', null)
    );
});

test('live tab applies the blacklist', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(topStreamsFixture())]);
    BlacklistRule::factory()->channel('Xisuma')->create();

    $response = $this->get('/browse?tab=live')->assertOk();
    $logins = collect($response->inertiaProps('streams.items'))->pluck('login');

    expect($logins)->not->toContain('xisuma')->and($logins)->toContain('generikb');
});

test('live tab relays thumbnails', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(topStreamsFixture())]);

    $response = $this->get('/browse?tab=live')->assertOk();

    expect($response->inertiaProps('streams.items.0.thumbnail_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('live tab renders as unavailable when Twitch is down', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);

    $this->get('/browse?tab=live')->assertOk()->assertInertia(fn ($page) => $page
        ->where('tab', 'live')->where('unavailable', true)->where('streams.items', []));
});

test('categories stays the default tab', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(browsePageFixture())]);

    $this->get('/browse?tab=nonsense')->assertOk()->assertInertia(fn ($page) => $page
        ->where('tab', 'categories')->has('categories.items'));
});

test('switching from the live tab back to categories renders the categories', function () {
    Http::fake(['gql.twitch.tv/*' => function ($request) {
        return Http::response(str_contains($request->body(), 'streams(first') ? topStreamsFixture() : browsePageFixture());
    }]);

    $this->get('/browse?tab=live')->assertInertia(fn ($page) => $page->where('tab', 'live')->has('streams.items'));
    $this->get('/browse?tab=categories')->assertInertia(fn ($page) => $page
        ->where('tab', 'categories')->where('categories.items.0.name', 'Just Chatting')->missing('streams'));
});

test('live tab narrows Twitch\'s list by languages and tag, and drops codes Twitch does not know', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(topStreamsFixture())]);

    $this->get('/browse?tab=live&languages[]=DE&languages[]=xx&tag='.urlencode(' Deutsch '))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('filters', ['languages' => ['de'], 'tag' => 'Deutsch']));

    Http::assertSent(fn ($r) => str_contains($r['query'], 'broadcasterLanguages')
        && $r['variables']['languages'] === ['DE'] && $r['variables']['tags'] === ['Deutsch']);
});
