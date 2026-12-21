# Layout Rework: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give StreamRadar a Twitch-like interface:
- a top bar with an account menu, full-width pages and Follow wording;
- Following (Live / Categories with an "All categories" tile / Channels) replacing the Streams dashboard and Tracking page;
- Browse → Live Channels;
- a category page with "Your matches" and Filters;
- a channel page with Home, About and Schedule tabs and theatre mode.

**Architecture:** Rework in place. The shared layout (`AppLayout.vue`, `AppNav.vue`) is rebuilt. New Following routes reuse the Dashboard query and the Tracking endpoints. Old routes redirect. No data migration. Three phases, each shippable: shell (Tasks 1–4), Following and Browse (Tasks 5–9), channel page (Tasks 10–11).

**Tech Stack:** Laravel 13, Inertia 3, Vue 3 + TypeScript (vue-tsc), Tailwind 4, Pest 4, hls.js player (unchanged).

**Spec:** `docs/superpowers/specs/2026-12-20-layout-rework-design.md`. Mockups: https://claude.ai/artifact/9dPZPgAsL9GGPqSP2VemDV (Option 1 and the channel page).

## Global Constraints

- No new runtime dependencies, no second UI framework or kit. Tailwind classes in the existing style (zinc greys, purple accent).
- `npm run typecheck` (0 errors), `vendor/bin/pint --test` and the full `php artisan test` stay green.
- The browser contacts only the StreamRadar origin. New Twitch images (panels) go through the image relay.
- **Routes and data:**
  - Every page and JSON endpoint stays behind `auth`. Pages that call Twitch use `throttle:browse`.
  - No migration that renames or drops columns.
  - Old URLs `/`, `/tracking` and `/following` keep working through redirects or the same route.
- **Wording:** user-visible "Track/Untrack/Tracking/tracked" becomes "Follow/Unfollow/Following/followed". Code identifiers, route names and endpoint paths of the existing tracking API stay.
- **Accessibility:**
  - real `<a>` and `<button>` elements, with `aria-label` on icon buttons;
  - the account menu is keyboard-operable (Enter or Space opens it, Escape closes it, focus returns to its button);
  - text contrast is at least 4.5:1 in light and dark themes.
