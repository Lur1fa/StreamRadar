# Twitch Frontend, Phase 3 (Past Broadcasts and Clips) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Watch a channel's past broadcasts (VODs) with chat replay, and clips, inside StreamRadar: channel tabs (Live, Videos, Clips), a VOD page, a clip page, and a Clips tab on category pages. Everything goes through the relay, as in phases 1–2.

**Architecture:**
- Reuses phase 1's relay, adding CloudFront video hosts and partial-download (Range) requests.
- **VODs:** PHP fetches the playback token and rewrites the static fMP4 playlists, turning relative chunk paths into signed, session-bound, long-lived `/relay/v` URLs. The phase-1 player is generalised to play them with a seek bar.
- **Clips:** signed relayed MP4 sources.
- **Chat replay:** fetched from Twitch's comments by time position (cursor paging requires an integrity token, so it isn't used) and shown in sync with the player.

**Tech Stack:** As phases 1–2: PHP 8.3+, Laravel 13, Pest 4, Inertia 3 + Vue 3 + TypeScript, Tailwind 4, hls.js, nginx `secure_link`.

**Spec:** `docs/superpowers/specs/2026-12-15-twitch-frontend-design.md`, section 6.4 (VOD flow, clips, relay safety) and section 6.7 "Phase 3". Phases 1 and 2 are merged.

## Verified on 2026-12-16 (anonymous, no Client-Integrity)

- **Lists:**
  - Channel videos: `user(login:).videos(first:, after:, type: ARCHIVE, sort: TIME)`, cursor per edge.
  - Channel clips: `user(login:).clips(first:, after:, criteria: { period: LAST_MONTH, sort: VIEWS_DESC })`.
  - Category clips: `game(slug:).clips(first:, criteria: { period: LAST_WEEK })`.
- **VOD token:** `videoPlaybackAccessToken(id:, params: { platform: "web", playerBackend: "mediaplayer", playerType: "site" }) { value signature }`. The token has no `user_ip`.
- **VOD playlists:**
  - Master: `https://usher.ttvnw.net/vod/v2/{id}.m3u8?sig=&token=&allow_source=true` lists variant playlists on `https://d2nvs31859zcd8.cloudfront.net/…` (other CloudFront hosts are possible).
  - Media playlist: `#EXT-X-VERSION:6`, `#EXT-X-TARGETDURATION:10`, `#EXT-X-PLAYLIST-TYPE:EVENT`, `#EXT-X-MAP:URI="init-0.mp4"`, relative chunk URIs (`0.mp4`, `1.mp4`, …), and `#EXT-X-ENDLIST` once the VOD is finished.
- **Clips:** `clip(slug:) { playbackAccessToken(params: {…}) { signature value } videoQualities { quality frameRate sourceURL } … }`. `sourceURL` is an MP4 on `https://d1ndex63qxojbr.cloudfront.net/…` that needs `?sig=&token=`. The server answers 206 to Range requests.
- **Chat replay:**
  - `video(id:).comments(contentOffsetSeconds: N) { edges { node { id contentOffsetSeconds commenter { login displayName } message { fragments { text emote { emoteID } } userBadges { setID version } userColor } } } pageInfo { hasNextPage } }` returns about 60 messages around offset N.
  - `comments(after:)` and the persisted cursor query both fail with "failed integrity check".
- **VOD thumbnails:** `previewThumbnailURL` contains `//` in its path (e.g. `…_1797015313//thumb/thumb0-320x180.jpg`). The CDN serves both the `//` and the `/` forms.

## Global Constraints

- The browser contacts nothing but the StreamRadar origin. Every image, playlist, chunk and clip MP4 goes through the relay.
- Video relay URLs are signed, bound to the session cookie (`sr_relay`) and expiring. VOD chunk and clip URLs expire after 6 hours (`config('relay.vod_ttl')` = 21600); live stays at 600 s. Requests to Twitch carry no client headers and the fixed User-Agent. Upstream redirects become 502.
- The video host allowlist accepts `*.ttvnw.net` and `*.cloudfront.net`. The signature is the real guard; the host check is the second one.
- VOD playlists are not ad-filtered (fail open). A forbidden VOD (subscriber-only, deleted) shows a message and never retries in a loop.
- Blacklist: category-page Clips are filtered by the shared `Blacklist` (broadcaster login and title keywords; clips have no tags). A channel's own Videos and Clips tabs are not filtered.
- Every new page and endpoint is behind `auth`; JSON endpoints use the `browse` rate limiter (watch playlists use `watch`). Twitch text is rendered with `{{ }}` only.
- Commit messages end with only `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`, with no `Claude-Session:` line.

