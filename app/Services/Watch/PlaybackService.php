<?php

namespace App\Services\Watch;

use App\Services\Relay\VideoRelay;
use App\Services\Twitch\GqlCircuitOpen;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Redactor;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Playback tokens and the usher master playlist of a live channel. One token
 * per channel is shared by everyone watching it and replaced before it expires.
 * The token is asked for as the channel's active player type (PlayerTypes), and
 * the cached master records that type as its source. A token and its master are
 * one session at Twitch, which decides per session which ads it gets.
 */
class PlaybackService
{
    private const USHER = 'https://usher.ttvnw.net/';

    private const MAX_CACHE_SECONDS = 600;

    private const EXPIRY_MARGIN_SECONDS = 60;

    /** Long enough for one pass through the player-type list. */
    private const MASTER_LOCK_SECONDS = 30;

    private const MASTER_LOCK_WAIT_SECONDS = 5;

    /** After every type failed, how long the cached master is served before trying again. */
    private const HOLD_SECONDS = 30;

    public function __construct(private TwitchGqlService $twitch, private PlayerTypes $playerTypes) {}

    /**
     * The qualities for a player that opens the channel. It asks for no playlist without them, so a break that nobody
     * watched to its end must end here too when the final type can't be used.
     *
     * @return list<Variant>
     *
     * @throws ChannelOffline|PlaybackForbidden|TwitchUnavailable
     */
    public function liveVariants(string $login, bool $refresh = false): array
    {
        if ($refresh) {
            // The connection test leaves a running break alone: others may be watching the channel.
            return $this->liveMaster($login, refresh: true)['variants'];
        }

        $refusal = Cache::get($this->refusalKey($login));
        if (is_string($refusal)) {
            throw new PlaybackForbidden($refusal);
        }

        try {
            return $this->liveMaster($login)['variants'];
        } catch (PlaybackForbidden $e) {
            if (! $this->playerTypes->inCascade($login)) {
                throw $e;
            }
            // Without a session nobody waits for the end of the break: start with the first type, as for any channel.
            $this->playerTypes->startOver($login, 'was refused ('.Redactor::message($e->getMessage()).')');

            return $this->liveMaster($login)['variants'];
        } catch (TwitchUnavailable $e) {
            $this->playerTypes->finalFailed($login, 'could not be fetched ('.Redactor::message($e->getMessage()).')');

            throw $e; // One failed token per request, see LivePlaylistService::insteadOfFinal.
        }
    }

    /**
     * The channel's master and the player type it was fetched as.
     *
     * A master is fetched as the channel's active type. When that type's token
     * or usher request fails, the type is skipped and the next one is tried.
     * A refusal (PlaybackForbidden) moves on too, but the refused type is
     * skipped only once a later type answers: when every type is refused, the
     * channel itself is, and the first refusal is thrown with nothing skipped.
     * During a break they are skipped even then: a cached master that showed the
     * ad says that the channel can be watched.
     * When every type fails, or the GraphQL breaker is open (never a type
     * failure), the cached master keeps being served with its own source, as
     * before ad avoidance; with none, the failure is thrown. One request per
     * channel refetches at a time (the master lock).
     *
     * @return array{source: string, variants: list<Variant>}
     *
     * @throws ChannelOffline|PlaybackForbidden|TwitchUnavailable
     */
    public function liveMaster(string $login, bool $refresh = false): array
    {
        $seen = $this->cachedMaster($login);
        if (! $refresh && $seen !== null
            && ($seen['source'] === $this->playerTypes->active($login) || Cache::has($this->holdKey($login)))) {
            return $seen;
        }

        try {
            return Cache::lock($this->masterKey($login).':lock', self::MASTER_LOCK_SECONDS)
                ->block(self::MASTER_LOCK_WAIT_SECONDS, fn () => $this->refetchMaster($login, $refresh, $seen));
        } catch (LockTimeoutException) {
            throw new TwitchUnavailable('Live master is being fetched by another request');
        }
    }

