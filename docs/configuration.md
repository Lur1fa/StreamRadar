# Configuration

Most settings are in the app:

- **Settings → Your settings**: your filters, display, chat, player and destinations. They apply to your account. **Display** also has the color of StreamRadar. Light or dark is chosen in the account menu, for each browser.
- **Settings → Admin settings**: Twitch connection, background sync, mail server and backup. They apply to everyone, and only administrators see them.

What the server itself needs is in the `.env` file next to `docker-compose.yml`. Only `APP_KEY` is required. After a change, run:

```bash
docker compose up -d
```

[`.env.example`](../.env.example) lists the variables with their defaults and is meant for development. Don't copy it as a whole for Docker; add only the lines you need.

## Address and access

| Variable | Default | What it does |
|----------|---------|--------------|
| `APP_KEY` | none, required | Encrypts stored secrets, see [The key and the data](installation.md#the-key-and-the-data) |
| `APP_BIND` | `127.0.0.1` | Address the port is published on. `0.0.0.0` opens it to your network |
| `APP_PORT` | `8080` | Published port |
| `APP_URL` | `http://localhost:8080` | Public address. With `https://`, every link uses it and cookies are `Secure` |
| `TRUSTED_PROXIES` | none | IP addresses or CIDR ranges of your reverse proxies, comma separated |
| `HSTS_MAX_AGE` | `0` | Seconds browsers refuse plain HTTP for this host name. Only with an `https://` `APP_URL` |
| `STREAMRADAR_IMAGE` | `ghcr.io/lur1fa/streamradar:latest` | The image to run, see [Unreleased versions](installation.md#unreleased-versions) |

## Signing in

| Variable | Default | What it does |
|----------|---------|--------------|
| `AUTH_LOCAL_LOGIN` | `true` | Sign-in with e-mail address and password |
| `AUTH_PASSWORD_MIN_LENGTH` | `12` | Shortest password allowed |
| `SESSION_LIFETIME` | `120` | Minutes without activity after which a session ends |
| `AUTH_SESSION_MAX_DAYS` | `30` | Days after which everyone signs in again; `0` means never |
| `AUTH_SETUP_TOKEN_TTL_MINUTES` | `60` | How long the setup token works |
| `AUTH_LOGIN_IP_MAX_ATTEMPTS` | `20` | Failed sign-ins allowed per address, over all accounts |
| `AUTH_LOGIN_IP_DECAY_SECONDS` | `900` | The period for that limit |
| `AUTH_LOGIN_LOCKOUT_THRESHOLD` | `5` | Failures after which an address is locked out of an account |
| `AUTH_LOGIN_LOCKOUT_BASE_SECONDS` | `60` | Length of the first lockout; each further one is twice as long |
| `AUTH_LOGIN_LOCKOUT_MAX_SECONDS` | `3600` | Longest lockout |
| `AUTH_LOGIN_ACCOUNT_LOCKOUT_THRESHOLD` | `100` | Failures from all addresses in a day after which the account is locked for everyone |

## Single sign-on

Explained in [Single sign-on](accounts-and-security.md#single-sign-on).

| Variable | Default | What it does |
|----------|---------|--------------|
| `OIDC_ENABLED` | `false` | Turns single sign-on on |
| `OIDC_ISSUER`, `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET` | none | The provider and this client; all three are required |
| `OIDC_SCOPES` | `openid profile email` | Scopes to request |
| `OIDC_REDIRECT_URI` | `APP_URL` + `/auth/oidc/callback` | Callback address |
| `OIDC_BUTTON_LABEL` | `Sign in with SSO` | Text of the button |
| `OIDC_AUTO_PROVISION` | off | Creates an account at the first sign-in, until the switch on the **Users** page is used |
| `OIDC_LINK_BY_EMAIL` | `true` | Links to an existing account with the same confirmed e-mail address |
| `OIDC_ALLOWED_EMAIL_DOMAINS` | none | Only lets in confirmed addresses of these domains |
| `OIDC_ADMIN_CLAIM` | `groups` | Claim that holds the groups |
| `OIDC_ADMIN_VALUES` | none | Groups whose members are administrators |
| `OIDC_ADMIN_EMAILS` | none | Confirmed addresses that are administrators |
| `OIDC_FIRST_USER_ADMIN` | `false` | Makes the very first account an administrator. Only for a private provider |
| `OIDC_RP_LOGOUT` | `true` | Signing out also signs out at the provider, if it supports that |
| `OIDC_HTTP_TIMEOUT` | `10` | Seconds to wait for the provider |
| `OIDC_DISCOVERY_TTL` | `3600` | Seconds the provider's configuration and keys are cached |

## Alert destinations

| Variable | Default | What it does |
|----------|---------|--------------|
| `WEBHOOK_ALLOWED_HOSTS` | none | Exact host names in your own network that ntfy and webhook destinations may reach, comma separated |
| `WEBHOOK_CONNECT_TIMEOUT` | `5` | Seconds to wait for a connection |
| `WEBHOOK_TIMEOUT` | `10` | Seconds to wait for the answer |
| `WEBHOOK_MAX_RESPONSE_BYTES` | `1048576` | Largest answer that is read |

The mail server is set in the app, under **Settings → Admin settings → Mail server**.

## Sharing the network of another container

Explained in [Behind a VPN container](installation.md#behind-a-vpn-container).

| Variable | Default | What it does |
|----------|---------|--------------|
| `DNS_RESOLVER` | the one in `/etc/resolv.conf` at the start | IP address of the DNS server for images, video and live chat |
| `REVERB_SERVER_PORT` | `8080` | Port of the chat server inside that network. Not the port you open in the browser, that is `APP_PORT` |

## Database and log

| Variable | Default | What it does |
|----------|---------|--------------|
| `DB_BUSY_TIMEOUT` | `5000` | Milliseconds to wait for a locked database |
| `DB_JOURNAL_MODE` | `WAL` | SQLite journal mode |
| `DB_SYNCHRONOUS` | `NORMAL` | SQLite synchronous mode |
| `DB_TRANSACTION_MODE` | `IMMEDIATE` | How transactions take their lock |
| `LOG_LEVEL` | `info` | Least severe messages to log |
| `LOG_CHANNEL` | `stderr` | `stderr` for `docker compose logs`, `stack` for a file inside the container |
