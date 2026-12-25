<?php

namespace App\Console\Commands;

use App\Services\Twitch\GqlClient;
use App\Services\Twitch\GqlQueries;
use App\Support\FixtureScrubber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Ratchet\Client\WebSocket;
use React\EventLoop\Loop;

use function Ratchet\Client\connect;

class CaptureTwitchFixturesCommand extends Command
{
    protected $signature = 'twitch:capture-fixtures {--out=tests/Fixtures/twitch} {--ad-wait=120} {--only= : Capture one group only (browse, vods, about)}';

    protected $description = 'Record scrubbed test fixtures from real Twitch (GraphQL, HLS, emote services)';

    /** Large emote lists are cut to keep committed fixtures small: name => [path to list, entries kept]. */
    private const TRIM = [
        '7tv_user' => ['emote_set.emotes', 30],
        '7tv_global' => ['emotes', 50],
    ];

    private const CAPTURE_DIR = 'app/twitch-capture';

    public function handle(GqlClient $gql): int
    {
        $out = base_path($this->option('out'));
        foreach (['gql', 'hls', 'emotes'] as $dir) {
            @mkdir("{$out}/{$dir}", 0775, true);
        }
        $private = storage_path(self::CAPTURE_DIR);
        @mkdir($private, 0775, true);

        if ($this->option('only') === 'browse') {
            $this->captureBrowse($gql, $out);

            return 0;
        }
        if ($this->option('only') === 'vods') {
            return $this->captureVods($gql, $out) ? 0 : 1;
        }
        if ($this->option('only') === 'about') {
            return $this->captureAbout($gql, $out) ? 0 : 1;
        }

        // GraphQL
        $this->saveGql($out, 'search_categories', $gql->query(GqlQueries::SEARCH_CATEGORIES, ['query' => 'fortnite', 'first' => 10]));
        $streams = $gql->query(GqlQueries::CATEGORY_STREAMS, ['id' => '509658', 'first' => 100]);
        $this->saveGql($out, 'category_streams', $streams);

        $liveLogin = $streams['game']['streams']['edges'][0]['node']['broadcaster']['login'] ?? null;
        if (! $liveLogin) {
            $this->error('No live stream found in category 509658');

            return 1;
        }

        $logins = ['twitch', $liveLogin];
        $users = $gql->query(GqlQueries::USERS_BY_LOGIN, ['logins' => $logins]);
        $this->saveGql($out, 'users_by_login', $users);
        $ids = array_values(array_filter(array_column($users['users'], 'id')));
        $this->saveGql($out, 'users_by_id', $gql->query(GqlQueries::USERS_BY_ID, ['ids' => $ids]));

        $this->saveGql($out, 'categories_by_id', $gql->query(GqlQueries::categoriesById(2), ['id0' => '509658', 'id1' => '33214']));

        $channel = $gql->query(GqlQueries::CHANNEL, ['login' => $liveLogin]);
        $this->saveGql($out, 'channel_live', $channel);
        $channelId = $channel['user']['id'];

        $offlineSaved = false;
        foreach (['twitch', 'twitchdev', 'twitchgaming'] as $login) {
            $data = $gql->query(GqlQueries::CHANNEL, ['login' => $login]);
            if (($data['user'] ?? null) && $data['user']['stream'] === null) {
                $this->saveGql($out, 'channel_offline', $data);
                $offlineSaved = true;
                break;
            }
        }
        if (! $offlineSaved) {
            $this->warn('No offline channel found among twitch, twitchdev, twitchgaming');
        }

        $this->saveGql($out, 'badges', $gql->query(GqlQueries::BADGES, ['id' => $channelId]));

        $this->captureBrowse($gql, $out);

        // Emotes
        $emotes = [
            'bttv_global' => 'https://api.betterttv.net/3/cached/emotes/global',
            'bttv_user' => "https://api.betterttv.net/3/cached/users/twitch/{$channelId}",
            'ffz_global' => 'https://api.frankerfacez.com/v1/set/global',
            'ffz_room' => "https://api.frankerfacez.com/v1/room/id/{$channelId}",
            '7tv_global' => 'https://7tv.io/v3/emote-sets/global',
            '7tv_user' => "https://7tv.io/v3/users/twitch/{$channelId}",
        ];
        foreach ($emotes as $name => $url) {
            $this->saveJson("{$out}/emotes/{$name}.json", $this->plain()->get($url)->throw()->body(), self::TRIM[$name] ?? null);
            $this->line("emotes/{$name}.json");
        }

        // Chat (private, never committed)
        $recent = $this->plain()->get("https://recent-messages.robotty.de/api/v2/recent-messages/{$liveLogin}?limit=50");
        file_put_contents("{$private}/recent-messages.json", $recent->body());
        $this->captureIrc($liveLogin, "{$private}/irc.txt");

        // Video
        $ok = $this->captureVideo($gql, $liveLogin, "{$out}/hls", $gql->playbackHash(), (int) $this->option('ad-wait'));

        return $ok ? 0 : 1;
    }

