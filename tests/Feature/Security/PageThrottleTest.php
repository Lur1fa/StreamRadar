<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/** @return array<string, list<string>> route name (or address) => its middleware, for the signed-in routes with one of these methods */
function signedInRoutes(string ...$methods): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => array_intersect($methods, $route->methods()) !== [] && in_array('auth', $route->gatherMiddleware(), true))
        ->mapWithKeys(fn ($route) => [$route->getName() ?? $route->uri() => $route->gatherMiddleware()])
        ->all();
}

/** Names of the routes without any limiter. */
function unlimited(array $routes): array
{
    $names = array_keys(array_filter($routes, fn (array $middleware) => preg_grep('/^throttle:/', $middleware) === []));
    sort($names);

    return $names;
}

// A new route belongs in these lists only if it never asks Twitch; otherwise it needs a limiter.
test('the pages without a limiter are the ones that never ask Twitch', function () {
    expect(unlimited(signedInRoutes('GET')))->toBe([
        'account.show', 'alerts.index', 'blacklist.index', 'broadcasting/auth',
        'channel.search', 'dashboard', 'following.all', 'following.categories',
        'history.index', 'settings.export', 'settings.index', 'sync.status',
        'tracking.index', 'users.index',
    ]);
});

test('the changes without a limiter are the ones that never ask Twitch', function () {
    expect(unlimited(signedInRoutes('POST', 'PUT', 'DELETE')))->toBe([
        'alert-presets.apply', 'alert-presets.destroy', 'alert-presets.store', 'alert-presets.update',
        'alerts.destroy', 'alerts.duplicate', 'broadcasting/auth', 'destinations.destroy',
        'destinations.store', 'destinations.update', 'history.clear', 'logout',
        'tracking.destroy-category', 'tracking.destroy-channel', 'tracking.destroy-channel-by-login', 'users.destroy',
        'users.sso', 'users.store', 'users.update', 'video.forget-position',
    ]);
});

test('guessing the current password on the account page is limited', function () {
    $this->actingAs(User::factory()->create());
    $guess = fn () => $this->put('/account/password', ['current_password' => 'wrong', 'password' => 'a-brand-new-passphrase-99', 'password_confirmation' => 'a-brand-new-passphrase-99']);

    foreach (range(1, 6) as $i) {
        $guess()->assertSessionHasErrors('current_password');
    }
    $guess()->assertStatus(429);

    // Per account, so nobody else is held up.
    $this->actingAs(User::factory()->create());
    $guess()->assertSessionHasErrors('current_password');
});

test('a rate-limited page visit sends the person back with a message, not an error page', function () {
    $this->actingAs(User::factory()->create());
    Route::middleware(['web', 'auth'])->get('/__limited', fn () => abort(429))->name('limited');

    $this->from('/history')->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->get('/__limited')
        ->assertRedirect('/history')
        ->assertSessionHas('error', 'Too many requests, try again in a minute.')
        ->assertHeader('Content-Security-Policy');
});

test('a rate-limited plain request keeps the 429 and the CSP header', function () {
    $this->actingAs(User::factory()->create());
    Route::middleware(['web', 'auth'])->get('/__limited', fn () => abort(429));

    $this->get('/__limited')->assertStatus(429)->assertHeader('Content-Security-Policy');
});

test('a rate-limited reload or hop between throttled pages goes to a page without a limiter, not back into the limiter', function (string $uri, string $referer) {
    $this->actingAs(User::factory()->create());
    Route::middleware(['web', 'auth'])->get('/__limited', fn () => abort(429));

    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'Referer' => url($referer)])
        ->get($uri)
        ->assertRedirect(route('following.categories'))
        ->assertSessionHas('error', 'Too many requests, try again in a minute.')
        ->assertHeader('Content-Security-Policy');
})->with([
    'same page' => ['/__limited', '/__limited'],
    'another throttled page' => ['/__limited', '/channel/someone'],
    'browse' => ['/__limited', '/browse'],
    'the start page' => ['/__limited', '/following'],
    'videos' => ['/__limited', '/following/videos'],
]);

test('a rate-limited form submission goes back to its page with a message', function () {
    $this->actingAs(User::factory()->create());
    Route::middleware(['web', 'auth'])->post('/__limited', fn () => abort(429));

    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'Referer' => url('/category/just-chatting?view=matches')])
        ->post('/__limited')
        ->assertRedirect(url('/category/just-chatting?view=matches'))
        ->assertSessionHas('error', 'Too many requests, try again in a minute.')
        ->assertHeader('Content-Security-Policy');
});
