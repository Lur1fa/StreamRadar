<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\Setting;
use App\Models\TagFilter;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\SyncService;
use App\Services\Twitch\TwitchHealthCheck;
use App\Services\Watch\PlayerTypes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

test('GET /settings returns 200 with settings', function () {
    $this->get('/settings')
        ->assertStatus(200)
        ->assertInertia(fn ($page) => $page
            ->component('Settings')
            ->has('settings')
        );
});

test('GET /settings has only the settings of the account, also for an administrator', function () {
    $this->get('/settings')->assertInertia(fn ($page) => $page
        ->has('settings.global_min_viewers')
        ->missing('settings.sync_frequency_minutes')
        ->missing('settings.smtp_host')
        ->missing('settings.smtp_password_set')
        ->missing('twitchDefaults')
        ->missing('webhookAllowedHosts'));
});

test('GET /settings/admin has only the settings all accounts share', function () {
    config(['security.webhook.allowed_hosts' => ['ntfy.internal']]);

    $this->get('/settings/admin')->assertOk()->assertInertia(fn ($page) => $page
        ->component('AdminSettings')
        ->has('settings.sync_frequency_minutes')
        ->has('settings.smtp_host')
        ->missing('settings.global_min_viewers')
        ->where('webhookAllowedHosts', ['ntfy.internal']));
});

test('saving from a settings tab comes back to that tab', function () {
    $this->from('/settings/admin')->put('/settings', ['sync_frequency_minutes' => 10])->assertRedirect('/settings/admin');
    $this->from('/settings')->put('/settings', ['global_min_viewers' => 5])->assertRedirect('/settings');

    expect(Setting::get('sync_frequency_minutes'))->toBe('10')
        ->and(getAccountSetting('global_min_viewers'))->toBe('5');
});

test('GET /settings/admin exposes only a mask and a flag for secrets', function () {
    Setting::set('smtp_password', 'my_super_secret_key_123');

    $this->get('/settings/admin')
        ->assertInertia(fn ($page) => $page
            ->where('settings.smtp_password_set', true)
            ->where('settings.smtp_password_masked', fn ($val) => str_ends_with($val, '_123') && ! str_contains($val, 'super'))
            ->missing('settings.smtp_password')
        );
});

test('PUT /settings saves settings', function () {
    $this->put('/settings', ['theme' => 'dark'])->assertRedirect();

    expect(getAccountSetting('theme'))->toBe('dark');
});

test('users can set their own history retention period', function () {
    $alice = regularUser();
    $bob = regularUser();

    $this->actingAs($alice)->put('/settings', ['history_retention_days' => 30])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(getAccountSetting('history_retention_days', '0', $alice))->toBe('30')
        ->and(getAccountSetting('history_retention_days', '0', $bob))->toBe('0');

    $this->from('/settings')->put('/settings', ['history_retention_days' => 14])
        ->assertSessionHasErrors('history_retention_days');
});

test('PUT /settings normalises booleans and validates numbers', function () {
    $this->put('/settings', ['auto_sync_enabled' => false, 'sync_frequency_minutes' => 15])->assertRedirect()->assertSessionHasNoErrors();

    expect(Setting::get('auto_sync_enabled'))->toBe('0')
        ->and(Setting::get('sync_frequency_minutes'))->toBe('15');

    $this->from('/settings')->put('/settings', ['sync_frequency_minutes' => 0])->assertSessionHasErrors('sync_frequency_minutes');
    $this->from('/settings')->put('/settings', ['theme' => 'neon'])->assertSessionHasErrors('theme');
    $this->from('/settings')->put('/settings', ['smtp_port' => 'abc'])->assertSessionHasErrors('smtp_port');
});

test('a short secret is masked completely', function (string $key, string $value, string $mask) {
    expect(Setting::maskValue($key, $value))->toBe($mask);
})->with([
    'short password' => ['smtp_password', 'hunter2-hunter2', '••••••••'],
    'long password' => ['smtp_password', 'hunter2-hunter2-', '••••••••er2-'],
    'short path' => ['webhook_url', 'https://hooks.example.com/abcd1234', 'https://hooks.example.com/••••'],
    'long path' => ['webhook_url', 'https://hooks.example.com/abcdefgh12345678', 'https://hooks.example.com/••••5678'],
]);