    /**
     * Under the master lock: the master as the first type that answers.
     *
     * @param  array{source: string, variants: list<Variant>}|null  $seen  the cached master before the lock
     * @return array{source: string, variants: list<Variant>}
     *
     * @throws ChannelOffline|PlaybackForbidden|TwitchUnavailable
     */
    private function refetchMaster(string $login, bool $refresh, ?array $seen): array
    {
        $previous = $this->cachedMaster($login);
        if ($previous !== null) {
            // Another request refetched while this one waited for the lock (for a
            // refresh, only a master other than the spent one counts), or it found
            // every type failing and holds the cached master for a while.
            $current = $previous['source'] === $this->playerTypes->active($login);
            if ($refresh ? $current && $previous != $seen : $current || Cache::has($this->holdKey($login))) {
                return $previous;
            }
        }
        // A refresh means the cached master's token is spent: it cannot stand in.
        $standIn = $refresh ? null : $previous;
        $tried = [];
        /** @var array<string, string> $refused refused types (=> redacted reason), skipped once a later type answers */
        $refused = [];
        $firstRefusal = null;

        while (true) {
            $source = $this->playerTypes->active($login, array_keys($refused));
            if ($standIn !== null && $standIn['source'] === $source) {
                // The cached master is the next type's: it answers for the refused ones.
                $this->skipRefused($login, $refused);

                return $standIn;
            }

            try {
                $variants = $this->fetchMaster($login, $source);
                Cache::forget($this->holdKey($login));
                $this->skipRefused($login, $refused);

                return ['source' => $source, 'variants' => $variants];
            } catch (GqlCircuitOpen $e) {
                return $this->standIn($login, $standIn, $e);
            } catch (PlaybackForbidden $e) {
                $firstRefusal ??= $e;
                if ($source === PlayerTypes::FINAL) {
                    return $this->standIn($login, $standIn, $standIn === null ? $firstRefusal : $e, $refused);
                }
                $refused[$source] = Redactor::message($e->getMessage());
            } catch (TwitchUnavailable $e) {
                if ($source === PlayerTypes::FINAL || isset($tried[$source])) {
                    return $this->standIn($login, $standIn, $e, $refused);
                }
                $tried[$source] = true;
                $this->playerTypes->switchFrom($login, $source, 'could not be fetched ('.Redactor::message($e->getMessage()).')', ad: false);
            }
        }
    }

    /**
     * A later type answered: the refusals were the types' own, so skip them.
     *
     * @param  array<string, string>  $refused
     */
    private function skipRefused(string $login, array $refused): void
    {
        foreach ($refused as $entry => $reason) {
            $this->playerTypes->switchFrom($login, $entry, "was refused ({$reason})", ad: false);
        }
    }

    /**
     * Every type failed: keep serving the cached master, and leave the list
     * alone for a while, so polls do not ask Twitch for tokens every second.
     *
     * @param  array{source: string, variants: list<Variant>}|null  $standIn
     * @param  array<string, string>  $refused  refused types (=> reason), skipped if the cached master showed an ad
     * @return array{source: string, variants: list<Variant>}
     */
    private function standIn(string $login, ?array $standIn, TwitchUnavailable|PlaybackForbidden $e, array $refused = []): array
    {
        if ($standIn === null) {
            throw $e;
        }
        if ($this->playerTypes->showedAd($login, $standIn['source'])) {
            $this->skipRefused($login, $refused);
        }
        Cache::put($this->holdKey($login), [
            'refused' => $e instanceof PlaybackForbidden,
            'why' => ($e instanceof PlaybackForbidden ? 'was refused (' : 'could not be fetched (').Redactor::message($e->getMessage()).')',
        ], self::HOLD_SECONDS);

        return $standIn;
    }

    /** @return array{source: string, variants: list<Variant>}|null */
    private function cachedMaster(string $login): ?array
    {
        $cached = Cache::get($this->masterKey($login));
        if (! is_array($cached) || ! is_array($cached['variants'] ?? null) || ! is_string($cached['source'] ?? null)) {
            return null;
        }

        return ['source' => $cached['source'], 'variants' => array_map(fn (array $v) => new Variant(...$v), $cached['variants'])];
    }

    /** @return list<string> the names of the cached master's qualities */
    public function cachedQualities(string $login): array
    {
        return array_map(fn (Variant $v) => $v->name, $this->cachedMaster($login)['variants'] ?? []);
    }

    /** Whether the cached master stands in because the final type was refused, and not because Twitch's API failed. */
    public function standsInForRefusal(string $login): bool
    {
        return (Cache::get($this->holdKey($login))['refused'] ?? false) === true;
    }

    /** Whether the cached master stands in because a token or usher request failed. */
    public function standsInForFailure(string $login): bool
    {
        return (Cache::get($this->holdKey($login))['refused'] ?? null) === false;
    }

    /** Why the cached master stands in for the final type, for the log; null if it doesn't. */
    public function whyStandIn(string $login): ?string
    {
        return Cache::get($this->holdKey($login))['why'] ?? null;
    }

