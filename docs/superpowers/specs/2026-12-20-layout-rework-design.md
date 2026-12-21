# Layout rework: design

Date: 2026-12-20. Status: ready for approval. Mockups (private): https://claude.ai/artifact/9dPZPgAsL9GGPqSP2VemDV ("Option 1" and "Channel page" artboards; Option 2 was rejected).

## 1. Intent

StreamRadar (phases 1–3 merged) is a private Twitch frontend with a "radar": it scans tracked categories, filters streams and alerts on matches. Its interface still looks like the original radar tool:
- a centred column;
- a row of nine tabs (Streams, Browse, Following, Tracking, Alerts, Blacklist, History, Users, Settings) that overflows with a scrollbar;
- "Track" wording;
- a channel page with the player in a narrow column.

The owner wants it to feel like Twitch itself: full width, a bigger player, Twitch's navigation and wording, a Twitch-style channel page, and theatre mode. The radar should be folded into that structure rather than sit beside it.

Success: someone who uses Twitch finds their way around without thinking, the player is as large as on Twitch, and nothing the radar does today is lost.

## 2. Goals, non-goals, anti-goals

**Goals**
- A top bar instead of the tab row, with the scrollbar gone.
- Following (Live, Categories, Channels) replaces the Streams dashboard and the Tracking page.
- Browse gains a Live Channels tab.
- A Twitch-style channel page, with theatre mode.
- Pages use the full width.
- Follow/Unfollow wording.
- Category art: a placeholder where art is missing, and sharper images.
- The repository link and version sit in the account menu.
- The outdated "Auto Scanning / Twitch API Usage" section is replaced.

**Non-goals (later pieces)**
- These come in the next piece, "Player polish": player tooltips and keyboard shortcuts beyond theatre mode, the stats panel, and ad avoidance (backup player types during ad breaks).
- Followed-channels sidebar (rejected).
- Logged-in Twitch features (chat sending, real Twitch follows).
- New radar features.

**Anti-goals** (failure even if it looks right)
- Any radar capability lost: per-category filters, global defaults, tag filters, alerts, blacklist, history, manual category sync, per-channel tracking.
- Stored data needing re-entry, or migrations that rename or drop columns.
- Old URLs (`/`, `/tracking`, `/following`) breaking bookmarks without a redirect.
- The browser contacting anything but the StreamRadar origin.
- A second UI framework or component library.

## 3. Decisions made with the owner

- **Navigation: Option 1, a top bar only, with no sidebar.** Left to right:
  - logo (link to Following);
  - Following;
  - Browse;
  - search (centred, the existing search behaviour);
  - alert bell;
  - account menu.
- **Account menu contents:** user name and role; then Alerts, Blacklist, History; then Settings, Users (admins only), Account; then the theme switch and Sign out; then "StreamRadar {version} · Repository".
- **The radar's filtered finds live in the category (owner picked "A").**
  - Following → Live shows only followed channels.
  - Following → Categories lists followed categories with a match count.
  - Opening one shows the streams your filters let through.
- **Channel page as in the mockup:**
  - player at full width;
  - info row below it (avatar, name, title, category, tags, Follow, viewers and uptime);
  - tabs Home, About, Schedule, Videos, Clips;
  - chat on the right;
  - theatre mode.
- **Implementation approach: rework in place.**
  - Shared layout and pages rebuilt.
  - Old routes redirect.
  - No parallel UI behind a switch, and no UI kit.
  - Phases ship independently (section 7).

## 4. What Twitch allows (checked 2026-12-20, anonymous)

- **Top live streams (Browse → Live Channels).** The top-level `streams(first:)` is capped at 30, and cursors are refused, so the tab shows the top 30 and says so.
- **About data.** `user.description`, `user.panels` (DefaultPanel: title, description, imageURL, linkURL) and `channel.socialMedias {name url}` all work.
  - Panel images are on `panels.twitch.tv`, which must be added to the image relay allowlist (nginx template and PHP fallback).
- **Schedule.** `channel.schedule { segments { startAt endAt title categories{name} } }` works. It is `null` for channels without a schedule, and `segments` takes no `first` argument.
- **Box art.** `boxArtURL(width:285,height:380)` gives Twitch's tile size.
  - For a category without art, the CDN answers 302 to `ttv-static/404_boxart-…`.
  - The image relay correctly refuses redirects, so the `<img>` errors. The client must show a placeholder on error.

## 5. Design

### 5.1 Shared layout (`AppLayout.vue`, `AppNav.vue`)