## Review Focus

1. **Seeking in a VOD jumps chat replay to the new position**, with no old messages left and no duplicates. Pinned in Task 8 (`replay restarts at a seek target`).
2. **A subscriber-only or deleted VOD** shows "This video is only available to subscribers" or "not available". No player retry loop. Pinned in Tasks 3 and 7.
3. **Seeking inside a clip MP4** works through the relay: Range is forwarded and 206 passes through. Pinned in Task 1 (fallback test with Range) and Task 11 (container check).
4. **A VOD of a stream still in progress** (no `#EXT-X-ENDLIST`) refreshes instead of being cached as final. Pinned in Task 3 (`unfinished VOD playlists are cached briefly`).
5. **VOD thumbnails with `//` in the path** render. Pinned in Task 1.

---

### Task 1: Relay groundwork (double slashes, CloudFront hosts, Range, long expiry)

**Files:**
- Modify: `app/Services/Relay/ImageRelay.php`, `app/Services/Relay/VideoRelay.php`, `config/relay.php`, `app/Http/Controllers/RelayController.php`, `docker/nginx.conf.template`
- Test: `tests/Unit/Services/Relay/ImageRelayTest.php`, `tests/Unit/Services/Relay/VideoRelayTest.php`, `tests/Feature/Relay/VideoRelayFallbackTest.php`, `tests/Feature/Commands/RenderNginxConfigCommandTest.php` (extend)

