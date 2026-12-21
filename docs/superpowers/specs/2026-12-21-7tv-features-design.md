# 7TV features: design

Date: 2026-12-21. Seven branches, one per pull request, each from `main` after the previous one is merged.

## Intent

The user uses the 7TV extension on Twitch and wants its chat and player settings in StreamRadar. A feasibility pass covered 40 settings from 11 screenshots of the 7TV settings window. 37 are in scope, 3 of them in part. The user confirmed the scope and the five calls listed under "Decisions" on 2026-12-21.

## Background: what exists today

- **Chat is anonymous and read-only.** `ChatRelay` (ReactPHP loop, `ratchet/pawl`) holds one anonymous IRC connection with `twitch.tv/tags twitch.tv/commands` and fans events out through Reverb. `ChatEventMapper` turns IRC lines into events. It keeps `id`, `login`, `name`, `color`, `badges`, `text`, `action`, Twitch `emotes`, `reply` and `ts`, and drops every other tag. `RecentMessages` (robotty) maps backlog lines with the same mapper.
- **Bootstrap.** `GET /chat/{login}/bootstrap` returns `channel_id`, `badges` (`set/version` → relayed URL), `emotes` (name → relayed URL, from FFZ, BTTV and 7TV via `ChatAssets`, cached per provider for 1 h) and `recent`.
- **Rendering.** `ChatPanel.vue` keeps the last 300 items. A `delete` event removes the message, `clear_user` removes all of a user's messages and `clear_all` empties the list. `ChatLine.vue` renders one line; `utils/chat.ts` `tokenize()` splits text into text and emote tokens. `ReplayChatPanel.vue` (VOD chat replay) reuses `ChatLine`.
- **Images** only reach the browser through the signed image relay; allowed hosts are `config('relay.image_hosts')`. The CSP forbids any other origin.
- **Player.** `VideoPlayer.vue`: left click on the surface toggles play; volume and theatre are stored per browser (`player.volume`, `player.theatre`); `VideoStats.vue` computes latency from `hls.playingDate`. `Channel.vue` computes `uptime` from `stream.started_at`. `useTheatre` reads `player.theatre`.
- **Settings.** Account settings are `Setting::ACCOUNT_KEYS`, stored in `UserSetting`, validated by `UpdateSettingsRequest::settingRules()`, exported and imported with the account.
- **No front-end test runner.** Checks are `npm run typecheck` and `npm run build`. Node 22.23 strips TypeScript types natively.

## Decisions

1. **Skip Content Warnings is dropped.** StreamRadar never shows the mature-audience dialog.
2. **Auto theatre mode becomes an "Always open in theatre mode" switch.** When on, every channel page opens in theatre mode; when off, today's remembered state applies.
3. **7TV badges, paints and avatars are built last**, after a spike that proves where the data comes from.
4. **The mod log is built without moderator names.** Anonymous chat does not carry them.
5. **The user card is information only.** No moderation buttons.

## Architecture

### Preferences

All new options live in two account settings, `chat_prefs` and `player_prefs`. Each holds one JSON object. Two keys instead of forty keep export, import and validation in one place.

- `App\Support\Preferences` owns the schema: the defaults, `normalise()` (drops unknown keys, coerces types, clamps ranges, caps list lengths) and `errors()` (field paths such as `chat.phrase_rules.3.pattern`).
- Stored values are merged over the defaults on read, so a new option added later needs no migration.
- `HandleInertiaRequests` shares `prefs: {chat, player}` for signed-in users.
- `PUT /preferences` takes `{chat?: object, player?: object}`, merges each over the stored value, validates, stores, and answers `{chat, player}`. Errors answer 422 with the field paths.
- The Settings page gets two sections, **Chat** and **Player**, which save on change (debounced) through that endpoint. `usePrefs()` holds the values for every page and updates them optimistically.
- **Defaults keep today's look and behaviour.** Options that only add information default on (third-party badges, 7TV cosmetics, user card, shared chat indicator, start time tooltip, latency readout). Everything that hides, moves or restarts something defaults off.

