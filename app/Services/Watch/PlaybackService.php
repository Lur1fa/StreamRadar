<?php

namespace App\Services\Watch;

use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Playback tokens and the usher master playlist of a live channel. One token
 * per channel is shared by everyone watching it and replaced before it expires.
 * The token is asked for as the channel's active player type (PlayerTypes), and
 * the cached master records that type as its source.
 */
class PlaybackService
{
    private const USHER = 'https://usher.ttvnw.net/api/v2/channel/hls/%s.m3u8';

    private const MAX_CACHE_SECONDS = 600;

    private const EXPIRY_MARGIN_SECONDS = 60;

    public function __construct(private TwitchGqlService $twitch, private PlayerTypes $playerTypes) {}

    /**
     * @return list<Variant>
     *
     * @throws ChannelOffline|PlaybackForbidden|TwitchUnavailable
     */
    public function liveVariants(string $login, bool $refresh = false): array
    {
        $key = $this->masterKey($login);
        $source = $this->playerTypes->active($login);

        // A master fetched as another player type is stale: the channel has switched.
        $cached = $refresh ? null : Cache::get($key);
        if (is_array($cached) && is_array($cached['variants'] ?? null) && ($cached['source'] ?? null) === $source) {
            return array_map(fn (array $v) => new Variant(...$v), $cached['variants']);
        }

        [$playerType, $platform] = explode('/', $source, 2) + [1 => ''];
        $token = $this->twitch->streamPlaybackToken($login, bin2hex(random_bytes(16)), $playerType, $platform);
        $value = json_decode($token['value'], true);
        if (! is_array($value)) {
            throw new TwitchUnavailable('Unreadable playback token');
        }
        if (($value['authorization']['forbidden'] ?? false) === true) {
            throw new PlaybackForbidden((string) ($value['authorization']['reason'] ?? ''));
        }

        $response = $this->get(sprintf(self::USHER, rawurlencode($login)).'?'.http_build_query([
            'sig' => $token['signature'],
            'token' => $token['value'],
            'allow_source' => 'true',
            'allow_audio_only' => 'true',
            'fast_bread' => 'true',
            'p' => random_int(0, 9999999),
        ]));

        if ($response->status() === 404) {
            throw new ChannelOffline("{$login} is offline");
        }
        if ($response->status() === 403) {
            $code = $response->json('0.error_code');
            throw new PlaybackForbidden(is_string($code) ? $code : 'forbidden');
        }
        if (! $response->successful() || ! str_starts_with(ltrim($response->body(), "\xEF\xBB\xBF"), '#EXTM3U')) {
            throw new TwitchUnavailable("Usher answered {$response->status()}");
        }

        $variants = MasterPlaylist::parse($response->body());
        if ($variants === []) {
            throw new TwitchUnavailable('Usher returned no variants');
        }

        $ttl = min(self::MAX_CACHE_SECONDS, (int) ($value['expires'] ?? 0) - self::EXPIRY_MARGIN_SECONDS - now()->timestamp);
        if ($ttl > 0) {
            Cache::put($key, ['source' => $source, 'variants' => array_map(fn (Variant $v) => (array) $v, $variants)], $ttl);
        }

        return $variants;
    }

    /** The player type (`type/platform`) of the channel's cached master, if one is cached. */
    public function liveSource(string $login): ?string
    {
        $cached = Cache::get($this->masterKey($login));
        $source = is_array($cached) ? ($cached['source'] ?? null) : null;

        return is_string($source) ? $source : null;
    }

    private function masterKey(string $login): string
    {
        return "watch:live:{$login}:master";
    }

    /**
     * The master playlist for the player: each variant points at
     * "{$urlPrefix}/{name}.m3u8" (e.g. /watch/live/{login}).
     *
     * @param  list<Variant>  $variants
     */
    public function renderMaster(string $urlPrefix, array $variants): string
    {
        $out = ['#EXTM3U'];
        foreach ($variants as $v) {
            $attributes = ['BANDWIDTH='.$v->bandwidth];
            if ($v->resolution !== null) {
                $attributes[] = 'RESOLUTION='.$v->resolution;
            }
            if ($v->codecs !== null) {
                $attributes[] = 'CODECS="'.$v->codecs.'"';
            }
            if ($v->frameRate !== null) {
                $attributes[] = 'FRAME-RATE='.number_format($v->frameRate, 3, '.', '');
            }
            $attributes[] = 'NAME="'.$v->name.'"';

            $out[] = '#EXT-X-STREAM-INF:'.implode(',', $attributes);
            $out[] = "{$urlPrefix}/{$v->name}.m3u8";
        }

        return implode("\n", $out)."\n";
    }

    /**
     * GET a Twitch video URL (usher, playlists, chunks) with nothing but the
     * fixed User-Agent and without following redirects.
     *
     * @throws TwitchUnavailable when Twitch cannot be reached
     */
    public function get(string $url): Response
    {
        try {
            return Http::withHeaders(['User-Agent' => config('relay.user_agent')])
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(10)
                ->get($url);
        } catch (ConnectionException $e) {
            throw new TwitchUnavailable('Twitch video request failed', 0, $e);
        }
    }
}
