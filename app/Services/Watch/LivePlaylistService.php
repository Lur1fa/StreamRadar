<?php

namespace App\Services\Watch;

use App\Services\Relay\VideoRelay;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Per-variant live playlists: one upstream fetch per second per variant,
 * shared by every viewer, rendered with chunk URLs signed for each session.
 */
class LivePlaylistService
{
    private const STATE_TTL = 60;

    private const AD_TTL = 10;

    /** Outlives every quality's state, so no quality ever restarts the channel's numbers. */
    private const NUMBERING_TTL = 120;

    private const MIN_FETCH_INTERVAL = 1.0;

    /** After a failed upstream fetch, serve what we have for this long without retrying. */
    private const FAILURE_BACKOFF = 3.0;

    public function __construct(
        private PlaybackService $playback,
        private VideoRelay $relay,
        private AdDetector $ads,
        private PlayerTypes $playerTypes,
    ) {}

    /** @throws ChannelOffline|PlaybackForbidden|TwitchUnavailable */
    public function variant(string $login, string $variant, string $sessionToken): string
    {
        try {
            $timeline = Cache::lock("watch:live:{$login}:{$variant}:lock", 5)
                ->block(3, fn () => $this->refreshed($login, $variant));
        } catch (LockTimeoutException) {
            // Another request is fetching: show what we have.
            $timeline = LiveTimeline::fromState(Cache::get($this->stateKey($login, $variant))['timeline'] ?? null);
        }

        $now = (int) now()->timestamp;

        try {
            return $timeline->render(fn (string $uri, ?int $listedAt) => $this->relay->chunkUrl($uri, $sessionToken, $this->expiry($listedAt, $now)));
        } catch (InvalidArgumentException) {
            throw new TwitchUnavailable('Upstream chunk URL cannot be relayed');
        }
    }

    /**
     * When a chunk's URL expires. hls.js rejects a playlist reload that lists a
     * known sequence number under a different URL ("media sequence mismatch"),
     * so the expiry is tied to when the chunk was first listed, not to now. A
     * chunk listed for longer than half the lifetime (an ad break holding the
     * window) moves on in half-lifetime steps, so its URL never runs out.
     */
    private function expiry(?int $listedAt, int $now): int
    {
        $ttl = (int) config('relay.live_chunk_ttl');
        if ($listedAt === null) {
            return $now + $ttl;
        }
        $half = max(1, intdiv($ttl, 2));
        $expires = $listedAt + $ttl;
        if ($expires - $now < $half) {
            $expires += (intdiv($now - $listedAt - $half, $half) + 1) * $half;
        }

        return $expires;
    }

    /**
     * The channel's status for the player: the ad break, the player type its
     * master was fetched as (`fallback` on the final type) and the last switch.
     *
     * @return array{ad_break: ?array{remaining: ?int}, source: ?array{player_type: string, platform: string, fallback: bool}, switched_at: ?int}
     */
    public function state(string $login): array
    {
        $ad = Cache::get("watch:live:{$login}:ad");
        $source = $this->playback->liveSource($login);
        if ($source !== null) {
            [$playerType, $platform] = explode('/', $source, 2) + [1 => ''];
            $source = ['player_type' => $playerType, 'platform' => $platform, 'fallback' => $source === PlayerTypes::FINAL];
        }

        return [
            'ad_break' => is_array($ad) ? $ad : null,
            'source' => $source,
            'switched_at' => $this->playerTypes->switchedAt($login),
        ];
    }

