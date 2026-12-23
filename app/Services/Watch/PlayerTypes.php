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
 * last resort and is never skipped, so today's behaviour (ad chunks removed,
 * picture frozen) remains when every other type fails.
 */
final class PlayerTypes
{
    public const DEFAULT = 'popout/web,frontpage/web,popout/ios,frontpage/ios,site/web';

    public const FINAL = 'site/web';

    public const SKIP_SECONDS = 3600;

    /** No ad break is expected to last longer. */
    private const BREAK_SECONDS = 180;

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
     * skipped. The skip remembers why: one for an ad ends with the break (see
     * endCascade); one for a failure (a token or usher request) keeps its hour.
     * When the channel lands on the final fallback with an ad skip among its
     * skips, a break has cascaded down the list.
     */
    public function skip(string $login, string $entry, bool $ad): void
    {
        if ($entry === self::FINAL) {
            return;
        }

        Cache::put($this->skipKey($login, $entry), $ad ? self::SKIP_AD : self::SKIP_FAILURE, self::SKIP_SECONDS);
        Cache::put($this->switchedKey($login), now()->getTimestamp(), self::SKIP_SECONDS * 2);

        if ($this->active($login) === self::FINAL && $this->adSkips($login) !== []) {
            Cache::put($this->cascadeKey($login), now()->getTimestamp(), self::SKIP_SECONDS);
        }
    }

    /**
     * Skip a type that failed for the channel and log the switch. When the
     * channel lands on the final fallback, warn (at most once an hour) that the
     * list may need updating.
     *
     * @param  string  $why  e.g. "showed an ad"; nothing from Twitch unredacted
     * @param  bool  $ad  the type showed an ad (rather than failing)
     * @return string the channel's new active type
     */
    public function switchFrom(string $login, string $from, string $why, bool $ad): string
    {
        $this->skip($login, $from, $ad);
        $to = $this->active($login);
        Log::info("Player type {$from} {$why} on {$login}; switching to {$to}");

        if ($to === self::FINAL && Cache::add(self::FINAL_WARNED_KEY, true, self::SKIP_SECONDS)) {
            Log::warning("Channel {$login} fell back to player type ".self::FINAL.', which shows ads (they are removed and the picture freezes). The player-type list in Settings may need updating.');
        }

        return $to;
    }

    /** Unix seconds of the channel's last switch, if any. */
    public function switchedAt(string $login): ?int
    {
        $at = Cache::get($this->switchedKey($login));

        return is_numeric($at) ? (int) $at : null;
    }

    /** True when a break has skipped every type down to the final fallback. */
    public function inCascade(string $login): bool
    {
        return Cache::has($this->cascadeKey($login));
    }

    /**
     * The final fallback's playlist during a cascade. Without ads it means that the break is over, provided the
     * fallback showed the break before. If it never did, the other types may still be showing theirs, and going back
     * to them would cascade again and again: they are left alone until any break must be over.
     */
    public function finalAnswered(string $login, bool $ad): void
    {
        $since = Cache::get($this->cascadeKey($login));
        if ($since === null) {
            return;
        }

        if ($ad) {
            Cache::put($this->cascadeKey($login), self::SKIP_AD, self::SKIP_SECONDS);
        } elseif ($since === self::SKIP_AD || now()->getTimestamp() - $since >= self::BREAK_SECONDS) {
            $this->endCascade($login);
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

    /** @return list<string> the channel's entries skipped for an ad */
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

    private function switchedKey(string $login): string
    {
        return "watch:live:{$login}:switched";
    }
}