test('PUT /settings does not overwrite a secret with its mask or an empty value', function () {
    Setting::set('smtp_password', 'real_secret');

    $this->put('/settings', ['smtp_password' => '••••••••cret']);
    expect(Setting::get('smtp_password'))->toBe('real_secret');

    $this->put('/settings', ['smtp_password' => '']);
    expect(Setting::get('smtp_password'))->toBe('real_secret');

    $this->put('/settings', ['smtp_password' => 'new_secret_value']);
    expect(Setting::get('smtp_password'))->toBe('new_secret_value');
});

test('PUT /settings can explicitly clear a secret', function () {
    Setting::set('smtp_password', 'hunter2hunter2');

    $this->put('/settings', ['clear_secrets' => ['smtp_password']])->assertRedirect();

    expect(Setting::get('smtp_password'))->toBeNull();
});

test('PUT /settings ignores the alert destination keys of the old settings', function () {
    $this->put('/settings', ['mail_to' => 'old@example.com', 'webhook_url' => 'https://hooks.example.com/x'])->assertRedirect()->assertSessionHasNoErrors();

    expect(getAccountSetting('mail_to'))->toBeNull()
        ->and(getAccountSetting('webhook_url'))->toBeNull();
});

test('secrets are stored encrypted at rest', function () {
    Setting::set('smtp_password', 'hunter2hunter2');

    $raw = DB::table('settings')->where('key', 'smtp_password')->value('value');

    expect($raw)->not->toContain('hunter2')
        ->and(Setting::get('smtp_password'))->toBe('hunter2hunter2');
});

test('GET /settings/export returns JSON with data', function () {
    Category::factory()->create();
    TrackedChannel::factory()->create();
    BlacklistRule::factory()->create();
    setAccountSetting('theme', 'dark');

    $response = $this->get('/settings/export')->assertOk();
    $data = $response->json();

    expect($data)->toHaveKeys(['settings', 'categories', 'channels', 'blacklist', 'tag_filters', 'alerts', 'destinations'])
        ->and($data['settings']['theme'])->toBe('dark');
});

test('POST /settings/import imports from JSON file', function () {
    $exportData = [
        'settings' => ['theme' => 'light'],
        'categories' => [['twitch_id' => '123', 'name' => 'Test', 'is_active' => true, 'notifications_enabled' => true, 'use_global_filters' => true]],
        'channels' => [],
        'blacklist' => [],
    ];

    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode($exportData));

    $this->post('/settings/import', ['file' => $file])->assertRedirect()->assertSessionHas('success');

    expect(getAccountSetting('theme'))->toBe('light');
    $this->assertDatabaseHas('categories', ['twitch_id' => '123']);
});

test('POST /settings/import round-trips an export including alert templates', function () {
    $category = Category::factory()->create(['twitch_id' => '777']);
    AlertRule::factory()->create([
        'name' => 'Round trip',
        'category_id' => $category->id,
        'notification_template' => ['version' => 1, 'blocks' => [['type' => 'field', 'field' => 'title']]],
    ]);

    $export = $this->get('/settings/export')->json();
    AlertRule::query()->delete();

    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode($export));
    $this->post('/settings/import', ['file' => $file])->assertSessionHas('success');

    $rule = AlertRule::where('name', 'Round trip')->firstOrFail();
    expect($rule->category_id)->toBe($category->id)
        // A version 1 template comes back in the current format.
        ->and($rule->notification_template['version'])->toBe(2)
        ->and($rule->notification_template['message'][0]['field'])->toBe('title');
});

test('POST /settings/import names blocked entries as the Blocked page does', function (array $entries, string $summary) {
    $file = UploadedFile::fake()->createWithContent('config.json', json_encode(['blacklist' => $entries]));

    $this->post('/settings/import', ['file' => $file])
        ->assertSessionHas('success', "Configuration imported ({$summary}).");
})->with([
    [[['type' => 'keyword', 'value' => 'casino']], '1 blocked entry'],
    [[['type' => 'keyword', 'value' => 'casino'], ['type' => 'tag', 'value' => 'Slots']], '2 blocked entries'],
]);

test('POST /settings/import rejects invalid JSON', function () {
    $file = UploadedFile::fake()->createWithContent('bad.json', 'not json');

    $this->post('/settings/import', ['file' => $file])->assertRedirect()->assertSessionHas('error');
});

test('POST /settings/test-twitch runs the health check', function () {
    $this->mock(TwitchHealthCheck::class, function ($mock) {
        $mock->shouldReceive('run')->once()->andReturn([['check' => 'graphql', 'ok' => true, 'detail' => 'OK']]);
    });

    $this->postJson('/settings/test-twitch')->assertOk()->assertJson(['success' => true]);
});

