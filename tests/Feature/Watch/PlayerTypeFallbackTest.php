<?php

use App\Models\Setting;
use App\Models\User;
use App\Services\Watch\PlaybackService;
use App\Services\Watch\PlayerTypes;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/*
 * Live streams are requested from Twitch as the channel's active player type
 * (ad avoidance). The fakes below serve one copy of the stream per type: the
 * token carries the type, usher answers with that type's variant URLs, and
 * each type's media playlists list the same chunks under their own path.
 */

beforeEach(function () {
    config(['relay.secret' => 'test-secret']);
    Cache::flush();
    $this->travelTo(CarbonImmutable::createFromTimestamp(1797364980));
    $this->actingAs(User::factory()->create());

    /** @var list<array{player_type: string, platform: string}> */
    $this->tokenRequests = [];
    // What upstream serves right now: [first chunk index, upstream sequence].
    $this->upstream = ['from' => 0, 'useq' => 500];
    /** @var array<string, bool> ads served per 'type/platform' */
    $this->adsOn = [];
    $this->usherStatus = 200;
    /** @var array<string, int> token (gql) status per 'type/platform' */
    $this->tokenStatus = [];
    /** @var array<string, bool> token answered 200 with a null token, per 'type/platform' */
    $this->tokenNull = [];
    /** @var array<string, string> token refused (authorization.forbidden) with this reason, per 'type/platform' */
    $this->tokenForbidden = [];
    /** @var array<string, int> usher status per 'type/platform' */
    $this->usherStatusFor = [];
    /** @var array<string, list<string>> variants usher leaves out, per 'type/platform' */
    $this->usherOmit = [];
    /** @var array<string, int> media playlist requests to answer 500, per 'type/platform' */
    $this->playlistFail = [];
    /** @var array<string, int> added to the upstream media sequence, per 'type/platform' */
    $this->useqShift = [];

    Http::fake([
        '*gql.twitch.tv/*' => function (ClientRequest $r) {
            $type = (string) ($r['variables']['playerType'] ?? '');
            $platform = (string) ($r['variables']['platform'] ?? '');
            $this->tokenRequests[] = ['player_type' => $type, 'platform' => $platform];
            if (($status = $this->tokenStatus["{$type}/{$platform}"] ?? 200) !== 200) {
                return Http::response('nope', $status);
            }
            if ($this->tokenNull["{$type}/{$platform}"] ?? false) {
                return Http::response(['data' => ['streamPlaybackAccessToken' => null]]);
            }

            $body = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/playback_token.json')), true);
            $value = json_decode($body['data']['streamPlaybackAccessToken']['value'], true);
            $value['player_type'] = $type;
            $value['platform'] = $platform;
            if (isset($this->tokenForbidden["{$type}/{$platform}"])) {
                $value['authorization'] = ['forbidden' => true, 'reason' => $this->tokenForbidden["{$type}/{$platform}"]];
            }
            $body['data']['streamPlaybackAccessToken']['value'] = json_encode($value);

            return Http::response($body);
        },
        '*usher.ttvnw.net/*' => function (ClientRequest $r) {
            if ($this->usherStatus !== 200) {
                return Http::response([['error' => 'Can not find channel', 'error_code' => 'vod_manifest_restricted']], $this->usherStatus);
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
            $token = json_decode((string) ($query['token'] ?? ''), true);
            $tag = "{$token['player_type']}-{$token['platform']}";
            if (($status = $this->usherStatusFor["{$token['player_type']}/{$token['platform']}"] ?? 200) !== 200) {
                return Http::response('nope', $status);
            }
            $master = preg_replace(
                '#https://[^\s]+/REDACTED-(\d+)\.m3u8#',
                "https://x.playlist.ttvnw.net/v1/playlist/REDACTED-{$tag}-\$1.m3u8",
                file_get_contents(base_path('tests/Fixtures/twitch/hls/master.m3u8')),
            );
            foreach ($this->usherOmit["{$token['player_type']}/{$token['platform']}"] ?? [] as $name) {
                $master = preg_replace('#^\#EXT-X-STREAM-INF:[^\n]*STABLE-VARIANT-ID="'.$name.'"[^\n]*\n[^\n]*\n?#m', '', $master);
            }

            return Http::response($master);
        },
        '*.playlist.ttvnw.net/*' => function (ClientRequest $r) {
            preg_match('#REDACTED-([a-z-]+)-([a-z]+)-(\d+)\.m3u8$#', $r->url(), $m);
            $entry = "{$m[1]}/{$m[2]}";
            if (($this->playlistFail[$entry] ?? 0) > 0) {
                $this->playlistFail[$entry]--;

                return Http::response('nope', 500);
            }
            $upstream = ['from' => $this->upstream['from'], 'useq' => $this->upstream['useq'] + ($this->useqShift[$entry] ?? 0)];

            return Http::response(ptfUpstream($upstream, $m[1], $m[2], (int) $m[3], $this->adsOn[$entry] ?? false));
        },
    ]);
});

/**
 * A media playlist of one type's copy of the stream: the same chunks (by PDT,
 * duration and title) for every type, under a path naming the type. With ads
 * on, the last two chunks of the window are an ad.
 *
 * @param  array{from: int, useq: int}  $u
 */
function ptfUpstream(array $u, string $type, string $platform, int $variant, bool $ads): string
{
    $base = new DateTimeImmutable('2026-12-15T20:00:00.000Z');
    $at = fn (int $i) => $base->modify('+'.($i * 2).' seconds')->format('Y-m-d\TH:i:s.000\Z');
    $last = $u['from'] + 7;
    $adChunks = $ads ? [$last - 1, $last] : [];
    $lines = ['#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-TARGETDURATION:2', "#EXT-X-MEDIA-SEQUENCE:{$u['useq']}"];
    if ($adChunks !== []) {
        $lines[] = '#EXT-X-DATERANGE:ID="stitched-ad-1",CLASS="twitch-stitched-ad",START-DATE="'.$at($adChunks[0]).'",DURATION=4.000';
    }
    foreach (range($u['from'], $last) as $i) {
        $ad = in_array($i, $adChunks, true);
        $lines[] = '#EXT-X-PROGRAM-DATE-TIME:'.$at($i);
        $lines[] = '#EXTINF:2.000,'.($ad ? 'Amazon|1' : 'live');
        $lines[] = "https://dacaf1fd2c05.j.cloudfront.hls.ttvnw.net/v1/segment/{$type}-{$platform}/v{$variant}-".($ad ? 'ad' : 'c')."-{$i}.ts";
    }

    return implode("\n", $lines)."\n";
}

test('a live master is requested as popout/web by default', function () {
    $body = $this->get('/watch/live/chan/master.m3u8')->assertOk()->getContent();

    expect($this->tokenRequests[0])->toBe(['player_type' => 'popout', 'platform' => 'web'])
        ->and($body)->toContain('/watch/live/chan/1080p60.m3u8')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
    Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'usher.ttvnw.net')
        && str_contains(urldecode($r->url()), '"player_type":"popout"'));
});

