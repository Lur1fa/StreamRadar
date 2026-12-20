# Bug fixes: live playback restarts, and Twitch's new paging limits (short design)

Date: 2026-12-20. Built on branch `claude/cleanup` (not yet merged), so it includes the VOD device-id fix.

## Intent

Two bugs reported on the post-phase-2 version, both reproduced on 2026-12-20:

1. **Live playback restarts.** A live stream restarts every 10–15 s, and starts playing again after the viewer pauses.
2. **"Load more" does nothing.** Browse and category pages are affected.

Fix both before the layout rework. The layout and player polish follow as separate pieces.

## What was found

### Playback restarts

- **Cause.** The server renumbers each quality's live playlist from 0, starting when that quality is first requested (`LiveTimeline`, a per-variant timeline). 1080p might be at segment 117 while 160p is at 3. When hls.js switches quality (ABR), its position no longer matches. It runs out of buffered video and stalls (`bufferStalledError` at the end of the buffer), and then StreamRadar's player rebuilds the stream.
- **Paused video starts playing.** The rebuild path calls `play()` unconditionally (`VideoPlayer.vue` `start()` → `MANIFEST_PARSED` → `play()`). So a paused video starts playing again.
- **Reproduction.** On a live channel, the `<video>` was emptied at about 10 s of playback and again every ~15 s after. It played again after `pause()`.

### Twitch's new limits

**Refused without a client-integrity token:**
- Every request with a cursor (`after:` or a search cursor). This covers:
  - `games` (Browse);
  - `game.streams` (category pages and the sync);
  - `user.videos` and `user.clips` (channel tabs);
  - `searchStreams`;
  - `streams`.
- `searchFor` (channel and category search), even without a cursor.

**Still works anonymously:**
- First pages, up to `first: 100`. Measured: `games`, `game.streams` (also with a language filter), `searchUsers`, `searchCategories`, `searchStreams`, `user.videos`, `user.clips` and `game.clips` each returned 100.
- Top-level `streams`, but only up to `first: 30`.
- Chat replay `comments(contentOffsetSeconds:)` works.

**What the app does now:**
- **Silent truncation.** A refused page arrives as data with a null field, so the app gets an empty page. "Load more" adds nothing. Background scanning stops after the first 100 streams per tracked category (before: up to 500).
- **Search.** It fails on channels and categories.

## Goals

- **Live playback.** Live streams play continuously across quality switches. A paused video stays paused through any rebuild.
- **Load more.** Every "Load more" works up to what Twitch still serves (100 items per list). The button disappears at the end, without an error.
- **Search** works again, for channels, categories and live streams.
- **Background scanning** covers as much as Twitch allows: per language when a tracked category filters by language.
- **Refusals are visible.** A refused query is recognised as "not available" instead of looking like an empty result. Where a page can't be fetched it stays quiet, not "Twitch is not answering". It never counts toward the circuit breaker.

## Non-goals

- Getting past the 100-item cap. That would need Twitch's client-integrity token: a real browser session and a second service, which are anti-goals of the main design.
- The layout rework, navigation, channel tabs, wording, tooltips, keybinds, stats panel and ad handling. Those come in the next pieces.

## Approaches considered

- **Playback.**
  - (a) Number segments identically across all qualities. Twitch's own media sequence is shared by all variants of a channel; ad removal must remove the same span in every variant. *(Chosen: fixes the cause.)*
  - (b) Make the player ignore stalls or rely on hls.js PDT alignment. *(Rejected: hides the cause, and hls.js aligns live levels by sequence number first.)*
  - (c) Disable ABR and pin one quality. *(Rejected: worse for viewers.)*
- **Paging.**
  - (a) Fetch one page of 100 and reveal it 30 at a time with "Load more". Cache the 100, keyed without a cursor. *(Chosen: keeps the existing UI and limits Twitch calls.)*
  - (b) Show 100 at once and drop "Load more". *(Rejected: heavy pages of images.)*
  - (c) Scrape twitch.tv for integrity tokens. *(Rejected: anti-goal.)*
- **Search.**
  - (a) Rebuild on `searchUsers` (channels), `searchCategories` and `searchStreams`, each with a first page of up to 100, revealed in steps. *(Chosen.)*
  - (b) Keep `searchFor` and show an error. *(Rejected: search would stay broken.)*

## Design

### Live playlist numbering

- **Same sequence everywhere.** A segment gets the same media sequence number in every quality of a channel, whenever each quality was first requested.
- **Gapless numbering.** Numbers stay gapless within a playlist, because ad removal still holds the timeline. The ad state is already per channel.
- **Mechanism.** Left to the builder. A suggestion: derive our numbers from Twitch's media sequence, which variants share, minus a per-channel count of removed ad segments.
- **Tests.** Two variants created at different times must give the same sequence number for the same upstream chunk (PDT). An ad break removed in both must keep them aligned.

### Player

- **Rebuilds preserve pause state.** A rebuild, an error recovery or an "ended" probe restores the playing/paused state the viewer had. Only the first start autoplays.
- **Paused viewers aren't disturbed.** While paused, a stall must not trigger a rebuild.

### Paged lists

- **Lists affected.** Browse (`topCategories`), category streams, category clips, channel videos and clips, and search results.
- **What changes.** Each now fetches one page of up to 100 from Twitch (cached as before, without a cursor). The server pages through that cached list in steps of 30, using an opaque cursor that is an offset (signed or validated, numeric, bounded).
- **Blacklist.** The blacklist and dedupe work as today. `FilteredPager` stops when the 100 are exhausted.
- **End of list.** At the end the cursor is null and "Load more" disappears.

### Search

- **Channels:** `searchUsers(userQuery:, first: 100)`. Keep the current result shape (login, display name, avatar, live state if cheap) and the "Go to channel" banner.
- **Categories:** `searchCategories(query:, first: 100)`.
- **Live streams:** `searchStreams(userQuery:, first: 100)`.
- **Paging:** each list is paged in steps as above.

### Background scanning (sync)

- **Category scans.** `getAllStreamsForCategory` makes one request with `first: 100`.
- **Language filters.** When the tracked category has language filters, the scan makes one request per language, with `broadcasterLanguages:[…]`, each up to 100, and merges with dedupe.
- **Bounds.** There is a cap on the number of languages per category per scan (e.g. 10), to bound request volume.
- **No cursor requests.**

### Refusal handling

- `GqlClient` recognises `IntegrityCheckFailed` (`extensions.code`, or the message "failed integrity check"). It surfaces as a distinct exception (e.g. `TwitchIntegrityRequired`) or a null page that callers treat as "no more".
- It does not record a circuit-breaker failure.
- It logs one warning per hour naming the query, so operators see when Twitch moves the line again.

## Constraints

As in the main design:
- No Twitch credentials, no second service.
- Browser contacts only the origin.
- Auth on everything.
- Existing data and tracking keep working.
- Commit trailer rule (Opus only, no session line).
- Tests use captured fixtures: add a fixture for an integrity-refusal response.

## Left to the builder

- **Live numbering:** the exact mechanism.
- **Cursor format:** for the in-memory paging.
- **Caching:** cache keys and lifetimes, keeping existing TTLs.
- **Search results:** how the channel search result maps fields from `searchUsers`.
- **Sync:** the per-language cap value.
- **The player's pause-preservation code.**