- **Top bar.** It is sticky and 56 px tall, containing the items in section 3.
  - The search box keeps today's behaviour, plus the nav quick-search suggestions if they exist today.
  - The alert bell opens Alerts, and shows a dot when alerts fired since the last visit, if that is cheap to derive; otherwise it is a plain link.
- **Account menu.** A real menu button with an `aria-haspopup` popover. It closes on Escape, an outside click and navigation, and is keyboard reachable.
  - It replaces the old tab row and the theme toggle's current spot.
  - Users appears only for admins.
- **Content.** Full width with comfortable side padding (24–32 px), and no `max-w-7xl` wrapper.
  - Grids use auto-fill columns, so wide screens show more cards.
  - Forms and settings pages keep a readable max width inside the full-width page.
- **Narrow screens.** Following and Browse stay in the top bar, and search collapses to an icon.
- **Footer.** Removed. Its repository link and version move into the account menu.
- **Version.**
  - `config('app.version')` reads `APP_VERSION`.
  - The Docker image sets `APP_VERSION` at build time from the docker-publish metadata: the tag version for releases, otherwise `main` or the branch name plus the short SHA.
  - Local/dev falls back to `git describe --tags --always` when available, else "dev".
  - It is shared to the frontend through Inertia shared props.
- **Repository link:** `https://github.com/Lur1fa/StreamRadar`.

### 5.2 Following (`/following`, the new home)

- **Home page.** `/` redirects to `/following` (Live). After sign-in users land there. `/tracking` redirects to `/following/categories`.
- **Tabs.** These are real URLs: `/following` (Live), `/following/categories`, `/following/channels`.
- **Live.** Followed channels that are live: today's "Live now" from the Following page, as cards in the stream-card grid. There is an empty state with a link to Browse.
- **Categories.** Followed categories as tiles.
  - **"All categories" tile (owner decision).** It comes first in the grid and opens today's combined Streams list: every stream the radar kept across all followed categories, plus live followed channels. It has the Dashboard's search, sort and min-viewers controls and its stream actions. Route: `/following/categories/all`. This keeps the radar's cross-category view.
  - Each tile shows box art, name, viewers, and a match badge. The badge is the number of live streams the radar currently keeps for that category, after filters and the blacklist: today's Dashboard query, grouped by category.
  - A "Follow a category" button opens today's Track-category search (the same endpoint).
  - Paused categories show greyed out, with a "Paused" label.
- **Channels.** Every followed channel, live or offline: avatar, name, live state or last seen, and an Unfollow action. Per-channel options that exist today stay on the row.
  - "Follow a channel by login" stays, as today's form.
- **Old Dashboard features.** Streams search, sort and the min-viewers field move to the filtered category view (5.4) and to Following → Live.

### 5.3 Browse (`/browse`)

