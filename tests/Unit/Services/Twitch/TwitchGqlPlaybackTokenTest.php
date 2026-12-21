<?php

use App\Services\Twitch\TwitchGqlService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(fn () => Cache::flush());

function playbackTokenFixture(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/playback_token.json')), true);
}

test('the playback token request names the player type and platform', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(playbackTokenFixture())]);

    $t = app(TwitchGqlService::class)->streamPlaybackToken('x', 'dev', 'popout', 'ios');
    expect($t)->toHaveKeys(['value', 'signature']);
    Http::assertSent(fn (ClientRequest $r) => $r['variables']['login'] === 'x'
        && $r['variables']['playerType'] === 'popout' && $r['variables']['platform'] === 'ios');

    Http::fake(['gql.twitch.tv/*' => Http::response(playbackTokenFixture())]);
    app(TwitchGqlService::class)->streamPlaybackToken('x', 'dev');
    Http::assertSent(fn (ClientRequest $r) => $r['variables']['playerType'] === 'site' && $r['variables']['platform'] === 'web');
});

test('the fallback query passes the player type and platform as variables', function () {
    Http::fake(['gql.twitch.tv/*' => Http::sequence()
        ->push(['errors' => [['message' => 'PersistedQueryNotFound']]])
        ->push(playbackTokenFixture())]);

    app(TwitchGqlService::class)->streamPlaybackToken('x', 'dev', 'frontpage', 'ios');

    Http::assertSent(fn (ClientRequest $r) => isset($r['query'])
        && str_contains($r['query'], '$playerType: String!') && str_contains($r['query'], '$platform: String!')
        && str_contains($r['query'], 'playerType: $playerType') && str_contains($r['query'], 'platform: $platform')
        && $r['variables']['playerType'] === 'frontpage' && $r['variables']['platform'] === 'ios');
});
