# 7TV Features Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** StreamRadar gets the chat and player options the user relies on in the 7TV extension: 37 settings in seven pull requests.

**Architecture:**
- **Preferences:** two JSON account settings, `chat_prefs` and `player_prefs`, with one PHP schema (`App\Support\Preferences`), a `PUT /preferences` endpoint, an Inertia shared prop and a `usePrefs()` composable. Settings gets **Chat** and **Player** sections that save on change.
- **Server:** `ChatEventMapper` passes through more IRC tags and attaches third-party badges. `ChatAssets` returns richer emote entries. Small JSON endpoints serve shared chat rooms and user cards. PR 7 adds a 7TV cosmetics source to the chat relay worker.
- **Front end:** decisions live in plain TypeScript modules under `resources/js/utils/` with Node tests. Components apply them.

**Tech Stack:** Laravel 13, Inertia 3, Vue 3 + TypeScript, Tailwind 4, Pest 4, hls.js 1.7, ReactPHP + `ratchet/pawl` (chat relay), Node 22 test runner.

**Spec:** `docs/superpowers/specs/2026-12-21-7tv-features-design.md`. Read it with this plan; its "Decisions" are binding.

## Global Constraints

- **Dependencies and network:** no new runtime or dev dependencies. The browser contacts only the StreamRadar origin. New image hosts go only into `config/relay.php` `image_hosts`: `fourtf.com` (PR 4) and the GIF host found in PR 5.
- **Checks:** `php artisan test --compact`, `vendor/bin/pint --test`, `npm run typecheck` (0 errors), `npm run test:js` (from PR 1 on) and `npm run build` stay green.
- **Tests:** never call Twitch, FFZ, Chatterino, robotty or 7TV. Fake with `Http::fake` and fixtures under `tests/Fixtures/chat` and `tests/Fixtures/7tv`.
- **Defaults keep today's behaviour.** Options that only add information default on; options that hide, move or restart something default off. The defaults are the ones in each task's schema table.
- **Preference limits:** every list holds at most 100 entries; a pattern is 1–200 characters; a color is `#rrggbb` or `#rrggbbaa`; a stored preference value is at most 128 KB of JSON. Out-of-range numbers are clamped, unknown enum values fall back to the default, unknown keys are dropped.
- **JS test modules** (`resources/js/utils/*.ts` with a `*.test.ts` next to them) use only `import type` from other files.
- **Accessibility:** 4.5:1 text contrast in both themes, visible focus, every control labelled.
- **Commits and PRs carry no attribution:** no Co-Authored-By or Claude-Session trailer in commits, and no "Requested by", project thread or session link lines in PR descriptions.
- **Pull requests:** one per part, on the branch named in the spec. List deferred items in the PR description. Ask the user before pushing or merging.

## Review Focus

1. **Bad stored or imported preferences.** A `chat_prefs` value that is not JSON, holds a string where a list belongs, or comes from an older version is normalised on read and never causes a 500. Test: Task 1.1.
2. **An invalid regex rule.** A rule like `(` is skipped while every other rule still applies, and Settings shows the error on that rule. Test: Task 2.1.
3. **Auto restart at the wrong moment.** The player never restarts while paused, during an ad-break freeze, on a VOD, or more than once a minute. Test: Task 3.3.
4. **A third-party source is down.** FFZ, Chatterino or 7TV failing leaves chat working, only without their badges or emotes, and is retried after 5 minutes. Test: Tasks 4.1 and 7.2.
5. **Memory over a long session.** Kept deleted messages still count toward the 300-line limit, and the per-user history stays bounded (500 users × 50 messages, 100 mod log entries). Test: Tasks 2.3 and 6.2.

---

## Part 1: Chat appearance (`claude/7tv-chat-appearance`)

### Task 1.1: Preferences schema, endpoint and shared prop

**Files:**
- Create: `app/Support/Preferences.php`, `app/Http/Controllers/PreferencesController.php`
- Modify: `app/Models/Setting.php` (`chat_prefs`, `player_prefs` in `ACCOUNT_KEYS`; defaults `'{}'`), `app/Http/Requests/UpdateSettingsRequest.php` (both keys: `nullable`, `json`, `max:131072`; a closure that fails with the first `Preferences::errors()` entry), `app/Http/Middleware/HandleInertiaRequests.php` (`prefs` for signed-in users), `routes/web.php` (`PUT /preferences`, name `preferences.update`, in the signed-in group)
- Test: `tests/Unit/Support/PreferencesTest.php`, `tests/Feature/Controllers/PreferencesControllerTest.php`

**Interfaces:**
- Produces, in `App\Support\Preferences`:
  - `const KINDS = ['chat', 'player']`
  - `static defaults(string $kind): array`
  - `static normalise(string $kind, mixed $value): array`: accepts an array or a JSON string; returns the defaults merged with the cleaned values.
  - `static errors(string $kind, array $value): array<string, string>`: field path (`chat.phrase_rules.3.pattern`) → message. Empty when valid.
  - `static forUser(User $user): array{chat: array, player: array}`
  - `static save(User $user, string $kind, array $patch): array`: merges the patch over the stored value, validates, stores the normalised value, returns it. Throws `ValidationException` with the field paths.
- The schema is data: one entry per key with its type (`bool`, `int`, `number`, `enum`, `color`, `list`), default, and range, values or item schema. Each later part adds its keys to it.
- `PUT /preferences` body `{chat?: object, player?: object}` → 200 `{chat, player}`; 422 with field paths.
- Shared prop: `prefs: {chat, player}` (lazy closure), absent for guests.
- Part 1 chat keys:

  | Key | Type | Default | Range or values |
  |---|---|---|---|
  | `font_size` | int (px) | 14 | 10–24 |
  | `line_spacing` | enum | `default` | `compact`, `default`, `comfortable` |
  | `separators` | bool | false | |
  | `separator_color` | color | `#80808040` | |
  | `alternating` | bool | false | |
  | `alternating_color` | color | `#80808014` | |
  | `hide_scrollbar` | bool | false | |
  | `reverse` | bool | false | |
  | `timestamps` | enum | `hide` | `hide`, `show` |
  | `timestamp_seconds` | bool | false | |
  | `timestamp_format` | enum | `locale` | `locale`, `12`, `24` |
  | `me_style` | enum | `colored` | `colored` (colored italic, today), `italic`, `plain` |
  | `localized_names` | enum | `display` | `display` (today), `both`, `login` |
  | `emote_spacing` | number (rem) | 0.125 | −0.5–0.5, step 0.125 |
  | `emote_scale` | number | 1 | 0.5–3, step 0.25 |

