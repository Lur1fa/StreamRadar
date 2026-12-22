<?php

namespace App\Support;

use Closure;

/**
 * The word lists of an alert rule: `keywords` (one must be in the title) and `exclude`, which keeps the rule quiet:
 *
 *     titles    words in the title
 *     tags      Twitch tags of the stream
 *     channels  logins
 *
 * A title word is {text, whole_word, case}. In `keywords`, a plain string is found anywhere, whatever its capitals.
 */
final class AlertConditions
{
    public const MAX_ENTRIES = 200;

    public const MAX_LENGTH = 200;

    private const LISTS = ['titles', 'tags', 'channels'];

    /**
     * Validation rules, for a form or (with a prefix such as `alerts.*.`) a list of rules.
     *
     * @return array<string, mixed>
     */
    public static function rules(string $prefix = ''): array
    {
        $list = ['nullable', 'array', 'max:'.self::MAX_ENTRIES];
        $rules = [
            "{$prefix}keywords" => $list,
            "{$prefix}keywords.*" => ['nullable', self::phraseRule()],
            "{$prefix}exclude" => ['nullable', 'array:'.implode(',', self::LISTS)],
            "{$prefix}exclude.titles.*" => ['nullable', self::phraseRule()],
            "{$prefix}exclude.tags.*" => ['nullable', 'string', 'max:'.self::MAX_LENGTH],
            "{$prefix}exclude.channels.*" => ['nullable', function (string $attribute, mixed $value, Closure $fail) {
                if (! is_string($value) || preg_match(Twitch::LOGIN_PATTERN, $value) !== 1) {
                    $fail(is_string($value) ? "“{$value}” is not a channel login." : 'Enter channel logins.');
                }
            }],
        ];
        foreach (self::LISTS as $key) {
            $rules["{$prefix}exclude.{$key}"] = $list;
        }

        return $rules;
    }

    private static function phraseRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $text = is_array($value) ? ($value['text'] ?? '') : $value;

            if (! is_string($text)) {
                $fail('Title words must be text.');
            } elseif (mb_strlen($text) > self::MAX_LENGTH) {
                $fail('Title words can have at most '.self::MAX_LENGTH.' characters.');
            } elseif (is_array($value) && array_filter([$value['whole_word'] ?? null, $value['case'] ?? null], fn ($v) => $v !== null && ! is_bool($v)) !== []) {
                $fail('The options of a title word must be on or off.');
            }
        };
    }

    /**
     * Validated data with its word lists as they are stored: no blanks, no duplicates, null when empty. Lists that
     * are not in the data stay out of it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data): array
    {
        if (array_key_exists('keywords', $data)) {
            $keywords = array_map(
                fn (array $p) => $p['whole_word'] || $p['case'] ? $p : $p['text'],
                self::phrases($data['keywords'], wholeWord: false),
            );
            $data['keywords'] = $keywords ?: null;
        }

        if (array_key_exists('exclude', $data)) {
            $exclude = [
                'titles' => self::phrases($data['exclude']['titles'] ?? null, wholeWord: true),
                'tags' => self::words($data['exclude']['tags'] ?? null),
                'channels' => array_map('strtolower', self::words($data['exclude']['channels'] ?? null)),
            ];
            $data['exclude'] = array_filter($exclude) ? $exclude : null;
        }

        return $data;
    }

    /**
     * Both sets of exclusions in one; the first one's entries win over the same word in the second.
     *
     * @param  array<string, array>|null  $first
     * @param  array<string, array>|null  $second
     * @return array{titles: array, tags: array, channels: array}|null
     */
    public static function mergeExclusions(?array $first, ?array $second): ?array
    {
        $merged = [];
        foreach (self::LISTS as $key) {
            $merged[$key] = [...($first[$key] ?? []), ...($second[$key] ?? [])];
        }
        $merged = self::normalize(['exclude' => $merged])['exclude'];

        return $merged === null ? null : array_map(fn (array $list) => array_slice($list, 0, self::MAX_ENTRIES), $merged);
    }

    /**
     * @param  array<string, array>  $exclude
     * @param  array<string, string>  $renames  old login => new login
     * @return array{titles: array, tags: array, channels: array}|null
     */
    public static function renameChannels(array $exclude, array $renames): ?array
    {
        $exclude['channels'] = array_map(fn (string $login) => $renames[strtolower($login)] ?? $login, $exclude['channels'] ?? []);

        return self::normalize(['exclude' => $exclude])['exclude'];
    }

    /** @param  array<int, string|array{text: string, whole_word?: bool, case?: bool}>  $phrases */
    public static function titleContainsAny(string $title, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            $found = is_array($phrase)
                ? TitleMatch::contains($title, (string) ($phrase['text'] ?? ''), (bool) ($phrase['whole_word'] ?? false), (bool) ($phrase['case'] ?? false))
                : Text::containsAny($title, [$phrase]);

            if ($found) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{titles?: array, tags?: string[], channels?: string[]}|null  $exclude
     * @param  string[]  $streamTags
     */
    public static function excludes(?array $exclude, string $title, array $streamTags, string $login): bool
    {
        if (empty($exclude)) {
            return false;
        }

        return in_array(strtolower($login), $exclude['channels'] ?? [], true)
            || array_intersect(array_map(self::key(...), $exclude['tags'] ?? []), array_map(self::key(...), $streamTags)) !== []
            || self::titleContainsAny($title, $exclude['titles'] ?? []);
    }

    /** @return list<array{text: string, whole_word: bool, case: bool}> */
    private static function phrases(?array $items, bool $wholeWord): array
    {
        $phrases = [];
        foreach ($items ?? [] as $item) {
            $text = (string) (is_array($item) ? ($item['text'] ?? '') : $item);
            if (self::key($text) !== '') {
                $phrases[self::key($text)] ??= [
                    'text' => $text,
                    'whole_word' => (bool) (is_array($item) ? ($item['whole_word'] ?? $wholeWord) : $wholeWord),
                    'case' => (bool) (is_array($item) ? ($item['case'] ?? false) : false),
                ];
            }
        }

        return array_values($phrases);
    }

    /** @return list<string> */
    private static function words(?array $items): array
    {
        $words = [];
        foreach ($items ?? [] as $item) {
            if (self::key((string) $item) !== '') {
                $words[self::key((string) $item)] ??= trim((string) $item);
            }
        }

        return array_values($words);
    }

    /** What makes two entries the same. */
    private static function key(string $text): string
    {
        return trim(TitleMatch::clean($text));
    }
}
