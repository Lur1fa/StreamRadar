<?php

use App\Models\User;
use App\Services\Relay\VideoRelay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * Every quality of a channel must give the chunk with the same program-date-time
 * the same media sequence and discontinuity sequence number, whenever it was first
 * requested, or hls.js loses its place on a quality switch.
 */

beforeEach(function () {
    config(['relay.secret' => 'test-secret']);
    Cache::flush();
    $this->travelTo(CarbonImmutable::createFromTimestamp(1797364980));
    $this->actingAs(User::factory()->create());

    // What upstream serves right now: [first chunk index, upstream sequence, ad chunk indexes].
    $this->upstream = ['from' => 0, 'useq' => 500, 'ads' => []];
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/playback_token.json')), true)),
        '*usher.ttvnw.net/*' => Http::response(file_get_contents(base_path('tests/Fixtures/twitch/hls/master.m3u8'))),
        '*.playlist.ttvnw.net/*' => function (ClientRequest $r) {
            ($this->upstream['during'] ?? fn () => null)();

            return ($this->upstream['fail'] ?? false)
                ? Http::response('nope', 500)
                : Http::response(lwUpstream(
                    $this->upstream,
                    (int) preg_replace('#.*REDACTED-(\d+)\.m3u8$#', '$1', $r->url()),
                ));
        },
    ]);
});

/** @param  array{from: int, useq: int, ads: list<int>, fail?: bool, during?: Closure}  $u */
function lwUpstream(array $u, int $variant): string
{
    $base = new DateTimeImmutable('2026-12-15T20:00:00.000Z');
    $at = fn (int $i) => $base->modify('+'.($i * 2).' seconds')->format('Y-m-d\TH:i:s.000\Z');
    $lines = ['#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-TARGETDURATION:2', "#EXT-X-MEDIA-SEQUENCE:{$u['useq']}"];
    if ($u['ads'] !== []) {
        $lines[] = '#EXT-X-DATERANGE:ID="stitched-ad-1",CLASS="twitch-stitched-ad",START-DATE="'.$at(min($u['ads'])).'",DURATION='.((max($u['ads']) - min($u['ads']) + 1) * 2).'.000';
    }
    foreach (range($u['from'], $u['from'] + 7) as $i) {
        $ad = in_array($i, $u['ads'], true);
        $lines[] = '#EXT-X-PROGRAM-DATE-TIME:'.$at($i);
        $lines[] = '#EXTINF:2.000,'.($ad ? 'Amazon|1' : 'live');
        $lines[] = "https://dacaf1fd2c05.j.cloudfront.hls.ttvnw.net/v1/segment/v{$variant}-".($ad ? 'ad' : 'c')."-{$i}.ts";
    }

    return implode("\n", $lines)."\n";
}

/** @return array<string, array{seq: int, cc: int}> numbers of every rendered chunk, keyed by PDT */
function lwNumbers(string $body): array
{
    preg_match('/#EXT-X-MEDIA-SEQUENCE:(\d+)/', $body, $m);
    $seq = (int) $m[1];
    preg_match('/#EXT-X-DISCONTINUITY-SEQUENCE:(\d+)/', $body, $m);
    $cc = (int) $m[1];
    $out = [];
    $pdt = null;
    foreach (explode("\n", $body) as $line) {
        if ($line === '#EXT-X-DISCONTINUITY') {
            $cc++;
        } elseif (str_starts_with($line, '#EXT-X-PROGRAM-DATE-TIME:')) {
            $pdt = substr($line, 25);
        } elseif (str_starts_with($line, '#EXTINF')) {
            $out[$pdt] = ['seq' => $seq++, 'cc' => $cc];
        }
    }

    return $out;
}

function lwFetch(string $variant): array
{
    return lwNumbers(test()->get("/watch/live/tumblurr/{$variant}.m3u8")->assertOk()->getContent());
}

/** @param  array<string, array<string, array{seq: int, cc: int}>>  $renders */
function lwExpectAligned(array $renders, int $minShared): void
{
    $first = array_shift($renders);
    foreach ($renders as $other) {
        $shared = array_intersect_key($first, $other);
        expect(count($shared))->toBeGreaterThanOrEqual($minShared)
            ->and(array_intersect_key($other, $first))->toBe($shared);
    }
}

