<?php

use App\Services\Chat\ChatProbe;
use App\Services\Twitch\TwitchHealthCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    $this->chatProbe = Mockery::mock(ChatProbe::class);
    $this->chatProbe->shouldReceive('probe')->andReturnNull()->byDefault();
    app()->instance(ChatProbe::class, $this->chatProbe);
});

function healthTokenBody(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/playback_token.json')), true);
}

function healthFixture(string $name): string
{
    return file_get_contents(base_path("tests/Fixtures/twitch/{$name}"));
}

/** Twitch answering every step: GraphQL, token, category streams, usher, media playlist, chunk. */
function fakeHealthyTwitch(): void
{
    Http::fake([
        'gql.twitch.tv/*' => Http::sequence()
            ->push(['data' => ['user' => ['id' => '12826']]])
            ->push(healthTokenBody())
            ->push(json_decode(healthFixture('gql/category_streams.json'), true))
            ->push(healthTokenBody()),
        'usher.ttvnw.net/*' => Http::response(healthFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(healthFixture('hls/media_live.m3u8')),
        '*.hls.ttvnw.net/*' => Http::response('chunk', 200, ['Content-Type' => 'video/mp2t']),
    ]);
}

test('every check passes when Twitch answers', function () {
    fakeHealthyTwitch();

    $checks = app(TwitchHealthCheck::class)->run();

    expect(array_column($checks, 'check'))->toBe(['graphql', 'playback_token', 'playlist', 'chunk', 'chat'])
        ->and(array_column($checks, 'ok'))->toBe([true, true, true, true, true]);

    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://usher.ttvnw.net/api/v2/channel/hls/tumblurr.m3u8'));
    Http::assertSent(fn ($r) => $r->url() === 'https://use23.playlist.ttvnw.net/v1/playlist/REDACTED-1.m3u8');
    Http::assertSent(fn ($r) => $r->url() === 'https://dacaf1fd2c05.j.cloudfront.hls.ttvnw.net/v1/segment/REDACTED-1.ts?dna=REDACTED'
        && $r->header('User-Agent') === [config('relay.user_agent')] && ! $r->hasHeader('Cookie'));
});

test('a failing chunk fails only the chunk check', function () {
    Http::fake([
        'gql.twitch.tv/*' => Http::sequence()
            ->push(['data' => ['user' => ['id' => '12826']]])
            ->push(healthTokenBody())
            ->push(json_decode(healthFixture('gql/category_streams.json'), true))
            ->push(healthTokenBody()),
        'usher.ttvnw.net/*' => Http::response(healthFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(healthFixture('hls/media_live.m3u8')),
        '*.hls.ttvnw.net/*' => Http::response('https://secret.example/raw', 403),
    ]);

    $checks = app(TwitchHealthCheck::class)->run();

    expect(array_column($checks, 'ok'))->toBe([true, true, true, false, true])
        ->and($checks[3]['detail'])->toBe('Video chunk request failed');
});

test('failures are reported without raw error text', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $checks = app(TwitchHealthCheck::class)->run();

    expect(array_column($checks, 'ok'))->toBe([false, false, false, false, false])
        ->and($checks[0]['detail'])->toBe('Twitch did not answer')
        ->and($checks[2]['detail'])->toBe('Live playlist request failed')
        ->and($checks[3]['detail'])->toBe('Video chunk request failed');
});

test('twitch:check prints one line per check and fails when one fails', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->artisan('twitch:check')
        ->expectsOutputToContain('[FAIL] graphql')
        ->assertExitCode(1);
});

test('twitch:check succeeds when all checks pass', function () {
    fakeHealthyTwitch();

    $this->artisan('twitch:check')->expectsOutputToContain('[OK] graphql')->assertExitCode(0);
});

test('the chat check probes the live channel found by the playlist check', function () {
    fakeHealthyTwitch();
    $this->chatProbe->shouldReceive('probe')->once()->with('tumblurr', 10)->andReturnNull();

    expect(app(TwitchHealthCheck::class)->run()[4])->toBe(['check' => 'chat', 'ok' => true, 'detail' => 'OK']);
});

test('a silent chat fails only the chat check with a fixed detail, and the log says why', function () {
    fakeHealthyTwitch();
    Log::spy();
    $this->chatProbe->shouldReceive('probe')->andThrow(new RuntimeException('no answer'));

    $checks = app(TwitchHealthCheck::class)->run();

    expect(array_column($checks, 'ok'))->toBe([true, true, true, true, false])
        ->and($checks[4]['detail'])->toBe('Chat connection failed');
    Log::shouldHaveReceived('info')->with('Twitch check failed', ['check' => 'chat', 'exception' => RuntimeException::class, 'error' => 'no answer']);
});
