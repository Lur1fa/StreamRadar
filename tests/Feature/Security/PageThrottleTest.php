<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Support\Facades\Route;

// Each of these pages asks Twitch when it loads, like the JSON endpoints behind them.
test('pages that call Twitch carry the browse limiter', function (string $name) {
    expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:browse');
})->with(['browse.index', 'category.show', 'channel.show', 'video.show', 'clip.show']);

// Saving these asks Twitch right away.
test('changes that call Twitch carry the follow limiter', function (string $name) {
    expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:follow');
})->with(['tracking.store-category', 'tracking.update-category', 'tracking.store-channel', 'alerts.store', 'alerts.update']);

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

    $this->from('/following')->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->get('/__limited')
        ->assertRedirect('/following')
        ->assertSessionHas('error', 'Too many requests, try again in a minute.')
        ->assertHeader('Content-Security-Policy');
});

test('a rate-limited plain request keeps the 429 and the CSP header', function () {
    $this->actingAs(User::factory()->create());
    Route::middleware(['web', 'auth'])->get('/__limited', fn () => abort(429));

    $this->get('/__limited')->assertStatus(429)->assertHeader('Content-Security-Policy');
});

test('a rate-limited reload or hop between throttled pages goes to the dashboard, not back into the limiter', function (string $uri, string $referer) {
    $this->actingAs(User::factory()->create());
    Route::middleware(['web', 'auth'])->get('/__limited', fn () => abort(429));

    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'Referer' => url($referer)])
        ->get($uri)
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('error', 'Too many requests, try again in a minute.')
        ->assertHeader('Content-Security-Policy');
})->with([
    'same page' => ['/__limited', '/__limited'],
    'another throttled page' => ['/__limited', '/channel/someone'],
    'browse' => ['/__limited', '/browse'],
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
