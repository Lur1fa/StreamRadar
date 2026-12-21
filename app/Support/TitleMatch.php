<?php

namespace App\Support;

use Normalizer;

/**
 * Finds words in stream titles however they are written: capitals of any alphabet, fancy letters and invisible
 * characters make no difference. The browser's twin is resources/js/utils/titleMatch.ts.
 */
final class TitleMatch
{
    /** A letter or digit, or a mark on one. */
    private const WORD = '[\p{L}\p{N}\p{M}]';

    /** Scripts written without spaces, where a word has no visible edge. */
    private const UNSPACED = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u';

    /** Plain letters, no invisible characters, single spaces, and lower case unless capitals count. */
    public static function clean(string $text, bool $case = false): string
    {
        if (preg_match('/[\x80-\xFF]/', $text) === 1) {
            $plain = Normalizer::normalize($text, Normalizer::FORM_KC);
            if ($plain === false) {
                return $case ? $text : strtolower($text); // Not valid UTF-8.
            }
            $text = (string) preg_replace('/[\p{Cf}\x{FE0F}]+/u', '', $plain);
        }

        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return $case ? $text : mb_convert_case($text, MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * @param  bool  $wholeWord  the phrase may not touch another letter or digit
     * @param  bool  $case  capitals must match
     */
    public static function contains(string $title, string $phrase, bool $wholeWord = false, bool $case = false): bool
    {
        $phrase = trim(self::clean($phrase, $case));
        if ($phrase === '') {
            return false;
        }

        $title = self::clean($title, $case);
        if (! $wholeWord) {
            return str_contains($title, $phrase);
        }

        $before = self::hasEdge(mb_substr($phrase, 0, 1)) ? '(?<!'.self::WORD.')' : '';
        $after = self::hasEdge(mb_substr($phrase, -1)) ? '(?!'.self::WORD.')' : '';

        return preg_match('/'.$before.preg_quote($phrase, '/').$after.'/u', $title) === 1;
    }

    private static function hasEdge(string $char): bool
    {
        return preg_match('/'.self::WORD.'/u', $char) === 1 && preg_match(self::UNSPACED, $char) !== 1;
    }
}