test('qualities requested at different times number the same chunk alike', function () {
    lwFetch('1080p60');
    foreach (range(1, 3) as $w) {
        $this->travel(2)->seconds();
        $this->upstream = ['from' => $w * 2, 'useq' => 500 + $w * 2, 'ads' => []];
        $hi = lwFetch('1080p60');
    }
    $lo = lwFetch('480p30');

    lwExpectAligned([$hi, $lo], 8);
    expect(reset($lo)['seq'])->toBe(6);

    // A new playback session restarts the upstream sequence at 0; the numbers carry on.
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 9, 'useq' => 0, 'ads' => []];
    $after = [lwFetch('480p30'), lwFetch('720p60'), lwFetch('1080p60')];
    lwExpectAligned($after, 8);
    expect(end($after[2])['seq'])->toBe(16);
});

test('qualities stay aligned across an ad break', function () {
    lwFetch('1080p60');
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 2, 'useq' => 502, 'ads' => [8, 9]];
    lwFetch('720p60');
    $this->travel(2)->seconds();
    // 720p60 is the first to see the break end; its numbering holds for the others.
    $this->upstream = ['from' => 4, 'useq' => 504, 'ads' => [8, 9]];
    $mid = lwFetch('720p60');
    $body = $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent();
    $hi = lwNumbers($body);
    $lo = lwFetch('480p30');

    expect($body)->not->toContain('-ad-')
        ->and(array_column($hi, 'seq'))->toBe(range(0, 9))
        ->and(array_column($hi, 'cc'))->toBe([0, 0, 0, 0, 0, 0, 0, 0, 1, 1]);
    lwExpectAligned([$hi, $mid, $lo], 6);

    // After the break has slid out of every window the sequences still agree.
    foreach (range(3, 12) as $w) {
        $this->travel(2)->seconds();
        $this->upstream = ['from' => $w * 2, 'useq' => 500 + $w * 2, 'ads' => []];
        $renders = [lwFetch('480p30'), lwFetch('1080p60'), lwFetch('720p60')];
        lwExpectAligned($renders, 8);
    }
    foreach (['480p30', '1080p60', '720p60'] as $v) {
        expect($this->get("/watch/live/tumblurr/{$v}.m3u8")->getContent())
            ->toContain('#EXT-X-DISCONTINUITY-SEQUENCE:1')
            ->not->toContain('#EXT-X-DISCONTINUITY'."\n");
    }
});

test('while another quality holds the channel numbering, a quality serves what it has', function () {
    Sleep::fake(syncWithCarbon: true);
    $before = $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent();
    $store = Cache::get('watch:live:tumblurr:numbering');

    $lock = Cache::lock('watch:live:tumblurr:numbering:lock', 10);
    expect($lock->get())->toBeTrue();
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 2, 'useq' => 502, 'ads' => []];

    // Nothing numbered for this quality yet: unavailable, the player retries.
    $this->get('/watch/live/tumblurr/480p30.m3u8')->assertStatus(503);
    // A quality with a timeline keeps serving it unchanged.
    $strip = fn (string $b) => preg_replace('#^/relay/v/[A-Za-z0-9_-]{22}/[0-9]{10}/#m', '/relay/v/', $b);
    $held = $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent();
    expect($strip($held))->toBe($strip($before))
        ->and(Cache::get('watch:live:tumblurr:numbering'))->toBe($store);

    $lock->release();
    $this->travel(2)->seconds();
    lwExpectAligned([lwFetch('1080p60'), lwFetch('480p30')], 8);
});

test('no other request fetches a quality while a slow fetch for it is running', function () {
    $free = null;
    // Just under the 10 seconds after which a request to Twitch is given up.
    $this->upstream['during'] = function () use (&$free) {
        $this->travel(9)->seconds();
        $free = Cache::lock('watch:live:tumblurr:1080p60:lock', 1)->get();
    };

    $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk();

    expect($free)->toBeFalse();
});

/** @return array<string, string> each rendered chunk's URL, keyed by PDT */
function lwUrls(string $body): array
{
    $out = [];
    $pdt = null;
    foreach (explode("\n", $body) as $line) {
        if (str_starts_with($line, '#EXT-X-PROGRAM-DATE-TIME:')) {
            $pdt = substr($line, 25);
        } elseif (str_starts_with($line, '/relay/v/')) {
            $out[$pdt] = $line;
        }
    }

    return $out;
}

