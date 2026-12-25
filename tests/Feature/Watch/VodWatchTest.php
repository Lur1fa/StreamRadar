<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config(['relay.secret' => 'test-secret']);
    Cache::flush();
    $this->travelTo(CarbonImmutable::createFromTimestamp(1797364980));
});

function vodWatchFixture(string $name): string
{
    return file_get_contents(base_path("tests/Fixtures/twitch/{$name}"));
}

/** The video token response, optionally with changes to the token value. */
function vodWatchToken(array $value = []): array
{
    $body = json_decode(vodWatchFixture('gql/video_token.json'), true);
    $token = json_decode($body['data']['videoPlaybackAccessToken']['value'], true);
    $body['data']['videoPlaybackAccessToken']['value'] = json_encode(array_replace_recursive($token, $value));

    return $body;
}

function vodWatchSignIn(): void
{
    test()->actingAs(User::factory()->create());
}

function vodWatchFake(array $overrides = []): void
{
    Http::fake($overrides + [
        '*gql.twitch.tv/*' => Http::response(vodWatchToken()),
        '*usher.ttvnw.net/*' => Http::response(vodWatchFixture('hls/vod_master.m3u8')),
        '*.cloudfront.net/*' => Http::response(vodWatchFixture('hls/vod_media.m3u8')),
    ]);
}

function vodWatchRequests(string $needle): int
{
    return count(Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), $needle)));
}

test('guests are redirected', function () {
    $this->get('/watch/video/2958742009/master.m3u8')->assertRedirect();
    $this->get('/watch/video/2958742009/720p60.m3u8')->assertRedirect();
});

test('the master lists StreamRadar URLs and sets the relay cookie', function () {
    vodWatchSignIn();
    vodWatchFake();

    $response = $this->get('/watch/video/2958742009/master.m3u8')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.apple.mpegurl')
        ->assertPlainCookie('sr_relay');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $body = $response->getContent();
    expect($body)->toStartWith("#EXTM3U\n")
        ->and($body)->toContain('/watch/video/2958742009/1080p60.m3u8')
        ->and($body)->toContain('/watch/video/2958742009/160p30.m3u8')
        ->and($body)->not->toContain('cloudfront.net');

    Http::assertSent(function (ClientRequest $r) {
        if (! str_contains($r->url(), 'usher.ttvnw.net')) {
            return false;
        }
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return str_starts_with($r->url(), 'https://usher.ttvnw.net/vod/v2/2958742009.m3u8?')
            && $q['allow_source'] === 'true' && $q['allow_audio_only'] === 'true' && ! empty($q['sig']) && ! empty($q['token']) && isset($q['p']);
    });
});

test('the master is cached', function () {
    vodWatchSignIn();
    vodWatchFake();

    $this->get('/watch/video/2958742009/master.m3u8')->assertOk();
    $this->get('/watch/video/2958742009/master.m3u8')->assertOk();

    expect(vodWatchRequests('usher.ttvnw.net'))->toBe(1);
});

test('a variant has only relay URIs expiring in six hours', function () {
    vodWatchSignIn();
    vodWatchFake();

    $response = $this->get('/watch/video/2958742009/720p60.m3u8')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.apple.mpegurl')
        ->assertPlainCookie('sr_relay');
    $body = $response->getContent();
    $uris = array_values(array_filter(explode("\n", $body), fn ($l) => $l !== '' && $l[0] !== '#'));

    expect($uris)->toHaveCount(2050)
        ->and(collect($uris)->every(fn ($u) => str_starts_with($u, '/relay/v/')))->toBeTrue()
        ->and($body)->toContain('#EXT-X-MAP:URI="/relay/v/')
        ->and($body)->toContain('#EXT-X-ENDLIST')
        ->and($body)->toContain('/'.(1797364980 + 21600).'/d2vi6trrdongqn.cloudfront.net/')
        ->and($body)->toContain('/720p60/0.mp4')
        ->and($body)->toContain('/720p60/init-0.mp4');
});

