<?php

namespace App\Services;

use App\DTOs\SyncResult;
use App\Models\AlertRule;
use App\Models\Category;
use App\Models\HistoryEvent;
use App\Models\Setting;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\Radar\KeptStreams;
use App\Services\Radar\RadarSnapshot;
use App\Services\Radar\StreamFilters;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Redactor;
use App\Support\Twitch;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tracking belongs to accounts, but Twitch is asked only once: during a full
 * sync every category is fetched a single time no matter how many accounts
 * track it, and the live status of all tracked channels is fetched in one
 * go. Each account then gets its own stream rows, filtered by its own
 * filters and blacklist, with its own alerts and history.
 */
class SyncService
{
    /** What syncCategory() / syncTrackedChannels() return when nothing was stored. */
    private const EMPTY_RESULT = ['new' => 0, 'updated' => 0, 'alerts' => 0, 'stream_ids' => [], 'all_api_ids' => []];

    /** @var array<int, bool> per account: does any active alert need average viewers? */
    private array $alertsNeedAvg = [];

    /** @var array<int, array{categories: int, channels: int, first: string}> account id => Twitch fetches that failed during this collect */
    private array $softFailures = [];

    /** True while a full sync runs and Twitch responses are shared between accounts. */
    private bool $sharing = false;

    /** True while an account is collected; missing avatars are then fetched once at the end. */
    private bool $deferAvatars = false;

    /** @var array<string, array<int, array<string, mixed>>> Twitch category id and sorted languages => live streams */
    private array $sharedCategoryStreams = [];

    /** @var array<string, array<string, mixed>|null> login => its live stream (null when offline), for streams missing from the category scans */
    private array $liveConfirmations = [];

    /** @var array<string, true> logins Twitch could not look up when last asked; their streams stay as they are */
    private array $unknownLogins = [];

    /** @var array<int, array<string, mixed>>|null live streams of every tracked channel of every account */
    private ?array $sharedChannelStreams = null;

    public function __construct(
        private TwitchGqlService $twitch,
        private AlertService $alerts,
        private TwitchTrackerService $tracker,
    ) {}

    /**
     * Sync every account that tracks something (what the scheduler runs).
     */
    public function sync(): SyncResult
    {
        $start = microtime(true);
        $startedAt = now();
        $runs = [];
        $failures = [];

        $this->sharing = true;
        $this->sharedCategoryStreams = [];
        $this->liveConfirmations = [];
        $this->unknownLogins = [];
        $this->sharedChannelStreams = null;

        try {
            $accounts = $this->accountsToSync();
            $this->prefetchTrackedChannels($accounts);

            foreach ($accounts as $account) {
                try {
                    $runs[] = $this->collect($account);
                } catch (Throwable $e) {
                    static::recordFailure($account, $e);
                    $failures[] = 'account '.$account->id;
                    // One account's data must never stop the others from syncing.
                    Log::error('Sync failed for an account', [
                        'account' => $account->id,
                        'exception' => $e::class,
                        'error' => Redactor::message($e->getMessage()),
                    ]);
                    $this->sendAlerts($account);
                }
            }
        } finally {
            $this->sharing = false;
            $this->sharedCategoryStreams = [];
            $this->liveConfirmations = [];
            $this->sharedChannelStreams = null;
        }

        try {
            return $this->finish($runs, $start, $failures);
        } finally {
            Setting::set('last_sync_at', $startedAt->toIso8601String());
        }
    }

    /**
     * Sync one account on demand (the "sync now" button). Always asks Twitch
     * afresh and leaves the schedule of the automatic sync untouched.
     */
    public function syncAccount(User $account): SyncResult
    {
        $start = microtime(true);
        $this->unknownLogins = [];

        try {
            $run = $this->collect($account);
        } catch (Throwable $e) {
            static::recordFailure($account, $e);
            $this->sendAlerts($account);

            throw $e;
        }

        return $this->finish([$run], $start);
    }

