<?php

use App\Models\Setting;
use App\Services\ConfigImportService;
use App\Services\Twitch\GqlClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

test('the upgrade deletes stored Twitch API keys', function () {
    $migration = require database_path('migrations/2026_12_16_000001_remove_twitch_api_credentials.php');
    $now = now();
    DB::table('settings')->insert([
        ['key' => 'twitch_client_id', 'value' => 'abc', 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'twitch_client_secret', 'value' => 'enc', 'created_at' => $now, 'updated_at' => $now],
        ['key' => 'smtp_host', 'value' => 'smtp.example.com', 'created_at' => $now, 'updated_at' => $now],
    ]);

    $migration->up();

    expect(DB::table('settings')->pluck('key')->all())->toBe(['smtp_host']);
});

test('importing an old backup with Twitch keys succeeds and stores neither', function () {
    app(ConfigImportService::class)->import(['settings' => [
        'twitch_client_id' => 'abc',
        'twitch_client_secret' => 'def',
        'sync_frequency_minutes' => 9,
    ]], auth()->user());

    expect(Setting::get('twitch_client_id'))->toBeNull()
        ->and(Setting::get('twitch_client_secret'))->toBeNull()
        ->and(Setting::get('sync_frequency_minutes'))->toBe('9');
});

test('admins can override the client id and playback hash', function () {
    $id = str_repeat('a1', 15);
    $hash = str_repeat('0f', 32);

    $this->put('/settings', ['twitch_gql_client_id' => $id, 'twitch_playback_hash' => $hash])->assertSessionHasNoErrors();

    expect(Setting::get('twitch_gql_client_id'))->toBe($id)
        ->and(Setting::get('twitch_playback_hash'))->toBe($hash);
});

test('invalid overrides are rejected', function () {
    $this->from('/settings')->put('/settings', ['twitch_gql_client_id' => 'ABC', 'twitch_playback_hash' => 'xyz'])
        ->assertSessionHasErrors(['twitch_gql_client_id', 'twitch_playback_hash']);
});

test('the admin settings page shares the built-in defaults', function () {
    $this->get('/settings/admin')->assertInertia(fn ($page) => $page
        ->where('twitchDefaults.client_id', 'kimne78kx3ncx6brgo4mv6wki5h1ko')
        ->where('twitchDefaults.playback_hash', 'ed230aa1e33e07eebb8928504583da78a5173989fadfb1ac94be06a04f3cdbe9'));
});

test('non-admins cannot change the Twitch connection', function () {
    $this->actingAs(regularUser())
        ->put('/settings', ['twitch_gql_client_id' => str_repeat('a1', 15)])
        ->assertSessionHasNoErrors();

    expect(Setting::get('twitch_gql_client_id'))->toBeNull();
});

test('the test button reports each check', function () {
    $fixture = fn (string $name) => file_get_contents(base_path("tests/Fixtures/twitch/{$name}"));
    $token = json_decode($fixture('gql/playback_token.json'), true);
    Http::fake([
        'gql.twitch.tv/*' => Http::sequence()
            ->push(['data' => ['user' => ['id' => '12826']]])
            ->push($token)
            ->push(json_decode($fixture('gql/category_streams.json'), true))
            ->push($token),
        'usher.ttvnw.net/*' => Http::response($fixture('hls/master.m3u8')),
        '*.playlist.ttvnw.net/*' => Http::response($fixture('hls/media_live.m3u8')),
        '*.hls.ttvnw.net/*' => Http::response('chunk'),
    ]);

    $this->postJson('/settings/test-twitch')->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('checks.0.check', 'graphql')
        ->assertJsonPath('checks.1.check', 'playback_token')
        ->assertJsonPath('checks.2.check', 'playlist')
        ->assertJsonPath('checks.3.check', 'chunk');
});

test('a failed check makes the whole test fail', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->postJson('/settings/test-twitch')->assertOk()
        ->assertJsonPath('success', false)
        ->assertJsonPath('checks.0.ok', false);
});

test('the test button tries typed values without saving them', function () {
    Setting::set('twitch_gql_client_id', str_repeat('b2', 15));
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);
    $typed = str_repeat('a1', 15);

    $this->postJson('/settings/test-twitch', ['twitch_gql_client_id' => $typed])->assertOk();

    Http::assertSent(fn ($request) => $request->hasHeader('Client-Id', $typed));
    expect(Setting::get('twitch_gql_client_id'))->toBe(str_repeat('b2', 15));
});

test('an emptied field is tested as the built-in default', function () {
    Setting::set('twitch_gql_client_id', str_repeat('b2', 15));
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->postJson('/settings/test-twitch', ['twitch_gql_client_id' => ''])->assertOk();

    Http::assertSent(fn ($request) => $request->hasHeader('Client-Id', GqlClient::DEFAULT_CLIENT_ID));
});

test('the test button refuses values that could not be saved', function () {
    Http::fake();

    $this->postJson('/settings/test-twitch', ['twitch_gql_client_id' => 'ABC'])->assertJsonValidationErrors('twitch_gql_client_id');

    Http::assertNothingSent();
});
