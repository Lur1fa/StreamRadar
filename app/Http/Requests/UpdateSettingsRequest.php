<?php

namespace App\Http\Requests;

use App\Models\Setting;
use App\Models\User;
use App\Rules\TitleWordList;
use App\Rules\TwitchLanguageList;
use App\Rules\ViewerLimit;
use App\Services\Watch\PlayerTypes;
use App\Support\LanguageFlags;
use App\Support\Preferences;
use App\Support\SettingValue;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Single source of validation rules for managed settings, shared by the
 * Settings page (update) and the configuration import.
 *
 * Every account may write its own settings (Setting::ACCOUNT_KEYS). The
 * installation's settings (Setting::SERVER_KEYS) are only accepted from
 * administrators; from anyone else they are dropped before validation, so
 * they can neither be changed nor probed.
 */
class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return string[]
     */
    public static function writableKeys(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return $user->isAdmin() ? Setting::MANAGED_KEYS : Setting::ACCOUNT_KEYS;
    }

    public function rules(): array
    {
        return [
            ...self::settingRules(),
            ...array_fill_keys(Preferences::KINDS, ['sometimes', 'array']),
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function settingRules(): array
    {
        return [
            'twitch_gql_client_id' => ['nullable', 'regex:/^[a-z0-9]{30}$/'],
            'twitch_playback_hash' => ['nullable', 'regex:/^[a-f0-9]{64}$/'],
            'twitch_player_types' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail) {
                $entries = PlayerTypes::parse((string) $value);
                if (count($entries) > 10) {
                    $fail('Use at most 10 player types.');
                } elseif (count($entries) !== count(array_unique($entries))) {
                    $fail('Each player type can be listed once.');
                } else {
                    foreach ($entries as $entry) {
                        if (! PlayerTypes::validEntry($entry)) {
                            $fail("\"{$entry}\" is not a player type like popout/web.");

                            return;
                        }
                    }
                }
            }],
            'auto_sync_enabled' => ['nullable', 'boolean'],
            'sync_frequency_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'max_categories_per_account' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'global_min_viewers' => ViewerLimit::rules(),
            'global_min_avg_viewers' => ViewerLimit::rules(),
            'global_languages' => ['nullable', 'json', 'max:2000', new TwitchLanguageList],
            'global_keywords' => ['nullable', 'json', 'max:60000', new TitleWordList],
            'theme' => ['nullable', 'in:light,dark,system'],
            'color_scheme' => ['nullable', Rule::in(Setting::COLOR_SCHEMES)],
            'design' => ['nullable', Rule::in(Setting::DESIGNS)],
            'history_retention_days' => ['nullable', 'integer', 'in:0,7,30,90,365'],
            'language_display' => ['nullable', 'in:code,flag'],
            'language_flags' => ['nullable', 'json', 'max:500', function (string $attribute, mixed $value, Closure $fail) {
                $map = json_decode((string) $value, true);
                if (! is_array($map) || count(LanguageFlags::resolve($map)) !== count($map)) {
                    $fail('Choose a flag from the list for each language.');
                }
            }],
            'chat_prefs' => self::preferencesRule('chat'),
            'player_prefs' => self::preferencesRule('player'),
            'smtp_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'smtp_port' => ['nullable', 'integer', 'between:1,65535'],
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:1024'],
            'smtp_encryption' => ['nullable', 'in:tls,ssl,starttls'],
            'mail_from_address' => ['nullable', 'email:rfc', 'max:255'],
            'mail_from_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    public const BOOLEAN_KEYS = [
        'auto_sync_enabled',
    ];

    /**
     * Drop masked placeholders so a secret is never overwritten by its mask,
     * and ignore anything that is not a managed key.
     */
    protected function prepareForValidation(): void
    {
        $writable = self::writableKeys($this->user());

        $clean = [];
        foreach ($writable as $key) {
            if (! $this->has($key)) {
                continue;
            }
            $value = $this->input($key);
            if (Setting::isSecret($key) && self::looksMasked($value)) {
                continue;
            }
            if ($key === 'twitch_player_types' && is_string($value)) {
                // Trimmed and lower-cased; a blank list means the default (stored as empty).
                $value = implode(',', PlayerTypes::parse($value)) ?: null;
            }
            $clean[$key] = $value;
        }

        // Chat and player options come as objects and are checked key by key in after().
        $clean += $this->only(Preferences::KINDS);

        $this->replace($clean + ['clear_secrets' => array_values(array_intersect((array) $this->input('clear_secrets', []), Setting::SECRET_KEYS, $writable))]);
    }

    /** @return array<int, Closure> */
    public function after(): array
    {
        return [function (Validator $validator) {
            foreach (Preferences::KINDS as $kind) {
                $value = $this->input($kind);
                if (! is_array($value)) {
                    continue;
                }
                if ($value !== [] && array_is_list($value)) {
                    $validator->errors()->add($kind, 'Must be an object.');
                }
                foreach (Preferences::errors($kind, $value) as $path => $message) {
                    $validator->errors()->add($path, $message);
                }
            }
        }];
    }

    public static function looksMasked(mixed $value): bool
    {
        return is_string($value) && (str_starts_with($value, '***') || str_starts_with($value, '•') || str_contains($value, '/••••'));
    }

    /**
     * A preferences object as JSON text, checked key by key (Preferences::errors).
     *
     * @return array<int, mixed>
     */
    private static function preferencesRule(string $kind): array
    {
        return ['nullable', 'string', 'max:'.Preferences::MAX_BYTES, function (string $attribute, mixed $value, Closure $fail) use ($kind) {
            $decoded = json_decode((string) $value, true);
            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                $fail('Must be a JSON object.');

                return;
            }
            foreach (Preferences::errors($kind, $decoded) as $path => $message) {
                $fail("{$path}: {$message}");

                return;
            }
        }];
    }

    /**
     * Normalise validated input into storable strings.
     *
     * @return array<string, string|null>
     */
    public static function normalize(array $validated): array
    {
        $out = [];
        foreach ($validated as $key => $value) {
            if ($key === 'clear_secrets') {
                continue;
            }
            if ($value === null) {
                if (! Setting::isSecret($key)) {
                    $out[$key] = null;
                }

                continue;
            }
            $out[$key] = in_array($key, self::BOOLEAN_KEYS, true) ? SettingValue::flag($value) : SettingValue::encode($value);
        }

        return $out;
    }
}
