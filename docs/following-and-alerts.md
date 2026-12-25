# Following and alerts

- [Follow a category](#follow-a-category)
- [Follow a channel](#follow-a-channel)
- [The Following pages](#the-following-pages)
- [Filters and blocking](#filters-and-blocking)
- [Alert rules](#alert-rules)
- [Destinations](#destinations)
- [Syncing](#syncing)

## Follow a category

1. Open **Following** in the top bar and switch to **Categories**.
2. Click **Follow a category** and type its name, such as "Just Chatting".
3. Click **Follow** next to it, or press Enter for the highlighted one.

StreamRadar fetches its live streams right away. You can also open a category from **Browse** or the search and click **Follow** on its page.

## Follow a channel

1. On the **Following** page, switch to **Channels**.
2. Type the channel's login and click **Follow**.

The channel appears under **Following → Live** whenever it is live, whatever it streams.

## The Following pages

| Tab | What it shows |
|-----|---------------|
| **Live** | Your followed channels that are live, and past broadcasts you can continue watching |
| **Videos** | Their newest past broadcasts, highlights and uploads |
| **Clips** | Their most viewed clips of a day, week, month or all time, up to 10 of each channel |
| **Schedule** | The streams they have planned for the next 7 days, in your local time. Only for channels that publish a schedule |
| **Categories** | Your followed categories with their matching streams. **All categories** lists every stream StreamRadar keeps for you, with sorting, grouping and filtering |
| **Channels** | The channels you follow |

## Filters and blocking

Your default filters are under **Settings → Filters**: viewers, average viewers, languages and keywords. A category can use them or have filters of its own, and a filter for a tag applies to the followed categories that carry it.

**Blocked** in the account menu hides channels, keywords and tags. A keyword can match whole words only, match exact capitals or be a regular expression. The page of a blocked channel still opens, with a note and a button to remove the block.

**Large categories.** Twitch serves the 100 most-watched streams of a category and no more. If a filter names languages, StreamRadar asks for each of them separately (up to 10), so it gets the top 100 of each. In a very large category, a language filter therefore finds smaller streams that would be missing otherwise.

**Average viewers** come from twitchtracker.com, which is asked about each channel at most once a day. If it doesn't answer, the current viewer count is used.

## Alert rules

1. Add at least one [destination](#destinations) under **Settings → Notifications**.
2. Open **Alerts** from the account menu or the bell in the top bar, and click **New alert**.
3. Say when it should fire and choose the types of destination it goes to.

A rule sends to every enabled destination of each type it has switched on.

**Don't alert if** keeps a rule quiet when the title contains a word, a Twitch tag matches or the stream is from a channel you name. Capitals and fancy letters make no difference unless you say so, and **Try a title** shows what a title would do.

**Presets** (**Alerts → Presets**) hold settings you use in several rules, such as "No reruns". A rule gets a copy, so changing the preset later leaves the rule as it is.

**The message** can be customised per rule. Its fields include the streamer, title, category, viewers, the link to Twitch and the link to the channel in StreamRadar.

If a delivery is interrupted, an alert can arrive twice.

## Destinations

Each account keeps its own list under **Settings → Notifications**. Click **Add destination**, pick the type and fill in its fields. You can have several of the same type, switch each on or off and send a test alert from the list.

| Type | Fields |
|------|--------|
| **ntfy** | Server URL and topic. For a protected topic, an access token (sent as `Authorization: Bearer`) or a username and password (Basic). Optional title prefix. |
| **Discord** | A [webhook URL](https://support.discord.com/hc/en-us/articles/228383668) from your server. |
| **Telegram** | Bot token from [@BotFather](https://t.me/BotFather) and your chat ID. Send `/start` to the bot first; [@userinfobot](https://t.me/userinfobot) tells you the ID. |
| **E-mail** | One or more addresses and an optional subject prefix. An administrator first sets up the mail server under **Settings → Admin settings → Mail server**. |
| **Webhook** | Method (POST, PUT or PATCH), URL, query parameters, headers and authentication (none, Basic or Bearer token). |

A webhook gets each batch of alerts as JSON:

```json
{"event": "stream.alerts.batch", "count": 1, "alerts": []}
```

Credentials don't belong in a URL: use the token, username and password fields. A webhook has **Authentication** for this.

A destination in your own network, such as an ntfy server, has to be allowed by its host name, see [Outgoing requests](accounts-and-security.md#outgoing-requests).

## Syncing

StreamRadar refreshes the stream data by itself, inside the container. An administrator sets how often under **Settings → Admin settings → Background sync** (every 5 minutes by default), and can limit how many categories one account may follow (no limit by default).

To sync now:

- one category: open it and use **Filters → Sync now**
- everything you follow: **Settings → Your streams → Sync now**
- every account: `docker compose exec streamradar php artisan streams:sync --force`
