<?php

namespace App\Support;

use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Chat and player options of one account (7TV-style display settings).
 *
 * Each kind is one JSON object in an account setting (`chat_prefs`,
 * `player_prefs`). What is stored is always read through normalise(), so a
 * value from an older version, an import or a hand edit can never break a
 * page: unknown keys are dropped, wrong types fall back to the default and
 * numbers are clamped. errors() is the strict check for values a person
 * sends, keyed by field path (`chat.font_size`).
 */
final class Preferences
{
    public const KINDS = ['chat', 'player'];

    /** Largest stored value, in bytes of JSON. */
    public const MAX_BYTES = 131072;

    /**
     * Per key: type, default, and its range (`min`, `max`, `step`) or `values`.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private const SCHEMA = [
        'chat' => [
            'font_size' => ['type' => 'int', 'default' => 14, 'min' => 10, 'max' => 24],
            'line_spacing' => ['type' => 'enum', 'default' => 'default', 'values' => ['compact', 'default', 'comfortable']],
            'separators' => ['type' => 'bool', 'default' => false],
            'separator_color' => ['type' => 'color', 'default' => '#80808040'],
            'alternating' => ['type' => 'bool', 'default' => false],
            'alternating_color' => ['type' => 'color', 'default' => '#80808014'],
            'hide_scrollbar' => ['type' => 'bool', 'default' => false],
            'reverse' => ['type' => 'bool', 'default' => false],
            'timestamps' => ['type' => 'enum', 'default' => 'hide', 'values' => ['hide', 'show']],
            'timestamp_seconds' => ['type' => 'bool', 'default' => false],
            'timestamp_format' => ['type' => 'enum', 'default' => 'locale', 'values' => ['locale', '12', '24']],
            'me_style' => ['type' => 'enum', 'default' => 'colored', 'values' => ['colored', 'italic', 'plain']],
            'localized_names' => ['type' => 'enum', 'default' => 'display', 'values' => ['display', 'both', 'login']],
            'emote_spacing' => ['type' => 'number', 'default' => 0.125, 'min' => -0.5, 'max' => 0.5, 'step' => 0.125],
            'emote_scale' => ['type' => 'number', 'default' => 1.0, 'min' => 0.5, 'max' => 3.0, 'step' => 0.25],
        ],
        'player' => [],
    ];

    /** @return array<string, mixed> */
    public static function defaults(string $kind): array
    {
        return array_map(fn (array $rule) => $rule['default'], self::schema($kind));
    }

    /**
     * The defaults merged with whatever can be used from $value (an array or a JSON string).
     *
     * @return array<string, mixed>
     */
    public static function normalise(string $kind, mixed $value): array
    {
        $out = self::defaults($kind);
        $value = self::decode($value);

        foreach (self::schema($kind) as $key => $rule) {
            if (array_key_exists($key, $value)) {
                $out[$key] = self::clean($rule, $value[$key]);
            }
        }

        return $out;
    }

    /**
     * What is wrong with the known keys of $value, by field path. Unknown keys are ignored.
     *
     * @param  array<string, mixed>  $value
     * @return array<string, string>
     */
    public static function errors(string $kind, array $value): array
    {
        $errors = [];
        foreach (self::schema($kind) as $key => $rule) {
            if (array_key_exists($key, $value) && ($message = self::problem($rule, $value[$key])) !== null) {
                $errors["{$kind}.{$key}"] = $message;
            }
        }

        return $errors;
    }

    /** @return array{chat: array<string, mixed>, player: array<string, mixed>} */
    public static function forUser(User $user): array
    {
        return [
            'chat' => self::normalise('chat', UserSetting::get($user, 'chat_prefs')),
            'player' => self::normalise('player', UserSetting::get($user, 'player_prefs')),
        ];
    }

    /**
     * Merge $patch over the account's stored value, check it and store it.
     *
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed> the stored value
     *
     * @throws ValidationException
     */
    public static function save(User $user, string $kind, array $patch): array
    {
        $errors = self::errors($kind, $patch);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $merged = self::normalise($kind, [...self::normalise($kind, UserSetting::get($user, "{$kind}_prefs")), ...$patch]);
        UserSetting::set($user, "{$kind}_prefs", json_encode($merged));

        return $merged;
    }

    /** @return array<string, array<string, mixed>> */
    private static function schema(string $kind): array
    {
        if (! array_key_exists($kind, self::SCHEMA)) {
            throw new InvalidArgumentException("Unknown preferences kind [{$kind}].");
        }

        return self::SCHEMA[$kind];
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) && ! array_is_list($value) ? $value : [];
    }

    /** @param  array<string, mixed>  $rule */
    private static function clean(array $rule, mixed $value): mixed
    {
        return match ($rule['type']) {
            'bool' => self::bool($value) ?? $rule['default'],
            'int' => ($n = self::number($value)) === null ? $rule['default'] : (int) round(self::clamp($rule, $n)),
            'number' => ($n = self::number($value)) === null ? $rule['default'] : self::step($rule, self::clamp($rule, $n)),
            'enum' => in_array($value, $rule['values'], true) ? $value : $rule['default'],
            'color' => self::color($value) ?? $rule['default'],
        };
    }

    /** @param  array<string, mixed>  $rule */
    private static function problem(array $rule, mixed $value): ?string
    {
        switch ($rule['type']) {
            case 'bool':
                return is_bool($value) ? null : 'Must be true or false.';
            case 'int':
            case 'number':
                if (! is_int($value) && ! is_float($value)) {
                    return 'Must be a number.';
                }
                if ($rule['type'] === 'int' && is_float($value) && floor($value) !== $value) {
                    return 'Must be a whole number.';
                }

                return $value < $rule['min'] || $value > $rule['max'] ? "Must be between {$rule['min']} and {$rule['max']}." : null;
            case 'enum':
                return in_array($value, $rule['values'], true) ? null : 'Must be one of: '.implode(', ', $rule['values']).'.';
            case 'color':
                return self::color($value) !== null ? null : 'Must be a color like #rrggbb or #rrggbbaa.';
        }

        return null;
    }

    private static function bool(mixed $value): ?bool
    {
        return match (true) {
            is_bool($value) => $value,
            $value === 1, $value === '1', $value === 'true' => true,
            $value === 0, $value === '0', $value === 'false' => false,
            default => null,
        };
    }

    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }

        return is_string($value) && is_numeric($value) ? (float) $value : null;
    }

    /** @param  array<string, mixed>  $rule */
    private static function clamp(array $rule, float $n): float
    {
        return max($rule['min'], min($rule['max'], $n));
    }

    /** @param  array<string, mixed>  $rule */
    private static function step(array $rule, float $n): float
    {
        $step = $rule['step'] ?? null;

        return $step ? round(round($n / $step) * $step, 6) : $n;
    }

    private static function color(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#(?:[0-9a-f]{6}|[0-9a-f]{8})$/i', $value) ? strtolower($value) : null;
    }
}