    private function holdKey(string $login): string
    {
        return $this->masterKey($login).':hold';
    }

    /**
     * @return list<Variant>
     *
     * @throws ChannelOffline|PlaybackForbidden|TwitchUnavailable
     */
    private function fetchMaster(string $login, string $source): array
    {
        $master = $this->newMaster($login, $source);
        if ($master === null) {
            $this->forgetMaster($login);
            throw new ChannelOffline("{$login} is offline");
        }
        $this->storeMaster($login, $source, $master);

        return $master['variants'];
    }

    /**
     * A new session of the given type. The cached master stays in use until adopt() replaces it.
     *
     * @return ?array{variants: list<Variant>, ttl: int} null when the channel is offline
     *
     * @throws PlaybackForbidden|TwitchUnavailable
     */
    public function newMaster(string $login, string $source): ?array
    {
        [$playerType, $platform] = PlayerTypes::split($source);
        $token = $this->twitch->streamPlaybackToken($login, bin2hex(random_bytes(16)), $playerType, $platform);

        return $this->usher('api/v2/channel/hls/'.rawurlencode($login).'.m3u8', $token, ['allow_audio_only' => 'true', 'fast_bread' => 'true']);
    }

    /**
     * Everyone watching the channel goes on with this new session, which is free of the ad.
     *
     * @param  array{variants: list<Variant>, ttl: int}  $master
     *
     * @throws LockTimeoutException
     */
    public function adopt(string $login, string $source, array $master): void
    {
        Cache::lock($this->masterKey($login).':lock', self::MASTER_LOCK_SECONDS)
            ->block(self::MASTER_LOCK_WAIT_SECONDS, function () use ($login, $source, $master) {
                $this->playerTypes->readmit($login, $source);
                $this->storeMaster($login, $source, $master);
                Cache::forget($this->holdKey($login));
            });
    }

    /** @param  array{variants: list<Variant>, ttl: int}  $master */
    private function storeMaster(string $login, string $source, array $master): void
    {
        Cache::forget($this->refusalKey($login));
        if ($master['ttl'] > 0) {
            $variants = array_map(fn (Variant $v) => (array) $v, $master['variants']);
            Cache::put($this->masterKey($login), ['source' => $source, 'variants' => $variants], $master['ttl']);
        }
    }

    /**
     * The master playlist usher has for a playback token and the seconds it can be cached; null when there is none.
     *
     * @param  array{value: string, signature: string}  $token
     * @param  array<string, string>  $query
     * @return ?array{variants: list<Variant>, ttl: int}
     *
     * @throws PlaybackForbidden|TwitchUnavailable
     */
    public function usher(string $path, array $token, array $query = []): ?array
    {
        $value = json_decode($token['value'], true);
        if (! is_array($value)) {
            throw new TwitchUnavailable('Unreadable playback token');
        }
        if (($value['authorization']['forbidden'] ?? false) === true) {
            throw new PlaybackForbidden((string) ($value['authorization']['reason'] ?? ''));
        }

        $response = $this->get(self::USHER.$path.'?'.http_build_query([
            'sig' => $token['signature'],
            'token' => $token['value'],
            'allow_source' => 'true',
            ...$query,
            'p' => random_int(0, 9999999),
        ]));

        if ($response->status() === 404) {
            return null;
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

        return [
            'variants' => $variants,
            'ttl' => min(self::MAX_CACHE_SECONDS, (int) ($value['expires'] ?? 0) - self::EXPIRY_MARGIN_SECONDS - now()->timestamp),
        ];
    }

    /**
     * The cached session is spent for one quality, and Twitch refuses a new one: whoever opens the channel next hears
     * why. The session stays for qualities that still play.
     */
    public function noteRefusal(string $login, PlaybackForbidden $e): void
    {
        Cache::put($this->refusalKey($login), $e->getMessage(), self::HOLD_SECONDS);
    }

    private function refusalKey(string $login): string
    {
        return $this->masterKey($login).':refused';
    }

    /** The stream has ended: the next request asks Twitch whether the channel is live. */
    public function forgetMaster(string $login): void
    {
        Cache::forget($this->masterKey($login));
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
     * @throws TwitchUnavailable when Twitch cannot be reached or the URL is not on its video hosts
     */
    public function get(string $url): Response
    {
        if (! VideoRelay::isVideoUrl($url)) {
            throw new TwitchUnavailable('Not a Twitch video URL');
        }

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
