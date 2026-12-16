# Twitch Frontend, Phase 2 (Browsing) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let signed-in users find streams inside StreamRadar: top categories (Browse), category pages with language and tag filters, search (channels, categories, live streams), and a Following page. The account's blacklist applies everywhere.

**Architecture:** Builds on phase 1. All listings come from Twitch's anonymous GraphQL API through `TwitchGqlService`, are filtered on the server with the account's blacklist by a shared `Blacklist` service, and page through a `FilteredPager` that keeps fetching Twitch pages until a page is full. Every image in the JSON and props goes through `ImageRelay`. Pages are Inertia/Vue with "Load more" calling small JSON endpoints.

**Tech Stack:** As phase 1: PHP 8.3+, Laravel 13, Pest 4, Inertia 3 + Vue 3 + TypeScript, Tailwind 4, Lucide.

**Spec:** `docs/superpowers/specs/2026-12-15-twitch-frontend-design.md`, section 6.7 "Phase 2: browsing", including the owner's blacklist decision. Phase 1 (`docs/superpowers/plans/2026-12-15-twitch-frontend-phase-1-watching.md`) must be merged first; this plan builds on its code.

## Global Constraints

- The browser contacts nothing but the StreamRadar origin. Every box art, thumbnail and avatar URL in props or JSON goes through `ImageRelay::url()` (test with `assertNoThirdPartyImageUrls`).
- **Blacklist everywhere (owner's decision):** the account's blacklisted channels, title keywords and tags are hidden from Browse results, category pages and search. A blacklisted channel's page still opens, with a note and a way to remove it from the blacklist. One implementation, shared with the sync (`SyncService` uses the same service after Task 1).
- **Default filters are not applied to browsing**, except that a category page's language filter starts on the account's `global_languages` and can be changed.
- **"Load more"** keeps fetching Twitch pages until it has a full page (30 items) or Twitch has no more, capped at 5 Twitch requests per click. It never drops items it fetched.
- Every new page and endpoint is behind `auth`; JSON endpoints use rate limiter `browse` (120 per minute per user).
- Twitch text (titles, names, tags) is rendered with `{{ }}`, never `v-html`.
- Existing conventions: services in `app/Services`, Pest tests, Inertia pages in `resources/js/pages`, Tailwind with `dark:` variants, Lucide icons, `vendor/bin/pint` on changed files only.

## Review Focus

1. **Everything on a page is blacklisted** (e.g. a category where every stream matches a blocked tag): expect "No streams match your filters" and no endless loading. Pinned in Task 3 (`stops after five requests and reports more available`) and Task 5 (`category with every stream blacklisted shows an empty state`).
2. **Live listings shift between "Load more" clicks**, so the same stream can come back. Expect no duplicate cards. Pinned in Task 5 (the page dedupes by stream id) and Task 3 (`never drops fetched items`).
3. **A category link built from a name Twitch slugs differently** (e.g. "Pokémon", "Counter-Strike 2"): expect the page to open via the name fallback, not a 404. Pinned in Task 5 (`falls back to the name when the slug is unknown`).
4. **Blacklist matching is case-insensitive** for channels, keywords and tags, as in the sync today. Pinned in Task 1.
5. **An empty or whitespace search** shows the empty search page, not a Twitch request. Pinned in Task 6.

---

## File Structure

| Path | Responsibility |
|---|---|
| `app/Services/Blacklist.php` | An account's blacklist rules; `blocks(stream)` and `blocksChannel(login)` |
| `app/Services/Browse/FilteredPager.php` | Fetches upstream pages until a filtered page is full |
| `app/Services/Browse/StreamCardData.php` | Helix-shaped stream (+ avatar) → card array with relayed images |
| `app/Services/Twitch/GqlQueries.php`, `TwitchGqlService.php`, `StreamMapper.php` | New queries and methods |
| `app/Http/Controllers/{BrowseController,CategoryController,SearchController,FollowingController}.php` | Pages and JSON "more" endpoints |
| `resources/js/pages/{Browse,Category,Search,Following}.vue` | Pages |
| `resources/js/components/{CategoryTile,LiveStreamCard,LoadMore}.vue` | Shared UI |

---

### Task 1: One blacklist for sync and browsing

**Files:**
- Create: `app/Services/Blacklist.php`
- Modify: `app/Services/SyncService.php` (replace `loadBlacklist()` / `isBlacklisted()` with the service)
- Test: `tests/Unit/Services/BlacklistTest.php`

**Interfaces:**
- Produces:
  - `Blacklist::for(User|int $owner): self` (loads the owner's rules once)
  - `blocks(array $stream): bool`: true if `user_login` is a blocked channel, the title contains a blocked keyword, or any tag is a blocked tag. Case-insensitive. Same semantics as today's `SyncService::isBlacklisted` (`Text::containsAny` for keywords).
  - `blocksChannel(string $login): bool`
  - `channelRule(string $login): ?BlacklistRule` (for the channel page note in Task 8)

- [ ] **Step 1: Write the failing tests:**
  - blocks by channel login (`Streamer` rule blocks `streamer`)
  - blocks by keyword in the title, any case
  - blocks by tag, any case
  - does not block other streams
  - rules of another account don't apply
  - `channelRule` returns the rule or null
- [ ] **Step 2: Run them to verify they fail.** `php artisan test --filter=BlacklistTest`: FAIL.
- [ ] **Step 3: Implement the service and switch `SyncService` to it.** Behaviour must not change.
- [ ] **Step 4: Run the whole suite.** `php artisan test`: PASS (the existing sync blacklist tests prove nothing changed).
- [ ] **Step 5: Commit** with the message "Extract the account blacklist into a shared service".

---

### Task 2: GraphQL for browse, category and search

**Files:**
- Modify: `app/Services/Twitch/GqlQueries.php`, `app/Services/Twitch/TwitchGqlService.php`, `app/Services/Twitch/StreamMapper.php`, `app/Console/Commands/CaptureTwitchFixturesCommand.php`
- Create (captured, committed): `tests/Fixtures/twitch/gql/{top_categories,category_by_slug,category_streams_filtered,search_channels,search_games,search_streams}.json`
- Test: `tests/Unit/Services/Twitch/TwitchGqlBrowseTest.php`

**Interfaces:**
- Consumes: `GqlClient::query`, `StreamMapper::toHelix` (phase 1).
- Produces:
  - Query texts (all verified anonymously on 2026-12-16):
    - **`TOP_CATEGORIES`** (`$first`, `$after`): `games(first: $first, after: $after, options: { sort: VIEWER_COUNT }) { pageInfo { hasNextPage } edges { cursor node { id name slug displayName viewersCount boxArtURL(width: 144, height: 192) } } }`
    - **`CATEGORY_BY_SLUG`** (`$slug`) and **`CATEGORY_BY_NAME`** (`$name`): `game(slug:|name:) { id name slug displayName viewersCount followersCount boxArtURL(width: 144, height: 192) }`
    - **`CATEGORY_STREAMS_FILTERED`** (`$id`, `$first`, `$after`, `$languages: [Language!]`, `$tags: [String!]`): `game(id: $id) { streams(first:, after:, options: { sort: VIEWER_COUNT, broadcasterLanguages: $languages, freeformTags: $tags }) { pageInfo { hasNextPage } edges { cursor node { …STREAM_FIELDS } } } }`. Language values are Twitch's uppercase enum (`EN`, `DE`, …).
    - **`SEARCH_CHANNELS`** (`$q`, `$cursor`): `searchFor(userQuery: $q, platform: "web", target: { index: CHANNEL, cursor: $cursor, limit: 20 }) { channels { cursor edges { item { ... on User { id login displayName profileImageURL(width: 70) stream { id viewersCount game { name } } } } } } }`
    - **`SEARCH_GAMES`**: the same with `index: GAME` and `games { cursor edges { item { ... on Game { id name slug viewersCount boxArtURL(width: 144, height: 192) } } } }`
    - **`SEARCH_STREAMS`** (`$q`, `$first`, `$after`): `searchStreams(userQuery: $q, first: $first, after: $after) { pageInfo { hasNextPage } edges { cursor node { …STREAM_FIELDS } } }`
  - `StreamMapper::toCard(array $node): array` = `toHelix($node)` plus `profile_image_url` (`broadcaster.profileImageURL`).
  - `TwitchGqlService` methods, each returning `array{items: list<array>, cursor: ?string}` (cursor null when there is no next page):
    - `topCategories(?string $cursor, int $first = 30)`: items `{id, name, slug, viewers, box_art_url (template)}`
    - `categoryStreams(string $id, array $languages, array $tags, ?string $cursor, int $first = 30)`: items from `toCard`
    - `searchChannels(string $q, ?string $cursor)`: items `{id, login, display_name, profile_image_url, live: bool, viewers: ?int, category: ?string}`
    - `searchCategoriesPage(string $q, ?string $cursor)`: items like `topCategories`
    - `searchStreams(string $q, ?string $cursor, int $first = 30)`: items from `toCard`
  - `TwitchGqlService::category(string $slug, ?string $name = null): ?array`: tries the slug, then the name. Returns `{id, name, slug, viewers, followers, box_art_url}` or null.
  - The capture command writes the six new fixtures (query "minecraft" for searches, category `just-chatting`, languages `[DE]`, tag `Deutsch`).

- [ ] **Step 1: Capture the fixtures** (`php artisan twitch:capture-fixtures`; the network is available) and commit them separately ("Capture fixtures for browsing").
- [ ] **Step 2: Write the failing tests.** One per method against the fixtures (`Http::fake`):
  - items have exactly the keys above;
  - box art is a `{width}x{height}` template;
  - the cursor is null when `hasNextPage` is false;
  - `category()` falls back to the name when the slug returns null;
  - language codes are sent uppercase.
- [ ] **Step 3: Run them to verify they fail.** `php artisan test --filter=TwitchGqlBrowseTest`: FAIL.
- [ ] **Step 4: Implement.**
- [ ] **Step 5: Run the tests to verify they pass, then commit** with the message "Twitch GraphQL for browse, category and search".

---

### Task 3: FilteredPager

**Files:**
- Create: `app/Services/Browse/FilteredPager.php`
- Test: `tests/Unit/Services/Browse/FilteredPagerTest.php`

**Interfaces:**
- Produces: `FilteredPager::page(\Closure $fetch, \Closure $keep, ?string $cursor, int $size = 30, int $maxRequests = 5): array{items: list<array>, cursor: ?string}`.
  - `$fetch(?string $cursor): array{items, cursor}`; `$keep(array $item): bool`.
  - Algorithm: start at `$cursor`; repeat: fetch, append every kept item, set cursor to the returned cursor; stop when collected ≥ `$size`, the cursor is null, or `$maxRequests` fetches were made.
  - Return all collected items (may exceed `$size`, never truncated) and the cursor of the next unfetched page (null = exhausted).

- [ ] **Step 1: Write the failing tests:**
  - `fills a page across several upstream pages`
  - `never drops fetched items` (a page of 30 with 40 kept returns 40)
  - `stops when upstream is exhausted`
  - `stops after five requests and reports more available` (everything filtered out → empty items, non-null cursor, 5 fetches)
  - `starts from the given cursor`
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter=FilteredPagerTest`.
- [ ] **Step 3: Commit** with the message "Page filtered Twitch listings until a page is full".

---

### Task 4: Browse page

**Files:**
- Create: `app/Http/Controllers/BrowseController.php`, `resources/js/pages/Browse.vue`, `resources/js/components/CategoryTile.vue`, `resources/js/components/LoadMore.vue`
- Modify: `routes/web.php`, `app/Providers/AppServiceProvider.php` (rate limiter `browse`), `resources/js/components/AppNav.vue` (add "Browse", Lucide `Compass`, after Streams), `resources/js/types/index.ts`
- Test: `tests/Feature/Controllers/BrowseControllerTest.php`

**Interfaces:**
- Consumes: `TwitchGqlService::topCategories`, `ImageRelay::url`.
- Produces:
  - `GET /browse` → `browse.index`: Inertia `Browse` with `categories: {items, cursor}`. The first page is cached 60 s under `browse:top:first`.
  - `GET /browse/more?cursor=…` → `browse.more` (throttle `browse`): JSON `{items, cursor}`.
  - Item: `{id, name, slug, viewers, box_art_url}`, with `box_art_url` relayed (template kept so the tile can size it).
  - `CategoryTile.vue` props `{category}`: box art (144×192 via `sizedImage`), name, viewers; links to `/category/{slug}?name={name}`.
  - `LoadMore.vue` props `{loading: boolean, done: boolean}`, emits `more`. Shows a button; disabled while loading; hidden when done.
- Categories are not blacklist-filtered (the blacklist is about streams).

- [ ] **Step 1: Write the failing tests:**
  - the page renders categories with relayed box art (`assertNoThirdPartyImageUrls`)
  - `more` returns the next page for a cursor
  - guests are redirected
  - TwitchUnavailable → page shows `unavailable: true` (no 500)
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter=BrowseControllerTest`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Browse top categories".

---

### Task 5: Category page

**Files:**
- Create: `app/Http/Controllers/CategoryController.php`, `app/Services/Browse/StreamCardData.php`, `resources/js/pages/Category.vue`, `resources/js/components/LiveStreamCard.vue`
- Modify: `routes/web.php`, `resources/js/utils/index.ts` (`categoryUrl(name: string, slug?: string): string` builds `/category/{slug ?? slugify(name)}?name={name}` using the existing slug rules of `twitchCategoryUrl`), every in-app category link (StreamCard, Dashboard group headers, Tracking, History) → `categoryUrl`
- Test: `tests/Feature/Controllers/CategoryControllerTest.php`, `tests/Unit/Services/Browse/StreamCardDataTest.php`

**Interfaces:**
- Consumes: `TwitchGqlService::category`, `::categoryStreams`, `Blacklist`, `FilteredPager`, `ImageRelay`, existing `POST /tracking/categories` (`twitch_id`, `name`, `box_art_url`).
- Produces:
  - `StreamCardData::from(array $card): array`: `{id, login, name, title, viewers, language, started_at, tags, is_mature, category, thumbnail_url (relayed template), profile_image_url (relayed)}`
  - `GET /category/{slug}` (slug `[a-z0-9-]{1,100}`, optional `?name=`) → `category.show`. Inertia `Category` props:
    - `category` (box art relayed)
    - `streams: {items, cursor}`
    - `filters: {languages: list<string>, tag: ?string}`
    - `availableLanguages` (the language list the Dashboard already uses, as codes)
    - `tracked: bool` (account has a Category with this `twitch_id`)
  - Languages come from `?languages[]=` when present, else the account's `global_languages`; the tag comes from `?tag=`. Unknown category → 404.
  - `GET /category/{slug}/more?cursor=&languages[]=&tag=` → `category.more` (throttle `browse`): JSON `{items, cursor}`.
  - Both use `FilteredPager` with `keep = fn ($s) => ! $blacklist->blocks($s)`. Twitch pages are cached 30 s per (id, languages, tag, cursor), shared across users; the blacklist is applied after the cache, per user.
  - `Category.vue`:
    - header (box art, name, viewers, followers, Track/Untrack);
    - a language multi-select (flags) and a tag input; changing either reloads with an Inertia visit;
    - a grid of `LiveStreamCard`s;
    - `LoadMore`, appending items and **deduping by stream id**;
    - an empty state "No streams match your filters".
  - `LiveStreamCard.vue` props `{stream}`: thumbnail (440×248), avatar, title, name, viewers, uptime (`useNow`), tags, language flag; links to `/channel/{login}`.

- [ ] **Step 1: Write the failing tests:**
  - streams are blacklist-filtered (channel, keyword, tag)
  - the language filter starts on `global_languages`
  - `?languages[]=` overrides it
  - the tag is passed to Twitch
  - `falls back to the name when the slug is unknown`
  - an unknown category is 404
  - `category with every stream blacklisted shows an empty state` (empty items, no 500, at most 5 Twitch requests)
  - `more` returns the next filtered page
  - no third-party image URLs
  - `tracked` reflects only this account
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter='CategoryControllerTest|StreamCardDataTest'`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Category pages with filters, blacklist and load more".

---

### Task 6: Search page

**Files:**
- Create: `app/Http/Controllers/SearchController.php`, `resources/js/pages/Search.vue`
- Modify: `routes/web.php`, `resources/js/components/AppNav.vue` (the search box submits to `/search?q=`; placeholder "Search Twitch…")
- Test: `tests/Feature/Controllers/SearchControllerTest.php`

**Interfaces:**
- Consumes: `searchChannels`, `searchCategoriesPage`, `searchStreams`, `Blacklist`, `FilteredPager`, `StreamCardData`, `ImageRelay`.
- Produces:
  - `GET /search?q=` → `search.index`. Inertia `Search` props:
    - `q`
    - `exactChannel: ?{login, display_name}`: set when `q` matches `Twitch::LOGIN_PATTERN` and the channel exists (`getUsers([q])`)
    - `channels: {items, cursor}`: blacklisted logins removed
    - `categories: {items, cursor}`
    - `streams: {items, cursor}`: blacklist-filtered through `FilteredPager`
  - A trimmed `q` shorter than 1 character → all empty, and no Twitch request.
  - `GET /search/more?q=&section=channels|categories|streams&cursor=` → `search.more` (throttle `browse`): JSON `{items, cursor}` for one section.
  - `Search.vue`: a "Go to channel X" banner for `exactChannel`, then three sections (Live streams, Channels, Categories), each with `LoadMore` and dedupe by id.
  - The phase-1 route `GET /channel?login=` keeps working, for old links.

- [ ] **Step 1: Write the failing tests:**
  - empty and whitespace `q` → empty results and `Http::assertNothingSent()`
  - blacklisted channels are removed from channels and from streams
  - keyword and tag rules filter streams
  - `exactChannel` is set for an existing login
  - `more` per section
  - no third-party image URLs
  - guests are redirected
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter=SearchControllerTest`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Search channels, categories and live streams".

---

### Task 7: Following page

**Files:**
- Create: `app/Http/Controllers/FollowingController.php`, `resources/js/pages/Following.vue`
- Modify: `routes/web.php`, `resources/js/components/AppNav.vue` (add "Following", Lucide `Heart`, after Browse)
- Test: `tests/Feature/Controllers/FollowingControllerTest.php`

**Interfaces:**
- Consumes: `TrackedChannel` (active), `TwitchGqlService::getStreamsByUsers`, `StreamCardData`.
- Produces: `GET /following` → `following.index`. Inertia `Following` props:
  - `live`: list of cards, sorted by viewers desc. Twitch results are cached 60 s per account.
  - `offline`: `{login, display_name, profile_image_url (relayed)}`, sorted by name.
  - On TwitchUnavailable: `live: []`, every channel in `offline`, `unavailable: true`.
  - Blacklisted channels still appear: following is the user's own choice.

- [ ] **Step 1: Write the failing tests:**
  - live and offline are split correctly
  - only this account's active tracked channels
  - no third-party image URLs
  - TwitchUnavailable degrades without a 500
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter=FollowingControllerTest`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Following page for tracked channels".

---

### Task 8: Blacklisted channel note on the channel page

**Files:**
- Modify: `app/Http/Controllers/ChannelController.php`, `resources/js/pages/Channel.vue`
- Test: `tests/Feature/Controllers/ChannelControllerTest.php` (extend)

**Interfaces:**
- Consumes: `Blacklist::channelRule`, the existing `DELETE /blacklist/{blacklist}`.
- Produces:
  - Channel page prop `blacklistRuleId: ?int`.
  - When set, `Channel.vue` shows a notice above the player: "You have blacklisted this channel. It is hidden from browsing and search." with a "Remove from blacklist" button (DELETE, then reload the props).
  - Playback and chat still work.

- [ ] **Step 1: Write the failing tests:** the prop is set for a blacklisted channel; it is null otherwise and for another account's rule.
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter=ChannelControllerTest`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Note and undo for blacklisted channels".

---

### Task 9: README and browser check

**Files:**
- Modify: `README.md` ("What it does": Browse, category pages, search, Following; blacklist applies to browsing), `scripts/smoke/watch.mjs` (optional extra step `--browse` that also opens `/browse`, one category page and `/search?q=minecraft` with the same host and CSP checks)

- [ ] **Step 1: Update the README and the smoke script.**
- [ ] **Step 2: Live check.** Use a scratch DB and `RELAY_PHP_FALLBACK=true php artisan serve`. Run the smoke script with `--browse` against a live login. Expected: exit 0, only the origin contacted, 0 CSP console messages. Optionally also run the container check as in phase 1, Task 18.
- [ ] **Step 3: Run the whole suite.** `php artisan test`: PASS.
- [ ] **Step 4: Commit** with the message "Document browsing; smoke check covers browse, category and search".
