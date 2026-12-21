<?php

use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function browseFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

function fakeGql(array ...$bodies): void
{
    Http::swap(new Factory);
    $seq = Http::sequence();
    foreach ($bodies as $b) {
        $seq->push($b);
    }
    Http::fake(['gql.twitch.tv/*' => $seq]);
}

beforeEach(fn () => Cache::flush());

const CATEGORY_KEYS = ['box_art_url', 'id', 'name', 'slug', 'viewers'];
const CARD_KEYS = ['game_id', 'game_name', 'id', 'is_mature', 'language', 'profile_image_url', 'started_at', 'tags', 'thumbnail_url', 'title', 'user_id', 'user_login', 'user_name', 'viewer_count'];

function sortedKeys(array $a): array
{
    $k = array_keys($a);
    sort($k);

    return $k;
}

/** The fixture's first connection padded to $n edges, with ids made unique. */
function padEdges(array $body, array $path, int $n = 100): array
{
    $connection = &$body;
    foreach ($path as $key) {
        $connection = &$connection[$key];
    }
    $base = $connection['edges'];
    $edges = [];
    for ($i = 0; $i < $n; $i++) {
        $edge = $base[$i % count($base)];
        $edge['node']['id'] = (string) (1000 + $i);
        $edges[] = $edge;
    }
    $connection['edges'] = $edges;

    return $body;
}

test('topCategories maps categories with a box art template and an offset cursor', function () {
    fakeGql(padEdges(browseFixture('top_categories'), ['data', 'games']));
    $page = app(TwitchGqlService::class)->topCategories(null);

    expect($page['items'])->toHaveCount(30)
        ->and(sortedKeys($page['items'][0]))->toBe(CATEGORY_KEYS)
        ->and($page['items'][0]['box_art_url'])->toContain('{width}x{height}')
        ->and($page['items'][0]['viewers'])->toBeInt()
        ->and($page['cursor'])->toBe('30');
    Http::assertSent(fn ($r) => $r['variables']['first'] === 100 && ! array_key_exists('after', $r['variables']));
});

test('topCategories serves 100 items as 30, 30, 30 and 10 from one request', function () {
    fakeGql(padEdges(browseFixture('top_categories'), ['data', 'games']));
    $service = app(TwitchGqlService::class);

    $pages = [$service->topCategories(null)];
    foreach (['30', '60', '90'] as $cursor) {
        $pages[] = $service->topCategories($cursor);
    }

    expect(array_map(fn ($p) => count($p['items']), $pages))->toBe([30, 30, 30, 10])
        ->and(array_map(fn ($p) => $p['cursor'], $pages))->toBe(['30', '60', '90', null]);
    Http::assertSentCount(1);
});

test('topCategories ends the list for a cursor that is not an offset', function () {
    fakeGql(padEdges(browseFixture('top_categories'), ['data', 'games']));

    expect(app(TwitchGqlService::class)->topCategories('eyJzIjozMCwiZCI6ZmFsc2UsInQiOnRydWV9'))->toBe(['items' => [], 'cursor' => null]);
    Http::assertNothingSent();
});

test('a garbage or old cursor ends the list without any request', function () {
    fakeGql(padEdges(browseFixture('top_categories'), ['data', 'games']));
    $service = app(TwitchGqlService::class);

    foreach (['garbage', '1000', '-1', "30\n", ''] as $cursor) {
        expect($service->topCategories($cursor))->toBe(['items' => [], 'cursor' => null]);
    }
    Http::assertNothingSent();
});

test('a cursored request two minutes after the first page slices the same list', function () {
    fakeGql(
        padEdges(browseFixture('top_categories'), ['data', 'games']),
        array_replace_recursive(padEdges(browseFixture('top_categories'), ['data', 'games']), ['data' => ['games' => ['edges' => [0 => ['node' => ['name' => 'Reshuffled']]]]]]),
    );
    $service = app(TwitchGqlService::class);

    $first = $service->topCategories(null);
    $this->travel(2)->minutes();
    $second = $service->topCategories('30');

    expect($second['items'])->toHaveCount(30)->and($second['cursor'])->toBe('60');
    Http::assertSentCount(1);

    $refreshed = $service->topCategories(null);
    expect($refreshed['items'][0]['name'])->toBe('Reshuffled');
    Http::assertSentCount(2);
});

test('category finds a category by slug', function () {
    fakeGql(browseFixture('category_by_slug'));
    $c = app(TwitchGqlService::class)->category('just-chatting');

    expect(sortedKeys($c))->toBe(['box_art_url', 'followers', 'id', 'name', 'slug', 'viewers'])
        ->and($c['box_art_url'])->toContain('{width}x{height}')
        ->and($c['followers'])->toBeInt();
    Http::assertSentCount(1);
});

