<?php

namespace App\Services\Radar;

use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\SyncService;
use Closure;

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
        $before = RadarSnapshot::of($user);
        $blocks = BlacklistRule::ownedBy($user)->pluck('id');

        $result = $change();
        KeptStreams::prune($user);

        $unblocked = $blocks->diff(BlacklistRule::ownedBy($user)->pluck('id'))->isNotEmpty();
        $categories = Category::ownedBy($user)->where('is_active', true)->get()
            ->filter(fn (Category $category) => $unblocked || $category->effectiveFilters() !== $before->filtersOf($category));
        $fetchChannels = $unblocked || TrackedChannel::ownedBy($user)->pluck('user_login')->contains(fn (string $login) => ! $before->follows($login));

        if ($categories->isNotEmpty() || $fetchChannels) {
            defer(function () use ($user, $before, $categories, $fetchChannels) {
                $categories->each(fn (Category $category) => rescue(fn () => $this->sync->syncCategory($category, $before), report: false));
                if ($fetchChannels) {
                    rescue(fn () => $this->sync->syncTrackedChannels($user, $before), report: false);
                }
            });
        }

        return $result;
    }
}
