<?php

use App\Services\Watch\MediaPlaylist;
use App\Services\Watch\VodPlaylistRenderer;

const VOD_RENDER_BASE = 'https://d2vi6trrdongqn.cloudfront.net/abc_shroud_1/720p60/index-dvr.m3u8?x=1';

function vodRenderPlaylist(string $text, string $base = VOD_RENDER_BASE): string
{
    return (new VodPlaylistRenderer)->render(MediaPlaylist::parse($text), $base, fn (string $u) => "SIGNED({$u})");
}

test('resolves the init segment and chunks against the variant URL and signs them', function () {
    $out = vodRenderPlaylist(file_get_contents(base_path('tests/Fixtures/twitch/hls/vod_media.m3u8')));
    $lines = explode("\n", $out);

    expect($lines[0])->toBe('#EXTM3U')
        ->and($out)->toContain('#EXT-X-MAP:URI="SIGNED(https://d2vi6trrdongqn.cloudfront.net/abc_shroud_1/720p60/init-0.mp4)"')
        ->and($out)->toContain("#EXTINF:10.000,\nSIGNED(https://d2vi6trrdongqn.cloudfront.net/abc_shroud_1/720p60/0.mp4)\n")
        ->and($out)->toContain("#EXTINF:8.151,\nSIGNED(https://d2vi6trrdongqn.cloudfront.net/abc_shroud_1/720p60/2049.mp4)\n");
});

test('keeps the playlist type, version, target duration and ENDLIST', function () {
    $out = vodRenderPlaylist(file_get_contents(base_path('tests/Fixtures/twitch/hls/vod_media.m3u8')));

    expect($out)->toContain("#EXT-X-VERSION:6\n")
        ->and($out)->toContain("#EXT-X-TARGETDURATION:10\n")
        ->and($out)->toContain("#EXT-X-MEDIA-SEQUENCE:0\n")
        ->and($out)->toContain("#EXT-X-PLAYLIST-TYPE:EVENT\n")
        ->and($out)->toEndWith("#EXT-X-ENDLIST\n");
});

test('an unfinished playlist has no ENDLIST and no type when upstream has none', function () {
    $out = vodRenderPlaylist("#EXTM3U\n#EXT-X-TARGETDURATION:10\n#EXTINF:10.000,\n0.mp4\n");

    expect($out)->not->toContain('ENDLIST')->not->toContain('PLAYLIST-TYPE')->not->toContain('EXT-X-MAP');
});

test('keeps discontinuities', function () {
    $out = vodRenderPlaylist("#EXTM3U\n#EXT-X-TARGETDURATION:10\n#EXTINF:10.000,\n0.mp4\n#EXT-X-DISCONTINUITY\n#EXTINF:5.000,\n1.mp4\n#EXT-X-ENDLIST\n");

    expect($out)->toContain("#EXT-X-DISCONTINUITY\n#EXTINF:5.000,\n");
});

test('resolves relative, parent, absolute-path and absolute references (RFC 3986)', function (string $ref, string $expected) {
    $out = vodRenderPlaylist("#EXTM3U\n#EXT-X-TARGETDURATION:10\n#EXTINF:1.000,\n{$ref}\n");

    expect($out)->toContain("SIGNED({$expected})\n");
})->with([
    ['12-muted.mp4', 'https://d2vi6trrdongqn.cloudfront.net/abc_shroud_1/720p60/12-muted.mp4'],
    ['./a.mp4', 'https://d2vi6trrdongqn.cloudfront.net/abc_shroud_1/720p60/a.mp4'],
    ['../480p30/a.mp4', 'https://d2vi6trrdongqn.cloudfront.net/abc_shroud_1/480p30/a.mp4'],
    ['../../../../x.mp4', 'https://d2vi6trrdongqn.cloudfront.net/x.mp4'],
    ['/other/a.mp4', 'https://d2vi6trrdongqn.cloudfront.net/other/a.mp4'],
    ['0.mp4?t=2', 'https://d2vi6trrdongqn.cloudfront.net/abc_shroud_1/720p60/0.mp4?t=2'],
    ['//d9.cloudfront.net/a.mp4', 'https://d9.cloudfront.net/a.mp4'],
    ['https://d3.cloudfront.net/q/a.mp4', 'https://d3.cloudfront.net/q/a.mp4'],
]);
