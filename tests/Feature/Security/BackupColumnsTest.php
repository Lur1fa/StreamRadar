<?php

use App\Models\AlertPreset;
use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\NotificationDestination;
use App\Models\TagFilter;
use App\Models\TrackedChannel;
use App\Services\ConfigImportService;
use Illuminate\Validation\ValidationException;

test('every column a backup exports can be imported again', function () {
    // Validation rules of the import, by section.
    $reflection = new ReflectionMethod(ConfigImportService::class, 'validate');
    $source = implode('', array_slice(file($reflection->getFileName()), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

    $sections = [
        'categories' => Category::EXPORT_COLUMNS,
        'channels' => TrackedChannel::EXPORT_COLUMNS,
        'blacklist' => BlacklistRule::EXPORT_COLUMNS,
        'tag_filters' => TagFilter::EXPORT_COLUMNS,
    ];
    foreach ($sections as $section => $columns) {
        foreach ($columns as $column) {
            expect($source)->toContain("'{$section}.*.{$column}'");
        }
    }
});

test('an exported backup imports into another account unchanged', function () {
    $admin = adminUser();
    $this->actingAs($admin);
    $category = Category::factory()->create(['tags' => ['fps']]);
    AlertRule::factory()->create(['name' => 'Rule', 'category_ids' => [$category->id], 'notify_ntfy' => true, 'notify_on_stream_start' => false,
        'keywords' => ['any%', ['text' => 'WR', 'whole_word' => true, 'case' => true]],
        'exclude' => ['titles' => [['text' => 'rerun', 'whole_word' => true, 'case' => false]], 'tags' => ['Rerun'], 'channels' => ['replays']]]);

    $backup = $this->getJson('/settings/export')->assertOk()->json();
    expect(array_keys($backup['alerts'][0]))->toContain(...AlertRule::exportColumns());

    $other = adminUser();
    app(ConfigImportService::class)->import($backup, $other);

    $rule = AlertRule::ownedBy($other)->firstOrFail();
    $original = AlertRule::ownedBy($admin)->firstOrFail();
    expect($rule->keywords)->toBe($original->keywords)
        ->and($rule->exclude)->toBe($original->exclude);
    expect($rule->notify_ntfy)->toBeTrue()
        ->and($rule->notify_on_stream_start)->toBeFalse()
        ->and($rule->category_ids)->toBe([Category::ownedBy($other)->value('id')]);
});

test('presets in a backup keep their settings and find their categories again', function () {
    $admin = adminUser();
    $this->actingAs($admin);
    $category = Category::factory()->create();
    AlertPreset::factory()->create(['name' => 'Speedruns', 'parts' => [
        'when' => ['notify_on_stream_start' => true, 'notify_on_category_change' => false, 'category_ids' => [$category->id], 'category_tags' => null],
        'dont_alert' => ['exclude' => ['titles' => [['text' => 'rerun', 'whole_word' => true, 'case' => false]], 'tags' => ['Rerun'], 'channels' => []]],
    ]]);

    $backup = $this->getJson('/settings/export')->assertOk()->json();
    $other = adminUser();
    app(ConfigImportService::class)->import($backup, $other);
    app(ConfigImportService::class)->import($backup, $other);

    $preset = AlertPreset::ownedBy($other)->sole();
    $original = AlertPreset::ownedBy($admin)->sole();
    expect($preset->name)->toBe('Speedruns')
        ->and($preset->parts['when']['category_ids'])->toBe([Category::ownedBy($other)->value('id')])
        ->and($preset->parts['dont_alert'])->toBe($original->parts['dont_alert']);
});

test('a channel that was paused in an older version is followed after an import', function () {
    $owner = adminUser();
    app(ConfigImportService::class)->import(['channels' => [['twitch_user_id' => '1', 'user_login' => 'shroud', 'user_name' => 'shroud', 'is_active' => false]]], $owner);

    expect(TrackedChannel::follows($owner, 'shroud'))->toBeTrue();
});

test('a rule that lost its category stays paused in a backup', function () {
    $this->actingAs(adminUser());
    AlertRule::factory()->create(['name' => 'Lost', 'lost_category' => 'Chess', 'category_ids' => []]);

    $backup = $this->getJson('/settings/export')->assertOk()->json();
    $other = adminUser();
    app(ConfigImportService::class)->import($backup, $other);

    expect(AlertRule::ownedBy($other)->sole()->lost_category)->toBe('Chess');
});

test('a rule whose categories are not in the backup is paused, not widened to any category', function (array $limit) {
    $owner = adminUser();

    app(ConfigImportService::class)->import(['alerts' => [['name' => 'Rule', ...$limit]]], $owner);

    expect(AlertRule::ownedBy($owner)->sole()->lost_category)->toBe('');
})->with([
    'a list' => [['category_twitch_ids' => ['1', '2']]],
    'one category' => [['category_twitch_id' => '1']],
]);

test('a preset whose categories are gone does not come back as any category', function () {
    $this->actingAs(adminUser());
    $gone = Category::factory()->create();
    AlertPreset::factory()->create(['parts' => ['when' => ['notify_on_stream_start' => true, 'notify_on_category_change' => false, 'category_ids' => [$gone->id], 'category_tags' => null]]]);
    $gone->delete();

    $backup = $this->getJson('/settings/export')->assertOk()->json();
    $backup['alert_presets'][] = ['name' => 'Other', 'parts' => ['when' => ['notify_on_stream_start' => true, 'category_twitch_ids' => ['1'], 'category_tags' => null]]];
    $other = adminUser();
    app(ConfigImportService::class)->import($backup, $other);

    foreach (AlertPreset::ownedBy($other)->get() as $preset) {
        expect($preset->parts['when'])->toHaveKey('notify_on_stream_start')
            ->not->toHaveKey('category_ids')->not->toHaveKey('category_tags');
    }
});

test('a backup with an unusable preset is rejected and nothing is imported', function (array $parts) {
    $import = fn () => app(ConfigImportService::class)->import(['tag_filters' => [['tag' => 'retro']], 'alert_presets' => [['name' => 'Bad', 'parts' => $parts]]], adminUser());

    expect($import)->toThrow(ValidationException::class);
    expect(TagFilter::count())->toBe(0)->and(AlertPreset::count())->toBe(0);
})->with([
    'a bad login' => [['dont_alert' => ['exclude' => ['channels' => ['not a login']]]]],
    'no known part' => [['other' => ['x' => 1]]],
    'not a list of words' => [['only_if' => ['keywords' => 'rerun']]],
]);

test('a restored ntfy destination says that its access token is missing', function () {
    $admin = adminUser();
    $this->actingAs($admin);
    $config = ['server_url' => 'https://ntfy.sh', 'topic' => 'streams'];
    NotificationDestination::createFor($admin, ['name' => 'Private', 'type' => 'ntfy', 'enabled' => true, 'config' => $config, 'secrets' => ['access_token' => 'tk_secret']]);
    NotificationDestination::createFor($admin, ['name' => 'Public', 'type' => 'ntfy', 'enabled' => true, 'config' => $config]);

    $response = $this->getJson('/settings/export')->assertOk();
    expect($response->getContent())->not->toContain('tk_secret');

    $other = adminUser();
    app(ConfigImportService::class)->import($response->json(), $other);

    $restored = NotificationDestination::ownedBy($other)->where('name', 'Private')->sole();
    expect($restored->missing())->toBe(['access_token'])
        ->and(NotificationDestination::ownedBy($other)->where('name', 'Public')->sole()->missing())->toBe([]);

    // A backup of the restored account still knows.
    $this->actingAs($other);
    $again = adminUser();
    app(ConfigImportService::class)->import($this->getJson('/settings/export')->json(), $again);
    expect(NotificationDestination::ownedBy($again)->where('name', 'Private')->sole()->missing())->toBe(['access_token']);

    // Saving it without a token means that it needs none.
    $this->put("/settings/destinations/{$restored->id}", ['name' => 'Private', 'type' => 'ntfy', 'enabled' => true, 'config' => $config, 'secrets' => []])
        ->assertSessionHasNoErrors();
    expect($restored->fresh()->missing())->toBe([]);
});

test('importing over a destination that still has its token keeps it complete', function () {
    $admin = adminUser();
    $this->actingAs($admin);
    $destination = NotificationDestination::createFor($admin, ['name' => 'Private', 'type' => 'ntfy', 'enabled' => true,
        'config' => ['server_url' => 'https://ntfy.sh', 'topic' => 'streams'], 'secrets' => ['access_token' => 'tk_secret']]);

    app(ConfigImportService::class)->import($this->getJson('/settings/export')->json(), $admin);

    expect($destination->fresh()->missing())->toBe([])
        ->and($destination->fresh()->secret('access_token'))->toBe('tk_secret');
});
