<?php

namespace App\Services\Watch;

use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Playback tokens, the usher master and the media playlists of a past
 * broadcast. VOD playlists are not ad-filtered (fail open).
 */
class VodPlaybackService
{
    private const FINISHED_TTL = 600;

    private const UNFINISHED_TTL = 10;

    private const RECORDING_TTL = 60;

    public function __construct(private TwitchGqlService $twitch, private PlaybackService $playback) {}

    /**
     * @return list<Variant>
     *
     * @throws PlaybackForbidden|VideoUnavailable|TwitchUnavailable
     */
    public function variants(string $videoId, bool $refresh = false): array
    {
        $key = "watch:vod:v2:{$videoId}:master";

        $cached = $refresh ? null : Cache::get($key);
        if (is_array($cached) && is_array($cached['variants'] ?? null)) {
            return array_map(fn (array $v) => new Variant(...$v), $cached['variants']);
        }

        $token = $this->twitch->videoPlaybackToken($videoId);
        $master = $token === null ? null : $this->playback->usher('vod/v2/'.rawurlencode($videoId).'.m3u8', $token, ['allow_audio_only' => 'true']);
        if ($master === null) {
            throw new VideoUnavailable("Video {$videoId} not found");
        }

        ['variants' => $variants, 'ttl' => $ttl] = $master;
        foreach ($variants as $v) {
            $host = parse_url($v->url, PHP_URL_HOST);
            if (is_string($host) && str_ends_with(strtolower($host), '.playlist.ttvnw.net')) {
                $this->warnWindowedFormat('the master lists variants on '.$host);
                break;
            }
        }

        if ($ttl > 0) {
            Cache::put($key, ['variants' => array_map(fn (Variant $v) => (array) $v, $variants)], $ttl);
        }

        return $variants;
    }

    /**
     * The recording a live stream can be rewound in; null when the channel keeps
     * none or only for subscribers (Twitch then lists restricted qualities).
     *
     * @return ?array{video_id: string, started_at: string}
     *
     * @throws TwitchUnavailable
     */
    public function liveRecording(string $login): ?array
    {
        return Cache::remember("watch:live:{$login}:recording", self::RECORDING_TTL, function () use ($login) {
            $recording = $this->twitch->liveRecording($login);
            $token = $recording === null ? null : $this->twitch->videoPlaybackToken($recording['video_id']);
            $value = json_decode($token['value'] ?? '', true);
            $playable = is_array($value)
                && ($value['authorization']['forbidden'] ?? false) !== true
                && ($value['chansub']['restricted_bitrates'] ?? []) === [];

            // Wrapped: a null result would not be cached.
            return ['recording' => $playable ? $recording : null];
        })['recording'];
    }

    /**
     * The media playlist of one variant and the URL it was fetched from
     * (the base for its relative chunk URIs).
     *
     * @return array{playlist: MediaPlaylist, baseUrl: string}
     *
     * @throws PlaybackForbidden|VideoUnavailable|TwitchUnavailable
     */
    public function media(string $videoId, string $variant): array
    {
        $key = "watch:vod:v2:{$videoId}:{$variant}";

        $cached = Cache::get($key);
        if (is_array($cached) && is_string($cached['body'] ?? null) && is_string($cached['url'] ?? null)) {
            return ['playlist' => MediaPlaylist::parse($cached['body']), 'baseUrl' => $cached['url']];
        }

        $url = $this->variantUrl($this->variants($videoId), $variant);
        $response = $this->playback->get($url);

        if (in_array($response->status(), [403, 404, 410], true)) {
            // The token behind the variant URL has expired.
            $url = $this->variantUrl($this->variants($videoId, refresh: true), $variant);
            $response = $this->playback->get($url);
        }

        if (in_array($response->status(), [403, 404, 410], true)) {
            throw new VideoUnavailable("Media playlist answered {$response->status()}");
        }
        if (! $response->successful()) {
            throw new TwitchUnavailable("Media playlist answered {$response->status()}");
        }

        $body = $response->body();

        try {
            $playlist = MediaPlaylist::parse($body);
        } catch (InvalidArgumentException $e) {
            throw new TwitchUnavailable('Media playlist unreadable', 0, $e);
        }

        if (str_contains($body, '#EXT-X-IVS-TOTALDURATION') || str_contains($body, '#EXT-X-TWITCH-LIVE-SEQUENCE')) {
            $this->warnWindowedFormat('a media playlist is a sliding window');
        }

        Cache::put($key, ['body' => $body, 'url' => $url], $playlist->ended ? self::FINISHED_TTL : self::UNFINISHED_TTL);

        return ['playlist' => $playlist, 'baseUrl' => $url];
    }

    /** Logged at most once an hour so operators can report it without flooding the log. */
    private function warnWindowedFormat(string $detail): void
    {
        try {
            if (Cache::add('watch:vod:windowed-format-warned', true, 3600)) {
                Log::warning("Twitch served the windowed VOD format (IVS); playback will stop after about 30 s: {$detail}.");
            }
        } catch (\Throwable) {
            // A failing cache or log must never break playback.
        }
    }

    /** @param  list<Variant>  $variants */
    private function variantUrl(array $variants, string $name): string
    {
        foreach ($variants as $v) {
            if ($v->name === $name) {
                return $v->url;
            }
        }

        throw new VideoUnavailable("No variant {$name}");
    }
}