test('a chunk keeps the same URL on every reload of its playlist', function () {
    // hls.js rejects a reload that lists a known sequence number under another URL
    // ("media sequence mismatch"), so the signed URL must not change between reloads.
    $first = lwUrls($this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent());
    foreach (range(1, 4) as $w) {
        $this->travel(2)->seconds();
        $this->upstream = ['from' => $w, 'useq' => 500 + $w, 'ads' => []];
        $now = lwUrls($this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent());
        $shared = array_intersect_key($first, $now);
        expect(count($shared))->toBeGreaterThanOrEqual(8 - $w)
            ->and(array_intersect_key($now, $first))->toBe($shared);
    }

    // Every URL is still valid, and for at least half the chunk lifetime.
    $ttl = (int) config('relay.live_chunk_ttl');
    foreach ($now as $url) {
        expect(preg_match('#^/relay/v/([A-Za-z0-9_-]{22})/([0-9]{10})/(.+)$#', $url, $m))->toBe(1)
            ->and((int) $m[2])->toBeGreaterThanOrEqual(now()->timestamp + intdiv($ttl, 2))
            ->and(app(VideoRelay::class)->verify($m[1], (int) $m[2], $m[3], session('relay_token')))->toBeTrue();
    }
});

test('a chunk listed for a long time gets a fresh expiry before its URL runs out', function () {
    $ttl = (int) config('relay.live_chunk_ttl');
    $before = lwUrls($this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent());

    // Upstream holds the same window (as during an ad break) far past half the lifetime.
    foreach (range(1, 4) as $i) {
        $this->travel(intdiv($ttl, 3))->seconds();
        $now = lwUrls($this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent());
        expect(array_keys($now))->toBe(array_keys($before));
        foreach ($now as $url) {
            preg_match('#^/relay/v/[A-Za-z0-9_-]{22}/([0-9]{10})/#', $url, $m);
            expect((int) $m[1])->toBeGreaterThanOrEqual(now()->timestamp + intdiv($ttl, 2));
        }
    }
});

test('the channel numbering lives as long as any quality keeps its timeline', function () {
    $first = $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent();
    preg_match('/#EXT-X-DISCONTINUITY-SEQUENCE:(\d+)/', $first, $d0);

    // A long upstream outage: the quality keeps serving its timeline the whole time.
    $this->upstream['fail'] = true;
    foreach (range(1, 40) as $i) {
        $this->travel(4)->seconds();
        $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk();
    }
    expect(Cache::get('watch:live:tumblurr:numbering'))->toBeArray();

    // Upstream comes back further on: a discontinuity, and the numbers carry on.
    $this->upstream = ['from' => 100, 'useq' => 0, 'ads' => []];
    $this->travel(4)->seconds();
    $body = $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent();
    preg_match('/#EXT-X-DISCONTINUITY-SEQUENCE:(\d+)/', $body, $d1);

    expect($body)->toContain('#EXT-X-DISCONTINUITY'."\n")
        ->and((int) $d1[1])->toBeGreaterThanOrEqual((int) $d0[1])
        ->and(array_column(lwNumbers($body), 'seq'))->toBe(range(1, 15))
        ->and(array_column(lwNumbers($body), 'cc'))->toBe([...array_fill(0, 7, 0), ...array_fill(0, 8, 1)]);
});

test('an expired channel numbering picks up where a surviving timeline left off', function () {
    $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk();
    Cache::forget('watch:live:tumblurr:numbering');

    $this->upstream = ['from' => 100, 'useq' => 0, 'ads' => []];
    $this->travel(4)->seconds();
    $hi = $this->get('/watch/live/tumblurr/1080p60.m3u8')->assertOk()->getContent();

    expect($hi)->toContain('#EXT-X-DISCONTINUITY'."\n")
        ->and($hi)->toContain('#EXT-X-DISCONTINUITY-SEQUENCE:0')
        ->and(array_column(lwNumbers($hi), 'seq'))->toBe(range(1, 15))
        ->and(array_column(lwNumbers($hi), 'cc'))->toBe([...array_fill(0, 7, 0), ...array_fill(0, 8, 1)]);
    lwExpectAligned([lwNumbers($hi), lwFetch('480p30')], 8);
});
