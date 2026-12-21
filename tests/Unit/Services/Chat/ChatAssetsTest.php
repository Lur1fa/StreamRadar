<?php

use App\Services\Chat\ChatAssets;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function emoteFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/emotes/{$name}.json")), true);
}

function fakeEmoteProviders(array $overrides = []): void
{
    $empty = [
        'betterttv.net/3/cached/emotes/global' => [],
        'betterttv.net/3/cached/users/twitch/*' => ['channelEmotes' => [], 'sharedEmotes' => []],
        'frankerfacez.com/v1/set/global' => ['default_sets' => [], 'sets' => []],
        'frankerfacez.com/v1/room/id/*' => ['sets' => []],
        '7tv.io/v3/emote-sets/global' => ['emotes' => []],
        '7tv.io/v3/users/twitch/*' => ['emote_set' => ['emotes' => []]],
    ];
    $map = [];
    foreach (array_merge($empty, $overrides) as $pattern => $body) {
        $map['*'.$pattern] = $body instanceof Illuminate\Http\Client\PromiseInterface || $body instanceof PromiseInterface
            ? $body : Http::response($body);
    }
    Http::fake($map);
}

beforeEach(fn () => Cache::flush());

test('badge keys map to relayed urls and channel overrides global', function () {
    $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/badges.json')), true)['data'];
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => [
        'badges' => [
            ['setID' => 'subscriber', 'version' => '0', 'title' => 'g', 'imageURL' => 'https://static-cdn.jtvnw.net/badges/v1/global/2'],
            ['setID' => 'moderator', 'version' => '1', 'title' => 'm', 'imageURL' => 'https://static-cdn.jtvnw.net/badges/v1/mod/2'],
        ],
        'user' => ['broadcastBadges' => [
            ['setID' => 'subscriber', 'version' => '0', 'title' => 'c', 'imageURL' => 'https://static-cdn.jtvnw.net/badges/v1/channel/2'],
        ]],
    ]])]);

    $badges = app(ChatAssets::class)->badges('1000');

    expect($badges)->toHaveKeys(['subscriber/0', 'moderator/1'])
        ->and($badges['subscriber/0'])->toStartWith('/relay/img/')->toContain('/badges/v1/channel/2')
        ->and($badges['moderator/1'])->toContain('/badges/v1/mod/2');
    expect($fixture['badges'])->not->toBeEmpty();
});

test('badges from the recorded fixture are all relayed', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/badges.json')), true))]);

    $badges = app(ChatAssets::class)->badges('77827128');

    expect($badges)->not->toBeEmpty();
    foreach ($badges as $url) {
        expect($url)->toStartWith('/relay/img/');
    }
});

test('emotes include a known bttv global code from the fixture', function () {
    $global = emoteFixture('bttv_global');
    fakeEmoteProviders(['betterttv.net/3/cached/emotes/global' => $global]);

    $emotes = app(ChatAssets::class)->emotes('1000');

    $first = $global[0];
    expect($emotes)->toHaveKey($first['code'])
        ->and($emotes[$first['code']]['u'])->toStartWith('/relay/img/')->toContain("cdn.betterttv.net/emote/{$first['id']}/1x");
});

test('ffz and 7tv fixtures yield relayed emotes', function () {
    fakeEmoteProviders([
        'frankerfacez.com/v1/set/global' => emoteFixture('ffz_global'),
        'frankerfacez.com/v1/room/id/*' => emoteFixture('ffz_room'),
        '7tv.io/v3/emote-sets/global' => emoteFixture('7tv_global'),
        '7tv.io/v3/users/twitch/*' => emoteFixture('7tv_user'),
    ]);

    $emotes = app(ChatAssets::class)->emotes('77827128');

    expect($emotes)->toHaveKeys(['OMEGALUL', 'SteerR', 'pepeJAM']);
    expect($emotes['pepeJAM']['u'])->toContain('cdn.7tv.app/emote/01EZY967K0000CYST6006V20T8/1x.webp');
    foreach ($emotes as $emote) {
        expect($emote['u'])->toStartWith('/relay/img/');
    }
});

