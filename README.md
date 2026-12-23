<p align="center">
  <img src="public/images/logo.png" alt="StreamRadar" width="500">
</p>

<p align="center">A self-hosted dashboard for monitoring Twitch streams. Follow categories and channels, filter by language and viewers, get alerts via ntfy, e-mail, Discord, Telegram or webhooks.</p>

<p align="center">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-AGPL--3.0-blue" alt="License: AGPL-3.0"></a>
</p>

## Why

Twitch lets you follow categories, but it won't notify you when a new stream goes live in one. **There's no way to say "tell me when someone starts streaming this game in English with more than 50 viewers."** You're left refreshing the category page manually and scrolling through hundreds of streams.

StreamRadar watches the categories and channels you pick, checks for new streams automatically, and alerts you via ntfy, e-mail, Discord, Telegram or any webhook when something matches your conditions — language, viewer count, keywords, you name it. Self-hosted, private, no account needed.

## What it does

- **Follow categories** — follow Twitch game categories (e.g. "Just Chatting", "Fortnite")
- **Follow channels** — follow specific Twitch channels regardless of what they stream
- **Watch** — open any live stream in StreamRadar with its chat, read-only. Video, chat and images are relayed by your server, so Twitch only ever sees your server, never your browser. On channels that keep past broadcasts you can **rewind** a live stream, with the chat of that moment
- **Channel pages like Twitch** — a big player with chat on the right (collapsible), the channel's info and **Follow** button below it, and **Home**, **About**, **Schedule**, **Videos** and **Clips** tabs. **Theatre mode** (the player button or Alt+T, Esc to leave) hides everything but the player and chat
- **Miniplayer** — leave a playing stream, past broadcast or clip and it plays on in the corner; click it to go back. **Settings → Player** turns it off
- **Past broadcasts and clips** — play a past broadcast (VOD) with **chapters**, preview pictures on the seek bar, **playback speed** and a read-only **chat replay** that follows the player, or open a clip; both have the channel's **Follow** button. A past broadcast opens where you stopped, on any device. Category pages get a **Clips** tab next to **Live**
- **Browse** — top categories, category pages with language and tag filters (and a **Follow** button), and search for live streams, channels and categories. Your block list applies to all of it; a block listed channel's page still opens, with a note and a **Remove from block list** button
- **Following** — **Live** shows your followed channels that are live and the past broadcasts you can **continue watching**, **Videos** their newest past broadcasts, highlights and uploads, **Categories** your followed categories with their matching streams (and an **All categories** view of every stream the radar keeps, with sorting, grouping and filtering), and **Channels** your followed channels
- **Alerts** — get notified when streams go live via ntfy, e-mail, Discord, Telegram, or generic webhook. **Don't alert if** keeps a rule quiet by title, tag or channel (reruns, for example), and **presets** hold settings you use in several rules
- **Chat settings** — text size and spacing, timestamps, 7TV, BetterTTV and FrankerFaceZ emotes and badges, hidden phrases, highlights, and how deleted messages look (**Settings → Chat**)
- **Blocked** — block channels, keywords (optionally as whole words, with exact capitals or as regular expressions), or tags from appearing in results
- **Dark / Light mode** — system-aware theme with manual toggle
- **Pin streams** — pin your favorites to the top
- **Export / Import** — administrators can back up and restore the installation's settings and their own account: followed categories and channels, filters, block list, alerts, presets and destinations. Passwords and tokens, history and watch positions are not included
- **Self-hosted** — your data stays on your machine, SQLite database, no account at another service required. Your server reads public data from Twitch, from 7TV, BetterTTV, FrankerFaceZ and Chatterino for chat, and from twitchtracker.com if you filter by average viewers

---

https://github.com/user-attachments/assets/fc9bbc7b-7b03-4267-8387-af9e16e64329

---

## Installation

StreamRadar runs from a published Docker image.

