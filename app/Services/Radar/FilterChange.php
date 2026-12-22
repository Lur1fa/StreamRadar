<?php

namespace App\Services\Radar;

use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\SyncService;
use Closure;
use Illuminate\Support\Collection;

/** Changes to an account's filters, blocks or followed channels show in its matches at once, not at the next sync. */
final class FilterChange
{
    public function __construct(private SyncService $sync) {}

    /**
     * Run $change, drop the kept streams that no longer pass, and once the response is sent fetch what newly passes:
     * the categories whose filters are different now, or everything after an unblock, which can bring back any stream.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public function apply(User $user, Closure $change): mixed
    {
        $filters = self::categories($user)->map->effectiveFilters();
        $blocks = BlacklistRule::ownedBy($user)->pluck('id');
        $channels = TrackedChannel::ownedBy($user)->pluck('user_login');

        $result = $change();
        KeptStreams::prune($user);

        $unblocked = $blocks->diff(BlacklistRule::ownedBy($user)->pluck('id'))->isNotEmpty();
        $categories = self::categories($user)->filter(fn (Category $category) => $unblocked || $category->effectiveFilters() !== $filters->get($category->id));
        $fetchChannels = $unblocked || TrackedChannel::ownedBy($user)->pluck('user_login')->diff($channels)->isNotEmpty();

        if ($categories->isNotEmpty() || $fetchChannels) {
            defer(function () use ($user, $categories, $fetchChannels) {
                $categories->each(fn (Category $category) => rescue(fn () => $this->sync->syncCategory($category, silentAlerts: true), report: false));
                if ($fetchChannels) {
                    rescue(fn () => $this->sync->syncTrackedChannels($user, silentAlerts: true), report: false);
                }
            });
        }

        return $result;
    }

    /** @return Collection<int, Category> by id */
    private static function categories(User $user): Collection
    {
        return Category::ownedBy($user)->where('is_active', true)->get()->keyBy('id');
    }
}
