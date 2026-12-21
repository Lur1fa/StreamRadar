# Player Polish Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Live streams play without ads at full quality by trying Twitch player types in order (popout first) with automatic per-channel fallback. The player gains Twitch keyboard shortcuts, tooltips and a 7TV-style video stats panel.

**Architecture:**
- **Ad avoidance (server):** a new `PlayerTypes` service owns the ordered list (a Setting) and per-channel skips. `PlaybackService::liveVariants` asks Twitch for the master as the channel's active type. `LivePlaylistService` skips a type when its playlist shows an ad chunk. The next fetch then reads a master of the next type. PDT numbering keeps chunk numbers continuous; types were measured to be PDT-aligned.
- **Player (front end):** shortcuts, tooltips and stats are separate composables and components, wired into `VideoPlayer.vue`.

**Tech Stack:** Laravel 13, Inertia 3, Vue 3 + TypeScript, Tailwind 4, Pest 4, hls.js 1.7.

**Spec:** `docs/superpowers/specs/2026-12-21-player-polish-design.md`. Read it with this plan. Its "Calls made after the builder check" are binding.

## Global Constraints

- **Dependencies and network:** no new runtime dependencies. The browser contacts only the StreamRadar origin.
- **Checks:** `php artisan test --compact`, `vendor/bin/pint --test`, `npm run typecheck` (0 errors) and `npm run build` stay green.
- **Tests:** never call Twitch. Fake with `Http::fake` and fixtures under `tests/Fixtures/twitch`.
- **Default list:** `popout/web, frontpage/web, popout/ios, frontpage/ios, site/web`. `site/web` is always the implicit final fallback and is never skipped.
- **Skips:** a skip lasts 1 hour per channel and player type. Saving the list in Settings clears all skips.
- **Cascade:** if a break skips every type down to `site/web`, the channel's skips are cleared when the first ad-free playlist arrives on `site/web`.
- **Failure behaviour:** if every type fails or serves ads, behaviour is exactly today's: ad chunks are removed, the picture freezes and "Ad break, back in about N s" shows.
- **Break label:** "Ad break, switching to backup stream" while a break is on and a switch happened within the last 15 s.
- **Shortcuts:**

  | Key | Action |
  |---|---|
  | Space, K | play/pause |
  | M | mute |
  | F | fullscreen |
  | ↑ / ↓ | volume ±5%; ↑ unmutes |
  | ← / → | ±10 s, VODs only |
  | Alt+T | theatre (exists) |
  | Esc | menu, then theatre (exists) |

  They never act while typing, while an `aria-modal` dialog is open, or with Ctrl or Meta held.
- **Tooltips:** they show the action and its shortcut, e.g. "Pause (Space)", "Unmute (M)", "Theatre mode (Alt+T)", "Exit fullscreen (F)". Use `role="tooltip"` and `aria-describedby`, and keep the existing `aria-label`s.
- **Stats panel:** toggled from the quality menu as "Video stats". The state is remembered in `localStorage` key `sr.videoStats`. It sits top-left and refreshes every 1 s.
- **Accessibility:** 4.5:1 text contrast in both themes and visible focus.
- **Commits:** the trailer is only `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`, with no Claude-Session line.

## Review Focus

1. **Transient errors.** A transient error on the active type's playlist (500, timeout) must not skip the type. Only ad chunks skip it, or a failed token/usher request while switching to a new type. Test: Task 3.
2. **Offline.** A channel going offline is never a player-type failure. No skip happens and the player gets "offline" as today. Test: Task 2.
3. **Viewers already watching.** They keep their master. After a switch, their existing `/watch/live/{login}/{variant}.m3u8` names keep working, and chunk numbers continue with no gap or repeat. Test: Task 3.
4. **Messy Settings input.** `" Popout/Web , frontpage/web,"` is normalised: trimmed, lower-cased, empty entries dropped. Duplicates, bad entries and more than 10 entries are rejected with a field error. An empty value means the default. Test: Task 1.
5. **Shortcuts in the wrong place.** They must not fire while typing in the top bar search, while the Unfollow ConfirmModal is open, or on Ctrl+F (browser find). Space on a focused player button activates that button once, not twice. Check: Task 4, in the browser.

---

### Task 1: Player-type list and Setting