- **Repository link:** `https://github.com/Lur1fa/StreamRadar`.
- **Commits:** every message ends with only `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. No `Claude-Session:` line.

## Review Focus

1. **A brand-new account with nothing followed.** `/` lands on Following → Live. Every Following tab, including "All categories", shows an empty state with a next step, with no error. Pinned in Task 5 (`empty account sees empty states`).
2. **Old bookmarks and post-login landing.** `/`, `/tracking` and `/tracking?tab=…` redirect to the right Following tab, and sign-in still lands on Following. Pinned in Task 5 (`old urls redirect`).
3. **A followed category that is paused, or has no matches.**
   - "Your matches" says so: "Paused, resume in Filters" or "No live streams pass your filters right now".
   - It offers "All live".
   - Filters stay editable.

   Pinned in Task 7 (`paused category explains itself`).
4. **A channel whose schedule is null, or whose panels lack image or text.**
   - No Schedule tab.
   - Panels with neither image nor text are skipped.
   - Extension panels are skipped.

   Pinned in Task 10 (`about data tolerates gaps`).
5. **Escape with several layers open.**
   - Escape while the account menu is open closes only the menu.
   - Escape in theatre mode exits theatre.
   - Typing in chat or search never triggers the theatre shortcut.

   Pinned in Task 11 (browser check).

---

### Task 1: Version and repository in shared props

**Files:**
- Modify: `config/app.php` (add `'version' => env('APP_VERSION')`), `app/Http/Middleware/HandleInertiaRequests.php`, `Dockerfile`, `.github/workflows/docker-publish.yml`, `.env.example`
- Test: `tests/Feature/SharedPropsTest.php` (create or extend the existing shared-props test)

**Interfaces:**
- Produces shared prop `app: { version: string, repository: string }`. This is a new key, not part of `appSettings`.
- `version` is `config('app.version')`. When that is empty, it falls back to the output of `git describe --tags --always` from `base_path()` (cached forever in the request lifecycle via a static), and then to `'dev'`.
- `repository` is the constant URL above.
- **Docker:** `Dockerfile` gains `ARG APP_VERSION=dev` and `ENV APP_VERSION=$APP_VERSION`. `docker-publish.yml` passes `build-args: APP_VERSION=${{ steps.meta.outputs.version }}`. For a tag push that is the semver; for main it is `main`. Append the short SHA when it isn't semver: compute it in a step, with `${GITHUB_SHA::7}`.

- [ ] **Step 1: Write failing tests**
  - `shared props carry app version and repository`, with `APP_VERSION=1.4.0` set via `config()`. Expect `props.app.version === '1.4.0'` and `props.app.repository === 'https://github.com/Lur1fa/StreamRadar'`.
  - `version falls back when unset`: expect a non-empty string.
- [ ] **Step 2: Run and see them fail.** `php artisan test --filter=SharedPropsTest`.
- [ ] **Step 3: Implement.** Also add `APP_VERSION=` (empty) to `.env.example` with a comment.
- [ ] **Step 4: Run and see them pass.** Then run the full suite and pint.
- [ ] **Step 5: Commit.** Message: "Expose the app version and repository to the frontend".

### Task 2: Top bar, account menu, full width

**Files:**
- Modify: `resources/js/layouts/AppLayout.vue`, `resources/js/components/AppNav.vue`, `resources/js/components/ThemeToggle.vue` (only if it needs a menu-item variant), `resources/js/types/*` (the `app` prop type)
- Create: `resources/js/components/AccountMenu.vue`

**Interfaces:**
- Consumes: the `app.version` and `app.repository` shared props (Task 1).
- **Top bar.** Sticky, `h-14`, left to right:
  - logo → `/following`;
  - links "Following" → `/following` (active for `/following*`) and "Browse" → `/browse` (active for `/browse*`, `/category*`, `/search*`);
  - the centred search form (today's behaviour, submitting to `/search?q=`);
  - an alert bell link → `/alerts` (`aria-label="Alerts"`);
  - `AccountMenu`.
- **`AccountMenu`:** a button showing the user's initial. Its popover shows, in order:
  - the name and role;
  - Alerts, Blacklist, History;
  - Settings, Users (admin only), Account;
  - the theme switch;
  - Sign out (POST `/logout`);
  - the footer line "StreamRadar {version} · Repository" (link with `target="_blank" rel="noopener noreferrer"`).

  The popover has `aria-haspopup="menu"` and `aria-expanded`. It closes on Escape, an outside click and Inertia navigation (`router.on('navigate')`). On Escape it calls `stopPropagation()`, so page-level Escape handlers (theatre, Task 11) don't also fire.
- **Removed:** the old tab row and its sliding indicator; the footer (the repository link moves to the menu).
- **Main content:** drop `max-w-7xl mx-auto`. Use `px-4 sm:px-6 lg:px-8 py-6 w-full`. Settings, Account, Alerts, Blacklist, History and Users keep a readable width inside the page (`max-w-5xl`).
- **Narrow screens:** below `sm`, search becomes an icon button that opens the search field full-width under the bar.

- [ ] **Step 1: Implement.**
- [ ] **Step 2: Build and test.** `npm run typecheck` gives 0, and `npm run build` and `php artisan test` pass.
- [ ] **Step 3: Browser check.**
  - Use Chromium/Playwright, which are preinstalled; don't install them. Run on a scratch server: `. /tmp/claude-0/s/853417079186/scratchpad/env.sh; php artisan serve --port=8099`, user a@b.test / secret-pass-123.
  - Open `/browse`. The tab row and footer are gone and the content spans the full width.
  - Open the account menu with Enter. Every item is present, the version shows, and Escape closes the menu and focuses the button.
  - On a 390 px viewport the bar doesn't overflow.
  - Take screenshots for the report, and don't commit them.
- [ ] **Step 4: Commit.** Message: "Top bar with account menu; full-width pages".

### Task 3: Follow wording

**Files:**
- Modify: every Vue page or component with user-visible Track wording (grep `-i 'track'` in `resources/js`), the flash messages in `app/Http/Controllers/*` (grep `Track`), `README.md`, and the tests asserting those strings.

**Interfaces:** text only. Track → Follow, Untrack → Unfollow, Tracking → Following, tracked → followed, Tracking page title → "Following". Don't rename identifiers, routes or translation keys.

- [ ] **Step 1: Write a failing test**, `flash messages use follow wording`. Following a category through the existing store endpoint flashes a message containing "Follow". Following a channel does the same.
- [ ] **Step 2: Implement.** Update the existing tests that assert the old strings.
- [ ] **Step 3: Build and test.** Run typecheck, build, the full suite and pint. Then `grep -rni "untrack\|\btrack\b\|tracking" resources/js` should list only identifiers and route names. Paste the grep output into the report.
- [ ] **Step 4: Commit.** Message: "Follow/Unfollow wording throughout".

### Task 4: Image fallback, sharper art, Background sync

**Files:**
- Create: `resources/js/components/SmartImage.vue`
- Modify:
  - `CategoryTile.vue`, `Category.vue`, `LiveStreamCard.vue`, `StreamCard.vue`, `VideoTile.vue`, `ClipTile.vue`, and the channel header and avatar spots in `Channel.vue`, `Video.vue`, `Clip.vue`, `Search.vue`, `Following.vue`, `Dashboard.vue`, `Tracking.vue` (wherever `<img>` shows Twitch art)
  - `app/Services/Twitch/GqlQueries.php` (box art 285×380 wherever a tile shows it)
  - `resources/js/pages/Settings.vue`
  - `app/Http/Controllers/SyncController.php` (status payload, if it needs extending)
- Test: `tests/Feature/Controllers/SyncControllerTest.php`, extending the status payload test.

**Interfaces:**
- **`SmartImage.vue`.** Props `{ src?: string | null; kind: 'category' | 'avatar' | 'thumbnail'; alt: string; class?: string }`.
  - It renders `<img loading="lazy">`. On `error`, or when `src` is empty, it renders a placeholder of the same box:
    - `category`: a controller stroke icon centred on zinc-800;
    - `avatar`: the first letter of `alt` on zinc-700, round;
    - `thumbnail`: a 16:9 zinc-800 block.
  - Decorative icons are `aria-hidden`, and the placeholder keeps `role="img" aria-label=alt`.
- **Box art size.** Request 285×380 wherever tiles show it, and keep 52×72 for small lists. Tiles call `sizedImage(url, 285, 380)`. Spots 72 px wide or narrower keep 144×192.
- **Settings "Auto Scanning / Twitch API Usage" section.** Replace it with "Background sync":
  - the sync-frequency field, as today;
  - last sync time and result;
  - next sync;
  - categories and channels scanned;
  - streams kept;
  - a "Sync now" button posting to `/sync`.

  Add to `/sync/status` whichever of these fields it lacks: `last_sync_at`, `last_result` (`ok`/`failed` + message), `next_sync_at`, `categories_scanned`, `channels_scanned`, `streams_kept`. Derive them from existing settings and counts; add no new tables.

- [ ] **Step 1: Write failing tests**, `sync status reports last, next and counts`, asserting the JSON keys above with their types.
- [ ] **Step 2: Implement**, including replacing every Twitch `<img>` listed with `SmartImage`.
- [ ] **Step 3: Build and test.** Run typecheck, build, the full suite and pint.
- [ ] **Step 4: Browser check.** On a scratch server, search for "Pixel Survivors: Defense" (it has no art). The tile shows the controller placeholder, not an empty box, and Browse tiles look sharp at 285×380. Settings shows "Background sync".
- [ ] **Step 5: Commit.** Message: "Image placeholders, sharper category art, Background sync settings".

### Task 5: Following routes, Live and Channels, redirects

**Files:**
- Modify: `routes/web.php`, `app/Http/Controllers/FollowingController.php`, `resources/js/pages/Following.vue`
- Create: `resources/js/components/FollowingTabs.vue`
- Test: `tests/Feature/Controllers/FollowingControllerTest.php`

**Interfaces:**
- Routes, all `auth`:
  - `GET /following` → `following.index` (the Live tab);
  - `GET /following/categories` → `following.categories` (Task 6);
  - `GET /following/categories/all` → `following.all` (Task 6);
  - `GET /following/channels` → `following.channels`.
- `GET /` (`dashboard`, name kept) becomes `redirect()->route('following.index')`.
- `GET /tracking` (`tracking.index`, name kept) becomes `redirect()->route('following.categories')`.
- Sign-in still uses `redirect()->intended('/')`, which now lands on Following.
- `FollowingTabs.vue` renders Live, Categories and Channels as links, with `aria-current` on the active one.
- **Live:** live followed channels as cards. Reuse what `FollowingController` builds today, through `LiveStreamCard` with `StreamActions`. Empty state: "None of the channels you follow are live." and a link to Browse.
- **Channels:** every followed channel (`TrackedChannel`, owner-scoped) as rows: `SmartImage` avatar, name linking to `/channel/{login}`, Live badge or "Offline", and an Unfollow button (today's `tracking.destroy-channel`).
  - Above the list: the "Follow a channel" form (today's `tracking.store-channel`, field `login`).
  - Empty state: "You don't follow any channels yet."
- **Phase-1 shells:** `Dashboard.vue` and `Tracking.vue` stay in the codebase until Tasks 6 and 9 replace them. Remove their nav links (Task 2 already did).

- [ ] **Step 1: Write failing tests.**
  - `old urls redirect`: `/` → `/following`, `/tracking` → `/following/categories`, `/tracking?tab=channels` → `/following/categories`. After login, `/login` POST lands on `/following` after the redirect chain.
  - `empty account sees empty states`: a fresh user gets 200 with empty lists on `/following` and `/following/channels`.
  - `channels tab lists followed channels with live state`: fake one live and one offline. Expect both rows and the correct live flags.
  - `guests are redirected` for each new route.
- [ ] **Step 2: Run and see them fail. Implement. Run and see them pass.** Then run the full suite and pint, typecheck and build.
- [ ] **Step 3: Commit.** Message: "Following with Live and Channels tabs; redirect old pages".

### Task 6: Following → Categories and the All categories view

**Files:**
- Modify: `app/Http/Controllers/FollowingController.php`, `app/Http/Controllers/DashboardController.php` (extract the stream query into a reusable method), `resources/js/pages/Dashboard.vue` (becomes the All categories page), `routes/web.php`
- Create: `app/Services/Radar/KeptStreams.php`, `resources/js/pages/FollowingCategories.vue`
- Test: `tests/Feature/Controllers/FollowingCategoriesTest.php`, `tests/Unit/Services/Radar/KeptStreamsTest.php`

**Interfaces:**
- `KeptStreams::query(User $user, array $filters = []): Builder` is today's DashboardController query, moved and unchanged:
  - streams in the owner's categories, plus active followed channels;
  - `missing_since` null;
  - no offline thumbnails;
  - optional `lang`, `min_viewers`, `hide_mature`, `search` and `sort` (`viewers_desc|viewers_asc|name|started`).
- `KeptStreams::countsByCategory(User $user): array<int categoryId, int>` gives the match badges.
- `following.categories` renders `FollowingCategories` with:
  - `categories`: owner-scoped followed categories, each `{id, name, slug, box_art_url, is_active, matches}`, ordered active first, then by name;
  - `totalMatches`.
- The grid shows the "All categories" tile first (links to `following.all`, badge `totalMatches`), then one tile per category (`CategoryTile` with a match badge and "Paused" when inactive). Each tile links to `/category/{slug}?name=…&view=matches`.
- A "Follow a category" button opens today's category search (`tracking.search` and `tracking.store-category`) in a dialog.
- `following.all` renders the existing Dashboard page, retitled "All categories", using `KeptStreams::query` with the same request filters.
- `DashboardController` is reduced to the redirect from Task 5, plus whatever `following.all` reuses.

- [ ] **Step 1: Write failing tests.**
  - `counts by category match kept streams`: three streams in category A, one missing, one in B. Expect `{A: 2, B: 1}`.
  - `all categories shows today's dashboard list`: it includes a followed channel's live stream outside any category. Search and sort work.
  - `categories tab lists followed categories with badges, paused last`.
- [ ] **Step 2: Run and see them fail. Implement. Run and see them pass.** Then run the full suite, pint, typecheck and build.
- [ ] **Step 3: Commit.** Message: "Following → Categories with match counts and All categories".

### Task 7: Category page: Follow, Your matches, Filters

**Files:**
- Modify: `app/Http/Controllers/CategoryController.php`, `resources/js/pages/Category.vue`
- Create: `resources/js/components/CategoryFilters.vue`
- Test: `tests/Feature/Controllers/CategoryMatchesTest.php`

**Interfaces:**
- **Follow button.** `CategoryController::show` adds the props `followed: ?{id, is_active, filter_source, languages, keywords, min_viewers, min_avg_viewers, tags, notifications_enabled}` and `matches: ?{items, …}`.
  - The header shows a Follow button when not followed (POST `tracking.store-category` with the Twitch id and name), and Unfollow when followed (DELETE `tracking.destroy-category`).
- **View switch.**
  - The query `view=matches|live` defaults to `matches` when followed, else `live`.
  - With `view=matches`, the controller returns `KeptStreams::query($user, ['category_id' => …] + request filters)`. Add a `category_id` filter to `KeptStreams`.
  - The page shows today's Dashboard search, sort and min-viewers controls over those cards.
  - With `view=live`, the page is today's page, unchanged.
  - A two-option toggle, "Your matches" / "All live", switches the view (followed categories only).
- **`CategoryFilters.vue`** is a panel opened by a "Filters" button, followed categories only. It holds today's per-category edit form from `Tracking.vue`: active, notifications, filter source global/custom, languages, keywords, min viewers, min average viewers and tags.
  - It saves through `tracking.update-category` and has a "Sync now" button (`tracking.sync-category`).
  - Move the form code; don't copy it.
- **Empty states:**
  - **Paused:** "This category is paused. Resume it in Filters to see matches." with a button that opens Filters, plus a link "All live".
  - **No matches:** "No live streams pass your filters right now." plus "All live".

- [ ] **Step 1: Write failing tests.**
  - `followed category defaults to matches`.
  - `matches view lists only this category's kept streams`.
  - `paused category explains itself`: the paused prop is set and matches are empty, and the page's `followed.is_active` is false.
  - `unfollowed category is the live view with a follow action`.
  - `filters update reuses tracking.update-category`.
- [ ] **Step 2: Run and see them fail. Implement. Run and see them pass.** Then run the full suite, pint, typecheck and build.
- [ ] **Step 3: Browser check.** Follow a category from its page. Expect the Follow button to become Unfollow, Following → Categories to show it, and the Filters panel to save.
- [ ] **Step 4: Commit.** Message: "Category page: Follow, Your matches and Filters".

### Task 8: Browse → Live Channels

**Files:**
- Modify: `app/Services/Twitch/GqlQueries.php`, `app/Services/Twitch/TwitchGqlService.php`, `app/Http/Controllers/BrowseController.php`, `routes/web.php`, `resources/js/pages/Browse.vue`
- Test: `tests/Unit/Services/Twitch/TwitchGqlBrowseTest.php`, `tests/Feature/Controllers/BrowseControllerTest.php`, plus a new fixture `tests/Fixtures/twitch/gql/top_streams.json` (capture or hand-make, with no real tokens)

**Interfaces:**
- `TwitchGqlService::topStreams(): list<array>` makes one request: `streams(first: 30)` with `STREAM_FIELDS`, mapped like the category-stream items and cached for 60 s. No cursor, ever.
- `GET /browse?tab=categories|live`: `live` renders the Browse page with `streams` (blacklist applied per request, images relayed) and no cursor.
  - The page shows "Categories" and "Live Channels" tabs as links.
  - Under the live grid: "Top 30 live channels. Twitch shows no more without signing in."

- [ ] **Step 1: Write failing tests.**
  - `topStreams requests first 30 without a cursor`.
  - `live tab applies the blacklist`.
  - `live tab relays thumbnails`, using `assertNoThirdPartyImageUrls`.
- [ ] **Step 2: Run and see them fail. Implement. Run and see them pass.** Then run the full suite and pint.
- [ ] **Step 3: Commit.** Message: "Browse → Live Channels".

### Task 9: Settings → Filters; retire the Tracking page

**Files:**
- Modify: `resources/js/pages/Settings.vue`, `app/Http/Controllers/SettingsController.php` (pass tag filters)
- Delete: `resources/js/pages/Tracking.vue`, and any now-unused props or methods in `TrackingController` (keep every endpoint Tasks 5–7 use)
- Test: `tests/Feature/Controllers/SettingsControllerTest.php`

**Interfaces:**
- Settings gains a "Filters" section holding:
  - the global default languages field, moved here if it isn't already in this section;
  - tag filter management, moved from `Tracking.vue`: list, create, edit and delete through `tracking.store-tag-filter`, `tracking.update-tag-filter` and `tracking.destroy-tag-filter`.
- `SettingsController::index` passes `tagFilters` (owner-scoped).
- `TrackingController::index` is gone: Task 5 made `/tracking` a redirect. Remove the Inertia `Tracking` page.

- [ ] **Step 1: Write failing tests.** `settings page lists tag filters`. `tag filter endpoints still work`.
- [ ] **Step 2: Run and see them fail. Implement. Run and see them pass.** Then run the full suite and pint, typecheck and build.
- [ ] **Step 3: Confirm nothing references the removed page.** `grep -rn "'Tracking'" app resources` should find no references to the Inertia `Tracking` page.
- [ ] **Step 4: Commit.** Message: "Tag filters in Settings; retire the Tracking page".

### Task 10: Channel About and schedule data

**Files:**
- Modify: `app/Services/Twitch/GqlQueries.php`, `app/Services/Twitch/TwitchGqlService.php`, `config/relay.php` (add `panels.twitch.tv` to `image_hosts`), `docker/nginx.conf.template` (the `/relay/img` host allowlist), `app/Http/Controllers/ChannelController.php`
- Test: `tests/Unit/Services/Twitch/TwitchGqlChannelAboutTest.php`, plus a new fixture `tests/Fixtures/twitch/gql/channel_about.json` captured from a channel with panels and a schedule. Extend `tests/Feature/Commands/RenderNginxConfigCommandTest.php` and the image relay tests.

**Interfaces:**
- `TwitchGqlService::channelAbout(string $login): ?array` returns:

  ```
  { description: ?string,
    panels: list<{title: ?string, description: ?string, image_url: ?string, link_url: ?string}>,
    socials: list<{name: string, url: string}>,
    schedule: list<{start_at: string, end_at: ?string, title: ?string, category: ?string}> }
  ```

  It is one GraphQL request: `user(login){ description panels{ … on DefaultPanel{title description imageURL linkURL} } channel{ socialMedias{name url} schedule{ segments{startAt endAt title categories{name}} } } }`, cached 10 min per login.
  - It skips non-default panels, and panels whose title, description and image are all empty.
  - It drops past segments and keeps at most 20 upcoming ones.
  - It returns null for an unknown user.
- `ChannelController::show` adds an `about` prop: images relayed at response time, link URLs only when `https`, schedule empty when absent.
- **Image relay:** `panels.twitch.tv` is accepted by `ImageRelay`, the nginx `/relay/img` location and the PHP fallback route.

- [ ] **Step 1: Capture the fixture and commit it.** Use the existing capture command if it fits, otherwise a one-off script; scrub any IPs.
- [ ] **Step 2: Write failing tests.**
  - `about maps panels, socials and schedule`.
  - `about data tolerates gaps`: null schedule gives `[]`; an extension panel is skipped; an empty panel is skipped; a non-https link becomes null.
  - `panel images are relayed`.
  - `nginx template allows panels.twitch.tv`.
- [ ] **Step 3: Run and see them fail. Implement. Run and see them pass.** Then run the full suite and pint.
- [ ] **Step 4: Commit.** Message: "Channel About and schedule data; relay panel images".

### Task 11: Channel page layout and theatre mode

**Files:**
- Modify: `resources/js/pages/Channel.vue`, `resources/js/components/VideoPlayer.vue` (a theatre button and an emitted event only), `resources/js/layouts/AppLayout.vue` (hide the top bar in theatre)
- Create: `resources/js/components/ChannelAbout.vue`, `resources/js/composables/useTheatre.ts`

**Interfaces:**
- Consumes the `about` prop (Task 10) and today's videos and clips props.
- **Layout, following the mockup:**
  - The main column holds the player (16:9, `max-height: calc(100vh - 56px - 120px)`, centred black background).
  - Below the player is the info row: `SmartImage` avatar with a red ring when live, name, title, category link, tags, the Follow/Unfollow button (today's tracking endpoints), viewers and uptime. The blacklist note and its button stay.
  - The tabs are Home, About, Schedule (only when `about.schedule` is non-empty), Videos and Clips, through `?tab=` links (Videos and Clips keep today's behaviour).
  - The chat column on the right is 340 px with a collapse button. Its state is stored in localStorage `sr.chat.collapsed`.
- **Tabs:**
  - **Home:** "Recent broadcasts" (6 `VideoTile`s from `channelVideos(login,'archive','time',null,6)`), "Popular clips" (6 `ClipTile`s, period week), then `ChannelAbout`. An offline channel opens on Home, with today's offline card in the player area.
  - **About:** `ChannelAbout`, holding the description, the panels grid (image, title, plain-text description, link with `rel="noopener noreferrer"`) and the social links.
  - **Schedule:** upcoming segments grouped by local day, each with time range, title and category.
- **Theatre mode, through `useTheatre()`:**
  - It returns `{ theatre: Ref<boolean>, toggle(): void }`, persisted in localStorage `sr.theatre`.
  - When on, AppLayout hides the top bar, Channel hides the info row and tabs, and the player and chat fill the viewport.
  - The player gets a theatre button (`aria-label="Theatre mode (Alt+T)"`).
  - Keys:
    - Alt+T toggles it.
    - Escape exits it, but only when no menu or dialog handled the Escape: check `event.defaultPrevented`, and have AccountMenu call `preventDefault`.
    - Keys are ignored while focus is in an input, a textarea or a contenteditable element.

- [ ] **Step 1: Implement.**
- [ ] **Step 2: Build and test.** Run typecheck and build, and the full `php artisan test`.
- [ ] **Step 3: Browser check on a scratch server with a live channel.**
  - **Layout:** the info row and tabs sit below the player and chat is on the right. A channel with a schedule shows the Schedule tab; one without, for example a channel whose `channel.schedule` is null, doesn't.
  - **Theatre:** Alt+T enters theatre (the top bar is gone and the player fills the width). Escape exits.
  - **Escape order:** with the account menu open, Escape closes only the menu.
  - **Typing:** typing "t" in search, or Alt+T in the search input, doesn't toggle theatre.
  - **Narrow screens:** a 390 px viewport stacks chat below the player.
  - **Player:** a live stream plays for 30 s with no restart.
- [ ] **Step 4: Update the README** where it describes the channel page and navigation, using Follow wording.
- [ ] **Step 5: Commit.** Message: "Channel page with Home, About, Schedule and theatre mode".
