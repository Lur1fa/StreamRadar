<?php

use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function vodFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

function vodFake(array $body): void
{
    Http::swap(new Factory);
    Http::fake(['gql.twitch.tv/*' => Http::response($body)]);
}

function vodKeys(array $a): array
{
    $k = array_keys($a);
    sort($k);

    return $k;
}

const VIDEO_ITEM_KEYS = ['category', 'id', 'length_seconds', 'published_at', 'thumbnail_url', 'title', 'type', 'views'];
const CLIP_ITEM_KEYS = ['broadcaster', 'category', 'created_at', 'curator', 'duration_seconds', 'id', 'slug', 'thumbnail_url', 'title', 'views'];

beforeEach(fn () => Cache::flush());

/** The fixture's connection padded to $n edges with unique ids. */
function vodPadded(string $fixture, array $path, int $n = 100): array
{
    $body = vodFixture($fixture);
    $connection = &$body;
    foreach ($path as $key) {
        $connection = &$connection[$key];
    }
    $edges = [];
    for ($i = 0; $i < $n; $i++) {
        $edge = $connection['edges'][$i % count($connection['edges'])];
        $edge['node']['id'] = (string) (5000 + $i);
        $edges[] = $edge;
    }
    $connection['edges'] = $edges;

    return $body;
}

/** Walks every slice and returns the item counts, asserting one upstream request. */
function vodSliceCounts(Closure $fetch): array
{
    $counts = [];
    $cursor = null;
    do {
        $page = $fetch($cursor);
        $counts[] = count($page['items']);
        $cursor = $page['cursor'];
    } while ($cursor !== null);

    return $counts;
}

test('every paged list asks for 100 without a cursor, slices 30, 30, 30, 10 and reuses its request', function (string $fixture, array $path, Closure $fetch) {
    vodFake(vodPadded($fixture, $path));
    $service = app(TwitchGqlService::class);

    expect(vodSliceCounts(fn ($cursor) => $fetch($service, $cursor)))->toBe([30, 30, 30, 10]);
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['variables']['first'] === 100 && ! array_key_exists('after', $r['variables']));
})->with([
    'channelVideos' => ['channel_videos', ['data', 'user', 'videos'], fn ($s, $c) => $s->channelVideos('shroud', 'archive', 'time', $c)],
    'channelClips' => ['channel_clips', ['data', 'user', 'clips'], fn ($s, $c) => $s->channelClips('shroud', 'week', $c)],
    'categoryClips' => ['category_clips', ['data', 'game', 'clips'], fn ($s, $c) => $s->categoryClips('509658', 'week', $c)],
]);

test('a list is fetched again after a minute', function () {
    vodFake(vodPadded('channel_videos', ['data', 'user', 'videos']));
    $service = app(TwitchGqlService::class);

    $service->channelVideos('shroud', 'archive', 'time', null);
    $this->travel(61)->seconds();
    $service->channelVideos('shroud', 'archive', 'time', null);

    Http::assertSentCount(2);
});

test('channelVideos maps videos with template thumbnails', function () {
    $fixture = vodFixture('channel_videos');
    vodFake($fixture);
    $edges = $fixture['data']['user']['videos']['edges'];

    $page = app(TwitchGqlService::class)->channelVideos('Shroud', 'archive', 'time', null);

    expect($page['items'])->toHaveCount(count($edges))
        ->and(vodKeys($page['items'][0]))->toBe(VIDEO_ITEM_KEYS)
        ->and($page['items'][0]['id'])->toBeString()
        ->and($page['items'][0]['length_seconds'])->toBeInt()
        ->and($page['items'][0]['views'])->toBeInt()
        ->and($page['items'][0]['type'])->toBe('ARCHIVE')
        ->and($page['items'][0]['thumbnail_url'])->toEndWith('thumb0-{width}x{height}.jpg')
        ->and($page['items'][0]['thumbnail_url'])->toContain('//thumb/')
        ->and($page['items'][0]['category'])->toBe(['id' => '1702520304', 'name' => 'Path of Exile 2'])
        ->and($page['cursor'])->toBeNull();
});

