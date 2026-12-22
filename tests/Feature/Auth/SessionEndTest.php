<?php

use App\Models\User;
use App\Services\Auth\SessionLogin;
use Illuminate\Support\Facades\DB;

function signIn(User $user): void
{
    test()->post('/login', ['email' => $user->email, 'password' => 'correct horse battery staple'])->assertRedirect('/');
    test()->get('/following/channels')->assertOk();
}

test('a disabled account is signed out on its next request, wherever sessions are stored', function () {
    $user = User::factory()->create();
    signIn($user);

    // Straight in the database: the Users page would also delete database sessions.
    DB::table('users')->where('id', $user->id)->update(['disabled_at' => now()]);
    auth()->forgetGuards();

    $this->get('/following/channels')->assertRedirect(route('login'))->assertCookieExpired('sr_relay');
    expect(auth()->check())->toBeFalse()->and(session()->has('auth.provider'))->toBeFalse();
});

test('a background request of a disabled account gets a 401', function () {
    $this->actingAs(User::factory()->disabled()->create());

    $this->getJson('/sync/status')->assertUnauthorized();
});

test('a session ends after the maximum age, however active it is', function () {
    config(['security.session_max_days' => 2, 'session.lifetime' => 60 * 24 * 365]);
    signIn(User::factory()->create());

    $this->travel(47)->hours();
    $this->get('/following/channels')->assertOk();

    $this->travel(2)->hours();
    $this->get('/following/channels')->assertRedirect(route('login'));
});

test('0 days means no maximum age', function () {
    config(['security.session_max_days' => 0, 'session.lifetime' => 60 * 24 * 365]);
    signIn(User::factory()->create());

    $this->travel(200)->days();
    $this->get('/following/channels')->assertOk();
});

test('a session from before the maximum age existed starts counting now', function () {
    $this->freezeTime();
    config(['security.session_max_days' => 2]);
    signIn(User::factory()->create());
    session()->forget(SessionLogin::STARTED_AT);
    session()->save();

    $this->get('/following/channels')->assertOk();

    expect(session(SessionLogin::STARTED_AT))->toBe(now()->timestamp);
});