test('the state names the active source', function () {
    $this->getJson('/watch/live/chan/state')->assertOk()
        ->assertExactJson(['ad_break' => null, 'source' => null, 'switched_at' => null, 'switching' => false]);

    $this->get('/watch/live/chan/master.m3u8')->assertOk();

    $this->getJson('/watch/live/chan/state')->assertOk()->assertExactJson([
        'ad_break' => null,
        'source' => ['player_type' => 'popout', 'platform' => 'web', 'fallback' => false],
        'switched_at' => null,
        'switching' => false,
    ]);
});

test('the state marks the final type as the fallback and names the switch time', function () {
    $types = app(PlayerTypes::class);
    foreach (['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios'] as $entry) {
        $types->skip('chan', $entry, ad: false);
    }

    $this->get('/watch/live/chan/master.m3u8')->assertOk();

    expect(end($this->tokenRequests))->toBe(['player_type' => 'site', 'platform' => 'web']);
    $this->getJson('/watch/live/chan/state')->assertOk()->assertExactJson([
        'ad_break' => null,
        'source' => ['player_type' => 'site', 'platform' => 'web', 'fallback' => true],
        'switched_at' => 1797364980,
        'switching' => true,
    ]);

    // "Switching" is judged by the server's clock: 15 s after the switch it is over.
    $this->travel(15)->seconds();
    $this->getJson('/watch/live/chan/state')->assertJsonPath('switching', true);
    $this->travel(1)->seconds();
    $this->getJson('/watch/live/chan/state')->assertJsonPath('switching', false)
        ->assertJsonPath('switched_at', 1797364980);
});