test('channelVideos maps type and sort to Twitch enums and lowercases the login', function () {
    vodFake(vodFixture('channel_videos'));
    app(TwitchGqlService::class)->channelVideos('Shroud', 'highlight', 'views', null, 10);

    Http::assertSent(fn ($r) => $r['variables'] === ['login' => 'shroud', 'type' => 'HIGHLIGHT', 'sort' => 'VIEWS', 'first' => 100]);

    vodFake(vodFixture('channel_videos'));
    app(TwitchGqlService::class)->channelVideos('shroud', 'upload', 'time', null);
    Http::assertSent(fn ($r) => $r['variables']['type'] === 'UPLOAD' && $r['variables']['sort'] === 'TIME' && ! isset($r['variables']['after']));
});

test('channelVideos is empty for an unknown channel', function () {
    vodFake(['data' => ['user' => null]]);
    expect(app(TwitchGqlService::class)->channelVideos('nobody', 'archive', 'time', null))->toBe(['items' => [], 'cursor' => null]);
});

test('channelVideos rejects an unknown type or sort', function () {
    app(TwitchGqlService::class)->channelVideos('shroud', 'bogus', 'time', null);
})->throws(InvalidArgumentException::class);

test('channelClips maps clips', function () {
    $fixture = vodFixture('channel_clips');
    vodFake($fixture);
    $edges = $fixture['data']['user']['clips']['edges'];

    $page = app(TwitchGqlService::class)->channelClips('shroud', 'week', null);

    expect($page['items'])->toHaveCount(count($edges))
        ->and(vodKeys($page['items'][0]))->toBe(CLIP_ITEM_KEYS)
        ->and($page['items'][0]['thumbnail_url'])->toEndWith('thumb-0000000000-{width}x{height}.jpg')
        ->and($page['items'][0]['broadcaster'])->toBe(['login' => 'shroud', 'display_name' => 'shroud'])
        ->and($page['items'][0]['curator'])->toBe(['login' => 'sirstyx98', 'display_name' => 'SirStyx98'])
        ->and($page['items'][0]['category'])->toBe('Path of Exile 2')
        ->and($page['cursor'])->toBeNull();
});

test('channelClips maps the period', function (string $period, string $enum) {
    vodFake(vodFixture('channel_clips'));
    app(TwitchGqlService::class)->channelClips('shroud', $period, null);
    Http::assertSent(fn ($r) => $r['variables']['period'] === $enum && $r['variables']['first'] === 100);
})->with([['day', 'LAST_DAY'], ['week', 'LAST_WEEK'], ['month', 'LAST_MONTH'], ['all', 'ALL_TIME']]);

test('channelClips rejects an unknown period', function () {
    app(TwitchGqlService::class)->channelClips('shroud', 'year', null);
})->throws(InvalidArgumentException::class);

test('channelClips tolerates a missing curator and category', function () {
    $fixture = vodFixture('channel_clips');
    $fixture['data']['user']['clips']['edges'][0]['node']['curator'] = null;
    $fixture['data']['user']['clips']['edges'][0]['node']['game'] = null;
    vodFake($fixture);

    $item = app(TwitchGqlService::class)->channelClips('shroud', 'week', null)['items'][0];

    expect($item['curator'])->toBeNull()->and($item['category'])->toBeNull();
});

test('categoryClips queries the game by id', function () {
    $fixture = vodFixture('category_clips');
    vodFake($fixture);

    $page = app(TwitchGqlService::class)->categoryClips('509658', 'week', null, 5);

    expect(vodKeys($page['items'][0]))->toBe(CLIP_ITEM_KEYS)
        ->and($page['items'])->toHaveCount(min(5, count($fixture['data']['game']['clips']['edges'])));
    Http::assertSent(fn ($r) => $r['variables'] === ['id' => '509658', 'period' => 'LAST_WEEK', 'first' => 100]);
});

test('categoryClips for an unknown category is empty', function () {
    vodFake(['data' => ['game' => null]]);
    expect(app(TwitchGqlService::class)->categoryClips('0', 'day', null))->toBe(['items' => [], 'cursor' => null]);
});