    private function refreshed(string $login, string $variant): LiveTimeline
    {
        $key = $this->stateKey($login, $variant);
        $entry = Cache::get($key);
        $timeline = LiveTimeline::fromState(is_array($entry) && is_array($entry['timeline'] ?? null) ? $entry['timeline'] : null);
        $fetchedAt = is_array($entry) && is_numeric($entry['fetched_at'] ?? null) ? (float) $entry['fetched_at'] : 0.0;

        $now = $this->now();
        $failedUntil = is_array($entry) && is_numeric($entry['failed_until'] ?? null) ? (float) $entry['failed_until'] : 0.0;
        if ($now < $failedUntil) {
            // Negative cache: the last attempt failed moments ago; do not hammer upstream.
            if ($timeline->isEmpty()) {
                throw new TwitchUnavailable('Upstream recently failed');
            }

            return $timeline;
        }
        if ($now - $fetchedAt <= self::MIN_FETCH_INTERVAL) {
            return $timeline;
        }

        try {
            $upstream = $this->fetch($login, $variant);
        } catch (TwitchUnavailable $e) {
            // Fail open: keep playing what we have; the player retries.
            $this->putState($login, $key, [
                'fetched_at' => $fetchedAt,
                'failed_until' => $now + self::FAILURE_BACKOFF,
                'timeline' => $timeline->toState(),
            ]);
            if ($timeline->isEmpty()) {
                throw $e;
            }

            return $timeline;
        }

        if ($upstream === null) {
            $state = $timeline->toState();
            $state['ended'] = true;
            $state['ad'] = null;
            $timeline = LiveTimeline::fromState($state);
        } else {
            try {
                $this->ingest($login, $timeline, $upstream);
            } catch (LockTimeoutException) {
                // Another quality is numbering this channel's chunks: keep what we
                // have and leave fetched_at alone, so the next poll tries again.
                if ($timeline->isEmpty()) {
                    throw new TwitchUnavailable('Live numbering busy');
                }

                return $timeline;
            }
        }

        $this->putState($login, $key, ['fetched_at' => $now, 'timeline' => $timeline->toState()]);
        Cache::put("watch:live:{$login}:ad", $timeline->adBreak(), self::AD_TTL);

        return $timeline;
    }

    /**
     * Store a quality's state, and keep the channel's numbering alive with it:
     * the numbering must outlive every timeline that uses its numbers.
     *
     * @param  array<string, mixed>  $entry
     */
    private function putState(string $login, string $key, array $entry): void
    {
        Cache::put($key, $entry, self::STATE_TTL);
        Cache::touch($this->numberingKey($login), self::NUMBERING_TTL);
    }

    /**
     * Ingest under the channel's numbering, so all qualities number chunks alike.
     * Qualities refresh under their own locks; this short per-channel lock keeps
     * two of them from giving out numbers at once.
     *
     * @throws LockTimeoutException when another quality holds the numbering
     */
    private function ingest(string $login, LiveTimeline $timeline, MediaPlaylist $upstream): void
    {
        Cache::lock("watch:live:{$login}:numbering:lock", 3)->block(1, function () use ($login, $timeline, $upstream) {
            $key = $this->numberingKey($login);
            $state = Cache::get($key);
            $numbering = LiveNumbering::fromState(is_array($state) ? $state : null);
            $timeline->ingest($upstream, $this->ads, $numbering);
            Cache::put($key, $numbering->toState(), self::NUMBERING_TTL);
        });
    }

    /**
     * The upstream media playlist, or null when the channel has gone offline.
     *
     * @throws ChannelOffline when the channel never had this variant
     * @throws TwitchUnavailable when the playlist cannot be fetched or read
     */
    private function fetch(string $login, string $variant): ?MediaPlaylist
    {
        try {
            $variants = $this->playback->liveVariants($login);
        } catch (ChannelOffline) {
            return null;
        }
        $response = $this->playback->get($this->variantUrl($variants, $variant));

        if (in_array($response->status(), [403, 404, 410], true)) {
            // The token behind the variant URL has expired or the stream restarted.
            try {
                $variants = $this->playback->liveVariants($login, refresh: true);
            } catch (ChannelOffline) {
                return null;
            }
            $response = $this->playback->get($this->variantUrl($variants, $variant));
        }

        if (! $response->successful()) {
            throw new TwitchUnavailable("Media playlist answered {$response->status()}");
        }

        try {
            return MediaPlaylist::parse($response->body());
        } catch (InvalidArgumentException $e) {
            throw new TwitchUnavailable('Media playlist unreadable', 0, $e);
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

        throw new ChannelOffline("No variant {$name}");
    }

    private function numberingKey(string $login): string
    {
        return "watch:live:{$login}:numbering";
    }

    private function stateKey(string $login, string $variant): string
    {
        return "watch:live:{$login}:{$variant}";
    }

    private function now(): float
    {
        return (float) now()->format('U.u');
    }
}