test('a master cached for another type is refetched', function () {
    $this->get('/watch/live/chan/master.m3u8')->assertOk();
    $this->get('/watch/live/chan/master.m3u8')->assertOk();
    expect($this->tokenRequests)->toHaveCount(1);

    app(PlayerTypes::class)->skip('chan', 'popout/web', ad: false);
    $body = $this->get('/watch/live/chan/master.m3u8')->assertOk()->getContent();

    expect($this->tokenRequests)->toHaveCount(2)
        ->and($this->tokenRequests[1])->toBe(['player_type' => 'frontpage', 'platform' => 'web'])
        ->and($body)->toContain('/watch/live/chan/1080p60.m3u8')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/web');

    // The variant playlists now come from the new type's copy.
    $this->get('/watch/live/chan/720p60.m3u8')->assertOk();
    Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'REDACTED-frontpage-web-'));
});

test('an offline channel does not skip a type', function () {
    $this->usherStatus = 404;

    $this->get('/watch/live/chan/master.m3u8')->assertNotFound()->assertJson(['error' => 'offline']);
    $this->get('/watch/live/chan/720p60.m3u8');

    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/web')
        ->and(app(PlayerTypes::class)->switchedAt('chan'))->toBeNull()
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBeNull();
});

function ptfFetch(string $variant = '720p60'): string
{
    return test()->get("/watch/live/chan/{$variant}.m3u8")->assertOk()->getContent();
}

/** The last media playlist asked of upstream, e.g. 'frontpage-web-2'. */
function ptfLastPlaylist(): ?string
{
    $last = null;
    foreach (Http::recorded() as [$request]) {
        if (preg_match('#REDACTED-([a-z-]+-[a-z]+-\d+)\.m3u8$#', $request->url(), $m)) {
            $last = $m[1];
        }
    }

    return $last;
}

function ptfPlaylistRequests(): int
{
    return Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), '.playlist.ttvnw.net/'))->count();
}

/** @return array<string, array{seq: int, cc: int}> numbers of every rendered chunk, keyed by PDT */
function ptfNumbers(string $body): array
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

/**
 * Every render numbers a chunk (by PDT) alike, and across all renders the
 * chunks, in PDT order, take consecutive numbers: no repeat and no gap.
 *
 * @param  list<array<string, array{seq: int, cc: int}>>  $renders
 * @return array<string, array{seq: int, cc: int}> the merged numbers
 */
function ptfExpectContinuous(array $renders): array
{
    $merged = [];
    foreach ($renders as $render) {
        foreach ($render as $pdt => $n) {
            if (isset($merged[$pdt])) {
                expect($n)->toBe($merged[$pdt]);
            }
            $merged[$pdt] = $n;
        }
    }
    ksort($merged);
    $seqs = array_column(array_values($merged), 'seq');
    expect($seqs)->toBe(range($seqs[0], $seqs[0] + count($seqs) - 1));

    return $merged;
}

test('an ad on popout switches the channel to frontpage', function () {
    Log::spy();
    $this->adsOn['popout/web'] = true;

    $body = ptfFetch();

    // Still served, ad chunks removed, the break reported.
    expect(substr_count($body, '#EXTINF'))->toBe(6)
        ->and($body)->not->toContain('Amazon')
        ->and(ptfLastPlaylist())->toBe('popout-web-2')
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web');
    $this->getJson('/watch/live/chan/state')->assertJsonPath('ad_break.remaining', 0);
    Log::shouldHaveReceived('info')->with('Player type popout/web showed an ad on chan; switching to frontpage/web')->once();

    $this->travel(1100)->milliseconds();
    ptfFetch();

    expect(ptfLastPlaylist())->toBe('frontpage-web-2')
        ->and(end($this->tokenRequests))->toBe(['player_type' => 'frontpage', 'platform' => 'web']);
    $this->getJson('/watch/live/chan/state')->assertOk()
        ->assertJsonPath('source', ['player_type' => 'frontpage', 'platform' => 'web', 'fallback' => false])
        ->assertJsonPath('switched_at', 1797364980)
        ->assertJsonPath('switching', true);
});

