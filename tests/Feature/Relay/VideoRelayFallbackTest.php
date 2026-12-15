<?php

use App\Services\Relay\VideoRelay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['relay.secret' => 'test-secret']);
    $this->travelTo(CarbonImmutable::createFromTimestamp(1797364980));
});

function videoChunkUrl(int $expires = 1797364980 + 600, string $token = 'tok123'): string
{
    return app(VideoRelay::class)->chunkUrl('https://abc.hls.ttvnw.net/v1/segment/X.ts?dna=Y&b=1', $token, $expires);
}

test('no cookie is forbidden', function () {
    Http::fake();
    $this->get(videoChunkUrl())->assertForbidden();
    Http::assertNothingSent();
});

test('a cookie of another session is forbidden', function () {
    Http::fake();
    $this->withUnencryptedCookie('sr_relay', 'other')->get(videoChunkUrl())->assertForbidden();
    Http::assertNothingSent();
});

test('a tampered query is forbidden', function () {
    Http::fake();
    $this->withUnencryptedCookie('sr_relay', 'tok123')->get(str_replace('dna=Y', 'dna=Z', videoChunkUrl()))->assertForbidden();
    Http::assertNothingSent();
});

test('expired is gone', function () {
    Http::fake();
    $this->withUnencryptedCookie('sr_relay', 'tok123')->get(videoChunkUrl(1797364979))->assertStatus(410);
    Http::assertNothingSent();
});

test('valid streams the chunk with only the user agent sent upstream', function () {
    Http::fake(['*abc.hls.ttvnw.net/*' => Http::response('video-bytes', 200, ['Content-Type' => 'video/mp2t', 'Set-Cookie' => 'x=y'])]);

    $response = $this->withUnencryptedCookie('sr_relay', 'tok123')
        ->withHeaders(['Referer' => 'http://localhost/channel/x', 'X-Forwarded-For' => '198.51.100.7'])
        ->get(videoChunkUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'video/mp2t');

    expect($response->streamedContent())->toBe('video-bytes')
        ->and(array_map(fn ($c) => $c->getName(), $response->headers->getCookies()))->not->toContain('x')
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=60')
        ->and($response->headers->get('Cache-Control'))->toContain('private');

    Http::assertSent(fn (ClientRequest $r) => $r->url() === 'https://abc.hls.ttvnw.net/v1/segment/X.ts?dna=Y&b=1'
        && ! $r->hasHeader('Cookie') && ! $r->hasHeader('Referer') && ! $r->hasHeader('X-Forwarded-For')
        && $r->header('User-Agent') === [config('relay.user_agent')]);
});

test('passes an upstream error status through with an empty body', function () {
    Http::fake(['*' => Http::response('nope', 404)]);
    $this->withUnencryptedCookie('sr_relay', 'tok123')->get(videoChunkUrl())->assertNotFound()->assertContent('');
});

test('does not follow upstream redirects', function () {
    Http::fake([
        '*abc.hls.ttvnw.net/*' => Http::response('', 302, ['Location' => 'https://evil.example/x']),
        '*' => Http::response('evil', 200),
    ]);

    $this->withUnencryptedCookie('sr_relay', 'tok123')->get(videoChunkUrl())->assertStatus(502);
    Http::assertSentCount(1);
});

test('a connection failure is a bad gateway', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $this->withUnencryptedCookie('sr_relay', 'tok123')->get(videoChunkUrl())->assertStatus(502);
});

test('404s a host outside the Twitch video domain (route constraint)', function () {
    Http::fake();
    $this->withUnencryptedCookie('sr_relay', 'tok123')
        ->get('/relay/v/AAAAAAAAAAAAAAAAAAAAAA/1797365580/evil.example/x.ts')
        ->assertNotFound();
    Http::assertNothingSent();
});
