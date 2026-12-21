<?php

namespace App\Services\Watch;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * The ordered list of Twitch player types tried for live streams (ad
 * avoidance), and the per-channel skips of types that showed ads.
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

    private const GENERATION_KEY = 'watch:player-types:gen';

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
     * The saved list, with the final fallback appended when missing.
     *
     * @return list<string>
     */
    public function list(): array
    {
        $list = self::normalise((string) Setting::get('twitch_player_types', ''));

        if (! in_array(self::FINAL, $list, true)) {
            $list[] = self::FINAL;
        }

        return $list;
    }

    /** The first entry that is not skipped for the channel. */
    public function active(string $login): string
    {
        foreach ($this->list() as $entry) {
            if ($entry === self::FINAL || ! Cache::has($this->skipKey($login, $entry))) {
                return $entry;
            }
        }

        return self::FINAL;
    }

    /** Skip a type for the channel for an hour. The final fallback is never skipped. */
    public function skip(string $login, string $entry): void
    {
        if ($entry === self::FINAL) {
            return;
        }

        Cache::put($this->skipKey($login, $entry), true, self::SKIP_SECONDS);
        Cache::put($this->switchedKey($login), now()->getTimestamp(), self::SKIP_SECONDS * 2);

        if ($this->active($login) === self::FINAL) {
            Cache::put($this->cascadeKey($login), true, self::SKIP_SECONDS);
        }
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

    public function clearChannel(string $login): void
    {
        foreach ($this->list() as $entry) {
            Cache::forget($this->skipKey($login, $entry));
        }
        Cache::forget($this->cascadeKey($login));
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
