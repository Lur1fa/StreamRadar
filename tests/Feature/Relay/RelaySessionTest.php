<?php

use App\Models\User;
use App\Services\Relay\RelaySession;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;

function relayRequest(): Request
{
    $request = Request::create('/');
    $request->setLaravelSession(app('session.store'));

    return $request;
}

test('the relay token is stable within a session and changes after logout', function () {
    $this->actingAs(User::factory()->create());
    $service = app(RelaySession::class);
    $request = relayRequest();

    $first = $service->token($request);
    expect($first)->toMatch('/^[0-9a-f]{32}$/')
        ->and($service->token($request))->toBe($first);

    $request->session()->invalidate();

    expect($service->token($request))->not->toBe($first);
});

test('the cookie is scoped to the relay and readable by nginx', function () {
    config(['session.secure' => true, 'session.lifetime' => 120]);
    $cookie = app(RelaySession::class)->cookie('abc');

    expect($cookie->getName())->toBe('sr_relay')
        ->and($cookie->getValue())->toBe('abc')
        ->and($cookie->getPath())->toBe('/relay/')
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->isSecure())->toBeTrue();
});

test('the cookie lives at least as long as the VOD and clip links', function () {
    config(['session.lifetime' => 120, 'relay.vod_ttl' => 21600]);

    expect(app(RelaySession::class)->cookie('abc')->getExpiresTime())->toBeGreaterThanOrEqual(time() + 21600 - 5);

    config(['session.lifetime' => 600]);

    expect(app(RelaySession::class)->cookie('abc')->getExpiresTime())->toBeGreaterThanOrEqual(time() + 36000 - 5);
});

test('logout clears the relay cookie with the attributes it was set with', function () {
    config(['session.secure' => true]);
    $this->actingAs(User::factory()->create());

    $cookie = $this->post('/logout')->getCookie('sr_relay', false);
    $set = app(RelaySession::class)->cookie('abc');

    expect($cookie)->not->toBeNull()
        ->and($cookie->getValue())->toBe('')
        ->and($cookie->getExpiresTime())->toBeLessThan(time())
        ->and($cookie->getPath())->toBe($set->getPath())
        ->and($cookie->isSecure())->toBe($set->isSecure())
        ->and($cookie->isHttpOnly())->toBe($set->isHttpOnly())
        ->and($cookie->getSameSite())->toBe($set->getSameSite());
});

test('the relay cookie is not encrypted', function () {
    expect(app(EncryptCookies::class)->isDisabled('sr_relay'))->toBeTrue();
});