**Files:**
- Create: `app/Services/Watch/PlayerTypes.php`
- Modify: `app/Models/Setting.php` (add `twitch_player_types` to `SERVER_KEYS`), `app/Http/Requests/UpdateSettingsRequest.php`, `app/Http/Controllers/SettingsController.php` (`twitchDefaults.player_types`; clear skips when the value changes), `resources/js/pages/Settings.vue` (a field under the Twitch overrides, with "Reset to default" like its neighbours)
- Test: `tests/Unit/Services/Watch/PlayerTypesTest.php`, `tests/Feature/Controllers/SettingsControllerTest.php`

**Interfaces:**
- Produces, in `App\Services\Watch\PlayerTypes`:
  - `const DEFAULT = 'popout/web,frontpage/web,popout/ios,frontpage/ios,site/web'`
  - `const FINAL = 'site/web'`
  - `const SKIP_SECONDS = 3600`
  - `static normalise(?string $raw): list<string>`: trims, lower-cases, drops empties and returns the entries. `null` or empty gives the default list.
  - `static validEntry(string $entry): bool`: matches `^[a-z-]+/(web|ios|android)$`.
  - `list(): list<string>`: the saved list from Setting `twitch_player_types`, normalised, with `FINAL` appended if missing.
  - `active(string $login): string`: the first entry not skipped for `$login`.
  - `skip(string $login, string $entry): void`:
    - no-op for `FINAL`;
    - stores the skip for `SKIP_SECONDS`;
    - records the switch time (`switchedAt`);
    - sets the channel's cascade flag when `active($login)` becomes `FINAL`.
  - `switchedAt(string $login): ?int`: unix seconds of the last switch.
  - `inCascade(string $login): bool`
  - `clearChannel(string $login): void`: clears the channel's skips and cascade flag.
  - `clearAll(): void`: bumps a generation number that is part of every skip key, so all skips vanish at once.
- Cache keys use the prefix `watch:live:{login}:`. The generation key is `watch:player-types:gen`.

- [ ] **Step 1: Write failing unit tests** in `PlayerTypesTest`:
  - `the default list is used when nothing is saved`: `list()` equals the five DEFAULT entries.
  - `site/web is appended when the saved list lacks it`: saved `popout/web` gives `['popout/web','site/web']`.
  - `normalise trims, lower-cases and drops empty entries`: `' Popout/Web , frontpage/web,'` gives `['popout/web','frontpage/web']`.
  - `a skipped type is passed over for an hour`:
    - `skip('a','popout/web')`, then `active('a') === 'frontpage/web'`;
    - travel 59 min: still `frontpage/web`;
    - travel 61 min: `popout/web`.
  - `skips are per channel`: skipping on `a` leaves `active('b') === 'popout/web'`.
  - `site/web is never skipped`: skip every entry, then `active() === 'site/web'` and `inCascade() === true`.
  - `clearChannel and clearAll remove skips`.
  - `switchedAt records the last switch time`.
- [ ] **Step 2: Run** `php artisan test --compact --filter=PlayerTypesTest`. Expected: FAIL (class missing).
- [ ] **Step 3: Implement `PlayerTypes`** as specified in Interfaces. Use `Cache` for skips and flags, and `Setting::get` for the list.
- [ ] **Step 4: Run** the same filter. Expected: PASS.
- [ ] **Step 5: Write failing Settings tests** in `SettingsControllerTest`:
  - `an admin saves a player-type list`: posting `twitch_player_types: ' Popout/Web , frontpage/web,'` stores `popout/web,frontpage/web`.
  - `the player-type list rejects bad entries`: each gives an error on `twitch_player_types`:
    - `popout`
    - `popout/xbox`
    - a duplicate pair
    - 11 entries
  - `an empty player-type list means the default`: the stored value is empty, and `PlayerTypes::list()` returns the default.
  - `saving a changed list clears all skips`: skip `popout/web` for `a`, save a list, then `active('a') === 'popout/web'`.
  - `non-admins cannot change the player-type list`: same pattern as the existing `twitch_playback_hash` admin-only test.
  - `settings page sends the default player types`: `twitchDefaults.player_types === PlayerTypes::DEFAULT`.
- [ ] **Step 6: Implement** the rule, the normalise-on-save, `clearAll()` on change, the `twitchDefaults` key and the Settings.vue field:
  - label "Player types (ad avoidance)";
  - help text: "Tried in order for live streams; a type that shows ads is skipped for an hour. site/web is always the last resort.";
  - the default as placeholder.