    private function captureBrowse(GqlClient $gql, string $out): void
    {
        $this->saveGql($out, 'top_categories', $gql->query(GqlQueries::TOP_CATEGORIES, ['first' => 30]));

        $this->saveGql($out, 'top_streams', $gql->query(GqlQueries::TOP_STREAMS, ['first' => 30]));

        $category = $gql->query(GqlQueries::CATEGORY_BY_SLUG, ['slug' => 'just-chatting']);
        $this->saveGql($out, 'category_by_slug', $category);

        $this->saveGql($out, 'category_streams_filtered', $gql->query(GqlQueries::CATEGORY_STREAMS_FILTERED, [
            'id' => $category['game']['id'],
            'first' => 30,
            'languages' => ['DE'],
            'tags' => ['Deutsch'],
        ]));

        // Twitch refuses searchFor and cursors, so search is three first-page queries; 40 results is enough to test slicing.
        $this->saveGql($out, 'search_users', $gql->query(GqlQueries::SEARCH_USERS, ['q' => 'minecraft', 'first' => 40]));
        $this->saveGql($out, 'search_categories_page', $gql->query(GqlQueries::SEARCH_GAMES, ['q' => 'minecraft', 'first' => 40]));
        $this->saveGql($out, 'search_streams', $gql->query(GqlQueries::SEARCH_STREAMS, ['q' => 'minecraft', 'first' => 40]));
    }

    /** About data of the first channel with text panels, an extension panel, socials and an upcoming schedule with categories, and the schedules of two channels. */
    private function captureAbout(GqlClient $gql, string $out): bool
    {
        $this->saveGql($out, 'users_schedule', $gql->query(GqlQueries::USERS_SCHEDULE, ['logins' => ['cohhcarnage', 'itmejp']]));

        foreach (['hasanabi', 'caedrel', 'itmejp', 'cohhcarnage', 'shroud', 'lirik'] as $login) {
            $data = $gql->query(GqlQueries::CHANNEL_ABOUT, ['login' => $login]);
            $panels = $data['user']['panels'] ?? [];
            $segments = $data['user']['channel']['schedule']['segmentList']['edges'] ?? [];
            $complete = collect($panels)->contains(fn ($p) => ($p['__typename'] ?? null) !== 'DefaultPanel')
                && collect($panels)->contains(fn ($p) => ! empty($p['title']) && ! empty($p['imageURL']))
                && ! empty($data['user']['channel']['socialMedias'])
                && collect($segments)->contains(fn ($s) => ! empty($s['node']['categories']));
            if ($complete) {
                $this->saveGql($out, 'channel_about', $data);

                return true;
            }
        }
        $this->error('No channel with panels, socials and a schedule found');

        return false;
    }

