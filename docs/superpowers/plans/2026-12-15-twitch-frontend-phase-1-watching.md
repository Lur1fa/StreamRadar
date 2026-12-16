# Twitch Frontend, Phase 1 (Watching) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace StreamRadar's credentialed Helix client with Twitch's anonymous web GraphQL API, and let signed-in users watch live channels with chat inside StreamRadar while every video chunk, playlist, image and chat message passes through the StreamRadar server.

**Architecture:** Laravel (PHP) talks to `gql.twitch.tv`, fetches playback tokens, and rewrites HLS playlists (ad chunks removed, chunk URLs signed). nginx streams signed video chunks and images from Twitch (PHP is not in the byte path). Chat comes from one anonymous IRC WebSocket held by a long-running `chat:relay` artisan process and reaches browsers through Laravel Reverb.

**Tech Stack:** PHP 8.3+, Laravel 13, Pest 4, Inertia 3 + Vue 3 + TypeScript, Tailwind 4, nginx (Debian package) with `secure_link`, Laravel Reverb, ratchet/pawl, hls.js, laravel-echo + pusher-js, Docker (single container, supervisord).

**Spec:** `docs/superpowers/specs/2026-12-15-twitch-frontend-design.md`. Read sections 5, 6 and 9 before starting any task. Phases 2 (browsing) and 3 (past broadcasts, clips) get their own plans after this one ships.

## Global Constraints

- The browser contacts nothing but the StreamRadar origin: no Twitch, CDN, emote-service, font or flag host, ever.
- No Twitch credentials. GraphQL `Client-Id` default `kimne78kx3ncx6brgo4mv6wki5h1ko`; playback persisted-query hash default `ed230aa1e33e07eebb8928504583da78a5173989fadfb1ac94be06a04f3cdbe9`; both admin-overridable.
- Requests to Twitch and third parties send no client headers (no cookies, `X-Forwarded-For`, `Referer`, `Accept-Language`) and the fixed `User-Agent` in `config('relay.user_agent')`.
- The database keeps Twitch IDs and Twitch CDN URLs exactly as today. Relay URLs are produced only when data is output to a browser. Exports keep raw Twitch URLs.
- Every new page and endpoint is behind the `auth` middleware. nginx relay locations are protected by signatures instead.
- One container, one exposed port. No new required environment variable: the relay secret and the Reverb credentials are derived from `APP_KEY`.
- Ad detection fails open: an unrecognised playlist plays with ads rather than breaking.
- Chat is read-only. Chat text and stream titles are rendered with text interpolation, never `v-html`.
- Follow existing conventions: services in `app/Services`, Pest tests in `tests/Unit` and `tests/Feature`, `vendor/bin/pint` formatting, Inertia pages in `resources/js/pages`, Tailwind classes with `dark:` variants and Lucide icons.

## Review Focus

1. **Channel offline when opened or going offline mid-watch.** Expect an offline state, never an endless retry loop. Pinned in Task 10 (`master returns 404 when the channel is offline`, `variant ends with ENDLIST when the channel goes offline`) and Task 11 (offline props).
2. **A pre-roll ad when the first viewer opens a channel.** The upstream window is all ads, so the timeline is empty. Expect "Ad break" and playback starting once live chunks arrive. Pinned in Task 9 (`all-ads first ingest renders an empty playlist and an ad break`) and the player retry rule in Task 11.
3. **Playback token expiry during a long watch** (tokens last about 20 minutes). Expect a seamless refresh. Pinned in Task 10 (`variant refreshes the master once when the upstream playlist is rejected`).
4. **Two people, or two tabs, watching one channel.** Expect the same sequence numbers and per-session signatures. Pinned in Task 9 (`renders the same sequence numbers for different signers`) and Task 10 (`two sessions share one timeline but get different signatures`).
5. **Emoji and other multi-byte text before an emote in chat.** Emote positions are code-point indices. Pinned in Task 12 (`emote positions count code points`).

---

## File Structure

| Path | Responsibility |
|---|---|
| `config/relay.php` | Relay secret, user agent, host allowlists, cookie name, TTLs, PHP-fallback switch |
| `app/Support/DerivedSecret.php` | Secrets derived from `APP_KEY` (relay, Reverb) |
| `app/Services/Twitch/GqlClient.php` | The only HTTP client for `gql.twitch.tv`; circuit breaker; persisted queries |
| `app/Services/Twitch/GqlQueries.php` | Every GraphQL query text |
| `app/Services/Twitch/TwitchUnavailable.php` | Exception for any Twitch failure |
| `app/Services/Twitch/TwitchGqlService.php` | Domain methods (replaces `TwitchApiService`) |
| `app/Services/Twitch/StreamMapper.php` | GraphQL stream node → Helix-shaped array |
| `app/Services/Twitch/TwitchHealthCheck.php` | Live end-to-end check (Settings Test button, `twitch:check`) |
| `app/Console/Commands/CaptureTwitchFixturesCommand.php`, `app/Support/FixtureScrubber.php` | Recording test fixtures from real Twitch |
| `app/Services/Relay/{RelaySigner,ImageRelay,VideoRelay,RelaySession}.php` | Signed relay URLs and the per-session relay cookie |
| `app/Http/Controllers/RelayController.php` | PHP fallback for `/relay/*` in local development only |
| `app/Models/Concerns/RelaysImages.php` | Models output relayed image URLs |
| `app/Console/Commands/RenderNginxConfigCommand.php`, `docker/nginx.conf.template` | nginx site config with secret and resolver |
| `app/Services/Watch/{MediaPlaylist,MasterPlaylist,Segment,DateRange,Variant,AdDetector,LiveTimeline}.php` | HLS parsing, ad detection, renumbered live timeline |
| `app/Services/Watch/{PlaybackService,LivePlaylistService,ChannelOffline,PlaybackForbidden}.php` | Token, usher, per-variant playlists |
| `app/Http/Controllers/{WatchController,ChannelController,ChatController}.php` | Watch endpoints, channel page, chat bootstrap and presence |
| `app/Services/Chat/{IrcMessage,ChatEventMapper,ChatAssets,RecentMessages,ChatDemand,ChatRelay}.php` | Chat parsing, emotes and badges, demand, relay core |
| `app/Events/ChatEvents.php`, `app/Console/Commands/ChatRelayCommand.php`, `routes/channels.php` | Broadcasting to browsers |
| `app/Http/Middleware/ContentSecurityPolicy.php` | CSP header |
| `resources/js/pages/Channel.vue`, `resources/js/components/{VideoPlayer,ChatPanel,ChatLine}.vue`, `resources/js/echo.ts`, `resources/js/utils/chat.ts` | Channel page UI |

---

### Task 1: GraphQL transport and relay configuration

**Files:**
- Create: `config/relay.php`, `app/Support/DerivedSecret.php`, `app/Services/Twitch/GqlClient.php`, `app/Services/Twitch/GqlQueries.php`, `app/Services/Twitch/TwitchUnavailable.php`
- Test: `tests/Unit/Support/DerivedSecretTest.php`, `tests/Unit/Services/Twitch/GqlClientTest.php`

**Interfaces:**
- Produces:
  - `DerivedSecret::fromAppKey(string $purpose, int $length = 64): string`: lowercase hex `hash_hmac('sha256', $purpose, (string) env('APP_KEY'))` cut to `$length`. It reads `env()` so config files can call it.
  - `config/relay.php` keys:
    - `secret` = `DerivedSecret::fromAppKey('streamradar-relay')`
    - `user_agent` = `'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'`
    - `image_hosts` = `['static-cdn.jtvnw.net', 'cdn.betterttv.net', 'cdn.frankerfacez.com', 'cdn.7tv.app']`
    - `video_host_suffix` = `'.ttvnw.net'`
    - `cookie` = `'sr_relay'`
    - `live_chunk_ttl` = `600`
    - `php_fallback` = `env('RELAY_PHP_FALLBACK', env('APP_ENV') !== 'production')`
  - `GqlClient` constants: `ENDPOINT = 'https://gql.twitch.tv/gql'`, `DEFAULT_CLIENT_ID`, `DEFAULT_PLAYBACK_HASH` (the values in Global Constraints).
  - `GqlClient::clientId(): string`: `Setting::get('twitch_gql_client_id')` when non-empty, else `DEFAULT_CLIENT_ID`.
  - `GqlClient::playbackHash(): string`: `Setting::get('twitch_playback_hash')` when non-empty, else `DEFAULT_PLAYBACK_HASH`.
  - `GqlClient::query(string $query, array $variables = [], array $headers = []): array`: returns the `data` object.
  - `GqlClient::persisted(string $operationName, string $sha256, array $variables, string $fallbackQuery, array $headers = []): array`: returns `data`.
  - `TwitchUnavailable extends \RuntimeException`. Thrown for HTTP errors, connection errors, an `errors` array with `data` null, and an open circuit.
  - `GqlQueries` string constants: `SEARCH_CATEGORIES`, `CATEGORY_STREAMS`, `USERS_BY_LOGIN`, `USERS_BY_ID`, `CHANNEL`, `BADGES`, `PLAYBACK_TOKEN`, plus `GqlQueries::categoriesById(int $count): string`, which builds aliases `c0 … c{n-1}`: `game(id: $idN) { id name boxArtURL(width: 52, height: 72) }`.

Field selections, all verified on 2026-12-15:

- **`STREAM_FIELDS`** (shared, private): `id title viewersCount language createdAt previewImageURL(width: 440, height: 248) freeformTags { name } game { id name } broadcaster { id login displayName profileImageURL(width: 300) broadcastSettings { isMature } }`
- **`SEARCH_CATEGORIES`:** `searchCategories(query: $query, first: $first) { edges { node { id name boxArtURL(width: 52, height: 72) } } }`
- **`CATEGORY_STREAMS`:** `game(id: $id) { id name streams(first: $first, after: $after, options: { sort: VIEWER_COUNT }) { pageInfo { hasNextPage } edges { cursor node { …STREAM_FIELDS } } } }`
- **`USERS_BY_LOGIN`:** `users(logins: $logins) { id login displayName profileImageURL(width: 300) stream { …STREAM_FIELDS } }`
- **`USERS_BY_ID`:** `users(ids: $ids) { id login displayName profileImageURL(width: 300) }`
- **`CHANNEL`:** `user(login: $login) { id login displayName description profileImageURL(width: 300) followers { totalCount } lastBroadcast { startedAt title game { id name } } stream { …STREAM_FIELDS } }`
- **`BADGES`:** `badges { setID version title imageURL(size: DOUBLE) } user(id: $id) { broadcastBadges { setID version title imageURL(size: DOUBLE) } }`
- **`PLAYBACK_TOKEN`:** `streamPlaybackAccessToken(channelName: $login, params: { platform: "web", playerBackend: "mediaplayer", playerType: "site" }) { value signature }`