test('video maps the video and its owner', function () {
    vodFake(vodFixture('video'));
    $v = app(TwitchGqlService::class)->video('2958742009');

    expect(vodKeys($v))->toBe(['category', 'id', 'length_seconds', 'owner', 'published_at', 'recording', 'thumbnail_url', 'title', 'type', 'views'])
        ->and(vodKeys($v['owner']))->toBe(['display_name', 'id', 'login', 'profile_image_url'])
        ->and($v['id'])->toBe('2958742009')
        ->and($v['recording'])->toBeFalse()
        ->and($v['owner']['login'])->toBe('shroud')
        ->and($v['thumbnail_url'])->toEndWith('{width}x{height}.jpg');
    Http::assertSent(fn ($r) => $r['variables'] === ['id' => '2958742009']);
});

test('video returns null for an unknown id', function () {
    vodFake(['data' => ['video' => null]]);
    expect(app(TwitchGqlService::class)->video('1'))->toBeNull();
});

test('videoPlaybackToken sends no device id and returns value and signature', function () {
    vodFake(vodFixture('video_token'));
    $t = app(TwitchGqlService::class)->videoPlaybackToken('2958742009');

    expect(vodKeys($t))->toBe(['signature', 'value'])
        ->and(json_decode($t['value'], true)['authorization']['forbidden'])->toBeFalse();
    Http::assertSent(fn ($r) => ! $r->hasHeader('X-Device-Id') && $r['variables'] === ['id' => '2958742009']);
});

test('videoPlaybackToken is null for a video that does not exist', function () {
    vodFake(['data' => ['videoPlaybackAccessToken' => null, 'video' => null]]);

    expect(app(TwitchGqlService::class)->videoPlaybackToken('1'))->toBeNull();
});

test('videoPlaybackToken with an empty token is unavailable', function () {
    vodFake(['data' => ['videoPlaybackAccessToken' => ['value' => '', 'signature' => '']]]);
    app(TwitchGqlService::class)->videoPlaybackToken('1');
})->throws(TwitchUnavailable::class);

test('clip maps details, token and qualities', function () {
    vodFake(vodFixture('clip'));
    $c = app(TwitchGqlService::class)->clip('AgreeableOnerousButterCurseLit-y2omuy9MyuHi7q6e');

    expect(vodKeys($c))->toBe(['broadcaster', 'category', 'created_at', 'curator', 'duration_seconds', 'id', 'qualities', 'replay', 'slug', 'thumbnail_url', 'title', 'token', 'views'])
        ->and(vodKeys($c['token']))->toBe(['signature', 'value'])
        ->and($c['qualities'])->not->toBeEmpty()
        ->and($c['qualities'][0])->toBe([
            'quality' => '1080',
            'frame_rate' => 60.0,
            'source_url' => 'https://d1ndex63qxojbr.cloudfront.net/nauth/3e48bfde-9752-49df-867d-6c48398603ab/landscape/h264/1080/index.mp4',
        ])
        ->and($c['broadcaster']['login'])->toBe('shroud')
        ->and($c['replay'])->toBe(['video_id' => '2324539283', 'start' => 6874]);
    Http::assertSent(fn ($r) => $r['variables'] === ['slug' => 'AgreeableOnerousButterCurseLit-y2omuy9MyuHi7q6e']);
});

test('clip returns null for an unknown slug', function () {
    vodFake(['data' => ['clip' => null]]);
    expect(app(TwitchGqlService::class)->clip('nope'))->toBeNull();
});