test('PUT /settings saves default languages Twitch accepts', function () {
    $this->put('/settings', ['global_languages' => json_encode(['de', 'pl', 'asl'])])->assertRedirect()->assertSessionHasNoErrors();

    expect(json_decode(getAccountSetting('global_languages'), true))->toBe(['de', 'pl', 'asl']);
});

test('PUT /settings rejects default languages Twitch does not accept', function (string $value) {
    $this->from('/settings')->put('/settings', ['global_languages' => $value])->assertSessionHasErrors('global_languages');

    expect(getAccountSetting('global_languages'))->toBeNull();
})->with([
    'unknown code' => [json_encode(['de', 'xx'])],
    'not a code' => [json_encode(['german'])],
    'not a list of strings' => [json_encode([['de']])],
    'not a list' => [json_encode('de')],
]);

test('the rejection names the language codes Twitch does not accept', function () {
    $this->from('/settings')->put('/settings', ['global_languages' => json_encode(['en', 'english', 'pt-br'])])
        ->assertSessionHasErrors(['global_languages' => 'Twitch has no language "english", "pt-br". Use codes such as en or de.']);
});

test('an unknown stored language neither reaches the page nor blocks an unrelated save', function () {
    setAccountSetting('global_languages', json_encode(['en', 'xx']));

    $this->get('/settings')->assertInertia(fn ($page) => $page->where('settings.global_languages', json_encode(['en'])));

    // The page sends back what it was given.
    $this->put('/settings', ['global_languages' => json_encode(['en']), 'sync_frequency_minutes' => 30])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(Setting::get('sync_frequency_minutes'))->toEqual(30);
    expect(json_decode(getAccountSetting('global_languages'), true))->toBe(['en']);
});

test('an unrelated save without the language field leaves a stale stored value alone and succeeds', function () {
    setAccountSetting('global_languages', json_encode(['en', 'xx']));

    $this->put('/settings', ['sync_frequency_minutes' => 30])->assertRedirect()->assertSessionHasNoErrors();

    expect(Setting::get('sync_frequency_minutes'))->toEqual(30);
});

test('POST /settings/import drops unknown default languages with a warning', function () {
    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode([
        'settings' => ['global_languages' => json_encode(['de', 'xx', 'pl', 'yy'])],
    ]));

    $this->post('/settings/import', ['file' => $file])
        ->assertSessionHas('success', fn ($message) => str_contains($message, 'xx, yy'));

    expect(json_decode(getAccountSetting('global_languages'), true))->toBe(['de', 'pl']);
});

test('POST /settings/import lowercases the default languages it keeps', function () {
    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode([
        'settings' => ['global_languages' => json_encode(['DE', 'Pl'])],
    ]));

    $this->post('/settings/import', ['file' => $file]);

    expect(json_decode(getAccountSetting('global_languages'), true))->toBe(['de', 'pl']);
});

test('POST /settings/import keeps valid default languages without a warning', function () {
    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode([
        'settings' => ['global_languages' => json_encode(['de'])],
    ]));

    $this->post('/settings/import', ['file' => $file])
        ->assertSessionHas('success', fn ($message) => ! str_contains($message, 'language'));
});

test('sync status settings are never exported or imported', function () {
    $key = 'last_sync_error_'.testOwner()->id;
    Setting::set($key, json_encode(['status' => 'failed', 'message' => 'x', 'at' => now()->toIso8601String()]));

    $export = $this->get('/settings/export')->json();
    expect(array_keys($export['settings']))->not->toContain($key, 'last_sync_at');

    $export['settings'][$key] = 'tampered';
    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode($export));
    $this->post('/settings/import', ['file' => $file])->assertSessionMissing('success');
    expect(Setting::get($key))->not->toBe('tampered');
});

test('settings page lists tag filters', function () {
    $other = User::factory()->create();
    TagFilter::createFor(testOwner(), ['tag' => 'cozy', 'min_viewers' => 5]);
    TagFilter::createFor($other, ['tag' => 'not-mine']);
    Category::factory()->create(['tags' => ['cozy', 'retro']]);

    $this->get('/settings')->assertInertia(fn ($page) => $page
        ->has('tagFilters', 1)
        ->where('tagFilters.0.tag', 'cozy')
        ->where('tagFilters.0.min_viewers', 5)
        ->where('availableTags', ['cozy', 'retro']));
});

