<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AlertService;
use App\Services\SyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * For the start of the container, when nothing can be running. A process that was killed never releases its locks,
 * and alerts and streams would wait until those expire.
 */
class ReleaseLocksCommand extends Command
{
    protected $signature = 'locks:release';

    protected $description = 'Release the locks that a stopped sync left behind (used by the Docker entrypoint)';

    protected $hidden = true;

    public function handle(): int
    {
        foreach (User::query()->pluck('id') as $id) {
            Cache::lock(SyncService::storeLockKey((int) $id))->forceRelease();
            Cache::lock(AlertService::sendLockKey((int) $id))->forceRelease();
        }

        return $this->call('schedule:clear-cache');
    }
}
