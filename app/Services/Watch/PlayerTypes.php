<?php

namespace App\Services\Watch;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The ordered list of Twitch player types tried for live streams (ad
 * avoidance), and the per-channel skips of types that showed ads or failed.
 *
 * An entry is `playerType/platform`, e.g. `popout/web`. The first entry that
 * is not skipped for a channel is its active type. `site/web` is always the
 * last resort and is never passed over: its ad chunks are removed, and the
 * picture freezes until the break is over or a new session is free of it.
 */
final class PlayerTypes
{
    public const DEFAULT = 'popout/web,frontpage/web,popout/ios,frontpage/ios,site/web';

    public const FINAL = 'site/web';

    public const SKIP_SECONDS = 3600;

    /** No ad break is expected to last longer. */
    public const BREAK_SECONDS = 180;

    /** Seconds between two rounds of asking the types again during a break on every type. */
    private const RETRY_SECONDS = 10;

    /** What a round had no time for is kept longer than a request that first waits for a slow playlist. */
    private const RETRY_NEXT_SECONDS = 60;

    private const GENERATION_KEY = 'watch:player-types:gen';

    private const SKIP_AD = 'ad';

    private const SKIP_FAILURE = 'failure';

    private const FINAL_WARNED_KEY = 'watch:player-types:final-warned';

    /**
     * Entries of a raw list: trimmed, lower-cased, empty ones dropped. Null or
     * a list without any entry gives the default list.
     *
     * @return list<string>
     */
    public static function normalise(?string $raw): array
    {
        return self::parse($raw) ?: self::parse(self::DEFAULT);
    }

    /**
     * Like normalise, but a blank value gives [] (the Settings form uses this
     * to tell "use the default" from a real list).
     *
     * @return list<string>
     */
    public static function parse(?string $raw): array
    {
        $entries = array_map(fn (string $e) => strtolower(trim($e)), explode(',', (string) $raw));

        return array_values(array_filter($entries, fn (string $e) => $e !== ''));
    }

    public static function validEntry(string $entry): bool
    {
        return preg_match('/^[a-z-]+\/(web|ios|android)$/', $entry) === 1;
    }

    /**
     * An entry's player type and platform.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $entry): array
    {
        [$playerType, $platform] = explode('/', $entry, 2) + [1 => ''];

        return [$playerType, $platform];
    }

    /**
     * The saved list, without malformed entries (the default when none is
     * left), with the final fallback appended when missing.
     *
     * @return list<string>
     */
    public function list(): array
    {
        $list = array_values(array_filter(
            self::normalise((string) Setting::get('twitch_player_types', '')),
            fn (string $entry) => self::validEntry($entry),
        )) ?: self::normalise(self::DEFAULT);

        if (! in_array(self::FINAL, $list, true)) {
            $list[] = self::FINAL;
        }

        return $list;
    }

    /**
     * The first entry that is not skipped for the channel (nor in $except).
     *
     * @param  list<string>  $except  entries to pass over as well (the final fallback never is)
     */
    public function active(string $login, array $except = []): string
    {
        foreach ($this->list() as $entry) {
            if ($entry === self::FINAL || (! in_array($entry, $except, true) && ! Cache::has($this->skipKey($login, $entry)))) {
                return $entry;
            }
        }

        return self::FINAL;
    }

    /**
     * Skip a type for the channel for an hour. The final fallback is never
     * passed over, a failure only keeps it out of toRetry. The skip remembers
     * why: one for an ad, or for a broken playlist during a break, ends with the
     * break (an ad skip below, see endCascade); one for a failure (a token or
     * usher request) keeps its hour, unless the final fallback fails until any
     * break must be over, see startOver.
     * When the channel lands on the final fallback with an ad skip among its
     * skips, a break has cascaded down the list.
     */
    public function skip(string $login, string $entry, bool $ad): void
    {
        if ($entry === self::FINAL) {
            if (! $ad) {
                Cache::put($this->skipKey($login, $entry), self::SKIP_FAILURE, self::SKIP_SECONDS);
            }

            return;
        }

        Cache::put($this->skipKey($login, $entry), $ad ? self::SKIP_AD : self::SKIP_FAILURE, self::SKIP_SECONDS);

        if ($this->active($login) === self::FINAL && $this->adSkips($login) !== []) {
            $this->putCascade($login, showedAd: $this->cascade($login)['ad'] ?? false);
        }
    }

    /**
     * Skip a type that failed for the channel and log the switch. When the
     * channel lands on the final fallback, warn (at most once an hour) that the
     * list may need updating.
     *
     * @param  string  $why  e.g. "showed an ad"; nothing from Twitch unredacted
     * @param  bool  $ad  the skip ends with the break (rather than after an hour)
     * @return string the channel's new active type
     */
    public function switchFrom(string $login, string $from, string $why, bool $ad): string
    {
        $this->skip($login, $from, $ad);
        $to = $this->active($login);
        Log::info("Player type {$from} {$why} on {$login}; switching to {$to}");

        if ($to === self::FINAL && Cache::add(self::FINAL_WARNED_KEY, true, self::SKIP_SECONDS)) {
            Log::warning("Channel {$login} fell back to player type ".self::FINAL.', because every other type showed an ad or failed. If this happens outside ad breaks, the player-type list under Settings → Admin settings → Twitch connection may need updating.');
        }

        return $to;
    }

    /** True during a break that leaves the channel only the final fallback. */
    public function inCascade(string $login): bool
    {
        return Cache::has($this->cascadeKey($login));
    }