test('chunk numbers continue across a switch', function () {
    // The new type's numbering is by PDT, whatever its upstream sequence says.
    $this->useqShift = ['frontpage/web' => 7000, 'popout/ios' => -400];

    $renders = [ptfNumbers(ptfFetch())];

    // A plain switch (no ad), as forced from tinker or after a failed token.
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 2, 'useq' => 502];
    app(PlayerTypes::class)->skip('chan', 'popout/web', ad: false);
    $renders[] = ptfNumbers(ptfFetch());
    expect(ptfLastPlaylist())->toBe('frontpage-web-2');

    // No discontinuity at a plain switch.
    $plain = ptfExpectContinuous($renders);
    expect(array_unique(array_column($plain, 'cc')))->toBe([0])
        ->and($plain)->toHaveCount(10);

    // A switch on an ad: the ad chunks are left out, the numbers still run on.
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 4, 'useq' => 504];
    $this->adsOn['frontpage/web'] = true;
    $renders[] = ptfNumbers(ptfFetch());
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 6, 'useq' => 506];
    $renders[] = ptfNumbers(ptfFetch());
    expect(ptfLastPlaylist())->toBe('popout-ios-2');

    $all = ptfExpectContinuous($renders);
    expect($all)->toHaveCount(12)
        ->and(end($all)['seq'])->toBe(11);
});

test("a viewer's existing variant names keep working after a switch", function () {
    $master = $this->get('/watch/live/chan/master.m3u8')->assertOk()->getContent();
    preg_match_all('#/watch/live/chan/([a-z0-9_]+)\.m3u8#', $master, $m);
    expect($m[1])->toHaveCount(7);
    foreach ($m[1] as $name) {
        ptfFetch($name);
    }

    $this->adsOn['popout/web'] = true;
    $this->travel(1100)->milliseconds();
    ptfFetch('720p60');
    expect(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web');

    $this->travel(1100)->milliseconds();
    foreach ($m[1] as $i => $name) {
        ptfFetch($name);
        expect(ptfLastPlaylist())->toBe('frontpage-web-'.($i + 1));
    }
});

test('a transient playlist error does not skip popout', function () {
    ptfFetch();
    $this->playlistFail['popout/web'] = 1;

    $this->travel(1100)->milliseconds();
    ptfFetch(); // upstream answers 500; what we have is served

    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/web')
        ->and(app(PlayerTypes::class)->switchedAt('chan'))->toBeNull()
        ->and($this->tokenRequests)->toHaveCount(1);

    // Today's backoff: no upstream request for 3 s.
    $requests = ptfPlaylistRequests();
    $this->travel(1100)->milliseconds();
    ptfFetch();
    expect(ptfPlaylistRequests())->toBe($requests);

    $this->travel(2)->seconds();
    ptfFetch();
    expect(ptfPlaylistRequests())->toBe($requests + 1)
        ->and(ptfLastPlaylist())->toBe('popout-web-2')
        ->and($this->tokenRequests)->toHaveCount(1);
});

test('a failed token for the next type skips to the one after', function () {
    Log::spy();
    $this->adsOn['popout/web'] = true;
    $this->tokenStatus['frontpage/web'] = 500;
    $this->usherStatusFor['popout/ios'] = 500;

    ptfFetch();
    $this->travel(1100)->milliseconds();
    ptfFetch();

    expect(ptfLastPlaylist())->toBe('frontpage-ios-2')
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/ios')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/ios')
        ->and(array_map(fn ($t) => "{$t['player_type']}/{$t['platform']}", $this->tokenRequests))
        ->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios']);
    Log::shouldHaveReceived('info')->withArgs(fn (string $m) => str_starts_with($m, 'Player type frontpage/web could not be fetched')
        && str_ends_with($m, 'on chan; switching to popout/ios'))->once();
});

