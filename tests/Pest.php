<?php

use App\Models\AlertRule;
use App\Models\NotificationDestination;
use App\Models\Stream;
use App\Models\StreamAlertTracking;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\AlertService;
use App\Services\Chat\ThirdPartyBadges;
use App\Services\Http\OutboundUrlGuard;
use Database\Factories\Concerns\DefaultOwner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)
    ->beforeEach(function () {
        // The test suite must never perform real DNS lookups. Every hostname
        // resolves to a public address here; tests that exercise the SSRF
        // guard construct their own guard with a custom resolver.
        app()->instance(OutboundUrlGuard::class, new OutboundUrlGuard(fn (string $host) => ['93.184.216.34']));
    })
    ->in('Feature', 'Unit');

// Application behaviour suites run as a signed-in administrator. Access
// control itself is covered by tests/Feature/Auth and tests/Feature/Security.
uses()->beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
})->in('Feature/Controllers', 'Feature/Middleware', 'Feature/E2E');

/**
 * The account that factories give their data to unless told otherwise: the
 * signed-in user, else the first account, else a new one.
 */
function testOwner(): User
{
    return User::findOrFail(DefaultOwner::id());
}

/** A setting of one account (default filters, appearance, alert destinations). */
function setAccountSetting(string $key, mixed $value, ?User $user = null): void
{
    UserSetting::set($user ?? testOwner(), $key, $value);
}

/** An alert destination of one account (ntfy, webhook, email, telegram, discord). */
function destination(string $type, array $config = [], array $secrets = [], ?User $owner = null, bool $enabled = true, ?string $name = null): NotificationDestination
{
    return NotificationDestination::createFor($owner ?? testOwner(), [
        'name' => $name ?? ucfirst($type),
        'type' => $type,
        'enabled' => $enabled,
        'config' => $config,
        'secrets' => $secrets,
    ]);
}

/** Let a rule fire for a stream, also when it did before, and send the alert to the account's destinations. */
function sendAlert(AlertRule $rule, Stream $stream): void
{
    StreamAlertTracking::query()->delete();
    app(AlertService::class)->checkAlerts($stream, null);
    app(AlertService::class)->sendPending((int) $rule->owner_id);
}

function getAccountSetting(string $key, mixed $default = null, ?User $user = null): mixed
{
    return UserSetting::get($user ?? testOwner(), $key, $default);
}

function adminUser(array $attributes = []): User
{
    return User::factory()->admin()->create($attributes);
}

function regularUser(array $attributes = []): User
{
    return User::factory()->create($attributes);
}

function assertNoThirdPartyImageUrls(mixed $value): void
{
    if (is_array($value)) {
        foreach ($value as $item) {
            assertNoThirdPartyImageUrls($item);
        }

        return;
    }

    if (! is_string($value) || ! preg_match('#^https?://#i', $value)) {
        return;
    }

    $host = strtolower((string) parse_url($value, PHP_URL_HOST));
    $banned = [...config('relay.image_hosts'), 'flagcdn.com', 'fonts.bunny.net'];

    expect(in_array($host, $banned, true))->toBeFalse("Third-party URL leaked to the browser: {$value}");
}

/** FrankerFaceZ and Chatterino badges by user id, without asking those services. */
function userBadges(array $byUser = []): ThirdPartyBadges
{
    return new class($byUser) extends ThirdPartyBadges
    {
        public function __construct(private array $byUser) {}

        public function for(string $userId): array
        {
            return $this->byUser[$userId] ?? [];
        }
    };
}
