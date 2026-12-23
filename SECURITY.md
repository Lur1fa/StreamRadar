# Security

## Report a problem

Please don't open a public issue. Use [**Report a vulnerability**](https://github.com/Lur1fa/StreamRadar/security/advisories/new), which only the maintainer can read.

Helpful details:

- the version, shown at the bottom of the account menu
- how it is set up, as far as it matters: reverse proxy, single sign-on, reachable from the internet or not
- which access an attacker needs: none, a user account or an administrator account
- the steps to reproduce it

Try it on an installation of your own, and leave out real tokens, passwords and `APP_KEY`.

## Versions

Fixes go into `main` and the next release. Older releases are not updated.

## What StreamRadar protects

[Accounts and security](docs/accounts-and-security.md) describes sign-in, sessions, stored secrets and outgoing requests. These are known and intended:

- An administrator can change the whole installation.
- Every account can make the server send requests to public addresses through its alert destinations.
- Whoever has both the database and `APP_KEY` can read the stored secrets.
