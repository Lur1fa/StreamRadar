# Contributing

Bugs and ideas go in the [issues](https://github.com/Lur1fa/StreamRadar/issues). For a larger change, open an issue before you start, so that you don't build something that doesn't fit.

## Set up

You need Composer, Node.js 26 and PHP 8.3 to 8.5 with `pdo_sqlite`, `mbstring`, `bcmath` and `pcntl`.

The published image and CI run PHP 8.6. The test tools don't declare support for it yet, so there you need `composer install --ignore-platform-req=php+` and the remaining steps of `composer setup` by hand.

```bash
git clone https://github.com/Lur1fa/StreamRadar.git streamradar
cd streamradar
cp .env.example .env
```

In `.env`, set `APP_ENV=local` and `APP_DEBUG=true`, and remove the `#` before `VITE_REVERB_PORT=8080` if you want live chat. Then:

```bash
composer setup                        # dependencies, key, database, first build
php artisan user:create --admin       # your account
composer dev                          # PHP, log and Vite with hot reload
```

Open <http://localhost:8000>.

These run separately, each in its own terminal, when you need them:

```bash
php artisan schedule:work             # background sync
php artisan reverb:start              # live chat, together with the next one
php artisan chat:relay
```

## Checks

CI runs all of these on every push and pull request:

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G
npm run typecheck
npm run test:js                       # frontend functions
php artisan test                      # PHP; needs a build (npm run build)
npm run test:browser                  # dialogs and forms in the whole app
npm run test:player                   # the video player
```

The last two need a browser once: `npx playwright install chromium`.

No test contacts Twitch. After a change to the player or the relay, also run the smoke script against a running installation and a channel that is live. It is not part of CI:

```bash
npm i --no-save playwright && npx playwright install chromium
node scripts/smoke/watch.mjs http://localhost:8080 you@example.com your-password some_live_channel
```

## How it is built

One container runs nginx, PHP-FPM, the scheduler, the Reverb WebSocket server and the chat relay. The data is one SQLite database.

| Path | What is there |
|------|---------------|
| `app/Services/Twitch` | Requests to Twitch's website API |
| `app/Services/SyncService.php` | Syncs follows and decides what to alert |
| `app/Services/Notifications` | Alert destinations |
| `app/Services/Watch` | Playlists, ad removal, past broadcasts, clips |
| `app/Services/Relay` | Signed addresses for video and images, which nginx then serves |
| `app/Services/Chat` | Twitch chat, emotes and badges |
| `resources/js/pages` | One Vue component per page |
| `resources/js/components`, `composables`, `utils` | Shared parts of the interface |
| `docker/` | Start script, nginx, PHP-FPM and supervisor configuration |
| `tests/Unit`, `tests/Feature` | PHP tests (Pest) |
| `tests/player`, `tests/browser` | Browser tests (Playwright) |

## Pull requests

- One change per pull request, from a branch of `main`.
- Start the title with `fix:`, `feat:`, `docs:`, `refactor:`, `test:` or `chore:`.
- A workflow labels `feat:` with `enhancement`, `fix:` with `bug` and `chore(deps):` with `dependencies`. The release notes are grouped by these labels. On a pull request from a fork, a maintainer sets them.
- Add a test when you fix a bug or add behaviour, and update `docs/` when something documented changes.
- A new setting keeps today's behaviour as its default.
- Add before and after pictures for changes to the interface.

Contributions are published under the [AGPL v3](LICENSE).

## Releases

For maintainers:

1. In the README, under "What it does", change the release and its link to the new version, and merge that.
2. Check that the last run of [docker-publish](https://github.com/Lur1fa/StreamRadar/actions/workflows/docker-publish.yml) on `main` passed, and try the `:main` image.
3. Create a release on GitHub with a new tag such as `2.1.0` and generate the notes. [`.github/release.yml`](.github/release.yml) groups them by label.
4. The tag builds the image and publishes it as `:2.1.0` and `:latest`.

To publish an image of a branch, run the workflow by hand. It is tagged with the branch's name, with `/` replaced by `-`.
