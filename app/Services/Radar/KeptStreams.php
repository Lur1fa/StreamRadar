<?php

namespace App\Services\Radar;

use App\Models\Category;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Support\Twitch;
use Illuminate\Database\Eloquent\Builder;

/** The streams the radar keeps for one account: its active categories plus its followed channels. */
class KeptStreams
{
    /**
     * @param  array{lang?: mixed, min_viewers?: mixed, hide_mature?: mixed, search?: mixed, sort?: mixed, category_id?: mixed}  $filters
     * @return Builder<Stream>
     */
    public static function query(User $user, array $filters = []): Builder
    {
        $trackedLogins = self::followedLogins($user);

        $query = Stream::with('category')
            ->ownedBy($user)
            ->whereNull('missing_since')
            ->where('thumbnail_url', 'not like', '%'.Twitch::OFFLINE_THUMBNAIL_MARKER.'%')
            ->where(function ($q) use ($trackedLogins) {
                $q->forActiveCategories();
                if (! empty($trackedLogins)) {
                    $q->orWhereIn('user_login', $trackedLogins);
                }
            });

        // One category's streams: a followed channel's stream elsewhere is not a match for it.
        if (filled($filters['category_id'] ?? null)) {
            $query->where('category_id', (int) $filters['category_id']);
        }
        if (filled($filters['lang'] ?? null)) {
            $query->where('language', $filters['lang']);
        }
        if (filled($filters['min_viewers'] ?? null)) {
            $query->where('viewer_count', '>=', (int) $filters['min_viewers']);
        }
        if (($filters['hide_mature'] ?? null) === '1') {
            $query->where('is_mature', false);
        }

        // Search (name, title, tags)
        if (filled($filters['search'] ?? null)) {
            $search = (string) $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('user_name', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhereJsonContains('tags', $search);
            });
        }

        return match ((string) ($filters['sort'] ?? 'viewers_desc')) {
            'viewers_asc' => $query->orderBy('viewer_count', 'asc'),
            'name' => $query->orderBy('user_name', 'asc'),
            'started', 'started_at' => $query->orderBy('started_at', 'desc'),
            default => $query->orderBy('viewer_count', 'desc'),
        };
    }

    /**
     * Kept streams and their summed viewers per active category, for the match badges.
     *
     * @return array<int, array{count: int, viewers: int}> category id => totals
     */
    public static function countsByCategory(User $user): array
    {
        return Stream::ownedBy($user)
            ->whereNull('missing_since')
            ->where('thumbnail_url', 'not like', '%'.Twitch::OFFLINE_THUMBNAIL_MARKER.'%')
            ->whereIn('category_id', Category::ownedBy($user)->where('is_active', true)->select('id'))
            ->selectRaw('category_id, count(*) as total, coalesce(sum(viewer_count), 0) as viewers')
            ->groupBy('category_id')
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->category_id => ['count' => (int) $row->total, 'viewers' => (int) $row->viewers]])
            ->all();
    }

    /** @return list<string> */
    public static function followedLogins(User $user): array
    {
        return TrackedChannel::ownedBy($user)->where('is_active', true)->pluck('user_login')->toArray();
    }
}
