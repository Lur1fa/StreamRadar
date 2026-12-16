<?php

use App\Models\User;
use App\Services\Relay\VideoRelay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const CLIP_SLUG = 'AgreeableOnerousButterCurseLit-y2omuy9MyuHi7q6e';

beforeEach(function () {
    config(['relay.secret' => 'test-secret']);
    Cache::flush();
    $this->travelTo(CarbonImmutable::createFromTimestamp(1797364980));
});

/** The clip response, optionally altered by a callback on the decoded clip. */
function clipWatchBody(?Closure $change = null): array
{
    $body = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/clip.json')), true);
    if ($change) {
        $body['data']['clip'] = $change($body['data']['clip']);
    }

    return $body;
}

function clipWatchFake(array $body): void
{
    Http::fake(['*gql.twitch.tv/*' => Http::response($body)]);
}

test('guests are redirected', function () {
    $this->get('/watch/clip/'.CLIP_SLUG)->assertRedirect();
});

test('qualities are relayed, session-bound, expiring and ordered', function () {
    $this->actingAs(User::factory()->create());
    clipWatchFake(clipWatchBody());

    $response = $this->get('/watch/clip/'.CLIP_SLUG)->assertOk()->assertPlainCookie('sr_relay');
    $qualities = $response->json('qualities');

    expect($qualities)->not->toBeEmpty()
        ->and(array_column($qualities, 'quality'))->toBe(['1080', '720', '480', '360'])
        ->and($qualities[0]['frame_rate'])->toEqual(60)
        ->and(array_keys($qualities[0]))->toEqualCanonicalizing(['quality', 'frame_rate', 'url']);

    foreach ($qualities as $q) {
        expect($q['url'])->toStartWith('/relay/v/')
            ->and($q['url'])->toContain('/'.(1797364980 + 21600).'/d1ndex63qxojbr.cloudfront.net/')
            ->and($q['url'])->not->toContain('https://');
    }

    // The signature is bound to the session cookie the response set.
    $token = $response->getCookie('sr_relay', false)->getValue();
    preg_match('#^/relay/v/([^/]+)/(\d+)/(.+)$#', $qualities[0]['url'], $m);
    expect(app(VideoRelay::class)->verify($m[1], (int) $m[2], $m[3], $token))->toBeTrue();
});

test('the upstream URL carries sig and token, percent-encoded as RFC 3986', function () {
    $this->actingAs(User::factory()->create());
    $body = clipWatchBody(function (array $c) {
        $c['playbackAccessToken']['signature'] = 'ab+c/d=e f';

        return $c;
    });
    clipWatchFake($body);

    $url = $this->get('/watch/clip/'.CLIP_SLUG)->assertOk()->json('qualities.0.url');
    $value = $body['data']['clip']['playbackAccessToken']['value'];

    expect($url)->toEndWith('/d1ndex63qxojbr.cloudfront.net/nauth/3e48bfde-9752-49df-867d-6c48398603ab/landscape/h264/1080/index.mp4'
        .'?sig='.rawurlencode('ab+c/d=e f').'&token='.rawurlencode($value));
});

test('an unknown clip is a 404', function () {
    $this->actingAs(User::factory()->create());
    clipWatchFake(['data' => ['clip' => null]]);

    $this->get('/watch/clip/nope')->assertNotFound()->assertJson(['error' => 'unavailable']);
});

test('a forbidden clip is a 404', function () {
    $this->actingAs(User::factory()->create());
    clipWatchFake(clipWatchBody(function (array $c) {
        $c['playbackAccessToken']['value'] = json_encode(['authorization' => ['forbidden' => true, 'reason' => '']]);

        return $c;
    }));

    $this->get('/watch/clip/'.CLIP_SLUG)->assertNotFound();
});

test('an empty token is a 503', function () {
    $this->actingAs(User::factory()->create());
    clipWatchFake(clipWatchBody(function (array $c) {
        $c['playbackAccessToken'] = null;

        return $c;
    }));

    $this->get('/watch/clip/'.CLIP_SLUG)->assertStatus(503);
});

test('Twitch being unreachable is a 503', function () {
    $this->actingAs(User::factory()->create());
    Http::fake(['*gql.twitch.tv/*' => Http::response('', 500)]);

    $this->get('/watch/clip/'.CLIP_SLUG)->assertStatus(503);
});

test('a non-numeric quality sorts last', function () {
    $this->actingAs(User::factory()->create());
    clipWatchFake(clipWatchBody(function (array $c) {
        array_unshift($c['videoQualities'], ['quality' => 'source', 'frameRate' => 30, 'sourceURL' => 'https://d1ndex63qxojbr.cloudfront.net/a/source.mp4']);
        $c['videoQualities'] = array_reverse($c['videoQualities']);

        return $c;
    }));

    $this->get('/watch/clip/'.CLIP_SLUG)->assertOk()
        ->assertJsonPath('qualities.0.quality', '1080')
        ->assertJsonPath('qualities.4.quality', 'source');
});

test('the clip is cached briefly but its URLs are not', function () {
    $this->actingAs(User::factory()->create());
    clipWatchFake(clipWatchBody());

    $a = $this->get('/watch/clip/'.CLIP_SLUG)->assertOk()->json('qualities.0.url');
    $this->travel(30)->seconds();
    $b = $this->get('/watch/clip/'.CLIP_SLUG)->assertOk()->json('qualities.0.url');

    expect(count(Http::recorded()))->toBe(1)
        ->and($b)->not->toBe($a); // different expiry second, signed per request
});
