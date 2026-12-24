<?php

namespace App\Services\Watch;

use App\Services\Relay\VideoRelay;
use App\Services\Twitch\GqlCircuitOpen;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Redactor;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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

    /** For how long one request goes on to further player types. The player loads about 18 s ahead. */
    private const SWITCH_BUDGET = 5.0;

    /** When the last playlist was read. A request can go on to others for some seconds after it began. */
    private float $readAt = 0.0;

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
     * The channel's status for the player: the ad break and the player type its
     * master was fetched as (`fallback` on the final type).
     *
     * @return array{ad_break: ?array{remaining: ?int, ad?: ?int, ads?: ?int}, source: ?array{player_type: string, platform: string, fallback: bool}}
     */
    public function state(string $login): array
    {
        $ad = Cache::get("watch:live:{$login}:ad");
        $source = $this->playback->liveSource($login);
        if ($source !== null) {
            [$playerType, $platform] = PlayerTypes::split($source);
            $source = ['player_type' => $playerType, 'platform' => $platform, 'fallback' => $source === PlayerTypes::FINAL];
        }

        return [
            'ad_break' => is_array($ad) ? $this->adBreakNow($ad) : null,
            'source' => $source,
        ];
    }

    /**
     * A stored ad break with the seconds that are left by now: players load the playlist less often than they ask for
     * the state. Without its number, an ad that has run out can still be followed by another one, so its seconds only
     * reach 0 when the playlist says so.
     *
     * @param  array{remaining: ?int, ad?: ?int, ads?: ?int, at?: float}  $ad
     * @return array{remaining: ?int, ad?: ?int, ads?: ?int}
     */
    private function adBreakNow(array $ad): array
    {
        $since = (int) ($this->now() - ($ad['at'] ?? $this->now()));
        unset($ad['at']);
        if (($ad['remaining'] ?? 0) > 0) {
            $ad['remaining'] = max(isset($ad['ad']) ? 0 : 1, $ad['remaining'] - $since);
        }

        return $ad;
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
            $this->update($login, $variant, $timeline, $now + self::SWITCH_BUDGET);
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
        } catch (LockTimeoutException) {
            // Another quality holds the channel: keep what was read until then
            // and leave fetched_at alone, so the next poll tries again.
            $this->putState($login, $key, ['fetched_at' => $fetchedAt, 'timeline' => $timeline->toState()]);
            if ($timeline->isEmpty()) {
                throw new TwitchUnavailable('Live numbering busy');
            }

            return $timeline;
        }

        $this->putState($login, $key, ['fetched_at' => $now, 'timeline' => $timeline->toState()]);
        $ad = $timeline->adBreak();
        Cache::put("watch:live:{$login}:ad", $ad === null ? null : [...$ad, 'at' => $this->readAt], self::AD_TTL);

        return $timeline;
    }

    /**
     * Bring the timeline up to date. A playlist with an ad is followed at once by the next player type's, so that a
     * break is over before the player has used up what it has loaded.
     *
     * @throws ChannelOffline|TwitchUnavailable|LockTimeoutException
     */
    private function update(string $login, string $variant, LiveTimeline $timeline, float $switchUntil): void
    {
        [$upstream, $source] = $this->fetch($login, $variant);
        $tried = [];
        while ($upstream !== null) {
            if ($upstream->ended) {
                $this->playback->forgetMaster($login);
            }
            $hasAd = AdDetector::hasAd($upstream);
            $this->followAds($login, (string) $source, $hasAd);
            $this->ingest($login, $timeline, $upstream);
            $tried[] = $source;
            if (! $hasAd || $this->now() >= $switchUntil) {
                return;
            }
            if ($source === PlayerTypes::FINAL) {
                // The ads stay listed for a while after the break. The first session was an older one, the others are new.
                $upstream = $timeline->adBreak() === null ? null : $this->withoutAds($login, $variant, array_slice($tried, 1), $switchUntil);
                if ($upstream !== null) {
                    $this->ingest($login, $timeline, $upstream);
                }

                return;
            }

            try {
                // While every type fails, the cached master of one that showed an ad stands in.
                if (in_array($this->playback->liveMaster($login)['source'], $tried, true)) {
                    return;
                }
                [$upstream, $source] = $this->fetch($login, $variant);
            } catch (ChannelOffline|PlaybackForbidden|TwitchUnavailable) {
                return; // What was read stays; the next poll tries again.
            }
        }
        $timeline->end();
    }

    /**
     * During a break on every type: the playlist of a new session that is free of it, which the channel then goes on
     * with. The session that shows the break is kept until then. Otherwise a break at the start of every new session
     * would begin again each time.
     *
     * @param  list<string>  $tried  types whose new session showed the break in this request
     *
     * @throws LockTimeoutException
     */
    private function withoutAds(string $login, string $variant, array $tried, float $until): ?MediaPlaylist
    {
        foreach (array_diff($this->playerTypes->toRetry($login), $tried) as $entry) {
            if ($this->now() >= $until) {
                break;
            }
            try {
                $master = $this->playback->newMaster($login, $entry);
            } catch (GqlCircuitOpen) {
                break;
            } catch (PlaybackForbidden|TwitchUnavailable $e) {
                $this->playerTypes->skip($login, $entry, ad: false);
                $why = ($e instanceof PlaybackForbidden ? 'was refused' : 'could not be fetched').' ('.Redactor::message($e->getMessage()).')';
                Log::info("Player type {$entry} {$why} on {$login}; staying on ".PlayerTypes::FINAL);
                break; // Failures in a row open the circuit breaker for the whole app.
            }
            if ($master === null) {
                break;
            }

            try {
                $response = $this->playback->get($this->variantUrl($master['variants'], $variant));
                $playlist = $response->successful() ? MediaPlaylist::parse($response->body()) : null;
            } catch (ChannelOffline|TwitchUnavailable|InvalidArgumentException) {
                continue;
            }
            if ($playlist !== null && $playlist->segments !== [] && ! AdDetector::hasAd($playlist)) {
                $this->playback->adopt($login, $entry, $master);
                Log::info('Player type '.PlayerTypes::FINAL." showed an ad on {$login}; switching to a new session of {$entry}");

                return $playlist;
            }
        }

        return null;
    }

    /**
     * Switch the channel's player type when its playlist shows an ad: skip the
     * type the playlist came from, so the next fetch reads the next type's
     * master. The final fallback is never passed over; it tells when a cascade (a
     * break that skipped every type) is over. The ad skips are forgotten then,
     * so the next break starts from the top of the list again, while types
     * skipped for failing keep their hour. Ad chunks are still removed on ingest.
     */
    private function followAds(string $login, string $source, bool $hasAd): void
    {
        if ($source === PlayerTypes::FINAL) {
            $this->playerTypes->finalAnswered($login, $hasAd);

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
        $this->readAt = $this->now();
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
