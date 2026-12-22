<?php

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());

    Setting::set('smtp_password', 'smtp-pass-abcdef123456');
    setAccountSetting('telegram_bot_token', '123456:ABCDEFghijklmnopqrstuvwxyz0123456789');
    destination('discord', [], ['webhook_url' => 'https://discord.com/api/webhooks/42/zzSECRETtoken123']);
    setAccountSetting('webhook_url', 'https://ntfy.example.com/secret-topic-xyz');
});

$secretValues = [
    'smtp-pass-abcdef123456',
    'ABCDEFghijklmnopqrstuvwxyz0123456789',
    'zzSECRETtoken123',
    'secret-topic-xyz',
];

test('the settings pages never ship raw secret values', function () use ($secretValues) {
    $account = $this->get('/settings');
    $admin = $this->get('/settings/admin');

    foreach ($secretValues as $secret) {
        expect($account->getContent())->not->toContain($secret)
            ->and($admin->getContent())->not->toContain($secret);
    }

    $account->assertInertia(fn ($page) => $page
        ->missing('settings.telegram_bot_token')
        ->missing('settings.webhook_url')
    );
    $admin->assertInertia(fn ($page) => $page
        ->where('settings.smtp_password_set', true)
        ->missing('settings.smtp_password')
    );
});

test('the export omits every secret', function () use ($secretValues) {
    $response = $this->get('/settings/export');
    $body = $response->getContent();

    foreach ($secretValues as $secret) {
        expect($body)->not->toContain($secret);
    }

    $data = $response->json();
    foreach (Setting::SECRET_KEYS as $key) {
        expect($data['settings'])->not->toHaveKey($key);
    }
});

test('no managed secret key is ever marked exportable', function () {
    foreach (Setting::SECRET_KEYS as $secretKey) {
        expect(Setting::exportableKeys())->not->toContain($secretKey);
    }
});

test('secret values are encrypted in the database', function () use ($secretValues) {
    $rows = DB::table('settings')->whereIn('key', Setting::SECRET_KEYS)->pluck('value');

    foreach ($rows as $stored) {
        foreach ($secretValues as $secret) {
            expect($stored)->not->toContain($secret);
        }
    }
});
