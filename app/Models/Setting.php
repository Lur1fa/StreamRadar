<?php

namespace App\Models;

use App\Support\Secrets;
use Closure;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Key/value settings of the installation (SERVER_KEYS, administrators only).
 * Settings that belong to one account (ACCOUNT_KEYS) live in UserSetting.
 *
 * Secret keys (see SECRET_KEYS) are encrypted at rest with APP_KEY, cached
 * only in their encrypted form, never exported, and only ever leave the
 * server as a mask (see maskValue()). Everything that reads a secret must go
 * through Setting::get() / UserSetting::get(); everything that ships
 * settings to a browser must go through publicView().
 */
class Setting extends Model
{
    use HasFactory;

    protected $fillable = ['key', 'value'];

    /**
     * Settings that hold credentials. Credentials of alert destinations live
     * with the destination (NotificationDestination).
     */
    public const SECRET_KEYS = [
        'smtp_password',
    ];

    /**
     * Keys the application manages itself; never exported or imported.
     * Not in MANAGED_KEYS, so the Settings page cannot read or write them.
     * Per-account `last_sync_error_{id}` keys follow the same rule.
     */
    public const INTERNAL_KEYS = [
        'last_sync_at',
        'setup_token_hash',
        'setup_token_expires_at',
    ];

    /**
     * Keys older versions stored (Twitch API credentials). They are deleted on
     * upgrade and ignored when an old backup is imported.
     */
    public const RETIRED_KEYS = ['twitch_client_id', 'twitch_client_secret'];

    /** Installation-wide settings; only administrators can read or write them. */
    public const SERVER_KEYS = [
        'twitch_gql_client_id',
        'twitch_playback_hash',
        'twitch_player_types',
        'auto_sync_enabled',
        'sync_frequency_minutes',
        'max_categories_per_account',
        'smtp_host',
        'smtp_port',
        'smtp_username',
        'smtp_password',
        'smtp_encryption',
        'mail_from_address',
        'mail_from_name',
    ];

    /**
     * Settings every account has for itself (stored in UserSetting): default
     * filters, appearance and history retention. Where its alerts go is a list
     * of NotificationDestination records.
     */
    public const ACCOUNT_KEYS = [
        'global_min_viewers',
        'global_min_avg_viewers',
        'global_languages',
        'global_keywords',
        'theme',
        'color_scheme',
        'design',
        'history_retention_days',
        'language_display',
        'language_flags',
        // 7TV-style chat and player options, one JSON object each (App\Support\Preferences).
        'chat_prefs',
        'player_prefs',
    ];

    /** The colors of the interface (resources/css/schemes.css). */
    public const COLOR_SCHEMES = ['violet', 'blue', 'teal', 'coral'];

    /** The two designs of Material 3 (resources/css/designs.css). */
    public const DESIGNS = ['expressive', 'baseline'];

    /** Everything the Settings page can read or write. */
    public const MANAGED_KEYS = [...self::SERVER_KEYS, ...self::ACCOUNT_KEYS];

    /**
     * Values in effect while nothing is stored. The Settings page shows these
     * and the application uses them, so the two always agree. There is no
     * mail server by default: e-mail stays unavailable until an
     * administrator enters one.
     */
    public const DEFAULTS = [
        'sync_frequency_minutes' => '5',
        'smtp_port' => '587',
        'mail_from_name' => 'StreamRadar',
        'global_min_viewers' => '0',
        'global_min_avg_viewers' => '0',
        'global_languages' => '[]',
        'global_keywords' => '[]',
        'theme' => 'system',
        'color_scheme' => 'violet',
        'design' => 'expressive',
        'history_retention_days' => '0',
        // How stream cards and filters show a language: 'code' (EN) or 'flag' (a country flag).
        'language_display' => 'code',
        'language_flags' => '{}',
    ];

    public static function isAccountKey(string $key): bool
    {
        return in_array($key, self::ACCOUNT_KEYS, true);
    }

    /**
     * Store managed settings on behalf of an account: its own settings go to
     * the account, installation settings to the shared store, and the latter
     * only ever for an administrator. Anything else is ignored.
     *
     * @param  array<string, mixed>  $data
     */
    public static function storeFor(User $user, array $data): void
    {
        foreach ($data as $key => $value) {
            if (self::isAccountKey($key)) {
                UserSetting::set($user, $key, $value);
            } elseif ($user->isAdmin() && in_array($key, self::SERVER_KEYS, true)) {
                static::set($key, $value);
            }
        }
    }

    public static function isSecret(string $key): bool
    {
        return in_array($key, self::SECRET_KEYS, true);
    }