test('a failed token with no cached master moves on to the next type', function () {
    Log::spy();
    $this->tokenStatus['popout/web'] = 500;

    $this->get('/watch/live/chan/720p60.m3u8')->assertOk();

    expect(ptfLastPlaylist())->toBe('frontpage-web-2')
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/web')
        ->and(app(PlayerTypes::class)->switchedAt('chan'))->toBe(1797364980);
    Log::shouldHaveReceived('info')->withArgs(fn (string $m) => str_starts_with($m, 'Player type popout/web could not be fetched'))->once();

    // Even after the master expires, popout stays skipped: no 503 loop.
    $this->travel(11)->minutes();
    $this->get('/watch/live/chan/720p60.m3u8')->assertOk();
    expect(ptfLastPlaylist())->toBe('frontpage-web-2');
});

test('a type forbidden at usher moves on to the next type, even with no cached master', function () {
    $this->usherStatusFor['popout/web'] = 403;

    $this->get('/watch/live/chan/master.m3u8')->assertOk();
    $this->get('/watch/live/chan/720p60.m3u8')->assertOk();

    expect(ptfLastPlaylist())->toBe('frontpage-web-2')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/web')
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web');
});

test('a type refused in its token moves on to the next type', function () {
    $this->tokenForbidden['popout/web'] = 'popout_closed';

    $this->get('/watch/live/chan/master.m3u8')->assertOk();

    expect(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/web')
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web');
});

test('when every type is refused the first refusal is answered and nothing is skipped', function () {
    foreach (app(PlayerTypes::class)->list() as $i => $entry) {
        $this->tokenForbidden[$entry] = "geoblock_{$i}";
    }

    $this->get('/watch/live/chan/master.m3u8')->assertForbidden()
        ->assertExactJson(['error' => 'forbidden', 'reason' => 'geoblock_0']);

    expect(array_map(fn ($t) => "{$t['player_type']}/{$t['platform']}", $this->tokenRequests))
        ->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web'])
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('popout/web')
        ->and(app(PlayerTypes::class)->switchedAt('chan'))->toBeNull()
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBeNull();
});

test('when every type is forbidden at usher the channel stays forbidden', function () {
    $this->usherStatus = 403;

    $this->get('/watch/live/chan/master.m3u8')->assertForbidden()->assertJson(['reason' => 'vod_manifest_restricted']);

    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/web')
        ->and(app(PlayerTypes::class)->switchedAt('chan'))->toBeNull();
});

test('a type forbidden at usher while switching is skipped', function () {
    $this->adsOn['popout/web'] = true;
    $this->usherStatusFor['frontpage/web'] = 403;

    ptfFetch();
    $this->travel(1100)->milliseconds();
    ptfFetch();

    expect(ptfLastPlaylist())->toBe('popout-ios-2')
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('popout/ios');
});

test('an open GraphQL circuit breaker skips nothing', function () {
    Cache::put('twitch_gql_circuit_open', true, 60);

    // No cached master: today's 503, no type skipped, no token asked for.
    $this->get('/watch/live/chan/720p60.m3u8')->assertStatus(503);
    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/web')
        ->and(app(PlayerTypes::class)->switchedAt('chan'))->toBeNull()
        ->and($this->tokenRequests)->toBe([]);

    // During a switch: the loop stops at once and the cached master keeps playing.
    Cache::forget('twitch_gql_circuit_open');
    $this->travel(4)->seconds();
    ptfFetch();
    $this->adsOn['popout/web'] = true;
    $this->travel(1100)->milliseconds();
    ptfFetch(); // ad: popout skipped
    Cache::put('twitch_gql_circuit_open', true, 60);
    $requests = ptfPlaylistRequests();
    $this->travel(1100)->milliseconds();
    ptfFetch();

    expect(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web')
        ->and(ptfPlaylistRequests())->toBe($requests + 1)
        ->and(ptfLastPlaylist())->toBe('popout-web-2')
        ->and($this->tokenRequests)->toHaveCount(1);
});

test('a failed token on site/web keeps the previous master playing', function () {
    Setting::set('twitch_player_types', 'popout/web');
    $this->adsOn['popout/web'] = true;
    $this->tokenStatus['site/web'] = 500;

    ptfFetch();
    foreach (range(1, 10) as $i) {
        $this->travel(2)->seconds();
        $this->upstream = ['from' => $i, 'useq' => 500 + $i];
        $requests = ptfPlaylistRequests();
        $body = ptfFetch();

        // Upstream fetches carry on from the previous (popout) master.
        expect(ptfPlaylistRequests())->toBe($requests + 1)
            ->and(ptfLastPlaylist())->toBe('popout-web-2');
    }

    // Today's freeze: the break goes on, its chunks are left out.
    expect(substr_count($body, '#EXTINF'))->toBe(6)
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('site/web')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
    // site/web is retried now and then, not on every poll.
    $siteTokens = array_filter($this->tokenRequests, fn ($t) => $t['player_type'] === 'site');
    expect(count($siteTokens))->toBeLessThanOrEqual(2);
});

test('when every type fails during a switch the previous master keeps playing', function () {
    $this->adsOn['popout/web'] = true;
    foreach (['frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web'] as $entry) {
        $this->tokenStatus[$entry] = 500;
    }

    ptfFetch();
    foreach (range(1, 10) as $i) {
        $this->travel(2)->seconds();
        $this->upstream = ['from' => $i, 'useq' => 500 + $i];
        $requests = ptfPlaylistRequests();
        ptfFetch();
        expect(ptfPlaylistRequests())->toBe($requests + 1)
            ->and(ptfLastPlaylist())->toBe('popout-web-2');
    }

    // One pass through the list, not one per poll: the app-wide breaker stays shut.
    expect(array_map(fn ($t) => "{$t['player_type']}/{$t['platform']}", $this->tokenRequests))
        ->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web'])
        ->and(Cache::has('twitch_gql_circuit_open'))->toBeFalse();
});

test('types that fail at token time are not asked again on every poll', function (string $how) {
    foreach (['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios'] as $entry) {
        if ($how === 'null token') {
            $this->tokenNull[$entry] = true;
        } else {
            $this->tokenStatus[$entry] = 500;
        }
    }

    foreach (range(0, 59) as $i) {
        $this->upstream = ['from' => intdiv($i * 1100, 2000), 'useq' => 500 + intdiv($i * 1100, 2000)];
        $requests = ptfPlaylistRequests();
        ptfFetch('720p60');
        ptfFetch('1080p60');

        // Both qualities keep reading upstream, and the app-wide breaker stays shut.
        expect(ptfPlaylistRequests())->toBe($requests + 2)
            ->and(ptfLastPlaylist())->toBe('site-web-1')
            ->and(Cache::has('twitch_gql_circuit_open'))->toBeFalse();
        $this->travel(1100)->milliseconds();
    }

    // One failing pass per type, not one per poll: the failures keep their hour.
    expect(array_map(fn ($t) => "{$t['player_type']}/{$t['platform']}", $this->tokenRequests))
        ->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web'])
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('site/web')
        ->and(app(PlayerTypes::class)->inCascade('chan'))->toBeFalse();
})->with(['null token', 'GraphQL 500']);

test('a request waiting on the master lock keeps the cached master while every type is held off', function () {
    ptfFetch();
    app(PlayerTypes::class)->switchFrom('chan', 'popout/web', 'test', ad: false);

    // Another quality holds the lock; every type failed for it, so it holds the cached master.
    $holder = Cache::lock('watch:live:chan:master:lock', 30);
    expect($holder->get())->toBeTrue();
    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($holder) {
        Cache::put('watch:live:chan:master:hold', true, 30);
        $holder->release();
    });

    $master = app(PlaybackService::class)->liveMaster('chan');

    expect($master['source'])->toBe('popout/web')
        ->and($this->tokenRequests)->toHaveCount(1);
});

test('a request waiting on the master lock uses the master fetched meanwhile', function () {
    ptfFetch();
    app(PlayerTypes::class)->skip('chan', 'popout/web', ad: false);

    // Another quality holds the lock and is fetching frontpage's master.
    $holder = Cache::lock('watch:live:chan:master:lock', 30);
    expect($holder->get())->toBeTrue();
    $cached = Cache::get('watch:live:chan:master');
    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($holder, $cached) {
        Cache::put('watch:live:chan:master', ['source' => 'frontpage/web', 'variants' => $cached['variants']], 600);
        $holder->release();
    });

    $master = app(PlaybackService::class)->liveMaster('chan');

    expect($master['source'])->toBe('frontpage/web')
        ->and($this->tokenRequests)->toHaveCount(1);
    Sleep::assertSleptTimes(1);
});

