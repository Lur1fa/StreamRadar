<?php

namespace App\Services\Watch;

use App\Services\Relay\VideoRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/** What the player shows on a past broadcast's seek bar: chapters, muted parts and preview pictures. */
class VodExtrasService
{
    private const FINISHED_TTL = 600;

    private const RECORDING_TTL = 60;

    private const PREVIEWS_TTL = 86400;

    private const NO_PREVIEWS_TTL = 600;

    public function __construct(private TwitchGqlService $twitch, private PlaybackService $playback, private VideoRelay $relay) {}

    /**
     * Relay URLs are session-bound and are never cached; what Twitch answers is.
     *
     * @return array{chapters: list<array{start: int, title: string}>, muted: list<array{start: int, end: int}>, previews: ?array<string, mixed>}
     *
     * @throws VideoUnavailable|TwitchUnavailable
     */
    public function extras(string $videoId, string $sessionToken): array
    {
        $key = "watch:vod:extras:{$videoId}";
        $extras = Cache::get($key);
        if (! is_array($extras)) {
            $extras = $this->twitch->videoExtras($videoId) ?? throw new VideoUnavailable("Video {$videoId} not found");
            Cache::put($key, $extras, $extras['recording'] ? self::RECORDING_TTL : self::FINISHED_TTL);
        }

        // Twitch makes the previews when the recording is done.
        $previews = $extras['recording'] || $extras['previews_url'] === null ? null : $this->previews($videoId, $extras['previews_url']);

        return [
            'chapters' => $extras['chapters'],
            'muted' => $extras['muted'],
            'previews' => $previews === null ? null : $this->relayed($previews, $sessionToken),
        ];
    }

    /** @return ?array<string, mixed> the largest set of preview sheets, with absolute image URLs */
    private function previews(string $videoId, string $url): ?array
    {
        $key = "watch:vod:previews:{$videoId}";
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached ?: null;
        }

        $previews = $this->fetchPreviews($url);
        Cache::put($key, $previews ?? false, $previews === null ? self::NO_PREVIEWS_TTL : self::PREVIEWS_TTL);

        return $previews;
    }

    /** @return ?array<string, mixed> */
    private function fetchPreviews(string $url): ?array
    {
        try {
            $response = $this->playback->get($url);
        } catch (TwitchUnavailable) {
            return null;
        }
        $sets = $response->successful() ? json_decode($response->body(), true) : null;

        $best = null;
        foreach (is_array($sets) ? $sets : [] as $set) {
            $numbers = [];
            foreach (['interval', 'width', 'height', 'cols', 'rows', 'count'] as $field) {
                $numbers[$field] = is_numeric($set[$field] ?? null) ? $set[$field] + 0 : 0;
            }
            $images = array_filter(is_array($set['images'] ?? null) ? $set['images'] : [], is_string(...));
            if (min($numbers) > 0 && $images !== [] && $numbers['width'] > ($best['width'] ?? 0)) {
                $folder = substr($url, 0, (int) strrpos($url, '/') + 1);
                $best = $numbers + ['images' => array_map(fn (string $image) => $folder.$image, array_values($images))];
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $previews
     * @return ?array<string, mixed>
     */
    private function relayed(array $previews, string $sessionToken): ?array
    {
        $expires = now()->timestamp + (int) config('relay.vod_ttl');

        try {
            return [...$previews, 'images' => array_map(fn (string $image) => $this->relay->chunkUrl($image, $sessionToken, $expires), $previews['images'])];
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