- [ ] **Step 7: Run** `php artisan test --compact`, `vendor/bin/pint --test` and `npm run typecheck`. Expected: all green.
- [ ] **Step 8: Commit** "Player-type list for ad avoidance in Settings".

### Task 2: Ask Twitch as the channel's active player type

**Files:**
- Modify: `app/Services/Twitch/GqlQueries.php`:
  - `PLAYBACK_TOKEN` takes `$playerType: String!` and `$platform: String!` variables, used in `params`.
  - Update `app/Console/Commands/CaptureTwitchFixturesCommand.php` to pass them.
- Modify: `app/Services/Twitch/TwitchGqlService.php`: add `streamPlaybackToken(string $login, string $deviceId, string $playerType = 'site', string $platform = 'web'): array`.
- Modify: `app/Services/Watch/PlaybackService.php`:
  - `liveVariants` requests the token as `PlayerTypes::active($login)`;
  - it stores `'source' => '<type>/<platform>'` in the `watch:live:{login}:master` entry;
  - it treats a cached entry whose `source` differs from `active()` as stale;
  - add `liveSource(string $login): ?string`, which reads the cached entry's source.
- Modify: `app/Services/Watch/LivePlaylistService.php`: `state()` adds `source` and `switched_at`.
- Test: `tests/Unit/Services/Twitch/TwitchGqlPlaybackTokenTest.php` (create), `tests/Feature/Watch/PlayerTypeFallbackTest.php` (create; the harness below is shared with Task 3)

**Interfaces:**
- Consumes: `PlayerTypes::active`, `PlayerTypes::switchedAt`, `PlayerTypes::FINAL` (Task 1).
- Produces:
  - `PlaybackService::liveSource(string $login): ?string`.
  - The state JSON becomes `{ ad_break: {remaining: ?int}|null, source: {player_type: string, platform: string, fallback: bool}|null, switched_at: ?int }`, where `fallback` is true when the source is `site/web`.

**Test harness**, in `PlayerTypeFallbackTest`'s `beforeEach`. Model it on `tests/Feature/Watch/LiveWatchTest.php`.
- The `gql.twitch.tv` fake reads `variables.playerType` and `variables.platform` from the request JSON. It returns the `playback_token.json` fixture with the token `value`'s `player_type` and `platform` set to them, and records each request in `$this->tokenRequests`.
- The `usher.ttvnw.net` fake decodes the `token` query parameter and returns `master.m3u8` with every variant URL rewritten to `https://x.playlist.ttvnw.net/v1/playlist/REDACTED-{type}-{platform}-{n}.m3u8`.
- The playlist fake builds a media playlist like `lwUpstream`. Its chunks are identical for every type and differ only in the URL host path. Ad chunks are included when `$this->adsOn['{type}/{platform}']` is true.

- [ ] **Step 1: Write failing tests:**
  - **TwitchGqlPlaybackTokenTest:** `the playback token request names the player type and platform`. `streamPlaybackToken('x','dev','popout','ios')` sends `playerType: popout` and `platform: ios` in variables. The defaults stay `site`/`web`.
  - **PlayerTypeFallbackTest:**
    - `a live master is requested as popout/web by default`: GET `/watch/live/chan/master.m3u8`; the first token request has `popout`/`web`.
    - `the state names the active source`: GET `/watch/live/chan/state` returns `source: {player_type:'popout', platform:'web', fallback:false}` and `switched_at: null`.
    - `a master cached for another type is refetched`: `PlayerTypes::skip('chan','popout/web')`; the next master GET makes a token request for `frontpage`/`web`.
    - `an offline channel does not skip a type`: usher answers 404; after the request, `active('chan') === 'popout/web'` and the master GET returns 404 as today.
- [ ] **Step 2: Run** `php artisan test --compact --filter='PlayerTypeFallbackTest|TwitchGqlPlaybackTokenTest'`. Expected: FAIL.
- [ ] **Step 3: Implement** the query variables, the `streamPlaybackToken` parameters, `liveVariants` with source tracking, `liveSource`, and the extended `state()`.
- [ ] **Step 4: Run** the same filter, then `--filter='LiveWatchTest|WatchControllerTest|TwitchHealthCheck'`. Expected: PASS, with existing behaviour unchanged.
- [ ] **Step 5: Commit** "Ask Twitch for live streams as the channel's active player type".

