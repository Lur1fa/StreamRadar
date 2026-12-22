<?php

namespace App\Services\Radar;

use App\Models\Category;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\Blacklist;

/**
 * What an account's filters, blocks and followed channels let through at one moment. Taken before a change to them,
 * it tells streams that appear because of the change, which should not alert, from those that just went live.
 */
final class RadarSnapshot
{
    /**
     * @param  array<string, array<string, mixed>>  $filters  of the active categories, by Twitch id
     * @param  array<string, true>  $followed  by login
     */
    private function __construct(
        private readonly array $filters,
        private readonly array $followed,
        private readonly Blacklist $blacklist,
    ) {}

    public static function of(User $user): self
    {
        return new self(
            Category::ownedBy($user)->where('is_active', true)->get()->mapWithKeys(fn (Category $c) => [$c->twitch_id => $c->effectiveFilters()])->all(),
            array_fill_keys(array_map('strtolower', TrackedChannel::ownedBy($user)->pluck('user_login')->all()), true),
            Blacklist::for($user),
        );
    }

    /** @return array<string, mixed>|null null when the category was not followed or paused */
    public function filtersOf(Category $category): ?array
    {
        return $this->filters[$category->twitch_id] ?? null;
    }

    public function follows(string $login): bool
    {
        return isset($this->followed[strtolower($login)]);
    }

    /** @param  array<string, mixed>  $stream  Helix-shaped */
    public function letThrough(array $stream, ?int $avgViewers): bool
    {
        if ($this->blacklist->blocks($stream)) {
            return false;
        }

        $login = strtolower($stream['user_login'] ?? '');
        $filters = $this->filters[$stream['game_id'] ?? ''] ?? null;

        return $this->follows($login) || ($filters !== null && StreamFilters::passes($stream, $filters, [$login => $avgViewers]));
    }
}
