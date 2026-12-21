# Player polish: design

Date: 2026-12-21. Branch: `claude/player-polish`, from `main` after the layout rework (PR #54) was merged.

## Intent

Watching in StreamRadar should feel like watching on Twitch, minus the ads. This phase covers four pieces the user asked for:
- ad avoidance;
- Twitch's keyboard shortcuts;
- tooltips on the player controls;
- a video stats panel like 7TV's.

## Background: what exists today

- **Ads:** live playlists are relayed through StreamRadar (`LivePlaylistService`, `LiveTimeline`, `AdDetector`). Ad chunks that Twitch marks (a `twitch-stitched-ad` DATERANGE, or chunk titles other than `live…`) are removed on the server. During a break the picture freezes, and the player shows "Ad break, back in about N s". The `/watch/live/{login}/state` endpoint (`useLiveState`) tells the player about the break.
- **Token:** the live playback token is requested with `playerType: "site"`, `platform: "web"` (`TwitchGqlService::streamPlaybackToken`). The master playlist, with one variant per quality, is cached per channel (`PlaybackService::liveVariants`, key `watch:live:{login}:master`) and shared by every viewer.
- **Chunk numbering:** chunks are numbered per channel by program date-time (`LiveNumbering`), so every quality and every refetch gives the same chunk the same number.
- **Player (`VideoPlayer.vue`, used by the channel page and the VOD page):**
  - Controls have `aria-label`s but no visible tooltips.
  - Keys: ←/→ seek ±10 s (VODs only, only while the player has focus). Alt+T toggles theatre and Esc leaves it (`useTheatre`). Esc also closes the quality menu.
  - No stats.
- **Clips:** the clip page (`Clip.vue`) has its own simple `<video>` player and is not part of this phase.
- **Settings:** Settings already has "Twitch overrides" (Client-Id, persisted-query hash) for fixing Twitch changes without a release (`Setting`, `UpdateSettingsRequest`, `GqlClient::settingOr`).

## Evidence for the ad approach (spike, 2026-12-21)

A throwaway script requested anonymous live tokens with different `playerType`/`platform` pairs, then polled each media playlist every 4 s. The run covered 8 busy channels for 5 minutes each, plus a shorter first run. Three ad breaks were caught: two pre-rolls and one mid-roll that hit every affected type at the same moment.

| playerType / platform | Ads seen | Top quality |
|---|---|---|
| site/web (today) | every break | 1080p |
| embed/web, autoplay/web, picture-by-picture/web, site/ios, embed/ios, autoplay/ios, site/android | every break they were polled for | 1080p (autoplay, picture-by-picture: 360p) |
| **popout/web, popout/ios** | **none** | **1080p** |
| **frontpage/web, frontpage/ios** | **none** | **1080p** |

The token's own flags (`server_ads: true`, `show_ads: true`) were the same for every type, so they don't predict ads. Only the playlists do. The sample is small and comes from one server's IP. Twitch closes holes like this from time to time, which is why the fallback below exists.

**The types line up.** A second check fetched the same quality from site/web, popout/web, frontpage/web and popout/ios at the same moment, on two channels:
- Media sequence numbers and program date-times (to the millisecond) were identical. The only difference was which chunk was the live edge at the moment of each fetch.
- Chunk durations were the same (2 s), and every chunk was titled `live`, which `AdDetector` already trusts.
- Variant lists and codecs were identical across all five types.

So a switch is a change of where the playlists come from. Chunks keep their numbers through the existing PDT numbering, with no re-anchoring and no change of quality.

## Goals

1. **No ads, full quality.** Live streams play without ads at full quality whenever Twitch offers a player type that serves none.
2. **Fallback.** When the current player type starts serving ads, StreamRadar moves the channel to the next type in an ordered list on its own. The user sees at most a few seconds of the existing freeze.
3. **Overrides.** The ordered list can be changed in Settings without a release.
4. **Keyboard shortcuts.** The player responds to Twitch's keyboard shortcuts.
5. **Tooltips.** Every player control shows a tooltip with its name and shortcut, on hover and on keyboard focus.
6. **Stats panel.** A stats panel like 7TV's shows what the player is doing, including which player type is serving the stream.

## Non-goals

- VOD and clip ads. VODs are already not ad-filtered (README), and clips are out of scope.
- Shortcuts and tooltips on the clip page's native player.
- Splicing a second copy of the stream into the first during a break (the AdGuard/vaft "backup during breaks" approach). Approach 2 below gets the same result more simply.
- Logged-in Twitch features, Turbo, or any user-supplied Twitch token.
- Shortcuts outside the player (site-wide navigation keys).

## Anti-goals (failure even if it "works")

- **No regression on failure.** A fallback must never leave a viewer worse off than today. If every listed type fails or serves ads, behaviour is exactly today's: ads removed and the picture frozen with the countdown.
- **No stalls.** Switching player types must not make hls.js stall, restart the stream, or throw "media sequence mismatch". The PDT numbering must keep chunk numbers continuous across the switch.
- **Shared state.** One viewer's switch must not leave other viewers of the same channel on a different, ad-serving copy. The master is shared per channel, so the switch is too.
- **No new hosts.** The browser contacts no host other than StreamRadar, and no new runtime dependencies are added.
- **Shortcuts stay out of the way:**
  - not while typing in an input, textarea, select or contenteditable;
  - not while a modal dialog is open (`aria-modal`);
  - not with Ctrl or Meta held;
  - no browser default is overridden unless the player acts on the key.

## Approaches considered (for ads)

1. **Popout only.** Switch the token to `popout`, keeping removal and the freeze as the safety net. This is the smallest change, but when Twitch closes the hole, ads come back until a release.
2. **Ordered player types with automatic fallback. Chosen by the user.** Try the types in order. When the current one serves an ad on a channel, skip it for that channel for an hour and switch to the next. The order is a Setting. This survives Twitch's next change without a release.
3. **Second copy only during breaks** (AdGuard/vaft). Stay on `site` and splice chunks from a backup copy during breaks. This is the most work, and approach 2 makes it unnecessary.

## Design

### A. Player-type fallback (server)

**Ordered list.** The list holds `playerType/platform` pairs.
- The default is `popout/web, frontpage/web, popout/ios, frontpage/ios, site/web`.
- The last entry is today's behaviour, so the list always ends in today's behaviour.
- (In the conversation I mentioned a 360p type as the last resort. The spike showed that the 360p types, autoplay and picture-by-picture, serve ads too. So the list ends with `site/web` and its removal and freeze. This was my call.)

**Setting.** The list is stored as a Setting next to the existing Twitch overrides. It is called "Player types (ad avoidance)" in Settings → Twitch overrides.
- It is shown as an editable list, one `type/platform` per line or comma-separated (builder's choice).
- It has a "Reset to default" action like the other overrides.
- Validation:
  - each entry matches `^[a-z-]+/(web|ios|android)$`;
  - between 1 and 10 entries, with no duplicates;
  - an empty value means the default.
- If the saved list doesn't end with `site/web`, `site/web` is still used as the implicit final fallback. That way removal and the freeze always remain.

**Which type is active.** For each channel, the active type is the first entry in the list that isn't currently skipped for that channel. A skip is a cache entry (`watch:live:{login}:skip:{type/platform}`) that lasts 1 hour.

**Token request.**
- `streamPlaybackToken` takes `playerType` and `platform` instead of hard-coding `site`/`web`.
- `liveVariants($login)` requests the token with the channel's active type.
- It records the type in the cached master entry, next to the variants.
- The master cache key keeps the current shape. If the active type changes, the cached master is treated as stale and refetched.

**Detecting ads on the active type.**
- When `LivePlaylistService` ingests an upstream media playlist, it checks for any ad chunk, using `AdDetector::isAd` over the playlist's segments with the same trust rules.
- If the playlist came from a type other than the final `site/web` fallback, it marks that type as skipped for the channel and refreshes the master with the next type.
- The ad chunks in that playlist are still removed as today, and the freeze covers the gap.
- The next poll, about 1 s later, fetches from the new type.
- One ad chunk is enough to switch. Repeated switches within one break are fine; each is bounded by the list length.

**Matching qualities across types.**
- Variant names (e.g. `1080p60`, `720p60`, `audio_only`) usually match across types.
- If the new type lacks the variant a viewer is on, serve the closest lower resolution of the same kind (video or audio). Never answer "offline" because of a type switch.
- An `#EXT-X-DISCONTINUITY` at the switch should not be needed, because types are PDT-aligned with identical codecs (see Evidence). Verify in the browser that hls.js plays through a forced switch without a stall or restart. If it does stall, add one.

**Continuity.**
- A switch reuses the channel's `LiveNumbering`, so chunks are numbered by PDT across the switch.
- Each media playlist keeps its existing lock, backoff and offline handling.
- A failure to get a token or playlist for the next type counts as that type failing. Skip it and try the next one. If all types fail, fall through to today's `TwitchUnavailable` handling.

**State endpoint.** `/watch/live/{login}/state` adds `source: {player_type, platform}` for the active type, plus a short label for the stats panel. It keeps `ad_break` as today.

**Break label.** While `ad_break` is set and a switch happened within the last ~15 s, the player label reads "Ad break, switching to backup stream". Otherwise it reads today's "Ad break, back in about N s". The builder may expose the switch through the state endpoint (e.g. `switched_at`).

**Health check.** `TwitchHealthCheck` uses `liveVariants(..., refresh: true)`. It should keep working with the active type and stay correct.

**Logging.** Each switch logs one info line: the channel, the from and to types, and the reason. Use the existing `Redactor` for anything that comes from Twitch. If a channel hits the final fallback, log one rate-limited warning so the admin knows the list needs updating.

### B. Keyboard shortcuts (player)

The shortcuts are handled at the document level while a `VideoPlayer` is mounted, so they work without clicking into the player first. The anti-goal guards above apply: no typing, no open modal, no Ctrl or Meta, and `defaultPrevented` is respected.

| Key | Action | Live | VOD |
|---|---|---|---|
| Space, K | play/pause | ✓ | ✓ |
| M | mute/unmute | ✓ | ✓ |
| F | fullscreen on/off | ✓ | ✓ |
| ↑ / ↓ | volume ±5% (unmutes on ↑) | ✓ | ✓ |
| ← / → | seek −/+10 s | – | ✓ |
| Alt+T | theatre (exists) | ✓ | ✓ |
| Esc | close quality menu → leave theatre (exists); leaving fullscreen is the browser's own | ✓ | ✓ |

- **Space** must not scroll the page when the player acts on it. When focus is on a button, Space keeps its normal button behaviour.
- **← / →** keep today's rule: they don't act while a range input (seek or volume slider) has focus.
- **Feedback:** volume, mute and seek shortcuts show a brief on-screen indicator (e.g. "Volume 45%", "+10 s") for about 1 s. It is announced politely to screen readers.
- **Two players on one page:** this can't happen today. The builder should make the handler belong to the most recently mounted player, or the one in the page.

### C. Tooltips (player)

- **Which controls:** every player control gets a tooltip: play/pause, mute, volume, quality, video stats, theatre and fullscreen.
- **Content:** the tooltip shows the current action and its shortcut, e.g. "Pause (Space)", "Unmute (M)", "Theatre mode (Alt+T)", "Exit fullscreen (F)".
- **When it shows:** on hover after a short delay, and immediately on keyboard focus. It hides on Esc, on pointer leave, on blur, and when the controls auto-hide.
- **Markup:** a small Vue component or directive, with no dependency. It uses `role="tooltip"` and `aria-describedby`, and the existing `aria-label`s stay.
- **Position:** above the control by default, flipped or clamped so it stays inside the player in normal, theatre and fullscreen modes. It must not be clipped by `overflow-hidden`, so it renders inside the player container.
- **Contrast:** text and background meet 4.5:1.

### D. Video stats panel

- **Opening it:** "Video stats" is a toggle item in the quality menu. Its on/off state is remembered in `localStorage` (`sr.videoStats`).
- **Placement:** an overlay in the player's top-left corner, as on 7TV. It has small monospace text on a translucent dark background and a close button, and it stays visible in theatre and fullscreen modes.
- **Refresh:** it updates once a second while shown, and stops its timers when hidden or unmounted.

| Row | Source |
|---|---|
| Resolution (playing / display size) | current level's width×height / player element size × devicePixelRatio |
| Frame rate | level `frameRate` (or measured from decoded frames) |
| Bitrate | level bitrate, plus hls.js bandwidth estimate |
| Codecs | level `videoCodec` / `audioCodec` |
| Buffer | seconds buffered ahead of `currentTime` |
| Latency to broadcaster (live only) | now − program date-time of the playing chunk; hls.js `latency` as fallback |
| Dropped frames | `video.getVideoPlaybackQuality()` dropped / total |
| Quality mode | Auto (selected level) or the fixed choice |
| Source (live only) | active player type from the state endpoint, e.g. `popout/web`; "ads removed" when on the final fallback |

Any row whose source is unavailable shows "–" rather than disappearing, so the panel doesn't jump.

## Constraints

- **Stack:** Laravel 13, Inertia 3, Vue 3 + TypeScript, Tailwind 4, Pest 4, hls.js 1.7. No new runtime dependencies.
- **Checks:** `php artisan test`, `vendor/bin/pint --test`, `npm run typecheck` (0 errors) and `npm run build` stay green.
- **Accessibility:**
  - 4.5:1 text contrast in both themes;
  - visible focus;
  - tooltips and the stats panel readable by screen readers without trapping focus.
- **Tests and fixtures:** Twitch's token and playlist responses are faked in tests (`Http::fake`) with fixtures in `tests/Fixtures`. No live Twitch calls in the suite.
- **Twitch requests:** no extra token requests in the steady state. A switch costs one token request plus one usher request per switch, per channel.

## Calls made after the builder check (author's calls)

1. **Cascades within one break.** A type is skipped for 1 hour when it serves an ad. If every listed type gets skipped during the same break (a Twitch-wide break reached `site/web`), StreamRadar clears that channel's skips once a clean playlist arrives on the final fallback. The next break then starts again from the top of the list. A channel is never stranded on ads for an hour because of a single break.
2. **What triggers a switch.** Any chunk `AdDetector::isAd` flags triggers a switch, using the existing title-trust rules. This is safe because the alternative types title their chunks `live` like site/web, as measured.
3. **Saving the list.** Saving the player-type list in Settings clears all skip entries, so a new list takes effect at once.
4. **Variant names and the safety rule.** Viewers keep their master. The new type's playlists are served under the same `/watch/live/{login}/{variant}.m3u8` names. The "closest lower variant" rule above is only a safety net, because variant lists matched in every measurement. The stats panel takes its resolution from the decoded video (`videoWidth`×`videoHeight`), so it always shows what is really playing.
5. **Other qualities.** A switch doesn't reset the other qualities' timelines. Each quality's next fetch, about 1 s later, reads the new master. Numbering is shared by PDT, so a viewer who changes quality right after a switch sees continuous numbers.
6. **Status freshness.** `source` and the switch time go in the existing `/watch/live/{login}/state` response. It is served `no-store` and polled every 2 s, so the label is at most about 2 s late.

## Left to the builder

- **Storage and form:** the exact Setting key name and the form control for the list.
- **Discontinuity:** whether a discontinuity tag is needed at a switch, decided after a browser test.
- **Implementation choices:** how the tooltip is built (component or directive), and the indicator's styling.
- **Measurement:** frame rate measured or taken from the level. Latency computed from PDT, or hls.js's own figure.
- **Plan:** how the work is split into tasks.
