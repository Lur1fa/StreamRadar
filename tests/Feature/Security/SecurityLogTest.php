<?php

use App\Models\User;
use App\Services\Auth\SetupTokenService;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

/** Collect the log lines written while $action runs, as message => context. */
function logged(Closure $action): array
{
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$lines) {
        $lines[] = [$e->message, $e->context];
    });
    $action();

    return $lines;
}

test('signing in is logged with the account and address', function () {
    $user = User::factory()->create(['email' => 'user@example.com']);

    $lines = logged(fn () => $this->post('/login', ['email' => 'user@example.com', 'password' => 'correct horse battery staple']));

    expect($lines)->toBe([['Signed in', ['user_id' => $user->id, 'provider' => 'local', 'by' => $user->id, 'ip' => '127.0.0.1']]]);
});

test('a failed sign-in is logged with the account it was aimed at, never with what was typed', function () {
    $user = User::factory()->create(['email' => 'user@example.com']);

    $known = logged(fn () => $this->post('/login', ['email' => 'user@example.com', 'password' => 'typed-secret']));
    expect($known)->toBe([['Failed login attempt', ['user_id' => $user->id, 'by' => null, 'ip' => '127.0.0.1']]]);

    $unknown = logged(fn () => $this->post('/login', ['email' => 'ghost@example.com', 'password' => 'typed-secret']));
    expect($unknown)->toBe([['Failed login attempt', ['user_id' => null, 'by' => null, 'ip' => '127.0.0.1']]]);
});

test('account changes by an administrator are logged with who made them', function (string $method, array $data, string $message, array $details) {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    $this->actingAs($admin);

    $lines = logged(fn () => $this->json($method, "/users/{$user->id}", $data));

    expect($lines)->toBe([[$message, ['user_id' => $user->id, ...$details, 'by' => $admin->id, 'ip' => '127.0.0.1']]]);
})->with([
    'role' => ['PUT', ['role' => 'admin'], 'Account role changed', ['role' => 'admin']],
    'disabled' => ['PUT', ['disabled' => true], 'Account disabled', []],
    'password' => ['PUT', ['password' => 'a-brand-new-passphrase-99'], 'Account password changed', []],
    'deleted' => ['DELETE', [], 'Account deleted', []],
]);

test('creating and enabling accounts is logged', function () {
    $admin = User::factory()->admin()->create();
    $disabled = User::factory()->disabled()->create();
    $this->actingAs($admin);

    $lines = logged(function () use ($disabled) {
        $this->post('/users', ['name' => 'New', 'email' => 'new@example.com', 'role' => 'user', 'password' => 'a-brand-new-passphrase-99']);
        $this->put("/users/{$disabled->id}", ['disabled' => false]);
    });

    expect($lines)->toBe([
        ['Account created', ['user_id' => User::findByEmail('new@example.com')->id, 'role' => 'user', 'by' => $admin->id, 'ip' => '127.0.0.1']],
        ['Account enabled', ['user_id' => $disabled->id, 'by' => $admin->id, 'ip' => '127.0.0.1']],
    ]);
});

test('changing your own password is logged once', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $lines = logged(fn () => $this->put('/account/password', [
        'current_password' => 'correct horse battery staple',
        'password' => 'a-brand-new-passphrase-99',
        'password_confirmation' => 'a-brand-new-passphrase-99',
    ])->assertSessionHas('success'));

    expect($lines)->toBe([['Account password changed', ['user_id' => $user->id, 'by' => $user->id, 'ip' => '127.0.0.1']]]);
});

test('account changes from the command line are logged as such', function () {
    User::factory()->admin()->create();
    $user = User::factory()->create(['email' => 'user@example.com']);

    $lines = logged(fn () => $this->artisan('user:role', ['email' => 'user@example.com', 'role' => 'admin'])->run());

    expect($lines)->toBe([['Account role changed', ['user_id' => $user->id, 'role' => 'admin', 'by' => 'console']]]);
});

test('backups and the SSO switch are logged', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $by = ['by' => $admin->id, 'ip' => '127.0.0.1'];

    $lines = logged(function () {
        $export = $this->get('/settings/export')->getContent();
        $this->post('/settings/import', ['file' => UploadedFile::fake()->createWithContent('backup.json', $export)])->assertSessionHas('success');
        $this->put('/users/sso', ['auto_provision' => false]);
    });

    expect($lines)->toBe([
        ['Backup exported', $by],
        ['Backup imported', $by],
        ['Automatic SSO accounts changed', ['enabled' => false, ...$by]],
    ]);
});

test('the first setup and attempts with a wrong token are logged', function () {
    User::query()->delete();
    $form = ['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'a-brand-new-passphrase-99', 'password_confirmation' => 'a-brand-new-passphrase-99'];
    $token = app(SetupTokenService::class)->issue();

    $wrong = logged(fn () => $this->post('/setup', ['setup_token' => 'wrong', ...$form]));
    expect($wrong)->toBe([['Setup attempted with an invalid or expired token', ['by' => null, 'ip' => '127.0.0.1']]]);

    $right = logged(fn () => $this->post('/setup', ['setup_token' => $token, ...$form]));
    expect(array_column($right, 0))->toBe(['Account created', 'Signed in']);
});
