<?php

namespace App\Support;

use App\Rules\TwitchChannel;

/**
 * The word lists of an alert rule: `keywords` (one must be in the title) and `exclude`, which keeps the rule quiet:
 *
 *     titles    words in the title
 *     tags      Twitch tags of the stream
 *     channels  logins
 *
 * TitleWords describes a title word.
 */
final class AlertConditions
{
    private const LISTS = ['titles', 'tags', 'channels'];

    /**
     * Validation rules, for a form or (with a prefix such as `alerts.*.`) a list of rules.
     *
     * @return array<string, mixed>
     */
    public static function rules(string $prefix = ''): array
    {
        $list = ['nullable', 'array', 'max:'.TitleWords::MAX_ENTRIES];
        $rules = [
            "{$prefix}keywords" => $list,
            "{$prefix}keywords.*" => ['nullable', TitleWords::rule()],
            "{$prefix}exclude" => ['nullable', 'array:'.implode(',', self::LISTS)],
            "{$prefix}exclude.titles.*" => ['nullable', TitleWords::rule()],
            "{$prefix}exclude.tags.*" => ['nullable', 'string', 'max:'.TitleWords::MAX_LENGTH],
            "{$prefix}exclude.channels.*" => ['nullable', new TwitchChannel],
        ];
        foreach (self::LISTS as $key) {
            $rules["{$prefix}exclude.{$key}"] = $list;
        }

        return $rules;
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
            $data['keywords'] = TitleWords::normalize($data['keywords']) ?: null;
        }

        if (array_key_exists('exclude', $data)) {
            $exclude = [
                'titles' => TitleWords::entries($data['exclude']['titles'] ?? null, wholeWord: true),
                'tags' => self::words($data['exclude']['tags'] ?? null),
                'channels' => self::words(array_map(fn (?string $channel) => Twitch::loginFrom((string) $channel), $data['exclude']['channels'] ?? [])),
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

        return $merged === null ? null : array_map(fn (array $list) => array_slice($list, 0, TitleWords::MAX_ENTRIES), $merged);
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
            || array_intersect(array_map(TitleWords::key(...), $exclude['tags'] ?? []), array_map(TitleWords::key(...), $streamTags)) !== []
            || TitleWords::inTitle($title, $exclude['titles'] ?? []);
    }

    /** @return list<string> */
    private static function words(?array $items): array
    {
        $words = [];
        foreach ($items ?? [] as $item) {
            if (TitleWords::key((string) $item) !== '') {
                $words[TitleWords::key((string) $item)] ??= trim((string) $item);
            }
        }

        return array_values($words);
    }
}
