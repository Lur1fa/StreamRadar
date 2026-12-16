<?php

use App\Services\Relay\VideoRelay;

beforeEach(fn () => config(['relay.secret' => 'test-secret']));

test('chunk URLs match nginx secure_link_md5', function () {
    config(['relay.secret' => 'test-secret']);
    expect(app(VideoRelay::class)->chunkUrl('https://abc.hls.ttvnw.net/v1/segment/X?dna=Y', 'tok123', 1797360000))
        ->toBe('/relay/v/QoY2ehU30eROhuvcH2vRUg/1797360000/abc.hls.ttvnw.net/v1/segment/X?dna=Y');
});

test('the signature covers expiry, host, path, query and the session token', function () {
    $relay = app(VideoRelay::class);
    $url = $relay->chunkUrl('https://abc.hls.ttvnw.net/v1/segment/X?dna=Y', 'tok123', 1797360000);
    $sig = explode('/', $url)[3];

    expect($relay->verify($sig, 1797360000, 'abc.hls.ttvnw.net/v1/segment/X?dna=Y', 'tok123'))->toBeTrue()
        ->and($relay->verify($sig, 1797360001, 'abc.hls.ttvnw.net/v1/segment/X?dna=Y', 'tok123'))->toBeFalse()
        ->and($relay->verify($sig, 1797360000, 'abc.hls.ttvnw.net/v1/segment/X?dna=Z', 'tok123'))->toBeFalse()
        ->and($relay->verify($sig, 1797360000, 'abd.hls.ttvnw.net/v1/segment/X?dna=Y', 'tok123'))->toBeFalse()
        ->and($relay->verify($sig, 1797360000, 'abc.hls.ttvnw.net/v1/segment/X?dna=Y', 'other'))->toBeFalse();
});

test('keeps the query byte for byte and works without one', function () {
    $relay = app(VideoRelay::class);

    expect($relay->chunkUrl('https://abc.hls.ttvnw.net/v1/segment/X.ts?b=2&a=1', 't', 1797360000))->toEndWith('/abc.hls.ttvnw.net/v1/segment/X.ts?b=2&a=1')
        ->and($relay->chunkUrl('https://ABC.hls.ttvnw.net/v1/segment/X.ts', 't', 1797360000))->toEndWith('/1797360000/abc.hls.ttvnw.net/v1/segment/X.ts');
});

test('refuses non-Twitch video hosts', function (string $url) {
    app(VideoRelay::class)->chunkUrl($url, 'tok123', 1797360000);
})->throws(InvalidArgumentException::class)->with([
    'other host' => 'https://evil.example/x',
    'suffix without a dot' => 'https://evilttvnw.net/x',
    'look-alike' => 'https://abc.ttvnw.net.evil.example/x',
    'plain http' => 'http://abc.hls.ttvnw.net/x',
    'port' => 'https://abc.hls.ttvnw.net:8443/x',
    'credentials' => 'https://u:p@abc.hls.ttvnw.net/x',
    'no path' => 'https://abc.hls.ttvnw.net/',
    'dot segment' => 'https://abc.hls.ttvnw.net/a/../b',
    'percent escape' => 'https://abc.hls.ttvnw.net/a%2Fb',
    'relative' => '/v1/segment/X',
    'cloudfront look-alike' => 'https://cloudfront.net.evil.example/x',
    'cloudfront suffix without a dot' => 'https://evilcloudfront.net/x',
]);

test('accepts CloudFront hosts', function () {
    expect(app(VideoRelay::class)->chunkUrl('https://d2nvs31859zcd8.cloudfront.net/abc_vod/chunked/0.mp4', 'tok123', 1797360000))
        ->toStartWith('/relay/v/')
        ->toEndWith('/1797360000/d2nvs31859zcd8.cloudfront.net/abc_vod/chunked/0.mp4');
});
