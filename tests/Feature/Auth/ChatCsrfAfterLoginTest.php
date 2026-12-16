<?php

use App\Models\User;

/**
 * Login is an Inertia XHR: the session (and its CSRF token) is regenerated
 * without a page reload, so the <meta> token goes stale. The client reads the
 * fresh token from the XSRF-TOKEN cookie instead.
 */
function chatCsrfCookies($response): array
{
    $session = $response->getCookie(config('session.cookie'), false);
    $xsrf = $response->getCookie('XSRF-TOKEN', false);
    expect($session)->not->toBeNull()->and($xsrf)->not->toBeNull();

    return [config('session.cookie') => $session->getValue(), 'XSRF-TOKEN' => $xsrf->getValue()];
}

test('presence accepts the fresh XSRF cookie after login, without Sec-Fetch-Site', function () {
    User::factory()->create(['email' => 'user@example.com']);

    // The test kernel skips CSRF only in the "testing" environment.
    app()['env'] = 'local';

    $page = $this->call('GET', '/login');
    $before = chatCsrfCookies($page);

    $login = $this->call('POST', '/login', ['email' => 'user@example.com', 'password' => 'correct horse battery staple'], $before, [], [
        'HTTP_X_XSRF_TOKEN' => $before['XSRF-TOKEN'],
    ]);
    $login->assertRedirect('/');
    $after = chatCsrfCookies($login);
    expect($after['XSRF-TOKEN'])->not->toBe($before['XSRF-TOKEN']);

    $this->call('POST', '/chat/tumblurr/presence', [], $after, [], [
        'HTTP_X_XSRF_TOKEN' => $after['XSRF-TOKEN'],
        'HTTP_ACCEPT' => 'application/json',
    ])->assertNoContent();

    $this->call('POST', '/chat/tumblurr/presence', [], $after, [], ['HTTP_ACCEPT' => 'application/json'])
        ->assertStatus(419);
});
