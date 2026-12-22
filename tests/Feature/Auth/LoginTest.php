<?php

use App\Models\User;
use Illuminate\Support\ViewErrorBag;

/** Read the first "email" validation message out of the session in any shape. */
function loginEmailError(): string
{
    $errors = app('session.store')->get('errors');

    if ($errors instanceof ViewErrorBag) {
        return (string) $errors->getBag('default')->first('email');
    }
    if (is_object($errors) && method_exists($errors, 'first')) {
        return (string) $errors->first('email');
    }
    if (is_array($errors)) {
        return (string) ($errors['email'][0] ?? ($errors['default']['email'][0] ?? ''));
    }

    return '';
}

test('GET /login renders the login page', function () {
    User::factory()->admin()->create();

    $this->get('/login')->assertStatus(200)
        ->assertInertia(fn ($page) => $page->component('Login')->where('localLogin', true));
});

test('valid credentials sign the user in', function () {
    $user = User::factory()->create(['email' => 'user@example.com']);

    $this->post('/login', ['email' => 'user@example.com', 'password' => 'correct horse battery staple'])
        ->assertRedirect('/');

    expect(auth()->id())->toBe($user->id);
    expect($user->fresh()->last_login_at)->not->toBeNull();
});

test('invalid password is rejected without signing in', function () {
    User::factory()->create(['email' => 'user@example.com']);

    $this->post('/login', ['email' => 'user@example.com', 'password' => 'wrong-password-xyz'])
        ->assertSessionHasErrors('email');

    expect(auth()->check())->toBeFalse();
});

test('an empty or weak password no longer grants access', function () {
    // The legacy middleware let any non-empty value through once credentials existed.
    User::factory()->create(['email' => 'user@example.com']);

    $this->post('/login', ['email' => 'user@example.com', 'password' => 'x'])->assertSessionHasErrors('email');
    expect(auth()->check())->toBeFalse();
});

test('error message does not reveal whether the account exists', function () {
    User::factory()->create(['email' => 'real@example.com']);

    $unknown = $this->post('/login', ['email' => 'ghost@example.com', 'password' => 'whatever-123'])
        ->assertSessionHasErrors('email');
    $unknownMsg = session('errors')->get('email');
    session()->forget('errors');

    $wrong = $this->post('/login', ['email' => 'real@example.com', 'password' => 'whatever-123'])
        ->assertSessionHasErrors('email');
    $wrongMsg = session('errors')->get('email');

    expect($unknownMsg)->toBe($wrongMsg);
});

test('disabled accounts cannot sign in', function () {
    User::factory()->disabled()->create(['email' => 'off@example.com']);

    $this->post('/login', ['email' => 'off@example.com', 'password' => 'correct horse battery staple'])
        ->assertSessionHasErrors('email');
    expect(auth()->check())->toBeFalse();
});

test('an SSO-only account cannot sign in with a password', function () {
    User::factory()->sso()->create(['email' => 'sso@example.com']);

    $this->post('/login', ['email' => 'sso@example.com', 'password' => 'correct horse battery staple'])
        ->assertSessionHasErrors('email');
    expect(auth()->check())->toBeFalse();
});

test('repeated failures lock the account temporarily', function () {
    config(['security.login.lockout_threshold' => 3, 'security.login.ip_max_attempts' => 50]);
    User::factory()->create(['email' => 'target@example.com']);

    for ($i = 0; $i < 3; $i++) {
        $this->post('/login', ['email' => 'target@example.com', 'password' => 'nope-'.$i]);
    }

    // Even the correct password is now refused with a throttling message.
    $response = $this->post('/login', ['email' => 'target@example.com', 'password' => 'correct horse battery staple']);
    $response->assertSessionHasErrors('email');
    expect(loginEmailError())->toContain('Too many sign-in attempts');
    expect(auth()->check())->toBeFalse();
});

