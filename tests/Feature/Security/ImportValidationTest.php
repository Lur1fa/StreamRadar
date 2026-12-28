<?php

use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\Setting;
use App\Models\TagFilter;
use App\Models\User;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

function importFile(array $data)
{
    return UploadedFile::fake()->createWithContent('backup.json', json_encode($data));
}

test('an unknown setting key is rejected', function () {
    $this->post('/settings/import', ['file' => importFile(['settings' => ['evil_key' => 'x']])])
        ->assertRedirect()->assertSessionHas('error');

    expect(Setting::query()->where('key', 'evil_key')->exists())->toBeFalse();
});

test('an unknown top-level section is rejected', function () {
    $this->post('/settings/import', ['file' => importFile(['danger' => [1, 2, 3]])])
        ->assertRedirect()->assertSessionHas('error');
});

test('an invalid alert template is rejected and nothing is imported', function () {
    $payload = [
        'settings' => ['theme' => 'dark'],
        'alerts' => [[
            'name' => 'Bad', 'notification_template' => ['version' => 2, 'blocks' => 'nope'],
        ]],
    ];

    $this->post('/settings/import', ['file' => importFile($payload)])
        ->assertRedirect()->assertSessionHas('error');

    // Transactional: the valid setting in the same file must not have been applied.
    expect(getAccountSetting('theme'))->not->toBe('dark');
    expect(AlertRule::where('name', 'Bad')->exists())->toBeFalse();
});

test('a setting value that fails its own rule is rejected', function () {
    $this->post('/settings/import', ['file' => importFile(['settings' => ['sync_frequency_minutes' => 99999]])])
        ->assertRedirect()->assertSessionHas('error');
});

test('a webhook URL pointing at a private address is rejected on import', function () {
    $this->post('/settings/import', ['file' => importFile(['settings' => ['webhook_url' => 'http://169.254.169.254/latest/meta-data/']])])
        ->assertRedirect()->assertSessionHas('error');

    expect(getAccountSetting('webhook_url'))->toBeNull();
});

test('a valid import is applied', function () {
    $payload = [
        'settings' => ['theme' => 'light', 'sync_frequency_minutes' => 10],
        'alerts' => [[
            'name' => 'Good', 'notification_template' => ['version' => 1, 'blocks' => [['type' => 'field', 'field' => 'title']]],
        ]],
    ];

    $this->post('/settings/import', ['file' => importFile($payload)])
        ->assertRedirect()->assertSessionHas('success');

    expect(getAccountSetting('theme'))->toBe('light')
        ->and(AlertRule::where('name', 'Good')->exists())->toBeTrue();
});

test('a backup restores the color and the design', function () {
    $this->post('/settings/import', ['file' => importFile(['settings' => ['color_scheme' => 'coral', 'design' => 'baseline']])])
        ->assertRedirect()->assertSessionHas('success');

    expect(getAccountSetting('color_scheme'))->toBe('coral')
        ->and(getAccountSetting('design'))->toBe('baseline');
});

test('a color or design that is not offered is left out of an import, and the person is told', function (string $key, string $choice, string $name) {
    setAccountSetting($key, $choice);

    $this->post('/settings/import', ['file' => importFile(['settings' => [$key => 'pink', 'theme' => 'light']])])
        ->assertRedirect()->assertSessionHas('success', fn (string $message) => str_contains($message, "Ignored the {$name} \"pink\", which this version does not offer."));

    expect(getAccountSetting($key))->toBe($choice)
        ->and(getAccountSetting('theme'))->toBe('light');
})->with([['color_scheme', 'teal', 'color'], ['design', 'baseline', 'design']]);

test('a backup without a color or design keeps the chosen ones', function () {
    setAccountSetting('color_scheme', 'blue');
    setAccountSetting('design', 'baseline');

    $this->post('/settings/import', ['file' => importFile(['settings' => ['theme' => 'light']])])->assertSessionHas('success');

    expect(getAccountSetting('color_scheme'))->toBe('blue')
        ->and(getAccountSetting('design'))->toBe('baseline');
});

test('an exported backup contains the color and the design', function () {
    setAccountSetting('color_scheme', 'coral');
    setAccountSetting('design', 'baseline');

    $this->get('/settings/export')->assertOk()->assertJsonPath('settings.color_scheme', 'coral')->assertJsonPath('settings.design', 'baseline');
});

test('languages and blocked channels nothing on Twitch can match are left out, and the person is told', function () {
    $this->post('/settings/import', ['file' => importFile([
        'categories' => [
            ['twitch_id' => '1', 'name' => 'Chess', 'filter_source' => 'custom', 'languages' => ['EN', 'english']],
            ['twitch_id' => '2', 'name' => 'Go', 'filter_source' => 'custom', 'languages' => ['klingon']],
        ],
        'tag_filters' => [['tag' => 'cozy', 'languages' => ['de', 'xx']]],
        'alerts' => [
            ['name' => 'odd', 'language' => 'english', 'is_active' => true],
            ['name' => 'fine', 'language' => 'de', 'is_active' => true],
        ],
        'blacklist' => [
            ['type' => 'channel', 'value' => 'not a login!!'],
            ['type' => 'channel', 'value' => '@SomeOne'],
            ['type' => 'keyword', 'value' => 'any words!!'],
        ],
    ])])->assertSessionHas('success', fn (string $message) => str_contains($message, 'filter of "Chess": english.')
        && str_contains($message, 'filter of "Go": klingon. It now lets every language through.')
        && str_contains($message, 'filter of "cozy": xx.')
        && str_contains($message, 'Alert "odd" is off')
        && str_contains($message, 'blocked channel "not a login!!"'));

    expect(Category::where('twitch_id', '1')->sole()->languages)->toBe(['EN'])
        ->and(Category::where('twitch_id', '2')->sole()->languages)->toBe([])
        ->and(TagFilter::sole()->languages)->toBe(['de'])
        ->and(AlertRule::where('name', 'odd')->sole()->only('language', 'is_active'))->toBe(['language' => null, 'is_active' => false])
        ->and(AlertRule::where('name', 'fine')->sole()->only('language', 'is_active'))->toBe(['language' => 'de', 'is_active' => true])
        ->and(BlacklistRule::orderBy('id')->pluck('value')->all())->toBe(['someone', 'any words!!']);
});
