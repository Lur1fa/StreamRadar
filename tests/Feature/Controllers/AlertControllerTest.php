<?php

use App\Models\AlertRule;
use App\Models\Category;
use App\Models\Stream;
use App\Models\StreamAlertTracking;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\Notifications\DestinationType;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;

test('GET /alerts returns 200 and lists alert rules', function () {
    AlertRule::factory()->count(3)->create();

    $this->get('/alerts')
        ->assertStatus(200)
        ->assertInertia(fn ($page) => $page
            ->component('Alerts')
            ->has('alertRules', 3)
        );
});

test('GET /alerts includes categories for form', function () {
    Category::factory()->count(2)->create();

    $this->get('/alerts')
        ->assertInertia(fn ($page) => $page
            ->has('categories', 2)
        );
});

test('POST /alerts creates a new alert rule', function () {
    $this->post('/alerts', [
        'name' => 'My Alert',
        'notify_email' => false,
        'notify_discord' => false,
        'notify_telegram' => false,
    ])->assertRedirect();

    $this->assertDatabaseHas('alert_rules', ['name' => 'My Alert', 'match_mode' => 'always']);
});

test('POST /alerts validates required fields', function () {
    $this->post('/alerts', [])->assertSessionHasErrors(['name']);
});

test('POST /alerts validates category_id exists', function () {
    $this->post('/alerts', [
        'name' => 'Test',
        'category_id' => 9999,
    ])->assertSessionHasErrors('category_id');
});

test('POST /alerts seeds tracking for existing streams', function () {
    $stream = Stream::factory()->create(['user_login' => 'target']);

    $this->post('/alerts', [
        'name' => 'Track Target',
        'streamer_login' => 'target',
        'notify_email' => false,
        'notify_discord' => false,
        'notify_telegram' => false,
    ])->assertRedirect();

    expect(StreamAlertTracking::count())->toBe(1);
});

test('POST /alerts with streamer_login auto-tracks the channel', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getUsers')->andReturn([
            ['id' => '123', 'login' => 'shroud', 'display_name' => 'shroud', 'profile_image_url' => 'https://example.com/avatar.jpg'],
        ]);
    });

    $this->post('/alerts', [
        'name' => 'Shroud Alert',
        'match_mode' => 'always',
        'streamer_login' => 'Shroud',
        'notify_email' => false,
        'notify_discord' => false,
        'notify_telegram' => false,
    ])->assertRedirect();

    $this->assertDatabaseHas('tracked_channels', ['user_login' => 'shroud']);
    expect(AlertRule::first()->streamer_login)->toBe('shroud');
});

test('POST /alerts with streamer_login does not duplicate tracked channel', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);

    $this->post('/alerts', [
        'name' => 'Shroud Alert',
        'match_mode' => 'always',
        'streamer_login' => 'shroud',
        'notify_email' => false,
        'notify_discord' => false,
        'notify_telegram' => false,
    ])->assertRedirect();

    expect(TrackedChannel::where('user_login', 'shroud')->count())->toBe(1);
});

test('PUT /alerts/{id} updates an alert rule', function () {
    $rule = AlertRule::factory()->create(['name' => 'Old Name']);

    $this->put("/alerts/{$rule->id}", [
        'name' => 'New Name',
    ])->assertRedirect();

    expect($rule->fresh()->name)->toBe('New Name');
});

test('PUT /alerts/{id} can toggle is_active', function () {
    $rule = AlertRule::factory()->create(['is_active' => true]);

    $this->put("/alerts/{$rule->id}", ['is_active' => false])->assertRedirect();

    expect($rule->fresh()->is_active)->toBeFalse();
});

test('DELETE /alerts/{id} deletes rule and tracking', function () {
    $rule = AlertRule::factory()->create();
    StreamAlertTracking::factory()->create(['alert_rule_id' => $rule->id]);

    $this->delete("/alerts/{$rule->id}")->assertRedirect();

    $this->assertDatabaseMissing('alert_rules', ['id' => $rule->id]);
    expect(StreamAlertTracking::count())->toBe(0);
});

