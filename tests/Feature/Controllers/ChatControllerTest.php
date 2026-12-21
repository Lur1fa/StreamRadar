<?php

use App\Models\User;
use App\Services\Chat\ChatAssets;
use App\Services\Chat\ChatDemand;
use App\Services\Chat\SevenTvCosmetics;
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

test('rooms returns relayed avatars and caches them', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['users' => [
        ['id' => '2000', 'login' => 'other', 'displayName' => 'Other', 'profileImageURL' => 'https://static-cdn.jtvnw.net/jtv_user_pictures/o-70x70.png'],
        null,
    ]]])]);

    foreach ([1, 2] as $_) {
        $this->getJson('/chat/rooms?ids=2000,3000')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('2000.display_name', 'Other')
            ->assertJsonPath('2000.avatar', fn ($v) => str_starts_with($v, '/relay/img/'));
    }
    Http::assertSentCount(1);
});

test('rooms rejects more than 20 ids and anything that is not an id', function (string $ids) {
    Http::fake();
    $this->getJson("/chat/rooms?ids={$ids}")->assertUnprocessable();
    Http::assertNothingSent();
})->with([implode(',', range(1, 21)), 'abc', '1,,2', '']);

test('the user card returns a relayed avatar and the creation date', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['user' => [
        'id' => '1001', 'login' => 'viewer1', 'displayName' => 'Viewer1', 'createdAt' => '2019-03-03T10:00:00Z',
        'profileImageURL' => 'https://static-cdn.jtvnw.net/jtv_user_pictures/v-150x150.png',
    ]]])]);

    foreach ([1, 2] as $_) {
        $this->getJson('/chat/user?login=Viewer1')
            ->assertOk()
            ->assertJsonPath('login', 'viewer1')
            ->assertJsonPath('created_at', '2019-03-03T10:00:00Z')
            ->assertJsonPath('avatar', fn ($v) => str_starts_with($v, '/relay/img/'));
    }
    Http::assertSentCount(1);
});

test('an unknown user gives 404 and a bad login 422', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['user' => null]])]);

    $this->getJson('/chat/user?login=nobody')->assertNotFound();
    $this->getJson('/chat/user?login=no%20body')->assertUnprocessable();
});

test('the user card is 503 when Twitch is unavailable', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('x', 500)]);

    $this->getJson('/chat/user?login=viewer1')->assertServiceUnavailable();
});

test('paints are given by id', function () {
    foreach (json_decode(file_get_contents(base_path('tests/Fixtures/7tv/events.json')), true) as $event) {
        app(SevenTvCosmetics::class)->handle($event);
    }

    $this->getJson('/chat/paints?ids=01LINEAR,unknown')->assertOk()->assertJsonCount(1)->assertJsonPath('01LINEAR.angle', 90);
    $this->getJson('/chat/paints?ids=../x')->assertUnprocessable();

    $avif = $this->getJson('/chat/personal-emotes?ids=01SET,unknown&format=avif')->assertOk()->assertJsonCount(1)->json('01SET');
    expect($avif['MyCat']['u'])->toEndWith('cdn.7tv.app/emote/01E1/1x.avif')->and($avif['MyRain'])->toHaveKey('z', true);
    $this->getJson('/chat/personal-emotes?ids=../x')->assertUnprocessable();
});

test('the 7TV avatar prefers the largest animated WEBP and is cached', function () {
    $image = fn (string $file, int $scale, int $frames, string $mime = 'image/webp') => [
        'url' => "https://cdn.7tv.app/user/u/profile-picture/p/{$file}", 'mime' => $mime, 'scale' => $scale, 'frameCount' => $frames,
    ];
    Http::fake(['api.7tv.app/*' => Http::response(['data' => ['users' => ['userByConnection' => ['style' => ['activeProfilePicture' => ['images' => [
        $image('4x_static.webp', 4, 1), $image('1x.webp', 1, 20), $image('4x.webp', 4, 20), $image('4x.gif', 4, 20, 'image/gif'),
    ]]]]]]])]);

    foreach ([1, 2] as $_) {
        $this->getJson('/chat/avatar?id=1000')->assertOk()
            ->assertJsonPath('avatar', fn ($v) => str_starts_with($v, '/relay/img/') && str_ends_with($v, '/4x.webp'));
    }
    Http::assertSentCount(1);
});

test('no 7TV avatar, or no answer, is null', function (mixed $body, int $status) {
    Http::fake(['api.7tv.app/*' => Http::response($body, $status)]);

    foreach ([1, 2] as $_) {
        $this->getJson('/chat/avatar?id=1000')->assertOk()->assertJsonPath('avatar', null);
    }
    Http::assertSentCount(1);
})->with([
    [['data' => ['users' => ['userByConnection' => null]]], 200],
    [['data' => ['users' => ['userByConnection' => ['style' => ['activeProfilePicture' => null]]]]], 200],
    ['x', 500],
]);