test('videoComments maps messages around an offset', function () {
    $fixture = vodFixture('video_comments');
    vodFake($fixture);
    $nodes = array_column($fixture['data']['video']['comments']['edges'], 'node');

    $list = app(TwitchGqlService::class)->videoComments('2958742009', 600);

    expect($list)->toHaveCount(count($nodes))
        ->and(vodKeys($list[0]))->toBe(['badges', 'color', 'fragments', 'id', 'login', 'name', 'offset', 'user_id'])
        ->and($list[0]['offset'])->toBeInt()
        ->and($list[0]['fragments'])->toBe([
            ['text' => 'prob abused one of those gold farming spots ', 'emote_id' => null],
            ['text' => 'LUL', 'emote_id' => '425618'],
        ])
        ->and($list[0]['badges'])->toBe([['set' => 'the-blood-of-dawnwalker-launch', 'version' => '1']])
        ->and($list[0]['color'])->toBe('#1E90FF');
    Http::assertSent(fn ($r) => $r['variables'] === ['id' => '2958742009', 'offset' => 600]);
});

test('videoComments tolerates a deleted commenter and no color, and unknown videos are empty', function () {
    $fixture = vodFixture('video_comments');
    $fixture['data']['video']['comments']['edges'][0]['node']['commenter'] = null;
    $fixture['data']['video']['comments']['edges'][0]['node']['message']['userColor'] = null;
    vodFake($fixture);
    $first = app(TwitchGqlService::class)->videoComments('1', 0)[0];
    expect($first['login'])->toBe('')->and($first['name'])->toBe('')->and($first['color'])->toBeNull();

    vodFake(['data' => ['video' => null]]);
    expect(app(TwitchGqlService::class)->videoComments('1', 0))->toBe([]);
});

test('videosByUsers merges the videos of all channels, newest first, with their owner', function () {
    vodFake(vodFixture('users_videos'));

    $page = app(TwitchGqlService::class)->videosByUsers(['Shroud', 'gorgc', 'shroud'], null, null);

    $published = array_column($page['items'], 'published_at');
    $sorted = $published;
    rsort($sorted);
    expect($page['items'])->toHaveCount(6)
        ->and($published)->toBe($sorted)
        ->and(array_unique(array_column(array_column($page['items'], 'owner'), 'login')))->toHaveCount(2)
        ->and(vodKeys($page['items'][0]))->toBe(vodKeys([...array_flip(VIDEO_ITEM_KEYS), 'owner' => 1]))
        ->and(vodKeys($page['items'][0]['owner']))->toBe(['display_name', 'id', 'login', 'profile_image_url'])
        ->and($page['cursor'])->toBeNull();
    Http::assertSent(fn ($r) => $r['variables'] === ['logins' => ['gorgc', 'shroud'], 'first' => 20, 'type' => null]);
});

test('videosByUsers leaves out a running recording and channels without videos', function () {
    $body = vodFixture('users_videos');
    $running = $body['data']['users'][0]['videos']['edges'][0]['node']['id'];
    $body['data']['users'][0]['videos']['edges'][0]['node']['status'] = 'RECORDING';
    $body['data']['users'][1]['videos'] = null;
    $body['data']['users'][] = null;
    vodFake($body);

    $items = app(TwitchGqlService::class)->videosByUsers(['shroud', 'gorgc', 'gone'], null, null)['items'];

    expect(array_column($items, 'id'))->toHaveCount(2)->not->toContain($running);
});

test('videosByUsers sends one request per 100 channels, reuses it for 5 minutes and serves slices', function () {
    $body = vodFixture('users_videos');
    $node = $body['data']['users'][0]['videos']['edges'][0]['node'];
    $body['data']['users'][0]['videos']['edges'] = array_map(fn (int $i) => ['node' => ['id' => (string) $i] + $node], range(1, 200));
    $body['data']['users'] = [$body['data']['users'][0]];
    vodFake($body);
    $service = app(TwitchGqlService::class);
    $logins = array_map(fn (int $i) => "channel{$i}", range(1, 150));

    // 2 requests x 200 videos, cut to the newest 300.
    expect(vodSliceCounts(fn ($cursor) => $service->videosByUsers($logins, 'archive', $cursor)))->toBe(array_fill(0, 10, 30));
    $this->travel(299)->seconds();
    $service->videosByUsers(array_reverse($logins), 'archive', null);
    Http::assertSentCount(2);
    Http::assertSent(fn ($r) => count($r['variables']['logins']) === 50 && $r['variables']['type'] === 'ARCHIVE');

    $service->videosByUsers($logins, 'highlight', null);
    Http::assertSentCount(4);
});

