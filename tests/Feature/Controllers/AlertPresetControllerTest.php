<?php

use App\Models\AlertPreset;
use App\Models\AlertRule;
use App\Models\Category;
use App\Models\User;
use App\Services\AccountDataService;

function word(string $text): array
{
    return ['text' => $text, 'whole_word' => true, 'case' => false];
}

test('POST /alerts/presets keeps the parts that were chosen, tidied', function () {
    $category = Category::factory()->create();
    $foreign = Category::factory()->for(User::factory(), 'owner')->create();

    $this->post('/alerts/presets', ['name' => 'Speedruns', 'parts' => [
        'when' => ['notify_on_stream_start' => true, 'notify_on_category_change' => false, 'category_ids' => [$category->id, $foreign->id], 'category_tags' => [], 'streamer_login' => 'someone'],
        'dont_alert' => ['exclude' => ['titles' => [['text' => 'Rerun'], ['text' => 'RERUN']], 'tags' => ['']]],
        'unknown' => ['is_active' => false],
    ]])->assertSessionHasNoErrors();

    $preset = AlertPreset::sole();
    expect($preset->name)->toBe('Speedruns')
        ->and(array_keys($preset->parts))->toBe(['when', 'dont_alert'])
        ->and($preset->parts['when'])->toEqual(['notify_on_stream_start' => true, 'notify_on_category_change' => false, 'category_ids' => [$category->id], 'category_tags' => []])
        ->and($preset->parts['dont_alert']['exclude'])->toBe(['titles' => [word('Rerun')], 'tags' => [], 'channels' => []]);

    $this->get('/alerts')->assertInertia(fn ($page) => $page->has('alertPresets', 1)->where('alertPresets.0.name', 'Speedruns'));
});

test('a preset needs a name, a part and usable settings', function (array $input, string $key) {
    $this->post('/alerts/presets', $input)->assertSessionHasErrors($key);

    expect(AlertPreset::count())->toBe(0);
})->with([
    'no name' => [['name' => '', 'parts' => ['only_if' => ['language' => 'en']]], 'name'],
    'no part' => [['name' => 'Empty', 'parts' => []], 'parts'],
    'only unknown parts' => [['name' => 'Empty', 'parts' => ['other' => ['x' => 1]]], 'parts'],
    'a bad login' => [['name' => 'Bad', 'parts' => ['dont_alert' => ['exclude' => ['channels' => ['not a login']]]]], 'exclude.channels.0'],
    'a bad number' => [['name' => 'Bad', 'parts' => ['only_if' => ['min_viewers' => -1]]], 'min_viewers'],
    'a bad template' => [['name' => 'Bad', 'parts' => ['notification' => ['notification_template' => ['version' => 9]]]], 'notification_template'],
]);

test('PUT and DELETE change a preset and leave the rules alone', function () {
    $preset = AlertPreset::factory()->create();
    $rule = AlertRule::factory()->create();
    $this->post("/alerts/presets/{$preset->id}/apply", ['rule_ids' => [$rule->id]]);

    $this->put("/alerts/presets/{$preset->id}", ['name' => 'English', 'parts' => ['only_if' => ['language' => 'en']]])->assertSessionHasNoErrors();
    expect($preset->fresh()->name)->toBe('English')
        ->and($preset->fresh()->parts)->toBe(['only_if' => ['language' => 'en']])
        ->and($rule->fresh()->exclude['titles'])->toBe([word('rerun')]);

    $this->delete("/alerts/presets/{$preset->id}")->assertRedirect();
    expect(AlertPreset::count())->toBe(0)
        ->and($rule->fresh()->exclude['tags'])->toBe(['Rerun']);
});

