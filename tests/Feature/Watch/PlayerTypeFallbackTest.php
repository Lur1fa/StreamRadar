<?php

use App\Models\Setting;
use App\Models\User;
use App\Services\Watch\LivePlaylistService;
use App\Services\Watch\PlaybackForbidden;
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
    /** @var array<string, bool|int> ads served per 'type/platform', or how many of them */
    $this->adsOn = [];
    /** @var array<string, bool> a new session gets no ads, per 'type/platform' */
    $this->newSessionFree = [];
    // Runs when a token is asked for.
    $this->onToken = null;
    $this->usherStatus = 200;
    /** @var array<string, string> body to answer with instead of the media playlist, per 'type/platform' */
    $this->playlistBody = [];
    // How long Twitch takes to answer with a token.
    $this->tokenSeconds = 0;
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
    // Twitch's name for the 720p60 quality.
    $this->variantName = '720p60';
    /** @var array<string, int> media playlist requests to fail, per 'type/platform' */
    $this->playlistFail = [];
    $this->playlistFailStatus = 500;
    $this->playlistFailSeconds = 0;
    // Runs when a media playlist is asked for, with its 'type/platform'.
    $this->onPlaylist = null;
    // Runs before a media playlist request fails.
    $this->onPlaylistFail = null;
    /** @var array<string, int> added to the upstream media sequence, per 'type/platform' */
    $this->useqShift = [];

    Http::fake([
        '*gql.twitch.tv/*' => function (ClientRequest $r) {
            $type = (string) ($r['variables']['playerType'] ?? '');
            $platform = (string) ($r['variables']['platform'] ?? '');
            $this->tokenRequests[] = ['player_type' => $type, 'platform' => $platform];
            $this->travel($this->tokenSeconds)->seconds();
            if ($this->onToken !== null) {
                ($this->onToken)();
            }
            if ($this->newSessionFree["{$type}/{$platform}"] ?? false) {
                $this->adsOn["{$type}/{$platform}"] = false;
            }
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

            return Http::response(str_replace('STABLE-VARIANT-ID="720p60"', 'STABLE-VARIANT-ID="'.$this->variantName.'"', $master));
        },
        '*.playlist.ttvnw.net/*' => function (ClientRequest $r) {
            preg_match('#REDACTED-([a-z-]+)-([a-z]+)-(\d+)\.m3u8$#', $r->url(), $m);
            $entry = "{$m[1]}/{$m[2]}";
            if ($this->onPlaylist !== null) {
                ($this->onPlaylist)($entry);
            }
            if (($this->playlistFail[$entry] ?? 0) > 0) {
                $this->playlistFail[$entry]--;
                $this->travel($this->playlistFailSeconds)->seconds();
                if ($this->onPlaylistFail !== null) {
                    ($this->onPlaylistFail)();
                }

                return Http::response('nope', $this->playlistFailStatus);
            }
            if (isset($this->playlistBody[$entry])) {
                return Http::response($this->playlistBody[$entry]);
            }
            $upstream = ['from' => $this->upstream['from'], 'useq' => $this->upstream['useq'] + ($this->useqShift[$entry] ?? 0)];

            return Http::response(ptfUpstream($upstream, $m[1], $m[2], (int) $m[3], $this->adsOn[$entry] ?? false));
        },
    ]);
});

/**
 * A media playlist of one type's copy of the stream: the same chunks (by PDT,
 * duration and title) for every type, under a path naming the type. With ads
 * on, every chunk from the seventh of the stream is an ad, or that many.
 *
 * @param  array{from: int, useq: int}  $u
 */
function ptfUpstream(array $u, string $type, string $platform, int $variant, bool|int $ads): string
{
    $base = new DateTimeImmutable('2026-12-15T20:00:00.000Z');
    $at = fn (int $i) => $base->modify('+'.($i * 2).' seconds')->format('Y-m-d\TH:i:s.000\Z');
    $last = $u['from'] + 7;
    $adChunks = $ads ? range(max(6, $u['from']), is_int($ads) ? 5 + $ads : $last) : [];
    $lines = ['#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-TARGETDURATION:2', "#EXT-X-MEDIA-SEQUENCE:{$u['useq']}"];
    if ($adChunks !== []) {
        $lines[] = '#EXT-X-DATERANGE:ID="stitched-ad-1",CLASS="twitch-stitched-ad",START-DATE="'.$at($adChunks[0]).'",DURATION='.(count($adChunks) * 2).'.000';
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
        ->assertExactJson(['ad_break' => null, 'source' => null]);

    $this->get('/watch/live/chan/master.m3u8')->assertOk();

    $this->getJson('/watch/live/chan/state')->assertOk()->assertExactJson([
        'ad_break' => null,
        'source' => ['player_type' => 'popout', 'platform' => 'web', 'fallback' => false],
    ]);
});