    /** Managed keys that are safe to export / display verbatim. */
    public static function exportableKeys(): array
    {
        return array_values(array_diff(self::MANAGED_KEYS, self::SECRET_KEYS));
    }

    /** @var array<string, mixed> values that replace the stored ones inside using() */
    private static array $overrides = [];

    /**
     * Run something with other values than the stored ones. Nothing is saved.
     *
     * @template T
     *
     * @param  array<string, mixed>  $values
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function using(array $values, Closure $callback): mixed
    {
        $before = self::$overrides;
        self::$overrides = $values + $before;

        try {
            return $callback();
        } finally {
            self::$overrides = $before;
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$overrides)) {
            return self::$overrides[$key] ?? $default;
        }

        $stored = Cache::rememberForever("setting.{$key}", function () use ($key) {
            $setting = static::where('key', $key)->first();

            // Cache a sentinel for "absent" so the default can vary per call.
            return $setting ? ['v' => $setting->value] : ['absent' => true];
        });

        if (isset($stored['absent']) || $stored['v'] === null) {
            return $default;
        }

        return self::fromStorage($key, $stored['v']) ?? $default;
    }

    /** The value in effect: the stored one, else the built-in default. */
    public static function effective(string $key): mixed
    {
        return static::get($key, self::DEFAULTS[$key] ?? null);
    }

    /** Minutes between automatic scans. The only place its default is read. */
    public static function syncFrequencyMinutes(): int
    {
        return max(1, (int) static::effective('sync_frequency_minutes'));
    }

    /** How many categories one account may follow; null for no limit. */
    public static function maxCategoriesPerAccount(): ?int
    {
        return (int) static::effective('max_categories_per_account') ?: null;
    }

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(
            ['key' => $key],
            ['value' => self::toStorage($key, $value)],
        );

        Cache::forget("setting.{$key}");
    }

    /** Encrypt secrets on the way into the database. */
    public static function toStorage(string $key, mixed $value): mixed
    {
        if (self::isSecret($key) && $value !== null && $value !== '') {
            return Crypt::encryptString((string) $value);
        }

        return $value;
    }

    /** Decrypt secrets on the way out; null when a secret cannot be decrypted. */
    public static function fromStorage(string $key, mixed $value): mixed
    {
        if ($value === null || ! self::isSecret($key)) {
            return $value;
        }

        $plain = Secrets::tryDecrypt((string) $value);
        if ($plain === null) {
            Log::error("Setting [{$key}] could not be decrypted (APP_KEY changed?). Re-enter it in Settings.");
        }

        return $plain;
    }

    public static function forget(string $key): void
    {
        static::where('key', $key)->delete();
        Cache::forget("setting.{$key}");
    }

    public static function getMany(array $keys, array $defaults = []): array
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = static::get($key, $defaults[$key] ?? null);
        }

        return $result;
    }

    public static function has(string $key): bool
    {
        $v = static::get($key);

        return $v !== null && $v !== '';
    }

    /**
     * A display-only representation of a secret: never the value itself.
     * URLs keep scheme + host so the user can recognise the target. The last
     * four characters are shown only when they are a small part of the secret.
     */
    public static function maskValue(string $key, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;

        if (str_ends_with($key, '_url')) {
            $parts = parse_url($value);
            if (! empty($parts['host'])) {
                return ($parts['scheme'] ?? 'https').'://'.$parts['host'].'/••••'.self::maskTail(substr($value, strpos($value, $parts['host']) + strlen($parts['host'])));
            }
        }

        return str_repeat('•', 8).self::maskTail($value);
    }

    private static function maskTail(string $secret): string
    {
        return strlen($secret) >= 16 ? substr($secret, -4) : '';
    }

    /**
     * Settings shaped for a browser: plain values for non-secrets, and for
     * every secret only `<key>_set` (bool) and `<key>_masked` (string|null).
     */
    public static function publicView(array $keys, array $defaults = []): array
    {
        return self::browserView($keys, fn (string $key) => static::get($key, $defaults[$key] ?? null));
    }

    /**
     * The browser shape of publicView(), for any store: $read returns the
     * value of one key. Shared with UserSetting::publicView().
     *
     * @param  string[]  $keys
     * @param  Closure(string): mixed  $read
     * @return array<string, mixed>
     */
    public static function browserView(array $keys, Closure $read): array
    {
        $view = [];
        foreach ($keys as $key) {
            $value = $read($key);

            if (self::isSecret($key)) {
                $view[$key.'_set'] = $value !== null && $value !== '';
                $view[$key.'_masked'] = self::maskValue($key, $value);

                continue;
            }

            $view[$key] = $value;
        }

        return $view;
    }
}