- [ ] **Step 1: Write failing unit tests** in `PreferencesTest`:
  - `defaults are returned when nothing is stored`
  - `unknown keys are dropped and out-of-range numbers clamped`: `font_size: 99` gives 24; `emote_scale: 0.1` gives 0.5; key `foo` is gone.
  - `an unknown enum value falls back to the default`: `timestamps: 'sometimes'` gives `hide`.
  - `a value that is not JSON gives the defaults`: `normalise('chat', '{oops')`.
  - `a string where a bool belongs is coerced or reset`: `'1'` gives true, `'yes'` gives the default.
  - `errors names the field path`: `separator_color: 'red'` gives key `chat.separator_color`.
- [ ] **Step 2: Run** `php artisan test --compact --filter=PreferencesTest`. Expected: FAIL (class missing).
- [ ] **Step 3: Implement `Preferences`** as in Interfaces.
- [ ] **Step 4: Run** the same filter. Expected: PASS.
- [ ] **Step 5: Write failing feature tests** in `PreferencesControllerTest`:
  - `a user saves a chat preference`: `PUT /preferences {chat: {font_size: 16}}` gives 200 and `chat.font_size === 16`; other keys keep their defaults.
  - `saving merges over what is stored`: save `font_size`, then `reverse`; both stick.
  - `invalid values give 422 with the field path`
  - `guests are redirected to login`
  - `prefs are shared with pages`: `GET /` as a user has `prefs.chat.font_size`.
  - `prefs are exported and imported with the account`: round trip through `/settings/export` and `/settings/import`.
  - `a broken stored value is read as defaults`: write `'not json'` into `UserSetting` directly; `GET /` still answers 200.
- [ ] **Step 6: Implement** the controller, route, shared prop and settings rules.
- [ ] **Step 7: Run** `php artisan test --compact` and `vendor/bin/pint --test`. Expected: green.
- [ ] **Step 8: Commit** "Chat and player preferences: schema, endpoint and shared prop".

### Task 1.2: Node test runner and chat formatting helpers

**Files:**
- Modify: `package.json` (script `"test:js": "node --test \"resources/js/**/*.test.ts\""`), `tsconfig.json` (`"exclude": ["resources/js/**/*.test.ts"]`), `.github/workflows/tests.yml` (a "JS tests" step running `npm run test:js` after typecheck), `resources/js/types/index.ts` (`ChatPrefs`, `PlayerPrefs` interfaces mirroring the schema; `prefs` on the shared page props type)
- Create: `resources/js/utils/chatFormat.ts`, `resources/js/utils/chatFormat.test.ts`

**Interfaces:**
- Produces, in `chatFormat.ts`:
  - `formatTimestamp(ts: number, format: 'locale' | '12' | '24', seconds: boolean, locale?: string): string`: uses `Intl.DateTimeFormat` with `hour12` undefined, true or false.
  - `chatName(name: string, login: string, mode: 'display' | 'both' | 'login'): string`: when `name.toLowerCase() === login`, always `name`; otherwise `display` gives `name`, `both` gives `` `${name} (${login})` ``, `login` gives `login`.

- [ ] **Step 1: Write failing tests** in `chatFormat.test.ts` (`node:test`, `node:assert/strict`), with `ts = Date.UTC(2026, 11, 21, 18, 4, 9)` and `TZ=UTC` set in the test file via `process.env.TZ` before the first format:
  - `24-hour without seconds`: `'18:04'`
  - `12-hour with seconds`: matches `/^6:04:09\s?PM$/` for locale `en-US`
  - `locale format follows the locale`: `de-DE` gives `'18:04'`
  - `a plain name is shown as is in every mode`: `chatName('Viewer_One','viewer_one','both') === 'Viewer_One'`
  - `a localized name follows the mode`: `chatName('日本語','nihongo', …)` gives `'日本語'`, `'日本語 (nihongo)'`, `'nihongo'`.
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL (module missing).
- [ ] **Step 3: Implement** the two functions and the script, exclude and CI step.
- [ ] **Step 4: Run** `npm run test:js` and `npm run typecheck`. Expected: PASS, 0 errors.
- [ ] **Step 5: Commit** "Node test runner and chat timestamp and name helpers".

### Task 1.3: `usePrefs` and the Chat settings section

**Files:**
- Create: `resources/js/composables/usePrefs.ts`, `resources/js/components/settings/ChatSettings.vue`, `resources/js/components/settings/SettingRow.vue` (label, description, control slot)
- Modify: `resources/js/pages/Settings.vue` (render `ChatSettings` as a new "Chat" card after "Filters", for every user)

**Interfaces:**
- Produces: `usePrefs(): { chat: Readonly<Ref<ChatPrefs>>; player: Readonly<Ref<PlayerPrefs>>; save(kind: 'chat' | 'player', patch: Partial<ChatPrefs> | Partial<PlayerPrefs>): void }`. One module-level state, seeded from `page.props.prefs`. `save` applies the patch at once, then sends `PUT /preferences` debounced by 400 ms (`useDebouncedFn`), with the XSRF header as in `ChatPanel.sendPresence`. On 422 it restores the server's last value and exposes `errors: Ref<Record<string, string>>`.
- Settings copy (label, then description):
  - "Font size": "How large chat text is."
  - "Line spacing": "Space between chat lines."
  - "Message separators" / "Separator color": "A thin line between messages."
  - "Alternating backgrounds" / "Background color": "Every other message gets a background, for easier reading."
  - "Hide scrollbar": "Chat still scrolls with the wheel or touch."
  - "Newest messages on top": "Reverses the chat so new messages appear at the top."
  - "Timestamps", "Show seconds", "Time format" (Browser default, 12-hour, 24-hour)
  - "/me messages": Colored italic, Italic, Plain
  - "Localized names": "For names in another script: show the display name, both names, or the login."
  - "Emote spacing", "Emote size"

- [ ] **Step 1: Implement** `usePrefs`, `SettingRow` and `ChatSettings` with range inputs (value shown beside them), selects, checkboxes and `<input type="color">` plus a hex field for colors with alpha.
- [ ] **Step 2: Run** `npm run typecheck` and `npm run build`. Expected: 0 errors, build OK.
- [ ] **Step 3: Browser check:** change each option, reload, the value is kept; an invalid hex shows the server's message under the field; a second browser signed in to the same account shows the same values.
- [ ] **Step 4: Commit** "Chat section in Settings".