test('the state marks the final type as the fallback', function () {
    $types = app(PlayerTypes::class);
    foreach (['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios'] as $entry) {
        $types->skip('chan', $entry, ad: false);
    }

    $this->get('/watch/live/chan/master.m3u8')->assertOk();

    expect(end($this->tokenRequests))->toBe(['player_type' => 'site', 'platform' => 'web']);
    $this->getJson('/watch/live/chan/state')->assertOk()->assertExactJson([
        'ad_break' => null,
        'source' => ['player_type' => 'site', 'platform' => 'web', 'fallback' => true],
    ]);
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

test('an ad on popout is replaced by frontpage in the same request', function () {
    Log::spy();
    $this->adsOn['popout/web'] = true;

    $body = ptfFetch();

    // Nothing is missing: frontpage lists the stream's own chunks for the time of the ad.
    expect(substr_count($body, '#EXTINF'))->toBe(8)
        ->and($body)->not->toContain('Amazon')
        ->and(substr_count($body, "#EXT-X-DISCONTINUITY\n"))->toBe(1)
        ->and(ptfLastPlaylist())->toBe('frontpage-web-2')
        ->and(end($this->tokenRequests))->toBe(['player_type' => 'frontpage', 'platform' => 'web']);
    Log::shouldHaveReceived('info')->with('Player type popout/web showed an ad on chan; switching to frontpage/web')->once();
    $this->getJson('/watch/live/chan/state')->assertOk()->assertExactJson([
        'ad_break' => null,
        'source' => ['player_type' => 'frontpage', 'platform' => 'web', 'fallback' => false],
    ]);
});

test('a request that has gone through types for long enough leaves the rest to the next one', function () {
    foreach (['popout/web', 'frontpage/web', 'popout/ios'] as $entry) {
        $this->adsOn[$entry] = true;
    }
    $this->tokenSeconds = 3;

    $body = ptfFetch();

    expect(ptfLastPlaylist())->toBe('frontpage-web-2')
        ->and(substr_count($body, '#EXTINF'))->toBe(6);
    $this->getJson('/watch/live/chan/state')->assertJsonPath('ad_break.remaining', 0);

    $this->travel(1100)->milliseconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(ptfLastPlaylist())->toBe('frontpage-ios-2');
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

    // A switch on an ad: the next type's chunks take the place of the ad, and the numbers run on.
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 4, 'useq' => 504];
    $this->adsOn['frontpage/web'] = true;
    $renders[] = ptfNumbers(ptfFetch());
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 6, 'useq' => 506];
    $renders[] = ptfNumbers(ptfFetch());
    expect(ptfLastPlaylist())->toBe('popout-ios-2');

    $all = ptfExpectContinuous($renders);
    expect($all)->toHaveCount(14)
        ->and(end($all)['seq'])->toBe(13)
        ->and(array_values(array_unique(array_column($all, 'cc'))))->toBe([0, 1]);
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
        ->and(ptfAsked())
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
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/web');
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

    expect(ptfAsked())
        ->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web'])
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('popout/web')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBeNull();
});