test('tag filter endpoints still work', function () {
    $this->post('/tracking/tag-filters', ['tag' => 'cozy', 'min_viewers' => 10])->assertSessionHasNoErrors();
    $filter = TagFilter::where('tag', 'cozy')->firstOrFail();
    expect($filter->min_viewers)->toBe(10);

    $this->put("/tracking/tag-filters/{$filter->id}", ['min_viewers' => 20])->assertSessionHasNoErrors();
    expect($filter->fresh()->min_viewers)->toBe(20);

    $this->delete("/tracking/tag-filters/{$filter->id}")->assertRedirect();
    $this->assertDatabaseMissing('tag_filters', ['id' => $filter->id]);
});

test('an invalid tag filter is rejected with errors on its fields', function () {
    $this->post('/tracking/tag-filters', ['tag' => '', 'min_viewers' => -1, 'min_avg_viewers' => 'many', 'languages' => 'en'])
        ->assertSessionHasErrors(['tag', 'min_viewers', 'min_avg_viewers', 'languages']);
    expect(TagFilter::count())->toBe(0);
});

test('an admin saves a player-type list', function () {
    $this->put('/settings', ['twitch_player_types' => ' Popout/Web , frontpage/web,'])->assertSessionHasNoErrors();

    expect(Setting::get('twitch_player_types'))->toBe('popout/web,frontpage/web');
});

test('the player-type list rejects bad entries', function (string $value) {
    $this->from('/settings')->put('/settings', ['twitch_player_types' => $value])
        ->assertSessionHasErrors('twitch_player_types');

    expect(Setting::get('twitch_player_types'))->toBeNull();
})->with([
    'no platform' => 'popout',
    'unknown platform' => 'popout/xbox',
    'duplicate' => 'popout/web,frontpage/web,popout/web',
    'eleven entries' => implode(',', array_map(fn ($c) => "{$c}/web", range('a', 'k'))),
]);

test('an empty player-type list means the default', function () {
    Setting::set('twitch_player_types', 'popout/web');

    $this->put('/settings', ['twitch_player_types' => ''])->assertSessionHasNoErrors();

    expect(Setting::get('twitch_player_types'))->toBeNull()
        ->and((new PlayerTypes)->list())->toBe(PlayerTypes::normalise(PlayerTypes::DEFAULT));
});

test('saving a changed list clears all skips', function () {
    $types = new PlayerTypes;
    $types->skip('a', 'popout/web', ad: true);
    expect($types->active('a'))->toBe('frontpage/web');

    $this->put('/settings', ['twitch_player_types' => 'popout/web,site/web'])->assertSessionHasNoErrors();

    expect($types->active('a'))->toBe('popout/web');
});

test('saving other settings keeps the skips', function () {
    $types = new PlayerTypes;
    $types->skip('a', 'popout/web', ad: true);

    $this->put('/settings', ['sync_frequency_minutes' => 7])->assertSessionHasNoErrors();

    expect($types->active('a'))->toBe('frontpage/web');
});

test('non-admins cannot change the player-type list', function () {
    $this->actingAs(regularUser())
        ->put('/settings', ['twitch_player_types' => 'popout/web'])
        ->assertSessionHasNoErrors();

    expect(Setting::get('twitch_player_types'))->toBeNull();
});

test('the admin settings page sends the default player types', function () {
    $this->get('/settings/admin')->assertInertia(fn ($page) => $page
        ->where('twitchDefaults.player_types', PlayerTypes::DEFAULT));
});

test('the language display is an account setting every page receives', function () {
    $this->get('/following')->assertInertia(fn ($page) => $page->where('display.language', 'code'));

    $this->put('/settings', ['language_display' => 'flag'])->assertRedirect()->assertSessionHasNoErrors();

    expect(getAccountSetting('language_display'))->toBe('flag');
    $this->get('/following')->assertInertia(fn ($page) => $page->where('display.language', 'flag'));
});

test('the language display only takes code or flag', function () {
    $this->from('/settings')->put('/settings', ['language_display' => 'emoji'])->assertSessionHasErrors('language_display');
});

// The setting, its name on the page and in <html>, a choice and the default.
dataset('looks', [
    'color' => ['color_scheme', 'color', 'teal', 'violet'],
    'design' => ['design', 'design', 'baseline', 'expressive'],
]);