```bash
mkdir streamradar && cd streamradar
curl -fsSL https://raw.githubusercontent.com/Lur1fa/StreamRadar/main/docker-compose.yml -o docker-compose.yml
echo "APP_KEY=base64:$(openssl rand -base64 32)" >> .env
docker compose up -d
```

Open **http://localhost:8080** in your browser. The database and migrations are set up on first start; your data lives in `./database`.

**`APP_KEY` is required.** It encrypts the stored secrets (SMTP password, alert destination credentials) and the relay and chat secrets are derived from it. Back it up as well as `./database`: a different key makes those secrets unreadable. StreamRadar refuses to start without it.

Keep `.env` readable only by you (`chmod 600 .env`), and store the key and the database backups in different places: whoever has both can read the stored secrets.

**Mount the folder, not the file.** With a volume of your own, mount a folder to `/app/database`. If only `database.sqlite` is mounted, SQLite's `-wal` file stays inside the container, and what it holds is lost when an update replaces the container. The log warns about this at the start.

**Backing up the database.** SQLite runs in WAL mode, so recent writes can sit in `database.sqlite-wal` (and `-shm`) next to the main file. A file-copy backup must include those files, or take a consistent copy with `sqlite3 database/database.sqlite ".backup backup.sqlite"`. Tuning through the environment: `DB_BUSY_TIMEOUT` (ms), `DB_JOURNAL_MODE`, `DB_SYNCHRONOUS`, `DB_TRANSACTION_MODE`.

**Create the first administrator.** StreamRadar requires a login and ships with no default account. On first start it prints a one-time setup token to the container log:

```bash
docker compose logs streamradar        # look for "Setup token:"
# or generate a fresh one at any time:
docker compose exec streamradar php artisan auth:setup-token
```

Open the app, go to the setup page, and paste the token to create your admin account. Prefer the command line? Run `docker compose exec streamradar php artisan user:create --admin`.

**Access from other devices.** By default the container is published on `127.0.0.1` only. To expose it on your LAN set `APP_BIND=0.0.0.0` in `.env`.

**Behind a TLS reverse proxy** set both of these in `.env`, then run `docker compose up -d`:

```
APP_URL=https://streamradar.example.com
TRUSTED_PROXIES=172.16.0.0/12
```

The proxy must set `X-Forwarded-For` itself, otherwise visitors can choose the address that login throttling and logs see. Chat uses a WebSocket on `/app/`, so the upgrade headers must be passed through too. nginx:

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;   # the published port of the container
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $remote_addr;   # replaces what the visitor sent
    proxy_set_header X-Forwarded-Proto $scheme;
}

location /app/ {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 3600s;
}
```

Caddy does both by default:

```
streamradar.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

With an `https://` `APP_URL`, every link and redirect (including the SSO callback address) is built from that URL and the session cookie is marked `Secure`, so the app is only usable through that address, not by IP over plain HTTP. If nothing else on that host name uses plain HTTP, on any port, `HSTS_MAX_AGE=31536000` makes browsers refuse it for a year. `TRUSTED_PROXIES` (IPs or CIDR ranges of your proxy) lets the app see the real client IP for login throttling and logs.

### Testing an unreleased image

`:latest` and the version tags (for example `:2.0.0`) are releases. Two more tags exist for trying changes before they ship:

- `:main` is rebuilt on every merge to `main`.
- `:sha-<short commit>` is a fixed copy of each of those builds. It uses the 7-character short SHA, for example `:sha-1a2b3c4`.

To try one, set the image in `.env`, then pull and restart:

```bash
echo "STREAMRADAR_IMAGE=ghcr.io/lur1fa/streamradar:main" >> .env
docker compose pull && docker compose up -d
```

To go back, remove that line (or set it to a release tag) and run the same two commands.

A maintainer can publish any branch from **Actions → docker-publish → Run workflow**; it is tagged `:<branch-name>` with `/` replaced by `-`.