test('unfinished VOD playlists are cached briefly', function () {
    vodWatchSignIn();
    $unfinished = str_replace("#EXT-X-ENDLIST\n", '', vodWatchFixture('hls/vod_media.m3u8'));
    vodWatchFake(['*.cloudfront.net/*' => Http::response($unfinished)]);

    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk()->assertDontSee('ENDLIST');
    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();
    expect(vodWatchRequests('cloudfront.net'))->toBe(1);

    $this->travel(11)->seconds();
    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();
    expect(vodWatchRequests('cloudfront.net'))->toBe(2);
});

test('an unfinished VOD keeps its chunk URLs between refreshes', function () {
    vodWatchSignIn();
    $unfinished = str_replace("#EXT-X-ENDLIST\n", '', vodWatchFixture('hls/vod_media.m3u8'));
    vodWatchFake(['*.cloudfront.net/*' => Http::response($unfinished)]);

    $first = $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();
    $this->withUnencryptedCookie('sr_relay', $first->getCookie('sr_relay', false)->getValue());

    $this->travel(11)->seconds();
    $second = $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();

    expect(vodWatchRequests('cloudfront.net'))->toBe(2)
        ->and($second->getContent())->toBe($first->getContent());

    preg_match('#/relay/v/[^/]+/(\d+)/#', $first->getContent(), $m);
    expect((int) $m[1] - 1797364980)->toBeGreaterThanOrEqual(21600)->toBeLessThanOrEqual(43200);
});

test('finished VOD playlists are cached for ten minutes', function () {
    vodWatchSignIn();
    vodWatchFake();

    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();
    $this->travel(599)->seconds();
    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();
    expect(vodWatchRequests('cloudfront.net'))->toBe(1);

    $this->travel(2)->seconds();
    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();
    expect(vodWatchRequests('cloudfront.net'))->toBe(2);
});

test('an expired variant URL refreshes the master once', function () {
    vodWatchSignIn();
    vodWatchFake(['*.cloudfront.net/*' => Http::sequence()
        ->push('denied', 403)
        ->push(vodWatchFixture('hls/vod_media.m3u8'))]);

    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();

    expect(vodWatchRequests('usher.ttvnw.net'))->toBe(2)->and(vodWatchRequests('cloudfront.net'))->toBe(2);
});

test('a still failing variant is unavailable after one refresh', function () {
    vodWatchSignIn();
    vodWatchFake(['*.cloudfront.net/*' => Http::response('gone', 404)]);

    $this->get('/watch/video/2958742009/720p60.m3u8')->assertNotFound()->assertExactJson(['error' => 'unavailable']);

    expect(vodWatchRequests('cloudfront.net'))->toBe(2);
});

test('an unknown variant is unavailable', function () {
    vodWatchSignIn();
    vodWatchFake();

    $this->get('/watch/video/2958742009/nope.m3u8')->assertNotFound()->assertExactJson(['error' => 'unavailable']);
});

test('a forbidden video returns 403 with the reason and does not retry', function () {
    vodWatchSignIn();
    vodWatchFake(['*gql.twitch.tv/*' => Http::response(vodWatchToken(['authorization' => ['forbidden' => true, 'reason' => 'This video is only available to subscribers']]))]);

    $this->get('/watch/video/2958742009/master.m3u8')->assertForbidden()
        ->assertExactJson(['error' => 'forbidden', 'reason' => 'This video is only available to subscribers']);

    expect(vodWatchRequests('usher.ttvnw.net'))->toBe(0)->and(vodWatchRequests('gql.twitch.tv'))->toBe(1);
});

test('usher 403 is forbidden', function () {
    vodWatchSignIn();
    vodWatchFake(['*usher.ttvnw.net/*' => Http::response('[{"error_code":"vod_manifest_restricted"}]', 403)]);

    $this->get('/watch/video/2958742009/master.m3u8')->assertForbidden()
        ->assertExactJson(['error' => 'forbidden', 'reason' => 'vod_manifest_restricted']);
});

test('usher 404 means the video is unavailable', function () {
    vodWatchSignIn();
    vodWatchFake(['*usher.ttvnw.net/*' => Http::response('[{"error":"not found"}]', 404)]);

    $this->get('/watch/video/2958742009/master.m3u8')->assertNotFound()->assertExactJson(['error' => 'unavailable']);
});