test('a break on every type ends on site/web with today\'s freeze, then returns to popout', function () {
    Log::spy();
    foreach (app(PlayerTypes::class)->list() as $entry) {
        $this->adsOn[$entry] = true;
    }

    $sources = [];
    foreach (range(1, 8) as $_) {
        $body = ptfFetch();
        $sources[] = app(PlaybackService::class)->liveSource('chan');
        if (end($sources) === 'site/web') {
            break;
        }
        $this->travel(1100)->milliseconds();
    }

    expect($sources)->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web'])
        ->and(substr_count($body, '#EXTINF'))->toBe(6)
        ->and(app(PlayerTypes::class)->inCascade('chan'))->toBeTrue();
    $this->getJson('/watch/live/chan/state')->assertOk()
        ->assertJsonPath('ad_break.remaining', 0)
        ->assertJsonPath('source.fallback', true);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => str_contains($m, 'player-type list'))->once();

    // The break ends: the first clean playlist on site/web clears the skips.
    $this->adsOn = [];
    $this->travel(1100)->milliseconds();
    ptfFetch();
    expect(ptfLastPlaylist())->toBe('site-web-2')
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('popout/web')
        ->and(app(PlayerTypes::class)->inCascade('chan'))->toBeFalse();

    $this->travel(1100)->milliseconds();
    ptfFetch();
    expect(ptfLastPlaylist())->toBe('popout-web-2')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
});