### Task 3: Switch player type on ads

**Files:**
- Modify: `app/Services/Watch/LivePlaylistService.php`. In `refreshed()`, after a successful fetch and before `ingest`, run the rules below. `refreshed()` needs to know which source the upstream came from: have `fetch` return it alongside the playlist, or read `liveSource($login)` right after `liveVariants`.
  - **Ads on a non-final type:** if the upstream contains any chunk with `AdDetector::isAd` (using `titlesTrusted`), and the source isn't `FINAL`, call `PlayerTypes::skip($login, $source)` and log one info line: `Player type {from} showed an ad on {login}; switching to {to}`.
  - **Final fallback:** if the new active type is `FINAL`, log a warning at most once an hour (`Cache::add('watch:player-types:final-warned', true, 3600)`) saying the player-type list may need updating.
  - **End of a cascade:** if the source is `FINAL`, `inCascade($login)` is true and the upstream has no ad chunk, call `PlayerTypes::clearChannel($login)`.
  - The current upstream is still ingested as today, so ad chunks are removed and `ad_break` is set.
- Modify: `LivePlaylistService::variantUrl`: when the named variant is missing, use the closest lower variant of the same kind (video by resolution, or `audio_only`). Throw `ChannelOffline` only when no variant of that kind exists.
- Modify: `app/Services/Watch/PlaybackService.php`. When `liveVariants` refetches because the active type changed, and the token or usher request for that type fails with `TwitchUnavailable`, skip that type and try the next. A failure on `FINAL` propagates as today.
- Test: `tests/Feature/Watch/PlayerTypeFallbackTest.php`

**Interfaces:**
- Consumes: Task 1 (`skip`, `active`, `inCascade`, `clearChannel`, `FINAL`) and Task 2 (`liveSource`, state shape, harness).
- Produces: no new public API.

- [ ] **Step 1: Write failing tests** in `PlayerTypeFallbackTest`:
  - `an ad on popout switches the channel to frontpage`:
    - Set `adsOn['popout/web']`.
    - Fetch `/watch/live/chan/{variant}.m3u8`. It is still served, with ad chunks removed.
    - Travel 1.1 s and fetch again. The upstream request now goes to a `REDACTED-frontpage-web-*` URL, and the state has `switched_at` set and source `frontpage/web`.
  - `chunk numbers continue across a switch`: collect the media sequence and chunk PDTs from renders before and after the switch. Numbers increase by 1 per PDT step, with no repeat and no gap, as asserted by `lwExpectAligned`-style helpers.
  - `a viewer's existing variant names keep working after a switch`: the same variant path returns 200 before and after.
  - `a transient playlist error does not skip popout`: the playlist fake returns 500 once for popout, `active('chan') === 'popout/web'`, and today's backoff applies.
  - `a failed token for the next type skips to the one after`: ads on popout, and the gql fake returns 500 for `frontpage`. The next fetch reads from `popout/ios`.
  - `a break on every type ends on site/web with today's freeze, then returns to popout`:
    - Set ads on all types.
    - Fetch repeatedly, travelling 1.1 s each time, until the source is `site/web`. The state shows `ad_break` and `source.fallback === true`.
    - Clear ads and fetch twice. The source is `popout/web` again.
  - `site/web showing ads is never skipped`: save the list `site/web` only, with ads on. The source stays `site/web` and ads are removed.
  - `a quality missing from the new type falls back to the closest lower one`: the usher fake for `frontpage/web` omits `1080p60`. After the switch, `/watch/live/chan/1080p60.m3u8` returns 200, served from frontpage's next lower video variant, and is never "offline". `audio_only` maps only to audio.
- [ ] **Step 2: Run** `php artisan test --compact --filter=PlayerTypeFallbackTest`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement** the rules above in `LivePlaylistService::refreshed`, and the skip-on-failure in `PlaybackService::liveVariants`.
- [ ] **Step 4: Run** the full `php artisan test --compact` and `vendor/bin/pint --test`. Expected: all green.
- [ ] **Step 5: Browser check.** Start the scratch app and open a live channel:
  - Setup: `source /tmp/claude-0/s/853417079186/scratchpad/env.sh; php artisan serve --port=8099`, then log in as a@b.test / secret-pass-123.
  - Force a switch with `php artisan tinker --execute="app(App\Services\Watch\PlayerTypes::class)->skip('<login>','popout/web');"`.
  - Confirm hls.js keeps playing with no restart and no "media sequence mismatch" in the console.
  - If it stalls, add an `#EXT-X-DISCONTINUITY` at the first chunk fetched from a new source in `LiveTimeline`, and re-check.
  - Stop the server.
