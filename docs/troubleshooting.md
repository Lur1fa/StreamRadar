# Troubleshooting

Start with the log. StreamRadar writes its messages and errors there:

```bash
docker compose logs --tail 100 streamradar
```

## It doesn't start

**`APP_KEY is missing. Add it to .env.`** Create the key in the folder with your `docker-compose.yml`, then start again. If you already had data, use your old key instead: a new one can't read the stored secrets.

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)" >> .env
docker compose up -d
```

**An error about `env_file`.** Compose is older than 2.24. `docker compose version` shows yours.

**`exec format error`.** The machine isn't x86-64. There is no ARM image, so a Raspberry Pi or an ARM server can't run it.

**The port is already in use.** Set another one in `.env`, such as `APP_PORT=8090`, and run `docker compose up -d`.

## I can't open it or sign in

**It opens on the server but not from other devices.** The port is published on `127.0.0.1` only. See [Access from other devices](installation.md#access-from-other-devices).

**It redirects to another address, or signing in doesn't hold.** `APP_URL` starts with `https://`, so the app only works through that address. Open it there, or correct `APP_URL`.

**It can't be reached since the VPN container restarted.** StreamRadar has lost the shared network. Run `docker compose restart streamradar`.

**There is no setup token in the log, or it has expired.** Print a new one. This only works while there is no account:

```bash
docker compose exec streamradar php artisan auth:setup-token
```

**I forgot my password, or the account is locked.**

```bash
docker compose exec streamradar php artisan user:password you@example.com
```

**`502 Bad Gateway` instead of a page.** The web server can't reach PHP, or your reverse proxy can't reach StreamRadar. If it lasts, run `docker compose restart streamradar`. If PHP is the cause, the reason is in a file of its own:

```bash
docker compose exec streamradar tail /var/log/nginx/error.log
```

## Streams don't load or play

Test the connection to Twitch, in the app under **Settings → Admin settings → Twitch connection** or with:

```bash
docker compose exec streamradar php artisan twitch:check
```

It checks five steps in order, and the first one that fails tells you where to look:

| Step | What a failure means |
|------|----------------------|
| `graphql`, `playback_token` | Twitch can't be reached, or it changed its API. Check for a newer version |
| `playlist`, `chunk` | The API answers, but Twitch's video servers can't be reached |
| `chat` | The WebSocket connection to Twitch chat fails |

**A single channel doesn't play.** Subscriber-only and deleted videos can't be played.

**Nothing plays and images are missing, but the test passes or fails only at `chat`.** The test doesn't always use the DNS server that video and images use. In the network of a VPN container, set `DNS_RESOLVER`, or check that a DNS server answers at its address, see [Behind a VPN container](installation.md#behind-a-vpn-container).

**The picture freezes for a while.** That is probably an ad break, see [Ads](watching.md#ads).

## Chat stays empty

- Behind a reverse proxy, the WebSocket on `/app/` must be passed through, see [Behind a TLS reverse proxy](installation.md#behind-a-tls-reverse-proxy).
- In the network of a VPN container, another app may use port 8080, see [Behind a VPN container](installation.md#behind-a-vpn-container).
- Remove `BROADCAST_CONNECTION=log` from `.env` if it is there.

## Alerts don't arrive

1. Send a test from **Settings → Notifications**. If a service in your own network is refused, add its host name to `WEBHOOK_ALLOWED_HOSTS`, see [Outgoing requests](accounts-and-security.md#outgoing-requests).
2. Check that the rule has the right type of destination switched on, and that a destination of that type is enabled.
3. Check **Settings → Your streams** for the time and result of the last sync.
4. In a very large category, the stream may not be among the 100 most-watched ones, see [Filters and blocking](following-and-alerts.md#filters-and-blocking).

## Still stuck

Open an [issue](https://github.com/Lur1fa/StreamRadar/issues) with your version (at the bottom of the account menu), what you did and the relevant log lines. Remove addresses, tokens and names you don't want to publish.
