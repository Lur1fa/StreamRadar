<?php

use App\Models\BlacklistRule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function clipsFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

/** Answers the category lookup, stream and clip queries from the fixtures. */
function fakeCategoryClips(?array $clips = null): void
{
    // The fixture claims another page exists; by default end the list so each tab load is one upstream request.
    $clips ??= tap(clipsFixture('category_clips'), function (&$fixture) {
        $fixture['data']['game']['clips']['pageInfo']['hasNextPage'] = false;
    });

    Http::fake(['gql.twitch.tv/*' => function (Request $request) use ($clips) {
        $query = $request->data()['query'] ?? '';

        return Http::response(match (true) {
            str_contains($query, 'clips(') => $clips,
            str_contains($query, 'game(slug') => clipsFixture('category_by_slug'),
            default => clipsFixture('category_streams_filtered'),
        });
    }]);
}

function clipRequestVariables(): array
{
    return Http::recorded(fn (Request $r) => str_contains($r->data()['query'] ?? '', 'clips('))
        ->values()->map(fn ($pair) => $pair[0]->data()['variables'])->all();
}

beforeEach(fn () => Cache::flush());

test('the clips tab lists clips with relayed thumbnails and loads no streams', function () {
    fakeCategoryClips();

    $response = $this->get('/category/just-chatting?tab=clips')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Category')
            ->where('tab', 'clips')
            ->where('clipFilters', ['period' => 'week'])
            ->has('clips.items', 4)
            ->missing('streams'));

    expect($response->inertiaProps('clips.items.0.thumbnail_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
    expect($response->inertiaProps('clips.items.0.broadcaster'))->toHaveKeys(['login', 'display_name']);
    expect(Http::recorded(fn (Request $r) => str_contains($r->data()['query'] ?? '', 'broadcasterLanguages'))->count())->toBe(0);
});

test('the streams tab loads no clips', function () {
    fakeCategoryClips();

    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page->where('tab', 'streams')->has('streams.items')->missing('clips'));

    expect(clipRequestVariables())->toBe([]);
});

test('the period reaches Twitch and an invalid one falls back to week', function () {
    fakeCategoryClips();

    $this->get('/category/just-chatting?tab=clips&period=month')
        ->assertInertia(fn ($page) => $page->where('clipFilters.period', 'month'));
    $this->get('/category/just-chatting?tab=clips&period=forever')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('clipFilters.period', 'week'));

    $periods = collect(clipRequestVariables())->pluck('period')->all();
    expect($periods)->toBe(['LAST_MONTH', 'LAST_WEEK']);
});

test('blacklisted broadcasters and title keywords are filtered from clips', function () {
    fakeCategoryClips();
    BlacklistRule::factory()->channel('KaiCenat')->create();
    BlacklistRule::factory()->create(['type' => 'keyword', 'value' => 'РЕКЛАМА']);

    $response = $this->get('/category/just-chatting?tab=clips')->assertOk();
    $logins = collect($response->inertiaProps('clips.items'))->pluck('broadcaster.login');

    expect($logins)->not->toContain('kaicenat', 'marat_schelkovskyi')
        ->and($logins)->toContain('qoqsik', 'buster');
});

test('more returns the next clip page as JSON, filtered and relayed', function () {
    fakeCategoryClips();
    BlacklistRule::factory()->channel('qoqsik')->create();

    $response = $this->getJson('/category/just-chatting/clips?period=day&cursor=abc')->assertOk();

    expect(collect($response->json('items'))->pluck('broadcaster.login'))->not->toContain('qoqsik')->toContain('kaicenat')
        ->and($response->json('items.0.thumbnail_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->json());
    expect($response->json('items.0.broadcaster'))->toHaveKeys(['login', 'display_name']);
    expect(clipRequestVariables()[0])->toMatchArray(['period' => 'LAST_DAY', 'after' => 'abc']);
});

test('more requires a cursor', function () {
    fakeCategoryClips();
    $this->getJson('/category/just-chatting/clips')->assertStatus(422);
});

test('more answers 503 when Twitch is down', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);
    $this->getJson('/category/just-chatting/clips?cursor=abc')->assertStatus(503);
});

test('raw pages are cached per period while the blacklist applies per request', function () {
    fakeCategoryClips();

    $this->get('/category/just-chatting?tab=clips')->assertOk();
    BlacklistRule::factory()->channel('buster')->create();
    $response = $this->get('/category/just-chatting?tab=clips')->assertOk();

    expect(count(clipRequestVariables()))->toBe(1)
        ->and(collect($response->inertiaProps('clips.items'))->pluck('broadcaster.login'))->not->toContain('buster');
});

test('a clip seen on two upstream pages is listed once', function () {
    $fixture = clipsFixture('category_clips'); // hasNextPage stays true, so the same page is requested again
    fakeCategoryClips($fixture);

    $response = $this->get('/category/just-chatting?tab=clips')->assertOk();
    $ids = collect($response->inertiaProps('clips.items'))->pluck('id');

    expect($ids->unique()->count())->toBe($ids->count());
});

test('twitch being down on the clips tab renders the unavailable state', function () {
    Http::fake(['gql.twitch.tv/*' => function (Request $request) {
        return str_contains($request->data()['query'] ?? '', 'clips(')
            ? Http::response('', 500)
            : Http::response(clipsFixture('category_by_slug'));
    }]);

    $this->get('/category/just-chatting?tab=clips')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tab', 'clips')->where('unavailable', true)->where('clips.items', []));
});
