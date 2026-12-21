<?php

use App\Models\User;
use App\Services\Watch\PlaybackService;
use App\Services\Watch\PlayerTypes;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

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

    Http::fake([
        '*gql.twitch.tv/*' => function (ClientRequest $r) {
            $type = (string) ($r['variables']['playerType'] ?? '');
            $platform = (string) ($r['variables']['platform'] ?? '');
            $this->tokenRequests[] = ['player_type' => $type, 'platform' => $platform];

            $body = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/playback_token.json')), true);
            $value = json_decode($body['data']['streamPlaybackAccessToken']['value'], true);
            $value['player_type'] = $type;
            $value['platform'] = $platform;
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
            $master = preg_replace(
                '#https://[^\s]+/REDACTED-(\d+)\.m3u8#',
                "https://x.playlist.ttvnw.net/v1/playlist/REDACTED-{$tag}-\$1.m3u8",
                file_get_contents(base_path('tests/Fixtures/twitch/hls/master.m3u8')),
            );

            return Http::response($master);
        },
        '*.playlist.ttvnw.net/*' => function (ClientRequest $r) {
            preg_match('#REDACTED-([a-z-]+)-([a-z]+)-(\d+)\.m3u8$#', $r->url(), $m);

            return Http::response(ptfUpstream($this->upstream, $m[1], $m[2], (int) $m[3], $this->adsOn["{$m[1]}/{$m[2]}"] ?? false));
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
        ->assertExactJson(['ad_break' => null, 'source' => null, 'switched_at' => null]);

    $this->get('/watch/live/chan/master.m3u8')->assertOk();

    $this->getJson('/watch/live/chan/state')->assertOk()->assertExactJson([
        'ad_break' => null,
        'source' => ['player_type' => 'popout', 'platform' => 'web', 'fallback' => false],
        'switched_at' => null,
    ]);
});

test('the state marks the final type as the fallback and names the switch time', function () {
    $types = app(PlayerTypes::class);
    foreach (['popout/web', 'frontpage/web', 'popout/ios', 'frontpage/ios'] as $entry) {
        $types->skip('chan', $entry);
    }

    $this->get('/watch/live/chan/master.m3u8')->assertOk();

    expect(end($this->tokenRequests))->toBe(['player_type' => 'site', 'platform' => 'web']);
    $this->getJson('/watch/live/chan/state')->assertOk()->assertExactJson([
        'ad_break' => null,
        'source' => ['player_type' => 'site', 'platform' => 'web', 'fallback' => true],
        'switched_at' => 1797364980,
    ]);
});

test('a master cached for another type is refetched', function () {
    $this->get('/watch/live/chan/master.m3u8')->assertOk();
    $this->get('/watch/live/chan/master.m3u8')->assertOk();
    expect($this->tokenRequests)->toHaveCount(1);

    app(PlayerTypes::class)->skip('chan', 'popout/web');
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
