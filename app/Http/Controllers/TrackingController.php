<?php

namespace App\Http\Controllers;

use App\Models\AlertRule;
use App\Models\Category;
use App\Models\Setting;
use App\Models\Stream;
use App\Models\TagFilter;
use App\Models\TrackedChannel;
use App\Rules\TextList;
use App\Rules\TitleWordList;
use App\Rules\TwitchChannel;
use App\Rules\TwitchLanguageList;
use App\Rules\ViewerLimit;
use App\Services\AlertService;
use App\Services\Radar\FilterChange;
use App\Services\Radar\KeptStreams;
use App\Services\Radar\RadarSnapshot;
use App\Services\Relay\ImageRelay;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Services\TwitchUserLookup;
use App\Support\Twitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TrackingController extends Controller
{
    public function searchCategories(Request $request, TwitchGqlService $twitch, ImageRelay $images): JsonResponse
    {
        $query = $request->validate(['query' => ['required', 'string', 'max:100']])['query'];

        try {
            $results = $twitch->searchCategories($query);
        } catch (TwitchUnavailable) {
            return response()->json(['error' => 'unavailable'], 503);
        }

        $trackedIds = Category::ownedBy($request->user())->pluck('twitch_id')->all();
        $results = array_map(fn (array $category) => [
            ...$category,
            'box_art_url' => $images->url($category['box_art_url'] ?? null),
            'is_tracked' => in_array($category['id'], $trackedIds, true),
        ], $results);

        // Exact match first, then names that start with the query, then shorter names.
        $query = mb_strtolower($query);
        usort($results, function (array $a, array $b) use ($query) {
            $rank = function (array $category) use ($query) {
                $name = mb_strtolower($category['name']);

                return [$name !== $query, ! str_starts_with($name, $query), mb_strlen($name)];
            };

            return $rank($a) <=> $rank($b);
        });

        return response()->json($results);
    }

    public function storeCategory(Request $request, SyncService $sync, ImageRelay $images): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'twitch_id' => ['required', 'string', Rule::unique('categories', 'twitch_id')->where('owner_id', $user->id)],
            'name' => 'required|string|max:255',
            'box_art_url' => 'nullable|string',
        ], ['twitch_id.unique' => 'You already follow this category.']);

        $max = Setting::maxCategoriesPerAccount();
        if ($max !== null && Category::ownedBy($user)->count() >= $max) {
            return back()->with('error', "You follow {$max} ".Str::plural('category', $max).', the most an account can follow here. Unfollow one first, or ask an administrator to raise the limit.');
        }

        // The browser holds relay URLs; the database keeps the Twitch CDN URL.
        $validated['box_art_url'] = $images->unwrap($validated['box_art_url'] ?? null)
            ?? Twitch::boxArtTemplate($validated['twitch_id']);

        $before = RadarSnapshot::of($user);
        $category = Category::createFor($user, [
            ...$validated,
            'is_active' => true,
            'notifications_enabled' => true,
            'use_global_filters' => true,
        ]);

        // Show its streams right away; the scheduled sync catches up if this fails.
        $result = rescue(fn () => $sync->syncCategory($category, $before), null, report: false);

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
            'min_viewers' => ViewerLimit::rules(),
            'min_avg_viewers' => ViewerLimit::rules(),
            'languages' => ['nullable', 'array', new TwitchLanguageList],
            'keywords' => ['nullable', 'array', new TitleWordList],
            'tags' => ['nullable', 'array', new TextList],
            'filter_source' => 'sometimes|string|max:100',
        ]);

        // Keep use_global_filters in sync for backwards compat
        if (isset($validated['filter_source'])) {
            $validated['use_global_filters'] = $validated['filter_source'] === 'global';
        }

        $before = RadarSnapshot::of($request->user());
        $category->update($validated);

        // Your matches follows the new filters now, not at the next sync: drop what no longer passes, fetch what newly does.
        KeptStreams::prune($request->user());
        if ($category->is_active) {
            rescue(fn () => $sync->syncCategory($category, $before), null, report: false);
        }

        return back()->with('success', "Filters of \"{$category->name}\" saved.");
    }

    // ── Tag Filters ──────────────────────────────────────────────────

    public function storeTagFilter(Request $request, FilterChange $filters): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'tag' => ['required', 'string', 'max:100', Rule::unique('tag_filters', 'tag')->where('owner_id', $user->id)],
            'min_viewers' => ViewerLimit::rules(),
            'min_avg_viewers' => ViewerLimit::rules(),
            'languages' => ['nullable', 'array', new TwitchLanguageList],
            'keywords' => ['nullable', 'array', new TitleWordList],
        ]);

        $filters->apply($user, fn () => TagFilter::createFor($user, $validated));

        return back()->with('success', "Tag filter \"{$validated['tag']}\" saved.");
    }

    public function updateTagFilter(Request $request, TagFilter $tagFilter, FilterChange $filters): RedirectResponse
    {
        $validated = $request->validate([
            'min_viewers' => ViewerLimit::rules(),
            'min_avg_viewers' => ViewerLimit::rules(),
            'languages' => ['nullable', 'array', new TwitchLanguageList],
            'keywords' => ['nullable', 'array', new TitleWordList],
        ]);

        $filters->apply($request->user(), fn () => $tagFilter->update($validated));

        return back()->with('success', "Tag filter \"{$tagFilter->tag}\" saved.");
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

        return back()->with('success', "Tag filter \"{$tag}\" deleted.");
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
        if ($result['failed_languages'] !== []) {
            $staleQuery->whereNotIn('language', $result['failed_languages']);
        }
        $staleQuery->delete();

        $alerts->sendPending($request->user());

        if ($result['failed_languages'] !== []) {
            return back()->with('error', "\"{$category->name}\" synced, but Twitch did not answer for these languages: ".implode(', ', $result['failed_languages']).'. Their streams are unchanged.');
        }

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

        $before = RadarSnapshot::of($user);
        TrackedChannel::createFor($user, [
            'twitch_user_id' => $userId,
            'user_login' => $login,
            'user_name' => $userName,
            'profile_image_url' => $avatar,
        ]);

        // Show its stream right away; the scheduled sync catches up if this fails.
        $result = rescue(fn () => $sync->syncTrackedChannels($user, $before), null, report: false);

        if ($result === null || ($result['failed'] ?? false)) {
            return back()->with('success', "Following \"{$userName}\". Twitch couldn't be reached, so its stream will appear after the next sync if it is live.");
        }

        return back()->with('success', "Following \"{$userName}\".");
    }

    public function destroyChannel(Request $request, string $login): RedirectResponse
    {
        $channel = TrackedChannel::ownedBy($request->user())->where('user_login', strtolower($login))->first();
        if (! $channel) {
            return back()->with('error', 'Channel not found.');
        }

        return back()->with('success', "Unfollowed \"{$this->untrack($channel)}\".");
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
