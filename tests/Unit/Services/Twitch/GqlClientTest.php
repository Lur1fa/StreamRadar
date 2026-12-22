<?php

use App\Models\Setting;
use App\Services\Twitch\GqlClient;
use App\Services\Twitch\GqlQueries;
use App\Services\Twitch\TwitchIntegrityRequired;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

test('sends the web client id and no credentials', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['user' => ['id' => '1']]])]);
    expect(app(GqlClient::class)->query('query { user(login: "x") { id } }'))->toBe(['user' => ['id' => '1']]);
    Http::assertSent(fn ($r) => $r->url() === 'https://gql.twitch.tv/gql'
        && $r->header('Client-Id') === ['kimne78kx3ncx6brgo4mv6wki5h1ko']
        && $r->header('User-Agent') === [config('relay.user_agent')]
        && $r->header('Content-Type') === ['application/json']
        && ! $r->hasHeader('Authorization') && ! $r->hasHeader('Cookie'));
});

test('uses the client id an admin stored', function () {
    Setting::set('twitch_gql_client_id', str_repeat('a', 30));
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['x' => 1]])]);
    app(GqlClient::class)->query('query { x }');
    Http::assertSent(fn ($r) => $r->header('Client-Id') === [str_repeat('a', 30)]);
});

test('throws TwitchUnavailable when errors come without data', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['errors' => [['message' => 'service timeout']], 'data' => null])]);
    expect(fn () => app(GqlClient::class)->query('query { x }'))->toThrow(TwitchUnavailable::class, 'service timeout');
});

test('throws TwitchUnavailable when a requested field failed', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response([
        'data' => ['video' => null],
        'errors' => [['message' => 'service timeout', 'path' => ['video']]],
    ])]);
    expect(fn () => app(GqlClient::class)->query('query { video(id: "1") { id } }'))->toThrow(TwitchUnavailable::class, 'service timeout');
});

test('returns the data when only a part inside a field failed', function () {
    $data = ['user' => ['id' => '1', 'followers' => null]];
    Http::fake(['gql.twitch.tv/*' => Http::response([
        'data' => $data,
        'errors' => [['message' => 'service timeout', 'path' => ['user', 'followers']]],
    ])]);
    expect(app(GqlClient::class)->query('query { user(login: "x") { id followers { totalCount } } }'))->toBe($data);
});

test('returns partial data even when errors are present', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response([
        'data' => ['a' => null, 'b' => ['id' => '2']],
        'errors' => [['message' => 'not found']],
    ])]);
    expect(app(GqlClient::class)->query('query { a b }'))->toBe(['a' => null, 'b' => ['id' => '2']]);
});

test('opens the circuit after five consecutive failures', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);
    foreach (range(1, 5) as $_) {
        rescue(fn () => app(GqlClient::class)->query('query { x }'), report: false);
    }
    expect(fn () => app(GqlClient::class)->query('query { x }'))->toThrow(TwitchUnavailable::class);
    Http::assertSentCount(5);
});

test('persisted sends operationName and the sha256 hash', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['ok' => true]])]);
    $data = app(GqlClient::class)->persisted('PlaybackAccessToken', 'abc', ['login' => 'x'], GqlQueries::PLAYBACK_TOKEN);
    expect($data)->toBe(['ok' => true]);
    Http::assertSent(fn ($r) => $r->data()['operationName'] === 'PlaybackAccessToken'
        && $r->data()['extensions']['persistedQuery'] === ['version' => 1, 'sha256Hash' => 'abc']
        && $r->data()['variables'] === ['login' => 'x']
        && ! isset($r->data()['query']));
});

test('persisted falls back to the full query when the hash is unknown', function () {
    Http::fakeSequence('gql.twitch.tv/*')
        ->push(['errors' => [['message' => 'PersistedQueryNotFound']]])
        ->push(['data' => ['streamPlaybackAccessToken' => ['value' => 'v', 'signature' => 's']]]);
    $data = app(GqlClient::class)->persisted('PlaybackAccessToken', 'abc', ['login' => 'x'], GqlQueries::PLAYBACK_TOKEN);
    expect($data['streamPlaybackAccessToken']['signature'])->toBe('s');
    Http::assertSentCount(2);
    Http::assertSent(fn ($r) => isset($r->data()['query']));
});

test('passes extra headers such as X-Device-Id', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['x' => 1]])]);
    app(GqlClient::class)->query('query { x }', [], ['X-Device-Id' => 'abc']);
    Http::assertSent(fn ($r) => $r->header('X-Device-Id') === ['abc']);
});

test('playback hash defaults and can be overridden', function () {
    expect(app(GqlClient::class)->playbackHash())->toBe(GqlClient::DEFAULT_PLAYBACK_HASH);
    Setting::set('twitch_playback_hash', 'custom');
    expect(app(GqlClient::class)->playbackHash())->toBe('custom');
});

test('categoriesById builds aliased queries', function () {
    expect(GqlQueries::categoriesById(2))->toBe('query($id0: ID!, $id1: ID!) { c0: game(id: $id0) { id name boxArtURL(width: 52, height: 72) } c1: game(id: $id1) { id name boxArtURL(width: 52, height: 72) } }');
});

test('an integrity refusal throws TwitchIntegrityRequired', function (array $payload) {
    Http::fake(['gql.twitch.tv/*' => Http::response($payload)]);
    expect(fn () => app(GqlClient::class)->query('query { games(first: 30) { edges { node { id } } } }'))
        ->toThrow(TwitchIntegrityRequired::class);
    expect(new TwitchIntegrityRequired)->toBeInstanceOf(TwitchUnavailable::class);
})->with([
    'null data' => [['data' => ['games' => null], 'errors' => [['message' => 'failed integrity check', 'extensions' => ['code' => 'IntegrityCheckFailed']]]]],
    'partial data' => [['data' => ['game' => ['streams' => null]], 'errors' => [['message' => 'x', 'extensions' => ['code' => 'IntegrityCheckFailed']]]]],
    'message only' => [['data' => null, 'errors' => [['message' => 'failed integrity check']]]],
]);

test('an integrity refusal does not open the circuit breaker', function () {
    $refused = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/integrity_refused.json')), true);
    Http::fake(['gql.twitch.tv/*' => Http::sequence()
        ->push($refused)->push($refused)->push($refused)->push($refused)->push($refused)->push($refused)
        ->push(['data' => ['ok' => true]])]);
    foreach (range(1, 6) as $_) {
        rescue(fn () => app(GqlClient::class)->query('query { games { id } }'), report: false);
    }
    expect(app(GqlClient::class)->query('query { ok }'))->toBe(['ok' => true]);
    Http::assertSentCount(7);
});

test('the integrity warning is logged once per hour', function () {
    Log::spy();
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => null, 'errors' => [['message' => 'failed integrity check', 'extensions' => ['code' => 'IntegrityCheckFailed']]]])]);
    foreach (range(1, 2) as $_) {
        rescue(fn () => app(GqlClient::class)->query('query { searchFor(userQuery: "x") { id } }'), report: false);
    }
    Log::shouldHaveReceived('warning')->once()->with('Twitch now requires an integrity token for: searchFor');
});
