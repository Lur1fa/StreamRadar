<?php

namespace App\Http\Controllers;

use App\Models\AlertRule;
use App\Models\Category;
use App\Models\Stream;
use App\Models\TagFilter;
use App\Models\TrackedChannel;
use App\Rules\TextList;
use App\Rules\TwitchChannel;
use App\Rules\TwitchLanguageList;
use App\Services\AlertService;
use App\Services\Radar\FilterChange;
use App\Services\Radar\KeptStreams;
use App\Services\Relay\ImageRelay;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use App\Services\TwitchUserLookup;
use App\Support\Redactor;
use App\Support\Twitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class TrackingController extends Controller
{
    public function searchCategories(Request $request, TwitchGqlService $twitch, ImageRelay $images): JsonResponse
    {
        $request->validate(['query' => 'required|string|min:1']);

        try {
            $results = $twitch->searchCategories($request->input('query'));
            $trackedIds = Category::ownedBy($request->user())->pluck('twitch_id')->toArray();
            $queryLower = strtolower($request->input('query'));

            $results = array_map(function ($cat) use ($trackedIds, $images) {
                $cat['box_art_url'] = $images->url($cat['box_art_url'] ?? null);
                $cat['is_tracked'] = in_array($cat['id'], $trackedIds);

                return $cat;
            }, $results);

            // Sort: exact match first, then prefix matches, then rest
            usort($results, function ($a, $b) use ($queryLower) {
                $aName = strtolower($a['name']);
                $bName = strtolower($b['name']);
                $aExact = $aName === $queryLower;
                $bExact = $bName === $queryLower;
                if ($aExact !== $bExact) {
                    return $bExact <=> $aExact;
                }
                $aPrefix = str_starts_with($aName, $queryLower);
                $bPrefix = str_starts_with($bName, $queryLower);
                if ($aPrefix !== $bPrefix) {
                    return $bPrefix <=> $aPrefix;
                }

                return strlen($aName) <=> strlen($bName);
            });

            return response()->json($results);
        } catch (\Exception $e) {
            // Every account can search now; keep provider error details in the log.
            Log::warning('Twitch category search failed', ['error' => Redactor::message($e->getMessage())]);

            return response()->json(['error' => 'The Twitch search failed. Please try again.'], 500);
        }
    }

    public function storeCategory(Request $request, SyncService $sync, ImageRelay $images): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'twitch_id' => ['required', 'string', Rule::unique('categories', 'twitch_id')->where('owner_id', $user->id)],
            'name' => 'required|string|max:255',
            'box_art_url' => 'nullable|string',
        ], ['twitch_id.unique' => 'You already follow this category.']);

        // The browser holds relay URLs; the database keeps the Twitch CDN URL.
        $validated['box_art_url'] = $images->unwrap($validated['box_art_url'] ?? null)
            ?? Twitch::boxArtTemplate($validated['twitch_id']);

        $category = Category::createFor($user, [
            ...$validated,
            'is_active' => true,
            'notifications_enabled' => true,
            'use_global_filters' => true,
        ]);

        // Show its streams right away; the scheduled sync catches up if this fails.
        $result = rescue(fn () => $sync->syncCategory($category, silentAlerts: true), null, report: false);

        if ($result === null || ($result['failed'] ?? false)) {
            return back()->with('success', "Following \"{$validated['name']}\". Twitch couldn't be reached, so its streams will appear after the next sync.");
        }

        return back()->with('success', "Following \"{$validated['name']}\" — {$category->streams()->count()} streams found.");
    }

    public function updateCategory(Request $request, Category $category, SyncService $sync): RedirectResponse
    {
        $validated = $request->validate([
            'is_active' => 'sometimes|boolean',
            'notifications_enabled' => 'sometimes|boolean',
            'use_global_filters' => 'sometimes|boolean',
            'min_viewers' => 'nullable|integer|min:0',
            'min_avg_viewers' => 'nullable|integer|min:0',
            'languages' => ['nullable', 'array', new TwitchLanguageList],
            'keywords' => ['nullable', 'array', new TextList],
            'tags' => ['nullable', 'array', new TextList],
            'filter_source' => 'sometimes|string|max:100',
        ]);

        // Keep use_global_filters in sync for backwards compat
        if (isset($validated['filter_source'])) {
            $validated['use_global_filters'] = $validated['filter_source'] === 'global';
        }

        $category->update($validated);

        // Your matches follows the new filters now, not at the next sync: drop what no longer passes, fetch what newly does.
        KeptStreams::prune($request->user());
        if ($category->is_active) {
            rescue(fn () => $sync->syncCategory($category, silentAlerts: true), null, report: false);
        }

        return back()->with('success', "Category \"{$category->name}\" updated.");
    }

    // ── Tag Filters ──────────────────────────────────────────────────

    public function storeTagFilter(Request $request, FilterChange $filters): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'tag' => ['required', 'string', 'max:100', Rule::unique('tag_filters', 'tag')->where('owner_id', $user->id)],
            'min_viewers' => 'nullable|integer|min:0',
            'min_avg_viewers' => 'nullable|integer|min:0',
            'languages' => ['nullable', 'array', new TwitchLanguageList],
            'keywords' => ['nullable', 'array', new TextList],
        ]);

        $filters->apply($user, fn () => TagFilter::createFor($user, $validated));

        return back()->with('success', "Tag filter \"{$validated['tag']}\" created.");
    }

    public function updateTagFilter(Request $request, TagFilter $tagFilter, FilterChange $filters): RedirectResponse
    {
        $validated = $request->validate([
            'min_viewers' => 'nullable|integer|min:0',
            'min_avg_viewers' => 'nullable|integer|min:0',
            'languages' => ['nullable', 'array', new TwitchLanguageList],
            'keywords' => ['nullable', 'array', new TextList],
        ]);

        $filters->apply($request->user(), fn () => $tagFilter->update($validated));

        return back()->with('success', "Tag filter \"{$tagFilter->tag}\" updated.");
    }

    public function destroyTagFilter(Request $request, TagFilter $tagFilter, FilterChange $filters): RedirectResponse
    {
        $tag = $tagFilter->tag;

        $filters->apply($request->user(), function () use ($tagFilter, $tag) {
            // Reset this account's categories using the tag filter back to global
            Category::ownedBy((int) $tagFilter->owner_id)->where('filter_source', "tag:{$tag}")->update([
                'filter_source' => 'global',
                'use_global_filters' => true,
            ]);

            $tagFilter->delete();
        });

        return back()->with('success', "Tag filter \"{$tag}\" removed.");
    }

    public function destroyCategory(Request $request, Category $category): RedirectResponse
    {
        $name = $category->name;
        $followed = KeptStreams::followedLogins($request->user());
        $paused = DB::transaction(function () use ($category, $followed) {
            $paused = AlertRule::loseCategory($category);
            $category->streams()->whereNotIn('user_login', $followed)->delete();
            $category->delete();

            return $paused;
        });

        return back()->with('success', "Unfollowed \"{$name}\".".match ($paused) {
            0 => '',
            1 => ' 1 alert rule that only watched it is paused.',
            default => " {$paused} alert rules that only watched it are paused.",
        });
    }

    public function syncCategory(Request $request, Category $category, SyncService $sync, AlertService $alerts): RedirectResponse
    {
        $result = $sync->syncCategory($category);

        // Twitch did not answer: nothing was fetched, so the kept streams are not stale.
        if ($result['failed'] ?? false) {
            return back()->with('error', "Could not reach Twitch to sync \"{$category->name}\". Your matches are unchanged.");
        }

        // Remove streams from this category that didn't pass filters. Followed channels' streams stay.
        $staleQuery = Stream::ownedBy((int) $category->owner_id)->where('category_id', $category->id)
            ->whereNotIn('user_login', KeptStreams::followedLogins($request->user()));
        if (! empty($result['stream_ids'])) {
            $staleQuery->whereNotIn('twitch_id', $result['stream_ids']);
        }
        $staleQuery->delete();

        $alerts->sendPending($request->user());

        return back()->with('success', "\"{$category->name}\" synced — {$result['new']} new, {$result['updated']} updated.");
    }

    public function storeChannel(Request $request, TwitchUserLookup $lookup, SyncService $sync): RedirectResponse
    {
        $request->validate(['user_login' => ['required', 'string', 'max:255', new TwitchChannel]]);

        $user = $request->user();
        $login = Twitch::loginFrom($request->input('user_login'));

        if (TrackedChannel::ownedBy($user)->where('user_login', $login)->exists()) {
            return back()->with('error', "You already follow \"{$login}\".");
        }

        $userId = $login;
        $userName = $login;
        $avatar = null;

        try {
            $found = $lookup->find($login);
        } catch (\Exception) {
            $found = false; // Twitch did not answer: continue with what we have
        }

        if ($found === null) {
            return back()->with('error', "Channel \"{$login}\" not found on Twitch.");
        }

        if ($found) {
            ['id' => $userId, 'login' => $login, 'display_name' => $userName, 'profile_image_url' => $avatar] = $found;
        }

        // The login may have been normalised by Twitch; check again before inserting.
        if (TrackedChannel::ownedBy($user)->where(fn ($q) => $q->where('user_login', $login)->orWhere('twitch_user_id', $userId))->exists()) {
            return back()->with('error', "You already follow \"{$userName}\".");
        }

        TrackedChannel::createFor($user, [
            'twitch_user_id' => $userId,
            'user_login' => $login,
            'user_name' => $userName,
            'profile_image_url' => $avatar,
        ]);

        // Show its stream right away; the scheduled sync catches up if this fails.
        $result = rescue(fn () => $sync->syncTrackedChannels($user, silentAlerts: true), null, report: false);

        if ($result === null || ($result['failed'] ?? false)) {
            return back()->with('success', "Following \"{$userName}\". Twitch couldn't be reached, so its stream will appear after the next sync if it is live.");
        }

        return back()->with('success', "Following \"{$userName}\".");
    }

    public function destroyChannel(TrackedChannel $channel): RedirectResponse
    {
        return $this->unfollowed($channel);
    }

    public function destroyChannelByLogin(Request $request, string $login): RedirectResponse
    {
        $channel = TrackedChannel::ownedBy($request->user())->where('user_login', strtolower($login))->first();
        if (! $channel) {
            return back()->with('error', 'Channel not found.');
        }

        return $this->unfollowed($channel);
    }

    private function unfollowed(TrackedChannel $channel): RedirectResponse
    {
        return back()
            ->with('success', "Unfollowed \"{$this->untrack($channel)}\".")
            ->with('undo', ['method' => 'post', 'url' => route('tracking.store-channel', [], false), 'data' => ['user_login' => $channel->user_login]]);
    }

    /**
     * Stop tracking a channel, with the owner's streams that only exist
     * because of it (no active tracked category). Returns its name.
     */
    private function untrack(TrackedChannel $channel): string
    {
        Stream::ownedBy((int) $channel->owner_id)->where('user_login', $channel->user_login)
            ->where(function ($q) {
                $q->whereNull('category_id')
                    ->orWhereDoesntHave('category', fn ($c) => $c->where('is_active', true));
            })
            ->delete();

        $channel->delete();

        return (string) $channel->user_name;
    }
}
