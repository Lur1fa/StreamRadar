<?php

use App\Models\BlacklistRule;
use App\Models\TrackedChannel;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function usersFixture(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/users_by_login.json')), true);
}

beforeEach(fn () => Cache::flush());

test('splits live and offline channels', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch', 'profile_image_url' => 'https://static-cdn.jtvnw.net/jtv_user_pictures/x-300x300.png']);
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'user_name' => 'Tumblurr']);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $response = $this->get('/following')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Following')
            ->where('unavailable', false)
            ->has('live', 1)
            ->where('live.0.login', 'tumblurr')
            ->where('live.0.viewers', 39676)
            ->has('offline', 1)
            ->where('offline.0.login', 'twitch')
            ->where('offline.0.display_name', 'Twitch'));

    expect($response->inertiaProps('offline.0.profile_image_url'))->toStartWith('/relay/img/');
    expect($response->inertiaProps('live.0.profile_image_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('only this accounts active tracked channels', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch']);
    TrackedChannel::factory()->inactive()->create(['user_login' => 'inactive1']);
    TrackedChannel::factory()->create(['user_login' => 'someoneelse', 'owner_id' => User::factory()->create()->id]);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $this->get('/following')->assertInertia(fn ($page) => $page
        ->has('offline', 1)->where('offline.0.login', 'twitch'));

    Http::assertSent(fn ($r) => str_contains($r->body(), 'twitch')
        && ! str_contains($r->body(), 'inactive1') && ! str_contains($r->body(), 'someoneelse'));
});

test('no tracked channels sends no request', function () {
    Http::fake();

    $this->get('/following')->assertOk()
        ->assertInertia(fn ($page) => $page->where('live', [])->where('offline', [])->where('unavailable', false));
    Http::assertNothingSent();
});

test('caches twitch results for a minute', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch']);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $this->get('/following')->assertOk();
    $this->get('/following')->assertOk();

    Http::assertSentCount(1);
});

test('degrades when twitch is unavailable', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch']);
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'user_name' => 'Tumblurr']);
    Http::fake(['gql.twitch.tv/*' => Http::response('boom', 500)]);

    $this->get('/following')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('unavailable', true)
            ->where('live', [])
            ->has('offline', 2));
});

test('guests are redirected', function () {
    auth()->logout();

    $this->get('/following')->assertRedirect('/login');
});

test('blacklisted tracked channels still appear', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch']);
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'user_name' => 'Tumblurr']);
    BlacklistRule::factory()->channel('tumblurr')->create();
    BlacklistRule::factory()->channel('twitch')->create();
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $this->get('/following')->assertOk()
        ->assertInertia(fn ($page) => $page->has('live', 1)->has('offline', 1));
});

test('old urls redirect', function () {
    $this->get('/')->assertRedirect('/following');
    $this->get('/tracking')->assertRedirect('/following/categories');
    $this->get('/tracking?tab=channels')->assertRedirect('/following/channels');
    $this->get('/tracking?tab=categories')->assertRedirect('/following/categories');
});

test('signing in lands on following', function () {
    auth()->logout();
    User::factory()->create(['email' => 'landing@example.com']);

    Http::fake();

    $this->followingRedirects()
        ->post('/login', ['email' => 'landing@example.com', 'password' => 'correct horse battery staple'])
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Following')->where('tab', 'live')->url('/following'));
});

test('empty account sees empty states', function () {
    Http::fake();

    $this->get('/following')->assertOk()
        ->assertInertia(fn ($page) => $page->component('Following')->where('tab', 'live')->where('live', [])->where('offline', []));
    $this->get('/following/channels')->assertOk()
        ->assertInertia(fn ($page) => $page->component('Following')->where('tab', 'channels')->where('channels', []));
    $this->get('/following/categories')->assertOk();
    $this->get('/following/categories/all')->assertOk();
    Http::assertNothingSent();
});

test('channels tab lists followed channels with live state', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch', 'profile_image_url' => 'https://static-cdn.jtvnw.net/jtv_user_pictures/x-300x300.png']);
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'user_name' => 'Tumblurr']);
    TrackedChannel::factory()->inactive()->create(['user_login' => 'paused1', 'user_name' => 'Paused1']);
    TrackedChannel::factory()->create(['user_login' => 'someoneelse', 'owner_id' => User::factory()->create()->id]);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $response = $this->get('/following/channels')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Following')
            ->where('tab', 'channels')
            ->where('unavailable', false)
            ->has('channels', 3)
            ->where('channels.0.login', 'paused1')
            ->where('channels.0.is_live', false)
            ->where('channels.0.is_active', false)
            ->where('channels.1.login', 'tumblurr')
            ->where('channels.1.is_live', true)
            ->where('channels.1.is_active', true)
            ->where('channels.2.login', 'twitch')
            ->where('channels.2.is_live', false));

    expect($response->inertiaProps('channels.2.profile_image_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('channels tab degrades when twitch is unavailable', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch']);
    Http::fake(['gql.twitch.tv/*' => Http::response('boom', 500)]);

    $this->get('/following/channels')->assertOk()
        ->assertInertia(fn ($page) => $page->where('unavailable', true)->has('channels', 1)->where('channels.0.is_live', false));
});

test('following pages redirect guests', function (string $url) {
    auth()->logout();

    $this->get($url)->assertRedirect('/login');
})->with(['/following', '/following/channels', '/following/categories', '/following/categories/all', '/', '/tracking']);

test('flash messages survive the redirects from old urls', function () {
    Http::fake();

    foreach (['/' => '/following', '/tracking' => '/following/categories'] as $from => $to) {
        $this->withSession(['success' => 'Hello there'])->get($from)->assertRedirect($to)->assertSessionHas('success', 'Hello there');
    }

    $this->withSession(['success' => 'Hello there'])->followingRedirects()->get('/')
        ->assertInertia(fn ($page) => $page->component('Following')->where('flash.success', 'Hello there'));
});

test('following a channel with an over-long login returns a validation error', function () {
    $this->from('/following/channels')->post('/tracking/channels', ['user_login' => str_repeat('a', 300)])
        ->assertRedirect('/following/channels')->assertSessionHasErrors('user_login');
});