### Task 1.4: Apply the appearance options to chat

**Files:**
- Modify: `resources/js/components/ChatPanel.vue`, `resources/js/components/ReplayChatPanel.vue`, `resources/js/components/ChatLine.vue`, `resources/css/app.css` (a `.chat-no-scrollbar` utility)

**Interfaces:**
- Consumes: `usePrefs().chat`, `formatTimestamp`, `chatName` (Tasks 1.2, 1.3).
- Produces: `ChatLine` takes a new optional prop `index: number` (for alternating backgrounds). Both panels set CSS custom properties on their scroller: `--chat-font`, `--chat-sep`, `--chat-alt`, `--emote-gap`, `--emote-h` (28 px × scale).

- [ ] **Step 1: Implement:**
  - font size, line spacing (`compact` py-0 leading-4, `default` today, `comfortable` py-1 leading-6), separators, alternating backgrounds, hidden scrollbar;
  - timestamps before the badges, in a muted color, using `ts` (skipped when `ts` is 0);
  - /me style and localized names in `ChatLine`;
  - emote spacing and height from the custom properties;
  - reverse direction in `ChatPanel`: items render newest first; "pinned" means scrolled to the top; the jump button reads "More messages above" and scrolls to the top. The replay panel follows the same option.
- [ ] **Step 2: Run** `npm run typecheck` and `npm run build`. Expected: green.
- [ ] **Step 3: Browser check** on a busy live channel and on a VOD with replay:
  - every option changes the chat at once, without reloading;
  - with "Newest on top", scrolling down to read older messages stops new ones from moving the view; the button brings you back;
  - default options look exactly like `main` (compare screenshots).
- [ ] **Step 4: Commit** "Chat appearance options". Open PR 1 after asking the user.

---

## Part 2: Filters, deleted messages and highlights (`claude/7tv-chat-filters`)

### Task 2.1: Rule matching

**Files:**
- Create: `resources/js/utils/chatRules.ts`, `resources/js/utils/chatRules.test.ts`
- Modify: `app/Support/Preferences.php` (keys below), `tests/Unit/Support/PreferencesTest.php`

**Interfaces:**
- Schema additions (chat):

  | Key | Type | Default | Items or values |
  |---|---|---|---|
  | `phrase_hiding` | bool | true | |
  | `preset_drops` | bool | false | |
  | `preset_chaos` | bool | false | |
  | `phrase_rules` | list | `[]` | `{pattern, regex: false, case: false, whole_word: true, enabled: true}` |
  | `deleted_style` | enum | `delete` | `delete` (today), `hidden`, `dimmed`, `strikethrough`, `keep` |
  | `highlights` | bool | true | |
  | `highlight_phrases` | list | `[]` | `{pattern, regex, case, whole_word, color}` |
  | `highlight_badges` | list | `[]` | `{badge: 'set/version', color}`; `badge` matches `^[a-z0-9_-]+/[A-Za-z0-9_.-]+$` |
  | `highlight_users` | list | `[]` | `{login, color}`; `login` matches `^[a-z0-9_]{1,25}$`, lower-cased on save |

- Produces, in `chatRules.ts`:
  - `type PhraseRule = {pattern: string; regex: boolean; case: boolean; whole_word: boolean}`
  - `compileRule(rule: PhraseRule): RegExp | null`: null for an invalid regex. Plain patterns are escaped. Whole word wraps the pattern in `(?<![\p{L}\p{N}_])…(?![\p{L}\p{N}_])` with the `u` flag. `i` unless `case`.
  - `ruleError(rule: PhraseRule): string | null`: the `SyntaxError` message, for Settings.
  - `DROPS = /^\s*!(drops?|claim)\s*$/i`, `CHAOS = /^\s*[1-8]\s*$/`
  - `makeHideFilter(prefs: ChatPrefs): (text: string) => boolean`: true when the message must be hidden. Compiles once.
  - `makeHighlighter(prefs: ChatPrefs): (m: {login: string; text: string; badges: {set: string; version: string}[]}) => string | null`: the color of the first matching rule, checking users, then badges, then phrases.

- [ ] **Step 1: Write failing tests** in `chatRules.test.ts`:
  - `a plain pattern matches whole words only by default`: `kampf` hides "kampf jetzt" but not "kampfgeist".
  - `case-sensitive rules respect case`
  - `regex rules match as regex`: `^!\w+$` hides "!bid".
  - `special characters in plain patterns are literal`: `a.b` does not match "axb".
  - `an invalid regex is skipped and the others still apply`: rules `(` and `quest`; "quest" is hidden; `ruleError` of `(` is a non-empty string.
  - `disabled rules and the master switch`: `enabled: false` or `phrase_hiding: false` hides nothing.
  - `presets`: Drops hides "!drops" and " !claim ", not "!drops please"; Chaos hides "7", not "9" or "17".
  - `highlight order is users, badges, phrases`
  - `non-Latin whole words`: `кот` matches "кот спит", not "котенок".
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL.
- [ ] **Step 3: Implement** `chatRules.ts` and the schema additions, with a PHP test `rule lists are capped and validated` (101 rules gives an error on `chat.phrase_rules`; a 201-character pattern gives `chat.phrase_rules.0.pattern`).
- [ ] **Step 4: Run** `npm run test:js` and `php artisan test --compact --filter=PreferencesTest`. Expected: PASS.
- [ ] **Step 5: Commit** "Chat phrase rules, presets and highlight matching".

### Task 2.2: Settings for filters and highlights

**Files:**
- Create: `resources/js/components/settings/RuleList.vue` (one editor for phrase rules and the three highlight lists: pattern or badge or login field, the checkboxes the item has, a color when the item has one, delete button, "Add" button)
- Modify: `resources/js/components/settings/ChatSettings.vue` (sub-headings "Filtering", "Deleted messages", "Highlights"), `resources/js/components/ChatPanel.vue` (writes `sr.chat.badges` after each bootstrap)