- [ ] **Step 1: Write the failing tests**

```php
// tests/Unit/Support/DerivedSecretTest.php
test('derives stable, purpose-specific secrets', function () {
    $a = DerivedSecret::fromAppKey('one');
    expect($a)->toMatch('/^[0-9a-f]{64}$/')
        ->and(DerivedSecret::fromAppKey('one'))->toBe($a)
        ->and(DerivedSecret::fromAppKey('two'))->not->toBe($a)
        ->and(DerivedSecret::fromAppKey('one', 20))->toBe(substr($a, 0, 20));
});

// tests/Unit/Services/Twitch/GqlClientTest.php
test('sends the web client id and no credentials', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['user' => ['id' => '1']]])]);
    expect(app(GqlClient::class)->query('query { user(login: "x") { id } }'))->toBe(['user' => ['id' => '1']]);
    Http::assertSent(fn ($r) => $r->url() === 'https://gql.twitch.tv/gql'
        && $r->header('Client-Id') === ['kimne78kx3ncx6brgo4mv6wki5h1ko']
        && $r->header('User-Agent') === [config('relay.user_agent')]
        && ! $r->hasHeader('Authorization') && ! $r->hasHeader('Cookie'));
});
test('uses the client id an admin stored', function () { /* Setting::set('twitch_gql_client_id', str_repeat('a', 30)); assert header */ });
test('throws TwitchUnavailable when errors come without data', function () { /* ['errors' => [['message' => 'service timeout']], 'data' => null] */ });
test('returns partial data even when errors are present', function () { /* ['data' => ['a' => null, 'b' => ['id' => '2']], 'errors' => [...]] → data */ });
test('opens the circuit after five consecutive failures', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('', 500)]);
    foreach (range(1, 5) as $_) { rescue(fn () => app(GqlClient::class)->query('query { x }'), report: false); }
    expect(fn () => app(GqlClient::class)->query('query { x }'))->toThrow(TwitchUnavailable::class);
    Http::assertSentCount(5);
});
test('persisted sends operationName and the sha256 hash', function () { /* body extensions.persistedQuery == ['version' => 1, 'sha256Hash' => $hash], operationName set, no 'query' key */ });
test('persisted falls back to the full query when the hash is unknown', function () {
    Http::fakeSequence('gql.twitch.tv/*')
        ->push(['errors' => [['message' => 'PersistedQueryNotFound']]])
        ->push(['data' => ['streamPlaybackAccessToken' => ['value' => 'v', 'signature' => 's']]]);
    $data = app(GqlClient::class)->persisted('PlaybackAccessToken', 'abc', ['login' => 'x'], GqlQueries::PLAYBACK_TOKEN);
    expect($data['streamPlaybackAccessToken']['signature'])->toBe('s');
    Http::assertSentCount(2);
    Http::assertSent(fn ($r) => isset($r->data()['query']));
});
test('passes extra headers such as X-Device-Id', function () { /* query('…', [], ['X-Device-Id' => 'abc']) → header present */ });
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `php artisan test --filter='DerivedSecretTest|GqlClientTest'`
Expected: FAIL (classes not found).

- [ ] **Step 3: Implement the five files above.** Move the circuit breaker and failure accounting unchanged from `app/Services/TwitchApiService.php` (threshold 5, open 60 s, connect timeout 3 s, request timeout 15 s; cache keys renamed `twitch_gql_circuit_open` and `twitch_gql_failure_count`). Send `Content-Type: application/json` and only the headers listed. A persisted-query fallback is triggered by any error message equal to `PersistedQueryNotFound`.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php artisan test --filter='DerivedSecretTest|GqlClientTest'`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add config/relay.php app/Support/DerivedSecret.php app/Services/Twitch tests/Unit/Support/DerivedSecretTest.php tests/Unit/Services/Twitch/GqlClientTest.php
git commit -m "Add anonymous Twitch GraphQL client and relay configuration"
```

---

### Task 2: Fixture capture from real Twitch

**Files:**
- Create: `app/Support/FixtureScrubber.php`, `app/Console/Commands/CaptureTwitchFixturesCommand.php`
- Create (generated, committed): `tests/Fixtures/twitch/gql/*.json`, `tests/Fixtures/twitch/hls/*.m3u8`, `tests/Fixtures/twitch/emotes/*.json`
- Modify: `composer.json` (`composer require ratchet/pawl`), `.gitignore` (add `/storage/app/twitch-capture`)
- Test: `tests/Unit/Support/FixtureScrubberTest.php`

**Interfaces:**
- Consumes: `GqlClient`, `GqlQueries` (Task 1).
- Produces fixture files (exact names, consumed by later tasks):
  - **`gql/`:**
    - `search_categories.json` (query `fortnite`)
    - `category_streams.json` (category `509658`, first 100)
    - `users_by_login.json` (logins `twitch` plus the first live login of `category_streams`)
    - `users_by_id.json` (the same users' IDs)
    - `categories_by_id.json` (`509658`, `33214`)
    - `channel_live.json` (that live login)
    - `channel_offline.json` (first offline of `twitch`, `twitchdev`, `twitchgaming`)
    - `badges.json` (the live channel's ID)
    - `playback_token.json`
  - **`hls/`:** `master.m3u8`, `media_live.m3u8` (no non-`live` titles), `media_ad.m3u8` (the first media playlist with an `#EXTINF` title not starting with `live`).
  - **`emotes/`:** `bttv_global.json`, `bttv_user.json`, `ffz_global.json`, `ffz_room.json`, `7tv_global.json`, `7tv_user.json`.
  - Every file is a whole raw response passed through `FixtureScrubber::scrub()`.
- Chat captures (raw IRC, recent messages) contain real people's messages and are **not committed**. They go to `storage/app/twitch-capture/` for the developer to read; chat tests use synthetic lines (Task 12).
- `FixtureScrubber::scrub(string $text): string` replaces:
  - query values of `sig`, `token`, `dna` with `REDACTED`;
  - `user_ip` values, plain or JSON-escaped, with `203.0.113.1`;
  - `X-TV-TWITCH-SESSIONID="…"` with `"0"`;
  - any `https://…playlist.ttvnw.net/trigger/…` URL with `https://example.invalid/trigger`;
  - a token `signature` value with 40 × `0`.

- [ ] **Step 1: Write the failing test.** One `it()` per replacement rule above, each asserting `FixtureScrubber::scrub($input)` against an exact expected string. One test checks that an already-scrubbed string is unchanged.

- [ ] **Step 2: Run it to verify it fails.** `php artisan test --filter=FixtureScrubberTest`: FAIL.

- [ ] **Step 3: Implement `FixtureScrubber` and `CaptureTwitchFixturesCommand`**, with signature `twitch:capture-fixtures {--out=tests/Fixtures/twitch} {--ad-wait=120}`.
  - **Video:** for the ad capture, fetch a fresh token (new random `X-Device-Id`) and master for the live login, then poll the 720p (else first) variant every 2 s until a non-`live` title appears or `--ad-wait` passes. If none appears, write the other files, print `No ad captured: re-run later`, and exit 1.
  - **Chat:** with Pawl, read 60 s of raw IRC from the live channel into `storage/app/twitch-capture/irc.txt`, and save `recent-messages.robotty.de/api/v2/recent-messages/{login}?limit=50` there too.
  - **Emote endpoints:**
    - `https://api.betterttv.net/3/cached/emotes/global`
    - `https://api.betterttv.net/3/cached/users/twitch/{id}`
    - `https://api.frankerfacez.com/v1/set/global`
    - `https://api.frankerfacez.com/v1/room/id/{id}`
    - `https://7tv.io/v3/emote-sets/global`
    - `https://7tv.io/v3/users/twitch/{id}`

- [ ] **Step 4: Run the test, then the capture.** `php artisan test --filter=FixtureScrubberTest`: PASS. Then `php artisan twitch:capture-fixtures`: exit 0. Then `grep -rlE 'user_ip":"[0-9]{1,3}\.[0-9]+|sig=[0-9a-f]{40}' tests/Fixtures/twitch | grep -v 203.0.113.1`: no output.

- [ ] **Step 5: Commit** the command, scrubber, test, `.gitignore` and `tests/Fixtures/twitch/`.

---

### Task 3: Replace the Helix client with `TwitchGqlService`

**Files:**
- Create: `app/Services/Twitch/TwitchGqlService.php`, `app/Services/Twitch/StreamMapper.php`
- Modify: `app/Support/Twitch.php`, `app/Services/SyncService.php`, `app/Services/TwitchUserLookup.php`, `app/Services/Notifications/SampleAlerts.php`, `app/Http/Controllers/TrackingController.php`, `app/Http/Controllers/SyncController.php`, `app/Console/Commands/SyncStreamsCommand.php`, `app/Providers/AppServiceProvider.php`, `config/services.php` (remove `twitch`)
- Delete: `app/Services/TwitchApiService.php`
- Test: `tests/Unit/Services/Twitch/StreamMapperTest.php`, `tests/Unit/Services/Twitch/TwitchGqlServiceTest.php`, plus every test that mocks `TwitchApiService`

**Interfaces:**
- Consumes: `GqlClient::query`, `GqlQueries` (Task 1), fixtures (Task 2).
- Produces:
  - `Twitch::templateFromSized(?string $url): ?string`: replaces a trailing `-{W}x{H}.{ext}` with `-{width}x{height}.{ext}`. Null stays null; a URL without a size is returned unchanged.
  - `StreamMapper::toHelix(array $node): array`. Exactly these keys:
    - `id`, `title`
    - `user_id`, `user_login`, `user_name` (from `broadcaster.id`, `.login`, `.displayName`)
    - `game_id`, `game_name` (from `game.id`, `.name`; null when there is no game)
    - `viewer_count` (`viewersCount`)
    - `language` (lowercased)
    - `thumbnail_url` (`templateFromSized(previewImageURL)`)
    - `started_at` (`createdAt`)
    - `tags` (`freeformTags[].name`)
    - `is_mature` (`broadcaster.broadcastSettings.isMature`, as a bool)
  - `TwitchGqlService` (singleton):
    - `searchCategories(string $query, int $limit = 20): array` → list of `{id, name, box_art_url}`, where `box_art_url` is a template.
    - `getCategories(array $ids): array` → the same shape, in input order, unknown IDs skipped, at most 50 aliases per request.
    - `getAllStreamsForCategory(string $gameId, int $maxPages = 5): array` → Helix-shaped streams, 100 per page, following cursors while `hasNextPage`.
    - `getStreamsByUsers(array $logins): array` → Helix-shaped streams of the live ones, 100 logins per request.
    - `getUsers(array $logins): array` and `getUsersByIds(array $ids): array` → `{id, login, display_name, profile_image_url}`.
    - `getChannel()` and `getBadges()` are added in Tasks 11 and 13. Don't declare them here.
    - `streamPlaybackToken(string $login, string $deviceId): array{value: string, signature: string}`: persisted `PlaybackAccessToken` with variables `isLive: true, login, isVod: false, vodID: '', playerType: 'site', platform: 'web'`, header `X-Device-Id: $deviceId`, fallback `GqlQueries::PLAYBACK_TOKEN`.
  - Callers keep their method names. Every `isConfigured()` check and every "Twitch API credentials not configured" message is removed, because Twitch is always available now.

- [ ] **Step 1: Write the failing tests**

```php
// tests/Unit/Services/Twitch/StreamMapperTest.php
test('maps a GraphQL stream node to the Helix shape the sync reads', function () {
    $node = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/category_streams.json')), true)['data']['game']['streams']['edges'][0]['node'];
    $s = StreamMapper::toHelix($node);
    expect(array_keys($s))->toEqualCanonicalizing(['id','user_id','user_login','user_name','game_id','game_name','title','viewer_count','language','thumbnail_url','started_at','tags','is_mature'])
        ->and($s['language'])->toBe(strtolower($node['language']))
        ->and($s['thumbnail_url'])->toContain('{width}x{height}')
        ->and($s['viewer_count'])->toBe($node['viewersCount'])
        ->and($s['is_mature'])->toBeBool()
        ->and($s['tags'])->each->toBeString();
});
test('templateFromSized handles sized, templated and plain URLs', function () { /* '-440x248.jpg' → '-{width}x{height}.jpg'; template unchanged; 'a.png' unchanged; null → null */ });

