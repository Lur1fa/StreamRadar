<?php

use App\Services\Watch\AdDetector;
use App\Services\Watch\DateRange;
use App\Services\Watch\MediaPlaylist;
use App\Services\Watch\Segment;

function seg(string $title, ?string $pdt = null, float $d = 2.0): Segment
{
    return new Segment(1, 'https://x/a.ts', $d, $title, $pdt, false);
}

test('marks ad chunks as ads and live chunks as live', function () {
    $p = MediaPlaylist::parse(file_get_contents(base_path('tests/Fixtures/twitch/hls/media_ad.m3u8')));
    $flags = collect($p->segments)->map(fn ($s) => AdDetector::isAd($s, $p->dateRanges))->all();

    expect(array_slice($flags, 0, 14))->each->toBeFalse()
        ->and(array_slice($flags, 14))->each->toBeTrue();
});

test('Amazon titled chunks are ads', function () {
    expect(AdDetector::isAd(seg('Amazon|1234'), []))->toBeTrue()
        ->and(AdDetector::isAd(seg('live'), []))->toBeFalse();
});

test('a chunk without a title is not an ad (fail open)', function () {
    expect(AdDetector::isAd(seg(''), []))->toBeFalse();
});

test('a live-titled chunk inside a stitched-ad range is an ad', function () {
    $r = [new DateRange('a', 'twitch-stitched-ad', '2026-01-01T00:00:10.000Z', 30.0)];

    expect(AdDetector::isAd(seg('live', '2026-01-01T00:00:10.000Z'), $r))->toBeTrue()
        ->and(AdDetector::isAd(seg('live', '2026-01-01T00:00:39.500Z'), $r))->toBeTrue()
        ->and(AdDetector::isAd(seg('live', '2026-01-01T00:00:40.000Z'), $r))->toBeFalse()
        ->and(AdDetector::isAd(seg('live', '2026-01-01T00:00:09.000Z'), $r))->toBeFalse()
        ->and(AdDetector::isAd(seg('live', '2026-01-01T00:00:20.000Z'), [new DateRange('b', 'timestamp', '2026-01-01T00:00:10.000Z', 30.0)]))->toBeFalse();
});

test('adBreak reports the seconds left when a stitched-ad range covers the end', function () {
    $r = new DateRange('a', 'twitch-stitched-ad', '2026-01-01T00:00:00.000Z', 30.0);
    $p = new MediaPlaylist(6, 0, false, null, [seg('live', '2025-12-31T23:59:58.000Z'), seg('x', '2026-01-01T00:00:10.000Z')], [$r]);

    expect(AdDetector::adBreak($p))->toBe(['remaining' => 18, 'ad' => null, 'ads' => null]);
});

test('adBreak on the real ad fixture', function () {
    // range ends 20:03:57.845, last chunk ends 20:03:33.511 -> ceil(24.334) = 25
    expect(AdDetector::adBreak(MediaPlaylist::parse(file_get_contents(base_path('tests/Fixtures/twitch/hls/media_ad.m3u8')))))->toBe(['remaining' => 25, 'ad' => 1, 'ads' => 3]);
});

test('adBreak names the ad of the break that is running', function (string $pod, ?int $ad, ?int $ads) {
    $p = MediaPlaylist::parse(implode("\n", [
        '#EXTM3U',
        '#EXT-X-DATERANGE:ID="a",CLASS="twitch-stitched-ad",START-DATE="2026-01-01T00:00:00.000Z",DURATION=15.000,X-TV-TWITCH-AD-POD-POSITION="0",X-TV-TWITCH-AD-POD-LENGTH="2"',
        '#EXT-X-DATERANGE:ID="b",CLASS="twitch-stitched-ad",START-DATE="2026-01-01T00:00:15.000Z",DURATION=30.000'.$pod,
        '#EXT-X-PROGRAM-DATE-TIME:2026-01-01T00:00:16.000Z',
        '#EXTINF:2.000,Amazon|1',
        'https://x/a.ts',
    ])."\n");

    expect(AdDetector::adBreak($p))->toBe(['remaining' => 27, 'ad' => $ad, 'ads' => $ads]);
})->with([
    'the second of two' => [',X-TV-TWITCH-AD-POD-POSITION="1",X-TV-TWITCH-AD-POD-LENGTH="2"', 2, 2],
    'not numbered' => ['', null, null],
    'an empty place' => [',X-TV-TWITCH-AD-POD-POSITION="",X-TV-TWITCH-AD-POD-LENGTH="3"', null, null],
    'a place that is not a number' => [',X-TV-TWITCH-AD-POD-POSITION="x",X-TV-TWITCH-AD-POD-LENGTH="3"', null, null],
    'a place outside the break' => [',X-TV-TWITCH-AD-POD-POSITION="2",X-TV-TWITCH-AD-POD-LENGTH="2"', null, null],
]);