test('category falls back to the name when the slug is unknown', function () {
    fakeGql(['data' => ['game' => null]], browseFixture('category_by_slug'));
    $c = app(TwitchGqlService::class)->category('pokemon', 'Pokémon');

    expect($c['id'])->not->toBeEmpty();
    Http::assertSentCount(2);
    Http::assertSent(fn ($r) => ($r['variables']['name'] ?? null) === 'Pokémon');
});

test('category is null when neither slug nor name match', function () {
    fakeGql(['data' => ['game' => null]], ['data' => ['game' => null]]);
    expect(app(TwitchGqlService::class)->category('nope', 'Nope'))->toBeNull();

    fakeGql(['data' => ['game' => null]]);
    expect(app(TwitchGqlService::class)->category('nope'))->toBeNull();
});

test('categoryStreams sends uppercase languages and tags and maps cards', function () {
    fakeGql(padEdges(browseFixture('category_streams_filtered'), ['data', 'game', 'streams']));
    $page = app(TwitchGqlService::class)->categoryStreams('509658', ['de', 'En'], ['Deutsch'], null);

    expect($page['items'])->toHaveCount(30)
        ->and(sortedKeys($page['items'][0]))->toBe(CARD_KEYS)
        ->and($page['items'][0]['thumbnail_url'])->toContain('{width}x{height}')
        ->and($page['items'][0]['profile_image_url'])->toBeString()
        ->and($page['cursor'])->toBe('30');
    Http::assertSent(fn ($r) => $r['variables']['languages'] === ['DE', 'EN']
        && $r['variables']['tags'] === ['Deutsch']
        && $r['variables']['id'] === '509658'
        && $r['variables']['first'] === 100
        && ! array_key_exists('after', $r['variables']));
});

test('categoryStreams slices 100 items as 30, 30, 30 and 10 from one request', function () {
    fakeGql(padEdges(browseFixture('category_streams_filtered'), ['data', 'game', 'streams']));
    $service = app(TwitchGqlService::class);

    $counts = [];
    $cursor = null;
    do {
        $page = $service->categoryStreams('1', [], [], $cursor);
        $counts[] = count($page['items']);
        $cursor = $page['cursor'];
    } while ($cursor !== null);

    expect($counts)->toBe([30, 30, 30, 10]);
    Http::assertSentCount(1);
});

test('categoryStreams sends no filter variables when none are given and ends at the last slice', function () {
    fakeGql(padEdges(browseFixture('category_streams_filtered'), ['data', 'game', 'streams'], 40));

    $page = app(TwitchGqlService::class)->categoryStreams('1', [], [], '30');

    expect($page['items'])->toHaveCount(10)->and($page['cursor'])->toBeNull();
    Http::assertSent(fn ($r) => ! isset($r['variables']['languages']) && ! isset($r['variables']['tags']) && ! array_key_exists('after', $r['variables']));
});

test('a second filter set is fetched separately', function () {
    fakeGql(
        padEdges(browseFixture('category_streams_filtered'), ['data', 'game', 'streams']),
        padEdges(browseFixture('category_streams_filtered'), ['data', 'game', 'streams']),
    );
    $service = app(TwitchGqlService::class);

    $service->categoryStreams('1', ['de'], [], null);
    $service->categoryStreams('1', ['en'], [], null);
    $service->categoryStreams('1', ['de'], [], '30');

    Http::assertSentCount(2);
});

test('categoryStreams returns an empty page for an unknown category', function () {
    fakeGql(['data' => ['game' => null]]);
    expect(app(TwitchGqlService::class)->categoryStreams('0', [], [], null))->toBe(['items' => [], 'cursor' => null]);
});

/** The captured searchUsers answer with the first channel made live, so both states are covered. */
function searchUsersBody(): array
{
    $body = browseFixture('search_users');
    $body['data']['searchUsers']['edges'][0]['node']['stream'] = ['id' => '1', 'viewersCount' => 1234, 'game' => ['name' => 'Minecraft']];
    $body['data']['searchUsers']['edges'][1]['node']['stream'] = null;

    return $body;
}

function assertNoCursorOrSearchFor(): void
{
    Http::assertSent(function ($r) {
        return ! str_contains($r->body(), 'searchFor') && ! str_contains($r->body(), 'after');
    });
    expect(Http::recorded(fn ($r) => str_contains($r->body(), 'searchFor') || isset($r['variables']['after']) || isset($r['variables']['cursor']))->count())->toBe(0);
}

