<?php

use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function gqlFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

function streamsPage(array $ids, bool $hasNext): array
{
    $node = gqlFixture('category_streams')['data']['game']['streams']['edges'][0]['node'];
    $edges = array_map(fn ($id) => ['cursor' => "c{$id}", 'node' => ['id' => (string) $id] + $node], $ids);

    return ['data' => ['game' => ['id' => '1', 'name' => 'G', 'streams' => ['pageInfo' => ['hasNextPage' => $hasNext], 'edges' => $edges]]]];
}

beforeEach(fn () => Cache::flush());

test('getAllStreamsForCategory asks once for the first 100 and never sends a cursor', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(streamsPage([1, 2], true))]);
    $streams = app(TwitchGqlService::class)->getAllStreamsForCategory('1');
    expect(array_column($streams, 'id'))->toBe(['1', '2'])->and($streams[0])->toHaveKey('user_login');
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['variables']['first'] === 100 && ! array_key_exists('after', $r['variables']) && ! array_key_exists('languages', $r['variables']));
});

test('getAllStreamsForCategory honours the first argument', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(streamsPage([1], false))]);
    app(TwitchGqlService::class)->getAllStreamsForCategory('1', [], 1);
    Http::assertSent(fn ($r) => $r['variables']['first'] === 1);
});

test('getAllStreamsForCategory scans each language once and merges without duplicates', function () {
    Http::fake(['gql.twitch.tv/*' => Http::sequence()->push(streamsPage([1, 2], false))->push(streamsPage([2, 3], false))]);
    $streams = app(TwitchGqlService::class)->getAllStreamsForCategory('1', ['de', 'fr']);
    expect(array_column($streams, 'id'))->toBe(['1', '2', '3']);
    Http::assertSentCount(2);
    $sent = Http::recorded()->map(fn ($pair) => $pair[0]['variables']);
    expect($sent->pluck('languages')->all())->toBe([['DE'], ['FR']])
        ->and($sent->every(fn ($v) => $v['first'] === 100 && ! array_key_exists('after', $v)))->toBeTrue();
});

test('getAllStreamsForCategory scans at most ten languages, ignoring duplicates and unknown codes', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(streamsPage([1], false))]);
    $codes = ['de', 'DE', 'xx', 'en', 'fr', 'es', 'it', 'pt', 'ru', 'ja', 'ko', 'nl', 'pl', 'sv'];
    app(TwitchGqlService::class)->getAllStreamsForCategory('1', $codes);
    Http::assertSentCount(10);
    $langs = Http::recorded()->map(fn ($pair) => $pair[0]['variables']['languages'][0])->all();
    expect($langs)->toBe(['DE', 'EN', 'FR', 'ES', 'IT', 'PT', 'RU', 'JA', 'KO', 'NL']);
});

test('getAllStreamsForCategory scans 12 languages as 10 requests', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(streamsPage([1], false))]);
    app(TwitchGqlService::class)->getAllStreamsForCategory('1', ['ar', 'bg', 'ca', 'cs', 'da', 'de', 'el', 'en', 'es', 'fi', 'fr', 'hi']);
    Http::assertSentCount(10);
});

test('getAllStreamsForCategory with only unknown languages makes no request', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(streamsPage([1], false))]);
    expect(app(TwitchGqlService::class)->getAllStreamsForCategory('1', ['xx']))->toBe([]);
    Http::assertNothingSent();
});

test('getAllStreamsForCategory returns nothing for an unknown category', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['game' => null]])]);
    expect(app(TwitchGqlService::class)->getAllStreamsForCategory('0'))->toBe([]);
});

test('getStreamsByUsers skips offline users and batches 100 logins per request', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(gqlFixture('users_by_login'))]);
    $logins = array_map(fn ($i) => "user{$i}", range(1, 150));
    $live = collect(gqlFixture('users_by_login')['data']['users'])->whereNotNull('stream')->count();
    $streams = app(TwitchGqlService::class)->getStreamsByUsers($logins);
    Http::assertSentCount(2);
    expect($streams)->toHaveCount($live * 2)->and($streams[0])->toHaveKeys(['user_login', 'viewer_count']);
});

