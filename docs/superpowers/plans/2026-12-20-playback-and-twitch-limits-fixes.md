# Playback Restarts and Twitch Paging Limits: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix two problems:
- Live streams restart every ~15 s, and a paused stream starts playing again.
- Twitch now refuses cursor paging and `searchFor`, which broke "Load more", search and deep sync scans.

**Architecture:**
- **Live numbering.** Live playlists number every chunk per channel, keyed by its program-date-time. All qualities then share the same media sequence and discontinuity sequence. The player keeps the viewer's pause state through rebuilds.
- **Lists.** Every Twitch list is fetched once as a single first page of up to 100 items, cached for 60 s in the service. It is then served in slices through numeric offset cursors, so controllers, `FilteredPager` and the front end keep their interfaces.
- **Search** moves to `searchUsers`, `searchCategories` and `searchStreams`.
- **Sync** scans per language instead of per page.
- **Integrity refusals** become a distinct exception that never trips the circuit breaker.

**Tech Stack:** PHP 8.3+, Laravel 13, Pest 4, Inertia 3 + Vue 3 + TypeScript, hls.js 1.7.

**Spec:** `docs/superpowers/specs/2026-12-20-playback-and-twitch-limits-fixes-design.md`

## Verified on 2026-12-20 (anonymous, web Client-Id)

- **Refused with `{"errors":[{"message":"failed integrity check","extensions":{"code":"IntegrityCheckFailed"}}],"data":{…: null}}`:**
  - any `after:` cursor on `games`, `game.streams`, `user.videos`, `user.clips`, `searchStreams` and `streams`;
  - `searchFor` in any form.
- **Works:**
  - `first` up to 100 (101 gives "value must be between 1 and 100") for: `games`, `game.streams` (also with `broadcasterLanguages:[DE]`), `game.clips`, `user.videos`, `user.clips`, `searchUsers(userQuery:)`, `searchCategories(query:)` and `searchStreams(userQuery:)`;
  - top-level `streams`, up to `first: 30`;
  - `video.comments(contentOffsetSeconds:)`.
- **Live HLS:** Twitch starts each new playback session's media sequence at 0. Variants of one session share sequence numbers and PDTs. PDT is the only key that is stable across sessions and variants.

## Global Constraints