**Back up first.** An unreleased image may run a database migration that cannot be undone, so going back to a release afterwards can fail. Copy `./database` (including the `-wal` and `-shm` files) and your `APP_KEY` as described under *Backing up the database* above.

---

## Getting started

StreamRadar needs no Twitch account and no API keys.

### 1. Follow your first category

1. Open **Following** in the top bar and switch to **Categories**
2. Click **Follow a category** and type a category name (e.g. "Just Chatting")
3. Click **Follow** next to it (or press Enter for the highlighted one)
4. StreamRadar will immediately fetch live streams for that category

You can also open a category from **Browse** or search and click **Follow** on its page.

### 2. Follow a specific channel

1. On the **Following** page, switch to **Channels**
2. Type a channel login (e.g. "shroud") and click **Follow**
3. Their stream will appear under Following whenever they're live

### 3. Set up alerts (optional)

1. Open **Alerts** from the account menu (top right) or the bell in the top bar
2. Click **New Alert**
3. Configure what you want to be notified about
4. Choose where it goes: Discord, e-mail, Telegram, ntfy and/or Webhook

Add the destinations under **Settings → Notifications** first. A rule sends to every enabled destination of each type it has switched on.

**Don't alert if** keeps a rule quiet when the title contains a word, a Twitch tag matches, or the stream is from a channel you name. Capitals and fancy letters make no difference, and **Try a title** shows what a title would do.

Settings you use often can be kept as a preset (**Alerts → Presets**) and added to any rule, such as "No reruns". A rule gets a copy, so changing the preset later leaves the rule as it is.

Followed channels and alerts work as before. Alerts can include a `{watch_url}` field that links to the channel page inside StreamRadar.

---

## How watching works

Click a live stream to open `/channel/<login>`: the player and the chat run inside StreamRadar. Your browser talks only to your StreamRadar server; it never contacts Twitch, a CDN or any other third-party host (a Content-Security-Policy enforces this, and the font and flag images are self-hosted).