test('getUsers maps profile images', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(gqlFixture('users_by_login'))]);
    $users = app(TwitchGqlService::class)->getUsers(['twitch']);
    expect($users[0])->toHaveKeys(['id', 'login', 'display_name', 'profile_image_url'])
        ->and($users[0]['profile_image_url'])->not->toBeEmpty()
        ->and($users[0]['login'])->toBe('twitch');
});

test('getUsersByIds maps users', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(gqlFixture('users_by_id'))]);
    $users = app(TwitchGqlService::class)->getUsersByIds(['12826']);
    expect($users[0]['id'])->toBe('12826')->and($users[0]['display_name'])->toBe('Twitch');
});

test('getUsers with no logins sends nothing', function () {
    Http::fake();
    expect(app(TwitchGqlService::class)->getUsers([]))->toBe([]);
    Http::assertNothingSent();
});

test('getCategories keeps input order and skips unknown ids', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['c0' => ['id' => '1', 'name' => 'A', 'boxArtURL' => 'https://x/1-52x72.jpg'], 'c1' => null, 'c2' => ['id' => '3', 'name' => 'C', 'boxArtURL' => null]]])]);
    $cats = app(TwitchGqlService::class)->getCategories(['1', '2', '3']);
    expect(array_column($cats, 'id'))->toBe(['1', '3'])
        ->and($cats[0]['box_art_url'])->toBe('https://x/1-{width}x{height}.jpg');
});

test('getCategories sends at most 50 aliases per request', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => []])]);
    app(TwitchGqlService::class)->getCategories(array_map('strval', range(1, 120)));
    Http::assertSentCount(3);
});

test('searchCategories returns box art templates', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(gqlFixture('search_categories'))]);
    $r = app(TwitchGqlService::class)->searchCategories('fortnite');
    expect($r[0])->toBe(['id' => '33214', 'name' => 'Fortnite', 'box_art_url' => 'https://static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg']);
});

test('streamPlaybackToken sends a device id and returns value and signature', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(gqlFixture('playback_token'))]);
    $t = app(TwitchGqlService::class)->streamPlaybackToken('tumblurr', 'dev123');
    expect($t)->toHaveKeys(['value', 'signature'])->and($t['signature'])->not->toBeEmpty();
    Http::assertSent(fn ($r) => $r->header('X-Device-Id') === ['dev123']
        && $r['variables']['login'] === 'tumblurr' && $r['variables']['isLive'] === true
        && $r['variables']['playerType'] === 'site');
});

test('failures surface as TwitchUnavailable', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);
    expect(fn () => app(TwitchGqlService::class)->getUsers(['a']))->toThrow(TwitchUnavailable::class);
});

test('a user whose lookup failed is unavailable, not unknown', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response([
        'data' => ['users' => [null]],
        'errors' => [['message' => 'service timeout', 'path' => ['users', 0]]],
    ])]);
    expect(fn () => app(TwitchGqlService::class)->getUsers(['a']))->toThrow(TwitchUnavailable::class, 'service timeout');
});

test('one user whose lookup failed does not take the others along', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response([
        'data' => ['users' => [null, ['id' => '2', 'login' => 'b']]],
        'errors' => [['message' => 'service timeout', 'path' => ['users', 0]]],
    ])]);
    expect(array_column(app(TwitchGqlService::class)->getUsers(['a', 'b']), 'login'))->toBe(['b']);
});

test('getAllStreamsForCategory reports a missing stream list as unavailable, not as empty', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response([
        'data' => ['game' => ['streams' => null]],
        'errors' => [['message' => 'service timeout', 'path' => ['game', 'streams']]],
    ])]);
    expect(fn () => app(TwitchGqlService::class)->getAllStreamsForCategory('1'))->toThrow(TwitchUnavailable::class);
});

test('getAllStreamsForCategory finds nothing in a category Twitch does not know', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['game' => null]])]);
    expect(app(TwitchGqlService::class)->getAllStreamsForCategory('1'))->toBe([]);
});