**Interfaces:**
- Consumes: `ruleError` (Task 2.1), `usePrefs` (Task 1.3).
- Badge picker: "Add badge" lists the badges of the last chat bootstrap, cached by `ChatPanel` in `sessionStorage` key `sr.chat.badges`; "Add badge manually" takes `set/version`. When nothing is cached, only the manual button is enabled, with the hint "Open a channel's chat to pick from its badges."
- Copy: "Hide phrases": "Hide messages that match your rules or an enabled preset."; "Preset: Drops spam": "Hides messages that are only !drop, !drops or !claim."; "Preset: Chaos Mod": "Hides messages that are only a number from 1 to 8."; "Deleted messages": Remove (default), Replace with "message deleted", Dim, Strike through, Keep as is; "Highlights": "Color messages by phrase, badge or user."

- [ ] **Step 1: Implement** `RuleList` and the sections. An invalid regex shows `ruleError` under its field and is still saved (it is skipped when matching).
- [ ] **Step 2: Run** `npm run typecheck` and `npm run build`. Expected: green.
- [ ] **Step 3: Browser check:** add, edit, disable and delete rules of every kind; reload keeps them; keyboard only works (Tab through a rule, Enter on "Add").
- [ ] **Step 4: Commit** "Filtering and highlight rules in Settings".

### Task 2.3: Apply filters, deleted style and highlights

**Files:**
- Create: `resources/js/utils/chatState.ts`, `resources/js/utils/chatState.test.ts`
- Modify: `resources/js/components/ChatPanel.vue` (use `reduceChat` instead of its inline `apply`), `resources/js/components/ChatLine.vue` (props `deleted?: boolean`, `deletedStyle`, `highlight?: string | null`), `resources/js/components/ReplayChatPanel.vue` (hide filter and highlights)

**Interfaces:**
- Produces, in `chatState.ts`:
  - `type Item = (ChatMessage | ChatNotice) & { deleted?: boolean }`
  - `reduceChat(items: Item[], events: ChatEvent[], opts: {max: number; hide: (text: string) => boolean; deletedStyle: ChatPrefs['deleted_style']}): {items: Item[]; added: boolean}`
  - Rules: hidden messages are never added. With `deletedStyle === 'delete'`, `delete`, `clear_user` and `clear_all` behave as today; otherwise they set `deleted: true` and keep the item. `room_state` events are ignored here (the panel handles them). The list is trimmed to `max` from the oldest end, counting kept deleted items.
- `ChatLine` styles: `hidden` shows "message deleted" in muted italic, and clicking it shows the text; `dimmed` 50% opacity; `strikethrough` line-through; `keep` unchanged. A highlight is a 3 px left border in the color plus the color at 20% alpha as background.

