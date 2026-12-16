<?php

namespace App\Services\Watch;

use App\Services\Relay\VideoRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/** Playable MP4 sources of a clip, as signed relay URLs. */
class ClipService
{
    private const CACHE_SECONDS = 60;

    public function __construct(private TwitchGqlService $twitch, private VideoRelay $relay) {}

    /**
     * Relay URLs are session-bound and are never cached; only the GraphQL clip is.
     *
     * @return ?array{qualities: list<array{quality: string, frame_rate: float, url: string}>} null for an unknown or forbidden clip
     *
     * @throws TwitchUnavailable
     */
    public function sources(string $slug, string $sessionToken): ?array
    {
        $clip = $this->clip($slug);
        if ($clip === null) {
            return null;
        }

        $token = $clip['token'];
        if ($token['value'] === '' || $token['signature'] === '') {
            throw new TwitchUnavailable('Clip has no playback token');
        }

        $value = json_decode($token['value'], true);
        if (is_array($value) && ($value['authorization']['forbidden'] ?? false) === true) {
            return null;
        }

        // rawurlencode: the browser and nginx's $args see the bytes PHP signed.
        $query = '?sig='.rawurlencode($token['signature']).'&token='.rawurlencode($token['value']);
        $expires = now()->timestamp + (int) config('relay.vod_ttl');

        $qualities = [];
        foreach ($clip['qualities'] as $q) {
            try {
                $url = $this->relay->chunkUrl($q['source_url'].$query, $sessionToken, $expires);
            } catch (InvalidArgumentException $e) {
                throw new TwitchUnavailable('Clip source cannot be relayed', 0, $e);
            }
            $qualities[] = ['quality' => $q['quality'], 'frame_rate' => $q['frame_rate'], 'url' => $url];
        }

        if ($qualities === []) {
            throw new TwitchUnavailable('Clip has no sources');
        }

        // Numeric quality descending; a non-numeric one sorts last (stable).
        usort($qualities, fn (array $a, array $b) => (is_numeric($b['quality']) ? (int) $b['quality'] : -1) <=> (is_numeric($a['quality']) ? (int) $a['quality'] : -1));

        return ['qualities' => $qualities];
    }

    /**
     * The GraphQL clip, cached 60 s by slug and shared with the page. Holds the playback token: never give it to a page.
     *
     * @throws TwitchUnavailable
     */
    public function clip(string $slug): ?array
    {
        $key = 'watch:clip:'.$slug;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $clip = $this->twitch->clip($slug);
        if ($clip !== null) {
            Cache::put($key, $clip, self::CACHE_SECONDS);
        }

        return $clip;
    }
}