test('when every type is forbidden at usher the channel stays forbidden', function () {
    $this->usherStatus = 403;

    $this->get('/watch/live/chan/master.m3u8')->assertForbidden()->assertJson(['reason' => 'vod_manifest_restricted']);

    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/web');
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
        ->and($this->tokenRequests)->toBe([]);

    // During a switch: the loop stops at once and the cached master keeps playing.
    Cache::forget('twitch_gql_circuit_open');
    $this->travel(4)->seconds();
    ptfFetch();
    $this->adsOn['popout/web'] = true;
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
    expect(ptfAsked())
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
    expect(ptfAsked())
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

    $body = ptfFetch();

    // The first type is asked twice: its session can be an older one.
    expect(ptfAsked())
        ->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web', 'popout/web'])
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('site/web')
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

test('during a break on every type the channel moves to the first new session that is free of it', function () {
    foreach (app(PlayerTypes::class)->list() as $entry) {
        $this->adsOn[$entry] = true;
    }
    ptfFetch();
    $asked = ptfAsked(...);
    $this->tokenRequests = [];

    // None is: site/web keeps its session, or a break at the start of each session would never end.
    $this->travel(11)->seconds();
    ptfFetch();
    expect($asked())->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', 'site/web'])
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('site/web');

    // Not again before ten seconds have passed, for any quality.
    $this->travel(2)->seconds();
    ptfFetch();
    ptfFetch('480p30');
    expect($asked())->toHaveCount(5);

    $this->tokenRequests = [];
    $this->adsOn['frontpage/web'] = false;
    $this->travel(9)->seconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and($asked())->toBe(['popout/web', 'frontpage/web'])
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/web');
    $this->getJson('/watch/live/chan/state')->assertJsonPath('ad_break', null);

    // The session that was found is the one that plays on.
    $this->travel(2)->seconds();
    ptfFetch('480p30');
    expect($asked())->toHaveCount(2)
        ->and(ptfLastPlaylist())->toStartWith('frontpage-web-');
});

test('a type whose token fails during a break on every type is not asked again for an hour', function () {
    foreach (app(PlayerTypes::class)->list() as $entry) {
        $this->adsOn[$entry] = true;
    }
    ptfFetch();
    $this->tokenRequests = [];
    foreach (['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios'] as $entry) {
        $this->tokenStatus[$entry] = 500;
    }

    foreach (range(1, 8) as $_) {
        $this->travel(11)->seconds();
        ptfFetch();
    }

    expect(ptfAsked())
        ->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios', ...array_fill(0, 4, 'site/web')])
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('site/web')
        ->and(Cache::has('twitch_gql_circuit_open'))->toBeFalse();
});

/** @return list<string> the types asked for a token */
function ptfAsked(): array
{
    return array_map(fn (array $t) => "{$t['player_type']}/{$t['platform']}", test()->tokenRequests);
}

/** @return list<string> every type but the last */
function ptfOthers(): array
{
    return array_values(array_diff(app(PlayerTypes::class)->list(), [PlayerTypes::FINAL]));
}

/** Every type but the last shows an ad. */
function ptfAdOnOthers(): void
{
    test()->adsOn = array_fill_keys(ptfOthers(), true);
}

/** A break on every type that the channel has already met. */
function ptfBreakOnEveryType(): void
{
    $test = test();
    $test->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    ptfFetch();
    $test->tokenRequests = [];
    $test->travel(11)->seconds();
}

test('an open GraphQL circuit breaker during a break on every type skips nothing', function () {
    ptfBreakOnEveryType();
    Cache::put('twitch_gql_circuit_open', true, 60);
    ptfFetch();
    expect($this->tokenRequests)->toBe([]);

    Cache::forget('twitch_gql_circuit_open');
    $this->travel(11)->seconds();
    ptfFetch();
    expect($this->tokenRequests)->toHaveCount(5);
});

test('a new session without a usable playlist is passed over during a break', function (?string $body) {
    ptfBreakOnEveryType();
    $this->adsOn['popout/web'] = $this->adsOn['frontpage/web'] = false;
    if ($body === null) {
        $this->playlistFail['popout/web'] = 1;
    } else {
        $this->playlistBody['popout/web'] = $body;
    }

    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/web');
})->with(['failed' => null, 'unreadable' => 'nope', 'empty' => "#EXTM3U\n#EXT-X-TARGETDURATION:2\n"]);

test('a round of new sessions that takes too long goes on in the next request', function () {
    ptfBreakOnEveryType();
    $this->newSessionFree['frontpage/ios'] = true;
    $this->tokenSeconds = 3;
    ptfFetch();
    expect(ptfAsked())->toBe(['popout/web', 'frontpage/web']);

    $this->travel(1100)->milliseconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(ptfAsked())->toBe(['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios'])
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/ios');
});

test('a refused type does not end a round of new sessions', function () {
    ptfBreakOnEveryType();
    $this->tokenForbidden['popout/web'] = $this->tokenForbidden['frontpage/web'] = 'closed';
    $this->newSessionFree['popout/ios'] = true;

    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/ios');

    // Both are left alone for an hour, also after the break.
    app(PlayerTypes::class)->endCascade('chan');
    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/ios');
});

test('a type that fails slowly ends a round of new sessions, and the next request asks for none', function () {
    ptfBreakOnEveryType();
    $this->tokenStatus['popout/web'] = 500;
    $this->tokenSeconds = 6;
    ptfFetch();
    $this->travel(1100)->milliseconds();
    ptfFetch();

    expect(ptfAsked())->toBe(['popout/web']);
});

test('a channel that refuses every new session during a break loses no type', function () {
    ptfBreakOnEveryType();
    foreach (app(PlayerTypes::class)->list() as $entry) {
        $this->tokenForbidden[$entry] = 'closed';
    }
    ptfFetch();
    expect($this->tokenRequests)->toHaveCount(5);

    $this->tokenForbidden = [];
    $this->travel(11)->seconds();
    ptfFetch();
    expect($this->tokenRequests)->toHaveCount(10);
});

test('a channel that goes offline during a round of new sessions ends the round', function () {
    ptfBreakOnEveryType();
    $this->usherStatus = 404;

    expect(ptfFetch())->not->toContain('#EXT-X-ENDLIST') // the session that plays tells when it is over
        ->and(ptfAsked())->toBe(['popout/web'])
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('site/web');
});

test('the ad break is known when no other type can be used', function (int $status) {
    Setting::set('twitch_player_types', 'popout/web,site/web');
    $this->adsOn['popout/web'] = true;
    $this->playlistFail['site/web'] = 9;
    $this->playlistFailStatus = $status;
    // Only a playlist that answers 403 makes the server ask for a third token.
    $this->onToken = function () {
        if (count($this->tokenRequests) === 3) {
            $this->tokenForbidden['site/web'] = 'closed';
        }
    };

    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(6)
        ->and($this->tokenRequests)->toHaveCount($status === 403 ? 3 : 2);
    $this->getJson('/watch/live/chan/state')->assertJsonPath('ad_break.remaining', 0);
})->with(['failed' => 500, 'refused' => 403]);

test('a type whose playlist cannot be used is passed over when another type shows an ad', function (?string $body) {
    $this->adsOn['popout/web'] = true;
    if ($body === null) {
        $this->playlistFail['frontpage/web'] = 9;
    } else {
        $this->playlistBody['frontpage/web'] = $body;
    }

    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/ios');

    // It is used again after the break, like a type that showed an ad.
    app(PlayerTypes::class)->endCascade('chan');
    expect(app(PlayerTypes::class)->active('chan', ['popout/web']))->toBe('frontpage/web');
})->with(['failed' => null, 'unreadable' => 'nope', 'empty' => "#EXTM3U\n#EXT-X-TARGETDURATION:2\n"]);

test('a type that a request had no time left for is passed over by the next one if its playlist fails', function () {
    $this->adsOn['popout/web'] = $this->adsOn['frontpage/web'] = true;
    $this->playlistFail['popout/ios'] = 9;
    $this->tokenSeconds = 3;
    ptfFetch();
    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/ios');

    $this->travel(1100)->milliseconds();
    $this->tokenSeconds = 0;
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/ios');
});

test('a broken type that a request for another quality moved to is passed over too', function () {
    $this->adsOn['popout/web'] = $this->adsOn['frontpage/web'] = true;
    $this->playlistFail['popout/ios'] = 9;
    $this->tokenSeconds = 3;
    ptfFetch();

    $this->travel(1100)->milliseconds();
    $this->tokenSeconds = 0;
    expect(substr_count(ptfFetch('1080p60'), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/ios');
});

test('one request does not wait for several types whose playlists fail slowly', function () {
    $this->adsOn['popout/web'] = true;
    $this->playlistFail = ['frontpage/web' => 9, 'popout/ios' => 9];
    $this->playlistFailSeconds = 10;
    ptfFetch();
    expect(ptfAsked())->toBe(['popout/web', 'frontpage/web']);

    // The type that failed is not asked again.
    $this->travel(4)->seconds();
    ptfFetch();
    expect(ptfAsked())->toBe(['popout/web', 'frontpage/web', 'popout/ios']);

    $this->travel(4)->seconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/ios');
});

test('a type is not passed over for the playlist of a type that the channel has left', function () {
    $this->adsOn['popout/web'] = true;
    $this->playlistFail['frontpage/web'] = 1;
    // Another quality fails first and moves the channel on.
    $this->onPlaylistFail = function () {
        app(PlayerTypes::class)->switchFrom('chan', 'frontpage/web', 'has no usable playlist', ad: true);
        app(PlaybackService::class)->liveMaster('chan');
    };
    ptfFetch();

    expect(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/ios')
        ->and(app(PlayerTypes::class)->active('chan'))->toBe('popout/ios');
});

test('a type is not passed over while the address of its playlist cannot be renewed', function (Closure $block) {
    Sleep::fake(syncWithCarbon: true);
    $this->adsOn['popout/web'] = true;
    $this->playlistFail['frontpage/web'] = 1;
    $this->playlistFailStatus = 404;
    $this->onPlaylistFail = $block;
    ptfFetch();

    expect(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web');
})->with([
    'another request is renewing it' => fn () => Cache::lock('watch:live:chan:master:lock', 60)->get(),
    'requests to Twitch are paused' => fn () => Cache::put('twitch_gql_circuit_open', true, 60),
]);

test('a playlist that stands in while every type fails is asked for once per request', function () {
    ptfFetch();
    foreach (app(PlayerTypes::class)->list() as $entry) {
        $this->tokenStatus[$entry] = 500;
    }
    $this->adsOn['popout/web'] = true;
    $this->travel(1100)->milliseconds();
    ptfFetch();
    $this->playlistFail['popout/web'] = 50;
    $this->travel(1100)->milliseconds();
    ptfFetch();

    expect($this->playlistFail['popout/web'])->toBe(49);
});

test('a stream that ends while types are passed over ends for the viewer', function () {
    $this->adsOn['popout/web'] = true;
    $this->onToken = function () {
        if (count($this->tokenRequests) === 2) {
            $this->usherStatus = 404;
        }
    };
    ptfFetch();
    $this->travel(1100)->milliseconds();

    expect(ptfFetch())->toContain('#EXT-X-ENDLIST');
});

test('what a round had no time for is asked once', function () {
    ptfBreakOnEveryType();
    $this->tokenSeconds = 3;
    ptfFetch();
    $this->tokenSeconds = 0;
    foreach (range(1, 2) as $_) {
        $this->travel(1100)->milliseconds();
        ptfFetch();
    }

    expect(ptfAsked())->toEqualCanonicalizing(app(PlayerTypes::class)->list());
});

test('the last type is replaced by a new session if its playlist fails during a break', function (int $status, int $seconds) {
    ptfAdOnOthers();
    $this->playlistFail['site/web'] = 99;
    $this->playlistFailStatus = $status;
    $this->playlistFailSeconds = $seconds;
    ptfFetch();
    $this->newSessionFree['popout/web'] = true;

    $this->travel(1100)->milliseconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
})->with(['failed' => [500, 0], 'gone' => [404, 0], 'slow' => [500, 10]]);

test('later types get their turn while the playlist of the last type hangs', function () {
    ptfAdOnOthers();
    ptfFetch();
    $this->playlistFail['site/web'] = 99;
    $this->playlistFailSeconds = 10;
    $this->newSessionFree['popout/ios'] = true;

    $this->travel(1100)->milliseconds();
    $this->tokenSeconds = 1;
    foreach (range(1, 3) as $_) {
        ptfFetch();
        $this->travel(4)->seconds();
    }
    expect(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/ios');
});

test('new sessions are asked for while an older one stands in for the refused last type', function () {
    ptfAdOnOthers();
    $this->tokenForbidden['site/web'] = 'UNAUTHORIZED_ENTITLEMENTS';
    ptfFetch();
    expect(app(PlaybackService::class)->liveSource('chan'))->toBe('frontpage/ios');

    $this->newSessionFree['popout/web'] = true;
    $this->travel(1100)->milliseconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
});

test('viewers wait while the last type is refused during a break', function () {
    ptfAdOnOthers();
    $this->tokenForbidden['site/web'] = 'UNAUTHORIZED_ENTITLEMENTS';
    $this->playlistFail['frontpage/ios'] = 99;
    $this->playlistFailStatus = 404;
    $before = ptfFetch();

    foreach (range(1, 4) as $_) {
        $this->travel(4)->seconds();
        expect(ptfFetch())->toBe($before)
            ->and(app(LivePlaylistService::class)->state('chan')['ad_break'])->not->toBeNull();
    }
    // Sound only has nothing to show yet, and its player waits as well.
    foreach (range(1, 2) as $_) {
        expect(ptfFetch('audio_only'))->not->toContain('#EXTINF');
    }

    $this->newSessionFree['popout/web'] = true;
    $this->travel(10)->seconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8);
});

test('types that failed during a break get another try once it must be over', function () {
    ptfAdOnOthers();
    ptfFetch();
    foreach (array_keys($this->adsOn) as $entry) {
        app(PlayerTypes::class)->skip('chan', $entry, ad: false);
    }
    $this->playlistFail['site/web'] = 99;
    $this->adsOn = [];

    $this->travel(200)->seconds();
    $this->get('/watch/live/chan/720p60.m3u8');
    $this->travel(4)->seconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
});

test('a break counts without another type that showed it', function (Closure $given) {
    $given();
    $this->adsOn['site/web'] = true;
    ptfFetch();
    $this->playlistFail['site/web'] = 1;
    $this->newSessionFree['site/web'] = true;

    $this->travel(11)->seconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8);
})->with([
    'the others failed before' => fn () => array_map(fn ($entry) => app(PlayerTypes::class)->skip('chan', $entry, ad: false), ptfOthers()),
    'the list has only the last type' => fn () => Setting::set('twitch_player_types', 'site/web'),
]);

test('a channel can be opened after a break that nobody watched to its end', function (Closure $given, array $answers) {
    ptfAdOnOthers();
    $given->call($this);
    ptfFetch();
    app(PlaybackService::class)->forgetMaster('chan');

    foreach ($answers as $status) {
        $this->travel(100)->seconds();
        $this->get('/watch/live/chan/master.m3u8')->assertStatus($status);
    }
})->with([
    'refused' => [function () {
        $this->tokenForbidden['site/web'] = 'UNAUTHORIZED_ENTITLEMENTS';
    }, [200]],
    'failed' => [function () {
        $this->tokenStatus['site/web'] = 500;
    }, [503, 503, 200]],
]);

test('the notice stays while the playlist of the last type hangs', function () {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    ptfFetch();
    $this->playlistFail['site/web'] = 99;
    $this->playlistFailSeconds = 10;

    $this->travel(5)->seconds();
    ptfFetch();
    $this->travel(15)->seconds();
    expect(app(LivePlaylistService::class)->state('chan')['ad_break'])->not->toBeNull();
});

test('the notice drops the time of an ad that is over while nothing can be read', function (string $number, ?int $after) {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    $this->playlistBody['site/web'] = str_replace('DURATION=4.000', 'DURATION=19.000'.$number, ptfUpstream($this->upstream, 'site', 'web', 1, true));
    ptfFetch();
    $this->getJson('/watch/live/chan/state')->assertJsonPath('ad_break.remaining', 15);
    $this->playlistBody = [];
    $this->playlistFail['site/web'] = 99;

    foreach ([5 => 10, 20 => $after] as $seconds => $remaining) {
        $this->travelTo(CarbonImmutable::createFromTimestamp(1797364980 + $seconds));
        ptfFetch();
        $this->getJson('/watch/live/chan/state')->assertJsonPath('ad_break.remaining', $remaining);
    }
})->with([
    'without a number' => ['', null],
    'one of several' => [',X-TV-TWITCH-AD-POD-POSITION="0",X-TV-TWITCH-AD-POD-LENGTH="2"', null],
    'the last one' => [',X-TV-TWITCH-AD-POD-POSITION="1",X-TV-TWITCH-AD-POD-LENGTH="2"', 0],
]);

test('a failed token of the last type asks for no further one while an older session is broken', function () {
    ptfAdOnOthers();
    $this->tokenStatus['site/web'] = 500;
    $this->playlistFail['frontpage/ios'] = 99;
    ptfFetch();
    $this->tokenRequests = [];

    foreach (range(1, 12) as $_) {
        $this->travel(4)->seconds();
        ptfFetch();
    }
    expect(array_unique(ptfAsked()))->toBe(['site/web']);
});

test('a refused refresh of the master leaves a running break alone', function () {
    ptfAdOnOthers();
    $this->tokenForbidden['site/web'] = 'UNAUTHORIZED_ENTITLEMENTS';
    ptfFetch();

    expect(fn () => app(PlaybackService::class)->liveVariants('chan', refresh: true))->toThrow(PlaybackForbidden::class)
        ->and(app(PlayerTypes::class)->inCascade('chan'))->toBeTrue();
});

test('the log says why the last type is replaced during a break', function (Closure $given, string $why) {
    ptfAdOnOthers();
    $given->call($this);
    ptfFetch();
    $this->newSessionFree['popout/web'] = true;
    $this->travel(11)->seconds();
    Log::spy();
    ptfFetch();

    Log::shouldHaveReceived('info')->once()->with("Player type site/web {$why} on chan; switching to a new session of popout/web");
})->with([
    'an ad' => [function () {
        $this->adsOn['site/web'] = true;
    }, 'showed an ad'],
    'a broken playlist' => [function () {
        $this->playlistFail['site/web'] = 99;
    }, 'has no usable playlist (Media playlist answered 500)'],
    'refused, with an older session' => [function () {
        $this->tokenForbidden['site/web'] = 'closed';
    }, 'was refused (closed)'],
    'refused, like the type before it' => [function () {
        $this->tokenForbidden = ['frontpage/ios' => 'other', 'site/web' => 'closed'];
    }, 'was refused (closed)'],
    'refused, with a broken older session' => [function () {
        $this->tokenForbidden['site/web'] = 'closed';
        $this->playlistFail['frontpage/ios'] = 99;
    }, 'was refused (closed)'],
    'refused' => [function () {
        $this->tokenForbidden['site/web'] = 'closed';
        $this->playlistFail['frontpage/ios'] = 99;
        $this->playlistFailStatus = 404;
    }, 'was refused (closed)'],
]);

test('a new session no longer stands in for the refused last type', function () {
    ptfAdOnOthers();
    $this->tokenForbidden['site/web'] = 'closed';
    ptfFetch();
    expect(app(PlaybackService::class)->standsInForRefusal('chan'))->toBeTrue();

    $this->newSessionFree['popout/web'] = true;
    $this->travel(11)->seconds();
    ptfFetch();
    expect(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web')
        ->and(app(PlaybackService::class)->standsInForRefusal('chan'))->toBeFalse();
});

test('a break is over when the session that stands in for the refused last type has no more ads', function () {
    ptfAdOnOthers();
    $this->tokenForbidden['site/web'] = 'closed';
    foreach (range(1, 2) as $_) {
        ptfFetch();
        $this->travel(4)->seconds();
    }
    expect(app(PlayerTypes::class)->inCascade('chan'))->toBeTrue();

    $this->adsOn = [];
    ptfFetch();
    expect(app(PlayerTypes::class)->inCascade('chan'))->toBeFalse();

    $this->travel(31)->seconds();
    ptfFetch();
    expect(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
});

test('the log says why the channel starts again from the first type', function (Closure $given, string $why) {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    ptfFetch();
    app(PlaybackService::class)->forgetMaster('chan');
    $given->call($this);
    Log::spy();
    foreach (range(1, 50) as $_) {
        $this->travel(4)->seconds();
        $this->get('/watch/live/chan/720p60.m3u8');
    }

    Log::shouldHaveReceived('info')->with("Player type site/web {$why} on chan; starting again with popout/web")->once();
})->with([
    'a broken playlist' => [function () {
        $this->playlistFail['site/web'] = 99;
    }, 'has no usable playlist (Media playlist answered 500)'],
    'refused' => [function () {
        $this->tokenForbidden['site/web'] = 'closed';
    }, 'was refused (closed)'],
    'a failed token' => [function () {
        $this->tokenNull['site/web'] = true;
    }, 'could not be fetched (Twitch returned no playback token)'],
]);

test('a quality with nothing to show waits while another one is numbering chunks', function () {
    ptfAdOnOthers();
    ptfFetch();
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::lock('watch:live:chan:numbering:lock', 60);
    $lock->get();
    expect(ptfFetch('audio_only'))->not->toContain('#EXTINF');
});

test('a quality opened during a break lists what the closest other one does, and goes on after it', function () {
    $before = [];
    foreach (['1080p60', '360p30', '480p30', 'audio_only'] as $variant) {
        $before[$variant] = ptfFetch($variant);
    }
    // Every session lists nothing but ads.
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    $this->upstream = ['from' => 8, 'useq' => 508];
    $this->travel(2)->seconds();
    ptfFetch('480p30');

    $opened = ptfFetch('720p60');
    expect($opened)->toBe($before['480p30'])
        ->and(app(LivePlaylistService::class)->state('chan')['ad_break'])->not->toBeNull();

    $this->adsOn = [];
    $this->upstream = ['from' => 14, 'useq' => 514];
    $this->travel(12)->seconds();
    $after = ptfFetch('720p60');
    expect($after)->toContain('v4-c-7.ts', 'v2-c-14.ts')
        ->and(substr_count($after, '#EXTINF'))->toBe(15)
        ->and(substr_count($after, '#EXT-X-DISCONTINUITY'."\n"))->toBe(1);
    ptfExpectContinuous([ptfNumbers($opened), ptfNumbers($after), ptfNumbers(ptfFetch('480p30'))]);
});

/** Every session lists nothing but ads, for viewers who have watched until now. */
function ptfOnlyAds(): void
{
    test()->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    test()->upstream = ['from' => 8, 'useq' => 508];
    test()->travel(2)->seconds();
}

test('a quality opened during a break lists what another one does, also when nothing can be read', function (Closure $given) {
    ptfFetch('480p30');
    ptfOnlyAds();
    $listed = ptfFetch('480p30');
    $given();

    expect($listed)->toContain('#EXTINF')->and(ptfFetch('720p60'))->toBe($listed);
})->with([
    'the playlist of the last type fails' => [fn () => test()->playlistFail = ['site/web' => 99]],
    'another quality is numbering chunks' => [function () {
        Sleep::fake(syncWithCarbon: true);
        Cache::lock('watch:live:chan:numbering:lock', 60)->get();
    }],
]);

test('a quality opened during a break lists nothing of one that is behind or has no picture', function (array $watched, string $left, string $opened) {
    ptfFetch($left);
    $this->upstream = ['from' => 4, 'useq' => 504];
    $this->travel(8)->seconds();
    foreach ($watched as $variant) {
        ptfFetch($variant);
    }
    ptfOnlyAds();
    $listed = ptfFetch($watched[0]);

    expect($listed)->toContain('#EXTINF')->and(ptfFetch($opened))->toBe($listed);
})->with([
    'the closest one was left before the break' => [['1080p60'], '480p30', '720p60'],
    'the closest one is the sound alone' => [['720p60', 'audio_only'], 'audio_only', '160p30'],
]);

test('sound only opened during a break waits, because the others would show a picture', function () {
    ptfFetch();
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    $this->upstream = ['from' => 8, 'useq' => 508];
    $this->travel(2)->seconds();
    ptfFetch();

    expect(ptfFetch('audio_only'))->not->toContain('#EXTINF');
});

test('a break is noticed when the type before the last one is refused too', function () {
    ptfAdOnOthers();
    $this->tokenForbidden = ['frontpage/ios' => 'closed', 'site/web' => 'closed'];
    ptfFetch();
    expect(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/ios');

    $this->newSessionFree['popout/web'] = true;
    $this->travel(11)->seconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
});

test('a channel can be opened after a break in which the last two types could not be used', function (Closure $given, array $answers) {
    ptfAdOnOthers();
    $this->tokenForbidden['frontpage/ios'] = 'closed';
    $given->call($this);
    ptfFetch();
    app(PlaybackService::class)->forgetMaster('chan');

    $this->travel(10)->minutes();
    foreach ($answers as $status) {
        $this->get('/watch/live/chan/master.m3u8')->assertStatus($status);
    }
})->with([
    'both refused' => [function () {
        $this->tokenForbidden['site/web'] = 'closed';
    }, [200]],
    'refused and failed' => [function () {
        $this->tokenNull['site/web'] = true;
    }, [503, 200]],
]);

test('the log names the failed token of the last type, not the broken older session', function () {
    ptfAdOnOthers();
    $this->tokenNull['site/web'] = true;
    $this->playlistFail['frontpage/ios'] = 99;
    ptfFetch();
    Log::spy();
    foreach (range(1, 50) as $_) {
        $this->travel(4)->seconds();
        ptfFetch();
    }

    Log::shouldHaveReceived('info')->with('Player type site/web could not be fetched (Twitch returned no playback token) on chan; starting again with popout/web')->once();
});

test('a failed token of the last type asks for no further one while an older session is spent', function () {
    ptfAdOnOthers();
    $this->tokenStatus['site/web'] = 500;
    ptfFetch();
    $this->playlistFail['frontpage/ios'] = 99;
    $this->playlistFailStatus = 404;
    $this->tokenRequests = [];

    $this->travel(31)->seconds();
    ptfFetch();
    expect(ptfAsked())->toBe(['site/web']);
});

test('refused types are not skipped for an older session that showed no ad', function () {
    Setting::set('twitch_player_types', 'popout/web,site/web');
    ptfFetch();
    Setting::set('twitch_player_types', 'frontpage/web,site/web');
    $this->tokenForbidden = ['frontpage/web' => 'closed', 'site/web' => 'closed'];

    $this->travel(5)->seconds();
    ptfFetch();
    expect(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web');
});

test('playlists that stay broken end the break for the viewer', function () {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    ptfFetch();
    ptfFetch('1080p60');
    $this->playlistFail = array_fill_keys(app(PlayerTypes::class)->list(), 999);

    foreach (range(1, 75) as $_) {
        $this->travel(4)->seconds();
        ptfFetch();
        $this->get('/watch/live/chan/1080p60.m3u8');
        if ($_ > 50) {
            expect(app(PlayerTypes::class)->inCascade('chan'))->toBeFalse()
                ->and(app(LivePlaylistService::class)->state('chan')['ad_break'])->toBeNull();
        }
    }
    // The player shows an error with a Retry button.
    $this->get('/watch/live/chan/480p30.m3u8')->assertStatus(503);
});

test('no new session is asked for once another quality has found one', function () {
    ptfBreakOnEveryType();
    $this->onPlaylist = function (string $entry) {
        $this->onPlaylist = null;
        expect($entry)->toBe('site/web');
        $this->adsOn['popout/web'] = false;
        $playback = app(PlaybackService::class);
        $playback->adopt('chan', 'popout/web', $playback->newMaster('chan', 'popout/web'));
    };

    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and(ptfAsked())->toBe(['popout/web']);
});

test('a quality with nothing to show keeps the countdown of the others', function () {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    $this->playlistBody['site/web'] = str_replace('DURATION=4.000', 'DURATION=19.000', ptfUpstream($this->upstream, 'site', 'web', 1, true));
    ptfFetch();
    $this->playlistBody = [];
    $this->playlistFail['site/web'] = 99;
    ptfFetch('1080p60');

    $this->getJson('/watch/live/chan/state')->assertJsonPath('ad_break.remaining', 15);
});

test('a refusal is shown once the break must be over', function () {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    ptfFetch();
    $this->tokenForbidden = array_fill_keys(app(PlayerTypes::class)->list(), 'UNAUTHORIZED_ENTITLEMENTS');
    app(PlaybackService::class)->forgetMaster('chan');

    $this->travel(5)->seconds();
    ptfFetch();
    foreach (range(1, 19) as $_) {
        $this->travel(10)->seconds();
        $this->get('/watch/live/chan/720p60.m3u8');
    }
    $this->get('/watch/live/chan/720p60.m3u8')->assertForbidden();
});

test('a refusal during a break does not outlast it for a player that starts again', function () {
    $types = app(PlayerTypes::class)->list();
    ptfFetch();
    ptfOnlyAds();
    ptfFetch();
    $this->tokenForbidden = array_fill_keys($types, 'UNAUTHORIZED_ENTITLEMENTS');
    $this->playlistFail = array_fill_keys($types, 99);
    $this->playlistFailStatus = 403;
    $this->travel(2)->seconds();
    ptfFetch();

    $this->tokenForbidden = [];
    $this->get('/watch/live/chan/master.m3u8')->assertOk();
});

test('a player that starts again hears why a channel it was watching is refused', function () {
    ptfFetch();
    $types = app(PlayerTypes::class)->list();
    $this->tokenForbidden = array_fill_keys($types, 'UNAUTHORIZED_ENTITLEMENTS');
    $this->playlistFail = array_fill_keys($types, 99);
    $this->playlistFailStatus = 403;
    $this->travel(2)->seconds();

    $this->get('/watch/live/chan/720p60.m3u8')->assertForbidden();
    $this->get('/watch/live/chan/master.m3u8')->assertForbidden()->assertJsonPath('reason', 'UNAUTHORIZED_ENTITLEMENTS');

    // Another quality goes on for as long as its playlist answers.
    $this->playlistFail = [];
    ptfFetch('1080p60');

    // Once Twitch has given a new session, the channel opens again.
    $this->tokenForbidden = [];
    app(PlaybackService::class)->liveVariants('chan', refresh: true);
    $this->get('/watch/live/chan/master.m3u8')->assertOk();
});

test('a quality that does not exist moves nobody to another type', function () {
    ptfFetch();
    Cache::put('watch:live:chan:ad', ['remaining' => 15, 'at' => (float) now()->getTimestamp()], 60);

    $this->get('/watch/live/chan/nope.m3u8')->assertNotFound();

    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/web');
});

test('a quality that does not exist leaves a round of new sessions to the others', function () {
    ptfBreakOnEveryType();
    $this->tokenForbidden['site/web'] = 'UNAUTHORIZED_ENTITLEMENTS';
    app(PlaybackService::class)->forgetMaster('chan');
    $this->get('/watch/live/chan/nope.m3u8');
    expect(ptfAsked())->toBe(['site/web']);

    $this->newSessionFree['popout/web'] = true;
    expect(ptfFetch())->toContain('#EXTINF')
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web');
});

test('a quality with an unusual name gets a new session during a break too', function () {
    $this->variantName = 'chunked';
    ptfFetch('chunked');
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    $this->newSessionFree['popout/web'] = true;
    $this->travel(2)->seconds();
    ptfFetch('chunked');

    expect(app(PlaybackService::class)->liveSource('chan'))->toBe('popout/web')
        ->and(app(PlayerTypes::class)->inCascade('chan'))->toBeFalse();
});

test('an ad stored without its time counts as over', function () {
    ptfBreakOnEveryType();
    Cache::put('watch:live:chan:ad', ['remaining' => 15, 'ad' => 1, 'ads' => 2], 60);

    $this->getJson('/watch/live/chan/state')->assertJsonPath('ad_break.remaining', 0);
});

test('a failed token of the last type during a break asks for no further one', function () {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    ptfFetch();
    app(PlaybackService::class)->forgetMaster('chan');
    $this->tokenStatus['site/web'] = 500;
    $this->tokenRequests = [];

    $this->travel(11)->seconds();
    ptfFetch();
    expect(ptfAsked())->toBe(['site/web']);
});

test('an empty playlist of the last type ends the break', function () {
    ptfBreakOnEveryType();
    foreach (app(PlayerTypes::class)->list() as $entry) {
        $this->tokenForbidden[$entry] = 'closed'; // no new session is free of the ad
    }
    $this->playlistBody['site/web'] = "#EXTM3U\n#EXT-X-TARGETDURATION:2\n";
    ptfFetch();

    expect(app(PlayerTypes::class)->active('chan'))->toBe('popout/web');
});

test('a stream that ends with an empty playlist during a break ends for the viewer', function (string $entry) {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    ptfFetch();
    app(PlaybackService::class)->forgetMaster('chan');
    if ($entry !== 'site/web') {
        app(PlayerTypes::class)->readmit('chan', $entry);
    }
    $this->playlistBody[$entry] = "#EXTM3U\n#EXT-X-TARGETDURATION:2\n#EXT-X-ENDLIST\n";
    $this->travel(2)->seconds();

    expect(ptfFetch())->toContain('#EXT-X-ENDLIST');
})->with(['popout/web', 'site/web']);

test('chunks listed before another quality got in the way keep their address', function () {
    ptfFetch();
    $this->travel(2)->seconds();
    $this->upstream = ['from' => 1, 'useq' => 501];
    $this->adsOn['popout/web'] = 3;
    $address = fn (string $body) => preg_match('#\S*(?:%2F|/)v2-c-9\.ts\S*#', $body, $m) ? $m[0] : null;

    // The next type's token arrives while another quality is numbering chunks.
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::lock('watch:live:chan:numbering:lock', 10);
    $this->onToken = fn () => $lock->get();
    $this->upstream = ['from' => 2, 'useq' => 502];
    $first = ptfFetch();
    $lock->release();
    $this->onToken = null;
    $this->travel(2)->seconds();
    $second = ptfFetch();

    expect($address($first))->not->toBeNull()->and($address($second))->toBe($address($first));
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

test('site/web showing ads is never skipped, only asked for a new session now and then', function () {
    Setting::set('twitch_player_types', 'site/web');
    $this->adsOn['site/web'] = true;

    ptfFetch();
    $this->travel(1100)->milliseconds();
    $body = ptfFetch();

    expect(substr_count($body, '#EXTINF'))->toBe(6)
        ->and(app(PlaybackService::class)->liveSource('chan'))->toBe('site/web')
        ->and($this->tokenRequests)->toHaveCount(2);

    $this->newSessionFree['site/web'] = true;
    $this->travel(10)->seconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(8)
        ->and($this->tokenRequests)->toHaveCount(3);
});

test('no new session is asked for once live chunks follow the ad', function () {
    foreach (app(PlayerTypes::class)->list() as $entry) {
        $this->adsOn[$entry] = true;
    }
    ptfFetch();
    $this->tokenRequests = [];

    foreach (app(PlayerTypes::class)->list() as $entry) {
        $this->adsOn[$entry] = 1;
    }
    $this->travel(11)->seconds();
    expect(substr_count(ptfFetch(), '#EXTINF'))->toBe(7)
        ->and($this->tokenRequests)->toBe([]);
});

test('a quality missing from the new type falls back to the closest lower one, and sound only to the lowest', function () {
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
    ptfFetch('audio_only');
    expect(ptfLastPlaylist())->toBe('frontpage-web-5'); // the lowest
    expect(app(PlayerTypes::class)->active('chan'))->toBe('frontpage/web');
});

test('the first type is asked for a new session once the channel starts over with it', function () {
    $this->adsOn = array_fill_keys(app(PlayerTypes::class)->list(), true);
    $this->tokenForbidden = array_fill_keys(['frontpage/web', 'popout/ios', 'frontpage/ios'], 'closed');
    $this->tokenStatus['site/web'] = 500;
    ptfFetch();
    $this->adsOn = [];
    $this->playlistFail['popout/web'] = 1;
    $this->playlistFailStatus = 404;
    app(PlayerTypes::class)->startOver('chan', 'could not be fetched');
    $this->tokenRequests = [];

    $this->travel(5)->seconds();
    ptfFetch();
    expect(ptfAsked())->toBe(['popout/web']);
});
