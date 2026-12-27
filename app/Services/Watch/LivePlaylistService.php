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

    /** Longer than a request that waits for a slow playlist, or the notice would come and go. */
    private const AD_TTL = 60;

    /** Outlives every quality's state, so no quality ever restarts the channel's numbers. */
    private const NUMBERING_TTL = 120;

    private const MIN_FETCH_INTERVAL = 1.0;

    /** Longer than a slow fetch (up to 10 s a request), so it is never repeated by the next viewer while it runs. */
    private const FETCH_LOCK_SECONDS = 30;

    /** After a failed upstream fetch, serve what we have for this long without retrying. */
    private const FAILURE_BACKOFF = 3.0;

    /** For how long one request goes on to further player types. The player loads about 18 s ahead. */
    private const SWITCH_BUDGET = 5.0;

    private const SOUND_ONLY = 'audio_only';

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
        $ad = $this->running($login, Cache::get($this->adKey($login)));
        $source = $this->playback->liveSource($login);
        if ($source !== null) {
            [$playerType, $platform] = PlayerTypes::split($source);
            $source = ['player_type' => $playerType, 'platform' => $platform, 'fallback' => $source === PlayerTypes::FINAL];
        }

        return [
            'ad_break' => $ad === null ? null : $this->adBreakNow($ad),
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
        $since = (int) $this->adAge($ad);
        unset($ad['at']);
        if (($ad['remaining'] ?? 0) > 0) {
            $ad['remaining'] = max(isset($ad['ad']) ? 0 : 1, $ad['remaining'] - $since);
        }

        return $ad;
    }

    /**
     * The ad break while no playlist can be read: once the last known ad must be over, nothing tells which one runs.
     * After the last ad of the break, the notice keeps saying that the stream is back soon.
     *
     * @param  array{remaining: ?int, ad?: ?int, ads?: ?int, at?: float}|null  $ad
     * @return array{remaining: ?int, ad?: ?int, ads?: ?int, at?: float}
     */
    private function unreadAdBreak(?array $ad): array
    {
        $over = $ad === null || ($ad['remaining'] ?? 0) <= $this->adAge($ad);
        $last = isset($ad['ad'], $ad['ads']) && $ad['ad'] === $ad['ads'];

        return $over && ! $last ? ['remaining' => null, 'at' => $ad['at'] ?? $this->now()] : $ad;
    }

    /**
     * A stored ad break, or null if it must be over: while nothing can be read, no playlist says so.
     *
     * @return array{remaining: ?int, ad?: ?int, ads?: ?int, at?: float}|null
     */
    private function running(string $login, mixed $ad): ?array
    {
        $running = is_array($ad)
            && ($this->playerTypes->inCascade($login) || $this->adAge($ad) < PlayerTypes::BREAK_SECONDS);

        return $running ? $ad : null;
    }

    /**
     * Seconds since the ad break was read. One stored without its time is old.
     *
     * @param  array{at?: float}  $ad
     */
    private function adAge(array $ad): float
    {
        return $this->now() - ($ad['at'] ?? 0);
    }

    private function inBreak(string $login, LiveTimeline $timeline): bool
    {
        return $this->playerTypes->inCascade($login)
            || $this->running($login, $timeline->adBreak()) !== null
            || $this->running($login, Cache::get($this->adKey($login))) !== null;
    }

    /**
     * A quality that nobody watched before a break has nothing to list: it lists what the closest other one that is up
     * to date does. One that nobody watches anymore is behind, and the timeline prefers what is further along. On an
     * empty playlist the player goes to another quality by itself.
     */
    private function fillInBreak(string $login, string $variant, LiveTimeline $timeline): void
    {
        $wanted = self::rank($variant);
        if (! $timeline->isEmpty() || $wanted === null || $variant === self::SOUND_ONLY || ! $this->inBreak($login, $timeline)) {
            return;
        }
        $others = array_filter($this->playback->cachedQualities($login), fn (string $name) => $name !== self::SOUND_ONLY && self::rank($name) !== null);
        usort($others, fn (string $a, string $b) => abs(self::rank($a)[0] - $wanted[0]) <=> abs(self::rank($b)[0] - $wanted[0]));
        foreach ($others as $other) {
            $timeline->continueFrom(LiveTimeline::fromState(Cache::get($this->stateKey($login, $other))['timeline'] ?? null));
        }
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
            if ($timeline->isEmpty() && ! $this->playerTypes->inCascade($login)) {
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
            $this->fillInBreak($login, $variant, $timeline);
            $this->putState($login, $key, [
                'fetched_at' => $fetchedAt,
                'failed_until' => $now + self::FAILURE_BACKOFF,
                'timeline' => $timeline->toState(),
            ]);
            if ($this->playerTypes->inCascade($login)) {
                // The player waits with the notice. After an error it would give up before the break is over.
                Cache::put($this->adKey($login), $this->unreadAdBreak($timeline->adBreak() ?? Cache::get($this->adKey($login))), self::AD_TTL);

                return $timeline;
            }
            if ($timeline->isEmpty()) {
                throw $e;
            }

            return $timeline;
        } catch (LockTimeoutException) {
            // Another quality holds the channel: keep what was read until then
            // and leave fetched_at alone, so the next poll tries again.
            $this->fillInBreak($login, $variant, $timeline);
            $this->putState($login, $key, ['fetched_at' => $fetchedAt, 'timeline' => $timeline->toState()]);
            if ($timeline->isEmpty() && ! $this->playerTypes->inCascade($login)) {
                throw new TwitchUnavailable('Live numbering busy');
            }

            return $timeline;
        }

        $this->fillInBreak($login, $variant, $timeline);
        $this->putState($login, $key, ['fetched_at' => $now, 'timeline' => $timeline->toState()]);
        Cache::put($this->adKey($login), $timeline->adBreak(), self::AD_TTL);

        return $timeline;
    }

    /**
     * Bring the timeline up to date. A playlist with an ad is followed at once by the next player type's, so that a
     * break is over before the player has used up what it has loaded.
     *
     * @throws ChannelOffline|PlaybackForbidden|TwitchUnavailable|LockTimeoutException
     */
    private function update(string $login, string $variant, LiveTimeline $timeline, float $switchUntil): void
    {
        // The last request can have moved to a type, during a break, whose playlist it had no time for. It can have been
        // for another quality.
        $inBreak = $this->inBreak($login, $timeline);
        $from = null;
        try {
            [$upstream, $source] = $inBreak
                ? $this->fetchUsable($login, $variant, $switchUntil, $from)
                : $this->fetch($login, $variant);
        } catch (PlaybackForbidden|TwitchUnavailable $e) {
            if (! $this->playerTypes->inCascade($login)) {
                throw $e;
            }
            $this->ingest($login, $timeline, $this->insteadOfFinal($login, $variant, $e, $from, $switchUntil));

            return;
        }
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
            if ($this->countsAsFinal($login, $source)) {
                // The ads stay listed for a while after the break. The first session was an older one, the others are new.
                $upstream = $timeline->adBreak() === null ? null : $this->withoutAds($login, $variant, array_slice($tried, 1), $switchUntil, $source === PlayerTypes::FINAL ? 'showed an ad' : (string) $this->playback->whyStandIn($login));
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
                [$upstream, $source] = $this->fetchUsable($login, $variant, $switchUntil);
            } catch (ChannelOffline|PlaybackForbidden|TwitchUnavailable) {
                return; // What was read stays; the next poll tries again.
            }
        }
        $timeline->end();
    }

    /**
     * Like fetch, for the type a channel moves to during a break: one whose playlist fails or lists nothing is passed
     * over like one that shows an ad, or it would hold the channel although a later type can be free of the break.
     *
     * @param  ?string  $from  as in fetch
     * @return array{0: ?MediaPlaylist, 1: ?string}
     *
     * @throws ChannelOffline|PlaybackForbidden|TwitchUnavailable when no type is left, the time is up, or another request has changed the type
     */
    private function fetchUsable(string $login, string $variant, float $until, ?string &$from = null): array
    {
        while (true) {
            try {
                [$upstream, $source] = $this->fetch($login, $variant, $from);
                if ($upstream === null || $upstream->segments !== [] || $upstream->ended || $source === PlayerTypes::FINAL) {
                    return [$upstream, $source];
                }
                $failure = new TwitchUnavailable('Media playlist lists nothing');
            } catch (ChannelOffline|TwitchUnavailable $e) {
                $failure = $e;
            }

            // Without a type, no playlist was asked for. One that isn't active stands in while every type fails, or
            // another quality has already switched away from it. An unknown quality says nothing about the type.
            if ($from === null || $from === PlayerTypes::FINAL || $from !== $this->playerTypes->active($login) || ! $this->exists($login, $variant)) {
                throw $failure;
            }
            $this->playerTypes->switchFrom($login, $from, 'has no usable playlist ('.Redactor::message($failure->getMessage()).')', ad: true);
            if ($this->now() >= $until) {
                throw $failure; // The next request goes on with the type after it.
            }
        }
    }

    /**
     * Whether the channel is on the final type and a playlist is that type's, or that of an older session which stands in
     * because the type was refused. One that stands in after a failed token doesn't count: a failed token ends a round,
     * see withoutAds.
     */
    private function countsAsFinal(string $login, ?string $source): bool
    {
        return $this->playerTypes->active($login) === PlayerTypes::FINAL
            && ($source === PlayerTypes::FINAL || ($source !== null && $this->playback->standsInForRefusal($login)));
    }

    /**
     * The final type can't be used during a break on every other one: the playlist of a new session that is free of it.
     * A refusal counts as a failure here, because the player waits after a failure but gives up after a refusal.
     *
     * @param  ?string  $from  the type whose playlist failed, null if it was the token
     *
     * @throws TwitchUnavailable when no new session is free
     * @throws LockTimeoutException
     */
    private function insteadOfFinal(string $login, string $variant, PlaybackForbidden|TwitchUnavailable $e, ?string $from, float $until): MediaPlaylist
    {
        $reason = Redactor::message($e->getMessage());
        $why = match (true) {
            $e instanceof PlaybackForbidden => "was refused ({$reason})",
            $from === PlayerTypes::FINAL => "has no usable playlist ({$reason})",
            default => $this->playback->whyStandIn($login) ?? "could not be fetched ({$reason})",
        };
        // A failed token ends a round, see withoutAds. A slow failure leaves time for one type, or no round would ever begin.
        $upstream = $e instanceof PlaybackForbidden || $this->countsAsFinal($login, $from)
            ? $this->withoutAds($login, $variant, [], max($until, $this->now() + 1), $why)
            : null;
        if ($upstream === null) {
            $this->playerTypes->finalFailed($login, $why);

            throw $e instanceof TwitchUnavailable ? $e : new TwitchUnavailable('Refused during an ad break', 0, $e);
        }

        return $upstream;
    }

    /**
     * During a break on every type: the playlist of a new session that is free of it, which the channel then goes on
     * with. The session that shows the break is kept until then. Otherwise a break at the start of every new session
     * would begin again each time.
     *
     * @param  list<string>  $tried  types whose new session showed the break in this request
     * @param  string  $why  why the final type is left, for the log; nothing from Twitch unredacted
     *
     * @throws LockTimeoutException
     */
    private function withoutAds(string $login, string $variant, array $tried, float $until, string $why): ?MediaPlaylist
    {
        if (! $this->exists($login, $variant)) {
            return null; // No session has it: leave the round to a quality that exists.
        }
        $entries = array_values(array_diff($this->playerTypes->toRetry($login), $tried));
        /** @var array<string, string> $refused refused types (=> why), skipped once a later type answers */
        $refused = [];

        foreach ($entries as $i => $entry) {
            if ($this->now() >= $until) {
                $this->playerTypes->retryNext($login, array_slice($entries, $i));
                break;
            }
            try {
                $master = $this->playback->newMaster($login, $entry);
            } catch (GqlCircuitOpen) {
                break;
            } catch (PlaybackForbidden $e) {
                $refused[$entry] = 'was refused ('.Redactor::message($e->getMessage()).')';

                continue;
            } catch (TwitchUnavailable $e) {
                $this->skipInBreak($login, $entry, 'could not be fetched ('.Redactor::message($e->getMessage()).')', 'staying on '.PlayerTypes::FINAL);
                break; // Failures in a row open the circuit breaker for the whole app.
            }
            if ($master === null) {
                break;
            }
            foreach ($refused as $type => $reason) {
                $this->skipInBreak($login, $type, $reason, 'asking the next type');
            }
            $refused = [];

            try {
                $response = $this->playback->get($this->variantUrl($master['variants'], $variant));
                $playlist = $response->successful() ? MediaPlaylist::parse($response->body()) : null;
            } catch (ChannelOffline|TwitchUnavailable|InvalidArgumentException) {
                continue;
            }
            if ($playlist !== null && $playlist->segments !== [] && ! AdDetector::hasAd($playlist)) {
                $this->playback->adopt($login, $entry, $master);
                Log::info('Player type '.PlayerTypes::FINAL." {$why} on {$login}; switching to a new session of {$entry}");

                return $playlist;
            }
        }

        return null;
    }

    private function skipInBreak(string $login, string $entry, string $why, string $next): void
    {
        $this->playerTypes->skip($login, $entry, ad: false);
        Log::info("Player type {$entry} {$why} on {$login}; {$next}");
    }

    /**
     * Switch the channel's player type when its playlist shows an ad: skip the
     * type the playlist came from, so the next fetch reads the next type's
     * master. The final fallback is never passed over; it, or a session that
     * stands in for it, tells when a cascade (a break that skipped every type)
     * is over. The ad skips are forgotten then, so the next break starts from
     * the top of the list again, while types skipped for a failed token or usher
     * request keep their hour. Ad chunks are still removed on ingest.
     */
    private function followAds(string $login, string $source, bool $hasAd): void
    {
        if ($this->countsAsFinal($login, $source)) {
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
     * @param  ?string  $from  set to the type whose playlist was read last, also when that fails; null if none was asked for
     * @return array{0: ?MediaPlaylist, 1: ?string}
     *
     * @throws ChannelOffline when the channel has no variant of this kind
     * @throws PlaybackForbidden when every type is refused
     * @throws TwitchUnavailable when the playlist cannot be fetched or read
     */
    private function fetch(string $login, string $variant, ?string &$from = null): array
    {
        $from = null;
        try {
            $master = $this->playback->liveMaster($login);
        } catch (ChannelOffline) {
            return [null, null];
        }
        $from = $master['source'];
        $response = $this->playback->get($this->variantUrl($master['variants'], $variant));

        // A session that stands in after a failed token isn't replaced: that would ask for another token at once. Once the
        // channel has started over with its type, it doesn't stand in anymore.
        $standsIn = $from !== $this->playerTypes->active($login) && $this->playback->standsInForFailure($login);
        if (in_array($response->status(), [403, 404, 410], true) && ! $standsIn) {
            // The token behind the variant URL has expired or the stream restarted.
            $from = null;
            try {
                $master = $this->playback->liveMaster($login, refresh: true);
            } catch (ChannelOffline) {
                return [null, null];
            } catch (PlaybackForbidden $e) {
                if (! $this->playerTypes->inCascade($login)) {
                    $this->playback->noteRefusal($login, $e);
                }
                throw $e;
            }
            $from = $master['source'];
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
     * switch to a type without that quality), the closest lower variant stands
     * in (the closest higher when none is lower, the lowest for sound only), so
     * a viewer is never told "offline" because of a switch.
     *
     * @param  list<Variant>  $variants
     *
     * @throws ChannelOffline when nothing can stand in
     */
    private function variantUrl(array $variants, string $name): string
    {
        foreach ($variants as $v) {
            if ($v->name === $name) {
                return $v->url;
            }
        }

        if ($name === self::SOUND_ONLY) {
            foreach ($variants as $v) {
                if ($v->resolution === null) {
                    return $v->url;
                }
            }
        }

        $wanted = self::rank($name) ?? throw new ChannelOffline("No variant {$name}");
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

    /**
     * The [height, frame rate] in a quality's name (e.g. 720p60), which the others are compared with. The lowest for
     * sound only, null for a name that nothing can stand in for.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function rank(string $name): ?array
    {
        if ($name === self::SOUND_ONLY) {
            return [0, 0];
        }

        return preg_match('/^(\d+)p(\d+)?$/', $name, $m) === 1 ? [(int) $m[1], (int) ($m[2] ?? 30)] : null;
    }

    /** Whether a quality of this name is listed, or another one can stand in for it. */
    private function exists(string $login, string $name): bool
    {
        return self::rank($name) !== null || in_array($name, $this->playback->cachedQualities($login), true);
    }

    private function adKey(string $login): string
    {
        return "watch:live:{$login}:ad";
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