test('videosByUsers sends nothing without channels or with a bad cursor', function () {
    vodFake(vodFixture('users_videos'));
    $service = app(TwitchGqlService::class);

    expect($service->videosByUsers([], null, null))->toBe(['items' => [], 'cursor' => null])
        ->and($service->videosByUsers(['shroud'], null, 'abc'))->toBe(['items' => [], 'cursor' => null]);
    Http::assertNothingSent();
});

/** What Twitch answers for the clips of several channels, with these views. */
function usersClipsBody(array ...$viewsPerChannel): array
{
    $node = vodFixture('channel_clips')['data']['user']['clips']['edges'][0]['node'];
    $edge = fn (int $views) => ['node' => ['id' => "clip-{$views}", 'viewCount' => $views] + $node];

    return ['data' => ['users' => array_map(fn (array $views) => ['clips' => ['edges' => array_map($edge, $views)]], $viewsPerChannel)]];
}

test('clipsByUsers merges the clips of all channels, most viewed first', function () {
    $body = usersClipsBody([900, 20], [500, 30]);
    $body['data']['users'][] = ['clips' => null];
    $body['data']['users'][] = null;
    vodFake($body);

    $page = app(TwitchGqlService::class)->clipsByUsers(['Shroud', 'gorgc', 'shroud', 'quiet', 'gone'], 'day', null);

    expect(array_column($page['items'], 'views'))->toBe([900, 500, 30, 20])->and($page['cursor'])->toBeNull();
    Http::assertSent(fn ($r) => $r['variables'] === ['logins' => ['gone', 'gorgc', 'quiet', 'shroud'], 'first' => 10, 'period' => 'LAST_DAY']);
});

test('clipsByUsers reads what Twitch answers', function () {
    vodFake(vodFixture('users_clips'));

    $items = app(TwitchGqlService::class)->clipsByUsers(['shroud', 'gorgc'], 'week', null)['items'];

    expect(array_column($items, 'views'))->toBe([2148, 1659, 1062, 378, 359, 209])
        ->and(vodKeys($items[0]))->toBe(CLIP_ITEM_KEYS)
        ->and($items[3]['category'])->toBe('World of Warcraft');
});

test('clipsByUsers reuses its list for 5 minutes, one per period', function () {
    vodFake(usersClipsBody([900, 20]));
    $service = app(TwitchGqlService::class);

    $service->clipsByUsers(['shroud', 'gorgc'], 'week', null);
    $this->travel(299)->seconds();
    $service->clipsByUsers(['gorgc', 'shroud'], 'week', null);
    Http::assertSentCount(1);

    $service->clipsByUsers(['gorgc', 'shroud'], 'month', null);
    Http::assertSentCount(2);
});

test('clipsByUsers sends nothing without channels or with a bad cursor', function () {
    vodFake(usersClipsBody([1]));
    $service = app(TwitchGqlService::class);

    expect($service->clipsByUsers([], 'week', null))->toBe(['items' => [], 'cursor' => null])
        ->and($service->clipsByUsers(['shroud'], 'week', 'abc'))->toBe(['items' => [], 'cursor' => null]);
    Http::assertNothingSent();
});

test('clipsByUsers does not take a failed lookup for no clips', function (array $path) {
    $body = usersClipsBody([900], []);
    $body['data']['users'][0] = ['clips' => null];
    $body['errors'] = [['message' => 'service timeout', 'path' => ['users', 0, ...$path]]];
    vodFake($body);

    expect(fn () => app(TwitchGqlService::class)->clipsByUsers(['anna', 'bert'], 'week', null))->toThrow(TwitchUnavailable::class);

    // One channel less doesn't hide the others.
    $body['data']['users'][1] = usersClipsBody([20])['data']['users'][0];
    vodFake($body);
    expect(app(TwitchGqlService::class)->clipsByUsers(['anna', 'bert'], 'week', null)['items'])->toHaveCount(1);
})->with([[['clips']], [['clips', 'edges']]]);
