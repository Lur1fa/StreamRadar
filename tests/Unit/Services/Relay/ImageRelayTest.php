<?php

use App\Services\Relay\ImageRelay;

beforeEach(fn () => config(['relay.secret' => 'test-secret']));

test('relays a box art template', function () {
    expect(app(ImageRelay::class)->url('https://static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg'))
        ->toBe('/relay/img/6-JzCaCSL6dG2eY8Ig9qcg/static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg');
});

test('a sized URL signs like its template', function () {
    $relay = app(ImageRelay::class);
    $template = $relay->url('https://static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg');
    $sized = $relay->url('https://static-cdn.jtvnw.net/ttv-boxart/33214-52x72.jpg');

    expect(explode('/', $sized)[3])->toBe(explode('/', $template)[3]);
});

test('refuses other hosts, http and query strings', function () {
    $relay = app(ImageRelay::class);

    expect($relay->url('https://evil.example/a.jpg'))->toBeNull()
        ->and($relay->url('http://static-cdn.jtvnw.net/a.jpg'))->toBeNull()
        ->and($relay->url('https://static-cdn.jtvnw.net/a.jpg?x=1'))->toBeNull()
        ->and($relay->url(null))->toBeNull()
        ->and($relay->url(''))->toBeNull();
});

test('unwrap returns the original URL only for valid signatures', function () {
    $relay = app(ImageRelay::class);
    $original = 'https://cdn.7tv.app/emote/abc/1x.webp';
    $url = $relay->url($original);

    expect($relay->unwrap($url))->toBe($original)
        ->and($relay->unwrap(str_replace('/relay/img/', '/relay/img/AAAAAAAAAAAAAAAAAAAAAA/', $url)))->toBeNull()
        ->and($relay->unwrap(null))->toBeNull();

    $parts = explode('/', $url);
    $parts[3] = 'AAAAAAAAAAAAAAAAAAAAAA';
    expect($relay->unwrap(implode('/', $parts)))->toBeNull();
});

test('signingKey normalizes a trailing size only', function () {
    $relay = app(ImageRelay::class);

    expect($relay->signingKey('h/p/a-52x72.jpg'))->toBe('h/p/a-{width}x{height}.jpg')
        ->and($relay->signingKey('h/p/a.jpg'))->toBe('h/p/a.jpg');
});

test('collapses double slashes in the path before signing', function () {
    $relay = app(ImageRelay::class);
    $url = $relay->url('https://static-cdn.jtvnw.net/cf_vods/x//thumb/t-320x180.jpg');

    expect($url)->toEndWith('/static-cdn.jtvnw.net/cf_vods/x/thumb/t-320x180.jpg')
        ->and($url)->toBe($relay->url('https://static-cdn.jtvnw.net/cf_vods/x/thumb/t-320x180.jpg'))
        ->and($relay->unwrap($url))->toBe('https://static-cdn.jtvnw.net/cf_vods/x/thumb/t-320x180.jpg');
});

test('relays a channel panel image', function () {
    $relay = app(ImageRelay::class);
    $original = 'https://panels.twitch.tv/panel-207813352-image-8eb3a80c-a98d-4ef4-8fa8-995811fccb6e';
    $url = $relay->url($original);

    expect($url)->toMatch('#^/relay/img/[A-Za-z0-9_-]{22}/panels\.twitch\.tv/panel-207813352-image-8eb3a80c-a98d-4ef4-8fa8-995811fccb6e$#')
        ->and($relay->unwrap($url))->toBe($original);
});
