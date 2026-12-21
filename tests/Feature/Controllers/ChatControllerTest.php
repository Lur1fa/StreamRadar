<?php

use App\Models\User;
use App\Services\Chat\ChatAssets;
use App\Services\Chat\ChatDemand;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(fn () => Cache::flush());

function chatGql(array $channelUser, bool $unavailable = false): void
{
    Http::fake([
        'gql.twitch.tv/*' => function ($request) use ($channelUser, $unavailable) {
            if ($unavailable) {
                return Http::response('down', 500);
            }
            if (str_contains($request['query'] ?? '', 'broadcastBadges')) {
                return Http::response(['data' => ['badges' => [
                    ['setID' => 'subscriber', 'version' => '0', 'title' => 's', 'imageURL' => 'https://static-cdn.jtvnw.net/badges/v1/x/2'],
                ], 'user' => ['broadcastBadges' => []]]]);
            }

            return Http::response(['data' => ['user' => $channelUser]]);
        },
        'recent-messages.robotty.de/*' => Http::response(file_get_contents(base_path('tests/Fixtures/chat/recent_messages.json'))),
        '*' => Http::response(['emotes' => [], 'sets' => [], 'channelEmotes' => [], 'sharedEmotes' => [], 'emote_set' => ['emotes' => []]]),
    ]);
}

test('guests are redirected', function () {
    auth()->logout();
    Http::fake();
    $this->get('/chat/tumblurr/bootstrap')->assertRedirect('/login');
    $this->post('/chat/tumblurr/presence')->assertRedirect('/login');
    Http::assertNothingSent();
});

test('bootstrap returns channel id, badges, emotes and recent messages', function () {
    chatGql(['id' => '77827128', 'login' => 'tumblurr', 'displayName' => 'Tumblurr']);

    $this->actingAs(User::factory()->create())
        ->getJson('/chat/tumblurr/bootstrap')
        ->assertOk()
        ->assertJsonStructure(['channel_id', 'badges', 'emotes', 'recent'])
        ->assertJsonPath('channel_id', '77827128')
        ->assertJsonCount(2, 'recent')
        ->assertJsonPath('badges.subscriber/0', fn ($v) => str_starts_with($v, '/relay/img/'));
});

test('bootstrap 404s for an unknown channel', function () {
    chatGql([]);
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['user' => null]])]);

    $this->actingAs(User::factory()->create())->getJson('/chat/nobody/bootstrap')->assertNotFound();
});

test('bootstrap 503s when twitch is unavailable', function () {
    chatGql([], true);

    $this->actingAs(User::factory()->create())
        ->getJson('/chat/tumblurr/bootstrap')
        ->assertStatus(503)
        ->assertExactJson(['error' => 'unavailable']);
});

test('presence touches demand', function () {
    $this->actingAs(User::factory()->create())
        ->post('/chat/tumblurr/presence')
        ->assertNoContent();

    expect(app(ChatDemand::class)->wanted())->toBe(['tumblurr']);
});

test('invalid logins are not routed', function () {
    $this->actingAs(User::factory()->create())->post('/chat/bad-login!/presence')->assertNotFound();
});

test('presence answers 204 and logs at debug level when the demand lock times out', function () {
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);
    Cache::partialMock()->shouldReceive('lock')->with('chat:demand:lock', 5)->andReturn($lock);
    Log::spy();

    $this->post('/chat/tumblurr/presence')->assertNoContent();

    Log::shouldHaveReceived('debug')->once();
    Log::shouldNotHaveReceived('error');
});

test('bootstrap passes the emote format and defaults to webp', function (string $query, string $format) {
    chatGql(['id' => '77827128', 'login' => 'tumblurr', 'displayName' => 'Tumblurr']);
    $this->mock(ChatAssets::class, function ($mock) use ($format) {
        $mock->shouldReceive('badges')->andReturn([]);
        $mock->shouldReceive('emotes')->once()->with('77827128', $format)->andReturn([]);
    });

    $this->getJson("/chat/tumblurr/bootstrap{$query}")->assertOk();
})->with([['', 'webp'], ['?format=avif', 'avif'], ['?format=bmp', 'webp'], ['?format[]=avif', 'webp']]);
