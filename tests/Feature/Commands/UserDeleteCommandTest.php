<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    User::factory()->admin()->create(['email' => 'admin@example.com']);
    $this->account = User::factory()->create(['email' => 'me@example.com']);
});

test('asks with Follow wording and keeps the account when declined', function () {
    $this->artisan('user:delete', ['email' => 'me@example.com'])
        ->expectsConfirmation('Delete me@example.com (user) together with its followed categories and channels, alerts, block list and history?', 'no')
        ->expectsOutput('Nothing was deleted.')
        ->assertSuccessful();

    expect(User::where('email', 'me@example.com')->exists())->toBeTrue();
});

test('deletes the account once confirmed', function () {
    $this->artisan('user:delete', ['email' => 'me@example.com'])
        ->expectsConfirmation('Delete me@example.com (user) together with its followed categories and channels, alerts, block list and history?', 'yes')
        ->expectsOutput('Account deleted.')
        ->assertSuccessful();

    expect(User::where('email', 'me@example.com')->exists())->toBeFalse();
});

test('user:move-data describes --replace without Tracking wording', function () {
    Artisan::call('help', ['command_name' => 'user:move-data']);

    expect(Artisan::output())
        ->toContain("Delete the target account's own followed categories and channels, alerts, block list and history first")
        ->not->toContain('tracking');
});
