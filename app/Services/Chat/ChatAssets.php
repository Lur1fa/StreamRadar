<?php

namespace App\Services\Chat;

use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class ChatAssets
{
    private const TTL = 3600;

    private const FAILED_TTL = 300;

    /** Names that would collide with Object.prototype members once emitted as JS object keys. */
    private const RESERVED_NAMES = [
        '__proto__', 'prototype', 'constructor', 'toString', 'toLocaleString', 'valueOf', 'hasOwnProperty',
        'isPrototypeOf', 'propertyIsEnumerable', '__defineGetter__', '__defineSetter__', '__lookupGetter__', '__lookupSetter__',
    ];

    public function __construct(private TwitchGqlService $twitch, private ImageRelay $images) {}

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
     * Emote name => relayed url. Each provider is cached on its own (1 h, or 5 min
     * as empty when it failed), so one failing provider never discards the others.
     *
     * @return array<string, string>
     */
    public function emotes(string $channelId): array
    {
        $id = rawurlencode($channelId);
        $providers = [
            'ffz-global' => fn () => $this->ffz('https://api.frankerfacez.com/v1/set/global'),
            "ffz-room:{$channelId}" => fn () => $this->ffz("https://api.frankerfacez.com/v1/room/id/{$id}"),
            'bttv-global' => fn () => $this->bttvList('https://api.betterttv.net/3/cached/emotes/global'),
            "bttv-user:{$channelId}" => fn () => $this->bttvUser("https://api.betterttv.net/3/cached/users/twitch/{$id}"),
            '7tv-global' => fn () => $this->seventv('https://7tv.io/v3/emote-sets/global', 'emotes'),
            "7tv-user:{$channelId}" => fn () => $this->seventv("https://7tv.io/v3/users/twitch/{$id}", 'emote_set.emotes'),
        ];

        $out = [];
        foreach ($providers as $key => $provider) {
            $out = array_replace($out, $this->cachedProvider("chat:emotes:{$key}", $provider));
        }

        return $out;
    }

    /** @return array<string, string> */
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

    /** @param list<array{0: mixed, 1: ?string}> $pairs */
    private function relayAll(array $pairs): array
    {
        $out = [];
        foreach ($pairs as [$name, $url]) {
            $relayed = $this->images->url($url);
            if (is_string($name) && $name !== '' && ! in_array($name, self::RESERVED_NAMES, true) && $relayed !== null) {
                $out[$name] = $relayed;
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
        $pairs = [];
        foreach ($data['sets'] ?? [] as $set) {
            foreach ($set['emoticons'] ?? [] as $e) {
                $u = $e['urls']['1'] ?? null;
                $pairs[] = [$e['name'] ?? null, is_string($u) ? $this->https($u) : null];
            }
        }

        return $this->relayAll($pairs);
    }

    private function bttvEmotes(array $list): array
    {
        $pairs = [];
        foreach ($list as $e) {
            if (isset($e['id'], $e['code'])) {
                $pairs[] = [$e['code'], 'https://cdn.betterttv.net/emote/'.$e['id'].'/1x'];
            }
        }

        return $this->relayAll($pairs);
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

    private function seventv(string $url, string $path): ?array
    {
        $data = $this->get($url);
        if ($data === null) {
            return null;
        }
        $pairs = [];
        foreach (data_get($data, $path, []) ?: [] as $e) {
            $host = data_get($e, 'data.host.url');
            $pairs[] = [$e['name'] ?? null, is_string($host) ? 'https:'.preg_replace('#^https?:#', '', $host).'/1x.webp' : null];
        }

        return $this->relayAll($pairs);
    }
}
