<?php

use App\Services\Twitch\TwitchHealthCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(fn () => Cache::flush());

function healthTokenBody(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/playback_token.json')), true);
}

test('every check passes when Twitch answers', function () {
    Http::fake(['gql.twitch.tv/*' => Http::sequence()->push(['data' => ['user' => ['id' => '12826']]])->push(healthTokenBody())]);

    $checks = app(TwitchHealthCheck::class)->run();

    expect(array_column($checks, 'check'))->toBe(['graphql', 'playback_token'])
        ->and(array_column($checks, 'ok'))->toBe([true, true]);
});

test('failures are reported without raw error text', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $checks = app(TwitchHealthCheck::class)->run();

    expect(array_column($checks, 'ok'))->toBe([false, false])
        ->and($checks[0]['detail'])->toBe('Twitch did not answer');
});

test('twitch:check prints one line per check and fails when one fails', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->artisan('twitch:check')
        ->expectsOutputToContain('[FAIL] graphql')
        ->assertExitCode(1);
});

test('twitch:check succeeds when all checks pass', function () {
    Http::fake(['gql.twitch.tv/*' => Http::sequence()->push(['data' => ['user' => ['id' => '12826']]])->push(healthTokenBody())]);

    $this->artisan('twitch:check')->expectsOutputToContain('[OK] graphql')->assertExitCode(0);
});