**Interfaces:**
- Produces:
  - `ImageRelay::url()` collapses runs of `/` in the path to one before signing and building the URL. Example: `https://static-cdn.jtvnw.net/cf_vods/x//thumb/t-320x180.jpg` → `/relay/img/{sig}/static-cdn.jtvnw.net/cf_vods/x/thumb/t-{width}x{height}.jpg`.
  - `config('relay.video_host_suffixes')` = `['.ttvnw.net', '.cloudfront.net']`, replacing `video_host_suffix`; update every reader. `config('relay.vod_ttl')` = `21600`.
  - `VideoRelay::chunkUrl()` accepts hosts ending with any configured suffix. Its signature and URL format are unchanged.
  - nginx `/relay/v/` location:
    - The host group becomes `(?<rhost>[a-z0-9-]+(\.[a-z0-9-]+)*\.ttvnw\.net|[a-z0-9]+\.cloudfront\.net)`.
    - Add `proxy_set_header Range $http_range;` and `proxy_set_header If-Range $http_if_range;` (`proxy_pass_request_headers off` drops them otherwise).
    - Leave 206 responses alone (they aren't intercepted).
  - PHP fallback `RelayController::video` forwards the client's `Range` header and passes through the upstream status (200/206) with `Content-Type`, `Content-Range`, `Accept-Ranges` and `Content-Length`.

- [ ] **Step 1: Write the failing tests:**
  - an image URL with `//` signs and relays as the single-slash path
  - a cloudfront.net chunk URL is accepted
  - a `cloudfront.net.evil.example` host is rejected
  - the fallback forwards `Range: bytes=0-1023` and returns 206 with `Content-Range` (`Http::fake` returning 206)
  - the rendered template's `/relay/v/` location contains the CloudFront host group and both Range headers
- [ ] **Step 2: Run them to verify they fail.** Implement, then run them to verify they pass: `php artisan test --filter='ImageRelayTest|VideoRelay|RenderNginxConfigCommandTest'`. Then run the full suite.
- [ ] **Step 3: Commit** with the message "Relay: collapse double slashes, allow CloudFront video, forward Range".

---

### Task 2: GraphQL for videos, clips and chat replay

**Files:**
- Modify: `app/Services/Twitch/GqlQueries.php`, `app/Services/Twitch/TwitchGqlService.php`, `app/Console/Commands/CaptureTwitchFixturesCommand.php` (`--only=vods`)
- Create (captured): `tests/Fixtures/twitch/gql/{channel_videos,channel_clips,category_clips,video,video_token,clip,video_comments}.json`, `tests/Fixtures/twitch/hls/vod_master.m3u8`, `tests/Fixtures/twitch/hls/vod_media.m3u8` (scrubbed)
- Test: `tests/Unit/Services/Twitch/TwitchGqlVodTest.php`

**Interfaces:**
- Produces, on `TwitchGqlService` (paged results are `array{items, cursor}`; cursor null when there's no next page):
  - `channelVideos(string $login, string $type, string $sort, ?string $cursor, int $first = 30)`: `$type` ∈ `archive|highlight|upload`, `$sort` ∈ `time|views`. Items `{id, title, length_seconds, views, published_at, type, thumbnail_url (template), category: ?{id, name}}`.
  - `channelClips(string $login, string $period, ?string $cursor, int $first = 30)`: `$period` ∈ `day|week|month|all` → `LAST_DAY|LAST_WEEK|LAST_MONTH|ALL_TIME`. Items `{id, slug, title, views, duration_seconds, created_at, thumbnail_url (template), broadcaster: {login, display_name}, curator: ?{login, display_name}, category: ?string}`.
  - `categoryClips(string $categoryId, string $period, ?string $cursor, int $first = 30)`: same items.
  - `video(string $id): ?array{id, title, length_seconds, views, published_at, type, thumbnail_url, category, owner: {id, login, display_name, profile_image_url}}`
  - `videoPlaybackToken(string $id, string $deviceId): array{value, signature}`
  - `clip(string $slug): ?array{id, slug, title, views, duration_seconds, created_at, broadcaster, curator, category, token: {value, signature}, qualities: list<{quality, frame_rate, source_url}>}`
  - `videoComments(string $id, int $offsetSeconds): list<array{id, offset, login, name, color, badges: list<{set, version}>, fragments: list<{text, emote_id: ?string}>}>`
- The capture command records the fixtures above. Verify enum values live and record which worked: `ARCHIVE`/`HIGHLIGHT`/`UPLOAD`, `TIME`/`VIEWS`, `LAST_DAY`/`LAST_WEEK`/`LAST_MONTH`/`ALL_TIME`.

- [ ] **Step 1: Capture the fixtures** (network available) and commit them ("Capture fixtures for videos, clips and chat replay").
- [ ] **Step 2: Write the failing tests.** One per method against the fixtures:
  - exact keys and template thumbnails
  - the cursor rule
  - enum mapping of type, sort and period
  - an unknown video or clip returns null
- [ ] **Step 3: Run them to verify they fail, implement, then run them to verify they pass**: `php artisan test --filter=TwitchGqlVodTest`.
- [ ] **Step 4: Commit** with the message "Twitch GraphQL for videos, clips and chat replay".

---

### Task 3: VOD playlists through the relay

**Files:**
- Create: `app/Services/Watch/VodPlaybackService.php`, `app/Services/Watch/VodPlaylistRenderer.php`
- Modify: `app/Services/Watch/MediaPlaylist.php` (parse `#EXT-X-PLAYLIST-TYPE` into `?string $playlistType`), `app/Http/Controllers/WatchController.php`, `routes/web.php`
- Test: `tests/Unit/Services/Watch/VodPlaylistRendererTest.php`, `tests/Feature/Watch/VodWatchTest.php`

**Interfaces:**
- Consumes: `TwitchGqlService::videoPlaybackToken`, `MasterPlaylist::parse`, `MediaPlaylist::parse`, `VideoRelay::chunkUrl`, `RelaySession`, `PlaybackService::renderMaster` (generalise it to take a URL prefix, or add a sibling; don't duplicate the attribute rendering).
- Produces:
  - `VodPlaybackService::variants(string $videoId): list<Variant>`:
    - cached under `watch:vod:{id}:master` until the token's `expires` minus 60 s (at most 600 s);
    - usher URL `https://usher.ttvnw.net/vod/v2/{id}.m3u8` with `sig`, `token`, `allow_source=true`, `p=random`;
    - usher 403 or token `forbidden` → `PlaybackForbidden` (message = reason, e.g. subscriber-only); usher 404 → `VideoUnavailable` (new exception).
  - `VodPlaybackService::media(string $videoId, string $variant): MediaPlaylist` plus its base URL:
    - cached under `watch:vod:{id}:{variant}`: 600 s when the playlist has `ENDLIST`, 10 s otherwise;
    - on upstream 403/404/410, refresh the master once.
  - `VodPlaylistRenderer::render(MediaPlaylist $p, string $baseUrl, \Closure $chunkUrl): string`:
    - Resolves every relative URI (chunks and MAP) against `$baseUrl` (RFC 3986), then signs it with the closure.
    - Output lines: `#EXTM3U`, `#EXT-X-VERSION:6`, `#EXT-X-TARGETDURATION`, `#EXT-X-MEDIA-SEQUENCE:0`, `#EXT-X-PLAYLIST-TYPE` (as parsed), `#EXT-X-MAP:URI="…"`, then `#EXTINF` / `#EXT-X-DISCONTINUITY` / chunk lines, and `#EXT-X-ENDLIST` when ended.
  - Routes (auth, `throttle:watch`; id `[0-9]{1,20}`):
    - `GET /watch/video/{id}/master.m3u8` → `watch.vod.master`, which sets the relay cookie;
    - `GET /watch/video/{id}/{variant}.m3u8` → `watch.vod.variant`.
    - Chunk URLs expire at `now + config('relay.vod_ttl')`.
    - Errors: forbidden → 403 `{"error":"forbidden","reason":…}`; unavailable → 404 `{"error":"unavailable"}`; TwitchUnavailable → 503.

- [ ] **Step 1: Write the failing tests:**
  - the renderer resolves `init-0.mp4` and `0.mp4` against the variant URL and signs them
  - it keeps `PLAYLIST-TYPE` and `ENDLIST`
  - the master lists `/watch/video/{id}/{name}.m3u8` and sets the cookie
  - a variant has only `/relay/v/` URIs, with 6 h expiry
  - `unfinished VOD playlists are cached briefly`: no ENDLIST → a second request after 11 s refetches; ENDLIST → no refetch within 600 s
  - forbidden → 403 with reason, and no retry request
  - guests are redirected
- [ ] **Step 2: Run them to verify they fail, implement, then run them to verify they pass**: `php artisan test --filter='VodPlaylistRendererTest|VodWatchTest'`.
- [ ] **Step 3: Commit** with the message "Relay VOD playlists".

---

### Task 4: Clip sources through the relay

**Files:**
- Create: `app/Services/Watch/ClipService.php`
- Modify: `app/Http/Controllers/WatchController.php`, `routes/web.php`
- Test: `tests/Feature/Watch/ClipWatchTest.php`

**Interfaces:**
- Produces:
  - `ClipService::sources(string $slug, string $sessionToken): ?array{qualities: list<{quality: string, frame_rate: float, url: string}>}`. Each `url` is `VideoRelay::chunkUrl(sourceURL + "?sig=…&token=…", token, now + vod_ttl)`, ordered by quality descending. Returns null for an unknown clip.
  - `GET /watch/clip/{slug}` (slug `[A-Za-z0-9_-]{1,100}`, auth, `throttle:watch`) → JSON `{qualities}` and sets the relay cookie. 404 when unknown; 503 when TwitchUnavailable.

- [ ] **Step 1: Write the failing tests:**
  - qualities are relayed, session-bound and ordered
  - the upstream URL includes `sig` and `token`
  - unknown → 404
  - guests are redirected
- [ ] **Step 2: Run them to verify they fail, implement, then run them to verify they pass**: `php artisan test --filter=ClipWatchTest`.
- [ ] **Step 3: Commit** with the message "Relay clip sources".

---

### Task 5: One player for live and VOD

**Files:**
- Modify: `resources/js/components/VideoPlayer.vue`, `resources/js/pages/Channel.vue`

**Interfaces:**
- Produces: `VideoPlayer.vue` props `{ src: string; live: boolean; startAt?: number }`.
  - **Live** (`live: true`): behaviour unchanged. That covers the state polling, the ad-break overlay, offline detection and the rebuild limits.
  - **VOD** (`live: false`):
    - no state polling and no offline handling;
    - a seek bar with current time / duration, keyboard ±10 s, and `startAt` seconds;
    - a 403 master shows the `reason` without retrying; a 404 shows "This video is not available".
  - Emits `time(seconds: number)` about every 250 ms while playing, and `seeked(seconds: number)` after a seek.
  - `Channel.vue` passes `src="/watch/live/{login}/master.m3u8" :live="true"`.

- [ ] **Step 1: Implement.**
- [ ] **Step 2: Build and run the suite.** `npm run build`: no new type errors. `php artisan test`: PASS (no PHP changes expected).
- [ ] **Step 3: Live check.** With Playwright on a dev server (scratch DB, `RELAY_PHP_FALLBACK=true php artisan serve`), confirm a live channel still plays.
- [ ] **Step 4: Commit** with the message "Generalise the player for live and VOD".

---

### Task 6: Videos and Clips tabs on channel pages

**Files:**
- Modify: `app/Http/Controllers/ChannelController.php`, `routes/web.php`, `resources/js/pages/Channel.vue`
- Create: `resources/js/components/VideoTile.vue`, `resources/js/components/ClipTile.vue`
- Test: `tests/Feature/Controllers/ChannelTabsTest.php`

**Interfaces:**
- Consumes: `channelVideos`, `channelClips` (Task 2), `ImageRelay`, `usePagedList`, `LoadMore`.
- Produces:
  - `GET /channel/{login}?tab=live|videos|clips`. The default is `live` when live, else `videos`.
  - Props add `tab`, plus, for the active tab only, `videos: {items, cursor}` with `videoFilters {type, sort}` or `clips: {items, cursor}` with `clipFilters {period}`.
  - JSON: `GET /channel/{login}/videos?type=&sort=&cursor=` and `GET /channel/{login}/clips?period=&cursor=` (`throttle:browse`).
  - Defaults: `type=archive`, `sort=time`, `period=week`; invalid values are ignored.
  - Results are cached 60 s, raw; thumbnails are relayed.
  - `VideoTile` shows a thumbnail with a length badge, title, date (`relativeTime`) and views, and links to `/videos/{id}`.
  - `ClipTile` shows a thumbnail with a duration badge, title, views, date and curator, and links to `/clip/{slug}`.
  - Tabs are links (`?tab=`) with `preserveState`.

- [ ] **Step 1: Write the failing tests:**
  - the videos tab returns relayed thumbnails, including a `//` thumbnail (`assertNoThirdPartyImageUrls`)
  - the type, sort and period filters reach Twitch
  - an offline channel defaults to videos
  - `more` endpoints work
  - guests are redirected
- [ ] **Step 2: Run them to verify they fail, implement, then run them to verify they pass**: `php artisan test --filter=ChannelTabsTest`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Videos and Clips tabs on channel pages".

---

### Task 7: VOD page

**Files:**
- Create: `app/Http/Controllers/VideoController.php`, `resources/js/pages/Video.vue`
- Modify: `routes/web.php`
- Test: `tests/Feature/Controllers/VideoControllerTest.php`

**Interfaces:**
- Produces:
  - `GET /videos/{id}` (id `[0-9]{1,20}`, optional `?t=` seconds) → Inertia `Video` with props:
    - `video`: thumbnail and avatar relayed;
    - `startAt: int`;
    - `twitchUrl` (`https://www.twitch.tv/videos/{id}`).
  - Unknown → 404. TwitchUnavailable → the page in its unavailable state with Retry.
  - `Video.vue`:
    - the player (`src="/watch/video/{id}/master.m3u8" :live="false" :startAt`);
    - a header with title, channel link, category, date, length and views;
    - a chat replay slot (Task 8);
    - "Open on Twitch" with `rel="noopener noreferrer"`.
  - A forbidden VOD shows the player's reason message (Task 5).

- [ ] **Step 1: Write the failing tests:**
  - props have relayed images
  - an unknown video is 404
  - `?t=` is clamped to [0, length]
  - the unavailable state
  - guests are redirected
- [ ] **Step 2: Run them to verify they fail, implement, then run them to verify they pass**: `php artisan test --filter=VideoControllerTest`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "VOD page".

---

### Task 8: Chat replay

**Files:**
- Create: `app/Services/Chat/ReplayChat.php`, `resources/js/components/ReplayChatPanel.vue`
- Modify: `app/Http/Controllers/ChatController.php`, `app/Providers/AppServiceProvider.php`, `routes/web.php`, `resources/js/pages/Video.vue`
- Test: `tests/Unit/Services/Chat/ReplayChatTest.php`, `tests/Feature/Controllers/ReplayChatEndpointTest.php`

**Interfaces:**
- Consumes: `TwitchGqlService::videoComments`, `ImageRelay`, the existing `chat.bootstrap` (badges and third-party emotes for the VOD owner's login), `ChatLine.vue`, `tokenize`.
- Produces:
  - `ReplayChat::at(string $videoId, int $offset): list<array>`:
    - Messages in the phase-1 chat `message` event shape (`id, login, name, color, badges, text, action: false, emotes, reply: null, ts`), plus `offset` (seconds).
    - Twitch emote fragments become `emotes` ranges (code points into the joined `text`, `url` relayed).
    - Sorted by offset, then id.
    - Cached 300 s per (id, exact offset): the exact integer offset is used for the upstream call and the cache key. The client pages from its furthest fetched message and steps 30 s only when a window brings nothing newer.
  - `GET /chat/video/{id}?offset=N` (`throttle:replay`, 180/min per user, defined beside the other limiters in `AppServiceProvider` so that replay cannot starve live chat) → JSON `{messages}`.
  - `ReplayChatPanel.vue`:
    - props `{ videoId: string; login: string; time: number }`, plus a `seek` event from the page;
    - bootstraps badges and emotes once;
    - keeps a buffer fetched ahead of `time` (fetch the next window when `time` is within 20 s of the last fetched offset; next offset = last message offset);
    - shows messages with `offset ≤ time` (at most 300), deduped by id;
    - on seek, clears and refetches at the seek target;
    - no input box.

- [ ] **Step 1: Write the failing tests:**
  - fragments → text and emote ranges, including emoji before an emote (code points)
  - relayed emote URLs
  - the exact offset in the cache key
  - the `replay` limiter (180/min, separate from `chat`)
  - the endpoint requires auth and validates `offset` (int ≥ 0)
  - TwitchUnavailable → 503
- [ ] **Step 2: Run them to verify they fail, implement, then run them to verify they pass**: `php artisan test --filter=ReplayChat`. `npm run build`: OK.
- [ ] **Step 3: Live check.** With Playwright on a dev server, open a VOD, play for 20 s and confirm messages appear in time order. Seek to 50% and confirm the list restarts at the new position (`replay restarts at a seek target`).
- [ ] **Step 4: Commit** with the message "Chat replay for past broadcasts".

---

### Task 9: Clip page

**Files:**
- Create: `app/Http/Controllers/ClipController.php`, `resources/js/pages/Clip.vue`
- Modify: `routes/web.php`
- Test: `tests/Feature/Controllers/ClipControllerTest.php`

**Interfaces:**
- Produces:
  - `GET /clip/{slug}` → Inertia `Clip` with props `clip` (metadata, images relayed) and `twitchUrl` (`https://clips.twitch.tv/{slug}`). Unknown → 404. TwitchUnavailable → unavailable state.
  - `Clip.vue`:
    - fetches `/watch/clip/{slug}`;
    - plays the best quality in a native `<video controls>` with a quality menu (switching keeps the current time);
    - header with title, channel link, category, views, date and curator;
    - "Open on Twitch" with `noopener noreferrer`.

- [ ] **Step 1: Write the failing tests:** props have relayed images; unknown is 404; guests are redirected.
- [ ] **Step 2: Run them to verify they fail, implement, then run them to verify they pass**: `php artisan test --filter=ClipControllerTest`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Clip page".

---

### Task 10: Clips tab on category pages

**Files:**
- Modify: `app/Http/Controllers/CategoryController.php`, `routes/web.php`, `resources/js/pages/Category.vue`
- Test: `tests/Feature/Controllers/CategoryClipsTest.php`

**Interfaces:**
- Consumes: `categoryClips` (Task 2), `Blacklist`, `FilteredPager`, `ClipTile`.
- Produces:
  - `GET /category/{slug}?tab=streams|clips&period=` (default `streams`).
  - JSON `GET /category/{slug}/clips?period=&cursor=` (`throttle:browse`).
  - Clips go through `FilteredPager`, keeping a clip unless `Blacklist::blocks(['user_login' => broadcaster.login, 'title' => title, 'tags' => []])`. They're deduped by id.

- [ ] **Step 1: Write the failing tests:**
  - blacklisted broadcasters and keywords are filtered
  - the period reaches Twitch
  - `more` works
  - no third-party image URLs
- [ ] **Step 2: Run them to verify they fail, implement, then run them to verify they pass**: `php artisan test --filter=CategoryClipsTest`. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Clips tab on category pages".

---

### Task 11: README, smoke and container check

**Files:**
- Modify: `README.md` (past broadcasts with chat replay; clips; VOD/clip bandwidth also passes through the server), `scripts/smoke/watch.mjs` (`--vod`: open the channel's Videos tab and the first VOD, play 10 s, seek, and check chat replay lines; then open the first clip from the Clips tab and play 5 s; same host and CSP checks)

- [ ] **Step 1: Update the README and the smoke script.**
- [ ] **Step 2: Live check on a dev server.** Run `--browse --vod` against a live channel that has VODs. Expected: exit 0, only the origin contacted.
- [ ] **Step 3: Container check.** Build the image (the sandbox needs the proxy CA in a scratch Dockerfile copy, as in phase 1). Run `twitch:check` and the smoke script with `--vod` against the container. Confirm the nginx log shows 206 for clip Range requests and 200 for VOD chunks on a cloudfront host.
- [ ] **Step 4: Run the whole suite.** `php artisan test`: PASS.
- [ ] **Step 5: Commit** with the message "Document past broadcasts and clips; smoke covers them".
