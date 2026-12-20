<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\HistoryEvent;
use App\Models\Setting;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Services\SyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SyncController extends Controller
{
    /**
     * "Sync now" refreshes the signed-in account only; the scheduled sync
     * keeps covering everyone.
     */
    public function trigger(Request $request, SyncService $sync): RedirectResponse
    {
        $result = $sync->syncAccount($request->user());

        return back()->with('success', "Sync complete: {$result->newStreams} new, {$result->updatedStreams} updated, {$result->endedStreams} ended.");
    }

    /**
     * When the scheduled sync last ran and runs next, how the signed-in
     * account's latest sync went, and what it scans and keeps.
     */
    public function status(Request $request): JsonResponse
    {
        $account = $request->user();
        $frequency = Setting::syncFrequencyMinutes();
        $lastSyncAt = Setting::get('last_sync_at');
        $autoSync = Setting::get('auto_sync_enabled', '1') !== '0';

        $next = null;
        if ($lastSyncAt && $autoSync) {
            $next = Carbon::parse($lastSyncAt)->addMinutes($frequency)->toIso8601String();
        }

        $latest = HistoryEvent::ownedBy($account)->ofType(HistoryEvent::SYNC_COMPLETED)->latest('created_at')->latest('id')->first();
        $meta = $latest?->metadata ?? [];

        $error = json_decode((string) Setting::get(SyncService::failureKey($account)), true);
        $failedAt = is_array($error) && isset($error['at']) ? Carbon::parse($error['at']) : null;
        $failed = $failedAt && (! $latest?->created_at || $failedAt->gte($latest->created_at));

        if ($failed) {
            $result = ['status' => 'failed', 'message' => (string) ($error['message'] ?? 'Sync failed.'), 'at' => $failedAt->toIso8601String()];
        } elseif ($latest) {
            $result = [
                'status' => 'ok',
                'message' => sprintf('%d new, %d updated, %d ended', $meta['new'] ?? 0, $meta['updated'] ?? 0, $meta['ended'] ?? 0),
                'at' => $latest->created_at?->toIso8601String(),
            ];
        } else {
            $result = null;
        }

        return response()->json([
            'last_sync_at' => $lastSyncAt,
            'sync_frequency_minutes' => $frequency,
            'next_sync_at' => $next,
            'last_result' => $result,
            'categories_scanned' => Category::ownedBy($account)->where('is_active', true)->count(),
            'channels_scanned' => TrackedChannel::ownedBy($account)->where('is_active', true)->count(),
            'streams_kept' => Stream::ownedBy($account)->count(),
        ]);
    }
}
