<?php

use App\Services\Twitch\TwitchGqlService;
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

test('searchChannels maps live and offline channels', function () {
    fakeGql(browseFixture('search_channels'));
    $page = app(TwitchGqlService::class)->searchChannels('minecraft', null);

    $keys = ['category', 'display_name', 'id', 'live', 'login', 'profile_image_url', 'viewers'];
    expect($page['items'])->not->toBeEmpty();
    foreach ($page['items'] as $item) {
        expect(sortedKeys($item))->toBe($keys)->and($item['live'])->toBeBool();
    }
    $live = collect($page['items'])->firstWhere('live', true);
    $offline = collect($page['items'])->firstWhere('live', false);
    expect($live['viewers'])->toBeInt()->and($live['category'])->toBe('Minecraft')
        ->and($offline['viewers'])->toBeNull()->and($offline['category'])->toBeNull();
    Http::assertSent(fn ($r) => $r['variables']['q'] === 'minecraft' && ! isset($r['variables']['cursor']));
});

test('search cursor is the section cursor only when a full page came back', function () {
    $full = browseFixture('search_channels');
    expect(count($full['data']['searchFor']['channels']['edges']))->toBe(20);
    fakeGql($full);
    expect(app(TwitchGqlService::class)->searchChannels('minecraft', null)['cursor'])->toBe($full['data']['searchFor']['channels']['cursor']);

    $short = $full;
    $short['data']['searchFor']['channels']['edges'] = array_slice($short['data']['searchFor']['channels']['edges'], 0, 5);
    fakeGql($short);
    expect(app(TwitchGqlService::class)->searchChannels('minecraft', null)['cursor'])->toBeNull();

    $empty = $full;
    $empty['data']['searchFor']['channels']['cursor'] = '';
    fakeGql($empty);
    expect(app(TwitchGqlService::class)->searchChannels('minecraft', null)['cursor'])->toBeNull();

    fakeGql(['data' => ['searchFor' => ['channels' => null]]]);
    expect(app(TwitchGqlService::class)->searchChannels('x', 'abc'))->toBe(['items' => [], 'cursor' => null]);
    Http::assertSent(fn ($r) => $r['variables']['cursor'] === 'abc');
});

test('searchCategoriesPage maps categories like topCategories', function () {
    fakeGql(browseFixture('search_games'));
    $page = app(TwitchGqlService::class)->searchCategoriesPage('minecraft', null);

    expect($page['items'])->not->toBeEmpty()
        ->and(sortedKeys($page['items'][0]))->toBe(CATEGORY_KEYS)
        ->and($page['items'][0]['box_art_url'])->toContain('{width}x{height}');
});

test('searchStreams maps cards and pages by cursor', function () {
    fakeGql(browseFixture('search_streams'));
    $page = app(TwitchGqlService::class)->searchStreams('minecraft', 'c1');

    expect(sortedKeys($page['items'][0]))->toBe(CARD_KEYS)
        ->and($page['cursor'])->not->toBeNull();
    Http::assertSent(fn ($r) => $r['variables']['q'] === 'minecraft' && $r['variables']['after'] === 'c1' && $r['variables']['first'] === 30);

    $body = browseFixture('search_streams');
    $body['data']['searchStreams']['pageInfo']['hasNextPage'] = false;
    fakeGql($body);
    expect(app(TwitchGqlService::class)->searchStreams('minecraft', null)['cursor'])->toBeNull();
});
