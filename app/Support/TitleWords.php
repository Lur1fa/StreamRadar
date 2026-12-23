<?php

namespace App\Support;

use Closure;

/**
 * A list of title words, as alert rules, filters and the block list keep them. An entry is {text, whole_word, case}
 * plus `regex: true` for a regular expression. A plain string is found anywhere, whatever its capitals.
 */
final class TitleWords
{
    public const MAX_ENTRIES = 200;

    public const MAX_LENGTH = 200;

    /** Validates one entry of a list. */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $problem = self::problem($value);
            if ($problem !== null) {
                $fail($problem);
            }
        };
    }

    /** What is wrong with an entry; null when nothing is. */
    public static function problem(mixed $entry): ?string
    {
        $text = is_array($entry) && array_key_exists('text', $entry) ? $entry['text'] ?? '' : $entry;
        $options = is_array($entry) ? [$entry['whole_word'] ?? null, $entry['case'] ?? null, $entry['regex'] ?? null] : [];

        return match (true) {
            ! is_string($text) => 'Title words must be text.',
            mb_strlen($text) > self::MAX_LENGTH => 'Title words can have at most '.self::MAX_LENGTH.' characters.',
            array_filter($options, fn (mixed $option) => $option !== null && ! is_bool($option)) !== [] => 'The options of a title word must be on or off.',
            ($entry['regex'] ?? false) === true && ! TitleMatch::validPattern($text) => "\"{$text}\" is not a valid regular expression.",
            default => null,
        };
    }

    /**
     * Without blanks and duplicates; an entry without options as a plain string.
     *
     * @param  array<int, mixed>|null  $items
     * @return list<string|array{text: string, whole_word: bool, case: bool, regex?: true}>
     */
    public static function normalize(?array $items): array
    {
        return array_map(
            fn (array $p) => $p['whole_word'] || $p['case'] || isset($p['regex']) ? $p : $p['text'],
            self::entries($items, wholeWord: false),
        );
    }

    /**
     * Without blanks and duplicates, every entry with its options.
     *
     * @param  array<int, mixed>|null  $items
     * @param  bool  $wholeWord  for the entries that don't say
     * @return list<array{text: string, whole_word: bool, case: bool, regex?: true}>
     */
    public static function entries(?array $items, bool $wholeWord): array
    {
        $entries = [];
        foreach ($items ?? [] as $item) {
            $options = is_array($item) ? $item : ['text' => $item];
            $text = (string) ($options['text'] ?? '');
            $regex = (bool) ($options['regex'] ?? false);
            $key = $regex ? "/{$text}/" : self::key($text);
            if (self::key($text) !== '') {
                $entries[$key] ??= [
                    'text' => $text,
                    'whole_word' => ! $regex && ($options['whole_word'] ?? $wholeWord),
                    'case' => (bool) ($options['case'] ?? false),
                    ...($regex ? ['regex' => true] : []),
                ];
            }
        }

        return array_values($entries);
    }

    /** @param  array<int, string|array{text: string, whole_word?: bool, case?: bool, regex?: bool}>  $entries */
    public static function inTitle(string $title, array $entries): bool
    {
        if (Text::containsAny($title, array_filter($entries, is_string(...)))) {
            return true;
        }

        foreach (array_filter($entries, is_array(...)) as $entry) {
            $text = (string) ($entry['text'] ?? '');
            $case = (bool) ($entry['case'] ?? false);

            if (($entry['regex'] ?? false) ? TitleMatch::matches($title, $text, $case) : TitleMatch::contains($title, $text, (bool) ($entry['whole_word'] ?? false), $case)) {
                return true;
            }
        }

        return false;
    }

    /** What makes two words the same. */
    public static function key(string $text): string
    {
        return trim(TitleMatch::clean($text));
    }
}