test('PUT /alerts/{id} saves every switch of the edit form, including "goes live"', function () {
    $rule = AlertRule::factory()->create(['notify_on_stream_start' => true, 'notify_on_category_change' => true, 'notify_ntfy' => false]);

    $this->put("/alerts/{$rule->id}", ['notify_on_stream_start' => false, 'notify_ntfy' => true])->assertRedirect();

    expect($rule->fresh())
        ->notify_on_stream_start->toBeFalse()
        ->notify_ntfy->toBeTrue()
        ->notify_on_category_change->toBeTrue();
});

test('GET /alerts ships the destination types and template fields from the server', function () {
    $this->get('/alerts')->assertInertia(fn ($page) => $page
        ->has('destinationTypes', count(DestinationType::cases()))
        ->where('destinationTypes.0.flag', 'notify_ntfy')
        ->where('templateFields.url.label', 'Twitch URL')
        ->where('templateFields.streamer_login.sample', 'caedrel')
        ->where('templateFields.viewers.sample', '55,210')
        ->where('templateDefaultMessage.0', ['type' => 'field', 'field' => 'title'])
    );
});

test('POST /alerts stores a notification template with click link, attachment and action buttons', function () {
    $this->post('/alerts', [
        'name' => 'With buttons',
        'notification_template' => [
            'version' => 2,
            'message' => [['type' => 'field', 'field' => 'streamer_name'], ['type' => 'text', 'value' => ' is live']],
            'click' => 'custom',
            'click_url' => [['type' => 'text', 'value' => 'https://example.com/'], ['type' => 'field', 'field' => 'streamer_login']],
            'attachment' => 'avatar',
            'actions' => [[
                'label' => [['type' => 'text', 'value' => 'Chat']],
                'url' => [['type' => 'text', 'value' => 'https://www.twitch.tv/popout/'], ['type' => 'field', 'field' => 'streamer_login'], ['type' => 'text', 'value' => '/chat']],
            ]],
        ],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(AlertRule::where('name', 'With buttons')->first()->notification_template)
        ->click->toBe('custom')
        ->attachment->toBe('avatar')
        ->actions->toHaveCount(1);
});

test('POST /alerts rejects an action button whose link is not http(s)', function () {
    $this->post('/alerts', [
        'name' => 'Bad button',
        'notification_template' => [
            'version' => 2,
            'actions' => [['label' => [['type' => 'text', 'value' => 'Run']], 'url' => [['type' => 'text', 'value' => 'javascript:alert(1)']]]],
        ],
    ])->assertSessionHasErrors('notification_template.actions.0.url');

    expect(AlertRule::where('name', 'Bad button')->exists())->toBeFalse();
});

test('spaces and line breaks around template text are kept', function () {
    $this->postJson('/alerts', [
        'name' => 'Spacing',
        'notification_template' => [
            'version' => 2,
            'message' => [['type' => 'field', 'field' => 'streamer_name'], ['type' => 'text', 'value' => " is live\n "], ['type' => 'field', 'field' => 'title']],
        ],
    ]);

    expect(AlertRule::where('name', 'Spacing')->first()->notification_template['message'][1]['value'])->toBe(" is live\n ");
});

test('POST /alerts/{id}/duplicate copies the rule and stays quiet about live streams', function () {
    $rule = AlertRule::factory()->withNtfy()->create(['name' => 'Speedruns', 'keywords' => ['any%'], 'min_viewers' => 100]);
    $stream = Stream::factory()->create(['title' => 'Any% runs', 'viewer_count' => 500]);

    $this->post("/alerts/{$rule->id}/duplicate")->assertRedirect()->assertSessionHasNoErrors();

    $copy = AlertRule::where('name', 'Speedruns (copy)')->firstOrFail();
    expect($copy)
        ->keywords->toBe(['any%'])
        ->min_viewers->toBe(100)
        ->notify_ntfy->toBeTrue()
        ->owner_id->toBe($rule->owner_id);
    expect(StreamAlertTracking::where('alert_rule_id', $copy->id)->value('stream_twitch_id'))->toBe($stream->twitch_id);
});

test('POST /alerts/{id}/duplicate answers 404 for another account\'s rule', function () {
    $rule = AlertRule::factory()->for(User::factory()->create(), 'owner')->create();

    $this->post("/alerts/{$rule->id}/duplicate")->assertNotFound();
});

test('POST /alerts stores tidy "don\'t alert if" lists', function () {
    $this->postJson('/alerts', [
        'name' => 'No reruns',
        'keywords' => ['any%', ['text' => 'WR', 'whole_word' => true, 'case' => true], ['text' => 'pb', 'whole_word' => false, 'case' => false]],
        'exclude' => ['titles' => ['rerun', ['text' => 'RERUN'], '', "\u{200B}", ['text' => 'Replay', 'whole_word' => false]], 'tags' => ['Rerun', 'rerun'], 'channels' => ['Some_Channel']],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(AlertRule::firstWhere('name', 'No reruns'))
        ->keywords->toBe(['any%', ['text' => 'WR', 'whole_word' => true, 'case' => true], 'pb'])
        ->exclude->toBe([
            'titles' => [['text' => 'rerun', 'whole_word' => true, 'case' => false], ['text' => 'Replay', 'whole_word' => false, 'case' => false]],
            'tags' => ['Rerun'],
            'channels' => ['some_channel'],
        ]);
});

test('empty "don\'t alert if" lists are stored as nothing, and lists that are not sent stay', function () {
    $rule = AlertRule::factory()->create(['exclude' => ['titles' => [], 'tags' => ['Rerun'], 'channels' => []]]);

    $this->putJson("/alerts/{$rule->id}", ['is_active' => false])->assertRedirect();
    expect($rule->fresh()->exclude['tags'])->toBe(['Rerun']);

    $this->putJson("/alerts/{$rule->id}", ['exclude' => ['titles' => [' '], 'tags' => [], 'channels' => []]])->assertRedirect();
    expect($rule->fresh()->exclude)->toBeNull();
});

test('POST /alerts rejects unusable "don\'t alert if" entries', function (array $exclude, string $key) {
    $this->postJson('/alerts', ['name' => 'Bad', 'exclude' => $exclude])->assertJsonValidationErrors($key);
})->with([
    'a login with spaces' => [['channels' => ['not a login']], 'exclude.channels.0'],
    'a word that is a list' => [['titles' => [['text' => ['x']]]], 'exclude.titles.0'],
    'a very long word' => [['titles' => [str_repeat('x', 201)]], 'exclude.titles.0'],
    'an option that is no switch' => [['titles' => [['text' => 'x', 'case' => 'maybe']]], 'exclude.titles.0'],
    'an unknown list' => [['games' => ['x']], 'exclude'],
]);

test('a rule for a channel that does not exist is refused', function (string $login) {
    $this->mock(TwitchGqlService::class)->shouldReceive('getUsers')->andReturn([]);

    $this->post('/alerts', ['name' => 'Rule', 'streamer_login' => $login])->assertSessionHasErrors('streamer_login');

    expect(AlertRule::count())->toBe(0)->and(TrackedChannel::count())->toBe(0);
})->with(['unknown to Twitch' => 'nobody_here', 'not a login' => 'not a login!']);

test('a rule keeps a channel that is gone from Twitch when something else is edited', function () {
    $this->mock(TwitchGqlService::class)->shouldReceive('getUsers')->andReturn([]);
    $rule = AlertRule::factory()->forStreamer('renamed')->create();

    $this->put("/alerts/{$rule->id}", ['name' => 'New name', 'streamer_login' => 'renamed'])->assertSessionHasNoErrors();
    expect($rule->fresh()->name)->toBe('New name');
});

test('a rule for a channel is saved while Twitch does not answer', function () {
    $this->mock(TwitchGqlService::class)->shouldReceive('getUsers')->andThrow(new TwitchUnavailable('down'));

    $this->post('/alerts', ['name' => 'Rule', 'streamer_login' => 'someone'])->assertSessionHasNoErrors();
    expect(AlertRule::sole()->streamer_login)->toBe('someone');
});

test('a rule takes only a language Twitch has', function () {
    $this->post('/alerts', ['name' => 'Rule', 'language' => 'english'])->assertSessionHasErrors(['language' => 'Twitch has no language "english". Use a code such as en or de.']);
    $this->post('/alerts', ['name' => 'Rule', 'language' => 'DE'])->assertSessionHasNoErrors();
    expect(AlertRule::sole()->language)->toBe('de');
});

test('unfollowing a rule\'s only category pauses the rule and says why', function (string $column, bool $list) {
    $category = Category::factory()->create(['name' => 'Chess']);
    $rule = AlertRule::factory()->create([$column => $list ? [$category->id] : $category->id]);
    $stream = Stream::factory()->forCategory(Category::factory()->create())->create();

    $this->delete("/tracking/categories/{$category->id}")
        ->assertSessionHas('success', 'Unfollowed "Chess". 1 alert rule that only watched it is paused.');

    expect($rule->refresh()->lost_category)->toBe('Chess')
        ->and($rule->matchesStream($stream))->toBeFalse();
})->with([
    'a list of categories' => ['category_ids', true],
    'one category, from an older version' => ['category_id', false],
]);

test('a rule with other categories goes on without the unfollowed one', function () {
    [$gone, $left] = Category::factory()->count(2)->create();
    $rule = AlertRule::factory()->create(['category_ids' => [$gone->id, $left->id]]);

    $this->delete("/tracking/categories/{$gone->id}")->assertSessionHas('success', "Unfollowed \"{$gone->name}\".");

    expect($rule->refresh()->category_ids)->toBe([$left->id])
        ->and($rule->lost_category)->toBeNull();
});

test('a rule without its category goes on once its categories are chosen, not when it is only renamed or switched on', function () {
    $category = Category::factory()->create();
    $rule = AlertRule::factory()->create(['lost_category' => 'Chess', 'category_ids' => []]);

    $this->put("/alerts/{$rule->id}", ['name' => 'Renamed', 'is_active' => true]);
    expect($rule->refresh()->lost_category)->toBe('Chess');

    $this->put("/alerts/{$rule->id}", ['category_ids' => [$category->id]]);
    expect($rule->refresh()->lost_category)->toBeNull()
        ->and($rule->is_active)->toBeTrue();
});

test('categories that are all gone are refused instead of meaning any category', function () {
    $gone = Category::factory()->create();
    $gone->delete();

    $this->post('/alerts', ['name' => 'Rule', 'category_ids' => [$gone->id]])->assertSessionHasErrors('category_ids');
    expect(AlertRule::count())->toBe(0);
});

test('a rule reads channel names the way following does', function () {
    $this->mock(TwitchGqlService::class)->shouldReceive('getUsers')->andThrow(new TwitchUnavailable('down'));

    $this->post('/alerts', ['name' => 'Rule', 'streamer_login' => 'https://www.twitch.tv/SomeOne', 'exclude' => ['channels' => ['@Other', 'twitch.tv/other', null]]])->assertSessionHasNoErrors();

    expect(AlertRule::sole()->streamer_login)->toBe('someone')
        ->and(AlertRule::sole()->exclude['channels'])->toBe(['other']);
});

test('a rule takes only texts as category tags, and viewer limits up to the maximum', function () {
    $this->post('/alerts', ['name' => 'Rule', 'category_tags' => [['nested']], 'min_viewers' => 100_000_001])
        ->assertSessionHasErrors(['category_tags', 'min_viewers']);
    $this->post('/alerts', ['name' => 'Rule', 'category_tags' => ['RPG'], 'min_viewers' => 100_000_000])->assertSessionHasNoErrors();
    expect(AlertRule::sole()->category_tags)->toBe(['RPG']);
});
