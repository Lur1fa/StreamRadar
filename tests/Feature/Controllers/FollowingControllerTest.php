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