test('Twitch being down returns 503', function () {
    vodWatchSignIn();
    Http::fake(['*gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->get('/watch/video/2958742009/master.m3u8')->assertStatus(503)->assertExactJson(['error' => 'unavailable']);
});

test('ids must be numeric', function () {
    vodWatchSignIn();

    $this->get('/watch/video/abc/master.m3u8')->assertNotFound();
});

test('an unknown video id is unavailable without asking usher', function () {
    vodWatchSignIn();
    vodWatchFake(['*gql.twitch.tv/*' => Http::response(['data' => ['videoPlaybackAccessToken' => null, 'video' => null]])]);

    $this->get('/watch/video/1/master.m3u8')->assertNotFound()->assertExactJson(['error' => 'unavailable']);

    expect(vodWatchRequests('gql.twitch.tv'))->toBe(1)->and(vodWatchRequests('usher.ttvnw.net'))->toBe(0);
});

test('the VOD token request carries no X-Device-Id header', function () {
    vodWatchSignIn();
    vodWatchFake();

    $this->get('/watch/video/2958742009/master.m3u8')->assertOk();

    Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'gql.twitch.tv') && ! $r->hasHeader('X-Device-Id'));
    expect(Http::recorded(fn (ClientRequest $r) => $r->hasHeader('X-Device-Id')))->toHaveCount(0);
});

test('a windowed IVS master logs one rate-limited warning and is still served', function () {
    vodWatchSignIn();
    vodWatchFake(['*usher.ttvnw.net/*' => Http::response(vodWatchFixture('hls/vod_master_ivs.m3u8'))]);
    Log::spy();

    $this->get('/watch/video/2958742009/master.m3u8')->assertOk()->assertSee('/watch/video/2958742009/1080p60.m3u8');
    $this->get('/watch/video/2958742009/master.m3u8?refresh=1')->assertOk();
    Cache::forget('watch:vod:v2:2958742009:master');
    $this->get('/watch/video/2958742009/master.m3u8')->assertOk();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => str_contains($m, 'windowed VOD format'));
});

test('a windowed IVS media playlist logs a warning', function () {
    vodWatchSignIn();
    vodWatchFake(['*.cloudfront.net/*' => Http::response(
        "#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-TARGETDURATION:10\n#EXT-X-MEDIA-SEQUENCE:5\n#EXT-X-TWITCH-LIVE-SEQUENCE:5\n#EXT-X-IVS-TOTALDURATION:9870.000\n#EXTINF:10.000,\n5.ts\n"
    )]);
    Log::spy();

    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => str_contains($m, 'windowed VOD format'));
});

test('a failing log channel during the windowed-format warning does not break playback', function () {
    vodWatchSignIn();
    vodWatchFake([
        '*usher.ttvnw.net/*' => Http::response(vodWatchFixture('hls/vod_master_ivs.m3u8')),
        '*playlist.ttvnw.net/*' => Http::response("#EXTM3U\n#EXT-X-TARGETDURATION:10\n#EXT-X-IVS-TOTALDURATION:9870.000\n#EXTINF:10.000,\n5.ts\n"),
    ]);
    Log::shouldReceive('warning')->andThrow(new RuntimeException('log channel failed'));

    $this->get('/watch/video/2958742009/master.m3u8')->assertOk();
    $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk();
});

test('playlists cached under the old key format are not served', function () {
    vodWatchSignIn();
    vodWatchFake();
    Cache::put('watch:vod:2958742009:master', ['variants' => []], 600);

    $this->get('/watch/video/2958742009/master.m3u8')->assertOk()->assertSee('/watch/video/2958742009/1080p60.m3u8');

    expect(Cache::has('watch:vod:v2:2958742009:master'))->toBeTrue();
});

test('a VOD playlist is compressed for a player that accepts gzip', function () {
    vodWatchSignIn();
    vodWatchFake();

    $plain = $this->get('/watch/video/2958742009/720p60.m3u8')->assertOk()->assertHeaderMissing('Content-Encoding');
    $this->withUnencryptedCookie('sr_relay', $plain->getCookie('sr_relay', false)->getValue());
    $gzip = $this->get('/watch/video/2958742009/720p60.m3u8', ['Accept-Encoding' => 'gzip, br'])
        ->assertOk()
        ->assertHeader('Content-Encoding', 'gzip');

    expect(gzdecode($gzip->getContent()))->toBe($plain->getContent());
});