    /** Setting key holding an account's latest sync problem ({status, message, at}). */
    public static function failureKey(User|int $account): string
    {
        return 'last_sync_error_'.($account instanceof User ? $account->getKey() : $account);
    }

    /** The account's sync threw. Never raises: it must not mask the original error. */
    public static function recordFailure(User|int $account, Throwable $e): void
    {
        self::writeStatus($account, 'failed', Redactor::message($e->getMessage()) ?: $e::class);
    }

    public static function clearFailure(User|int $account): void
    {
        try {
            Setting::forget(static::failureKey($account));
        } catch (Throwable $e) {
            Log::warning('Could not clear the sync status: '.Redactor::message($e->getMessage()));
        }
    }

    private static function writeStatus(User|int $account, string $status, string $message): void
    {
        try {
            Setting::set(static::failureKey($account), json_encode([
                'status' => $status,
                'message' => $message,
                'at' => now()->toIso8601String(),
            ]));
        } catch (Throwable $e) {
            Log::warning('Could not record the sync status: '.Redactor::message($e->getMessage()));
        }
    }

    private function noteSoftFailure(int $ownerId, string $kind, \Exception $e): void
    {
        $this->softFailures[$ownerId] ??= ['categories' => 0, 'channels' => 0, 'first' => Redactor::message($e->getMessage()) ?: $e::class];
        $this->softFailures[$ownerId][$kind]++;
    }

