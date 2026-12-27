# Installation

The [quick start](../README.md#quick-start) gets StreamRadar running on one machine. This page covers what comes after it.

- [Requirements](#requirements)
- [The key and the data](#the-key-and-the-data)
- [Backups](#backups)
- [The first administrator](#the-first-administrator)
- [Access from other devices](#access-from-other-devices)
- [Behind a TLS reverse proxy](#behind-a-tls-reverse-proxy)
- [Behind a VPN container](#behind-a-vpn-container)
- [Updating](#updating)
- [Unreleased versions](#unreleased-versions)

## Requirements

- Docker with Compose 2.24 or newer
- An x86-64 (amd64) machine; the image is not built for ARM
- Outgoing HTTPS and WebSocket connections to Twitch
- Bandwidth for the people who watch, see [Watching](watching.md#bandwidth)

## The key and the data

**`APP_KEY` is required.** It encrypts the stored secrets (the mail server's password and the credentials of alert destinations), and the relay and chat secrets are derived from it. With a different key, the stored secrets can't be read. StreamRadar refuses to start without one.

Keep `.env` readable only by you:

```bash
chmod 600 .env
```

**The data is one SQLite database** in `./database`. StreamRadar creates and migrates it when it starts.

**Mount the folder, not the file.** If you use a volume of your own, mount a folder to `/app/database`. With only `database.sqlite` mounted, SQLite's `-wal` file stays inside the container, and what it holds is lost when an update replaces the container. The log warns about this at the start.

## Backups

Back up `./database` and the `APP_KEY`, and store them in different places: whoever has both can read the stored secrets.

SQLite runs in WAL mode, so recent changes can be in `database.sqlite-wal` and `database.sqlite-shm` next to the main file. Copy all of them, or let SQLite write a consistent copy:

```bash
sqlite3 database/database.sqlite ".backup backup.sqlite"
```

Administrators can also export and import the installation's settings and their own account under **Settings → Admin settings → Backup**. That file leaves out passwords and tokens, history, watch positions and the other accounts, so it does not replace a backup of the database.

## The first administrator

StreamRadar has no default account. While there is no account, it prints a one-time setup token to the log when it starts. The token works for an hour.

```bash
docker compose logs streamradar        # look for "Setup token:"
# or print a new one
docker compose exec streamradar php artisan auth:setup-token
```

Open the app and paste the token on the setup page. To do it without the setup page:

```bash
docker compose exec streamradar php artisan user:create --admin
```

## Access from other devices

The container is published on `127.0.0.1` only. To reach it from your network, add this to `.env` and run `docker compose up -d`:

```dotenv
APP_BIND=0.0.0.0
```

`APP_PORT` changes the port (default 8080).

This is plain HTTP, so use it only in a network you trust. For anything else, put a reverse proxy with TLS in front.

## Behind a TLS reverse proxy

Set both of these in `.env`, then run `docker compose up -d`:

```dotenv
APP_URL=https://streamradar.example.com
TRUSTED_PROXIES=172.16.0.0/12
```

- With an `https://` address in `APP_URL`, every link and redirect is built from it and the session cookie is marked `Secure`. The app then works only through that address, not by IP over plain HTTP.
- `TRUSTED_PROXIES` takes the IP addresses or CIDR ranges of your proxy. It lets StreamRadar see the visitor's real address, which login throttling and the log use.

The proxy has to set `X-Forwarded-For` itself; otherwise visitors can choose the address StreamRadar sees. Chat uses a WebSocket on `/app/`, so the upgrade headers must be passed through.

Caddy does both by default:

```
streamradar.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

nginx:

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

If nothing else on that host name uses plain HTTP, on any port, `HSTS_MAX_AGE=31536000` makes browsers refuse plain HTTP for it for a year.

## Behind a VPN container

StreamRadar can use the network of a VPN container such as [gluetun](https://github.com/qdm12/gluetun), so that Twitch sees the VPN's address. All video then goes through the VPN too.

Put both services in the same `docker-compose.yml`. Add `network_mode: "service:gluetun"` to `streamradar` and move its `ports` to `gluetun`. A reverse proxy in the same Docker network then reaches StreamRadar under the name `gluetun`. Containers that share a network aren't separated from each other, so only put ones there that you trust.

In `.env`, add:

```dotenv
DNS_RESOLVER=127.0.0.1
```

This is the address of gluetun's own DNS server. Images, video and live chat otherwise keep the DNS server that was set when StreamRadar started. If that was before the VPN was ready, they fail until a restart.

If another container in that network uses port 8080, only the one that starts first gets it: either chat or the other app doesn't work. Give StreamRadar's chat server any other free port:

```dotenv
REVERB_SERVER_PORT=8081
```

StreamRadar also needs ports 80 and 9000 there, and these can't be changed.

Then run `docker compose up -d`. A restart alone doesn't read `.env` again.

## Updating

```bash
docker compose pull && docker compose up -d
```

[Back up](#backups) first. The database is migrated when the new version starts, and going back to an older version afterwards can fail.

An update replaces the image, not your files. Compare your `docker-compose.yml` with the [current one](../docker-compose.yml) now and then. If yours is older, copy `security_opt`, `cap_drop` and `cap_add` from it, so that the container runs with fewer privileges.

### From 1.x to 2.0

2.0 turns StreamRadar from a stream monitor into a Twitch frontend. Your follows, filters, alerts, block list, destinations and accounts are kept. Going back to 1.x afterwards needs the backup.

1. [Back up](#backups) the database and `APP_KEY`.
2. Stop the container: `docker compose stop`.
3. Take over the current [docker-compose.yml](../docker-compose.yml), with your own changes.
4. **Mount the folder, not the file.** If your file has a line such as `./database.sqlite:/app/database/database.sqlite`, put `database.sqlite` in a folder named `database` and use `./database:/app/database:z`. From 2.0 on, recent changes are in files next to `database.sqlite`. With only that file mounted, the next update can lose them.
5. In `.env`, remove `BROADCAST_CONNECTION=log` if it is there: it turns chat off. `TWITCH_CLIENT_ID` and `TWITCH_CLIENT_SECRET` are no longer used.
6. If you use a reverse proxy, let it pass WebSockets on `/app/`, see [Behind a TLS reverse proxy](#behind-a-tls-reverse-proxy). Chat needs this.
7. Start the new version: `docker compose pull && docker compose up -d`.

Then look through **Alerts** once. A rule whose only category you no longer follow is paused until you choose where it applies, and channels you had paused are followed again.

Versions before 1.0 had one set of data for everyone. It goes to the oldest administrator account; the other accounts start empty. If you use another account, move the data to it:

```bash
docker compose exec streamradar php artisan user:move-data old-admin@example.com you@example.com
```

The command shows what it will move and asks first. It refuses if the target account already has data of its own, unless you add `--replace`, which deletes that data.

## Unreleased versions

| Tag | What it is |
|-----|------------|
| `:latest` | The newest release |
| `:2.0.0` and so on | One release |
| `:main` | Rebuilt on every merge to `main` |
| `:sha-1a2b3c4` | One of the `main` builds, by its 7-character commit |

To try an unreleased version, [back up](#backups), choose the image in `.env`, then pull and restart:

```bash
echo "STREAMRADAR_IMAGE=ghcr.io/lur1fa/streamradar:main" >> .env
docker compose pull && docker compose up -d
```

To go back, remove that line and run the last command again. This can fail if the unreleased version changed the database, so keep the backup.
