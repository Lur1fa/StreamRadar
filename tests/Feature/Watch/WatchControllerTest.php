<?php

use App\Models\User;
use App\Services\Relay\VideoRelay;
use App\Services\Watch\MediaPlaylist;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['relay.secret' => 'test-secret']);
    Cache::flush();
    $this->travelTo(CarbonImmutable::createFromTimestamp(1797364980));
});

function watchFixture(string $name): string
{
    return file_get_contents(base_path("tests/Fixtures/twitch/{$name}"));
}

/** The playback token response, optionally with changes to the token value. */
function watchToken(array $value = []): array
{
    $body = json_decode(watchFixture('gql/playback_token.json'), true);
    $token = json_decode($body['data']['streamPlaybackAccessToken']['value'], true);
    $body['data']['streamPlaybackAccessToken']['value'] = json_encode(array_replace_recursive($token, $value));

    return $body;
}

function watchSignIn(): User
{
    $user = User::factory()->create();
    test()->actingAs($user);

    return $user;
}

/** @return list<string> the non-comment lines */
function playlistUris(string $body): array
{
    return array_values(array_filter(explode("\n", $body), fn ($l) => $l !== '' && $l[0] !== '#'));
}

function usherRequests(): int
{
    return count(Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), 'usher.ttvnw.net')));
}

function mediaRequests(): int
{
    return count(Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), '.playlist.ttvnw.net')));
}

test('master lists variants as StreamRadar URLs and sets the relay cookie', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
    ]);

    $response = $this->get('/watch/live/TumBlurr/master.m3u8')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.apple.mpegurl')
        ->assertPlainCookie('sr_relay');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $body = $response->getContent();
    expect($body)->toStartWith("#EXTM3U\n")
        ->and($body)->not->toContain('ttvnw.net')
        ->and($body)->toContain('#EXT-X-STREAM-INF:BANDWIDTH=6208877,RESOLUTION=1920x1080,CODECS="avc1.64002A,mp4a.40.2",FRAME-RATE=60.000,NAME="1080p60"')
        ->and($body)->toContain('#EXT-X-STREAM-INF:BANDWIDTH=160000,CODECS="mp4a.40.2",NAME="audio_only"');

    $uris = playlistUris($body);
    expect($uris)->toHaveCount(7);
    foreach ($uris as $uri) {
        expect($uri)->toMatch('#^/watch/live/tumblurr/[a-z0-9_]+\.m3u8$#');
    }

    Http::assertSent(function (ClientRequest $r) {
        if (! str_contains($r->url(), 'usher.ttvnw.net')) {
            return false;
        }
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return str_starts_with($r->url(), 'https://usher.ttvnw.net/api/v2/channel/hls/tumblurr.m3u8?')
            && $q['sig'] === '0000000000000000000000000000000000000000'
            && str_contains($q['token'], '"channel":"tumblurr"')
            && $q['allow_source'] === 'true' && $q['allow_audio_only'] === 'true' && $q['fast_bread'] === 'true'
            && ctype_digit($q['p'])
            && $r->header('User-Agent') === [config('relay.user_agent')]
            && ! $r->hasHeader('Cookie') && ! $r->hasHeader('Referer');
    });
    Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'gql.twitch.tv')
        && preg_match('/^[0-9a-f]{32}$/', $r->header('X-Device-Id')[0] ?? ''));

    $this->get('/watch/live/tumblurr/master.m3u8')->assertOk();
    expect(usherRequests())->toBe(1);
});

test('master is fetched again once the token is about to expire', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken(['expires' => 1797364980 + 300])),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
    ]);

    $this->get('/watch/live/tumblurr/master.m3u8')->assertOk();
    $this->travel(239)->seconds();
    $this->get('/watch/live/tumblurr/master.m3u8')->assertOk();
    expect(usherRequests())->toBe(1);

    $this->travel(2)->seconds();
    $this->get('/watch/live/tumblurr/master.m3u8')->assertOk();
    expect(usherRequests())->toBe(2);
});

test('master returns 404 when the channel is offline', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response('[{"error":"Can not find channel"}]', 404),
    ]);

    $this->get('/watch/live/tumblurr/master.m3u8')->assertNotFound()->assertExactJson(['error' => 'offline']);
});

test('master returns 403 when playback is forbidden', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken(['authorization' => ['forbidden' => true, 'reason' => 'geoblocked']])),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
    ]);

    $this->get('/watch/live/tumblurr/master.m3u8')->assertForbidden()
        ->assertExactJson(['error' => 'forbidden', 'reason' => 'geoblocked']);
    expect(usherRequests())->toBe(0);
});

