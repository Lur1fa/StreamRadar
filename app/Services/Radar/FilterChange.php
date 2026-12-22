<?php

namespace App\Services\Radar;

use App\Models\Category;
use App\Models\User;
use App\Services\SyncService;
use Closure;
use Illuminate\Support\Collection;

/** Changes to an account's global or tag filters show in its matches at once, not at the next sync. */
final class FilterChange
{
    public function __construct(private SyncService $sync) {}

    /**
     * Run $change, drop the kept streams that no longer pass, and once the response is sent fetch what newly passes,
     * in the categories whose filters are different now.
     */
    public function apply(User $user, Closure $change): void
    {
        $before = self::categories($user)->map->effectiveFilters();
        $change();
        KeptStreams::prune($user);

        $changed = self::categories($user)->filter(fn (Category $category) => $category->effectiveFilters() !== $before->get($category->id));
        if ($changed->isNotEmpty()) {
            defer(fn () => $changed->each(fn (Category $category) => rescue(fn () => $this->sync->syncCategory($category, silentAlerts: true), report: false)));
        }
    }

    /** @return Collection<int, Category> by id */
    private static function categories(User $user): Collection
    {
        return Category::ownedBy($user)->where('is_active', true)->get()->keyBy('id');
    }
}