test('precedence: 7tv over bttv over ffz', function () {
    fakeEmoteProviders([
        'frankerfacez.com/v1/set/global' => ['default_sets' => [3], 'sets' => ['3' => ['emoticons' => [
            ['name' => 'Clash', 'urls' => ['1' => '//cdn.frankerfacez.com/emote/1/1']],
            ['name' => 'Two', 'urls' => ['1' => 'http://cdn.frankerfacez.com/emote/2/1']],
        ]]]],
        'betterttv.net/3/cached/emotes/global' => [['id' => 'b1', 'code' => 'Clash'], ['id' => 'b2', 'code' => 'Two']],
        '7tv.io/v3/emote-sets/global' => ['emotes' => [
            ['name' => 'Clash', 'data' => ['host' => ['url' => '//cdn.7tv.app/emote/s1']]],
        ]],
    ]);

    $emotes = app(ChatAssets::class)->emotes('1000');

    expect($emotes['Clash']['u'])->toContain('cdn.7tv.app/emote/s1/1x.webp')
        ->and($emotes['Two']['u'])->toContain('cdn.betterttv.net/emote/b2/1x');
});

test('a failing provider leaves the others intact', function () {
    Http::fake([
        '*7tv.io/v3/emote-sets/global' => Http::response('x', 500),
        '*betterttv.net/3/cached/emotes/global' => Http::response([['id' => 'b1', 'code' => 'Only']]),
        '*' => Http::response(['emotes' => [], 'sets' => [], 'channelEmotes' => [], 'sharedEmotes' => [], 'emote_set' => ['emotes' => []]]),
    ]);

    $emotes = app(ChatAssets::class)->emotes('1000');

    expect($emotes)->toHaveKey('Only');
});

test('emotes are cached', function () {
    fakeEmoteProviders();
    app(ChatAssets::class)->emotes('1000');
    $count = count(Http::recorded());
    app(ChatAssets::class)->emotes('1000');

    expect(count(Http::recorded()))->toBe($count);
});

test('malformed provider bodies are skipped and do not break the others', function (string $pattern, array $body) {
    Http::fake([
        $pattern => Http::response($body),
        '*betterttv.net/3/cached/emotes/global' => Http::response([['id' => 'b1', 'code' => 'Only']]),
        '*' => Http::response(['emotes' => [], 'sets' => [], 'channelEmotes' => [], 'sharedEmotes' => [], 'emote_set' => ['emotes' => []]]),
    ]);

    expect(app(ChatAssets::class)->emotes('1000'))->toHaveKey('Only');
})->with([
    'ffz' => ['*frankerfacez.com/v1/set/global', ['sets' => 'x']],
    'bttv user' => ['*betterttv.net/3/cached/users/twitch/*', ['channelEmotes' => 5]],
    '7tv' => ['*7tv.io/v3/users/twitch/*', ['emote_set' => ['emotes' => 'x']]],
]);

test('malformed badges yield empty lists', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['badges' => 'x', 'user' => ['broadcastBadges' => 5]]])]);

    expect(app(ChatAssets::class)->badges('1000'))->toBe([]);
});

test('object prototype names are dropped', function () {
    Http::fake([
        '*betterttv.net/3/cached/emotes/global' => Http::response([
            ['id' => 'a', 'code' => '__proto__'], ['id' => 'b', 'code' => 'constructor'],
            ['id' => 'c', 'code' => 'toString'], ['id' => 'd', 'code' => 'Fine'],
        ]),
        '*' => Http::response(['emotes' => [], 'sets' => [], 'channelEmotes' => [], 'sharedEmotes' => [], 'emote_set' => ['emotes' => []]]),
    ]);

    expect(array_keys(app(ChatAssets::class)->emotes('1000')))->toBe(['Fine']);
});

test('numeric emote names survive merging and stay keyed by their exact name', function () {
    fakeEmoteProviders([
        'betterttv.net/3/cached/emotes/global' => [['id' => 'b1984', 'code' => '1984']],
        '7tv.io/v3/emote-sets/global' => ['emotes' => [
            ['name' => 'Pog', 'data' => ['host' => ['url' => '//cdn.7tv.app/emote/pog']]],
        ]],
    ]);

    $emotes = app(ChatAssets::class)->emotes('1000');

    expect($emotes)->toHaveCount(2)
        ->and($emotes[1984]['u'])->toContain('cdn.betterttv.net/emote/b1984/1x')
        ->and($emotes['Pog']['u'])->toContain('cdn.7tv.app/emote/pog/1x.webp')
        ->and(array_key_exists(0, $emotes))->toBeFalse()
        ->and(array_key_exists(1, $emotes))->toBeFalse()
        ->and(json_encode((object) $emotes))->toContain('"1984":');
});

