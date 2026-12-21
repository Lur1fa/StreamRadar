<?php

use App\Models\User;
use App\Models\UserSetting;
use App\Support\Preferences;
use Illuminate\Http\UploadedFile;

test('a user saves chat and player options with the other settings', function () {
    $this->put('/settings', ['global_min_viewers' => 7, 'chat' => ['font_size' => 16], 'player' => ['miniplayer' => false]])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Settings saved.');

    $prefs = Preferences::forUser(testOwner());
    expect($prefs['chat']['font_size'])->toBe(16)
        ->and($prefs['chat']['reverse'])->toBeFalse()
        ->and($prefs['player']['miniplayer'])->toBeFalse()
        ->and(getAccountSetting('global_min_viewers'))->toBe('7');
});

test('saving merges over what is stored', function () {
    $this->put('/settings', ['chat' => ['font_size' => 16]])->assertSessionHasNoErrors();
    $this->put('/settings', ['chat' => ['reverse' => true]])->assertSessionHasNoErrors();
    $this->put('/settings', ['global_min_viewers' => 7])->assertSessionHasNoErrors();

    $chat = Preferences::forUser(testOwner())['chat'];
    expect($chat['font_size'])->toBe(16)->and($chat['reverse'])->toBeTrue();
});

test('one invalid option gives its field path and saves nothing', function () {
    $this->put('/settings', [
        'global_min_viewers' => 7,
        'chat' => ['separator_color' => 'red', 'font_size' => 99, 'phrase_rules' => [['pattern' => 5]]],
        'player' => ['miniplayer' => false],
    ])->assertSessionHasErrors(['chat.separator_color', 'chat.font_size', 'chat.phrase_rules.0.pattern']);

    expect(getAccountSetting('chat_prefs'))->toBeNull()
        ->and(getAccountSetting('player_prefs'))->toBeNull()
        ->and(getAccountSetting('global_min_viewers'))->not->toBe('7');
});

test('a kind that is not an object is rejected', function (mixed $value) {
    $this->put('/settings', ['chat' => $value])->assertSessionHasErrors(['chat']);
})->with(['text' => ['big'], 'list' => [[['font_size' => 16]]]]);

test('an account that is not an administrator saves its own options', function () {
    $owner = testOwner();
    $user = User::factory()->create();

    $this->actingAs($user)->put('/settings', ['chat' => ['font_size' => 16]])->assertSessionHasNoErrors();

    expect(Preferences::forUser($user)['chat']['font_size'])->toBe(16)
        ->and(Preferences::forUser($owner)['chat']['font_size'])->toBe(14);
});

test('prefs are shared with pages', function () {
    setAccountSetting('chat_prefs', json_encode(['font_size' => 18]));

    $this->get('/settings')->assertInertia(fn ($page) => $page
        ->where('prefs.chat.font_size', 18)
        ->where('prefs.chat.timestamps', 'hide'));
});

test('a broken stored value is read as defaults', function () {
    UserSetting::set(testOwner(), 'chat_prefs', 'not json');

    $this->get('/settings')->assertOk()->assertInertia(fn ($page) => $page->where('prefs.chat.font_size', 14));
});

test('prefs are exported and imported with the account', function () {
    $this->put('/settings', ['chat' => ['font_size' => 20, 'reverse' => true]])->assertSessionHasNoErrors();

    $export = $this->get('/settings/export')->json();
    UserSetting::forget(testOwner(), 'chat_prefs');

    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode($export));
    $this->post('/settings/import', ['file' => $file])->assertSessionHas('success');

    $chat = Preferences::forUser(testOwner())['chat'];
    expect($chat['font_size'])->toBe(20)->and($chat['reverse'])->toBeTrue();
});

test('an import with invalid prefs is refused', function () {
    $export = $this->get('/settings/export')->json();
    $export['settings']['chat_prefs'] = json_encode(['font_size' => 99]);

    $file = UploadedFile::fake()->createWithContent('backup.json', json_encode($export));
    $this->post('/settings/import', ['file' => $file])->assertSessionHas('error');
});