test('master returns 503 when Twitch is unavailable', function () {
    watchSignIn();
    Http::fake(['*gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->get('/watch/live/tumblurr/master.m3u8')->assertStatus(503)->assertExactJson(['error' => 'unavailable']);
});

test('variant relays every chunk', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(watchFixture('hls/media_ad.m3u8')),
    ]);

    $response = $this->get('/watch/live/tumblurr/720p60.m3u8')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.apple.mpegurl');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $body = $response->getContent();

    Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://use23.playlist.ttvnw.net/v1/playlist/REDACTED-2.m3u8'
        && $r->header('User-Agent') === [config('relay.user_agent')] && ! $r->hasHeader('Cookie'));

    $uris = playlistUris($body);
    expect($uris)->not->toBeEmpty();
    foreach ($uris as $uri) {
        expect($uri)->toStartWith('/relay/v/');
    }
    foreach (explode("\n", $body) as $line) {
        if (str_contains($line, 'ttvnw.net')) {
            expect($line)->toStartWith('/relay/v/');
        }
        if (str_starts_with($line, '#EXTINF:')) {
            expect($line)->toEndWith(',live');
        }
    }

    // None of the ad chunks (non-live titles) survive.
    $upstream = MediaPlaylist::parse(watchFixture('hls/media_ad.m3u8'));
    $adPaths = array_map(fn ($s) => substr($s->uri, strlen('https://')), array_filter($upstream->segments, fn ($s) => $s->title !== 'live'));
    expect($adPaths)->not->toBeEmpty();
    foreach ($adPaths as $path) {
        expect($body)->not->toContain('/'.$path."\n");
    }

    // Each chunk URL is signed for this session and expires live_chunk_ttl from now.
    $token = session('relay_token');
    foreach ($uris as $uri) {
        expect(preg_match('#^/relay/v/([A-Za-z0-9_-]{22})/([0-9]{10})/(.+)$#', $uri, $m))->toBe(1)
            ->and((int) $m[2])->toBe(1797364980 + 600)
            ->and(app(VideoRelay::class)->verify($m[1], (int) $m[2], $m[3], $token))->toBeTrue();
    }
});

test('variant refreshes the master once when the upstream playlist is rejected', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::sequence()->push('', 403)->push(watchFixture('hls/media_live.m3u8')),
    ]);

    $this->get('/watch/live/tumblurr/master.m3u8')->assertOk();
    $body = $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk()->getContent();

    expect(usherRequests())->toBe(2)
        ->and(mediaRequests())->toBe(2)
        ->and(playlistUris($body))->not->toBeEmpty()
        ->and($body)->not->toContain('#EXT-X-ENDLIST');
});

test('variant ends with ENDLIST when the channel goes offline', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::sequence()->push(watchFixture('hls/master.m3u8'))->push('[]', 404),
        '*.playlist.ttvnw.net/*' => Http::sequence()->push(watchFixture('hls/media_live.m3u8'))->push('', 404),
    ]);

    $first = $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk()->getContent();
    expect($first)->not->toContain('#EXT-X-ENDLIST');

    $this->travel(2)->seconds();
    $body = $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk()->getContent();

    expect($body)->toEndWith("#EXT-X-ENDLIST\n")
        ->and(count(playlistUris($body)))->toBe(count(playlistUris($first)))
        ->and(usherRequests())->toBe(2);
});

test('master answers offline as soon as a stream has ended', function (string $media, int $status) {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::sequence()->push(watchFixture('hls/master.m3u8'))->whenEmpty(Http::response('[]', 404)),
        '*.playlist.ttvnw.net/*' => Http::response($media, $status),
    ]);
    $this->get('/watch/live/tumblurr/master.m3u8')->assertOk();

    $this->get('/watch/live/tumblurr/720p60.m3u8');

    $this->get('/watch/live/tumblurr/master.m3u8')->assertNotFound()->assertExactJson(['error' => 'offline']);
})->with([
    'the playlist is gone' => ['', 404],
    'the playlist is closed' => [fn () => watchFixture('hls/media_live.m3u8')."#EXT-X-ENDLIST\n", 200],
]);

test('variant returns 404 for a variant of no kind the channel has', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(watchFixture('hls/media_live.m3u8')),
    ]);

    $this->get('/watch/live/tumblurr/chunked.m3u8')->assertNotFound()->assertExactJson(['error' => 'offline']);
    expect(mediaRequests())->toBe(0);
});

test('a missing video variant is served from the closest lower one', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(watchFixture('hls/media_live.m3u8')),
    ]);

    // After a player-type switch, a viewer's quality may be missing from the new master.
    $this->get('/watch/live/tumblurr/4320p60.m3u8')->assertOk();
    Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/REDACTED-1.m3u8'));
});

test('an invalid upstream playlist is not a server error', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::sequence()
            ->push('<html>oops</html>')
            ->push(watchFixture('hls/media_live.m3u8'))
            ->push('<html>oops</html>'),
    ]);

    // Nothing to show yet: unavailable.
    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertStatus(503)->assertExactJson(['error' => 'unavailable']);

    $this->travel(4)->seconds();
    $good = $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk()->getContent();

    // A later bad answer keeps the timeline we have (chunk signatures are fresh).
    $this->travel(4)->seconds();
    $stale = $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk()->getContent();
    $strip = fn (string $body) => preg_replace('#^/relay/v/[A-Za-z0-9_-]{22}/[0-9]{10}/#m', '/relay/v/', $body);
    expect($strip($stale))->toBe($strip($good))
        ->and(mediaRequests())->toBe(3);
});

