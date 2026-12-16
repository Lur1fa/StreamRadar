# StreamRadar as a private Twitch frontend: design

Date: 2026-12-15
Status: draft, awaiting approval

## 1. Intent

StreamRadar today is a self-hosted radar: it watches Twitch categories and
channels and sends alerts. To do that it needs a Twitch developer
application (Client ID and Client Secret) that an admin creates in the Twitch
Developer Console. Every stream card links out to twitch.tv.

StreamRadar should become an alternative Twitch frontend, in the way
Invidious is one for YouTube: you watch streams, chat, browse and search
inside StreamRadar, with no Twitch account and no developer keys, and Twitch
never learns who is watching. The radar, alerts, blacklist and history stay
and become part of the same app.

Why: no Twitch account, no developer-key setup, no tracking of viewers by
Twitch, no leaving the app to watch what the radar found.

## 2. Goals, non-goals, anti-goals

**Goals**

- No Twitch credentials of any kind. The Twitch Developer Console setup
  disappears from the README and the Settings page.
- Watch live streams inside StreamRadar with a quality selector.
- Read live chat inside StreamRadar, with Twitch, BTTV, FFZ and 7TV emotes and
  badges.
- Browse top categories, browse a category's live streams, search channels
  and categories (phase 2).
- Watch a channel's past broadcasts and clips (phase 3).
- Twitch, and the third-party emote services, only ever see the
  StreamRadar server. The viewer's browser contacts nothing but StreamRadar.
- Everything the radar does today keeps working, on the same stored data.

**Non-goals**

- Sending chat messages, or anything else that needs a Twitch login (follows
  on Twitch, channel points, predictions, polls, subscriptions).
- A public, anonymous instance. Signing in to StreamRadar stays required.
- A guarantee that no ads ever play. Ad removal is best effort (section 6.4).
- Live updates of 7TV emote sets while a chat is open, Twitch extensions,
  downloads, multi-stream view.
