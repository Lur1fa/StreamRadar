<h1><img src="docs/images/logo.svg" alt="" width="40" height="40" align="top"> StreamRadar</h1>

[![Image build](https://github.com/Lur1fa/StreamRadar/actions/workflows/docker-publish.yml/badge.svg?branch=main)](https://github.com/Lur1fa/StreamRadar/actions/workflows/docker-publish.yml)
[![Latest release](https://img.shields.io/badge/dynamic/xml?url=https%3A%2F%2Fgithub.com%2FLur1fa%2FStreamRadar%2Freleases.atom&query=%2F%2F%2A%5Bname%28%29%3D%27entry%27%5D%5B1%5D%2F%2A%5Bname%28%29%3D%27title%27%5D&label=release&color=blue)](https://github.com/Lur1fa/StreamRadar/releases/latest)
[![License](https://img.shields.io/badge/license-AGPL--3.0-blue)](LICENSE)

> [!NOTE]
> StreamRadar is built with heavy use of AI. That includes the code, the tests and the documentation. Every change has to pass the automatic tests and my review before it is merged. This is definitely what I would call **vibecoded**.

StreamRadar is a self-hosted Twitch frontend: you watch streams through your own server, and it tells you when a category you follow has a stream that matches your rules.

It is for people who run their own services and either

- want to know when someone starts streaming a certain game, in a certain language or with a certain number of viewers, which Twitch's own category follows can't tell them, or
- want to watch Twitch without their browser ever connecting to Twitch.

You need Docker. You don't need a Twitch account or API keys.

![A live stream in StreamRadar: the player with its controls and the chat on the right. Below the player are the channel's title, category and viewer count](docs/images/watch.webp)

<sub>The channels, streams and chat messages in all pictures are made up.</sub>

## Quick start

You need Docker with Compose 2.24 or newer on an x86-64 (amd64) machine. There is no ARM image.

```bash
mkdir streamradar && cd streamradar
curl -fsSL https://raw.githubusercontent.com/Lur1fa/StreamRadar/main/docker-compose.yml -o docker-compose.yml
echo "APP_KEY=base64:$(openssl rand -base64 32)" >> .env
docker compose up -d
```

After a few seconds, read the one-time setup token from the log:

```bash
docker compose logs streamradar | grep "Setup token"
```

Open <http://localhost:8080>, paste the token and create your administrator account. The token works for an hour; `docker compose exec streamradar php artisan auth:setup-token` prints a new one.

Then follow something:

1. Go to **Following → Categories**, click **Follow a category** and type a name. Its live streams appear right away.
2. To be told about new ones, add a destination under **Settings → Notifications**, then create a rule under **Alerts** in the account menu.

Your data is in `./database`. Back it up together with the `APP_KEY` in `.env`: without the key, stored passwords and tokens can't be read.

By default only the machine itself can open the app. For other devices, HTTPS and updates, see [Installation](docs/installation.md). If something doesn't work, see [Troubleshooting](docs/troubleshooting.md).

## What it does

This page and the documentation describe `main`, which may be ahead of the latest release. For that release, see [the documentation of 2.2.0](https://github.com/Lur1fa/StreamRadar/tree/2.2.0#readme).

### Follow categories and channels

StreamRadar checks the categories and channels you follow every five minutes and lists their live streams. Filter them by language, viewers, title keywords and tags, and block what you never want to see. For the channels you follow, there are also lists of their newest videos, top clips and planned streams.

![All streams of the followed categories as a grid of cards, with a bar to search, filter, sort and group them](docs/images/all-categories.webp)

### Get alerts that match your rules

A rule can look at the category, viewers, language and title. "Don't alert if" keeps it quiet for reruns, tags or channels you name, and you can try a title before you save. Alerts go to ntfy, Discord, Telegram, e-mail or a webhook.

![An alert rule for the category Retro: at least 50 viewers, English, title contains speedrun or race but not rerun. Below it are a test title that would alert and ntfy as the destination](docs/images/alert-rule.webp)

### Watch without contacting Twitch

Video, chat and images reach your browser through your server. Besides live streams with rewind, there are clips and past broadcasts with chapters and chat replay. The player comes with a miniplayer, theatre mode, picture-in-picture, sound only and a sleep timer. Chat shows 7TV, BetterTTV and FrankerFaceZ emotes. See [Watching](docs/watching.md).

### Share it

Every person gets an account with their own follows, filters, alerts and history. Sign-in works with a password or through an OpenID Connect provider. See [Accounts and security](docs/accounts-and-security.md).

## Limitations

- **It depends on an unofficial API.** StreamRadar reads the public API of Twitch's website anonymously. Using it is against Twitch's terms, and it can break whenever Twitch changes it. StreamRadar is not affiliated with Twitch.
- **Chat is read-only.** You can't sign in to Twitch, write in chat or see subscriber-only videos.
- **Very large categories are only partly covered.** Twitch serves the 100 most-watched streams of a category, or 100 per language if you set a language filter. Smaller streams in a category like Just Chatting can be missed.
- **Alerts are not instant.** They follow the sync, which runs every five minutes unless an administrator changes that.
- **Ads are avoided as far as possible, not always.** See [Watching](docs/watching.md#ads).
- **Your server carries the video.** Expect about 8.5 Mbit/s in and out for each person watching in 1080p60.
- **It is not tested on iPhones or in Safari.** The automatic tests use Chromium.

## Documentation

| Page | What it covers |
|------|----------------|
| [Installation](docs/installation.md) | Other devices, reverse proxy, updates, backups, trying unreleased versions |
| [Configuration](docs/configuration.md) | The settings in `.env` and in the app |
| [Following and alerts](docs/following-and-alerts.md) | Categories, channels, filters, alert rules and destinations |
| [Watching](docs/watching.md) | Player, shortcuts, ads, chat, past broadcasts, bandwidth |
| [Accounts and security](docs/accounts-and-security.md) | Roles, single sign-on, sessions, stored secrets |
| [Commands](docs/commands.md) | Everything you can run with `php artisan` |
| [Troubleshooting](docs/troubleshooting.md) | What to check when something doesn't work |

## Help and contributing

Report bugs and suggest features in the [issues](https://github.com/Lur1fa/StreamRadar/issues). Report security problems privately, as described in [SECURITY.md](SECURITY.md). To work on the code, start with [CONTRIBUTING.md](CONTRIBUTING.md).

StreamRadar is built with Laravel, Vue, Inertia, Tailwind CSS and SQLite, and runs as one container.

## Licence

[GNU Affero General Public License v3.0](LICENSE). StreamRadar is based on the original project by stmn, released under the MIT License; its notice is kept in [NOTICE](NOTICE).
