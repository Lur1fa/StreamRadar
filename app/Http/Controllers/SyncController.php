<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\HistoryEvent;
use App\Models\Setting;
use App\Models\TrackedChannel;
use App\Services\Radar\KeptStreams;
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
    public function trigger(Request $request, SyncService $sync): RedirectResponse|JsonResponse
    {
        $result = $sync->syncAccount($request->user());
        $ok = $result->failures === [];
        $message = ($ok ? 'Sync complete' : 'Twitch did not answer for '.implode(', ', $result->failures).'. The rest is synced')
            .": {$result->newStreams} new, {$result->updatedStreams} updated, {$result->endedStreams} ended.";

        if ($request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message]);
        }

        return back()->with($ok ? 'success' : 'error', $message);
    }

    /**
     * When the scheduled sync last ran and runs next, how the signed-in
     * account's latest sync went, and what it covers and keeps.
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

        if (is_array($error) && isset($error['message'])) {
            $result = [
                'status' => ($error['status'] ?? 'failed') === 'partial' ? 'partial' : 'failed',
                'message' => (string) $error['message'],
                'at' => $error['at'] ?? null,
            ];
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
            'auto_sync_enabled' => $autoSync,
            'sync_frequency_minutes' => $frequency,
            'next_sync_at' => $next,
            'last_result' => $result,
            'categories_scanned' => Category::ownedBy($account)->where('is_active', true)->count(),
            'channels_scanned' => TrackedChannel::ownedBy($account)->count(),
            // The same streams the All categories badge counts.
            'streams_kept' => KeptStreams::query($account)->count(),
        ]);
    }
}
