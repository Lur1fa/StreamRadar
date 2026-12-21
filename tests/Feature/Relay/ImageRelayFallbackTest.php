<?php

use App\Services\Relay\ImageRelay;
use App\Services\Relay\RelaySigner;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => config(['relay.secret' => 'test-secret']));

test('serves a relayed image after the browser fills in the size', function () {
    Http::fake(['static-cdn.jtvnw.net/*' => Http::response('img', 200, ['Content-Type' => 'image/jpeg'])]);
    $url = str_replace(['{width}', '{height}'], ['80', '107'], app(ImageRelay::class)->url('https://static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg'));

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('Cache-Control', 'max-age=86400, public');

    Http::assertSent(fn ($r) => $r->url() === 'https://static-cdn.jtvnw.net/ttv-boxart/33214-80x107.jpg'
        && ! $r->hasHeader('Cookie') && ! $r->hasHeader('Referer') && $r->header('User-Agent') === [config('relay.user_agent')]);
});

test('rejects a tampered image signature', function () {
    Http::fake();
    $this->get('/relay/img/AAAAAAAAAAAAAAAAAAAAAA/static-cdn.jtvnw.net/ttv-boxart/33214-80x107.jpg')->assertForbidden();
    Http::assertNothingSent();
});

test('404s a host outside the allowlist (route constraint)', function () {
    Http::fake();
    $sig = app(RelaySigner::class)->sign('evil.example/a.jpg');
    $this->get("/relay/img/{$sig}/evil.example/a.jpg")->assertNotFound();
    Http::assertNothingSent();
});

test('passes an upstream error status through with an empty body', function () {
    Http::fake(['*' => Http::response('nope', 404)]);
    $url = app(ImageRelay::class)->url('https://cdn.7tv.app/emote/abc/1x.webp');

    $this->get($url)->assertNotFound()->assertContent('');
});

test('serves a relayed channel panel image', function () {
    Http::fake(['panels.twitch.tv/*' => Http::response('img', 200, ['Content-Type' => 'image/png'])]);
    $url = app(ImageRelay::class)->url('https://panels.twitch.tv/panel-207813352-image-8eb3a80c');

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');

    Http::assertSent(fn ($r) => $r->url() === 'https://panels.twitch.tv/panel-207813352-image-8eb3a80c');
});