    /**
     * Accounts that can sign in and track at least one category or channel.
     *
     * @return EloquentCollection<int, User>
     */
    private function accountsToSync(): EloquentCollection
    {
        return User::query()
            ->whereNull('disabled_at')
            ->where(function ($q) {
                $q->whereHas('categories', fn ($c) => $c->where('is_active', true))
                    ->orWhereHas('trackedChannels')
                    // Accounts that stopped tracking still need their remaining streams ended.
                    ->orWhereHas('streams');
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * One request for the tracked channels of all accounts. When it fails,
     * each account falls back to asking for its own channels.
     *
     * @param  EloquentCollection<int, User>  $accounts
     */
    private function prefetchTrackedChannels(EloquentCollection $accounts): void
    {
        $logins = TrackedChannel::query()
            ->whereIn('owner_id', $accounts->modelKeys())
            ->pluck('user_login')
            ->map(fn ($login) => strtolower($login))
            ->unique()
            ->values()
            ->all();

        if ($logins === []) {
            $this->sharedChannelStreams = [];

            return;
        }

        try {
            $this->sharedChannelStreams = $this->streamsByUsers($logins);
        } catch (\Exception $e) {
            Log::error('Failed to fetch tracked channel streams: '.Redactor::message($e->getMessage()));
            $this->sharedChannelStreams = null;
        }
    }

    /**
     * Bring one account's streams up to date and queue the alerts that fired.
     * Sends nothing yet.
     *
     * @return array{account: User, new: int, updated: int, ended: int, alerts: int, failure: ?string}
     */
    private function collect(User $account): array
    {
        $this->deferAvatars = true;
        unset($this->softFailures[$account->id]);

        // Rows kept under older filters go first, whether or not Twitch answers below.
        $pruned = KeptStreams::prune($account);

        try {
            $results = Category::ownedBy($account)->where('is_active', true)->get()
                ->map(fn (Category $category) => $this->syncCategory($category))
                ->push($this->syncTrackedChannels($account))
                ->all();
        } finally {
            $this->deferAvatars = false;
        }

        $result = self::merge($results);
        $failure = null;

        // Fetch errors are tolerated (the run goes on with what Twitch gave), but the status shows them.
        if (isset($this->softFailures[$account->id])) {
            $soft = $this->softFailures[$account->id];
            $what = array_filter([
                $soft['categories'] ? $soft['categories'].' '.($soft['categories'] === 1 ? 'category' : 'categories') : null,
                $soft['channels'] ? ($soft['channels'] > 1 ? $soft['channels'].' channel lookups' : 'the channel lookup') : null,
            ]);
            $failure = implode(' and ', $what);
            self::writeStatus($account, 'partial', $failure.' could not be fetched: '.$soft['first']);
        } else {
            static::clearFailure($account);
        }

        return [
            'account' => $account,
            'new' => $result['new'],
            'updated' => $result['updated'],
            'ended' => $pruned + $this->endMissingStreams($account, $result['stream_ids'], $result['all_api_ids']),
            'alerts' => $result['alerts'],
            'failure' => $failure,
        ];
    }

    /**
     * Remove the account's streams that are no longer in its filtered set.
     * A stream that is still live but now filtered out goes at once; one
     * Twitch no longer lists gets a grace period (API hiccups) before it is
     * recorded as offline.
     *
     * @param  string[]  $keptIds  streams stored in this run
     * @param  string[]  $liveIds  every stream Twitch returned in this run
     * @return int streams removed
     */
    private function endMissingStreams(User $account, array $keptIds, array $liveIds): int
    {
        $missingQuery = Stream::with('category')->ownedBy($account);
        if ($keptIds !== []) {
            $missingQuery->whereNotIn('twitch_id', $keptIds);
        }

        $live = array_flip($liveIds);
        $gracePeriodMinutes = max(3 * Setting::syncFrequencyMinutes(), 3);
        $channelLookupFailed = ($this->softFailures[$account->id]['channels'] ?? 0) > 0;
        $ended = 0;

        $missing = $missingQuery->get();
        $confirmed = $this->confirmedLive($missing->filter(
            fn (Stream $s) => ! isset($live[$s->twitch_id]) && ($s->category || ($s->missing_since && $s->missing_since->diffInMinutes(now()) >= $gracePeriodMinutes)),
        ));

        foreach ($missing as $stream) {
            if (! isset($live[$stream->twitch_id])) {
                $now = $stream->category ? ($confirmed[strtolower($stream->user_login)] ?? null) : null;

                if ($now !== null && ($now['id'] ?? null) === $stream->twitch_id && (string) ($now['game_id'] ?? '') === (string) $stream->category->twitch_id) {
                    // The same broadcast is still live in its category, only below the scanned depth of the listing.
                    if ($this->accountStillWants($stream, $now)) {
                        $stream->update([
                            'viewer_count' => $now['viewer_count'] ?? $stream->viewer_count,
                            'synced_at' => now(),
                            'missing_since' => null,
                        ]);
                    } else {
                        $stream->delete(); // Paused or filtered out since: no offline event, as for a filtered stream.
                        $ended++;
                    }

                    continue;
                }

                // Twitch could not be asked: neither hide nor end the stream.
                if ($confirmed === null || isset($this->unknownLogins[strtolower($stream->user_login)]) || (! $stream->category && ! $stream->missing_since && $channelLookupFailed)) {
                    continue;
                }

                if (! $stream->missing_since) {
                    $stream->update(['missing_since' => now()]);

                    continue;
                }

                if ($stream->missing_since->diffInMinutes(now()) < $gracePeriodMinutes) {
                    continue;
                }

                // Still live in another category: gone from the matches, not offline.
                if (($now['id'] ?? null) !== $stream->twitch_id) {
                    HistoryEvent::createFor($account, ['type' => HistoryEvent::STREAM_OFFLINE, ...HistoryEvent::streamColumns($stream)]);
                }
            }

            $stream->delete();
            $ended++;
        }

        return $ended;
    }

    /**
     * Whether the account still tracks this stream: its category is active and the stream passes the category's filters.
     *
     * @param  array<string, mixed>  $now  the stream as Twitch lists it now
     */
    private function accountStillWants(Stream $stream, array $now): bool
    {
        $category = $stream->category;
        if (! $category || ! $category->is_active) {
            return false;
        }

        if (Blacklist::for((int) $stream->owner_id)->blocks($now)) {
            return false;
        }

        $avg = $stream->avg_viewers !== null ? [strtolower($stream->user_login) => $stream->avg_viewers] : [];

        return StreamFilters::passes($now, $category->effectiveFilters(), $avg);
    }

    /**
     * Of the missing streams that belong to a category, the channels Twitch still lists as live, by login. The category
     * listings only reach the top streams, so a stream that dropped below them is not necessarily offline. One batched lookup
     * per login per sync run.
     *
     * @param  Collection<int, Stream>  $candidates
     * @return array<string, array<string, mixed>>|null null when Twitch could not answer; for a single channel, see $unknownLogins
     */
    private function confirmedLive(Collection $candidates): ?array
    {
        $logins = $candidates->map(fn (Stream $s) => strtolower($s->user_login))->unique()->values()->all();
        $unknown = array_values(array_filter($logins, fn ($l) => ! array_key_exists($l, $this->liveConfirmations)));

        if ($unknown !== []) {
            try {
                $found = [];
                foreach ($this->streamsByUsers($unknown) as $s) {
                    $found[strtolower($s['user_login'] ?? '')] = $s;
                }
            } catch (TwitchUnavailable $e) {
                Log::warning('Could not confirm missing streams, keeping them: '.Redactor::message($e->getMessage()));

                return null;
            }

            foreach ($unknown as $login) {
                if (! isset($this->unknownLogins[$login])) {
                    $this->liveConfirmations[$login] = $found[$login] ?? null;
                }
            }
        }

        $result = [];
        foreach ($logins as $login) {
            if (isset($this->liveConfirmations[$login])) {
                $result[$login] = $this->liveConfirmations[$login];
            }
        }

        if (! $this->sharing) {
            $this->liveConfirmations = [];
        }

        return $result;
    }

    /**
     * Deliver the alerts of each account and record the sync in its history.
     *
     * @param  array<int, array{account: User, new: int, updated: int, ended: int, alerts: int, failure: ?string}>  $runs
     * @param  list<string>  $failures  accounts whose sync threw
     */
    private function finish(array $runs, float $start, array $failures = []): SyncResult
    {
        $this->fetchMissingAvatars();

        $duration = round(microtime(true) - $start, 2);
        $totals = ['new' => 0, 'updated' => 0, 'ended' => 0, 'alerts' => 0];

        foreach ($runs as $run) {
            $this->sendAlerts($run['account']);
            $duration = round(microtime(true) - $start, 2);

            HistoryEvent::createFor($run['account'], [
                'type' => HistoryEvent::SYNC_COMPLETED,
                'metadata' => [
                    'new' => $run['new'],
                    'updated' => $run['updated'],
                    'ended' => $run['ended'],
                    'alerts' => $run['alerts'],
                    'duration' => $duration,
                ],
            ]);

            foreach ($totals as $key => $_) {
                $totals[$key] += $run[$key];
            }
        }

        return new SyncResult(
            newStreams: $totals['new'],
            updatedStreams: $totals['updated'],
            endedStreams: $totals['ended'],
            alertsTriggered: $totals['alerts'],
            durationSeconds: $duration,
            failures: [...$failures, ...array_values(array_filter(array_column($runs, 'failure')))],
        );
    }

    /** Whatever goes wrong while sending, the sync itself must still be completed and recorded. */
    private function sendAlerts(User $account): void
    {
        try {
            $this->alerts->sendPending($account);
        } catch (Throwable $e) {
            Log::error('Alert notification dispatch failed', [
                'exception' => $e::class,
                'error' => Redactor::message($e->getMessage()),
            ]);
        }
    }

    /**
     * @param  RadarSnapshot|null  $before  taken before a change to the account's filters: streams it did not let through show without an alert
     */
    public function syncCategory(Category $category, ?RadarSnapshot $before = null): array
    {
        $ownerId = (int) $category->owner_id;

        $filters = $category->effectiveFilters();

        try {
            $failed = [];
            $twitchStreams = $this->categoryStreams($category->twitch_id, $filters['languages'] ?? [], $failed);
        } catch (\Exception $e) {
            Log::error("Failed to fetch streams for category {$category->name}: ".Redactor::message($e->getMessage()));
            $this->noteSoftFailure($ownerId, 'categories', $e);

            // "failed" tells a caller that nothing was fetched, so no kept stream is stale.
            return [...self::EMPTY_RESULT, 'failed' => true];
        }

        if ($failed !== []) {
            Log::warning("Twitch did not answer for some languages of category {$category->name}, keeping their streams: ".implode(', ', array_keys($failed)));
            $this->noteSoftFailure($ownerId, 'categories', reset($failed));
        }

        $avgViewers = $this->avgViewersFor($ownerId, $twitchStreams, filterNeedsIt: ! empty($filters['min_avg_viewers']) || ! empty($before?->filtersOf($category)['min_avg_viewers']));

        $result = $this->storeStreams($ownerId, $twitchStreams, $before,
            skip: fn (array $s) => ! StreamFilters::passes($s, $filters, $avgViewers),
            columns: fn (array $s) => [
                'category_id' => $category->id,
                'game_name' => $s['game_name'] ?? $category->name,
                'game_box_art_url' => Twitch::boxArtTemplate($s['game_id'] ?? null) ?? $category->box_art_url,
                'avg_viewers' => $avgViewers[strtolower($s['user_login'] ?? '')] ?? null,
            ],
            category: $category,
        );

        return [...$result, 'failed_languages' => array_keys($failed)];
    }

    /** @param  RadarSnapshot|null  $before  see syncCategory() */
    public function syncTrackedChannels(User|int $owner, ?RadarSnapshot $before = null): array
    {
        $ownerId = $owner instanceof User ? (int) $owner->id : $owner;
        $logins = TrackedChannel::ownedBy($ownerId)->pluck('user_login')->all();

        if ($logins === []) {
            return self::EMPTY_RESULT;
        }

        try {
            $twitchStreams = $this->channelStreams($logins);
        } catch (\Exception $e) {
            Log::error('Failed to fetch tracked channel streams: '.Redactor::message($e->getMessage()));
            $this->noteSoftFailure($ownerId, 'channels', $e);

            return [...self::EMPTY_RESULT, 'failed' => true];
        }

        // Link to the account's existing categories (never created here).
        $gameIds = collect($twitchStreams)->pluck('game_id')->unique()->filter()->all();
        $categoryIds = Category::ownedBy($ownerId)->whereIn('twitch_id', $gameIds)->pluck('id', 'twitch_id')->all();
        $avgViewers = $this->avgViewersFor($ownerId, $twitchStreams);

        return $this->storeStreams($ownerId, $twitchStreams, $before,
            skip: fn () => false,
            columns: fn (array $s) => [
                'category_id' => $categoryIds[$s['game_id'] ?? ''] ?? null,
                'game_name' => $s['game_name'] ?? null,
                'game_box_art_url' => Twitch::boxArtTemplate($s['game_id'] ?? null),
                'avg_viewers' => $avgViewers[strtolower($s['user_login'] ?? '')] ?? null,
            ],
        );
    }

    /**
     * Store the given Twitch streams for one account, run its alerts and add
     * new streams to its history. Shared by category and channel tracking.
     *
     * @param  array<int, array<string, mixed>>  $twitchStreams
     * @param  Closure(array): bool  $skip  source-specific filter; true drops the stream
     * @param  Closure(array): array  $columns  source-specific columns (category, game, average viewers)
     * @param  Category|null  $category  the tracked category the streams came from, if any
     */
    private function storeStreams(int $ownerId, array $twitchStreams, ?RadarSnapshot $before, Closure $skip, Closure $columns, ?Category $category = null): array
    {
        // The scheduled sync, "Sync now" and filter changes can run at once. Two of them storing the same
        // new stream would both insert it, and the one that fails would lose the alerts it had found.
        $result = Cache::lock(self::storeLockKey($ownerId), 120)->block(30,
            fn () => $this->storeLocked($ownerId, $twitchStreams, $before, $skip, $columns, $category));

        if (! $this->deferAvatars) {
            $this->fetchMissingAvatars();
        }

        return $result;
    }

    public static function storeLockKey(int $ownerId): string
    {
        return "sync:store:{$ownerId}";
    }

    /** storeStreams() while its lock is held. */
    private function storeLocked(int $ownerId, array $twitchStreams, ?RadarSnapshot $before, Closure $skip, Closure $columns, ?Category $category): array
    {
        $result = self::EMPTY_RESULT;
        $blacklist = Blacklist::for($ownerId);

        foreach ($twitchStreams as $s) {
            $result['all_api_ids'][] = $s['id'];

            if ($skip($s) || Twitch::isOfflineThumbnail($s['thumbnail_url'] ?? null) || $blacklist->blocks($s)) {
                continue;
            }

            $result['stream_ids'][] = $s['id'];
            $existing = Stream::ownedBy($ownerId)->where('twitch_id', $s['id'])->first();
            $oldStream = $existing ? clone $existing : null;

            $stream = Stream::updateOrCreateFor($ownerId, ['twitch_id' => $s['id']], [
                'user_id' => $s['user_id'] ?? '',
                'user_login' => $s['user_login'] ?? '',
                'user_name' => $s['user_name'] ?? '',
                'title' => $s['title'] ?? '',
                'viewer_count' => $s['viewer_count'] ?? 0,
                'language' => $s['language'] ?? null,
                'thumbnail_url' => $s['thumbnail_url'] ?? null,
                'started_at' => $s['started_at'] ?? null,
                'tags' => $s['tags'] ?? null,
                'is_mature' => $s['is_mature'] ?? false,
                'synced_at' => now(),
                'missing_since' => null,
                ...$columns($s),
            ]);

            $category ? $stream->setRelation('category', $category) : $stream->load('category');

            $silent = $before !== null && ! $before->letThrough($s, $stream->avg_viewers);
            $result['alerts'] += count($this->alerts->checkAlerts($stream, $oldStream, $silent));

            if ($oldStream === null) {
                $result['new']++;
                HistoryEvent::createFor($ownerId, [
                    'type' => HistoryEvent::STREAM_ONLINE,
                    ...HistoryEvent::streamColumns($stream),
                ]);
            } else {
                $result['updated']++;
            }
        }

        return $result;
    }

    /**
     * Results of several syncCategory() / syncTrackedChannels() calls as one.
     *
     * @param  array<int, array>  $results
     */
    private static function merge(array $results): array
    {
        $merged = self::EMPTY_RESULT;
        foreach ($results as $result) {
            foreach (['new', 'updated', 'alerts'] as $count) {
                $merged[$count] += $result[$count];
            }
            foreach (['stream_ids', 'all_api_ids'] as $list) {
                array_push($merged[$list], ...$result[$list]);
            }
        }

        return $merged;
    }

    /**
     * Average viewers by login, looked up only when the category's filters
     * or one of the account's active alert rules need them.
     *
     * @param  array<int, array<string, mixed>>  $twitchStreams
     * @return array<string, int|null>
     */
    private function avgViewersFor(int $ownerId, array $twitchStreams, bool $filterNeedsIt = false): array
    {
        $this->alertsNeedAvg[$ownerId] ??= AlertRule::ownedBy($ownerId)->where('is_active', true)->whereNotNull('min_avg_viewers')->exists();

        if (! $filterNeedsIt && ! $this->alertsNeedAvg[$ownerId]) {
            return [];
        }

        $logins = array_map(fn ($s) => strtolower($s['user_login'] ?? ''), $twitchStreams);

        return $this->tracker->getAvgViewersBulk(array_unique(array_filter($logins)));
    }

    /**
     * Live streams of a Twitch category, scanned per language. During a full sync the answer for a language is
     * reused for every account that tracks the same category with it.
     *
     * @param  list<string>  $languages
     * @param  array<string, TwitchUnavailable>  $failed  set to the languages Twitch did not answer for; when it answered for none, this throws
     * @return array<int, array<string, mixed>>
     */
    private function categoryStreams(string $twitchId, array $languages, array &$failed): array
    {
        $requested = $languages;
        $languages = TwitchGqlService::scanLanguages($languages);
        if ($requested !== [] && $languages === []) {
            return []; // Twitch knows none of the languages asked for, so nothing can match.
        }

        if ($languages === []) {
            return $this->scan($twitchId, null);
        }

        $streams = [];
        foreach ($languages as $language) {
            try {
                foreach ($this->scan($twitchId, $language) as $stream) {
                    $streams[$stream['id']] ??= $stream;
                }
            } catch (TwitchUnavailable $e) {
                $failed[$language] = $e;
            }
        }

        if (count($failed) === count($languages)) {
            throw reset($failed);
        }

        return array_values($streams);
    }

    /** @return array<int, array<string, mixed>> */
    private function scan(string $twitchId, ?string $language): array
    {
        $languages = $language === null ? [] : [$language];

        if (! $this->sharing) {
            return $this->twitch->getAllStreamsForCategory($twitchId, $languages);
        }

        return $this->sharedCategoryStreams["{$twitchId}|{$language}"] ??= $this->twitch->getAllStreamsForCategory($twitchId, $languages);
    }

    /**
     * Live streams of the given channels, from the shared answer of a full
     * sync when there is one.
     *
     * @param  string[]  $logins
     * @return array<int, array<string, mixed>>
     */
    private function channelStreams(array $logins): array
    {
        if (! $this->sharing || $this->sharedChannelStreams === null) {
            return $this->streamsByUsers($logins);
        }

        $wanted = array_flip(array_map('strtolower', $logins));

        return array_values(array_filter(
            $this->sharedChannelStreams,
            fn ($stream) => isset($wanted[strtolower($stream['user_login'] ?? '')]),
        ));
    }

    /**
     * @param  string[]  $logins
     * @return array<int, array<string, mixed>>
     */
    private function streamsByUsers(array $logins): array
    {
        $failed = [];
        $streams = $this->twitch->getStreamsByUsers($logins, $failed);

        $this->unknownLogins = array_fill_keys(array_map('strtolower', $failed), true)
            + array_diff_key($this->unknownLogins, array_flip(array_map('strtolower', $logins)));
        if ($failed !== []) {
            Log::warning('Twitch could not look up some channels, keeping their streams: '.implode(', ', array_unique($failed)));
        }

        return $streams;
    }

    private function fetchMissingAvatars(): void
    {
        // Newest first, so channels Twitch never gives an avatar for can't take
        // up every lookup.
        $userIds = Stream::whereNull('profile_image_url')
            ->groupBy('user_id')
            ->orderByRaw('max(id) desc')
            ->limit(100)
            ->pluck('user_id');

        if ($userIds->isEmpty()) {
            return;
        }

        try {
            $users = $this->twitch->getUsersByIds($userIds->all());

            foreach (collect($users)->keyBy('id')->map(fn ($u) => $u['profile_image_url'] ?? null) as $userId => $avatarUrl) {
                if ($avatarUrl) {
                    Stream::where('user_id', $userId)->update(['profile_image_url' => $avatarUrl]);
                }
            }
        } catch (\Exception $e) {
            Log::warning('Failed to fetch avatars: '.Redactor::message($e->getMessage()));
        }
    }
}