test('after an upstream failure, polls within 3 s do not refetch', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::sequence()
            ->push('nope', 500)
            ->push(watchFixture('hls/media_live.m3u8'))
            ->push('nope', 500),
    ]);

    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertStatus(503);
    $this->travel(1500)->milliseconds();
    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertStatus(503);
    expect(mediaRequests())->toBe(1);

    // Once the failure window has passed upstream is tried again.
    $this->travel(2)->seconds();
    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();
    expect(mediaRequests())->toBe(2);

    // With a good playlist cached, a later failure serves it without refetching.
    $this->travel(2)->seconds();
    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();
    $this->travel(1500)->milliseconds();
    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();
    expect(mediaRequests())->toBe(3);
});

test('the upstream playlist is fetched at most once per second per variant', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(watchFixture('hls/media_live.m3u8')),
    ]);

    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();
    $this->travel(500)->milliseconds();
    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();
    expect(mediaRequests())->toBe(1);

    $this->travel(600)->milliseconds();
    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();
    expect(mediaRequests())->toBe(2);
});

test('two sessions share one timeline but get different signatures', function () {
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(watchFixture('hls/media_live.m3u8')),
    ]);

    watchSignIn();
    $a = $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk()->getContent();
    $this->flushSession();
    watchSignIn();
    $b = $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk()->getContent();

    expect(mediaRequests())->toBe(1);

    $strip = fn (string $body) => preg_replace('#^/relay/v/[A-Za-z0-9_-]{22}/#m', '/relay/v/SIG/', $body);
    expect($strip($a))->toBe($strip($b))
        ->and(playlistUris($a))->not->toBe(playlistUris($b));
    preg_match('/#EXT-X-MEDIA-SEQUENCE:(\d+)/', $a, $sa);
    preg_match('/#EXT-X-MEDIA-SEQUENCE:(\d+)/', $b, $sb);
    expect($sa[1])->toBe($sb[1]);
});

test('state reports an ad break', function () {
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(watchFixture('hls/media_ad.m3u8')),
    ]);

    $this->getJson('/watch/live/tumblurr/state')->assertOk()->assertExactJson(['ad_break' => null, 'source' => null]);

    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();

    $state = $this->getJson('/watch/live/TumBlurr/state')->assertOk()->json();
    expect($state['ad_break'])->toBe(['remaining' => 25, 'ad' => 1, 'ads' => 3]);
});

test('the seconds left of an ad run on between two playlists', function (bool $numbered, int $end) {
    $this->freezeTime();
    watchSignIn();
    $playlist = str_replace('DURATION=30.334', 'DURATION=9.334', watchFixture('hls/media_ad.m3u8'));
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(watchToken()),
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response($numbered ? $playlist : str_replace('X-TV-TWITCH-AD-POD-', 'X-OTHER-', $playlist)),
    ]);
    $remaining = fn () => $this->getJson('/watch/live/tumblurr/state')->assertOk()->json('ad_break.remaining');

    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();
    expect($remaining())->toBe(4);
    $this->travel(2)->seconds();
    expect($remaining())->toBe(2);
    $this->travel(5)->seconds();
    expect($remaining())->toBe($end);
})->with([
    'numbered' => [true, 0],
    'not numbered, so another ad can follow' => [false, 1],
]);

test('the seconds left of an ad count from when its playlist was read', function () {
    $this->freezeTime();
    watchSignIn();
    Http::fake([
        '*gql.twitch.tv/*' => function () {
            $this->travel(4)->seconds();

            return Http::response(watchToken());
        },
        '*usher.ttvnw.net/*' => Http::response(watchFixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response(watchFixture('hls/media_ad.m3u8')),
    ]);

    $this->get('/watch/live/tumblurr/720p60.m3u8')->assertOk();

    // The last playlist was read 8 s after the request began, because each of two types took 4 s for its token.
    $this->getJson('/watch/live/tumblurr/state')->assertOk()->assertJsonPath('ad_break.remaining', 25);
});

test('guests are redirected to login', function (string $url) {
    Http::fake();
    $this->get($url)->assertRedirect('/login');
    Http::assertNothingSent();
})->with([
    '/watch/live/tumblurr/master.m3u8',
    '/watch/live/tumblurr/720p60.m3u8',
    '/watch/live/tumblurr/state',
]);

test('rejects malformed logins and variants', function (string $url) {
    watchSignIn();
    Http::fake();
    $this->get($url)->assertNotFound();
    Http::assertNothingSent();
})->with([
    '/watch/live/'.str_repeat('a', 26).'/master.m3u8',
    '/watch/live/bad-login/master.m3u8',
    '/watch/live/tumblurr/BAD.m3u8',
]);

test('a guest who asks as the player does gets a 401, not the sign-in page', function (string $url) {
    auth()->logout();

    $this->getJson($url)->assertUnauthorized();
})->with(['/watch/live/foo/master.m3u8', '/watch/video/123/master.m3u8', '/watch/clip/Foo']);