- [ ] **Step 6: Commit** "Switch a channel's player type when it shows ads".

### Task 4: Player keyboard shortcuts

**Files:**
- Create: `resources/js/utils/keyboard.ts`. Move `isTyping` here from `useTheatre.ts`, export it, and add `modalOpen(): boolean`, true when an element with `[aria-modal="true"]` is in the document.
- Modify: `resources/js/composables/useTheatre.ts` to import `isTyping`.
- Create: `resources/js/composables/usePlayerShortcuts.ts`
- Modify: `resources/js/components/VideoPlayer.vue`:
  - wire the shortcuts and remove the old container `onKeydown`, keeping its range-input rule inside the composable;
  - add the on-screen indicator.

**Interfaces:**
- Produces, in `usePlayerShortcuts(actions: { togglePlay(): void; toggleMute(): void; toggleFullscreen(): void; changeVolume(delta: number): void; seekBy(seconds: number): void; live: () => boolean }): void`:
  - it registers a document `keydown` listener in the bubble phase on mount and removes it on unmount;
  - it ignores events with `defaultPrevented`, `ctrlKey`, `metaKey` or `altKey` (Alt+T is handled by `useTheatre`), `isTyping(e.target)` or `modalOpen()`;
  - Space is ignored when the target is a `button`, `a` or `[role=menuitemradio]`, so the native activation happens once;
  - ←/→ are ignored when `live()` is true or the target is an `input[type=range]`;
  - it calls `preventDefault()` only for keys it acts on.
- Produces: `SHORTCUTS` in the same file, the single source for tooltip text in Task 5:

  ```ts
  export const SHORTCUTS = { play: 'Space', mute: 'M', fullscreen: 'F', theatre: 'Alt+T' } as const;
  ```
- Indicator: a centred pill showing "Volume 45%", "Muted", "+10 s" or "−10 s" for 1 s, with `role="status"` and `aria-live="polite"`.

- [ ] **Step 1: Implement** `keyboard.ts` and `usePlayerShortcuts.ts` per Interfaces. Add `changeVolume`, which clamps to 0..1, unmutes on a positive delta and persists like `onVolumeInput`, and `seekBy` in VideoPlayer.
- [ ] **Step 2: Run** `npm run typecheck` and `npm run build`. Expected: 0 errors, build OK.
- [ ] **Step 3: Browser check** on a live channel and on a VOD (scratch app):
  - every key in the table works, and the indicator shows for volume, mute and seek;
  - Space doesn't scroll the page, and Space on a focused player button toggles once;
  - nothing fires while typing in the top bar search, with the Unfollow ConfirmModal open, or on Ctrl+F;
  - ←/→ do nothing on live;
  - Alt+T and Esc behave as before.
  - Stop the server.
- [ ] **Step 4: Run** `php artisan test --compact`. Expected: green, as there is no PHP change.
- [ ] **Step 5: Commit** "Twitch keyboard shortcuts in the player".

### Task 5: Player tooltips

**Files:**
- Create: `resources/js/components/PlayerTooltip.vue`
- Modify: `resources/js/components/VideoPlayer.vue`: wrap play/pause, mute, the volume slider, quality, theatre and fullscreen.

**Interfaces:**
- Consumes: `SHORTCUTS` (Task 4).
- Produces: `<PlayerTooltip :text="string" :shortcut="string | undefined">`, wrapping one focusable control in its default slot.
  - It shows after 400 ms of hover, or immediately on focus-visible. It hides on pointer leave, on blur, on Escape (without calling `preventDefault`, so menu and theatre handling still work), and when the player's controls fade out.
  - It renders inside the player container with `role="tooltip"` and an `id` that the control references through `aria-describedby`.
  - It sits above the control and is clamped horizontally inside the player's bounds in normal, theatre and fullscreen modes.
  - Its text is white on `zinc-900`/95, for contrast of 4.5:1 or more.
  - Text is the current action plus the shortcut in parentheses, e.g. "Pause (Space)", "Play (Space)", "Unmute (M)", "Exit theatre mode (Alt+T)", "Exit fullscreen (F)", "Volume", "Quality".

