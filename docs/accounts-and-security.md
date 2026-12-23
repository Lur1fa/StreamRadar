# Accounts and security

Signing in is always required. There is no open mode, no default account and no default password.

- [Accounts and roles](#accounts-and-roles)
- [Single sign-on](#single-sign-on)
- [Password sign-in and lockout](#password-sign-in-and-lockout)
- [Sessions](#sessions)
- [Stored secrets](#stored-secrets)
- [Outgoing requests](#outgoing-requests)
- [Log](#log)
- [Verifying the image](#verifying-the-image)

## Accounts and roles

| Role | Can do |
|------|--------|
| **user** | Everything with their own data: follows, filters, alerts, destinations, block list and history |
| **admin** | The same, plus the installation: Twitch connection, background sync, mail server, backup and user management |

Follows, alerts, block list, history and the stream list belong to the account that created them. No account sees or changes another one's. Deleting an account deletes its data.

Only give accounts to people you trust with your server's resources: each followed category costs requests to Twitch, e-mail goes out through your mail server, and webhooks can reach the hosts in `WEBHOOK_ALLOWED_HOSTS`.

Administrators manage accounts under **Users** in the account menu or with the [commands](commands.md). The last administrator can't be demoted, disabled or deleted.

## Single sign-on

StreamRadar supports OpenID Connect (authorization code flow with PKCE), for example with Authentik, Authelia, Keycloak or Entra ID. Set this in `.env`, then run `docker compose up -d`:

```dotenv
OIDC_ENABLED=true
OIDC_ISSUER=https://auth.example.com/application/o/streamradar/
OIDC_CLIENT_ID=your-client-id
OIDC_CLIENT_SECRET=your-client-secret
```

At the provider, use this redirect URI: `https://your-host/auth/oidc/callback`.

**Who can sign in.** Only people who already have an account. Create it on the **Users** page with the e-mail address they have at the provider; the password can stay empty. With `OIDC_AUTO_PROVISION=true`, or the switch on the **Users** page, everyone your provider lets in gets a regular account on their first sign-in, so limit there who may use this client. Once an administrator has used the switch, it counts and the variable is ignored. Installations that used single sign-on before this was off by default keep it on.

The first account of an installation is an exception: it is created without this if the role mapping or `OIDC_FIRST_USER_ADMIN=true` makes it an administrator.

**Administrators.** Map a group from the provider to the admin role:

```dotenv
OIDC_ADMIN_CLAIM=groups
OIDC_ADMIN_VALUES=streamradar-admins
```

This only works if the provider sends that claim. If it needs a scope of its own, as `groups` does in Authelia, request it with `OIDC_SCOPES="openid profile email groups"` and allow it on the client. The role is checked again at every sign-in.

**E-mail domains.** `OIDC_ALLOWED_EMAIL_DOMAINS=example.com` lets in only those addresses. The provider has to confirm the address (`email_verified`); otherwise the sign-in is refused.

**Only single sign-on.** Sign-in with a password stays available unless you set `AUTH_LOCAL_LOGIN=false`. The `user:*` commands always work, but with password sign-in off nobody can sign in while the provider is unreachable.

## Password sign-in and lockout

Failed sign-ins are limited per IP address. After 5 failures an address is locked out of that account, for longer each time, so failures from elsewhere don't lock you out. After 100 failures in a day the account is locked for everyone.

`user:password` sets a new password and ends a lockout. It also enables the account again if an administrator had disabled it.

Passwords need at least 12 characters (`AUTH_PASSWORD_MIN_LENGTH`) and are stored as bcrypt hashes.

## Sessions

A session ends

- after 2 hours without activity (`SESSION_LIFETIME`, in minutes),
- 30 days after signing in (`AUTH_SESSION_MAX_DAYS`, 0 turns this off),
- as soon as the account is disabled.

## Stored secrets

The mail server's password and every destination's credentials (tokens, passwords, webhook URLs, header and query values) are encrypted with `APP_KEY`. They are never sent to the browser, which only gets a mask, and never included in exports.

## Outgoing requests

The URLs of ntfy, webhook and Discord destinations must resolve to public addresses. Redirects are not followed and the size of the response is limited. This keeps an account from reaching your internal network through StreamRadar.

To allow a service in your own network, name its exact host:

```dotenv
WEBHOOK_ALLOWED_HOSTS=ntfy.home.lan
```

## Log

Sign-ins, account changes and backups are logged with the account's id and IP address:

```bash
docker compose logs streamradar
```

`LOG_CHANNEL=stack` writes to a file inside the container instead.

Keep `APP_ENV=production` and `APP_DEBUG=false`, as `docker-compose.yml` sets them. Debug pages show code and request data.

## Verifying the image

Images are published with a signed build provenance. The [GitHub CLI](https://cli.github.com) checks it:

```bash
gh attestation verify oci://ghcr.io/lur1fa/streamradar:latest --owner Lur1fa
```

To report a security problem, see [SECURITY.md](../SECURITY.md).