test('adding a preset to rules adds its "don\'t alert" entries and replaces the other parts', function () {
    $category = Category::factory()->create();
    $preset = AlertPreset::factory()->create(['parts' => [
        'when' => ['notify_on_stream_start' => true, 'notify_on_category_change' => true, 'category_ids' => [$category->id], 'category_tags' => null],
        'only_if' => ['min_viewers' => 50, 'min_avg_viewers' => null, 'language' => null, 'keywords' => null],
        'dont_alert' => ['exclude' => ['titles' => [word('RERUN'), word('replay')], 'tags' => [], 'channels' => ['replays']]],
    ]]);
    $settings = ['language' => 'en', 'keywords' => ['any%'], 'exclude' => ['titles' => [['text' => 'rerun', 'whole_word' => false, 'case' => false]], 'tags' => ['Rerun'], 'channels' => []], 'notify_ntfy' => true];
    $rule = AlertRule::factory()->create($settings);
    $forChannel = AlertRule::factory()->create(['streamer_login' => 'someone']);
    $other = AlertRule::factory()->create($settings);
    $foreign = AlertRule::factory()->for(User::factory(), 'owner')->create();

    $this->post("/alerts/presets/{$preset->id}/apply", ['rule_ids' => [$rule->id, $forChannel->id, $foreign->id]])
        ->assertSessionHas('success', 'Added “No reruns” to 2 rules.');

    $rule->refresh();
    expect($rule->category_ids)->toBe([$category->id])
        ->and($rule->notify_on_category_change)->toBeTrue()
        ->and($rule->min_viewers)->toBe(50)
        ->and($rule->language)->toBeNull()
        ->and($rule->keywords)->toBeNull()
        ->and($rule->notify_ntfy)->toBeTrue()
        // The rule's own entry wins over the same word in the preset.
        ->and($rule->exclude)->toBe(['titles' => [['text' => 'rerun', 'whole_word' => false, 'case' => false], word('replay')], 'tags' => ['Rerun'], 'channels' => ['replays']])
        // A rule for one channel has no use for excluded channels.
        ->and($forChannel->fresh()->exclude['channels'])->toBe([])
        ->and($other->fresh()->language)->toBe('en')
        ->and($foreign->fresh()->exclude)->toBeNull();
});

test('a preset whose categories are gone leaves a rule its own', function () {
    $gone = Category::factory()->create();
    $own = Category::factory()->create();
    $preset = AlertPreset::factory()->create(['parts' => ['when' => ['notify_on_stream_start' => false, 'notify_on_category_change' => true, 'category_ids' => [$gone->id], 'category_tags' => null]]]);
    $rule = AlertRule::factory()->create(['category_ids' => [$own->id]]);
    $gone->delete();

    $this->post("/alerts/presets/{$preset->id}/apply", ['rule_ids' => [$rule->id]]);

    expect($rule->fresh()->category_ids)->toBe([$own->id])
        ->and($rule->fresh()->notify_on_category_change)->toBeTrue();
});

test('a preset with categories lets a rule that lost its own go on', function () {
    $category = Category::factory()->create();
    $preset = AlertPreset::factory()->create(['parts' => ['when' => ['notify_on_stream_start' => true, 'notify_on_category_change' => false, 'category_ids' => [$category->id], 'category_tags' => null]]]);
    $rule = AlertRule::factory()->create(['lost_category' => 'Chess']);

    $this->post("/alerts/presets/{$preset->id}/apply", ['rule_ids' => [$rule->id]]);

    expect($rule->fresh()->lost_category)->toBeNull();
});

test('another account\'s preset looks like it does not exist', function () {
    $preset = AlertPreset::factory()->for(User::factory(), 'owner')->create();
    $rule = AlertRule::factory()->create();

    $this->put("/alerts/presets/{$preset->id}", ['name' => 'Mine', 'parts' => ['only_if' => ['language' => 'en']]])->assertNotFound();
    $this->delete("/alerts/presets/{$preset->id}")->assertNotFound();
    $this->post("/alerts/presets/{$preset->id}/apply", ['rule_ids' => [$rule->id]])->assertNotFound();
    $this->get('/alerts')->assertInertia(fn ($page) => $page->has('alertPresets', 0));

    expect($preset->fresh()->name)->toBe('No reruns')->and($rule->fresh()->exclude)->toBeNull();
});

test('presets follow the account\'s data', function () {
    $from = User::factory()->create();
    $to = User::factory()->create();
    AlertPreset::factory()->for($from, 'owner')->create();
    $data = app(AccountDataService::class);

    expect($data->move($from, $to)['alert_presets'])->toBe(1)
        ->and(AlertPreset::ownedBy($to)->count())->toBe(1);

    $data->purge($to, includingSettings: false);
    expect(AlertPreset::ownedBy($to)->count())->toBe(1);

    $data->purge($to);
    expect(AlertPreset::count())->toBe(0);
});

test('a preset takes only a language Twitch has', function () {
    $this->post('/alerts/presets', ['name' => 'English', 'parts' => ['only_if' => ['language' => 'english']]])->assertSessionHasErrors(['parts.only_if.language' => 'Twitch has no language "english". Use a code such as en or de.']);
    expect(AlertPreset::count())->toBe(0);
});