    /** Past broadcasts, clips and chat replay of a channel with archives, plus the VOD playlists. */
    private function captureVods(GqlClient $gql, string $out): bool
    {
        $login = 'shroud';
        $videos = $gql->query(GqlQueries::CHANNEL_VIDEOS, ['login' => $login, 'first' => 5, 'type' => 'ARCHIVE', 'sort' => 'TIME']);
        $this->saveGql($out, 'channel_videos', $videos);
        $id = $videos['user']['videos']['edges'][0]['node']['id'] ?? null;
        if ($id === null) {
            $this->error("No VOD found for {$login}");

            return false;
        }

        $this->saveGql($out, 'users_videos', $gql->query(GqlQueries::USERS_VIDEOS, ['logins' => [$login, 'gorgc'], 'first' => 3, 'type' => null]));
        $this->saveGql($out, 'users_clips', $gql->query(GqlQueries::USERS_CLIPS, ['logins' => [$login, 'gorgc'], 'first' => 3, 'period' => 'LAST_WEEK']));
        $this->saveGql($out, 'channel_clips', $gql->query(GqlQueries::CHANNEL_CLIPS, ['login' => $login, 'first' => 5, 'period' => 'LAST_WEEK']));
        $this->saveGql($out, 'category_clips', $gql->query(GqlQueries::CATEGORY_CLIPS, ['id' => '509658', 'first' => 5, 'period' => 'LAST_WEEK']));
        $this->saveGql($out, 'video', $gql->query(GqlQueries::VIDEO, ['id' => $id]));

        $tokenData = $gql->query(GqlQueries::VIDEO_TOKEN, ['id' => $id]);
        $this->saveGql($out, 'video_token', $tokenData);
        $this->saveGql($out, 'video_comments', $gql->query(GqlQueries::VIDEO_COMMENTS, ['id' => $id, 'offset' => 600]));

        $slug = $gql->query(GqlQueries::CHANNEL_CLIPS, ['login' => $login, 'first' => 1, 'period' => 'LAST_WEEK'])['user']['clips']['edges'][0]['node']['slug'] ?? null;
        if ($slug === null) {
            $this->error("No clip found for {$login}");

            return false;
        }
        $this->saveGql($out, 'clip', $gql->query(GqlQueries::CLIP, ['slug' => $slug]));

        $token = $tokenData['videoPlaybackAccessToken'];
        $master = $this->plain()->get("https://usher.ttvnw.net/vod/v2/{$id}.m3u8", [
            'sig' => $token['signature'],
            'token' => $token['value'],
            'allow_source' => 'true',
            'allow_audio_only' => 'true',
        ])->throw()->body();
        $this->saveText("{$out}/hls/vod_master.m3u8", $master);
        $this->line('hls/vod_master.m3u8');

        $variantUrl = $this->pickVariant($master);
        if ($variantUrl === null) {
            $this->error('No variant playlist in VOD master');

            return false;
        }
        $this->saveText("{$out}/hls/vod_media.m3u8", $this->plain()->get($variantUrl)->throw()->body());
        $this->line('hls/vod_media.m3u8');

        return true;
    }

    private function plain()
    {
        return Http::withHeaders(['User-Agent' => config('relay.user_agent')])->timeout(20);
    }

    private function saveGql(string $out, string $name, array $data): void
    {
        $this->saveJson("{$out}/gql/{$name}.json", json_encode(['data' => $data]));
        $this->line("gql/{$name}.json");
    }

    private function saveJson(string $path, string $raw, ?array $trim = null): void
    {
        $decoded = json_decode($raw, true);
        if ($decoded !== null && $trim !== null) {
            [$key, $keep] = $trim;
            $list = data_get($decoded, $key);
            if (is_array($list)) {
                data_set($decoded, $key, array_slice($list, 0, $keep));
            }
        }
        $pretty = $decoded === null
            ? $raw
            : json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents($path, FixtureScrubber::scrub($pretty)."\n");
    }

    private function saveText(string $path, string $raw): void
    {
        file_put_contents($path, FixtureScrubber::scrub($raw));
    }

