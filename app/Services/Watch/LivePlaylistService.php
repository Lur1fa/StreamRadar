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

    /** Longer than a slow fetch (up to 10 s a request), so it is never repeated by the next viewer while it runs. */
    private const FETCH_LOCK_SECONDS = 30;

    /** After a failed upstream fetch, serve what we have for this long without retrying. */
    private const FAILURE_BACKOFF = 3.0;

    /** How long after a player-type switch the break label says "switching to backup stream". */
    private const SWITCHING_SECONDS = 15;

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
            $timeline = Cache::lock("watch:live:{$login}:{$variant}:lock", self::FETCH_LOCK_SECONDS)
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
     * master was fetched as (`fallback` on the final type), the last switch, and
     * whether it is recent (`switching`, by the server's clock; the player
     * reads it only during an ad break).
     *
     * @return array{ad_break: ?array{remaining: ?int}, source: ?array{player_type: string, platform: string, fallback: bool}, switched_at: ?int, switching: bool}
     */
    public function state(string $login): array
    {
        $ad = Cache::get("watch:live:{$login}:ad");
        $source = $this->playback->liveSource($login);
        if ($source !== null) {
            [$playerType, $platform] = PlayerTypes::split($source);
            $source = ['player_type' => $playerType, 'platform' => $platform, 'fallback' => $source === PlayerTypes::FINAL];
        }

        $switchedAt = $this->playerTypes->switchedAt($login);

        return [
            'ad_break' => is_array($ad) ? $ad : null,
            'source' => $source,
            'switched_at' => $switchedAt,
            'switching' => $switchedAt !== null && now()->getTimestamp() - $switchedAt <= self::SWITCHING_SECONDS,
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
            [$upstream, $source] = $this->fetch($login, $variant);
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
            if ($upstream->ended) {
                $this->playback->forgetMaster($login);
            }
            $this->followAds($login, (string) $source, $upstream);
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
     * Switch the channel's player type when its playlist shows an ad: skip the
     * type the playlist came from, so the next fetch reads the next type's
     * master. The final fallback is never skipped; a clean playlist on it ends
     * a cascade (a break that skipped every type): the ad skips are forgotten,
     * so the next break starts from the top of the list again, while types
     * skipped for failing keep their hour. Ad chunks are still removed on ingest.
     */
    private function followAds(string $login, string $source, MediaPlaylist $upstream): void
    {
        $trusted = AdDetector::titlesTrusted($upstream);
        $hasAd = false;
        foreach ($upstream->segments as $s) {
            if (AdDetector::isAd($s, $upstream->dateRanges, $trusted)) {
                $hasAd = true;
                break;
            }
        }

        if ($source === PlayerTypes::FINAL) {
            if (! $hasAd && $this->playerTypes->inCascade($login)) {
                $this->playerTypes->endCascade($login);
            }

            return;
        }

        // Another quality may already have switched away from this type.
        if ($hasAd && $source === $this->playerTypes->active($login)) {
            $this->playerTypes->switchFrom($login, $source, 'showed an ad', ad: true);
        }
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
     * The upstream media playlist and the player type of the master it came
     * from, or [null, null] when the channel has gone offline.
     *
     * @return array{0: ?MediaPlaylist, 1: ?string}
     *
     * @throws ChannelOffline when the channel has no variant of this kind
     * @throws TwitchUnavailable when the playlist cannot be fetched or read
     */
    private function fetch(string $login, string $variant): array
    {
        try {
            $master = $this->playback->liveMaster($login);
        } catch (ChannelOffline) {
            return [null, null];
        }
        $response = $this->playback->get($this->variantUrl($master['variants'], $variant));

        if (in_array($response->status(), [403, 404, 410], true)) {
            // The token behind the variant URL has expired or the stream restarted.
            try {
                $master = $this->playback->liveMaster($login, refresh: true);
            } catch (ChannelOffline) {
                return [null, null];
            }
            $response = $this->playback->get($this->variantUrl($master['variants'], $variant));
        }

        if (! $response->successful()) {
            throw new TwitchUnavailable("Media playlist answered {$response->status()}");
        }

        try {
            return [MediaPlaylist::parse($response->body()), $master['source']];
        } catch (InvalidArgumentException $e) {
            throw new TwitchUnavailable('Media playlist unreadable', 0, $e);
        }
    }

    /**
     * The URL of the named variant. When the master lacks it (a player type
     * switch to a type without that quality), the closest lower variant of the
     * same kind stands in (the closest higher when none is lower), so a viewer
     * is never told "offline" because of a switch.
     *
     * @param  list<Variant>  $variants
     *
     * @throws ChannelOffline when the master has no variant of that kind
     */
    private function variantUrl(array $variants, string $name): string
    {
        foreach ($variants as $v) {
            if ($v->name === $name) {
                return $v->url;
            }
        }

        if ($name === 'audio_only') {
            foreach ($variants as $v) {
                if ($v->resolution === null) {
                    return $v->url;
                }
            }

            throw new ChannelOffline("No variant {$name}");
        }

        // Video: rank by [height, frame rate], from the name (e.g. 720p60) for the one asked for.
        if (preg_match('/^(\d+)p(\d+)?$/', $name, $m) !== 1) {
            throw new ChannelOffline("No variant {$name}");
        }
        $wanted = [(int) $m[1], (int) ($m[2] ?? 30)];
        $lower = $higher = null;
        foreach ($variants as $v) {
            if ($v->resolution === null || preg_match('/^\d+x(\d+)$/', $v->resolution, $r) !== 1) {
                continue;
            }
            $rank = [(int) $r[1], (int) round($v->frameRate ?? 30)];
            if ($rank <= $wanted) {
                if ($lower === null || $rank > $lower[0]) {
                    $lower = [$rank, $v];
                }
            } elseif ($higher === null || $rank < $higher[0]) {
                $higher = [$rank, $v];
            }
        }

        return ($lower ?? $higher ?? throw new ChannelOffline("No variant {$name}"))[1]->url;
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
