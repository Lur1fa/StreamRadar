<?php

namespace App\Services\Chat;

use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class ChatAssets
{
    public const FORMATS = ['webp', 'avif'];

    private const TTL = 3600;

    private const FAILED_TTL = 300;

    /** The effect bits of FrankerFaceZ's `modifier_flags`; see emoteEffects.ts. */
    private const FFZ_EFFECTS = 0x1FFFE;

    /** Names that would collide with Object.prototype members once emitted as JS object keys. */
    private const RESERVED_NAMES = [
        '__proto__', 'prototype', 'constructor', 'toString', 'toLocaleString', 'valueOf', 'hasOwnProperty',
        'isPrototypeOf', 'propertyIsEnumerable', '__defineGetter__', '__defineSetter__', '__lookupGetter__', '__lookupSetter__',
    ];

    public function __construct(private TwitchGqlService $twitch, private ImageRelay $images) {}

    /** @return array{url: ?string, url2: ?string} a Twitch emote's relayed images, 1x and 2x */
    public static function twitchEmote(ImageRelay $images, string $id): array
    {
        $base = "https://static-cdn.jtvnw.net/emoticons/v2/{$id}/default/dark";

        return ['url' => $images->url("{$base}/1.0"), 'url2' => $images->url("{$base}/2.0")];
    }

    /** @return array<string, string> "{set}/{version}" => relayed url */
    public function badges(string $channelId): array
    {
        return Cache::remember("chat:badges:{$channelId}", self::TTL, function () use ($channelId) {
            $sets = $this->twitch->getBadges($channelId);
            $out = [];
            foreach ([$sets['global'], $sets['channel']] as $list) {
                foreach ($list as $b) {
                    $url = is_string($b['imageURL'] ?? null) ? $this->images->url($b['imageURL']) : null;
                    if ($url !== null) {
                        $out["{$b['setID']}/{$b['version']}"] = $url;
                    }
                }
            }

            return $out;
        });
    }

    /**
     * Emote name => relayed images: `u` (1x), `u2` (2x), `z` when it is zero-width (drawn over
     * the emote before it), `h` when 7TV does not list it and `fx` when it is a FrankerFaceZ effect
     * for the emote before it (its flags). Each provider is cached on its own
     * (1 h, or 5 min as empty when it failed), so one failing provider never discards the others.
     *
     * @param  string  $format  7TV image format, one of FORMATS
     * @return array<string, array{u: string, u2: ?string, z?: true, h?: true, fx?: int}>
     */
    public function emotes(string $channelId, string $format = 'webp'): array
    {
        $id = rawurlencode($channelId);
        $providers = [
            'ffz-global' => fn () => $this->ffz('https://api.frankerfacez.com/v1/set/global'),
            "ffz-room:{$channelId}" => fn () => $this->ffz("https://api.frankerfacez.com/v1/room/id/{$id}"),
            'bttv-global' => fn () => $this->bttvList('https://api.betterttv.net/3/cached/emotes/global'),
            "bttv-user:{$channelId}" => fn () => $this->bttvUser("https://api.betterttv.net/3/cached/users/twitch/{$id}"),
            "7tv-global:{$format}" => fn () => $this->seventv('https://7tv.io/v3/emote-sets/global', 'emotes', $format),
            "7tv-user:{$channelId}:{$format}" => fn () => $this->seventv("https://7tv.io/v3/users/twitch/{$id}", 'emote_set.emotes', $format),
        ];

        $out = [];
        foreach ($providers as $key => $provider) {
            $out = array_replace($out, $this->cachedProvider("chat:emote-entries:{$key}", $provider));
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function cachedProvider(string $key, callable $provider): array
    {
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $result = $provider();
        } catch (Throwable) {
            $result = null;
        }
        Cache::put($key, $result ?? [], $result === null ? self::FAILED_TTL : self::TTL);

        return $result ?? [];
    }

    /** @return ?array<mixed> null on any failure */
    private function get(string $url): ?array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => config('relay.user_agent')])
                ->withoutRedirecting()
                ->timeout(5)
                ->get($url);

            return $response->successful() && is_array($response->json()) ? $response->json() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array{0: mixed, 1: ?string, 2: ?string, 3?: array<string, bool|int>}>  $emotes  name, 1x, 2x, flags
     * @return array<string, array<string, mixed>>
     */
    private function relayAll(array $emotes): array
    {
        $out = [];
        foreach ($emotes as $emote) {
            [$name, $url, $url2] = $emote;
            $relayed = $this->images->url($url);
            if (is_string($name) && $name !== '' && ! in_array($name, self::RESERVED_NAMES, true) && $relayed !== null) {
                $out[$name] = ['u' => $relayed, 'u2' => $this->images->url($url2), ...array_filter($emote[3] ?? [])];
            }
        }

        return $out;
    }

    private function https(string $url): string
    {
        if (str_starts_with($url, '//')) {
            return "https:{$url}";
        }

        return preg_replace('#^http://#i', 'https://', $url) ?? $url;
    }

    private function ffz(string $url): ?array
    {
        $data = $this->get($url);
        if ($data === null) {
            return null;
        }
        $emotes = [];
        foreach ($data['sets'] ?? [] as $set) {
            foreach ($set['emoticons'] ?? [] as $e) {
                [$u, $u2] = [$e['urls']['1'] ?? null, $e['urls']['2'] ?? null];
                // Modifiers with flag 1 (ffzSpin, ffzW, …) stand for effects, the other flags; their own image is only an icon.
                $flags = ($e['modifier'] ?? false) === true ? (int) ($e['modifier_flags'] ?? 0) : null;
                $zeroWidth = $flags !== null && ($flags & 1) === 0;
                $effects = $flags !== null && ! $zeroWidth ? $flags & self::FFZ_EFFECTS : 0;
                $emotes[] = [$e['name'] ?? null, is_string($u) ? $this->https($u) : null, is_string($u2) ? $this->https($u2) : null, ['z' => $zeroWidth, 'fx' => $effects]];
            }
        }

        return $this->relayAll($emotes);
    }

    private function bttvEmotes(array $list): array
    {
        $emotes = [];
        foreach ($list as $e) {
            if (isset($e['id'], $e['code'])) {
                $base = 'https://cdn.betterttv.net/emote/'.$e['id'];
                $emotes[] = [$e['code'], "{$base}/1x", "{$base}/2x"];
            }
        }

        return $this->relayAll($emotes);
    }

    private function bttvList(string $url): ?array
    {
        $data = $this->get($url);

        return $data === null ? null : $this->bttvEmotes($data);
    }

    private function bttvUser(string $url): ?array
    {
        $data = $this->get($url);

        return $data === null ? null : $this->bttvEmotes(array_merge($data['channelEmotes'] ?? [], $data['sharedEmotes'] ?? []));
    }

    private function seventv(string $url, string $path, string $format): ?array
    {
        $data = $this->get($url);
        if ($data === null) {
            return null;
        }

        return $this->sevenTvEntries((array) data_get($data, $path, []), $format);
    }

    /**
     * @param  array<mixed>  $list  emotes of a 7TV set, as its API gives them
     * @return array<string, array{u: string, u2: ?string, z?: true, h?: true}>
     */
    public function sevenTvEntries(array $list, string $format): array
    {
        $emotes = [];
        foreach ($list as $e) {
            $host = data_get($e, 'data.host.url');
            $base = is_string($host) ? 'https:'.preg_replace('#^https?:#', '', $host) : null;
            $files = array_column((array) data_get($e, 'data.host.files', []), 'name');
            $file = fn (string $size) => in_array("{$size}.{$format}", $files, true) ? "{$size}.{$format}" : "{$size}.webp";
            $emotes[] = [
                $e['name'] ?? null,
                $base === null ? null : "{$base}/{$file('1x')}",
                $base === null ? null : "{$base}/{$file('2x')}",
                [
                    'z' => ((int) ($e['flags'] ?? 0) & 1) !== 0 || ((int) data_get($e, 'data.flags', 0) & 256) !== 0,
                    'h' => data_get($e, 'data.listed') === false,
                ],
            ];
        }

        return $this->relayAll($emotes);
    }
}