- Third-party user badges (FFZ, BTTV, 7TV) and 7TV name paints. Chat shows
  Twitch badges plus third-party *emotes* only **(author's call)**.
- Relaying images inside alert notifications (e-mail, Discord, Telegram,
  ntfy). Those are opened outside StreamRadar and keep Twitch CDN images.

**Anti-goals** (a failure even if everything else works)

- The browser fetches anything from a Twitch or third-party host directly
  (video, playlists, images, chat, emotes).
- The app needs a Twitch account or Twitch developer keys again.
- Existing tracking, alerts, history or accounts break, or stored data has to
  be re-entered.
- A second programming language or a second service/container is added.

## 3. Decisions so far

Decided by the owner in the brainstorming conversation:

1. **Relay everything.** Video, chat and images all pass through the
   StreamRadar server. Twitch sees only the server.
2. **Full browsing, built in phases**: first watching (channel page with
   player and chat), then browse and search, then past broadcasts and clips.
3. **Laravel all the way** (approach 1 below).
4. **The blacklist applies everywhere**, not only to the radar (details in
   6.7, phase 2).

Proposed in the conversation and not objected to (treat as decided):

- Signing in to StreamRadar stays required (relaying costs bandwidth, and
  StreamRadar already has per-person accounts).
- Ad chunks are dropped by the server; the player shows an "Ad break" notice.
- Chat is read-only.
- Tracked channels act as "follows". No Twitch account is involved.
- Links in the app open the in-app channel page instead of twitch.tv.

Calls made by the author of this document are marked **(author's call)**.

## 4. Approaches considered

1. **Laravel all the way (chosen).** PHP talks to Twitch's GraphQL API, PHP
   fetches playback tokens and rewrites playlists, nginx streams the video
   chunks and images, Laravel Reverb (Laravel's own WebSocket server)
   carries chat to browsers, and a long-running artisan process holds the
   anonymous chat connections to Twitch. One language, existing auth and
   tests keep applying. Trade-off: two more processes in the container, a
   fiddly nginx setup for signed relay URLs, and PHP is less efficient than
   Go at holding connections (fine at household scale).
2. **Laravel plus a small relay service in Go.** Laravel keeps pages, data
   and accounts; a Go program in the same container does video, images and
   chat. Best performance and simplest streaming code, but a second language
   and build, and Twitch knowledge split across two codebases. Not chosen.
3. **Full rewrite in a new stack.** Would discard accounts, SSO, alerts with
   five destination types, SSRF guards, secret encryption and about 60 test
   files. Rejected: none of that is what the owner is after.

## 5. What Twitch offers without credentials

This is how ThystTV (an Android Twitch client, fork of Xtra) works without
credentials, and every step was re-verified from a server on 2026-12-15.

| Need | How | Verified |
|------|-----|----------|
| All data (streams, users, categories, search, VODs, clips) | `POST https://gql.twitch.tv/gql` with header `Client-Id: kimne78kx3ncx6brgo4mv6wki5h1ko` (the public ID of the twitch.tv website). No auth header. Full query text works; several operations can be batched as a JSON array in one POST. | yes |
| Live video | GraphQL operation `PlaybackAccessToken` (persisted query hash `ed230aa1e33e07eebb8928504583da78a5173989fadfb1ac94be06a04f3cdbe9`, variables `isLive`, `login`, `isVod`, `vodID`, `playerType: "site"`, `platform: "web"`) returns `value` (a JSON token) and `signature`. Then `GET https://usher.ttvnw.net/api/v2/channel/hls/{login}.m3u8?sig=…&token=…&allow_source=true&allow_audio_only=true&p={random}` returns an HLS master playlist (1080p60 down to audio only). | yes |
| VOD video | Same operation with `isVod: true, vodID`, response field `videoPlaybackAccessToken`, then `https://usher.ttvnw.net/vod/v2/{id}.m3u8?sig=…&token=…`. | yes (5 qualities) |
| Chat | WebSocket `wss://irc-ws.chat.twitch.tv`, send `CAP REQ :twitch.tv/tags twitch.tv/commands`, `NICK justinfan{random 1000-9999}`, `JOIN #{login}`. Read-only, no password. | yes (38 messages in 8 s) |
| Recent chat on join | Third party: `https://recent-messages.robotty.de/api/v2/recent-messages/{login}?limit=…` | used by ThystTV, not re-tested |
| Emotes | Twitch emote images by ID on `static-cdn.jtvnw.net`; BTTV `api.betterttv.net/3/cached/...`; FFZ `api.frankerfacez.com/v1/...`; 7TV `7tv.io/v3/...` | used by ThystTV, not re-tested |

Facts that shape the design:

- **The playback token is tied to the requesting IP.** Its `value` contains
  `user_ip` (the server's address). Whoever requests the token should also
  fetch the playlists and chunks. Relaying everything satisfies this.
- **Ads are stitched into the video for anonymous viewers.** The token says
  `server_ads: true, show_ads: true`. Thirty seconds after joining a channel,
  the media playlist contained a 30-second ad: a
  `#EXT-X-DATERANGE` with `CLASS="twitch-stitched-ad"`, a
  `twitch-stream-source` of `Amazon|…`, and chunks whose `#EXTINF` title was
  `Amazon|…` instead of `live`. Ads are therefore detectable in the playlist.
- A random `X-Device-Id` header (32 hex chars) on the token request is what
  ThystTV uses to reduce "commercial break in progress" screens.
- **Hosts seen:** live media playlists from `*.playlist.ttvnw.net`; live chunks
  from `*.hls.ttvnw.net` (for example `ae6efad49b8a.j.cloudfront.hls.ttvnw.net`);
  VOD media playlists and chunks from a generic CloudFront host
  (`d2nvs31859zcd8.cloudfront.net`) with relative chunk names (`0.mp4`,
  `1.mp4`, so fMP4). Because VOD video is on a generic `cloudfront.net`
  host, the relay cannot rely on a host allowlist alone (see 6.4).
- `Client-Integrity` tokens (which only a real browser can produce) are
  needed by some GraphQL operations, but ThystTV only needs them for
  logged-in features. Every anonymous read this design uses worked without
  one.
- GraphQL answers CORS requests from any origin. This is irrelevant here
  because the browser never calls Twitch, but it means a "direct" mode could
  be added later.

## 6. Design

### 6.1 Overview

```
Browser ──(only StreamRadar origin)──► nginx
   │                                    ├─ /                 → PHP-FPM (Laravel, Inertia pages, JSON)
   │                                    ├─ /watch/...m3u8    → PHP-FPM (token, playlist rewrite, ad removal)
   │                                    ├─ /relay/v/...      → nginx proxy → *.ttvnw.net / VOD CloudFront (video chunks)
   │                                    ├─ /relay/img/...    → nginx proxy + disk cache → image CDNs
   │                                    └─ /app (WebSocket)  → Reverb (127.0.0.1)
   │
Laravel ── GraphQL ──► gql.twitch.tv            scheduler ── sync (as today, GraphQL instead of Helix)
chat:relay process ── IRC WebSocket ──► irc-ws.chat.twitch.tv ── messages ──► Reverb ──► browsers
```

Still one container, one exposed port.

### 6.2 Twitch GraphQL client (replaces the Helix client)

New service (working name `TwitchGqlService`) replaces `TwitchApiService`
(`app/Services/TwitchApiService.php`). It is the only code that talks to
`gql.twitch.tv`.

- Sends `Client-Id` (admin-overridable, see 6.8) and JSON. Never sends an
  `Authorization` header or any user data.
- Queries are full query text kept together in one place, so a schema change
  is fixed in one file. The playback token uses the persisted query hash, as
  twitch.tv does. If the hash is rejected (`PersistedQueryNotFound`), it
  retries with the full query text **(author's call)**.
- GraphQL answers HTTP 200 with an `errors` array on failure. Any `errors`
  entry without usable `data` counts as a failure.
- Keeps the circuit breaker and failure accounting of `TwitchApiService`.
- **Keeps the public method names and return shapes the rest of the app
  uses** (`searchCategories`, `getCategories`, `getAllStreamsForCategory`,
  `getStreamsByUsers`, `getUsers`, `getUsersByIds`), returning the same
  Helix-shaped arrays. `SyncService`, `TrackingController`,
  `TwitchUserLookup` and `SampleAlerts` then change only their dependency.
  `isConfigured()` disappears; Twitch is always "configured".
- Adds the methods the new pages need (top categories, category streams with
  sort, language and tag filters, search, channel details, videos, clips,
  badges, playback tokens).

Field mapping from GraphQL to the Helix-shaped arrays the sync reads (all
fields verified on 2026-12-15):

| Helix key (what the code reads) | GraphQL source |
|---|---|
| `id` | `stream.id` |
| `user_id`, `user_login`, `user_name` | `broadcaster.id`, `.login`, `.displayName` (or `user.*` when queried via `users(logins:)`) |
| `game_id`, `game_name` | `stream.game.id`, `.name` (for category queries, the parent `game`) |
| `title` | `stream.title` |
| `viewer_count` | `stream.viewersCount` |
| `language` | `stream.language`, lowercased (`EN` → `en`) |
| `thumbnail_url` | `stream.previewImageURL(width,height)`, turned back into a `{width}x{height}` template |
| `started_at` | `stream.createdAt` |
| `tags` | `stream.freeformTags[].name` |
| `is_mature` | `broadcaster.broadcastSettings.isMature` |
| `profile_image_url` | `user.profileImageURL(width: 300)` |
| category `id`, `name`, `box_art_url` | `searchCategories` / `game`: `id`, `name`, `boxArtURL` |

Category and stream IDs are the same IDs Helix used (checked: Just
Chatting `509658`, Fortnite `33214`), so **stored data needs no migration**.
Pages of 100 streams work (the sync keeps its current 5 × 100 limit), and
`streams(options: {broadcasterLanguages: [EN]})` can filter by language on
Twitch's side.

`TwitchTrackerService` (average viewers from twitchtracker.com, no
credentials) is unchanged.

### 6.3 Sync and tracking

- Behaviour, intervals and data stay as they are; only the client changes.
- Remove the "Twitch is not configured" paths and messages (`SyncController`,
  `SampleAlerts`, Settings).
- The admin "Test connection" button stays and runs a tiny GraphQL query
  plus a playback-token request, so an admin can see quickly if Twitch
  changed something **(author's call)**.

### 6.4 Video relay

**Live flow**

1. The channel page loads hls.js with `/watch/live/{login}/master.m3u8`
   (Laravel route, signed-in users only).
2. Laravel gets a playback token (random `X-Device-Id`), fetches the usher
   master playlist, and returns it with every variant URL rewritten to a
   StreamRadar URL. One token per channel is shared by everyone watching that
   channel and refreshed before its `expires` time **(author's call)**.
3. hls.js reloads the variant playlist every ~2 s. Laravel fetches the media
   playlist from `*.playlist.ttvnw.net`, removes ad chunks (below), rewrites
   every chunk URI (and `#EXT-X-MAP` if present) to a signed `/relay/v/…`
   URL, and returns it. The upstream media playlist is cached for about one
   second per variant, so several viewers of one channel cause one upstream
   fetch.
4. nginx serves `/relay/v/…`: it verifies the signature, checks the host
   against the allowlist, and streams the chunk from Twitch. PHP is not in
   the chunk path.
5. Twitch-specific low-latency lines (`#EXT-X-TWITCH-PREFETCH`) are dropped in
   phase 1. This costs a few seconds of latency **(author's call)**.

**Ad removal**

- A chunk is an ad if its `#EXTINF` title is not `live`, or it falls inside a
  `#EXT-X-DATERANGE` whose `CLASS` is `twitch-stitched-ad`. Ad chunks and
  ad `DATERANGE` lines are removed. An `#EXT-X-DISCONTINUITY` is inserted
  where live chunks resume.
- While an ad break is running, the rewritten playlist tells the player so
  (for example through a custom tag or a small side endpoint the player
  polls). The player shows "Ad break, back in about N s" over the last
  frame, and resumes on its own when live chunks return. It must not need a
  page reload.
- **Fail open:** if Twitch changes the markers, the ads play. Ad detection
  must never break playback.
- Later improvement (not in scope): during an ad break, request a second
  token with another `playerType` and play its ad-free chunks, as some
  ad-blocking tools do.

**VOD flow (phase 3)**

The same pattern with `/watch/video/{id}/master.m3u8` and the VOD token.
VOD media playlists use relative chunk names; the rewrite makes them
absolute signed relay URLs. Sub-only or deleted VODs (`forbidden` in the
token) show a plain message.

**Clips (phase 3)**

Clip playback URLs (MP4 with `sig`/`token`) come from GraphQL and are relayed
the same way. The builder confirms the current clip hosts.

**Relay URL safety (requirements)**

- The relay only fetches URLs the StreamRadar server itself produced. Each
  relay URL carries an HMAC signature computed with a secret derived from
  `APP_KEY`, plus an expiry. A host allowlist (`*.ttvnw.net`, plus VOD and
  clip hosts seen in usher/GraphQL responses) is a second check, not the
  only one.
- Live chunk URLs expire quickly (minutes). VOD URLs must last a long viewing
  session (hours).
- Relay URLs must be useless outside the viewer's signed-in session (for
  example, the signature also covers a per-session relay cookie). The builder
  picks the mechanism.
- Requests to Twitch carry no client headers: no cookies, no
  `X-Forwarded-For`, no `Referer`, no `Accept-Language`, and a fixed, generic
  browser `User-Agent`. Twitch's `Set-Cookie` is never passed to the browser.

### 6.5 Chat relay

- **Reverb** runs as a supervised process on `127.0.0.1`. nginx proxies its
  WebSocket path to it on the same origin, so no new port is exposed. The
  Reverb app ID, key and secret are derived from `APP_KEY` at start, so
  installs need no new environment variable **(author's call)**.
- Browsers subscribe to a private channel per Twitch channel (for example
  `chat.{login}`). Any signed-in user may subscribe.
- **`chat:relay`**, a long-running artisan command under supervisord, holds
  one anonymous IRC WebSocket connection (more only if Twitch's join limits
  require it) and joins and leaves channels on demand.
  - Demand: an open channel page sends a heartbeat every 30 s. The worker
    joins channels with a fresh heartbeat and leaves channels with none for
    2 minutes.
  - Handles `PRIVMSG`, `USERNOTICE` (subs, raids, shown as system lines),
    `CLEARMSG` (remove one message), `CLEARCHAT` (remove a user's messages,
    or clear all), `ROOMSTATE` (show slow, sub-only and emote-only modes),
    `PING`/`PONG`, `RECONNECT`, and reconnects with backoff.
  - Parses IRC tags (display name, colour, badges, emote positions, message
    ID, timestamp, reply parent) and broadcasts a compact JSON message.
- **Recent messages on join:** from recent-messages.robotty.de, fetched by
  the server, so a newly opened chat isn't empty.
- **Emotes and badges:** Twitch emotes by ID (from IRC tags); Twitch global and
  channel badges via GraphQL; BTTV, FFZ and 7TV global and channel emote
  sets, fetched by the server and cached (about 1 hour). No third-party user
  badges or name paints (see non-goals). The browser receives
  emote lists from a Laravel JSON endpoint, with relayed image URLs.
- Read-only: there is no input box.

### 6.6 Image relay

- Requirement: **no Twitch or third-party image URL ever reaches the
  browser.** Today the dashboard loads thumbnails, avatars and box art
  straight from `static-cdn.jtvnw.net`; that changes in phase 1.
- nginx serves `/relay/img/…` from a disk cache (bounded size, for example
  1 GB; long lifetimes for avatars, box art, emotes and badges; about 60 s
  for live previews), filled from an allowlist: `static-cdn.jtvnw.net`,
  `cdn.betterttv.net`, `cdn.frankerfacez.com`, `cdn.7tv.app`, plus the clip
  and VOD thumbnail hosts the builder finds.
- Like video, only server-produced URLs are fetched (signed). Image
  signatures have no expiry, so the cache works.
- **Fonts and flags:** the app loads its font from `fonts.bunny.net`
  (`resources/views/app.blade.php`) and language flags from `flagcdn.com`
  (`LanguageFlag.vue`). Both are self-hosted in phase 1 (fonts via npm or
  committed files, flags as bundled assets) **(author's call)**.
- Size templates: today the browser fills in `{width}x{height}` itself
  (`sizedImage()` in `resources/js/utils/index.ts`). With signed URLs the
  server has to produce final sized URLs for the sizes the UI uses. The
  builder decides how to pass them.

### 6.7 Pages and links, by phase

**Phase 1: watching**

- `/channel/{login}`: player (hls.js, quality menu incl. audio only, volume,
  fullscreen, theatre mode), chat beside it on wide screens and below it on
  narrow ones, collapsible. Above or below the player: avatar, name, title,
  category, viewers, uptime, tags, and "Track channel" / "Untrack" (existing
  tracking). When the channel is offline: an offline state with the last
  broadcast time.
- Channel links in the app go to `/channel/{login}` instead of twitch.tv:
  `StreamCard.vue`, `StreamActions.vue`, `Tracking.vue`, `Blacklist.vue`,
  `History.vue`. A small "open on Twitch" link stays on the channel page.
  Category links keep pointing at twitch.tv until phase 2.
- Nav search box: a channel login opens that channel page.
- Image relay for every existing page.
- Alerts: a new template value for the in-app link (`APP_URL/channel/{login}`).
  The default click link of alerts uses it when `APP_URL` is not a loopback
  address, and otherwise falls back to twitch.tv. The existing `url` value
  keeps meaning the Twitch URL, so custom templates people already wrote
  don't change meaning **(author's call)**.
- Settings: the "Twitch API" section is replaced (see 6.8).

**Phase 2: browsing**

- `/browse`: top categories (box art, viewers), loading more as you scroll.
- `/category/{slug}`: live streams sorted by viewers, with language and tag
  filters, and "Track category" (existing tracking). Category links in the
  app go here.
- `/search?q=`: channels, categories and live streams.
- The dashboard stays the home page; the nav gains Browse and Search. The
  live tracked channels are reachable as "Following".
- **Blacklist (owner's decision):** the account's blacklisted channels, title
  keywords and tags are hidden from Browse, category pages and search, the
  same way the sync hides them today (`SyncService::isBlacklisted`; reuse it
  rather than duplicating it). Opening a blacklisted channel's page directly
  still works, with a small note that it is blacklisted and a way to remove
  it from the blacklist **(the note is the author's call)**.
- **Default filters are not applied to browsing.** The required-keywords
  filter would empty most listings, and minimum average viewers needs a
  twitchtracker lookup per channel. The only carry-over: a category page's
  language filter starts on the account's default languages and can be
  changed **(author's call)**.
- Because filtering happens on the server after Twitch returns a page,
  pages can come back short. "Load more" keeps fetching Twitch pages until
  it has a full page or Twitch has no more, with a cap on Twitch requests per
  click.

**Phase 3: past broadcasts and clips**

- Channel page tabs: Live, Videos (past broadcasts, highlights, uploads, with
  sort), Clips (with period filter).
- `/videos/{id}`: VOD player through the relay. Chat replay if Twitch's
  video comments operation works anonymously; if it needs an integrity
  token, VODs ship without chat replay.
- `/clip/{slug}`: clip player.
- Category pages gain a Clips tab.

All new pages use the existing layout (`AppLayout.vue`), Tailwind styles,
dark/light theme and Lucide icons.

### 6.8 Settings, upgrade and docs

- Remove `twitch_client_id` and `twitch_client_secret` (Setting model,
  Settings page, `UpdateSettingsRequest`, export/import). A migration
  deletes the stored values **(author's call)**. Importing an older export
  that still contains them must not fail; they are ignored.
- New admin "Twitch connection" section, collapsed as "Advanced": the
  GraphQL Client-ID (default `kimne78kx3ncx6brgo4mv6wki5h1ko`) and the
  playback-token query hash (default `ed230aa1…`), each with "reset to
  default", plus the Test button. Twitch changes these without notice;
  ThystTV makes them editable for the same reason **(author's call)**.
- README: drop "Connect your Twitch account"; add how watching works, that it
  uses Twitch's unofficial website API, the bandwidth per viewer (about
  3.4 Mbit/s at 720p60, 8.5 Mbit/s at 1080p60), and that a reverse proxy in
  front must pass WebSocket upgrades.

### 6.9 Security

- Every new page and endpoint sits behind the existing `auth` middleware.
  The only exceptions are nginx relay locations, which are protected by
  their signatures (6.4, 6.6).
- Add a Content-Security-Policy that allows only the app's own origin for
  images, media, connections and scripts (plus `blob:` for media, which
  hls.js needs). This enforces the "browser contacts nothing but
  StreamRadar" goal, and makes a leak show up as a blocked request
  **(author's call)**.
- Rate limits on the watch and chat-heartbeat endpoints. They must be
  generous enough for playlist reloads every 2 s.
- The relay secret and the Reverb app secret are derived from `APP_KEY` and
  rendered into config at container start, never stored in the database or
  sent to the browser. The Reverb app *key* is public by design in the
  Pusher protocol and is sent to the browser.
- Outbound requests go only to fixed Twitch and emote-service hosts, never
  to a host taken from user input.

### 6.10 Deployment

- supervisord gains `reverb` and `chat-relay` programs (user `www-data`).
- nginx gains the relay locations (with a `resolver`, SNI and certificate
  verification to upstream), the image cache, and the WebSocket proxy to
  Reverb. The config is rendered at container start (secret, resolver).
- Composer: `laravel/reverb` (v1.15 supports Laravel 13), plus a PHP
  WebSocket client for the IRC connection (the builder picks one; Reverb
  already brings ReactPHP).
- npm: `hls.js`, `laravel-echo`, `pusher-js`.
- `docker-compose.yml` keeps one service and one port.

### 6.11 Testing

- **Fixtures first.** The development environment reaches all the Twitch
  hosts used here (every check in section 5 ran from it). Phase 1 starts with
  a small capture script that records the fixtures below: GraphQL responses
  for every row of the table in 6.2, master and media playlists (including
  one during an ad break), VOD and clip playlists with their hosts, and raw
  IRC lines. Everything else is built against those recordings
  **(author's call)**.
- Unit tests (Pest), from fixtures recorded from real responses:
  - GraphQL responses → Helix-shaped arrays (every row of the table in 6.2).
  - Playlist rewriting and ad removal: a real media playlist captured
    during an ad break (anonymous viewers usually get a pre-roll ad within
    the first 30 s, so polling a fresh channel for a minute catches one),
    with `Amazon|…` chunks and a `twitch-stitched-ad` range; an all-ads
    playlist; a playlist with no markers. Strip session and trigger IDs
    from captured fixtures.
  - Relay URL signing and expiry.
  - IRC line parsing (`PRIVMSG` with emotes, badges and reply; `USERNOTICE`;
    `CLEARCHAT`; `CLEARMSG`; `ROOMSTATE`).
- Existing tests that fake Helix HTTP calls move to GraphQL fakes.
- Feature tests: watch and chat endpoints require sign-in, and no image,
  video or emote URL in any page's Inertia props points at a host other than
  StreamRadar. Plain links to twitch.tv (the "open on Twitch" link, links
  inside users' alert templates) are allowed.
- A live smoke check (not in CI, and the same code as the admin Test button)
  runs the real anonymous flow end to end: a GraphQL query, a token, a
  playlist, one chunk, a chat join.

## 7. Phases

1. **Watching.** Fixture capture, GraphQL client replacing Helix (and the
   key settings), video relay with ad removal, chat relay, image relay for
   all pages, self-hosted fonts and flags, channel page, in-app links, CSP,
   README.
2. **Browsing.** Browse, category and search pages, category links in-app,
   "Following".
3. **Past broadcasts and clips.** Channel tabs, VOD and clip players, chat
   replay if feasible.

Each phase is shippable on its own.

## 8. Risks

- **Unofficial API.** Using twitch.tv's internal API is against Twitch's
  terms. The Client-ID, query hash or schema can change at any time. This is
  mitigated by keeping every query in one place, by the overridable settings,
  and by the smoke check, but not eliminated.
- **Integrity checks could spread to anonymous reads.** If Twitch starts
  requiring `Client-Integrity` for streams or playback tokens, the core of
  this design stops working. There is no server-side workaround in scope.
- **Rate limits or blocks on the server's IP.** Kept low by sharing tokens and
  playlists between viewers, caching, and keeping the sync's request volume
  as it is today.
- **Ad markers change.** Fails open: ads play.
- **Bandwidth.** Every viewer's video passes through the server.

## 9. Left to the builder

- The relay signature mechanism (for example nginx `secure_link`, or
  `X-Accel-Redirect` after a quick PHP check). Check that the nginx package
  in the image has what the chosen mechanism needs.
- How the ad-break state reaches the player.
- The PHP WebSocket client library and the IRC parser (library or own).
- Exact GraphQL query texts, cache lifetimes, rate-limit numbers.
- hls.js settings (buffering, quality start level).
- Layout details within the existing design language.
- Clip, VOD and thumbnail hosts, as observed in real responses.