- **Tabs:** Categories (today's page) and Live Channels (new).
- **Live Channels.**
  - Top live streams across Twitch through `streams(first: 30)`, cached 60 s.
  - The blacklist applies.
  - There is no "Load more". A one-line note says "Top 30 live channels; Twitch shows no more without signing in."
- **Tiles.** Category tiles request 285×380 art.

### 5.4 Category page (`/category/{slug}`)

- **Header.** Today's header gains a Follow/Unfollow button. Following a category is today's "Track".
- **For a followed category:**
  - The page opens on "Your matches": the radar's kept streams for this category, from the database, with the Dashboard's search, sort and min-viewers controls.
  - A switch, "Your matches / All live", toggles between those and today's Twitch list with its language and tag filters.
  - A "Filters" button opens a panel with today's per-category settings: the global/custom filter source, languages, keywords, min viewers, min average viewers, tag filter, pause or resume, and "Sync now". These are today's TrackingController endpoints, unchanged.
- **For a category that isn't followed:** today's page unchanged, plus the Follow button.
- **Tag filters.** The account-wide tag filter management (today's "Tag Filters" box on Tracking) moves to Settings → a new "Filters" section, next to the global default languages.

### 5.5 Channel page (`/channel/{login}`)

- **Layout.**
  - Player at full width of the main column (16:9, capped so it fits the viewport).
  - Chat column on the right, 340 px, collapsible.
  - Below the player, an info row: avatar with a live ring, name, stream title, category link, tags, the Follow/Unfollow button, viewers and uptime.
  - The blacklist note and the "Remove from blacklist" button stay.
- **Tabs (`?tab=`):**
  - **Home** (default, live or not): a "Recent broadcasts" row (6 VideoTiles), a "Popular clips" row (6 ClipTiles, period week), then the About content.
  - **About:** description, panels (image, title, Markdown-free plain description, link with `rel="noopener noreferrer"`), and social links. Panel images are relayed. Extension panels are skipped.
  - **Schedule:** shown only when `channel.schedule` is non-null. Upcoming segments, grouped by day, in the viewer's local time.
  - **Videos and Clips:** today's tabs, unchanged.
- **Offline channel.** The player area shows the offline card (last broadcast) and the page opens on Home.
- **Theatre mode.**
  - The top bar and info row hide, and the player and chat fill the window.
  - The theatre button on the player toggles it, as do Alt+T and Esc (Esc exits only).
  - The state is remembered per browser (localStorage), like Twitch.
  - Full screen stays separate.
- **Data.**
  - About and schedule come from GraphQL in one query, cached 10 min per login, with images relayed at response time.
  - Home's rows reuse `channelVideos`/`channelClips`.

### 5.6 Wording

- Track/Untrack become Follow/Unfollow, Tracking becomes Following, and "tracked" becomes "followed". This applies to the UI, flash messages and README.
- Code identifiers and routes for the old endpoints keep their names. Only user-visible text changes.

### 5.7 Images

- **Fallback component.** A small `ImageWithFallback` (or a directive) shows a neutral placeholder on `error` or a missing URL:
  - a controller icon for categories;
  - initials or a person glyph for avatars;
  - a muted 16:9 block for thumbnails.

  It is used everywhere category art, avatars and thumbnails appear.
- **Category art** requests 285×380 (tiles) and 144×192 only where shown small (≤ 72 px wide).

### 5.8 Settings

- **Sync section.** The "Auto Scanning / Twitch API Usage" section, which estimates Helix API usage, is replaced with "Background sync":
  - the sync frequency setting, as today;
  - last sync time and result;
  - next sync;
  - categories and channels scanned;
  - streams kept;
  - a "Sync now" button (today's `/sync`).

  Data comes from today's `/sync/status`, extended if needed.
- **Filters section.** Settings gains it: global default languages (moved from wherever it is today, if elsewhere) and tag filter management (from Tracking).

## 6. Constraints

- **Stack.** Laravel 13, Inertia 3, Vue 3 + TypeScript, Tailwind 4. No new runtime dependencies. `npm run typecheck`, `pint --test` and the full Pest suite stay green in CI.
- **Origin.** The browser contacts only the origin: new images (panels) go through the relay, and its allowlist is updated in the nginx template and the PHP fallback.
- **Auth and throttling.** All new pages and JSON endpoints sit behind `auth`. Pages that call Twitch use `throttle:browse`.
- **Data.** No data migration is needed. Routes that move keep redirects.
- **Accessibility.** Real links and buttons, labelled icon buttons, a keyboard-usable account menu and theatre toggle, and 4.5:1 text contrast in both themes.
- **Commits.** Messages end with only `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`, with no `Claude-Session:` line.

## 7. Phases (each shippable)

1. **Shell:**
   - top bar, account menu, full width, footer removal, version and repository link;
   - Follow wording;
   - image fallback and sharper art;
   - Settings "Background sync".
2. **Following and Browse:**
   - Following Live, Categories and Channels;
   - redirects from `/` and `/tracking`;
   - Browse → Live Channels;
   - category page Follow, "Your matches", the Filters panel and Settings → Filters.
3. **Channel page:** new layout, About, Schedule, Home and theatre mode.

## 8. Calls made during review (builder check)

These are the designer's calls, not owner decisions. They are listed so the owner can check them.

- **Followed channels keep feeding the radar.** A followed (tracked) channel keeps its role in sync, alerts and history exactly as today. Its live stream shows in Following → Live, and in "All categories" as today's Dashboard query includes it.
- **Matches come from the database.** "Your matches", the match badges and "All categories" read the streams the last sync kept (`missing_since` null, today's Dashboard query) and make no Twitch call. A category's "Your matches" shows only streams in that category.
- **Stream actions stay.** Match and stream cards keep today's stream actions (`StreamActions`: blacklist, alert, …).
- **Channels row.** It shows Live, or "Offline" with no last-seen time, because nothing records one today and adding it isn't worth a migration. It has Unfollow, plus the existing pause/resume (`is_active`) toggle if the current UI exposes it, otherwise Unfollow only.
- **Alert bell.** A plain link to Alerts, with no unread dot.

## 9. Left to the builder

- Component structure and file names.
- Exact spacing and breakpoints within the mockup's look.
- Match-count query shape.
- How the alert-bell dot is derived, or dropping it.
- The cache keys for About and schedule.
- How `APP_VERSION` is wired through the Dockerfile and workflow.
- Test layout.