### Chat data the server adds

`ChatEventMapper` passes through, on messages:
- `user_id` (`user-id` tag);
- `source_room_id` (`source-room-id`, only when it differs from `room-id`);
- `gifs` (from the `gifs` tag: `<start>-<end>|<gifID>|<gifURL>`, code-point positions like emotes);
- `extra_badges`: badges from FFZ and Chatterino, looked up by `user-id` in lists the server caches for 1 h. Later also 7TV badges and a `paint`.

On moderation events:
- `clear_user` gets `duration` (`ban-duration`, null for a ban) and `ts`;
- `delete` gets `login` and `text` (from CLEARMSG's `login` tag and trailing text).

Third-party badges are attached on the server, not sent as lists, because the FFZ supporter list alone holds about 41,000 user ids.

### Emotes

The emote map's values change from a URL to `{u: string, u2: ?string, z?: true, h?: true}`: 1x URL, 2x URL, zero-width, unlisted. 7TV URLs follow the account's `emote_format` (`webp` or `avif`); AVIF falls back to WEBP when the emote's host lists no AVIF file. `ChatLine` renders `srcset` so large scales and high-DPI screens use 2x.

### Tests

PHP changes are tested with Pest as today. Front-end logic that decides something (filters, highlights, timestamps, names, tokenizing) goes into plain TypeScript modules under `resources/js/utils/` and is tested with Node's built-in runner: `npm run test:js` runs `node --test "resources/js/**/*.test.ts"`. Those modules use only `import type` from other files, so Node needs no path aliases. Test files are excluded from `vue-tsc`. CI runs the new script. Components are checked in the browser, as in earlier phases.

## The seven pull requests

| # | Branch | Contents |
|---|---|---|
| 1 | `claude/7tv-chat-appearance` | Preferences foundation, JS test runner, Chat settings section; font size, line spacing, separators, alternating backgrounds, hidden scrollbar, reverse direction, timestamps, /me style, localized names, emote spacing and scale |
| 2 | `claude/7tv-chat-filters` | Phrase hide rules, Drops and Chaos Mod presets, deleted message style, custom highlights |
| 3 | `claude/7tv-player-interactions` | Player settings section; click actions, volume on scroll, start time tooltip, latency readout, auto restart on delay, always open in theatre mode |
| 4 | `claude/7tv-badges-emotes` | FFZ and Chatterino badges, 7TV image format, unlisted emotes, emote effects (zero-width), 2x emotes |
| 5 | `claude/7tv-shared-chat-gifs` | Hide shared chat messages, shared chat indicator, Twitch GIFs |
| 6 | `claude/7tv-user-card` | User card, recent user messages, highlight of the open card's user, mod log |
| 7 | `claude/7tv-cosmetics` | Spike, then 7TV badges, paints, paint shadows, localized name paints, 7TV avatars |

## Non-goals

- Sending chat, and everything that needs it: actions, autoclaim, autocompletion, commands, input, mentions of the signed-in user.
- Moderation actions and moderator names.
- Any Twitch login.
- 7TV's settings pages that were blacked out in the screenshots.
- BTTV zero-width emotes (BTTV marks them by a fixed code list, not by data).

## Risks

- **Twitch GIFs.** The `gifs` tag is new (Twitch docs, July 2026). Its URL host and whether URLs carry a query string are not known yet; PR 5 starts by capturing a real message. Twitch requires the URL to be used unmodified.
- **7TV cosmetics.** Whether 7TV's event API sends cosmetics to an anonymous listener for everyone in a channel, or only for users whose extension reports presence, is not known; PR 7 starts with a spike and has a fallback.
- **User regex.** Phrase and highlight rules may be regular expressions. They run in the user's own browser on every message; a slow pattern only slows that user's chat. Each pattern is limited to 200 characters and compiled once.