test('badges without a string image url are skipped instead of throwing', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => [
        'badges' => [
            ['setID' => 'bad-array', 'version' => '0', 'imageURL' => ['https://static-cdn.jtvnw.net/badges/v1/x/2']],
            ['setID' => 'bad-int', 'version' => '0', 'imageURL' => 5],
            ['setID' => 'bad-null', 'version' => '0', 'imageURL' => null],
            ['setID' => 'bad-missing', 'version' => '0'],
            ['setID' => 'moderator', 'version' => '1', 'imageURL' => 'https://static-cdn.jtvnw.net/badges/v1/mod/2'],
        ],
        'user' => ['broadcastBadges' => []],
    ]])]);

    $badges = app(ChatAssets::class)->badges('2000');

    expect(array_keys($badges))->toBe(['moderator/1']);
});

test('7tv emotes use the chosen format with a webp fallback', function () {
    $emote = fn (string $name, array $files) => ['name' => $name, 'data' => ['host' => [
        'url' => "//cdn.7tv.app/emote/{$name}", 'files' => array_map(fn ($f) => ['name' => $f], $files),
    ]]];
    fakeEmoteProviders(['7tv.io/v3/emote-sets/global' => ['emotes' => [
        $emote('Both', ['1x.webp', '2x.webp', '1x.avif', '2x.avif']),
        $emote('Old', ['1x.webp', '2x.webp']),
    ]]]);
    $assets = app(ChatAssets::class);

    $avif = $assets->emotes('1000', 'avif');
    expect($avif['Both']['u'])->toEndWith('emote/Both/1x.avif')
        ->and($avif['Both']['u2'])->toEndWith('emote/Both/2x.avif')
        ->and($avif['Old']['u'])->toEndWith('emote/Old/1x.webp')
        ->and($assets->emotes('1000')['Both']['u'])->toEndWith('emote/Both/1x.webp');
});

test('7tv zero-width and unlisted flags are kept', function () {
    $data = fn (array $over) => ['host' => ['url' => '//cdn.7tv.app/emote/x'], 'listed' => true, 'flags' => 0, ...$over];
    fakeEmoteProviders(['7tv.io/v3/emote-sets/global' => ['emotes' => [
        ['name' => 'Plain', 'flags' => 0, 'data' => $data([])],
        ['name' => 'ByUse', 'flags' => 1, 'data' => $data([])],
        ['name' => 'ByEmote', 'flags' => 0, 'data' => $data(['flags' => 256])],
        ['name' => 'Unlisted', 'flags' => 0, 'data' => $data(['listed' => false])],
    ]]]);

    $emotes = app(ChatAssets::class)->emotes('1000');

    expect(array_keys($emotes['Plain']))->toBe(['u', 'u2'])
        ->and($emotes['ByUse']['z'])->toBeTrue()
        ->and($emotes['ByEmote']['z'])->toBeTrue()
        ->and($emotes['Unlisted'])->toHaveKey('h', true)->not->toHaveKey('z');
});

test('ffz modifier emotes are zero-width, effect icons carry their effect flags', function () {
    $emote = fn (string $name, bool $modifier, int $flags) => ['name' => $name, 'modifier' => $modifier, 'modifier_flags' => $flags,
        'urls' => ['1' => 'https://cdn.frankerfacez.com/emote/1/1', '2' => 'https://cdn.frankerfacez.com/emote/1/2']];
    fakeEmoteProviders(['frankerfacez.com/v1/set/global' => ['sets' => ['3' => ['emoticons' => [
        $emote('Hat', true, 0), $emote('ffzSpin', true, 129), $emote('Plain', false, 0),
    ]]]]]);

    $emotes = app(ChatAssets::class)->emotes('1000');

    expect($emotes['Hat'])->toHaveKey('z', true)
        ->and($emotes['Hat']['u2'])->toEndWith('emote/1/2')
        ->and($emotes['Hat'])->not->toHaveKey('fx')
        ->and($emotes['ffzSpin'])->toHaveKey('fx', 128)->not->toHaveKey('z')
        ->and($emotes['Plain'])->not->toHaveKey('z')->not->toHaveKey('fx');
});