test('the final fallback warning is logged at most once an hour', function () {
    Log::spy();
    $types = app(PlayerTypes::class);
    foreach (['a', 'b'] as $login) {
        foreach (['popout/web', 'frontpage/web', 'popout/ios'] as $entry) {
            $types->skip($login, $entry, ad: true);
        }
        $types->switchFrom($login, 'frontpage/ios', 'showed an ad', ad: true);
    }

    Log::shouldHaveReceived('warning')->once();
});

test('site/web showing ads is never skipped', function () {
    Setting::set('twitch_player_types', 'site/web');
    $this->adsOn['site/web'] = true;

    ptfFetch();
    $this->travel(1100)->milliseconds();
    $body = ptfFetch();

    expect(substr_count($body, '#EXTINF'))->toBe(6)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('site/web')
        ->and(app(PlayerTypes::class)->switchedAt('chan'))->toBeNull()
        ->and($this->tokenRequests)->toHaveCount(1);
});

test('a quality missing from the new type falls back to the closest lower one', function () {
    $this->usherOmit['frontpage/web'] = ['1080p60', '720p60', '160p30', 'audio_only'];
    foreach (['1080p60', '720p60', '160p30', 'audio_only'] as $name) {
        ptfFetch($name);
    }

    $this->adsOn['popout/web'] = true;
    $this->travel(1100)->milliseconds();
    ptfFetch('480p30');
    expect(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web');

    $this->travel(1100)->milliseconds();
    ptfFetch('1080p60');
    expect(ptfLastPlaylist())->toBe('frontpage-web-3'); // 720p30: the closest lower video
    ptfFetch('720p60');
    expect(ptfLastPlaylist())->toBe('frontpage-web-3'); // same height, lower frame rate
    ptfFetch('160p30');
    expect(ptfLastPlaylist())->toBe('frontpage-web-5'); // nothing lower: the closest, 360p30

    // audio_only maps only to audio.
    $this->get('/watch/live/chan/audio_only.m3u8')->assertNotFound()->assertJson(['error' => 'offline']);
});