// tests/Unit/Services/Twitch/TwitchGqlServiceTest.php
test('getAllStreamsForCategory follows cursors and stops at maxPages', function () { /* fakeSequence two pages (hasNextPage true then false) → 2 requests, merged; maxPages 1 → 1 request */ });
test('getStreamsByUsers skips offline users and batches 100 logins per request', function () { /* 150 logins → assertSentCount(2) */ });
test('getUsers maps profile images', function () { /* users_by_login fixture → profile_image_url non-empty, keys id/login/display_name/profile_image_url */ });
test('getCategories keeps input order and skips unknown ids', function () { /* response with c1 null → only c0 */ });
test('searchCategories returns box art templates', function () { /* search_categories fixture */ });
test('streamPlaybackToken sends a device id and returns value and signature', function () { /* playback_token fixture */ });
```

- [ ] **Step 2: Run them to verify they fail.** `php artisan test --filter='StreamMapperTest|TwitchGqlServiceTest'`: FAIL.

- [ ] **Step 3: Implement `StreamMapper`, `TwitchGqlService` and `Twitch::templateFromSized`.** Then swap the dependency in each file under Modify, and delete `TwitchApiService.php` and the `services.twitch` config.

- [ ] **Step 4: Update the existing tests.** In every file that `grep -rln TwitchApiService tests` lists, replace the class with `TwitchGqlService` and delete the `isConfigured` expectations. Delete these tests, which assert behaviour that no longer exists:
  - the `isConfigured` → `false` cases in `TrackingControllerTest` (lines 47, 56, 72), `SyncControllerTest` (line 20) and `SyncStreamsCommandTest` (line 8);
  - the "not configured" assertions in `BlacklistControllerTest` (lines 22, 53, 86): keep those tests, but return lookups via the mock instead.

- [ ] **Step 5: Run the whole suite.** `php artisan test`: PASS. `grep -rn "TwitchApiService\|isConfigured\|NOT_CONFIGURED" app tests resources`: no output.

- [ ] **Step 6: Commit** with the message "Replace the Helix client with Twitch's anonymous GraphQL API".

---

### Task 4: Settings without Twitch keys, and the health check

**Files:**
- Create: `database/migrations/2026_12_16_000001_remove_twitch_api_credentials.php`, `app/Services/Twitch/TwitchHealthCheck.php`, `app/Console/Commands/TwitchCheckCommand.php`
- Modify: `app/Models/Setting.php`, `app/Http/Requests/UpdateSettingsRequest.php`, `app/Services/ConfigImportService.php`, `app/Http/Controllers/SettingsController.php`, `resources/js/pages/Settings.vue`
- Modify tests that use `twitch_client_secret` as their sample secret (switch them to `smtp_password`): `tests/Unit/Support/RedactorTest.php`, `tests/Feature/Security/SecretExposureTest.php`, `tests/Feature/Security/AccountIsolationTest.php`, `tests/Feature/Security/ExistingDataOwnershipTest.php`, `tests/Feature/Controllers/SettingsControllerTest.php`
- Test: `tests/Feature/Controllers/TwitchConnectionSettingsTest.php`, `tests/Unit/Services/Twitch/TwitchHealthCheckTest.php`

**Interfaces:**
- Produces:
  - `Setting::SERVER_KEYS`: remove `twitch_client_id` and `twitch_client_secret`; add `twitch_gql_client_id` and `twitch_playback_hash`. Remove `twitch_client_secret` from `SECRET_KEYS`.
  - `Setting::RETIRED_KEYS = ['twitch_client_id', 'twitch_client_secret']`.
  - Validation rules: `twitch_gql_client_id` `['nullable', 'regex:/^[a-z0-9]{30}$/']`; `twitch_playback_hash` `['nullable', 'regex:/^[a-f0-9]{64}$/']`. An empty value means the built-in default.
  - `TwitchHealthCheck::run(): list<array{check: string, ok: bool, detail: string}>`. This task adds the checks `graphql` (`user(login: "twitch") { id }`) and `playback_token` (token for `twitch`). Tasks 10 and 14 append `playlist`, `chunk` and `chat`.
  - `POST /settings/test-twitch` returns `{success: bool, message: string, checks: [...]}`, where `success` means all checks are OK.
  - `php artisan twitch:check` prints one line per check and exits 1 if any check fails.
  - The Settings page shares `twitchDefaults: {client_id, playback_hash}` (from `GqlClient` constants) for admins.

- [ ] **Step 1: Write the failing tests**

```php
test('the upgrade deletes stored Twitch API keys', function () { /* insert both rows via DB, run migration up(), both gone, other settings kept */ });
test('importing an old backup with Twitch keys succeeds and stores neither', function () { /* ConfigImportService import with settings.twitch_client_id/secret + sync_frequency_minutes → no exception, Setting::get('twitch_client_id') null, frequency stored */ });
test('admins can override the client id and playback hash', function () { /* PUT /settings valid values → stored */ });
test('invalid overrides are rejected', function () { /* 'ABC' and 'xyz' → session errors on both keys */ });
test('non-admins cannot change the Twitch connection', function () { /* follow the AccountIsolationTest pattern */ });
test('the test button reports each check', function () {
    Http::fake(['gql.twitch.tv/*' => Http::sequence()->push(['data' => ['user' => ['id' => '12826']]])->push(json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/playback_token.json')), true))]);
    $this->postJson('/settings/test-twitch')->assertOk()->assertJsonPath('success', true)->assertJsonPath('checks.0.check', 'graphql');
});
test('a failed check makes the whole test fail', function () { /* 500 → success false, checks.0.ok false */ });
```

- [ ] **Step 2: Run them to verify they fail.** `php artisan test --filter='TwitchConnectionSettingsTest|TwitchHealthCheckTest'`: FAIL.

- [ ] **Step 3: Implement the migration, keys, rules and health check.** In `ConfigImportService::validate()`, remove `RETIRED_KEYS` from `$settings` before the unknown-key check. In `Settings.vue`, replace the "Twitch API" section (id `twitch`) with "Twitch connection":
  - one line of explanation ("StreamRadar uses Twitch's public website API. No account or keys needed.");
  - a "Test connection" button that lists each check with a check or cross;
  - a collapsed "Advanced" disclosure with the two inputs (placeholders show the defaults from `twitchDefaults`) and "Reset to default" buttons that clear the field.

- [ ] **Step 4: Run the whole suite.** `php artisan test`: PASS. `npm run build`: no errors.

- [ ] **Step 5: Commit** with the message "Remove Twitch API keys; add Twitch connection settings and health check".

---

### Task 5: Relay signing, image relay and relay session

**Files:**
- Create: `app/Services/Relay/RelaySigner.php`, `app/Services/Relay/ImageRelay.php`, `app/Services/Relay/RelaySession.php`, `app/Http/Controllers/RelayController.php`
- Modify: `routes/web.php`, `bootstrap/app.php` (`$middleware->encryptCookies(except: ['sr_relay'])`)
- Test: `tests/Unit/Services/Relay/RelaySignerTest.php`, `tests/Unit/Services/Relay/ImageRelayTest.php`, `tests/Feature/Relay/ImageRelayFallbackTest.php`, `tests/Feature/Relay/RelaySessionTest.php`

**Interfaces:**
- Produces:
  - `RelaySigner::sign(string $payload): string` = `rtrim(strtr(base64_encode(md5($payload.' '.config('relay.secret'), true)), '+/', '-_'), '=')`. This must equal nginx `secure_link_md5 "<payload> <secret>"`.
  - `RelaySigner::verify(string $payload, string $signature): bool` (uses `hash_equals`).
  - `ImageRelay::signingKey(string $hostAndPath): string`: a trailing `-{digits}x{digits}.{ext}` becomes `-{width}x{height}.{ext}`; anything else is unchanged.
  - `ImageRelay::url(?string $url): ?string` → `/relay/img/{sig}/{host}/{path}`, with `sig = sign(signingKey("{host}/{path}"))`. Returns null for null or empty input, non-https, a host not in `relay.image_hosts`, or any query string.
  - `ImageRelay::unwrap(?string $relayUrl): ?string` → the original `https://{host}/{path}` if the signature verifies, else null.
  - `RelaySession::token(Request $request): string`: a 32-hex-character token stored in the session under `relay_token`, created on first use.
  - `RelaySession::cookie(string $token): Cookie`: name `config('relay.cookie')`, path `/relay/`, HttpOnly, SameSite Lax, Secure when `config('session.secure')`, lifetime `config('session.lifetime')` minutes.
  - When `config('relay.php_fallback')` is true, `GET /relay/img/{sig}/{host}/{path}` (path `.*`) goes to `RelayController@image`. Like nginx, the route has no `auth` middleware: the signature is the guard. It behaves like the nginx location in Task 7: verify, allowlist, fetch with only `User-Agent`, return the body with the upstream `Content-Type` and `Cache-Control: public, max-age=86400`; 403 on a bad signature; upstream status passed through on error.

- [ ] **Step 1: Write the failing tests** (pinned vector, computed with `openssl md5` exactly as nginx does)

```php
test('signatures match nginx secure_link_md5', function () {
    config(['relay.secret' => 'test-secret']);
    expect(app(RelaySigner::class)->sign('static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg'))->toBe('6-JzCaCSL6dG2eY8Ig9qcg');
});
test('relays a box art template', function () {
    config(['relay.secret' => 'test-secret']);
    expect(app(ImageRelay::class)->url('https://static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg'))
        ->toBe('/relay/img/6-JzCaCSL6dG2eY8Ig9qcg/static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg');
});
test('a sized URL signs like its template', function () { /* url('…/33214-52x72.jpg') has the same sig as the template */ });
test('refuses other hosts, http and query strings', function () { /* each → null */ });
test('unwrap returns the original URL only for valid signatures', function () { /* roundtrip; tampered sig → null */ });
// Feature (fallback)
test('serves a relayed image after the browser fills in the size', function () {
    Http::fake(['static-cdn.jtvnw.net/*' => Http::response('img', 200, ['Content-Type' => 'image/jpeg'])]);
    $url = str_replace(['{width}', '{height}'], ['80', '107'], app(ImageRelay::class)->url('https://static-cdn.jtvnw.net/ttv-boxart/33214-{width}x{height}.jpg'));
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    Http::assertSent(fn ($r) => $r->url() === 'https://static-cdn.jtvnw.net/ttv-boxart/33214-80x107.jpg'
        && ! $r->hasHeader('Cookie') && ! $r->hasHeader('Referer') && $r->header('User-Agent') === [config('relay.user_agent')]);
});
test('rejects a tampered image signature', function () { /* 403, nothing sent */ });
test('the relay token is stable within a session and changes after logout', function () { /* … */ });
```

- [ ] **Step 2: Run them to verify they fail**, then implement, then run them to verify they pass: `php artisan test --filter='Relay'`.
- [ ] **Step 3: Commit** with the message "Add signed image relay and relay session".

---

### Task 6: Every image the browser gets is relayed

**Files:**
- Create: `app/Models/Concerns/RelaysImages.php`
- Modify:
  - `app/Models/Stream.php` (`$relayedImages = ['thumbnail_url', 'profile_image_url', 'game_box_art_url']`)
  - `app/Models/Category.php` (`['box_art_url']`), `app/Models/TrackedChannel.php` (`['profile_image_url']`), `app/Models/BlacklistRule.php` (`['profile_image_url']`), `app/Models/HistoryEvent.php` (`['profile_image_url']`)
  - `app/Http/Controllers/TrackingController.php`
- Test: `tests/Feature/Security/NoThirdPartyImagesTest.php`

**Interfaces:**
- Consumes: `ImageRelay::url`, `ImageRelay::unwrap` (Task 5).
- Produces:
  - Trait `RelaysImages` overrides `attributesToArray(): array`, mapping each attribute named in `$relayedImages` through `ImageRelay::url()`. `getAttribute()`, `only()` and exports stay raw.
  - `TrackingController::searchCategories` relays each result's `box_art_url`.
  - `TrackingController::storeCategory` stores `ImageRelay::unwrap($request->input('box_art_url')) ?? Twitch::boxArtTemplate($twitchId)`.
  - Test helper `assertNoThirdPartyImageUrls(array $props): void` (in the test file), reused by Task 11. It fails on any string URL whose host is in `relay.image_hosts`, or is `flagcdn.com` or `fonts.bunny.net`.

- [ ] **Step 1: Write the failing tests.**
  - Seed one of each model with `static-cdn.jtvnw.net` URLs.
  - For each of `/`, `/tracking`, `/blacklist`, `/history`, `/alerts` and `/settings`, request with headers `X-Inertia: true` and `X-Inertia-Version` = the current version, then `assertNoThirdPartyImageUrls($response->json('props'))`.
  - `/tracking/search?query=fort` with the `search_categories` fixture: no third-party image URL in the JSON.
  - Posting a relayed `box_art_url` to `/tracking/categories` stores the raw `static-cdn` URL.
  - `GET /settings/export` still contains `static-cdn.jtvnw.net`.
- [ ] **Step 2: Run them to verify they fail.** `php artisan test --filter=NoThirdPartyImagesTest`: FAIL.
- [ ] **Step 3: Implement the trait and controller changes.** Fix any other prop the test exposes (for example, sample alert previews) at the point where it's built.
- [ ] **Step 4: Run the whole suite to verify it passes.** `php artisan test`: PASS.
- [ ] **Step 5: Commit** with the message "Serve every Twitch image through the relay".

---

### Task 7: nginx site template, rendered at container start, with the image relay

**Files:**
- Create: `docker/nginx.conf.template` (replaces `docker/nginx.conf`, which is deleted), `app/Console/Commands/RenderNginxConfigCommand.php`
- Modify: `Dockerfile`, `docker/entrypoint.sh`
- Test: `tests/Feature/Commands/RenderNginxConfigCommandTest.php`

**Interfaces:**
- Consumes: `config('relay.secret')`, `config('relay.user_agent')`.
- Produces:
  - `php artisan relay:render-nginx {template} {output} {--resolver=} {--resolv-conf=/etc/resolv.conf}`. It replaces `__RELAY_SECRET__`, `__RESOLVER__` and `__USER_AGENT__`, and writes the output with mode `0600`.
  - The resolver is `--resolver`, else the first `nameserver` in `--resolv-conf` (IPv6 wrapped in `[]`). With neither, the command fails.
  - The template contains the image relay below. Tasks 10 and 14 add the video and WebSocket locations to the same template.

Image relay part of the template (exact; must agree with `RelaySigner` and `ImageRelay::signingKey`):

```nginx
proxy_cache_path /var/cache/nginx/relay-img levels=1:2 keys_zone=relay_img:20m max_size=1g inactive=7d use_temp_path=off;
map $relay_img_path $relay_img_key {
    "~^(?<pfx>.+)-[0-9]+x[0-9]+(?<ext>\.[A-Za-z0-9]+)$" "${pfx}-{width}x{height}${ext}";
    default $relay_img_path;
}
server {
    # … existing root, index, PHP and dotfile locations from docker/nginx.conf, unchanged …
    resolver __RESOLVER__ ipv6=off valid=300s;

    location ~ "^/relay/img/(?<rsig>[A-Za-z0-9_-]{22})/(?<rhost>static-cdn\.jtvnw\.net|cdn\.betterttv\.net|cdn\.frankerfacez\.com|cdn\.7tv\.app)/(?<rpath>.+)$" {
        set $relay_img_path "$rhost/$rpath";
        secure_link $rsig;
        secure_link_md5 "$relay_img_key __RELAY_SECRET__";
        if ($secure_link = "") { return 403; }
        proxy_pass https://$rhost/$rpath;
        proxy_pass_request_headers off;
        proxy_set_header User-Agent "__USER_AGENT__";
        proxy_set_header Accept "*/*";
        proxy_ssl_server_name on;
        proxy_ssl_verify on;
        proxy_ssl_trusted_certificate /etc/ssl/certs/ca-certificates.crt;
        proxy_hide_header Set-Cookie;
        proxy_ignore_headers Set-Cookie;
        proxy_cache relay_img;
        proxy_cache_key "$rhost/$rpath";
        proxy_cache_valid 200 1d;
        proxy_cache_valid 404 10m;
        add_header X-Relay-Cache $upstream_cache_status;
    }
}
```

Live previews (`/previews-ttv/`) get their own copy of the location with `proxy_cache_valid 200 60s`, ordered before the general one.

- [ ] **Step 1: Write the failing tests.**
  - Render with `--resolver=127.0.0.11`: the output has no `__` placeholders, contains `config('relay.secret')` and `resolver 127.0.0.11`, and has file mode `0600`.
  - Render with a temporary resolv.conf containing `nameserver fd00::1`: output has `resolver [fd00::1]`.
  - With no nameserver: exit code 1.
- [ ] **Step 2: Run them to verify they fail**, implement the command and template, and run them to verify they pass: `php artisan test --filter=RenderNginxConfigCommandTest`.
- [ ] **Step 3: Wire up the Dockerfile and entrypoint.**
  - Dockerfile: after building assets, add `RUN nginx -V 2>&1 | grep -q http_secure_link_module`. If this fails, stop and report: the relay design needs that module. Then add `RUN mkdir -p /var/cache/nginx/relay-img && chown -R www-data:www-data /var/cache/nginx`, render the template with `--resolver=127.0.0.11` into `/etc/nginx/sites-available/default`, and run `nginx -t`. Stop copying the old `docker/nginx.conf`.
  - Entrypoint: run `php /app/artisan relay:render-nginx /app/docker/nginx.conf.template /etc/nginx/sites-available/default` right after the `APP_KEY` check.
- [ ] **Step 4: Verify in a container**

```bash
docker build -t streamradar:dev .
docker run -d --name sr-dev -p 8080:80 -e APP_KEY="base64:$(openssl rand -base64 32)" streamradar:dev
URL=$(docker exec sr-dev php artisan tinker --execute="echo app(App\Services\Relay\ImageRelay::class)->url('https://static-cdn.jtvnw.net/ttv-boxart/509658-{width}x{height}.jpg');")
curl -s -o /dev/null -w '%{http_code} %{content_type}\n' "http://localhost:8080${URL/\{width\}x\{height\}/144x192}"
curl -s -o /dev/null -w '%{http_code}\n' "http://localhost:8080${URL/\/relay\/img\/?????/\/relay\/img\/AAAAA}"
docker rm -f sr-dev
```

Expected: `200 image/jpeg`, then `403`.

- [ ] **Step 5: Commit** with the message "Render nginx config at start; nginx relays and caches images".

---

### Task 8: HLS parsing and ad detection

**Files:**
- Create: `app/Services/Watch/MediaPlaylist.php`, `MasterPlaylist.php`, `Segment.php`, `DateRange.php`, `Variant.php`, `AdDetector.php`
- Test: `tests/Unit/Services/Watch/MediaPlaylistTest.php`, `MasterPlaylistTest.php`, `AdDetectorTest.php`

**Interfaces:**
- Consumes: fixtures `hls/master.m3u8`, `hls/media_live.m3u8`, `hls/media_ad.m3u8` (Task 2).
- Produces (readonly value objects):
  - `Segment(int $sequence, string $uri, float $duration, string $title, ?string $programDateTime, bool $discontinuity)`
  - `DateRange(string $id, string $class, string $startDate, ?float $duration)`
  - `MediaPlaylist::parse(string $text): MediaPlaylist`, with `int $targetDuration`, `int $mediaSequence`, `bool $ended`, `?string $mapUri`, `list<Segment> $segments`, `list<DateRange> $dateRanges`. Unknown tags, including `#EXT-X-TWITCH-PREFETCH`, are ignored.
  - `Variant(string $name, string $url, int $bandwidth, ?string $resolution, ?string $codecs, ?float $frameRate)`. The name is `STABLE-VARIANT-ID`, else `IVS-NAME`, else `v{index}`, lowercased with `[^a-z0-9_]` replaced by `_`.
  - `MasterPlaylist::parse(string $text): list<Variant>`.
  - `AdDetector::isAd(Segment $s, array $dateRanges): bool`: true when the title is non-empty and doesn't start with `live`, or when the segment's PDT falls in `[start, start + duration)` of a range with class `twitch-stitched-ad`.
  - `AdDetector::adBreak(MediaPlaylist $p): ?array{remaining: ?int}`. Null unless the last segment is an ad. `remaining` = `max(0, ceil(rangeEnd − (lastPdt + lastDuration)))` for the covering stitched-ad range, else null.

- [ ] **Step 1: Write the failing tests**

```php
test('parses a live media playlist', function () {
    $p = MediaPlaylist::parse(file_get_contents(base_path('tests/Fixtures/twitch/hls/media_live.m3u8')));
    expect($p->segments)->not->toBeEmpty()
        ->and(collect($p->segments)->pluck('sequence')->all())->toBe(range($p->mediaSequence, $p->mediaSequence + count($p->segments) - 1))
        ->and(collect($p->segments)->every(fn ($s) => str_starts_with($s->title, 'live') && $s->programDateTime !== null))->toBeTrue();
});
test('ignores Twitch prefetch lines', function () { /* append "#EXT-X-TWITCH-PREFETCH:https://x.hls.ttvnw.net/p.ts" → segment count unchanged */ });
test('marks Amazon chunks as ads and live chunks as live', function () { /* media_ad fixture */ });
test('a chunk without a title is not an ad (fail open)', function () { /* … */ });
test('a live-titled chunk inside a stitched-ad range is an ad', function () { /* synthetic */ });
test('adBreak reports the seconds left when a stitched-ad range covers the end', function () { /* synthetic: range start T, duration 30, last chunk at T+10 for 2 s → remaining 18 */ });
test('adBreak is null when the playlist ends on live chunks', function () { /* media_live */ });
test('master variants have stable names and Twitch URLs', function () {
    $v = MasterPlaylist::parse(file_get_contents(base_path('tests/Fixtures/twitch/hls/master.m3u8')));
    expect(collect($v)->pluck('name'))->toContain('audio_only')
        ->and(collect($v)->every(fn ($x) => str_ends_with(parse_url($x->url, PHP_URL_HOST), '.ttvnw.net')))->toBeTrue();
});
```

- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter='MediaPlaylistTest|MasterPlaylistTest|AdDetectorTest'`.
- [ ] **Step 3: Commit** with the message "Parse Twitch HLS playlists and detect stitched ads".

---

### Task 9: Renumbered live timeline

**Files:**
- Create: `app/Services/Watch/LiveTimeline.php`
- Test: `tests/Unit/Services/Watch/LiveTimelineTest.php`

**Interfaces:**
- Consumes: `MediaPlaylist`, `Segment`, `AdDetector` (Task 8).
- Produces:
  - `LiveTimeline::WINDOW = 15`
  - `LiveTimeline::fromState(?array $state): self`, `toState(): array`
  - `ingest(MediaPlaylist $upstream, AdDetector $ads): void`
  - `render(\Closure $chunkUrl): string` (the closure maps an upstream URI to an output URI)
  - `adBreak(): ?array{remaining: ?int}`, `isEmpty(): bool`

The state is an array with:
- `next_seq` (int)
- `disc_seq` (int)
- `last_pdt` (?string)
- `last_useq` (?int)
- `pending_disc` (bool)
- `target` (int)
- `ended` (bool)
- `ad` (?array)
- `map` (?string)
- `segments`: a list of `{seq, uri, duration, pdt, disc}`

The algorithm (not determined by the signatures):

```
ingest(upstream, ads):
  target = max(target, upstream.targetDuration); ended = upstream.ended; map = upstream.mapUri
  for s in upstream.segments:
      seen = (s.pdt and last_pdt and strtotime-compare(s.pdt) <= last_pdt)
          or (!s.pdt and last_useq !== null and s.sequence <= last_useq)
      if seen: continue
      last_pdt = s.pdt ?? last_pdt; last_useq = s.sequence
      if ads.isAd(s, upstream.dateRanges): pending_disc = true; continue
      disc = (pending_disc or s.discontinuity) and next_seq > 0
      append {seq: next_seq++, uri: s.uri, duration: s.duration, pdt: s.pdt, disc}
      pending_disc = false
  while count(segments) > WINDOW: dropped = shift(segments); if dropped.disc: disc_seq++
  ad = ads.adBreak(upstream)

render(chunkUrl):
  "#EXTM3U", "#EXT-X-VERSION:6", "#EXT-X-TARGETDURATION:{target}",
  "#EXT-X-MEDIA-SEQUENCE:{segments[0].seq ?? next_seq}", "#EXT-X-DISCONTINUITY-SEQUENCE:{disc_seq}",
  ["#EXT-X-MAP:URI=\"{chunkUrl(map)}\"" if map]
  per segment: ["#EXT-X-DISCONTINUITY" if disc], ["#EXT-X-PROGRAM-DATE-TIME:{pdt}" if pdt], "#EXTINF:{duration:.3f},live", chunkUrl(uri)
  ["#EXT-X-ENDLIST" if ended]
```

- [ ] **Step 1: Write the failing tests.** Use a test helper `playlist(array $chunks, int $mediaSequence = 100, bool $ended = false): MediaPlaylist`, where `$chunks` items are `['live'|'ad', pdtOffsetSeconds]`, building m3u8 text with 2.0 s durations and PDTs from a fixed base time.
  - `first ingest of five live chunks starts at sequence 0 without discontinuities`
  - `re-ingesting an overlapping playlist adds only new chunks` (5, then 3 old + 2 new: 7 chunks, sequences 0–6)
  - `ads in the middle are removed and a discontinuity marks the return` (live×3, ad×2, live×2: 5 chunks, `#EXT-X-DISCONTINUITY` once, directly before the 4th `#EXTINF`)
  - `all-ads first ingest renders an empty playlist and an ad break` (no `#EXTINF`, `MEDIA-SEQUENCE:0`, `adBreak()` not null; then live chunks: the first one has no `#EXT-X-DISCONTINUITY`)
  - `the window keeps fifteen chunks and counts discontinuities that slide out`
  - `chunks without PDT are deduplicated by upstream sequence`
  - `an ended upstream renders ENDLIST`
  - `state round-trips`
  - `renders the same sequence numbers for different signers`: two closures, identical `MEDIA-SEQUENCE` and `#EXTINF` lines, different URIs
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter=LiveTimelineTest`.
- [ ] **Step 3: Commit** with the message "Keep a renumbered live timeline without ad chunks".

---

### Task 10: Playback token, watch endpoints and video relay

**Files:**
- Create: `app/Services/Watch/PlaybackService.php`, `LivePlaylistService.php`, `ChannelOffline.php`, `PlaybackForbidden.php`, `app/Services/Relay/VideoRelay.php`, `app/Http/Controllers/WatchController.php`
- Modify: `app/Http/Controllers/RelayController.php` (add `video`), `routes/web.php`, `app/Providers/AppServiceProvider.php` (rate limiter `watch` = 600 per minute per user), `app/Services/Twitch/TwitchHealthCheck.php` (`playlist` and `chunk` checks), `docker/nginx.conf.template`
- Test: `tests/Feature/Watch/WatchControllerTest.php`, `tests/Unit/Services/Relay/VideoRelayTest.php`, `tests/Feature/Relay/VideoRelayFallbackTest.php`

**Interfaces:**
- Consumes: `TwitchGqlService::streamPlaybackToken` (Task 3), `MasterPlaylist`, `MediaPlaylist`, `AdDetector` (Task 8), `LiveTimeline` (Task 9), `RelaySigner`, `RelaySession` (Task 5).
- Produces:
  - `VideoRelay::chunkUrl(string $upstreamUrl, string $sessionToken, int $expires): string` → `/relay/v/{sig}/{expires}/{host}/{path}[?{query}]`, with `sig = sign("{expires}{host}/{path}[?{query}] {sessionToken}")` (query kept byte-for-byte). It throws `InvalidArgumentException` unless the URL is https on a host ending with `relay.video_host_suffix`.
  - `VideoRelay::verify(string $sig, int $expires, string $hostPathQuery, string $sessionToken): bool`
  - `PlaybackService::liveVariants(string $login, bool $refresh = false): list<Variant>`. Cached under `watch:live:{login}:master` until the token's `expires` minus 60 s (at most 600 s). It uses a new random 32-hex device ID per token and the usher URL `https://usher.ttvnw.net/api/v2/channel/hls/{login}.m3u8` with query `sig, token, allow_source=true, allow_audio_only=true, fast_bread=true, p=random_int(0, 9999999)`. Usher 404 throws `ChannelOffline`; token `authorization.forbidden` throws `PlaybackForbidden` (message = reason).
  - `PlaybackService::renderMaster(string $login, array $variants): string`. One `#EXT-X-STREAM-INF:BANDWIDTH=…,RESOLUTION=…,CODECS="…",FRAME-RATE=…,NAME="{name}"` line per variant (absent attributes omitted), URI `/watch/live/{login}/{name}.m3u8`.
  - `LivePlaylistService::variant(string $login, string $variant, string $sessionToken): string`:
    - Under lock `watch:live:{login}:{variant}:lock` (5 s; block 3 s), it loads the `LiveTimeline` state from `watch:live:{login}:{variant}` (TTL 60 s).
    - If `fetched_at` is older than 1.0 s, it fetches the upstream variant URL (only `User-Agent`), then ingests, saves, and stores `adBreak()` in `watch:live:{login}:ad` (TTL 10 s).
    - Upstream 403/404/410 → `liveVariants($login, refresh: true)` once, then retry the same variant name.
    - `ChannelOffline` during that refresh → mark the timeline ended. If the variant name is gone → `ChannelOffline`.
    - It renders with `fn ($uri) => VideoRelay::chunkUrl($uri, $sessionToken, now()->timestamp + config('relay.live_chunk_ttl'))`.
  - `LivePlaylistService::state(string $login): array{ad_break: ?array{remaining: ?int}}`
  - Routes (auth, `throttle:watch`; login `[A-Za-z0-9_]{1,25}` lowercased in the controller; variant `[a-z0-9_]{1,32}`):
    - `GET /watch/live/{login}/master.m3u8` → `watch.master`, which adds the `RelaySession` cookie
    - `GET /watch/live/{login}/{variant}.m3u8` → `watch.variant`
    - `GET /watch/live/{login}/state` → `watch.state`
    - Playlists use `Content-Type: application/vnd.apple.mpegurl` and `Cache-Control: no-store`.
    - Errors: offline → 404 `{"error":"offline"}`; forbidden → 403 `{"error":"forbidden","reason":…}`; `TwitchUnavailable` → 503 `{"error":"unavailable"}`.
  - Fallback route (when `relay.php_fallback`, no `auth` middleware, like nginx): `GET /relay/v/{sig}/{expires}/{host}/{path}` → `RelayController@video`. It verifies with the `sr_relay` cookie and returns 403 for a bad signature or missing cookie, 410 once expired; otherwise it streams the upstream body with its `Content-Type`.
  - nginx (exact; must agree with `VideoRelay`):

```nginx
location ~ "^/relay/v/(?<rsig>[A-Za-z0-9_-]{22})/(?<rexp>[0-9]{10})/(?<rhost>[a-z0-9-]+(\.[a-z0-9-]+)*\.ttvnw\.net)/(?<rpath>.+)$" {
    secure_link $rsig,$rexp;
    secure_link_md5 "$rexp$rhost/$rpath$is_args$args $cookie_sr_relay __RELAY_SECRET__";
    if ($secure_link = "") { return 403; }
    if ($secure_link = "0") { return 410; }
    proxy_pass https://$rhost/$rpath$is_args$args;
    # same header hygiene and TLS lines as the image location, no proxy_cache
    add_header Cache-Control "private, max-age=60";
}
```

- [ ] **Step 1: Write the failing tests**

```php
test('chunk URLs match nginx secure_link_md5', function () {
    config(['relay.secret' => 'test-secret']);
    expect(app(VideoRelay::class)->chunkUrl('https://abc.hls.ttvnw.net/v1/segment/X?dna=Y', 'tok123', 1797360000))
        ->toBe('/relay/v/QoY2ehU30eROhuvcH2vRUg/1797360000/abc.hls.ttvnw.net/v1/segment/X?dna=Y');
});
test('refuses non-Twitch video hosts', function () { /* https://evil.example/x → InvalidArgumentException */ });
```

Feature tests in `WatchControllerTest` (fixtures from Task 2, `Http::fake` keyed by `gql.twitch.tv/*`, `usher.ttvnw.net/*`, `*.playlist.ttvnw.net/*`):
  - `master lists variants as StreamRadar URLs and sets the relay cookie`: every non-comment line matches `^/watch/live/{login}/[a-z0-9_]+\.m3u8$`, cookie `sr_relay` present; a second request makes no new usher request.
  - `master returns 404 when the channel is offline` (usher 404)
  - `master returns 403 when playback is forbidden` (fixture token with `forbidden: true`)
  - `variant relays every chunk`: each URI line starts with `/relay/v/`; no line contains `ttvnw.net` outside a `/relay/v/` path; no `Amazon` in the body (`media_ad` fixture)
  - `variant refreshes the master once when the upstream playlist is rejected`: upstream 403, then master again, then 200
  - `variant ends with ENDLIST when the channel goes offline`: upstream 404 and usher 404
  - `two sessions share one timeline but get different signatures`
  - `state reports an ad break` (after a variant request on `media_ad` that ends in ads)
  - `guests are redirected to login` for all three routes

`VideoRelayFallbackTest`:
  - no cookie → 403
  - expired → 410
  - valid → 200, and the upstream request had no `Cookie`, `Referer` or `X-Forwarded-For` headers and `User-Agent === config('relay.user_agent')`

- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter='Watch|VideoRelay'`.
- [ ] **Step 3: Extend the health check.** Add `playlist` (master and the first variant for the first live login of `category_streams`) and `chunk` (fetch the first chunk directly, expect 200) to `TwitchHealthCheck`. Then run `php artisan twitch:check`: all checks OK.
- [ ] **Step 4: Container check.** Rebuild as in Task 7 Step 4. Then, inside the container: `curl -s -o /dev/null -w '%{http_code}' 'http://localhost/relay/v/AAAAAAAAAAAAAAAAAAAAAA/9999999999/x.hls.ttvnw.net/a'`. Expected: `403`.
- [ ] **Step 5: Commit** with the message "Relay live video: token, playlists without ads, signed chunks".

---

### Task 11: Channel page with player, in-app links and nav search

**Files:**
- Create: `app/Http/Controllers/ChannelController.php`, `resources/js/pages/Channel.vue`, `resources/js/components/VideoPlayer.vue`
- Modify:
  - `app/Services/Twitch/TwitchGqlService.php` (`getChannel`), `routes/web.php`
  - `resources/js/utils/index.ts` (`channelUrl(login: string): string` = `/channel/${encodeURIComponent(login.toLowerCase())}`; `twitchChannelUrl` stays for the "Open on Twitch" link)
  - `resources/js/components/StreamCard.vue`, `StreamActions.vue`, `resources/js/pages/Tracking.vue`, `Blacklist.vue`, `History.vue` (channel links → Inertia `<Link :href="channelUrl(…)">`, no `target="_blank"`; category links unchanged)
  - `resources/js/components/AppNav.vue` (search box)
  - `resources/js/types/index.ts`, `package.json` (`npm install hls.js`)
- Test: `tests/Feature/Controllers/ChannelControllerTest.php`

**Interfaces:**
- Consumes: `TwitchGqlService` (Task 3), `ImageRelay` (Task 5), `StreamMapper`, the watch routes (Task 10), `assertNoThirdPartyImageUrls` (Task 6; move it to `tests/Pest.php` now that two files use it).
- Produces:
  - `TwitchGqlService::getChannel(string $login): ?array{id, login, display_name, description, profile_image_url, followers: int, stream: ?array{title, category: ?array{id, name}, viewers: int, started_at: string, tags: list<string>, is_mature: bool}, last_broadcast: ?array{started_at, title, category: ?string}}`. Null when `data.user` is null.
  - `GET /channel/{login}` → `channel.show`. Renders Inertia `Channel` with props `channel` (`profile_image_url` relayed), `tracked: bool` (the signed-in account's active `TrackedChannel`) and `twitchUrl: string`.
    - A login not matching `Twitch::LOGIN_PATTERN` → 404. A mixed-case login → 301 to lowercase. Unknown user → 404. `TwitchUnavailable` → 503.
  - `GET /channel?login=…` → `channel.search`: redirects to `channel.show` for a valid login, else back with error `"Not a Twitch channel name."`.
  - `VideoPlayer.vue` props `{ login: string }`, emits `offline` and `theatre(boolean)`. Behaviour:
    1. Use hls.js when `Hls.isSupported()`, else native HLS when `video.canPlayType('application/vnd.apple.mpegurl')`. Source `/watch/live/{login}/master.m3u8`; hls.js options `{ enableWorker: true, lowLatencyMode: false, liveSyncDurationCount: 3 }`.
    2. Master 404 → emit `offline`.
    3. Poll `/watch/live/{login}/state` every 2000 ms while mounted. With `ad_break`, show an overlay over the last frame: "Ad break, back in about {remaining} s", or "Ad break" when `remaining` is null.
    4. On `LEVEL_EMPTY_ERROR`, or a non-fatal network error during an ad break, call `hls.startLoad()` after 2 s. On a fatal error, rebuild the player after 3 s, at most 5 times, then show "Playback failed" with a Retry button.
    5. Quality menu: Auto plus each level's `name` (`audio_only` shown as "Audio only"). Volume and mute persist in `localStorage['player.volume']`; theatre mode persists in `localStorage['player.theatre']`; fullscreen button.
  - `Channel.vue`:
    - Header: avatar, display name, red LIVE badge, title, category name, viewers, uptime (`useNow`), tags, mature marker, a Track/Untrack button (existing routes `POST /tracking/channels` and `DELETE /tracking/channels/by-login/{login}`), and an "Open on Twitch" external link.
    - Body: the player, and beside it (`lg:` and up, unless theatre) or below it an empty `<aside>` with `data-chat-slot`, filled in Task 15.
    - Offline: a card "{name} is offline. Last live {relativeTime(last_broadcast.started_at)}: {title}".

- [ ] **Step 1: Write the failing tests:**
  - `shows a live channel` (`channel_live` fixture: `channel.stream` not null, avatar starts with `/relay/img/`, `assertNoThirdPartyImageUrls`)
  - `shows an offline channel with its last broadcast`
  - `unknown channels are 404`
  - `invalid logins are 404`
  - `mixed case redirects to lowercase`
  - `tracked reflects only the signed-in account's channels`
  - `nav search redirects to the channel`
  - `nav search rejects invalid names`
- [ ] **Step 2: Run them to verify they fail**, implement the backend, and run them to verify they pass: `php artisan test --filter=ChannelControllerTest`.
- [ ] **Step 3: Implement the Vue page, player, links and search box.** Then `npm run build`: no errors and no type errors.
- [ ] **Step 4: Manual check in the browser:**

```bash
RELAY_PHP_FALLBACK=true PHP_CLI_SERVER_WORKERS=8 php artisan serve --port=8000
```

Sign in, click a stream card, and confirm that video plays and the quality menu works. In DevTools → Network, every request goes to `localhost:8000`.

- [ ] **Step 5: Commit** with the message "Add channel page with relayed player; link channels in-app".

---

### Task 12: IRC parsing and chat events

**Files:**
- Create: `app/Services/Chat/IrcMessage.php`, `app/Services/Chat/ChatEventMapper.php`, `tests/Fixtures/chat/lines.txt` (synthetic lines, modelled on the private capture from Task 2)
- Test: `tests/Unit/Services/Chat/IrcMessageTest.php`, `tests/Unit/Services/Chat/ChatEventMapperTest.php`

**Interfaces:**
- Consumes: `ImageRelay` (Task 5).
- Produces:
  - `IrcMessage::parse(string $line): ?IrcMessage`, with readonly `array<string, string> $tags` (values unescaped: `\s` → space, `\:` → `;`, `\\` → `\`, `\r`, `\n`), `?string $prefix`, `string $command`, `list<string> $params`, `?string $trailing`. Malformed input → null.
  - `ChatEventMapper::map(IrcMessage $m): ?array`. Unknown commands, `PING` and numerics → null. Event shapes (exact keys):
    - **`PRIVMSG`:** `{type: 'message', channel, id, login, name, color: ?string, badges: list<{set, version}>, text, action: bool, emotes: list<{id, start, end, url}>, reply: ?{login, text}, ts: int}`
      - `text` has `\x01ACTION … \x01` stripped.
      - `emotes` come from the `emotes` tag, sorted by `start`. Positions are code-point indices. `url` = `ImageRelay::url("https://static-cdn.jtvnw.net/emoticons/v2/{id}/default/dark/1.0")`.
      - `ts` comes from `tmi-sent-ts`.
    - **`USERNOTICE`:** `{type: 'notice', channel, id, text: system-msg, message: ?<message event without channel>}` (`message` when trailing text exists)
    - **`CLEARMSG`:** `{type: 'delete', channel, id: target-msg-id}`
    - **`CLEARCHAT`:** with trailing login, `{type: 'clear_user', channel, login}`; without, `{type: 'clear_all', channel}`
    - **`ROOMSTATE`:** `{type: 'room_state', channel}` plus only the keys present among `slow` (int), `subs_only` (bool), `emote_only` (bool), `followers_only` (int, −1 = off), `r9k` (bool)

- [ ] **Step 1: Write the failing tests**, one per shape above, plus:

```php
test('emote positions count code points', function () {
    $m = IrcMessage::parse("@emotes=25:2-6;id=a;tmi-sent-ts=1 :u!u@u.tmi.twitch.tv PRIVMSG #chan :😀 Kappa");
    $e = app(ChatEventMapper::class)->map($m);
    expect(mb_substr($e['text'], $e['emotes'][0]['start'], $e['emotes'][0]['end'] - $e['emotes'][0]['start'] + 1))->toBe('Kappa');
});
test('escaped tag values are unescaped', function () { /* system-msg=5\sraiders\sfrom\sX → '5 raiders from X' */ });
test('malformed lines return null', function () { /* '', '@', ':only-prefix' */ });
```

- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter='IrcMessageTest|ChatEventMapperTest'`.
- [ ] **Step 3: Commit** with the message "Parse Twitch IRC into chat events".

---

### Task 13: Chat assets, recent messages, demand and endpoints

**Files:**
- Create: `app/Services/Chat/ChatAssets.php`, `RecentMessages.php`, `ChatDemand.php`, `app/Http/Controllers/ChatController.php`, `tests/Fixtures/chat/recent_messages.json` (synthetic: 3 lines)
- Modify: `app/Services/Twitch/TwitchGqlService.php` (`getBadges`), `routes/web.php`, `app/Providers/AppServiceProvider.php` (rate limiter `chat` = 60 per minute per user)
- Test: `tests/Unit/Services/Chat/ChatAssetsTest.php`, `RecentMessagesTest.php`, `ChatDemandTest.php`, `tests/Feature/Controllers/ChatControllerTest.php`

**Interfaces:**
- Consumes: `IrcMessage`, `ChatEventMapper` (Task 12), `ImageRelay` (Task 5), `TwitchGqlService::getChannel` (Task 11), fixtures `gql/badges.json` and `emotes/*.json` (Task 2).
- Produces:
  - `TwitchGqlService::getBadges(string $channelId): array{global: list<{setID, version, imageURL}>, channel: list<…>}`
  - `ChatAssets::badges(string $channelId): array<string, string>`: key `"{set}/{version}"` → relayed URL; channel overrides global. Cached 1 h per channel.
  - `ChatAssets::emotes(string $channelId): array<string, string>`: emote name → relayed URL. Cached 1 h per channel; a failed provider is skipped and cached as empty for 5 min. Precedence, last wins: FFZ global, FFZ room, BTTV global, BTTV channel+shared, 7TV global, 7TV channel. Image URLs:
    - BTTV: `https://cdn.betterttv.net/emote/{id}/1x`
    - FFZ: `urls["1"]`
    - 7TV: `"https:".data.host.url."/1x.webp"`
  - `RecentMessages::for(string $login, int $limit = 100): list<array>`: `message` and `notice` events from `https://recent-messages.robotty.de/api/v2/recent-messages/{login}?limit={limit}`, parsed via Task 12. Cached 10 s; on failure `[]`.
  - `ChatDemand::touch(string $login): void` and `ChatDemand::wanted(int $maxAge = 120): list<string>`: one cache entry `chat:demand` holding `login => unix time`, updated under `Cache::lock('chat:demand:lock', 5)`; entries older than `$maxAge` are dropped on read.
  - Routes (auth, `throttle:chat`, login pattern as in Task 10):
    - `GET /chat/{login}/bootstrap` → `chat.bootstrap`: JSON `{channel_id, badges, emotes, recent}`; 404 for an unknown channel.
    - `POST /chat/{login}/presence` → `chat.presence`: 204, calls `ChatDemand::touch`.

- [ ] **Step 1: Write the failing tests:**
  - badge keys such as `subscriber/0` map to `/relay/img/…`
  - a known BTTV global code from the fixture is in `emotes()`
  - precedence (synthetic collision: 7TV wins over BTTV, BTTV over FFZ)
  - a provider returning 500 leaves the others intact
  - `RecentMessages` parses the synthetic fixture, and returns `[]` on 500
  - `ChatDemand` expiry with `Carbon::setTestNow`
  - endpoints: guest → redirect; bootstrap JSON keys; unknown channel → 404; presence touches demand
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter='ChatAssetsTest|RecentMessagesTest|ChatDemandTest|ChatControllerTest'`.
- [ ] **Step 3: Commit** with the message "Chat emotes, badges, recent messages and demand tracking".

---

### Task 14: Reverb and the `chat:relay` worker

**Files:**
- Create: `config/reverb.php`, `config/broadcasting.php`, `routes/channels.php`, `app/Events/ChatEvents.php`, `app/Services/Chat/ChatRelay.php`, `app/Console/Commands/ChatRelayCommand.php`
- Modify:
  - `composer.json` (`composer require laravel/reverb`; `ratchet/pawl` is already there from Task 2)
  - `bootstrap/app.php` (`->withBroadcasting(__DIR__.'/../routes/channels.php')`)
  - `app/Http/Middleware/HandleInertiaRequests.php` (share `realtime: {key}` for signed-in users)
  - `.env.example` (`BROADCAST_CONNECTION=reverb`), `docker/supervisord.conf`, `docker/nginx.conf.template`
  - `app/Services/Twitch/TwitchHealthCheck.php` (`chat` check)
- Test: `tests/Unit/Services/Chat/ChatRelayTest.php`, `tests/Feature/Broadcasting/ChatChannelAuthTest.php`

**Interfaces:**
- Consumes: `ChatEventMapper` (Task 12), `ChatDemand` (Task 13).
- Produces:
  - Reverb app credentials (in both config files, never env-required):
    - `app_id = DerivedSecret::fromAppKey('reverb-app-id', 12)`
    - `key = DerivedSecret::fromAppKey('reverb-key', 20)`
    - `secret = DerivedSecret::fromAppKey('reverb-secret', 40)`
  - Reverb server on `127.0.0.1:8080`; `allowed_origins` `['*']`, since private-channel auth is the guard.
  - The broadcasting `reverb` connection publishes to `http://127.0.0.1:8080`. The default connection is `env('BROADCAST_CONNECTION', 'reverb')`; `phpunit.xml` keeps `null`.
  - `routes/channels.php`: `Broadcast::channel('chat.{login}', fn (User $user, string $login) => preg_match(Twitch::LOGIN_PATTERN, $login) === 1)`.
  - `ChatEvents implements ShouldBroadcastNow`: constructor `(public string $login, public array $events)`; `broadcastOn()` → `new PrivateChannel("chat.{$login}")`; `broadcastAs()` → `'chat'`; `broadcastWith()` → `['events' => $events]`.
  - `ChatRelay` (no sockets inside, so it can be unit tested):
    - `handshake(): list<string>` → `CAP REQ :twitch.tv/tags twitch.tv/commands`, `NICK justinfan{random 1000–99999}`
    - `reconcile(array $wanted, array $joined, int $maxJoins = 10): array{join: list<string>, part: list<string>}`: joins sorted, at most `$maxJoins`
    - `joinCommands(list<string> $logins): list<string>` and `partCommands(…)`: one command per up to 10 channels, `JOIN #a,#b`
    - `receive(string $frame): list<string>`: splits on `\r\n` and returns the lines to send back (`PING :x` → `PONG :x`). Mapped events are buffered per channel; `RECONNECT` sets `reconnectRequested()`.
    - `flush(): void`: dispatches `ChatEvents` per channel in chunks whose JSON is at most 8000 bytes, then clears the buffers.
    - `reconnectRequested(): bool`
  - `chat:relay` connects with Pawl to `wss://irc-ws.chat.twitch.tv:443` (header `User-Agent: config('relay.user_agent')`):
    - Every 5 s: reconcile against `ChatDemand::wanted()`.
    - Every 250 ms: `flush()`.
    - On close or a reconnect request: reconnect with backoff 1, 2, 4, 8, 16, 30 s, then rejoin everything wanted.
    - SIGTERM → clean exit.
  - supervisord programs (both `user=www-data`, `autorestart=true`, stdout/stderr like the existing ones):
    - `reverb`: `php /app/artisan reverb:start --host=127.0.0.1 --port=8080`
    - `chat-relay`: `php /app/artisan chat:relay`
  - nginx:
    ```nginx
    location /app/ {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_read_timeout 3600s;
    }
    ```
  - `TwitchHealthCheck` `chat` check: connect, join the live channel from the `playlist` check, and pass on any `PRIVMSG` or `ROOMSTATE` within 10 s.

- [ ] **Step 1: Write the failing tests:**
  - `reconcile` joins missing, parts unwanted, caps joins
  - `joinCommands` groups ten per line
  - `receive` answers PING
  - `receive` buffers a PRIVMSG, and `flush` dispatches `ChatEvents` (`Event::fake`) with login and events
  - `flush` splits batches over 8000 bytes into two events
  - RECONNECT sets the flag
  - the handshake nick matches `/^NICK justinfan\d+$/`
  - `ChatChannelAuthTest`, with `config(['broadcasting.default' => 'reverb'])`:
    - a signed-in user posting `channel_name=private-chat.twitch` with a socket ID to `/broadcasting/auth` gets 200 and an `auth` key
    - `private-chat.a-b` gets 403
    - a guest gets 403 or a redirect
  - the shared prop `realtime.key` equals `config('reverb.apps.apps.0.key')` for signed-in users
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter='ChatRelayTest|ChatChannelAuthTest'`.
- [ ] **Step 3: Run the live check.** `php artisan twitch:check`: `chat` is OK.
- [ ] **Step 4: Commit** with the message "Relay anonymous Twitch chat through Reverb".

---

### Task 15: Chat panel on the channel page

**Files:**
- Create: `resources/js/echo.ts`, `resources/js/utils/chat.ts`, `resources/js/components/ChatPanel.vue`, `resources/js/components/ChatLine.vue`
- Modify: `package.json` (`npm install laravel-echo pusher-js`), `resources/js/types/index.ts` (`ChatEvent` union matching Task 12 shapes), `resources/js/pages/Channel.vue` (put `<ChatPanel :login>` in the chat slot)

**Interfaces:**
- Consumes: the Task 12 event shapes, `chat.bootstrap` and `chat.presence` (Task 13), the private channel `chat.{login}` with event `.chat` (Task 14), the shared prop `realtime.key`.
- Produces:
  - `getEcho(key: string): Echo<'reverb'>` (singleton):
    - `broadcaster: 'reverb'`, `wsHost: location.hostname`, `wsPort` and `wssPort` = `Number(location.port) || (location.protocol === 'https:' ? 443 : 80)`, `forceTLS: location.protocol === 'https:'`, `enabledTransports: ['ws', 'wss']`
    - `authEndpoint: '/broadcasting/auth'`, with the CSRF token from `meta[name=csrf-token]`
  - `tokenize(text: string, twitchEmotes: {start, end, url}[], thirdParty: Record<string, string>): ({kind: 'text', value: string} | {kind: 'emote', name: string, url: string})[]`. It splits by code points (`Array.from`), then matches whitespace-separated words of the text parts against `thirdParty`.
  - `ChatPanel.vue`:
    1. On mount: GET bootstrap, show `recent`, POST presence now and every 30 s, subscribe.
    2. Keep at most 300 messages.
    3. Handle events: `delete` removes by ID; `clear_user` removes that login's messages; `clear_all` empties the list; `room_state` updates chips (Slow N s, Sub-only, Emote-only, Followers-only).
    4. Auto-scroll unless the user has scrolled up, then show a "More messages below" button.
    5. On unmount: leave the channel and clear the timers.
    6. No input box.
  - `ChatLine.vue`:
    - badges as 18 px images from the bootstrap map; name in its `color`; `action` messages in italics in that colour; reply context in a muted line.
    - text via `tokenize` and `{{ }}` only; notices as a muted full-width line.

- [ ] **Step 1: Implement, then run `npm run build`.** Expected: no errors and no type errors.
- [ ] **Step 2: Manual check.** Use `RELAY_PHP_FALLBACK=true`, `php artisan reverb:start` and `php artisan chat:relay` in separate terminals, next to `php artisan serve` (as in Task 11). Open a busy channel and confirm:
  - messages appear within a few seconds;
  - BTTV and 7TV emotes render as images;
  - every request, WebSocket included, goes to localhost.
- [ ] **Step 3: Commit** with the message "Show relayed live chat on the channel page".

---

### Task 16: Alert links to the in-app channel page

**Files:**
- Modify: `app/Services/AlertTemplateValidator.php`, `app/Services/AlertTemplateRenderer.php`, `app/Services/Notifications/AlertPresenter.php`, `resources/js/utils/alertTemplate.ts`
- Test: `tests/Unit/Services/AlertPresenterTest.php` (extend), `tests/Unit/Services/AlertTemplateRendererTest.php` (create if absent)

**Interfaces:**
- Produces:
  - `AlertTemplateValidator::FIELDS['watch_url'] = ['label' => 'StreamRadar URL', 'description' => 'Link to the channel in StreamRadar']`. Its sample value is `https://streamradar.example/channel/sample`.
  - `AlertTemplateRenderer::LINK_FIELDS = ['url', 'watch_url']`: these are not percent-encoded inside links. `resources/js/utils/alertTemplate.ts` gets the same list instead of its `b.field !== 'url'` check.
  - `AlertPresenter::twitchUrl(Stream $s): string` (today's `url()` body).
  - `AlertPresenter::watchUrl(Stream $s): string` = `rtrim(config('app.url'), '/').'/channel/'.rawurlencode(strtolower($login))` for a valid login, else `twitchUrl()`.
  - `AlertPresenter::appUrlIsPublic(): bool`: false for hosts `localhost`, `*.localhost`, `127.0.0.0/8`, `::1` and `0.0.0.0`.
  - `AlertPresenter::url(Stream $s): string` (the default click link) = `watchUrl` if `appUrlIsPublic()`, else `twitchUrl`.
  - Renderer values: `url` → `twitchUrl`, `watch_url` → `watchUrl`.

- [ ] **Step 1: Write the failing tests:**
  - with `app.url` `https://radar.example.com`: the default click is `https://radar.example.com/channel/{login}`, and the `{url}` field is still `https://www.twitch.tv/{login}`
  - with `http://localhost:8080`: the default click is twitch.tv, and `{watch_url}` is `http://localhost:8080/channel/{login}`
  - `watch_url` inside a link template is not percent-encoded
  - `appUrlIsPublic` cases: `localhost`, `foo.localhost`, `127.0.0.1`, `[::1]` and `0.0.0.0` are false; `192.168.1.5` and `radar.example.com` are true
- [ ] **Step 2: Run them to verify they fail**, implement, and run the whole suite to verify it passes: `php artisan test`.
- [ ] **Step 3: Commit** with the message "Alerts can link to the in-app channel page".

---

### Task 17: Content-Security-Policy, self-hosted font and flags

**Files:**
- Create: `app/Http/Middleware/ContentSecurityPolicy.php`, `resources/images/flags/*.svg` (4×3 SVGs from the `flag-icons` package, MIT, for each country in `LanguageFlag.vue`'s map) and `resources/images/flags/LICENSE`
- Modify: `bootstrap/app.php` (append to `web`), `app/Providers/AppServiceProvider.php` (`Vite::useCspNonce()` in `boot`), `resources/views/app.blade.php` (drop both `fonts.bunny.net` lines; inline script gets `nonce="{{ Vite::cspNonce() }}"`), `package.json` (`npm install @fontsource/inter`), `resources/js/app.ts` (import `@fontsource/inter/{400,500,600,700}.css`), `resources/js/components/LanguageFlag.vue` (URLs from `import.meta.glob('../../images/flags/*.svg', { eager: true, query: '?url', import: 'default' })`)
- Test: `tests/Feature/Security/ContentSecurityPolicyTest.php`

**Interfaces:**
- Produces this header on every web response, unless `Vite::isRunningHot()` (with `{host}` = the request host, port included):

```
default-src 'self'; script-src 'self' 'nonce-{nonce}'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; media-src 'self' blob:; connect-src 'self' ws://{host} wss://{host}; font-src 'self'; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'
```

- [ ] **Step 1: Write the failing tests:**
  - `/login` has the header, and its nonce equals the `nonce` attribute of the inline theme script
  - `/login` HTML contains neither `fonts.bunny.net` nor `flagcdn.com`
  - no header when a Vite hot file exists (`Vite::useHotFile()` pointing to a temporary existing file)
- [ ] **Step 2: Run them to verify they fail**, implement, and run them to verify they pass: `php artisan test --filter=ContentSecurityPolicyTest`. `grep -rn "bunny.net\|flagcdn" resources app`: no output. `npm run build`: OK.
- [ ] **Step 3: Commit** with the message "Lock the browser to StreamRadar's origin; self-host font and flags".

---

### Task 18: README and end-to-end container check

**Files:**
- Modify: `README.md`, `.env.example`
- Create: `scripts/smoke/watch.mjs` (Playwright; run by hand, not in CI)

**Interfaces:**
- Consumes everything above.
- Produces:
  - README changes:
    - Remove "1. Connect your Twitch account" and renumber the steps.
    - Under "What it does", add **Watch** (player and chat inside StreamRadar; Twitch only sees your server).
    - New section **"How watching works"**:
      - it uses Twitch's public website API, which is unofficial and against Twitch's terms, and can break when Twitch changes it;
      - ads are removed when Twitch marks them;
      - bandwidth per viewer: about 3.4 Mbit/s at 720p60 and 8.5 Mbit/s at 1080p60;
      - the Settings → Twitch connection test.
    - Under "Behind a TLS reverse proxy", add the WebSocket upgrade requirement for `/app/`, with an nginx and a Caddy example.
    - Tech stack: add Reverb, hls.js and the relay.
  - `scripts/smoke/watch.mjs <baseUrl> <email> <password> <login>`:
    1. Sign in and open `/channel/<login>`; wait up to 30 s for `video.currentTime > 5`.
    2. Wait for at least 1 chat line.
    3. Collect every request URL and console message.
    4. Exit 1 if any request host differs from the base URL's, or if any console message contains `Content-Security-Policy`.

- [ ] **Step 1: Write the README changes and the smoke script.**
- [ ] **Step 2: Run the full container check**

```bash
docker build -t streamradar:phase1 .
docker run -d --name sr-p1 -p 8080:80 -e APP_KEY="base64:$(openssl rand -base64 32)" streamradar:phase1
docker exec sr-p1 php artisan twitch:check
docker exec sr-p1 php artisan user:create --admin --name=Smoke --email=smoke@example.test --password=smoke-password-123
LIVE=$(curl -s https://gql.twitch.tv/gql -H 'Client-Id: kimne78kx3ncx6brgo4mv6wki5h1ko' -H 'Content-Type: application/json' --data '{"query":"query{ game(id:\"509658\"){ streams(first:1){ edges{ node{ broadcaster{ login } } } } } }"}' | python3 -c 'import json,sys;print(json.load(sys.stdin)["data"]["game"]["streams"]["edges"][0]["node"]["broadcaster"]["login"])')
node scripts/smoke/watch.mjs http://localhost:8080 smoke@example.test smoke-password-123 "$LIVE"
docker rm -f sr-p1
```

Expected: `twitch:check` prints OK for `graphql`, `playback_token`, `playlist`, `chunk` and `chat`; the smoke script exits 0.

- [ ] **Step 3: Run the whole suite and the formatter.** `php artisan test`: PASS. `vendor/bin/pint --test`: PASS.
- [ ] **Step 4: Commit** with the message "Document watching; add end-to-end smoke check".