/** Fail to sign in to one account $times times from one address. */
function failLogins(string $email, string $ip, int $times): void
{
    for ($i = 0; $i < $times; $i++) {
        test()->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => $email, 'password' => 'nope-'.$i]);
    }
}

function loginFrom(string $email, string $ip): bool
{
    test()->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => $email, 'password' => 'correct horse battery staple']);

    return auth()->check();
}

test('failures from one address do not lock the account for another', function () {
    config(['security.login.lockout_threshold' => 3]);
    User::factory()->create(['email' => 'target@example.com']);

    failLogins('target@example.com', '198.51.100.1', 5);

    expect(loginFrom('target@example.com', '198.51.100.1'))->toBeFalse()
        ->and(loginFrom('target@example.com', '198.51.100.2'))->toBeTrue();
});

test('IPv6 addresses of one network share their failures', function () {
    config(['security.login.lockout_threshold' => 3]);
    User::factory()->create(['email' => 'target@example.com']);

    foreach (['2001:db8:1:1::1', '2001:db8:1:1::2', '2001:db8:1:1::3'] as $ip) {
        failLogins('target@example.com', $ip, 1);
    }

    expect(loginFrom('target@example.com', '2001:db8:1:1::4'))->toBeFalse()
        ->and(loginFrom('target@example.com', '2001:db8:1:2::1'))->toBeTrue();
});

test('failures from many addresses together lock the account', function () {
    config(['security.login.lockout_threshold' => 3, 'security.login.account_lockout_threshold' => 6]);
    User::factory()->create(['email' => 'target@example.com']);

    foreach ([1, 2, 3] as $host) {
        failLogins('target@example.com', "198.51.100.{$host}", 2);
    }

    expect(loginFrom('target@example.com', '198.51.100.9'))->toBeFalse();
});

test('setting a new password ends the lockout', function (Closure $setPassword) {
    config(['security.login.lockout_threshold' => 3, 'security.login.account_lockout_threshold' => 6]);
    $user = User::factory()->create(['email' => 'target@example.com']);
    failLogins('target@example.com', '198.51.100.1', 3);
    failLogins('target@example.com', '198.51.100.2', 3);

    $setPassword($user);
    auth()->logout();

    expect(loginFrom('target@example.com', '198.51.100.1'))->toBeTrue();
})->with([
    'user:password' => [fn (User $user) => test()->artisan('user:password', ['email' => $user->email, '--password' => 'correct horse battery staple'])->assertSuccessful()],
    'the Users page' => [fn (User $user) => test()->actingAs(User::factory()->admin()->create())->put("/users/{$user->id}", ['password' => 'correct horse battery staple'])->assertSessionHas('success')],
]);

test('a per-IP cap blocks a spray across many accounts', function () {
    config(['security.login.ip_max_attempts' => 5, 'security.login.ip_decay_seconds' => 900, 'security.login.lockout_threshold' => 99]);

    for ($i = 0; $i < 5; $i++) {
        $this->post('/login', ['email' => "u{$i}@example.com", 'password' => 'nope']);
    }

    $response = $this->post('/login', ['email' => 'fresh@example.com', 'password' => 'nope']);
    $response->assertSessionHasErrors('email');
    expect(loginEmailError())->toContain('Too many sign-in attempts');
});

test('logout ends the session', function () {
    $this->actingAs(User::factory()->create());

    $this->post('/logout')->assertRedirect('/login');
    expect(auth()->check())->toBeFalse();
});

test('logout from the app answers with a full page navigation', function () {
    $this->actingAs(User::factory()->create());

    // The sign-out button is an Inertia (XHR) request. A plain redirect would
    // be followed inside the XHR, which breaks for cross-origin targets.
    $this->post('/logout', [], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', route('login'));
    expect(auth()->check())->toBeFalse();
});

test('local login can be disabled entirely', function () {
    config(['security.local_login' => false]);
    User::factory()->create(['email' => 'user@example.com']);

    $this->post('/login', ['email' => 'user@example.com', 'password' => 'correct horse battery staple'])
        ->assertNotFound();
});