- **Channel page.** **Home** shows recent broadcasts, popular clips of the week and the About section; **About** shows the channel's description, panels and social links; **Schedule** (only for channels that publish one) lists upcoming streams by day in your local time. About and the Home rows load after the player, so a slow Twitch never holds up the stream. Panel images are relayed like every other image, and links open in a new tab. Theatre mode and the collapsed chat are remembered per browser, for channels, past broadcasts and clips together; leaving the page brings the top bar back.
- **Unofficial API.** StreamRadar reads Twitch's public website API (anonymously, without developer keys). That API is unofficial, using it is against Twitch's terms, and it can break whenever Twitch changes it.
- **Ads.** Ads are avoided by asking Twitch for the stream as other player types, popout first, and moving to the next type when one shows an ad or cannot be fetched (a skipped type is retried after an hour). The order is configurable under **Settings → Admin settings → Twitch connection**. Ad chunks are always removed, so the picture freezes for the second or so a switch takes, and for the whole break if every type shows ads. This is best effort: an unrecognised playlist plays as Twitch sends it, ads included.
- **Rewinding.** While Twitch records a broadcast, its live stream has a seek bar back to the start of the recording. Chat then shows the messages of that moment, and **Go live** takes you back. Channels that don't keep past broadcasts can't be rewound.
- **Average viewers.** Filters and alert rules by average viewers ask twitchtracker.com about each channel, at most once a day. If it doesn't answer, the current viewer count is used.
- **Player shortcuts.** Space or K play/pause, M mute, F fullscreen, Up/Down volume, Left/Right seek 10 s (videos, and live streams that can be rewound), < > playback speed (videos only), Alt+T theatre mode, Esc closes the menu, then leaves theatre mode. Hover a control to see its shortcut. The single keys (K, M, F, < and >) can be turned off under Settings, Player. The quality menu also has a **Video stats** panel (resolution, bitrate, buffer, latency, dropped frames, source) that is remembered per browser.
- **Chat.** Chat is read-only. One anonymous connection, held by the server, joins every watched channel, and chat is fanned out to browsers through Laravel Reverb. Scrolling up pauses chat and shows how many messages came in since; click that button or scroll back down to resume.
- **Bandwidth.** Each viewer's video passes through the server, so traffic is about the stream bitrate times the number of viewers, both in from Twitch and out to the viewers: roughly 3.4 Mbit/s per viewer at 720p60 and 8.5 Mbit/s at 1080p60.
- **Past broadcasts and clips.** The **Videos** tab lists a channel's videos (past broadcasts, highlights or uploads, with a type filter), and a VOD page (`/videos/<id>`) plays one in the channel page's layout, with chat replay beside it; seeking jumps the chat to the new position. Chapters are the broadcast's category changes; **Settings → Player** can also split the seek bar at them. Parts that Twitch muted are dashed on the bar. Preview pictures come from Twitch through the relay and are missing while a broadcast is still being recorded. The **Clips** tab lists the channel's most-viewed clips (the last week by default, or pick a period), and `/clip/<slug>` plays one in the same player and layout, with chat replay while Twitch still has the past broadcast. Chat replay is fetched from Twitch on demand. Subscriber-only or deleted videos show a message instead of a player. VODs are not ad-filtered. Past-broadcast and clip links stay valid for 6 hours, so a page left open can be paused and resumed.
- **Captions.** A captions button appears when the broadcaster sends captions. Your browser remembers whether you turned them on.
- **Bandwidth for VODs and clips.** Their video passes through the server too, in from Twitch's CDN and out to the viewer. A VOD can be watched at full source quality (several Mbit/s, like a live stream), and seeking or scrubbing fetches more data, so VODs can be heavy on a small server or a metered connection. Clips are short MP4 files and cost much less.
- **Browsing.** Browse, category (Live and Clips) and search pages read the same unofficial API, anonymously and from your server. Images (box art, thumbnails, avatars) are relayed too. Lists show up to 100 items, the most Twitch serves without its website's integrity check. "Load more" reveals 30 at a time from that one page, after your block list is applied.
- **Connection test.** **Settings → Admin settings → Twitch connection** checks the whole chain: GraphQL, playback token, playlist, video chunk and chat. `php artisan twitch:check` runs the same checks.

---

## Notifications

Each account keeps a list of destinations under **Settings → Notifications**: click **Add Destination**, pick the type, and fill in its fields. You can have several of the same type (two ntfy topics, say), switch each on or off, and send a test alert from the list.

