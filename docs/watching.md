# Watching

Click a live stream to open it in StreamRadar, or go to `/channel/<login>`. Your browser only talks to your StreamRadar server, never to Twitch, a CDN or any other host. A Content-Security-Policy enforces this, and fonts and flags come from your server too.

- [Channel pages](#channel-pages)
- [Player](#player)
- [Rewinding a live stream](#rewinding-a-live-stream)
- [Past broadcasts](#past-broadcasts)
- [Clips](#clips)
- [Chat](#chat)
- [Browsing and search](#browsing-and-search)
- [Ads](#ads)
- [Bandwidth](#bandwidth)
- [Connection to Twitch](#connection-to-twitch)

## Channel pages

Below the player are the channel's title, category and **Follow** button, and these tabs:

- **Home**: recent broadcasts, popular clips of the week and the About section
- **About**: description, panels and social links
- **Schedule**: planned streams in your local time, only for channels that publish one
- **Videos** and **Clips**

About and Home load after the player, so a slow answer from Twitch doesn't hold up the stream.

Chat is to the right of the player in windows at least 1024 pixels wide. If the window is wider than high, such as on a phone held sideways, 640 pixels are enough. Otherwise chat is below.

The menu button at the top left opens the navigation, which other pages have at the side or at the bottom.

**Theatre mode** hides everything but the player and chat. The browser remembers it, and whether chat is collapsed, for channels, past broadcasts and clips together.

**The miniplayer** keeps a stream, past broadcast or clip playing in the corner when you leave its page. Click it to go back. **Settings → Player** turns it off.

## Player

| Key | Action |
|-----|--------|
| Space or K | Play or pause |
| M | Mute |
| F | Fullscreen |
| Up, Down | Volume |
| Left, Right | Seek 10 seconds (videos, and live streams that can be rewound) |
| < and > | Playback speed (videos only) |
| Alt+T | Theatre mode |
| Esc | Close the menu, then leave theatre mode |

On touch screens, videos play at full volume and the device's own keys set how loud they are.

Media keys, headset buttons and the system's media controls play, pause and seek too.

The keys K, M, F, < and > can be turned off under **Settings → Player**.

The gear button opens the player's settings: quality, playback speed (videos only) and sleep timer, each with a menu of its own.

**Sound only** is the last quality of a live stream or past broadcast and loads it without its picture. The browser remembers it like any other quality.

**Sleep timer** pauses the player after 15 to 90 minutes. The timer keeps running when you open another stream. Reloading the page turns it off.

**Video stats** in the settings menu opens a panel with resolution, bitrate, buffer, latency, dropped frames and source. A captions button appears when the broadcaster sends captions.

**Picture-in-picture** shows the video in a window of its own above other windows. The button is missing in browsers that don't let a page open that window, such as Firefox before version 153. On a phone and in very narrow players it is in the settings menu. On a phone, theatre mode is there too.

## Rewinding a live stream

While Twitch records a broadcast, its live stream has a seek bar back to the start of the recording. Chat then shows the messages of that moment, and **Go live** takes you back. Channels that don't keep past broadcasts can't be rewound.

## Past broadcasts

The **Videos** tab lists a channel's past broadcasts, highlights and uploads. Each opens in the same layout as a live stream, with a read-only chat replay that follows the player.

![A past broadcast: the player halfway through a two-hour recording, with chapter and settings controls. The chat replay is on the right](images/past-broadcast.webp)

- A past broadcast opens where you stopped, on any device.
- Chapters are the broadcast's category changes. **Settings → Player** can also split the seek bar at them.
- The seek bar shows preview pictures. They are missing while a broadcast is still being recorded.
- Parts that Twitch muted are dashed on the seek bar.
- Subscriber-only and deleted videos show a message instead of a player.
- Playback links are valid for 6 hours, so a page left open can be paused and resumed within that time.

## Clips

A channel's **Clips** tab lists its most-viewed clips, of the last week by default. Category pages have a **Clips** tab too, and so do [the Following pages](following-and-alerts.md#the-following-pages). A clip has chat replay as long as Twitch still has the past broadcast it came from.

## Chat

Chat is read-only. The server holds one anonymous connection to Twitch chat for all watched channels and passes the messages on to the browsers.

Scrolling up pauses chat and shows how many messages came in since. Click that button or scroll back down to resume.

**Settings → Chat** has text size and spacing, timestamps, hidden phrases, highlights and how deleted messages look. The emotes and badges of 7TV, BetterTTV and FrankerFaceZ are set there too. These settings follow your account to every device.

## Browsing and search

**Browse** shows the top categories. Category pages have language and tag filters, and the search finds live streams, channels and categories. Your block list applies to all of it.

A list shows at most 100 items, the most Twitch serves without its website's integrity check. **Load more** reveals 30 at a time from those, after your block list is applied.

## Ads

StreamRadar asks Twitch for the stream as different player types and moves to the next one when a type shows an ad or can't be fetched. A skipped type is tried again after an hour at the latest. While every type shows ads, they are asked again about every 10 seconds, except those that couldn't be fetched.

Ad segments are always removed. You normally don't notice the switch, because the next type fills in what the ad covered. If every type shows ads, what is already loaded plays on for up to about 18 seconds. Then the picture stops and a notice appears until the break ends or a type without ads is found. This is best effort: a playlist that StreamRadar doesn't recognise plays as Twitch sends it, ads included. Past broadcasts are not filtered.

An administrator can change the order of the types under **Settings → Admin settings → Twitch connection**.

## Bandwidth

All video passes through your server: in from Twitch, and out to each viewer. As a rough guide:

| Quality | Each way, per viewer |
|---------|----------------------|
| Sound only | 0.2 Mbit/s |
| 720p60 | 3.4 Mbit/s |
| 1080p60 | 8.5 Mbit/s |

A past broadcast in source quality costs as much as a live stream, and seeking fetches more. Clips are short MP4 files and cost much less.

## Connection to Twitch

StreamRadar reads the public API of Twitch's website, anonymously and without developer keys. The API is unofficial. Using it is against Twitch's terms, and it can break whenever Twitch changes it.

For chat emotes and badges the server also contacts 7TV, BetterTTV, FrankerFaceZ and Chatterino, and twitchtracker.com if you filter by average viewers.

**Settings → Admin settings → Twitch connection → Test connection** checks every step: the API, the playback token, the playlist, a piece of video and chat. `php artisan twitch:check` runs the same checks.
