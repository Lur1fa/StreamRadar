<?php

use App\Services\Watch\MediaPlaylist;

function hlsFixture(string $name): string
{
    return file_get_contents(base_path("tests/Fixtures/twitch/hls/{$name}"));
}

test('parses a live media playlist', function () {
    $p = MediaPlaylist::parse(hlsFixture('media_live.m3u8'));

    expect($p->segments)->not->toBeEmpty()
        ->and($p->mediaSequence)->toBe(1200)
        ->and($p->targetDuration)->toBe(6)
        ->and($p->ended)->toBeFalse()
        ->and(collect($p->segments)->pluck('sequence')->all())->toBe(range($p->mediaSequence, $p->mediaSequence + count($p->segments) - 1))
        ->and(collect($p->segments)->every(fn ($s) => str_starts_with($s->title, 'live') && $s->programDateTime !== null))->toBeTrue()
        ->and($p->segments[0]->duration)->toBe(2.0);
});

test('parses date ranges and discontinuities', function () {
    $p = MediaPlaylist::parse(hlsFixture('media_ad.m3u8'));
    $ad = collect($p->dateRanges)->firstWhere('class', 'twitch-stitched-ad');

    expect($ad->duration)->toBe(30.334)
        ->and($ad->startDate)->toBe('2026-12-15T20:03:27.511Z')
        ->and(collect($p->segments)->where('discontinuity', true))->toHaveCount(1)
        ->and(collect($p->dateRanges)->firstWhere('class', 'timestamp')->duration)->toBeNull();
});

test('ignores Twitch prefetch lines, unknown tags and blank lines', function () {
    $text = hlsFixture('media_live.m3u8');
    $base = count(MediaPlaylist::parse($text)->segments);
    $p = MediaPlaylist::parse($text."\n#EXT-X-TWITCH-PREFETCH:https://x.hls.ttvnw.net/p.ts\n\n#EXT-X-UNKNOWN:1\n");

    expect($p->segments)->toHaveCount($base);
});

test('detects ENDLIST and map uri', function () {
    $p = MediaPlaylist::parse("#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXT-X-MEDIA-SEQUENCE:5\n#EXTINF:2.0,\na.ts\n#EXT-X-ENDLIST\n");

    expect($p->ended)->toBeTrue()
        ->and($p->mapUri)->toBe('init.mp4')
        ->and($p->segments[0]->sequence)->toBe(5)
        ->and($p->segments[0]->programDateTime)->toBeNull();
});

test('rejects text that is not a playlist', function () {
    MediaPlaylist::parse('<html></html>');
})->throws(InvalidArgumentException::class);

test('discontinuity and program date time attach to the next segment', function () {
    $p = MediaPlaylist::parse("#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:10\n#EXTINF:2.0,live\na.ts\n#EXT-X-DISCONTINUITY\n#EXT-X-PROGRAM-DATE-TIME:2026-01-01T00:00:02.000Z\n#EXTINF:2.0,ad\nb.ts\n#EXTINF:2.0,ad\nc.ts\n");

    expect($p->segments[0]->discontinuity)->toBeFalse()
        ->and($p->segments[0]->programDateTime)->toBeNull()
        ->and($p->segments[1]->discontinuity)->toBeTrue()
        ->and($p->segments[1]->programDateTime)->toBe('2026-01-01T00:00:02.000Z')
        ->and($p->segments[2]->discontinuity)->toBeFalse()
        ->and($p->segments[2]->programDateTime)->toBeNull();
});

test('parses CRLF line endings', function () {
    $p = MediaPlaylist::parse("#EXTM3U\r\n#EXT-X-TARGETDURATION:6\r\n#EXT-X-MEDIA-SEQUENCE:3\r\n#EXTINF:2.0,live\r\na.ts\r\n");

    expect($p->targetDuration)->toBe(6)
        ->and($p->segments)->toHaveCount(1)
        ->and($p->segments[0]->uri)->toBe('a.ts')
        ->and($p->segments[0]->title)->toBe('live');
});
