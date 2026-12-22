<?php

use App\Services\Twitch\TwitchUnavailable;
use App\Services\Watch\PlaybackService;
use Illuminate\Support\Facades\Http;

test('only Twitch video hosts are fetched', function (string $url) {
    Http::fake();

    expect(fn () => app(PlaybackService::class)->get($url))->toThrow(TwitchUnavailable::class, 'Not a Twitch video URL');
    Http::assertNothingSent();
})->with([
    'another host' => ['https://evil.example/x.m3u8'],
    'a look-alike' => ['https://ttvnw.net.evil.example/x.m3u8'],
    'an internal address' => ['https://192.168.1.1/x.m3u8'],
    'plain http' => ['http://video.playlist.ttvnw.net/x.m3u8'],
    'another port' => ['https://video.playlist.ttvnw.net:8443/x.m3u8'],
    'credentials' => ['https://a:b@video.playlist.ttvnw.net/x.m3u8'],
]);