- No Twitch credentials or integrity tokens, and no second service. The browser contacts only the StreamRadar origin.
- **The list cap is fixed.** Every list shows at most 100 items, the most Twitch serves on one page: `TwitchGqlService::LIST_LIMIT = 100`. "Load more" reveals 30 at a time, and the button disappears at the end with no error.
- **Integrity refusals stay out of the breaker.** They never count toward the GraphQL circuit breaker, and they are logged at most once per hour.
- **Existing interfaces stay.** Every public method signature that controllers use stays, unless a task says otherwise. Existing stored data and tracking keep working.
- **Commit messages** end with only `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. They have no `Claude-Session:` line.

## Review Focus

1. **A pre-deploy Twitch cursor sent to a "Load more" endpoint** (for example `eyJzIjozMCwiZCI6ZmFsc2UsInQiOnRydWV9`) returns an empty page with a null cursor. It is not a 422 or a 503. Pinned in Task 2 (`a non-offset cursor ends the list`).
2. **A list that ends exactly on a slice boundary** (30, 60 or 100 items) returns a null cursor with its last slice, so "Load more" never offers an empty extra page. Pinned in Task 2 (`exact boundary has no next cursor`).
3. **A blacklist that hides most of the 100 items** makes `FilteredPager` return fewer than 30 items and a null cursor after at most four slices, with no loop. Pinned in Task 2 (`heavy blacklist ends cleanly`).
4. **A viewer who pauses a live stream for two minutes** stays paused: no `<video>` emptied, no play. After resuming, they play without a rebuild loop. Pinned in Task 5 (the browser check).
5. **A quality switch while an ad break holds the timeline** leaves every variant on the same sequence numbers after the break. Pinned in Task 4 (`variants stay aligned across an ad break`).

---

### Task 1: Recognise integrity refusals

**Files:**
- Create: `app/Services/Twitch/TwitchIntegrityRequired.php`
- Modify: `app/Services/Twitch/GqlClient.php`
- Create: `tests/Fixtures/twitch/gql/integrity_refused.json`, hand-written from the shape above.
- Test: `tests/Unit/Services/Twitch/GqlClientTest.php` (extend the existing file)

**Interfaces:**
- Produces: `final class TwitchIntegrityRequired extends TwitchUnavailable`. Existing `catch (TwitchUnavailable)` blocks keep working.
- Produces: `GqlClient::query()` throws `TwitchIntegrityRequired` whenever any error has `extensions.code === 'IntegrityCheckFailed'` or the message `failed integrity check`. This applies whether `data` is null or partial.
  - It calls `recordSuccess()`, not `recordFailure()`. Twitch answered.
  - It logs `Log::warning("Twitch now requires an integrity token for: {label}")` at most once per hour. Rate-limit with `Cache::add('twitch:integrity-warned', true, 3600)`, wrapped in try/catch `\Throwable`, as `VodPlaybackService::warnWindowedFormat` does.
  - `{label}` is the first word after the opening `{` of the query's selection, e.g. `games` or `searchFor`.

- [ ] **Step 1: Write failing tests.**
  - `an integrity refusal throws TwitchIntegrityRequired`, for both null data and partial data (`{"data":{"game":{"streams":null}}}`).
  - `an integrity refusal does not open the circuit breaker`: 6 refusals in a row, then a normal query still goes out (`Http::assertSentCount(7)`).
  - `the integrity warning is logged once per hour`: `Log::spy()`, two refusals, then `shouldHaveReceived('warning')->once()`.
- [ ] **Step 2: Run the tests to verify they fail.** Run `php artisan test --filter=GqlClientTest`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement** the change in `GqlClient::query()`. Check for errors before the existing "no data" branch.
- [ ] **Step 4: Run the tests to verify they pass.** Run `php artisan test --filter=GqlClientTest`. Expected: PASS. Then run the full suite: `php artisan test`.
- [ ] **Step 5: Commit** with the message "Treat Twitch integrity refusals as their own error, outside the circuit breaker".

### Task 2: Serve every Twitch list from one page of 100

**Files:**
- Create: `app/Services/Browse/SlicedPage.php`
- Modify: `app/Services/Twitch/TwitchGqlService.php`. Touch `topCategories`, `categoryStreams`, `categoryClips`, `channelVideos` and `channelClips`, plus the private `paging`/`edgesPage` helpers as needed.
- Modify: `README.md`. Add one line where browsing is described: "Lists show up to 100 items, the most Twitch serves without its website's integrity check."
- Test:
  - Create `tests/Unit/Services/Browse/SlicedPageTest.php`.
  - Update `tests/Unit/Services/Twitch/TwitchGqlBrowseTest.php` and `tests/Unit/Services/Twitch/TwitchGqlVodTest.php`, or whichever files assert `after`/cursor forwarding. Grep for `'after'`.
  - Extend `tests/Unit/Services/Browse/FilteredPagerTest.php`.

**Interfaces:**
- Produces: `SlicedPage::slice(array $all, ?string $cursor, int $size = 30): array{items: list<array>, cursor: ?string}`, a final class with a static method.
  - A null cursor means offset 0. A cursor matching `^(0|[1-9][0-9]{0,2})$` is the offset.
  - Any other cursor gives `{items: [], cursor: null}`.
  - The next cursor is `(string) ($offset + $size)` when that is less than `count($all)`, otherwise null.
- Produces: `TwitchGqlService::LIST_LIMIT = 100`.
- **Method signatures stay as they are.** These keep their current signatures and return shapes:
  - `topCategories(?string $cursor, int $first = 30)`
  - `categoryStreams(string $id, array $languages, array $tags, ?string $cursor, int $first = 30)`
  - `categoryClips(string $categoryId, string $period, ?string $cursor, int $first = 30)`
  - `channelVideos(string $login, string $type, string $sort, ?string $cursor, int $first = 30)`
  - `channelClips(string $login, string $period, ?string $cursor, int $first = 30)`
- **What changes inside them.**
  - Each fetches `first: LIST_LIMIT` and never sends `after`.
  - The mapped items are cached for 60 s under `twitch:list:` + `sha1` of the query constant and its variables.
  - Each returns `SlicedPage::slice($items, $cursor, $first)`.
- Consumed by Task 3, which uses the same pattern for search.

- [ ] **Step 1: Write the failing `SlicedPageTest`.** Cover:
  - first slice and its cursor `"30"`;
  - the middle slice;
  - `exact boundary has no next cursor`: 60 items, cursor `"30"` returns items 30–59 and a null cursor;
  - `a non-offset cursor ends the list`: the base64 Twitch cursor above gives `[]` and null;
  - a cursor at or beyond `count` gives `[]` and null;
  - a negative or leading-zero cursor gives `[]` and null.
- [ ] **Step 2: Write the failing service tests.** For each of the five methods:
  - the request sends `first: 100` and no `after` (`Http::assertSent`);
  - a second call with cursor `"30"` makes no new Twitch request within 60 s;
  - the 100-item fixture slices into 30, 30, 30 and 10.

  Use the existing fixtures padded to 100 items in the test, or capture new ones with `php artisan twitch:capture-fixtures --only=browse` if the command supports it. Don't commit real IPs or tokens.
- [ ] **Step 3: Write `heavy blacklist ends cleanly`** in `FilteredPagerTest`. Use a fetch closure backed by `SlicedPage` over 100 items where `keep` accepts 5. Expect 5 items, a null cursor, and at most 4 fetches.
- [ ] **Step 4: Run the tests to verify they fail.** Run `php artisan test --filter='SlicedPageTest|TwitchGql|FilteredPagerTest'`.
- [ ] **Step 5: Implement `SlicedPage` and the service changes.** Remove cursor variables from the five queries in `GqlQueries.php` if they're now unused.
- [ ] **Step 6: Run the tests again.** Rerun the filter, then the full suite: `php artisan test`, `vendor/bin/pint --test`. Expected: PASS.
- [ ] **Step 7: Live check.** Use a scratch DB and `RELAY_PHP_FALLBACK=true php artisan serve`, with Chromium/Playwright (preinstalled; don't install them). Check:
  - On Browse, "Load more" goes 30 → 60 → 90 → 100 tiles, then the button is gone.
  - A category page works the same way.
  - A channel's Videos tab loads more.
- [ ] **Step 8: Commit** with the message "Serve Twitch lists from one page of 100 now that Twitch refuses cursors".

### Task 3: Rebuild search on the queries Twitch still answers

**Files:**
- Modify: `app/Services/Twitch/GqlQueries.php`. Replace `SEARCH_CHANNELS` and `SEARCH_GAMES`, which use `searchFor`, and drop `after` from `SEARCH_STREAMS`.
- Modify: `app/Services/Twitch/TwitchGqlService.php`: `searchChannels`, `searchCategoriesPage`, `searchStreams`, and the `searchPage`/`searchVariables` helpers.
- Modify: the capture command, so it records the new search fixtures.
- Fixtures:
  - Create `tests/Fixtures/twitch/gql/search_users.json` and `search_categories_page.json`.
  - Update the streams-search fixture.
- Test: the existing search tests. Grep for `searchChannels` in `tests/`.

**Interfaces:**
- Consumes: `SlicedPage::slice()` and `LIST_LIMIT` (Task 2).
- **Search methods keep their return shapes.** Shapes stay as `SearchController` consumes them:
  - `searchChannels(string $q, ?string $cursor)` uses `searchUsers(userQuery: $q, first: 100)`. Its item fields: `id, login, display_name, profile_image_url`, and live state from `stream { id viewersCount }` if the current shape has it. Keep whatever keys the current mapper returns. A field `searchUsers` can't provide comes back null.
  - `searchCategoriesPage(string $q, ?string $cursor)` uses `searchCategories(query: $q, first: 100)`.
  - `searchStreams(string $q, ?string $cursor, int $first = 30)` uses `searchStreams(userQuery: $q, first: 100)`.
- **Caching and paging.** Each is cached 60 s as in Task 2, and paged with `SlicedPage`.
- **The "Go to channel" banner** (exact login match) still works from the `searchUsers` results.
- **The existing `searchCategories(string $query, int $limit = 20)`** (the nav quick search) is unchanged.

- [ ] **Step 1: Capture the new fixtures** and commit them. Use the message "Capture search fixtures for searchUsers and searchCategories".
- [ ] **Step 2: Write or update the failing tests.**
  - No request contains `searchFor` or `after`: assert on every recorded body.
  - The mapped keys are unchanged.
  - Results page in slices of 30.
  - `SearchController` still shows the exact-channel banner for an exact login.
- [ ] **Step 3: Run the tests to verify they fail, implement, then run them to verify they pass.** Filter: `php artisan test --filter=Search`. Then run the full suite and pint.
- [ ] **Step 4: Live check.** Search "shroud" on a scratch server. Expect:
  - channels, categories and live streams appear;
  - the "Go to channel" banner shows;
  - "Load more" works on each list.
- [ ] **Step 5: Commit** with the message "Search through searchUsers, searchCategories and searchStreams".

### Task 4: Shared live numbering across qualities

**Files:**
- Modify: `app/Services/Watch/LiveTimeline.php`, `app/Services/Watch/LivePlaylistService.php`.
- Test: `tests/Unit/Services/Watch/LiveTimelineTest.php`, `tests/Feature/Watch/LiveWatchTest.php` (extend).

**Interfaces:**
- Produces: for one channel, the rendered playlists of all variants give the same media sequence number, and the same discontinuity sequence, to the chunk with the same `#EXT-X-PROGRAM-DATE-TIME`.
  - This holds whenever each variant was first requested.
  - It holds across Twitch session restarts, where the upstream sequence resets to 0.
- Produces: numbers stay gapless within each variant's playlist. Ad chunks never get a number.

**Mechanism (recommended).** A per-channel numbering store in the cache, `watch:live:{login}:numbering`, written under the existing per-variant lock or a short per-channel lock. It maps each content chunk's PDT to the next number when first seen by any variant. It also records discontinuity boundaries by PDT. Every variant's `LiveTimeline::ingest` looks numbers up there instead of using its own counter. Entries older than the timeline window plus a margin are pruned.

Chunks without a PDT fall back to today's per-variant numbering. Twitch live chunks always carry one.

- [ ] **Step 1: Write failing tests.**
  - `variants first requested at different times share sequence numbers`: variant A ingests windows 1–3, variant B starts at window 3. The same PDT must get the same `#EXT-X-MEDIA-SEQUENCE`-derived number in both renders.
  - `variants stay aligned across an ad break`: both variants ingest a window containing a stitched-ad run. Both drop the same chunks, stay gapless, and agree on the numbers and `#EXT-X-DISCONTINUITY-SEQUENCE` after the break.
  - `numbering survives an upstream session restart`: the upstream sequence resets to 0 with continuing PDTs. Numbers keep increasing.
  - `existing single-variant behaviour is unchanged`: the existing LiveTimeline tests still pass unchanged.
- [ ] **Step 2: Run the tests to verify they fail.** `php artisan test --filter='LiveTimeline|LiveWatch'`.
- [ ] **Step 3: Implement** the change.
- [ ] **Step 4: Run the tests to verify they pass.** Then the full suite and pint.
- [ ] **Step 5: Live check.** On a scratch server, fetch every variant of a live channel through `/watch/live/{login}/{variant}.m3u8` 8 times, 2.5 s apart. Expect the same sequence number for the same PDT in every variant. (`/tmp/claude-0/s/853417079186/scratchpad/recon5.mjs` does this. Copy it; don't commit it.)
- [ ] **Step 6: Commit** with the message "Number live chunks per channel so every quality shares sequence numbers".

### Task 5: Keep the viewer's pause through player rebuilds

**Files:**
- Modify: `resources/js/components/VideoPlayer.vue`.

**Interfaces:**
- **Pause carries through a rebuild.**
  - A `wantsPlay` flag starts `true`. The viewer's play and pause set it: the `play`/`pause` events of `<video>` when caused by the viewer, toggle and keyboard. A rebuild must not flip it.
  - `start()` calls `play()` after `MANIFEST_PARSED` only when `wantsPlay`. The same applies to the native-HLS branch.
  - A rebuild while paused leaves the new stream paused at the live edge.
- **No rebuild loop while paused.**
  - While paused, a non-fatal stall doesn't schedule a rebuild.
  - The live `LEVEL_UPDATED` ended-check doesn't run while paused.
  - Fatal errors still rebuild, and keep the pause.

- [ ] **Step 1: Implement** the change.
- [ ] **Step 2: Build and test.** `npm run typecheck` gives 0 errors, `npm run build` passes, and `php artisan test` passes.
- [ ] **Step 3: Browser check.** This is required and covers Review Focus 4. On a scratch server with a live channel:
  - **Playback:** play 120 s. Expect no `<video>` `emptied` event, and that `currentTime` advances. (`/tmp/claude-0/s/853417079186/scratchpad/recon3.mjs` logs this.)
  - **Paused:** pause for 120 s. Expect `paused` to stay true and no `play` event.
  - **Resume:** play again. Expect playback within 5 s.
  - **Quality switch:** force a quality switch through the quality menu while playing. Expect no `emptied` event.
- [ ] **Step 4: Commit** with the message "Keep a paused stream paused through player rebuilds".

### Task 6: Sync scans per language

**Files:**
- Modify: `app/Services/Twitch/TwitchGqlService.php` (`getAllStreamsForCategory`), `app/Services/SyncService.php` (`categoryStreams()` and its caller around line 294), `app/Services/Twitch/TwitchHealthCheck.php` (line 59).
- Test: `tests/Unit/Services/Twitch/TwitchGqlServiceTest.php` (or wherever `getAllStreamsForCategory` is tested), `tests/Feature/Services/SyncServiceTest.php`.

**Interfaces:**
- Produces: `getAllStreamsForCategory(string $gameId, array $languages = [], int $first = 100): array`. It returns Helix-shaped streams, as today.
  - With no languages: one request with `first: $first`.
  - With languages: one request per language, using `CATEGORY_STREAMS_FILTERED` (languages mapped as `categoryStreams` maps them), each with `first: $first`. The results are merged and deduped by stream id.
  - Language count: at most `MAX_SCAN_LANGUAGES = 10` languages, taken in the given order. The rest are ignored with one debug log.
  - No `after` is ever sent.
- **`SyncService` passes languages.** It computes `$filters = $category->effectiveFilters()` before fetching, and passes `$filters['languages'] ?? []`.
- **The shared cache key** (`sharedCategoryStreams`) includes the sorted language list.
- **`TwitchHealthCheck`** calls `getAllStreamsForCategory(self::PROBE_CATEGORY, [], 1)`.

- [ ] **Step 1: Write failing tests.**
  - No languages: exactly 1 request, `first: 100`, no `after`.
  - Languages `['de','fr']`: 2 requests, each with one language, and the results merged without duplicates.
  - 12 languages: 10 requests.
  - Sync: two accounts tracking the same category with different language filters each get their own fetch. Two with the same filters share one fetch.
- [ ] **Step 2: Run the tests to verify they fail, implement, then run them to verify they pass.** Filter: `--filter='getAllStreamsForCategory|SyncService|TwitchHealthCheck'`. Then the full suite and pint.
- [ ] **Step 3: Commit** with the message "Scan tracked categories per language instead of by page".
