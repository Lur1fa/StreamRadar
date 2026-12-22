<?php

use App\Models\User;

test('a new password enables a disabled account and says so', function () {
    $user = User::factory()->create(['disabled_at' => now()]);

    $this->artisan('user:password', ['email' => $user->email, '--password' => 'correct horse battery staple'])
        ->expectsOutput('The account was disabled and is enabled again.')
        ->assertSuccessful();

    expect($user->fresh()->disabled_at)->toBeNull();
});

test('nothing is said about an account that was enabled', function () {
    $user = User::factory()->create();

    $this->artisan('user:password', ['email' => $user->email, '--password' => 'correct horse battery staple'])
        ->doesntExpectOutput('The account was disabled and is enabled again.')
        ->assertSuccessful();
});