- [ ] **Step 1: Implement** `PlayerTooltip.vue` and wrap the controls. The existing `aria-label`s stay.
- [ ] **Step 2: Run** `npm run typecheck` and `npm run build`. Expected: 0 errors, build OK.
- [ ] **Step 3: Browser check:**
  - tooltips appear on hover and on Tab focus, with text matching the state, and stay inside the player at the left and right edges in normal, theatre and fullscreen modes;
  - `aria-describedby` points at the tooltip;
  - Escape still closes the quality menu, then theatre;
  - no tooltip is left visible after the controls fade.
  - Stop the server.
- [ ] **Step 4: Commit** "Tooltips with shortcuts on the player controls".

### Task 6: Video stats panel and break label

**Files:**
- Create: `resources/js/components/VideoStats.vue`
- Modify: `resources/js/composables/useLiveState.ts` to expose `source` and `switchedAt` refs from the Task 2 state shape.
- Modify: `resources/js/components/VideoPlayer.vue`:
  - a "Video stats" `menuitemcheckbox` at the end of the quality menu;
  - the panel's on/off state persisted with `readStored`/`writeStored` under `sr.videoStats`;
  - the panel mounted inside the player container;
  - the `adLabel` switching text.

**Interfaces:**
- Consumes: the Task 2 state JSON (`source`, `switched_at`).
- Produces:
  - `useLiveState` returns `{ adBreak, source: Ref<{ playerType: string; platform: string; fallback: boolean } | null>, switchedAt: Ref<number | null>, startPolling, stopPolling }`.
  - `<VideoStats :video="HTMLVideoElement | null" :hls="Hls | null" :live="boolean" :source="..." :level-mode="'Auto' | string" @close>`, which refreshes every 1000 ms while mounted and clears its interval on unmount.
- **Rows**, in this order. A missing value shows "–".
  1. Resolution: `video.videoWidth×videoHeight`, then " / " and the display size (`clientWidth×clientHeight × devicePixelRatio`).
  2. Frame rate: the current level's `frameRate`, else "–".
  3. Bitrate: the current level's `bitrate` in kbps, plus `hls.bandwidthEstimate` as "est. N kbps".
  4. Codecs: the current level's `videoCodec`, `audioCodec`.
  5. Buffer: the end of the buffered range containing `currentTime`, minus `currentTime`, to 1 decimal place in seconds.
  6. Latency, live only: now minus `hls.playingDate`, in seconds to 1 decimal place. Fall back to `hls.latency`.
  7. Dropped frames: `getVideoPlaybackQuality()`, shown as `dropped / total`.
  8. Quality: `levelMode`, e.g. "Auto (720p60)" or "720p60".
  9. Source, live only: `popout/web`, or `site/web (ads removed)` when `fallback`.
- **Break label:** when `adBreak` is set and `switchedAt` is within the last 15 s, `adLabel` reads "Ad break, switching to backup stream". Otherwise it is today's text.

- [ ] **Step 1: Implement** the `useLiveState` fields, `VideoStats.vue` (monospace `text-xs`, white on `black/75`, top-left, a close button with `aria-label="Close video stats"`), the menu item and the label.
- [ ] **Step 2: Run** `npm run typecheck` and `npm run build`. Expected: 0 errors, build OK.
- [ ] **Step 3: Browser check:**
  - live and VOD: every row fills in (Latency and Source on live only), values update each second, and the panel persists across reloads and stays visible in theatre and fullscreen modes;
  - closing it stops the interval: check with a console log during development, then remove it;
  - after the Task 3 forced switch (tinker), the label reads "switching to backup stream" if a break is on, and Source shows the new type.
  - Stop the server.
- [ ] **Step 4: Run** `php artisan test --compact` and `vendor/bin/pint --test`. Expected: green.
- [ ] **Step 5: Update the README** "Ads" bullet: ads are avoided by asking Twitch as other player types (popout first), with removal and the freeze as the last resort. The order is configurable in Settings. Mention the player shortcuts in the watching section. Commit "Video stats panel and backup-stream label".