test('searchChannels maps live and offline channels', function () {
    fakeGql(searchUsersBody());
    $page = app(TwitchGqlService::class)->searchChannels('minecraft', null);

    $keys = ['category', 'display_name', 'id', 'live', 'login', 'profile_image_url', 'viewers'];
    expect($page['items'])->toHaveCount(30);
    foreach ($page['items'] as $item) {
        expect(sortedKeys($item))->toBe($keys)->and($item['live'])->toBeBool();
    }
    expect($page['items'][0]['live'])->toBeTrue()
        ->and($page['items'][0]['viewers'])->toBe(1234)
        ->and($page['items'][0]['category'])->toBe('Minecraft')
        ->and($page['items'][1]['live'])->toBeFalse()
        ->and($page['items'][1]['viewers'])->toBeNull()
        ->and($page['items'][1]['category'])->toBeNull();
    Http::assertSent(fn ($r) => $r['variables'] === ['q' => 'minecraft', 'first' => 100] && str_contains($r['query'], 'searchUsers'));
    assertNoCursorOrSearchFor();
});

test('searchChannels pages in slices of 30 from one request', function () {
    fakeGql(searchUsersBody());
    $service = app(TwitchGqlService::class);

    $first = $service->searchChannels('minecraft', null);
    $second = $service->searchChannels('minecraft', $first['cursor']);

    expect($first['cursor'])->toBe('30')
        ->and($second['items'])->toHaveCount(10)
        ->and($second['cursor'])->toBeNull()
        ->and($second['items'][0]['id'])->not->toBe($first['items'][0]['id']);
    Http::assertSentCount(1);
    assertNoCursorOrSearchFor();
});

test('searchChannels returns an empty page for a missing result or a foreign cursor', function () {
    fakeGql(['data' => ['searchUsers' => null]]);
    expect(app(TwitchGqlService::class)->searchChannels('x', null))->toBe(['items' => [], 'cursor' => null]);

    fakeGql(searchUsersBody());
    expect(app(TwitchGqlService::class)->searchChannels('minecraft', 'eyJzIjozMH0'))->toBe(['items' => [], 'cursor' => null]);
});

test('searchCategoriesPage maps categories like topCategories and pages in slices', function () {
    fakeGql(browseFixture('search_categories_page'));
    $service = app(TwitchGqlService::class);
    $page = $service->searchCategoriesPage('minecraft', null);
    $next = $service->searchCategoriesPage('minecraft', $page['cursor']);

    expect($page['items'])->toHaveCount(30)
        ->and(sortedKeys($page['items'][0]))->toBe(CATEGORY_KEYS)
        ->and($page['items'][0]['box_art_url'])->toContain('{width}x{height}')
        ->and($page['cursor'])->toBe('30')
        ->and($next['items'])->not->toBeEmpty()->and($next['cursor'])->toBeNull();
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['variables'] === ['q' => 'minecraft', 'first' => 100] && str_contains($r['query'], 'searchCategories'));
    assertNoCursorOrSearchFor();
});

test('searchStreams maps cards and pages in slices of 30', function () {
    fakeGql(browseFixture('search_streams'));
    $service = app(TwitchGqlService::class);
    $page = $service->searchStreams('minecraft', null);
    $next = $service->searchStreams('minecraft', $page['cursor']);

    expect($page['items'])->toHaveCount(30)
        ->and(sortedKeys($page['items'][0]))->toBe(CARD_KEYS)
        ->and($page['cursor'])->toBe('30')
        ->and($next['items'])->not->toBeEmpty()->and($next['cursor'])->toBeNull();
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['variables'] === ['q' => 'minecraft', 'first' => 100] && str_contains($r['query'], 'searchStreams'));
    assertNoCursorOrSearchFor();
});

test('topStreams requests first 30 without a cursor', function () {
    fakeGql(browseFixture('top_streams'));
    $items = app(TwitchGqlService::class)->topStreams();

    expect($items)->toHaveCount(6)
        ->and(sortedKeys($items[0]))->toBe(CARD_KEYS)
        ->and($items[0]['user_login'])->toBe('xisuma');
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['variables'] === ['first' => 30] && str_contains($r['query'], 'streams(first: $first)') && ! str_contains($r['query'], 'after'));

    app(TwitchGqlService::class)->topStreams();
    Http::assertSentCount(1);
});

test('topStreams treats a response without streams as unavailable and does not cache it', function () {
    fakeGql(['data' => []]);

    expect(fn () => app(TwitchGqlService::class)->topStreams())->toThrow(TwitchUnavailable::class);
    expect(Cache::has('twitch:top-streams'))->toBeFalse();
});

test('topStreams with languages and a tag asks Twitch for that slice and caches it apart', function () {
    fakeGql(browseFixture('top_streams'), browseFixture('top_streams'));

    app(TwitchGqlService::class)->topStreams(['de', 'xx'], ['Deutsch']);
    app(TwitchGqlService::class)->topStreams();

    Http::assertSentCount(2);
    Http::assertSent(fn ($r) => ($r['variables']['languages'] ?? null) === ['DE'] && ($r['variables']['tags'] ?? null) === ['Deutsch'] && str_contains($r['query'], 'broadcasterLanguages'));
});
