<?php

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

    $response = $this->getJson('/browse/more?cursor=abc')->assertOk()
        ->assertJsonStructure(['items' => [['id', 'name', 'slug', 'viewers', 'box_art_url']], 'cursor']);

    expect($response->json('items.0.box_art_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->json());
    Http::assertSent(fn ($request) => str_contains($request->body(), 'abc'));
});

test('more without a cursor is a validation error', function () {
    Http::fake();

    $this->getJson('/browse/more')->assertUnprocessable();
    Http::assertNothingSent();
});

test('guests are redirected', function () {
    auth()->logout();

    $this->get('/browse')->assertRedirect('/login');
    $this->getJson('/browse/more?cursor=abc')->assertUnauthorized();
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

    $this->getJson('/browse/more?cursor=abc')->assertStatus(503)->assertExactJson(['error' => 'unavailable']);
});