| Type | Fields |
|------|--------|
| **ntfy** | Server URL and topic. For a protected topic, an access token (sent as `Authorization: Bearer`) or a username and password (Basic). Optional title prefix. |
| **Webhook** | Method (POST, PUT, PATCH), URL, query parameters, headers, and authentication (none, Basic or Bearer token). Each batch of alerts is sent as JSON (`{"event": "stream.alerts.batch", "count": …, "alerts": […]}`). Works with Zapier, Make or your own endpoint. |
| **E-mail** | One or more recipient addresses and an optional subject prefix. Sent through the mail server an admin sets up under **Settings → Admin settings → Mail server**. |
| **Telegram** | Bot token from [@BotFather](https://t.me/BotFather) and your chat ID (send `/start` to the bot; [@userinfobot](https://t.me/userinfobot) tells you the ID). |
| **Discord** | A [webhook URL](https://support.discord.com/hc/en-us/articles/228383668) from your server. |

Credentials never go in a URL: use the access token or username/password fields (ntfy) or **Authentication** (webhook). Upgrading turns the old e-mail, Discord, Telegram and Webhook settings into destinations; a webhook that used the ntfy format becomes an ntfy destination, and the alert rules that sent to it send to ntfy.

---

## Automatic syncing

StreamRadar automatically refreshes stream data. An admin sets the sync frequency under **Settings → Admin settings → Background sync** (default: every 5 minutes). The number of categories one account can follow can be limited there too; there is no limit by default.

Syncing runs inside the container; there is nothing to set up.

To sync one category now, open it and use **Filters → Sync now**. **Settings → Your streams → Sync now** refreshes everything your account follows. To sync every account at once, run `php artisan streams:sync --force`.

---

## Security

Authentication is always required — there is no open mode and no default password.

**Accounts and roles.** Each person has their own account with one of two roles:

- **user** — their own streams, followed categories and channels, alerts, block list and history, their own default filters, and their own alert destinations (ntfy, webhook, e-mail, Telegram, Discord).
- **admin** — the same for their own account, plus the installation: Twitch connection settings, background sync, SMTP server, backup, and user management.

**Each account has its own data.** Followed categories and channels, alerts, block list, history and the stream list belong to the account that created them; no account sees or changes another account's. Alerts are delivered to the destinations of the account that owns the alert. Twitch is still asked only once per category in each sync, however many accounts follow it. Deleting an account deletes its data.

Because every account can follow categories and outbound alert destinations, only give accounts to people you trust with that: each followed category costs Twitch requests (an admin can limit how many an account follows), e-mails go out through your SMTP server, and webhooks can reach the hosts listed in `WEBHOOK_ALLOWED_HOSTS`.

**Upgrading from a version with shared data.** Everything that existed goes to the oldest administrator account; other accounts start empty. If you use a different account day to day (for example one created by single sign-on), move the data to it:

```bash
php artisan user:move-data old-admin@example.com you@example.com
```

The command lists what it will move and asks before doing it. It refuses if the target account already has followed categories, alerts or other data of its own, unless you add `--replace`, which deletes that data first.

Admins manage accounts under **Users**, or from the command line (`user:create`, `user:password`, `user:role`, `user:list`, `user:delete`). The last administrator can never be demoted, disabled or deleted, so you cannot lock yourself out.

**Upgrading an older `docker-compose.yml`.** An update replaces the image, not your compose file. For the reduced privileges, copy `security_opt`, `cap_drop` and `cap_add` from the current [docker-compose.yml](docker-compose.yml) into yours.

**Upgrading to the Twitch frontend (chat).** An existing host `.env` copied from an older `.env.example` may contain `BROADCAST_CONNECTION=log`, which silently disables live chat. Remove that line or set `BROADCAST_CONNECTION=reverb`, then run `docker compose up -d`.

**First administrator.** Created with the one-time token from `php artisan auth:setup-token` (printed automatically on first Docker start) on the `/setup` page, or directly with `php artisan user:create --admin`. No credentials are ever shipped or defaulted.

**Single sign-on (optional).** StreamRadar speaks OpenID Connect (authorization-code flow with PKCE). Point it at Authentik, Keycloak, Entra ID, Google, etc. with a few environment variables:

```dotenv
OIDC_ENABLED=true
OIDC_ISSUER=https://auth.example.com/application/o/streamradar/
OIDC_CLIENT_ID=...
OIDC_CLIENT_SECRET=...
# optional: map an IdP group to the admin role
OIDC_ADMIN_CLAIM=groups
OIDC_ADMIN_VALUES=streamradar-admins
```

Group mapping only works if the provider sends the claim. If it needs its own scope (Authelia: `groups`), request it with `OIDC_SCOPES="openid profile email groups"` and allow that scope on the client. The role is re-evaluated on every sign-in.

> **Note:** only people who already have an account can use SSO. With `OIDC_AUTO_PROVISION=true`, everyone your provider lets sign in gets a regular StreamRadar account on their first sign-in, so limit who may use this client at the provider. Installations that used SSO before this was off by default keep it on.

The very first account is an exception: it is created without this when the role mapping or `OIDC_FIRST_USER_ADMIN=true` makes it an administrator. Admins can also switch this on the **Users** page; once they have, the switch there counts and the variable is ignored. Accounts that already exist are kept. To add someone, create the account on the Users page with the e-mail address they have at the provider; the password can be left empty for an account that signs in with SSO only.

The redirect URI is `https://your-host/auth/oidc/callback`. SSO is additive: local password login stays available (set `AUTH_LOCAL_LOGIN=false` to require SSO), and the `user:*` commands always work, so an unreachable identity provider never locks admins out.

To let in only certain e-mail domains, set `OIDC_ALLOWED_EMAIL_DOMAINS=example.com`. The provider has to confirm the address (`email_verified`), otherwise the sign-in is refused.

**Lockout protection.** Failed logins are rate-limited per IP, with a progressive lockout per account and IP, so failures from elsewhere don't lock you out. An account is locked for everyone only after 100 failures in a day. `php artisan user:password` ends a lockout, and also enables the account again if an administrator had disabled it. Passwords are bcrypt-hashed with a configurable minimum length (`AUTH_PASSWORD_MIN_LENGTH`, default 12).

**Sessions.** A session ends after 2 hours without activity (`SESSION_LIFETIME`, in minutes), 30 days after signing in (`AUTH_SESSION_MAX_DAYS`, 0 turns this off), and as soon as the account is disabled.

**Secrets.** SMTP passwords and every destination's credentials (tokens, passwords, webhook URLs, header and query values) are encrypted at rest, never sent to the browser (only a mask is shown) and never included in exports.

**Outbound webhooks.** ntfy, webhook and Discord URLs are validated against SSRF: they must resolve to public addresses, with no redirects and a response-size cap. To target a self-hosted endpoint on your LAN (e.g. ntfy), allow its exact hostname via `WEBHOOK_ALLOWED_HOSTS=ntfy.home.lan`.

**More settings.** `.env.example` lists every environment variable for sign-in, single sign-on and webhooks with its default.

**Log.** Sign-ins, account changes and backups are logged with the account id and IP address. Read them with `docker compose logs streamradar`; `LOG_CHANNEL=stack` writes to a file inside the container instead.

**Production hardening.** Keep `APP_ENV=production` and `APP_DEBUG=false` (the app forces both off if misconfigured). Developer tooling (Inertia DevTools) is disabled unless explicitly enabled and is never active in production; its endpoints additionally require an admin session.

---

## Tech stack

- **Backend:** Laravel 13, PHP 8.6, SQLite
- **Frontend:** Vue 3, Inertia.js 3, Tailwind CSS v4, TypeScript
- **Icons:** Lucide
- **Watching:** Twitch web GraphQL API, nginx relay for video and images, hls.js, Laravel Reverb and Echo for chat
- **Deployment:** Docker (nginx + PHP-FPM + scheduler + Reverb + chat relay worker in one container)

## Commands

Run them inside the container: `docker compose exec streamradar php artisan <command>`.

| Command | Description |
|---------|-------------|
| `php artisan streams:sync --force` | Sync the streams of every account now. Without `--force` it does nothing while automatic syncing is off or not due yet |
| `php artisan twitch:check` | Check the connection to Twitch: GraphQL, playback token, playlist, video chunk and chat |
| `php artisan auth:setup-token` | Print a one-time token to create the first admin on `/setup` |
| `php artisan user:create --admin` | Create a user account (admin or user) |
| `php artisan user:password <email>` | Set a new password, end a lockout and enable the account again if it was disabled. To keep someone out, disable the account again afterwards |
| `php artisan user:role <email> <role>` | Change an account's role |
| `php artisan user:list` | List accounts |
| `php artisan user:move-data <from> <to>` | Move one account's followed categories and channels, alerts, block list, history, watch positions, alert presets and alert destinations to another account |
| `php artisan user:delete <email>` | Delete an account |

## License

[GNU Affero General Public License v3.0](LICENSE). Based on the original StreamRadar by stmn, released under the MIT License; its notice is kept in [NOTICE](NOTICE).
