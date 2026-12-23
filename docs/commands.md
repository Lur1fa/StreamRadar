# Commands

Run them in the container, from the folder with your `docker-compose.yml`:

```bash
docker compose exec streamradar php artisan <command>
```

| Command | What it does |
|---------|--------------|
| `auth:setup-token` | Prints a one-time token to create the first administrator on `/setup` |
| `user:create` | Creates an account and asks for its details. `--admin` makes it an administrator |
| `user:list` | Lists the accounts |
| `user:password <email>` | Sets a new password, ends a lockout, and enables the account again if it was disabled |
| `user:role <email> <role>` | Changes the role to `admin` or `user` |
| `user:move-data <from> <to>` | Moves one account's follows, alerts, presets, destinations, block list, history and watch positions to another account |
| `user:delete <email>` | Deletes an account and its data |
| `streams:sync --force` | Syncs every account now. Without `--force` it does nothing while automatic syncing is off or not due yet |
| `twitch:check` | Checks the connection to Twitch: API, playback token, playlist, a piece of video, and chat |

`php artisan help <command>` lists a command's options. For scripts, `user:create` and `user:password` read the password from standard input with `--password-stdin`.
