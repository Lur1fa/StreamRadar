<?php

use App\Models\UserSetting;
use App\Support\Preferences;
use Illuminate\Http\UploadedFile;

test('a user saves a chat preference', function () {
    $this->putJson('/preferences', ['chat' => ['font_size' => 16]])
        ->assertOk()
        ->assertJsonPath('chat.font_size', 16)
        ->assertJsonPath('chat.reverse', false);

    expect(Preferences::forUser(testOwner())['chat']['font_size'])->toBe(16);
});

test('saving merges over what is stored', function () {
    $this->putJson('/preferences', ['chat' => ['font_size' => 16]])->assertOk();
    $this->putJson('/preferences', ['chat' => ['reverse' => true]])->assertOk();

    $chat = Preferences::forUser(testOwner())['chat'];
    expect($chat['font_size'])->toBe(16)->and($chat['reverse'])->toBeTrue();
});

test('a user turns the miniplayer off', function () {
    $this->putJson('/preferences', ['player' => ['miniplayer' => false]])
        ->assertOk()
        ->assertJsonPath('player.miniplayer', false);
});

test('invalid values give 422 with the field path', function () {
    $this->putJson('/preferences', ['chat' => ['separator_color' => 'red', 'font_size' => 99]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['chat.separator_color', 'chat.font_size']);

    expect(getAccountSetting('chat_prefs'))->toBeNull();
});

test('a kind that is not an object is rejected', function () {
    $this->putJson('/preferences', ['chat' => 'big'])->assertStatus(422)->assertJsonValidationErrors(['chat']);
});

test('guests are redirected to login', function () {
    auth()->logout();

    $this->put('/preferences', ['chat' => ['font_size' => 16]])->assertRedirect('/login');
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
    $this->putJson('/preferences', ['chat' => ['font_size' => 20, 'reverse' => true]])->assertOk();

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
