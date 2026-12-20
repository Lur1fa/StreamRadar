<?php

use App\Models\User;
use App\Support\DerivedSecret;

beforeEach(function () {
    // phpunit.xml boots the app with the null driver, which is where routes/channels.php registered.
    config(['broadcasting.default' => 'reverb']);
    require base_path('routes/channels.php');
});

function authBody(string $channel): array
{
    return ['channel_name' => $channel, 'socket_id' => '1234.5678'];
}

test('a signed-in user can authorise a chat channel', function () {
    $this->actingAs(User::factory()->create())
        ->post('/broadcasting/auth', authBody('private-chat.twitch'))
        ->assertOk()
        ->assertJsonStructure(['auth']);
});

test('an invalid login is refused', function () {
    $this->actingAs(User::factory()->create())
        ->post('/broadcasting/auth', authBody('private-chat.a-b'))
        ->assertForbidden();
});

test('a guest is refused', function () {
    $status = $this->post('/broadcasting/auth', authBody('private-chat.twitch'))->getStatusCode();
    expect($status)->toBeIn([302, 401, 403]);
});

test('realtime key is shared with signed-in users only', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get('/following')->assertInertia(fn ($p) => $p->where('realtime.key', config('reverb.apps.apps.0.key')));
});

test('reverb credentials are derived from APP_KEY', function () {
    expect(config('reverb.apps.apps.0.app_id'))->toBe(DerivedSecret::fromAppKey('reverb-app-id', 12))
        ->and(config('reverb.apps.apps.0.key'))->toHaveLength(20)
        ->and(config('reverb.apps.apps.0.secret'))->toHaveLength(40)
        ->and(config('broadcasting.connections.reverb.key'))->toBe(config('reverb.apps.apps.0.key'));
});