- [ ] **Step 1: Write failing tests** in `chatState.test.ts`:
  - `a hidden message is not added`
  - `delete removes with the delete style and marks otherwise`
  - `clear_user marks only that user's messages, including notice messages`
  - `clear_all marks everything unless the style is delete`
  - `duplicates by id are ignored` (today's behaviour)
  - `the limit counts kept deleted messages`: max 3, add 3, delete 1 with `dimmed`, add 1; 3 items remain and the oldest is gone.
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL.
- [ ] **Step 3: Implement** `chatState.ts` and wire it into both panels and `ChatLine`.
- [ ] **Step 4: Run** `npm run test:js`, `npm run typecheck`, `npm run build`. Expected: green.
- [ ] **Step 5: Browser check** on a channel with active moderation: each deleted style; a highlight rule for your test word; a hide rule; defaults look like `main`.
- [ ] **Step 6: Commit** "Hide rules, deleted message styles and highlights in chat". Open PR 2 after asking the user.

---

## Part 3: Player (`claude/7tv-player-interactions`)

### Task 3.1: Player preferences and settings section

**Files:**
- Modify: `app/Support/Preferences.php`, `tests/Unit/Support/PreferencesTest.php`, `resources/js/types/index.ts`, `resources/js/pages/Settings.vue`
- Create: `resources/js/components/settings/PlayerSettings.vue`

**Interfaces:**
- Schema (player):

  | Key | Type | Default | Range or values |
  |---|---|---|---|
  | `always_theatre` | bool | false | |
  | `latency_readout` | bool | true | |
  | `auto_restart` | bool | false | |
  | `restart_delay` | int (s) | 40 | 10–120, step 5 |
  | `start_time_tooltip` | bool | true | |
  | `click_left` | enum | `play` | `none`, `play`, `mute`, `theatre`, `fullscreen` |
  | `click_middle` | enum | `none` | same |
  | `click_right` | enum | `none` | same |
  | `wheel_volume` | enum | `off` | `off`, `on`, `alt`, `ctrl`, `shift` |
  | `volume_step` | int (%) | 5 | 1–20 |

- Copy: "Always open in theatre mode": "Channel pages open in theatre mode. When off, the last choice is remembered."; "Latency in the controls": "Shows the delay to the broadcaster next to the volume; click it for video stats."; "Restart when behind" / "Allowed delay": "If the stream stays further behind than this, jump to live, and reload it if that does not help."; "Stream start time": "Show when the stream started when hovering the uptime."; "Left click", "Middle click", "Right click": Nothing, Play/pause, Mute/unmute, Theatre mode, Fullscreen; "Volume on scroll": Off, On, With Alt, With Ctrl, With Shift; "Volume step".

- [ ] **Step 1: Write a failing PHP test** `player defaults and ranges` (defaults as in the table; `restart_delay: 5` gives 10; `click_left: 'jump'` gives `play`).
- [ ] **Step 2: Run** `php artisan test --compact --filter=PreferencesTest`. Expected: FAIL.
- [ ] **Step 3: Implement** the schema, the types and `PlayerSettings` (a "Player" card after "Chat").
- [ ] **Step 4: Run** all checks. Expected: green.
- [ ] **Step 5: Commit** "Player section in Settings".

### Task 3.2: Click actions and volume on scroll

**Files:**
- Create: `resources/js/utils/playerInput.ts`, `resources/js/utils/playerInput.test.ts`
- Modify: `resources/js/components/VideoPlayer.vue`

**Interfaces:**
- Produces, in `playerInput.ts`:
  - `type ClickAction = 'none' | 'play' | 'mute' | 'theatre' | 'fullscreen'`
  - `clickAction(button: number, prefs: PlayerPrefs): ClickAction`: 0 left, 1 middle, 2 right.
  - `wheelStep(e: {deltaY: number; altKey: boolean; ctrlKey: boolean; shiftKey: boolean}, mode: PlayerPrefs['wheel_volume'], step: number): number`: the volume change (−1…1); 0 when the mode does not allow it or `deltaY` is 0. Up (`deltaY < 0`) is positive. With `on`, any modifier still counts.
- `VideoPlayer`: the surface handles `click` (left), `auxclick` (middle) and `contextmenu` (right). It calls `preventDefault` only when the action is not `none`, so the browser menu stays by default. `theatre` calls the existing `toggleTheatre`. A non-passive `wheel` listener on the surface calls `changeVolume(wheelStep(...))` and `preventDefault` only when the step is not 0.

- [ ] **Step 1: Write failing tests:** `default clicks keep today's behaviour` (left `play`, middle and right `none`); `wheel needs the chosen modifier` (`alt` mode: no Alt gives 0, Alt gives +0.05 for step 5 on wheel up); `wheel off never changes volume`; `wheel down lowers volume`.
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL.
- [ ] **Step 3: Implement** `playerInput.ts` and wire it in.
- [ ] **Step 4: Run** all JS checks. Expected: green.
- [ ] **Step 5: Browser check:** each click setting; right click with `none` opens the browser menu; scrolling the page over the player with `off` scrolls the page; with `ctrl`, Ctrl+wheel changes volume and does not zoom.
- [ ] **Step 6: Commit** "Player click actions and volume on scroll".

### Task 3.3: Latency readout and restart when behind

**Files:**
- Create: `resources/js/utils/latencyWatch.ts`, `resources/js/utils/latencyWatch.test.ts`, `resources/js/composables/useLatency.ts`
- Modify: `resources/js/components/VideoPlayer.vue`, `resources/js/components/VideoStats.vue` (read latency from `useLatency` instead of computing it)

**Interfaces:**
- Produces:
  - `useLatency(hls: Ref<Hls | null>): Readonly<Ref<number | null>>`: seconds, sampled every 1 s with today's `VideoStats` formula.
  - In `latencyWatch.ts`: `type WatchState = {over: number; lastAction: number | null; jumped: boolean}`; `nextStep(state: WatchState, sample: {latency: number | null; now: number; paused: boolean; live: boolean; adBreak: boolean; delay: number}): {state: WatchState; action: 'none' | 'jump' | 'reload'}`.
  - Rules: `over` counts consecutive samples above `delay`; it resets on any sample at or below, and whenever paused, not live, in an ad break, or latency is null. At 5 consecutive samples: `jump` if `jumped` is false, else `reload`. After an action, `over` resets. `jumped` resets after 30 s at or below the delay. No action within 60 s of the last one.
- `VideoPlayer`: `jump` seeks to `hls.liveSyncPosition`; `reload` calls the existing retry path. The latency readout sits after the volume slider for live streams when `latency_readout` is on: "1.8 s" in `tabular-nums`, a button that toggles the stats panel, with tooltip "Latency to broadcaster".

- [ ] **Step 1: Write failing tests:**
  - `five samples over the delay jump to live`
  - `still behind after a jump reloads`
  - `never acts while paused, on a VOD, in an ad break or without a latency`
  - `at most one action per minute`
  - `a sample under the delay resets the count`
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL.
- [ ] **Step 3: Implement** and wire into the player.
- [ ] **Step 4: Run** all JS checks. Expected: green.
- [ ] **Step 5: Browser check:** set the delay to 10 s, pause for 20 s, resume: the player jumps to live within about 5 s; the readout matches the stats panel; with `auto_restart` off nothing happens.
- [ ] **Step 6: Commit** "Latency readout and restart when behind".

### Task 3.4: Start time tooltip and always open in theatre mode

**Files:**
- Modify: `resources/js/pages/Channel.vue`, `resources/js/composables/useTheatre.ts`

**Interfaces:**
- `useTheatre` gets option `forceOn?: () => boolean`. When it returns true at page start, theatre starts on regardless of `player.theatre`, and toggling still works for that visit without writing `player.theatre`.
- The uptime gets a `PlayerTooltip`-style tooltip "Started at {time}", where time is `formatTimestamp(started_at, prefs.chat.timestamp_format, false)` plus the date when it is not today (`toLocaleDateString` with `day` and `month`).

- [ ] **Step 1: Implement** both.
- [ ] **Step 2: Run** `npm run typecheck` and `npm run build`. Expected: green.
- [ ] **Step 3: Browser check:** with the switch on, every channel opens in theatre and leaving theatre does not change the stored choice; with it off, behaviour is as on `main`. The tooltip shows on hover and keyboard focus.
- [ ] **Step 4: Commit** "Stream start time tooltip and always-theatre switch". Open PR 3 after asking the user.

---

## Part 4: Badges and emote options (`claude/7tv-badges-emotes`)

### Task 4.1: FFZ and Chatterino badges on the server

**Files:**
- Create: `app/Services/Chat/ThirdPartyBadges.php`, `tests/Fixtures/chat/ffz_badges.json`, `tests/Fixtures/chat/chatterino_badges.json` (trimmed real responses, a few users each)
- Modify: `app/Services/Chat/ChatEventMapper.php`, `config/relay.php` (`fourtf.com`), `resources/js/types/index.ts`
- Test: `tests/Unit/Services/Chat/ThirdPartyBadgesTest.php`, `tests/Unit/Services/Chat/ChatEventMapperTest.php`

**Interfaces:**
- Produces:
  - `ThirdPartyBadges::for(string $userId): list<array{key: string, title: string, url: string}>`. Keys are `ffz:{id}` and `chatterino:{index}`; URLs are relayed 2x images (`urls.2` for FFZ, `image2` for Chatterino). Sources: `https://api.frankerfacez.com/v1/badges/ids` and `https://api.chatterino.com/badges`, each cached as a user-id → badges map for 1 h, or empty for 5 min after a failure (same pattern as `ChatAssets::cachedProvider`). Also memoised in the process for the same TTL, since the relay worker is long-lived.
  - Message events gain `user_id: string` (empty when missing) and `extra_badges` (the list above, empty when none).

- [ ] **Step 1: Write failing tests:**
  - `FFZ badges are found by Twitch user id`
  - `Chatterino badges are found by Twitch user id`
  - `a failing provider gives no badges and is retried after five minutes` (`Http::fake` 500, travel 4 min: no new request; travel 6 min: one request)
  - `the mapper adds user_id and extra_badges`
- [ ] **Step 2: Run** `php artisan test --compact --filter='ThirdPartyBadgesTest|ChatEventMapperTest'`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php artisan test --compact` and `vendor/bin/pint --test`. Expected: green.
- [ ] **Step 5: Commit** "FFZ and Chatterino badges in chat events".

### Task 4.2: Richer emote entries

**Files:**
- Modify: `app/Services/Chat/ChatAssets.php`, `app/Http/Controllers/ChatController.php` (`?format=webp|avif`, anything else is `webp`), `tests/Unit/Services/Chat/ChatAssetsTest.php`, `tests/Feature/Controllers/ChatControllerTest.php`, `resources/js/types/index.ts`

**Interfaces:**
- Produces: `ChatAssets::emotes(string $channelId, string $format = 'webp'): array<string, array{u: string, u2: ?string, z?: true, h?: true}>`.
  - 7TV: file chosen from `data.host.files` by `$format` (fall back to `webp`), `1x` and `2x`; `z` when the active emote's `flags & 1` or `data.flags & 256`; `h` when `data.listed === false`. The 7TV cache keys include the format.
  - FFZ: `urls.1`, `urls.2`; `z` when `modifier` is true.
  - BTTV: `/1x` and `/2x`.
- `ChatBootstrap.emotes` type becomes `Record<string, EmoteEntry>`.

- [ ] **Step 1: Write failing tests:** `7tv emotes use the chosen format with a webp fallback`; `7tv zero-width and unlisted flags are kept`; `ffz modifier emotes are zero-width`; `bootstrap passes the format and defaults to webp`.
- [ ] **Step 2: Run** the filtered tests. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php artisan test --compact` and `vendor/bin/pint --test`. Expected: green.
- [ ] **Step 5: Commit** "Emote entries with 2x, zero-width, unlisted and format".

### Task 4.3: Badges and emote options in the browser

**Files:**
- Modify: `resources/js/utils/chat.ts`, `resources/js/utils/chat.test.ts` (create), `resources/js/components/ChatLine.vue`, `resources/js/components/ChatPanel.vue`, `resources/js/components/ReplayChatPanel.vue` (both request `?format=`), `app/Support/Preferences.php`, `resources/js/components/settings/ChatSettings.vue`

**Interfaces:**
- Schema (chat): `emote_format` enum `webp`/`avif`, default `webp`; `unlisted_emotes` enum `show`/`blur`/`hide`, default `show`; `emote_effects` bool true; `badges_ffz` bool true; `badges_chatterino` bool true.
- `tokenize(text, twitchEmotes, thirdParty: Map<string, EmoteEntry>, opts: {effects: boolean; unlisted: 'show' | 'blur' | 'hide'})`: emote tokens become `{kind: 'emote'; name; url; url2: string | null; overlays: {name, url, url2}[]; unlisted: boolean}`. A zero-width emote directly after an emote (whitespace between allowed) joins that emote's `overlays`; with `effects` off, or with no emote before it, it is a normal emote. With `hide`, an unlisted emote is shown as its name as text.
- `ChatLine` renders an emote with `srcset="url 1x, url2 2x"`, overlays stacked in a relative wrapper, `blur-sm` on unlisted emotes in `blur` mode (hover removes it), and `extra_badges` after the Twitch badges, filtered by `badges_ffz` and `badges_chatterino`.
- Copy: "Emote image format": WEBP, AVIF (smaller, newer browsers); "Unlisted 7TV emotes": Show, Blur, Show as text; "Emote effects": "Stack zero-width emotes on the emote before them."; "FrankerFaceZ badges"; "Chatterino badges".

- [ ] **Step 1: Write failing tests** in `chat.test.ts`: `existing tokenize behaviour is kept` (Twitch ranges are clamped, invalid and overlapping ranges are ignored, positions count code points); `a zero-width emote stacks on the previous emote`; `a zero-width emote at the start is a normal emote`; `effects off keeps emotes separate`; `unlisted emotes as text`.
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** all checks. Expected: green.
- [ ] **Step 5: Browser check** on a channel with 7TV zero-width emotes (for example a channel using `RainTime` or `SteerR`): stacking, AVIF in the network panel, FFZ and Chatterino badges appear and switch off.
- [ ] **Step 6: Commit** "Third-party badges and emote options in chat". Open PR 4 after asking the user.

---

## Part 5: Shared chat and Twitch GIFs (`claude/7tv-shared-chat-gifs`)

### Task 5.1: Find out what a GIF message looks like

**Files:**
- Create: `tests/Fixtures/chat/gif_lines.txt` (one or more real PRIVMSG lines with a `gifs` tag, scrubbed with `FixtureScrubber`)
- Modify: `docs/superpowers/specs/2026-12-21-7tv-features-design.md` (record the findings under Risks)

- [ ] **Step 1: Capture.** Read recent messages for a few large channels through `RecentMessages` (or `php artisan tinker`) until a line with `gifs=` appears. Record: the URL host, whether URLs have a query string, whether the message text holds a placeholder at the GIF's position, and how several GIFs are separated.
- [ ] **Step 2: Decide.** If the host is not in `image_hosts`, Task 5.2 adds it. If URLs carry a query string, check that `ImageRelay::url` and `resolve` keep it byte for byte; if not, Task 5.2 fixes that with a test. If no GIF line is found within 30 minutes, ship Part 5 without GIFs and list them as deferred in the PR.
- [ ] **Step 3: Commit** "Twitch GIF message fixture and findings".

### Task 5.2: Shared chat and GIF data on the server

**Files:**
- Modify: `app/Services/Chat/ChatEventMapper.php`, `config/relay.php` (GIF host if needed), `app/Http/Controllers/ChatController.php` (`rooms`), `routes/web.php` (`GET /chat/rooms`, in the `throttle:chat` group), `resources/js/types/index.ts`
- Test: `tests/Unit/Services/Chat/ChatEventMapperTest.php`, `tests/Feature/Controllers/ChatControllerTest.php`

**Interfaces:**
- Message events gain `source_room_id: string | null` (only when `source-room-id` is present and differs from `room-id`) and `gifs: list<{start: int, end: int, id: string, url: ?string}>` (relayed URL; null when the host is not allowed).
- `GET /chat/rooms?ids=1,2` (at most 20 numeric ids) → `{ "<id>": {login, display_name, avatar: ?string} }` from `getUsersByIds`, each id cached 1 h; unknown ids are left out.

- [ ] **Step 1: Write failing tests:** `shared chat messages carry the source room`; `messages from the own room carry none`; `gifs are parsed with code-point positions` (from the fixture); `a malformed gifs tag is ignored`; `rooms returns relayed avatars and caches them`; `rooms rejects more than 20 ids`.
- [ ] **Step 2: Run** the filtered tests. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php artisan test --compact` and `vendor/bin/pint --test`. Expected: green.
- [ ] **Step 5: Commit** "Shared chat source and Twitch GIFs in chat events".

### Task 5.3: Shared chat and GIFs in the browser

**Files:**
- Modify: `resources/js/utils/chat.ts`, `resources/js/utils/chat.test.ts`, `resources/js/utils/chatState.ts`, `resources/js/utils/chatState.test.ts`, `resources/js/components/ChatLine.vue`, `resources/js/components/ChatPanel.vue`, `app/Support/Preferences.php`, `resources/js/components/settings/ChatSettings.vue`

**Interfaces:**
- Schema (chat): `hide_shared` bool false; `shared_indicator` bool true; `gif_mode` enum `emote`/`full`/`hidden`, default `emote`.
- `tokenize` takes `gifs` as a second kind of range (same clamping rules as Twitch emotes) and yields `{kind: 'gif'; url; name}`. With `hidden`, the range is kept as its text.
- `reduceChat` opts gain `hideShared: boolean; channelId: string`; a message whose `source_room_id` is set and differs from `channelId` is not added when `hideShared`.
- `ChatPanel` fetches `/chat/rooms` for unknown source ids (batched, at most once per id per page) and passes the avatar to `ChatLine`, which shows it as a 16 px round image before the badges with the channel's name as `title`.
- GIF sizes: `emote` uses the emote height; `full` shows the GIF on its own line, at most 100% wide and 160 px high.
- Copy: "Hide shared chat messages": "Hide messages that come from other channels during a Shared Chat."; "Shared chat indicator": "Show the source channel's avatar on those messages."; "Twitch GIFs": Emote-sized, Full size, Hidden.

- [ ] **Step 1: Write failing tests:** `gif ranges become gif tokens`; `gifs hidden keep their text`; `shared messages are hidden only when asked`.
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** all checks. Expected: green.
- [ ] **Step 5: Browser check** on a channel in a Shared Chat session (Twitch shows them on the front page during events) and, if Task 5.1 found one, a channel where GIFs are sent.
- [ ] **Step 6: Commit** "Shared chat options and Twitch GIFs in chat". Open PR 5 after asking the user.

---

## Part 6: User card and mod log (`claude/7tv-user-card`)

### Task 6.1: Moderation details and user lookup on the server

**Files:**
- Modify: `app/Services/Chat/ChatEventMapper.php`, `app/Services/Twitch/GqlQueries.php` (`USER_CARD = 'query($login: String!) { user(login: $login) { id login displayName profileImageURL(width: 150) createdAt } }'`), `app/Services/Twitch/TwitchGqlService.php` (`userCard(string $login): ?array`), `app/Http/Controllers/ChatController.php` (`user`), `routes/web.php` (`GET /chat/user/{login}`, `throttle:chat`), `resources/js/types/index.ts`
- Test: `tests/Unit/Services/Chat/ChatEventMapperTest.php`, `tests/Feature/Controllers/ChatControllerTest.php`

**Interfaces:**
- `clear_user` gains `duration: int | null` (`ban-duration`; null means a ban) and `ts: int`. `delete` gains `login: string` and `text: string`.
- `GET /chat/user/{login}` → `{id, login, display_name, avatar: ?string, created_at: ?string}`, cached 10 min; 404 for an unknown login; 503 when Twitch is unavailable.

- [ ] **Step 1: Write failing tests:** `a timeout carries its duration`; `a ban has a null duration`; `a single deletion carries login and text`; `the user card returns a relayed avatar and the creation date`; `an unknown user gives 404`.
- [ ] **Step 2: Run** the filtered tests. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php artisan test --compact` and `vendor/bin/pint --test`. Expected: green.
- [ ] **Step 5: Commit** "Moderation details and user card lookup".

### Task 6.2: Per-user history and mod log store

**Files:**
- Create: `resources/js/utils/userHistory.ts`, `resources/js/utils/userHistory.test.ts`

**Interfaces:**
- Produces: `class ChatHistory { constructor(limits?: {users: number; perUser: number; log: number}); add(e: ChatEvent): void; messages(login: string): ChatMessage[]; actions(login: string): ModEntry[]; log(): ModEntry[] }` with defaults 500 users (least recently active dropped first), 50 messages per user, 100 log entries (newest first).
- `type ModEntry = {kind: 'timeout' | 'ban' | 'delete' | 'clear' | 'mod_message'; login: string | null; duration: number | null; text: string | null; ts: number}`. Messages from users with a `moderator` or `broadcaster` badge add a `mod_message` entry.

- [ ] **Step 1: Write failing tests:** `messages are kept per user up to the limit`; `the least recently active user is dropped first`; `timeouts, bans and deletions are logged newest first`; `moderator messages are logged`; `the log keeps 100 entries`.
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `npm run test:js`. Expected: PASS.
- [ ] **Step 5: Commit** "Chat history per user and mod log store".

### Task 6.3: User card, card highlight and mod log panel

**Files:**
- Create: `resources/js/components/UserCard.vue`, `resources/js/components/ModLogPanel.vue`
- Modify: `resources/js/components/ChatPanel.vue`, `resources/js/components/ChatLine.vue` (the name is a button that emits `open-user`), `app/Support/Preferences.php`, `resources/js/components/settings/ChatSettings.vue`

**Interfaces:**
- Schema (chat): `user_card` bool true; `store_user_messages` bool true; `highlight_card_user` bool false; `mod_log` bool false.
- `ChatPanel` keeps one `ChatHistory` (fed only when `store_user_messages` or `mod_log` is on). With `user_card` on, clicking a name opens `UserCard` anchored to the chat column: avatar, display name and login, account age ("Account created 3 Mar 2019"), the badges from the clicked message, "Messages this session" (newest first) and "Timeouts and deletions this session". Esc and the close button close it; focus returns to the name. With `highlight_card_user` on, that user's lines get the highlight style while the card is open.
- With `mod_log` on, a shield button in the chat header (`actions` slot) toggles `ModLogPanel`, a list over the chat: "{login} timed out for 10m", "{login} banned", "Message from {login} deleted: {text}", "Chat cleared", "{login} (mod): {text}", each with its time.
- Copy: "User card": "Click a name to see the user's details and their messages in this session."; "Remember user messages": "Keep recent messages per user in this tab for the user card."; "Highlight the open card's user"; "Mod log": "A panel with recent timeouts, bans, deletions and moderator messages. Moderator names are not available."

- [ ] **Step 1: Implement.**
- [ ] **Step 2: Run** `npm run typecheck` and `npm run build`. Expected: green.
- [ ] **Step 3: Browser check** on a moderated busy channel: open cards by mouse and keyboard; the card shows timeouts seen this session; the mod log fills; with every option off the chat behaves as on `main`.
- [ ] **Step 4: Commit** "User card and mod log". Open PR 6 after asking the user.

---

## Part 7: 7TV cosmetics (`claude/7tv-cosmetics`)

### Task 7.1: Spike: where cosmetics come from

**Files:**
- Create: `tests/Fixtures/7tv/` (captured payloads, trimmed), a throwaway script outside the repo
- Modify: `docs/superpowers/specs/2026-12-21-7tv-features-design.md` (a "Cosmetics spike" section with the findings and the chosen source)

- [ ] **Step 1: Event API.** Connect to `wss://events.7tv.io/v3`, subscribe (`op` 35) to `entitlement.*` and `cosmetic.*` with condition `{ctx: 'channel', platform: 'TWITCH', id: <channel id>}` for two busy channels for 10 minutes, without sending presence. Record: whether entitlements arrive for chatters, how paints and badges are described (`cosmetic.create`), and the message rate.
- [ ] **Step 2: Lookup fallback.** For 20 chatter ids, call `https://7tv.io/v3/users/twitch/{id}` and note `style.paint_id`, `style.badge_id` and `avatar_url`. Find how a paint id resolves to its definition.
- [ ] **Step 3: Choose.** The event API if Step 1 delivers entitlements for most 7TV users seen in chat. Otherwise per-user lookups: at most 30 new lookups per minute per channel, cached 1 h, with no lookup for users seen before. Write the choice, payload shapes and limits into the spec.
- [ ] **Step 4: Commit** "7TV cosmetics spike findings". Tasks 7.2 and 7.3 follow the shapes recorded here.

### Task 7.2: Cosmetics on the server

**Files:**
- Create: `app/Services/Chat/SevenTvCosmetics.php`
- Modify: `app/Console/Commands/ChatRelayCommand.php` (start the source on the same loop when the event API was chosen; subscribe and unsubscribe with each joined channel), `app/Services/Chat/ChatEventMapper.php`, `app/Http/Controllers/ChatController.php` (bootstrap `paints`), `resources/js/types/index.ts`
- Test: `tests/Unit/Services/Chat/SevenTvCosmeticsTest.php`, `tests/Unit/Services/Chat/ChatEventMapperTest.php`

**Interfaces:**
- Produces:
  - `SevenTvCosmetics::forUser(string $twitchUserId): array{badge: ?array{key: string, title: string, url: string}, paint: ?string}`: from the cache (`7tv:user:{id}`, 1 h).
  - `SevenTvCosmetics::paints(): array<string, Paint>`: every paint definition seen, cached 24 h. `Paint` is `{function: 'LINEAR_GRADIENT' | 'RADIAL_GRADIENT' | 'URL', angle: int, repeat: bool, stops: list<{at: float, color: string}>, image: ?string, shadows: list<{x: float, y: float, radius: float, color: string}>}` with colors as `#rrggbbaa` and `image` relayed.
  - Message events: the 7TV badge joins `extra_badges` with key `7tv:{id}`; a `paint: ?string` field is added.
  - Bootstrap gains `paints`.
  - The browser filters `7tv:` badges with `badges_7tv`, like `ffz:` and `chatterino:` in Task 4.3.
- A failing or closed 7TV connection reconnects with backoff (1, 2, 4 … 60 s) and never stops chat.

- [ ] **Step 1: Write failing tests** from the Task 7.1 fixtures: `an entitlement gives the user a badge and a paint`; `paint definitions are converted with colors as hex`; `a 7TV outage leaves chat events unchanged`; `the mapper attaches the 7TV badge and paint`.
- [ ] **Step 2: Run** the filtered tests. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `php artisan test --compact` and `vendor/bin/pint --test`. Expected: green.
- [ ] **Step 5: Commit** "7TV badges and paints in chat events".

### Task 7.3: Paints, 7TV badges and avatars in the browser

**Files:**
- Create: `resources/js/utils/paint.ts`, `resources/js/utils/paint.test.ts`
- Modify: `resources/js/components/ChatLine.vue`, `resources/js/components/ChatPanel.vue`, `resources/js/components/UserCard.vue`, `resources/js/pages/Channel.vue` (7TV avatar in the header), `app/Http/Controllers/ChatController.php` (`user` adds `avatar_7tv` from the Task 7.1 source), `app/Support/Preferences.php`, `resources/js/components/settings/ChatSettings.vue`

**Interfaces:**
- Schema (chat): `badges_7tv` bool true; `paints` bool true; `paint_name` enum `localized`/`login`, default `localized` (which part of "名前 (login)" is painted when both are shown); `paint_shadows` enum `all`/`one`/`none`, default `all`; `avatars_7tv` bool true.
- Produces: `paintStyle(paint: Paint, shadows: 'all' | 'one' | 'none'): Record<string, string>`: `background-image` (a CSS gradient or `url()`), `background-size`, `background-clip: text`, `-webkit-background-clip: text`, `color: transparent`, and `filter` with one `drop-shadow()` per shadow kept.
- The channel header and the user card show the 7TV avatar instead of the Twitch one when `avatars_7tv` is on and one exists.
- Copy: "7TV badges"; "Name paints": "Show 7TV name paints."; "Paint on localized names": Localized name, Login; "Paint shadows": All, First only, None; "7TV avatars": "Show animated 7TV avatars on channel pages and user cards."

- [ ] **Step 1: Write failing tests:** `a linear gradient paint`; `a radial gradient paint`; `an image paint`; `shadows all, one and none`; `repeating gradients`.
- [ ] **Step 2: Run** `npm run test:js`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** all checks. Expected: green.
- [ ] **Step 5: Browser check** on a channel with many 7TV users: painted names stay readable in both themes; turning paints off shows Twitch colors; scrolling stays smooth with all shadows (check the Performance panel for long frames).
- [ ] **Step 6: Commit** "7TV paints, badges and avatars". Open PR 7 after asking the user.