    /**
     * @param-out array<string, mixed> $raw
     *
     * @return array{value: string, signature: string}
     */
    private function fetchToken(GqlClient $gql, string $login, string $hash, ?array &$raw = null): array
    {
        $raw = $gql->persisted(
            'PlaybackAccessToken',
            $hash,
            ['isLive' => true, 'login' => $login, 'isVod' => false, 'vodID' => '', 'playerType' => 'site', 'platform' => 'web'],
            GqlQueries::PLAYBACK_TOKEN,
            ['X-Device-Id' => bin2hex(random_bytes(16))],
        );

        return $raw['streamPlaybackAccessToken'];
    }

    private function captureVideo(GqlClient $gql, string $login, string $hlsDir, string $hash, int $adWait): bool
    {
        $token = $this->fetchToken($gql, $login, $hash, $raw);
        $this->saveGql(dirname($hlsDir), 'playback_token', $raw);

        $master = $this->plain()->get("https://usher.ttvnw.net/api/v2/channel/hls/{$login}.m3u8", [
            'sig' => $token['signature'],
            'token' => $token['value'],
            'allow_source' => 'true',
            'allow_audio_only' => 'true',
            'p' => random_int(100000, 9999999),
        ])->throw()->body();
        $this->saveText("{$hlsDir}/master.m3u8", $master);
        $this->line('hls/master.m3u8');

        $variantUrl = $this->pickVariant($master);
        if ($variantUrl === null) {
            $this->error('No variant playlist in master');

            return false;
        }

        $live = false;
        $ad = false;
        $deadline = microtime(true) + $adWait;
        while (microtime(true) < $deadline && ! ($live && $ad)) {
            $media = $this->plain()->get($variantUrl)->throw()->body();
            $hasAd = $this->hasNonLiveTitle($media);
            if ($hasAd && ! $ad) {
                $this->saveText("{$hlsDir}/media_ad.m3u8", $media);
                $this->line('hls/media_ad.m3u8');
                $ad = true;
            } elseif (! $hasAd && ! $live) {
                $this->saveText("{$hlsDir}/media_live.m3u8", $media);
                $this->line('hls/media_live.m3u8');
                $live = true;
            }
            if (! ($live && $ad)) {
                sleep(2);
            }
        }

        if (! $ad || ! $live) {
            $this->error('No ad captured: re-run later');

            return false;
        }

        return true;
    }

    private function pickVariant(string $master): ?string
    {
        $first = null;
        $name = null;
        foreach (preg_split('/\r?\n/', $master) as $line) {
            if (str_starts_with($line, '#EXT-X-MEDIA:') && preg_match('/NAME="([^"]*)"/', $line, $m)) {
                $name = $m[1];
            } elseif ($line !== '' && $line[0] !== '#') {
                if (str_starts_with((string) $name, '720p')) {
                    return $line;
                }
                $first ??= $line;
            }
        }

        return $first;
    }

    private function hasNonLiveTitle(string $media): bool
    {
        preg_match_all('/^#EXTINF:[\d.]+,(.*)$/m', $media, $m);
        foreach ($m[1] as $title) {
            if (! str_starts_with(trim($title), 'live')) {
                return true;
            }
        }

        return false;
    }

    private function captureIrc(string $login, string $path): void
    {
        $this->line('Reading 60 s of chat from #'.$login);
        file_put_contents($path, '');
        connect('wss://irc-ws.chat.twitch.tv')->then(function (WebSocket $conn) use ($login, $path) {
            $conn->on('message', function ($msg) use ($conn, $path) {
                $text = (string) $msg;
                file_put_contents($path, $text, FILE_APPEND);
                if (Str::startsWith($text, 'PING')) {
                    $conn->send('PONG :tmi.twitch.tv');
                }
            });
            $conn->send('CAP REQ :twitch.tv/tags twitch.tv/commands');
            $conn->send('NICK justinfan12345');
            $conn->send('JOIN #'.$login);
            Loop::addTimer(60, fn () => $conn->close());
        }, function (\Throwable $e) {
            $this->warn('IRC connection failed: '.$e->getMessage());
        });
        Loop::run();
    }
}
