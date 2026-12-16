<?php

use App\Services\Watch\MasterPlaylist;

test('master variants have stable names and Twitch URLs', function () {
    $v = MasterPlaylist::parse(file_get_contents(base_path('tests/Fixtures/twitch/hls/master.m3u8')));

    expect($v)->toHaveCount(7)
        ->and(collect($v)->pluck('name'))->toContain('audio_only')
        ->and(collect($v)->pluck('name')->first())->toBe('1080p60')
        ->and(collect($v)->every(fn ($x) => str_ends_with(parse_url($x->url, PHP_URL_HOST), '.ttvnw.net')))->toBeTrue()
        ->and($v[0]->bandwidth)->toBe(6208877)
        ->and($v[0]->resolution)->toBe('1920x1080')
        ->and($v[0]->codecs)->toBe('avc1.64002A,mp4a.40.2')
        ->and($v[0]->frameRate)->toBe(60.0)
        ->and($v[6]->resolution)->toBeNull()
        ->and($v[6]->frameRate)->toBeNull();
});

test('falls back to IVS-NAME then index and sanitises names', function () {
    $v = MasterPlaylist::parse("#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1,IVS-NAME=\"Chunked HD\"\nhttps://a/1\n#EXT-X-STREAM-INF:BANDWIDTH=2\nhttps://a/2\n");

    expect($v[0]->name)->toBe('chunked_hd')
        ->and($v[1]->name)->toBe('v1');
});