    /**
     * The final fallback's playlist during a cascade. Without ads it means that the break is over, provided the
     * fallback showed the break before. If it never did, the other types may still be showing theirs, and going back
     * to them would cascade again and again: they are left alone until any break must be over. An ad on the fallback
     * begins a cascade too, for when the other types were skipped for failures or aren't listed.
     */
    public function finalAnswered(string $login, bool $ad): void
    {
        $cascade = $this->cascade($login);
        if ($cascade === null && ! ($ad && $this->active($login) === self::FINAL)) {
            return;
        }

        if ($ad) {
            $this->putCascade($login, showedAd: true);
        } elseif ($cascade['ad'] || $this->mustBeOver($cascade)) {
            $this->endCascade($login);
        }
    }

    /**
     * The final fallback can't be used during a cascade, so it can't tell when the break is over: the cascade ends once
     * any break must be. Types that failed get another try then too, or this one would hold the channel for their hour.
     */
    public function finalFailed(string $login, string $why): void
    {
        $cascade = $this->cascade($login);
        if ($cascade !== null && $this->mustBeOver($cascade)) {
            $this->startOver($login, $why);
        }
    }

    /**
     * The channel's cascade: whether the final fallback showed the break itself, and when the break was last noticed.
     *
     * @return array{ad: bool, since: int}|null
     */
    private function cascade(string $login): ?array
    {
        $cascade = Cache::get($this->cascadeKey($login));

        return match (true) {
            is_array($cascade) => $cascade,
            // As stored by versions up to 2.1.2, which kept only one of the two. It expires within an hour.
            $cascade === self::SKIP_AD => ['ad' => true, 'since' => 0],
            is_int($cascade) => ['ad' => false, 'since' => $cascade],
            default => null,
        };
    }

    private function putCascade(string $login, bool $showedAd): void
    {
        Cache::put($this->cascadeKey($login), ['ad' => $showedAd, 'since' => now()->getTimestamp()], self::SKIP_SECONDS);
    }

    /** @param  array{ad: bool, since: int}  $cascade */
    private function mustBeOver(array $cascade): bool
    {
        return now()->getTimestamp() - $cascade['since'] >= self::BREAK_SECONDS;
    }

    /**
     * Forget every skip of the channel, so that it starts again from the first type.
     *
     * @param  string  $why  why the final fallback can't be used, for the log; nothing from Twitch unredacted
     */
    public function startOver(string $login, string $why): void
    {
        foreach ($this->list() as $entry) {
            Cache::forget($this->skipKey($login, $entry));
        }
        Cache::forget($this->cascadeKey($login));
        Log::info('Player type '.self::FINAL." {$why} on {$login}; starting again with {$this->active($login)}");
    }

    /**
     * Begin a round: the types to ask for a new session while the final fallback shows a break or can't be used, itself
     * included; none if the last round began less than some seconds ago. Twitch decides per session whether it gets the
     * break, so a new one is often free of it. What the last round had no time for comes first, without a wait.
     *
     * @return list<string>
     */
    public function toRetry(string $login): array
    {
        // The lock gives the rest of a round to one request only.
        $left = Cache::lock($this->retryNextKey($login).':lock', 5)->get(fn () => Cache::pull($this->retryNextKey($login)));
        if ($left === false) {
            return [];
        }
        if (is_array($left)) {
            return $left;
        }
        if (! Cache::add($this->retryKey($login), true, self::RETRY_SECONDS)) {
            return [];
        }

        return Cache::has($this->skipKey($login, self::FINAL)) ? $this->adSkips($login) : [...$this->adSkips($login), self::FINAL];
    }

    /**
     * The round ran out of time before these types: the next request goes on with them.
     *
     * @param  list<string>  $entries
     */
    public function retryNext(string $login, array $entries): void
    {
        Cache::put($this->retryNextKey($login), $entries, self::RETRY_NEXT_SECONDS);
    }

    /** A new session of the type is free of the break: the type is used again. */
    public function readmit(string $login, string $entry): void
    {
        if ($entry !== self::FINAL) {
            Cache::forget($this->skipKey($login, $entry));
            Cache::forget($this->cascadeKey($login));
        } elseif ($this->inCascade($login)) {
            // This session never showed the break, see finalAnswered.
            $this->putCascade($login, showedAd: false);
        }
    }

    /**
     * A cascade ended: forget the channel's ad skips, so the next break starts
     * from the top of the list. Skips for failures keep their hour, or a failing type would be asked
     * for a token again on every poll.
     */
    public function endCascade(string $login): void
    {
        foreach ($this->adSkips($login) as $entry) {
            Cache::forget($this->skipKey($login, $entry));
        }
        Cache::forget($this->cascadeKey($login));
    }

    /** Whether the type is skipped until the break ends: it showed an ad, or its playlist failed during the break. */
    public function showedAd(string $login, string $entry): bool
    {
        return in_array($entry, $this->adSkips($login), true);
    }

    /** @return list<string> the channel's entries whose skip ends with the break */
    private function adSkips(string $login): array
    {
        return array_values(array_filter(
            $this->list(),
            fn (string $entry) => Cache::get($this->skipKey($login, $entry)) === self::SKIP_AD,
        ));
    }

    /** Forget every skip at once (the generation is part of each skip key). */
    public function clearAll(): void
    {
        Cache::forever(self::GENERATION_KEY, $this->generation() + 1);
    }

    private function generation(): int
    {
        return (int) Cache::get(self::GENERATION_KEY, 0);
    }

    private function skipKey(string $login, string $entry): string
    {
        return "watch:live:{$login}:skip:{$this->generation()}:{$entry}";
    }

    private function cascadeKey(string $login): string
    {
        return "watch:live:{$login}:cascade:{$this->generation()}";
    }

    private function retryKey(string $login): string
    {
        return "watch:live:{$login}:retry:{$this->generation()}";
    }

    private function retryNextKey(string $login): string
    {
        return "watch:live:{$login}:retry-next:{$this->generation()}";
    }
}
