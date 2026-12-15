<?php

namespace App\Support;

/** Removes per-viewer and secret values from raw Twitch responses before they are committed as fixtures. */
class FixtureScrubber
{
    public static function scrub(string $text): string
    {
        $rules = [
            '/\b(sig|token|dna)=[^&"\'\s\\\\]+/' => '$1=REDACTED',
            '/(user_ip(?:\\\\?"):\s*\\\\?")[^"\\\\]*/' => '${1}203.0.113.1',
            '/(DATA-ID="USER-IP",VALUE=")[^"]*/' => '${1}203.0.113.1',
            '/(DATA-ID="(?:SERVING-ID|VIDEO-SESSION-ID)",VALUE=")[^"]*/' => '${1}0',
            '/(X-TV-TWITCH-SESSIONID=")[^"]*"/' => '${1}0"',
            '#https://[A-Za-z0-9.\-]*playlist\.ttvnw\.net/trigger/[^\s"\'\\\\]*#' => 'https://example.invalid/trigger',
            '/(signature(?:\\\\?"):\s*\\\\?")[^"\\\\]*/' => '${1}'.str_repeat('0', 40),
        ];

        $text = preg_replace(array_keys($rules), array_values($rules), $text);

        // Signed per-session blobs in URL paths; numbered per call so every URL stays unique.
        $n = 0;

        return preg_replace_callback(
            '#(/v1/(?:playlist|segment)/)[A-Za-z0-9_\-]+#',
            function (array $m) use (&$n) {
                return $m[1].'REDACTED-'.++$n;
            },
            $text,
        );
    }
}