test('the color and the design are account settings that are in the page from the start', function (string $key, string $name, string $choice, string $default) {
    $this->get('/following')->assertSee("data-{$name}=\"{$default}\"", false);

    $this->put('/settings', [$key => $choice])->assertRedirect()->assertSessionHasNoErrors();

    expect(getAccountSetting($key))->toBe($choice);
    $this->get('/following')->assertSee("data-{$name}=\"{$choice}\"", false)
        ->assertInertia(fn ($page) => $page->where("display.{$name}", $choice));
})->with('looks');

test('only the offered colors and designs are saved', function (string $key) {
    $this->from('/settings')->put('/settings', [$key => 'pink'])->assertSessionHasErrors($key);
})->with('looks');

// A choice that one of these files lacks would show the default, or be refused when it is saved.
test('the server, the settings page and the styles have the same colors and designs', function (string $file, string $pattern, array $choices) {
    preg_match_all($pattern, file_get_contents(resource_path($file)), $found);

    expect(array_values(array_unique($found[1])))->toBe($choices);
})->with([
    ['js/composables/useColorScheme.ts', "/value: '(\w+)'/", Setting::COLOR_SCHEMES],
    ['css/schemes.css', "/^\[data-color='(\w+)'\] \{/m", Setting::COLOR_SCHEMES],
    ['js/composables/useDesign.ts', "/value: '(\w+)'/", Setting::DESIGNS],
    ['css/designs.css', "/^\[data-design='(\w+)'\] \{/m", Setting::DESIGNS],
]);

test('the color and the design belong to one account and signed-out pages have the default', function (string $key, string $name, string $choice, string $default) {
    setAccountSetting($key, $choice);

    $this->actingAs(regularUser())->get('/following')->assertSee("data-{$name}=\"{$default}\"", false);

    auth()->logout();
    $this->get('/login')->assertSee("data-{$name}=\"{$default}\"", false);
})->with('looks');

test('a stored color or design that is not offered shows the default', function (string $key, string $name, string $choice, string $default, string $stored) {
    setAccountSetting($key, $stored);

    $this->get('/following')->assertSee("data-{$name}=\"{$default}\"", false)
        ->assertInertia(fn ($page) => $page->where("display.{$name}", $default));
})->with('looks')->with(['pink', '"><script>alert(1)</script>', '']);

test('error pages show the color and the design of the signed-in account', function (string $key, string $name, string $choice, string $default, string $url, int $status) {
    setAccountSetting($key, $choice);
    config(['app.debug' => false]);
    Route::middleware('web')->get('/boom', fn () => throw new RuntimeException('boom'));
    Route::middleware('web')->get('/forbidden', fn () => abort(403));

    $this->get($url)->assertStatus($status)->assertSee("data-{$name}=\"{$choice}\"", false)
        ->assertInertia(fn ($page) => $page->component('Error')->where("display.{$name}", $choice));
})->with('looks')->with([['/nope', 404], ['/forbidden', 403], ['/boom', 500]]);

test('a partial reload carries the color and the design too', function (string $key, string $name, string $choice) {
    setAccountSetting($key, $choice);

    $this->get('/following/clips', [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'FollowingClips',
        'X-Inertia-Partial-Data' => 'clips',
    ])->assertOk()->assertJsonPath("props.display.{$name}", $choice)->assertJsonMissingPath('props.auth');
})->with('looks');

test('flag choices are saved and shared', function () {
    $this->put('/settings', ['language_flags' => json_encode(['en' => 'us', 'pt' => 'pt'])])->assertRedirect()->assertSessionHasNoErrors();

    $this->get('/following')->assertInertia(fn ($page) => $page->where('display.flags.en', 'us')->where('display.flags.pt', 'pt'));
});

test('flag choices must come from the list', function (array $map) {
    $this->from('/settings')->put('/settings', ['language_flags' => json_encode($map)])->assertSessionHasErrors('language_flags');
})->with([[['en' => 'fr']], [['xx' => 'gb']]]);

test('an import fetches the streams of what it added, and only that', function () {
    Category::factory()->create(['filter_source' => 'custom', 'use_global_filters' => false]);
    $sync = $this->mock(SyncService::class);
    $sync->shouldReceive('syncCategory')->once()->withArgs(fn ($category) => $category->twitch_id === '509658');
    $sync->shouldNotReceive('syncTrackedChannels');
    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode(['categories' => [['twitch_id' => '509658', 'name' => 'Just Chatting', 'filter_source' => 'custom']]]));

    $this->post('/settings/import', ['file' => $file])->assertSessionHas('success');
});
