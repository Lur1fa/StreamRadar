<?php

namespace App\Support;

/**
 * Twitch URLs and image templates in one place.
 *
 * Twitch hands out image URLs (thumbnails, box art) as templates with
 * `{width}` and `{height}` placeholders. Replaces the hand-written
 * str_replace() calls in Stream, Category, AlertService, StreamAlertMail
 * and the box-art URL built twice in SyncService.
 */
final class Twitch
{
    public const HOME_URL = 'https://www.twitch.tv/';

    /** Part of the thumbnail URL Twitch serves for a stream that has already ended. */
    public const OFFLINE_THUMBNAIL_MARKER = 'ttv-static/404_preview';

    /** A Twitch login: letters, digits and underscores, at most 25 characters. */
    public const LOGIN_PATTERN = '/^[A-Za-z0-9_]{1,25}$/';

    /** Language codes Twitch's `Language` enum accepts (checked against gql.twitch.tv); anything else fails validation upstream. */
    public const LANGUAGES = [
        'ar', 'asl', 'bg', 'ca', 'cs', 'da', 'de', 'el', 'en', 'es', 'fi', 'fr', 'hi', 'hu', 'id', 'it', 'ja', 'ko',
        'ms', 'nl', 'no', 'pl', 'pt', 'ro', 'ru', 'sk', 'sv', 'th', 'tl', 'tr', 'uk', 'vi', 'zh',
    ];

    /** The login in what a person typed: a login, @login or a twitch.tv address. */
    public static function loginFrom(string $input): string
    {
        $input = trim($input);
        if (preg_match('~^(?:https?://)?(?:www\.|m\.)?twitch\.tv/(\w+)~i', $input, $match)) {
            $input = $match[1];
        }

        return strtolower(ltrim($input, '@'));
    }

    /**
     * The language codes in a query parameter, lower-cased, without doubles. Not only those in LANGUAGES: a stored
     * stream can have another one, such as "other".
     *
     * @return list<string>
     */
    public static function languageCodes(mixed $input): array
    {
        $codes = [];
        foreach ((array) $input as $code) {
            if (is_string($code) && preg_match('/^[a-z]{2,5}$/i', trim($code))) {
                $codes[strtolower(trim($code))] = true;
            }
        }

        return array_keys($codes);
    }

    public static function channelUrl(string $login): string
    {
        return self::HOME_URL.rawurlencode($login);
    }

    public static function videoUrl(string $id): string
    {
        return self::HOME_URL.'videos/'.rawurlencode($id);
    }

    public static function clipUrl(string $slug): string
    {
        return 'https://clips.twitch.tv/'.rawurlencode($slug);
    }

    public static function categoryUrl(string $slug): string
    {
        return self::HOME_URL.'directory/category/'.rawurlencode($slug);
    }

    /**
     * Fill a Twitch image template. Null when there is no template.
     */
    public static function sizedImage(?string $template, int $width, int $height): ?string
    {
        if ($template === null || $template === '') {
            return null;
        }

        return str_replace(['{width}', '{height}'], [(string) $width, (string) $height], $template);
    }

    /**
     * Box-art template of a game, as Twitch's CDN serves it. Null without a game id.
     */
    public static function boxArtTemplate(?string $gameId): ?string
    {
        if (empty($gameId)) {
            return null;
        }

        return 'https://static-cdn.jtvnw.net/ttv-boxart/'.rawurlencode($gameId).'_IGDB-{width}x{height}.jpg';
    }

    /**
     * Turn a sized image URL (`…-440x248.jpg`) into a template (`…-{width}x{height}.jpg`).
     * Null stays null; a URL without a size is returned unchanged.
     */
    public static function templateFromSized(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        return preg_replace('/-\d+x\d+(\.\w+)$/', '-{width}x{height}$1', $url);
    }

    public static function isOfflineThumbnail(?string $url): bool
    {
        return $url !== null && str_contains($url, self::OFFLINE_THUMBNAIL_MARKER);
    }
}