test('adBreak has null remaining without a covering range', function () {
    $p = new MediaPlaylist(6, 0, false, null, [seg('live', '2026-01-01T00:00:08.000Z'), seg('Amazon|1', '2026-01-01T00:00:10.000Z')], []);

    expect(AdDetector::adBreak($p))->toBe(['remaining' => null, 'ad' => null, 'ads' => null]);
});

test('adBreak is null when the playlist ends on live chunks', function () {
    expect(AdDetector::adBreak(MediaPlaylist::parse(file_get_contents(base_path('tests/Fixtures/twitch/hls/media_live.m3u8')))))->toBeNull()
        ->and(AdDetector::adBreak(new MediaPlaylist(6, 0, false, null, [], [])))->toBeNull();
});

test('a live chunk exactly at START-DATE + DURATION is not an ad', function () {
    $r = [new DateRange('a', 'twitch-stitched-ad', '2026-12-15T20:03:27.511Z', 30.334)];

    expect(AdDetector::isAd(seg('live', '2026-12-15T20:03:57.845Z'), $r))->toBeFalse()
        ->and(AdDetector::isAd(seg('live', '2026-12-15T20:03:57.844Z'), $r))->toBeTrue();
});

test('range boundary is exact for many millisecond values', function () {
    for ($i = 0; $i < 200; $i++) {
        $startMs = 1797364000000 + $i * 7919 + ($i * 37) % 1000;
        $durMs = 15000 + ($i * 331) % 15999;
        $fmt = fn (int $ms) => gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)).sprintf('.%03dZ', $ms % 1000);
        $r = [new DateRange('a', 'twitch-stitched-ad', $fmt($startMs), $durMs / 1000)];

        expect(AdDetector::isAd(seg('live', $fmt($startMs + $durMs)), $r))->toBeFalse("boundary $i")
            ->and(AdDetector::isAd(seg('live', $fmt($startMs + $durMs - 1)), $r))->toBeTrue("before boundary $i");
    }
});

test('adBreak remaining is exact for whole-second differences', function () {
    $r = new DateRange('a', 'twitch-stitched-ad', '2026-12-15T20:03:27.511Z', 30.334);
    // last chunk ends at 20:03:39.845 -> exactly 18 s left
    $p = new MediaPlaylist(6, 0, false, null, [seg('x', '2026-12-15T20:03:37.845Z')], [$r]);

    expect(AdDetector::adBreak($p))->toBe(['remaining' => 18, 'ad' => null, 'ads' => null]);
});

test('titles are only trusted when the playlist has a live chunk or a stitched-ad range', function () {
    $r = new DateRange('a', 'twitch-stitched-ad', '2026-01-01T00:00:00.000Z', 30.0);

    expect(AdDetector::titlesTrusted(new MediaPlaylist(6, 0, false, null, [seg('segment'), seg('segment')], [])))->toBeFalse()
        ->and(AdDetector::titlesTrusted(new MediaPlaylist(6, 0, false, null, [seg('segment'), seg('live')], [])))->toBeTrue()
        ->and(AdDetector::titlesTrusted(new MediaPlaylist(6, 0, false, null, [seg('segment')], [$r])))->toBeTrue();
});

test('with untrusted titles only the DATERANGE rule applies, in isAd and adBreak', function () {
    $p = new MediaPlaylist(6, 0, false, null, [seg('segment', '2026-01-01T00:00:10.000Z')], []);

    expect(AdDetector::isAd($p->segments[0], [], titlesTrusted: false))->toBeFalse()
        ->and(AdDetector::adBreak($p))->toBeNull();
});
