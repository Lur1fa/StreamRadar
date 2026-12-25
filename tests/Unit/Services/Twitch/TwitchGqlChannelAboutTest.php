<?php

use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** The captured About response (hasanabi: three text panels, one extension panel, socials and a week of schedule). */
function aboutFixture(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/channel_about.json')), true);
}

function fakeAbout(array $body): void
{
    Http::swap(new Factory);
    Http::fake(['gql.twitch.tv/*' => Http::response($body)]);
}

/** A channel's schedule with these segments, as Twitch answers it. */
function plannedStreams(array $segments, ?array $interruption = null): array
{
    return ['interruption' => $interruption, 'segmentList' => ['edges' => array_map(fn (array $segment) => ['node' => $segment], $segments)]];
}

beforeEach(function () {
    Cache::flush();
    // The fixture's first segment (Dec 20, 19:00 – Dec 21, 07:00 UTC) has ended; the other six are upcoming.
    Carbon::setTestNow('2026-12-21T12:00:00Z');
});

afterEach(fn () => Carbon::setTestNow());

test('about maps panels, socials and schedule', function () {
    fakeAbout(aboutFixture());

    $about = app(TwitchGqlService::class)->channelAbout('HasanAbi');

    expect(array_keys($about))->toBe(['description', 'panels', 'socials', 'schedule'])
        ->and($about['description'])->toBe("i'm a political commentator irl trying to avoid heated gaming moments")
        ->and($about['panels'])->toHaveCount(3)
        ->and($about['panels'][0])->toBe([
            'title' => 'DONO IF YOU WANT IDC NO TTS',
            'description' => null,
            'image_url' => 'https://panels.twitch.tv/panel-207813352-image-8eb3a80c-a98d-4ef4-8fa8-995811fccb6e',
            'link_url' => 'https://streamlabs.com/hasanabi/tip',
        ])
        ->and($about['panels'][1]['description'])->toBe("Subscribe to get:\nLink privileges in chat\nBest emotes in the game\nMy father to respect me")
        ->and($about['socials'])->toBe([
            ['name' => 'instagram', 'title' => 'instagram', 'url' => 'https://www.instagram.com/hasandpiker'],
            ['name' => 'discord', 'title' => 'discord', 'url' => 'https://www.discord.gg/hasan'],
            ['name' => 'twitter', 'title' => 'twitter', 'url' => 'https://www.twitter.com/hasanthehun'],
            ['name' => 'youtube', 'title' => 'youtube', 'url' => 'https://www.youtube.com/hasanabi'],
        ])
        ->and($about['schedule'])->toHaveCount(6)
        ->and($about['schedule'][0])->toBe([
            'start_at' => '2026-12-21T19:00:00Z',
            'end_at' => '2026-12-22T07:00:00Z',
            'title' => 'news + reacts + gaming later',
            'category' => 'Just Chatting',
        ]);

    Http::assertSent(fn (Request $r) => $r->data()['variables'] === ['login' => 'hasanabi']
        && str_contains($r->data()['query'], '... on DefaultPanel'));
});

test('about data tolerates gaps', function () {
    $body = aboutFixture();
    $body['data']['user']['description'] = '';
    $body['data']['user']['channel']['schedule'] = null;
    $body['data']['user']['panels'] = [
        ['__typename' => 'ExtensionPanel'],
        ['__typename' => 'DefaultPanel', 'title' => null, 'description' => null, 'imageURL' => null, 'linkURL' => 'https://example.com/'],
        ['__typename' => 'DefaultPanel', 'title' => ' ', 'description' => '', 'imageURL' => '', 'linkURL' => null],
        ['__typename' => 'DefaultPanel', 'title' => 'Rules', 'description' => 'Be nice', 'imageURL' => null, 'linkURL' => 'http://example.com/rules'],
        ['__typename' => 'DefaultPanel', 'title' => null, 'description' => null, 'imageURL' => 'https://panels.twitch.tv/panel-1-image-a', 'linkURL' => 'javascript:alert(1)'],
        [],
    ];
    $body['data']['user']['channel']['socialMedias'] = [
        ['name' => 'site', 'title' => 'Site', 'url' => 'http://example.com'],
        ['name' => 'discord', 'title' => 'Discord', 'url' => 'https://discord.gg/x'],
        ['name' => null, 'title' => 'Nameless', 'url' => 'https://example.com/nameless'],
    ];
    fakeAbout($body);

    $about = app(TwitchGqlService::class)->channelAbout('hasanabi');

    expect($about['description'])->toBeNull()
        ->and($about['schedule'])->toBe([])
        ->and($about['panels'])->toBe([
            ['title' => 'Rules', 'description' => 'Be nice', 'image_url' => null, 'link_url' => null],
            ['title' => null, 'description' => null, 'image_url' => 'https://panels.twitch.tv/panel-1-image-a', 'link_url' => null],
        ])
        ->and($about['socials'])->toBe([['name' => 'discord', 'title' => 'Discord', 'url' => 'https://discord.gg/x']]);
});

test('about without a channel, panels or segments gives empty lists', function () {
    fakeAbout(['data' => ['user' => ['description' => null, 'panels' => null, 'channel' => null]]]);

    expect(app(TwitchGqlService::class)->channelAbout('hasanabi'))
        ->toBe(['description' => null, 'panels' => [], 'socials' => [], 'schedule' => []]);

    Cache::flush();
    fakeAbout(['data' => ['user' => ['description' => null, 'panels' => [], 'channel' => ['socialMedias' => null, 'schedule' => ['segmentList' => null]]]]]);

    expect(app(TwitchGqlService::class)->channelAbout('hasanabi')['schedule'])->toBe([]);

    Cache::flush();
    fakeAbout(['data' => ['user' => ['description' => null, 'panels' => [], 'channel' => ['socialMedias' => [], 'schedule' => plannedStreams([
        ['startAt' => 'not a time', 'endAt' => null, 'title' => 'x', 'categories' => []],
        ['startAt' => null, 'endAt' => '2027-01-01T00:00:00Z', 'title' => 'y', 'categories' => null],
        ['startAt' => '2027-01-01T00:00:00Z', 'endAt' => 'garbage', 'title' => null, 'categories' => null],
    ])]]]]);

    expect(app(TwitchGqlService::class)->channelAbout('hasanabi')['schedule'])
        ->toBe([['start_at' => '2027-01-01T00:00:00Z', 'end_at' => null, 'title' => null, 'category' => null]]);
});

test('about keeps the upcoming segments and drops past ones', function () {
    $segment = fn (string $start, ?string $end) => ['startAt' => $start, 'endAt' => $end, 'title' => '', 'categories' => []];
    $segments = [
        $segment('2026-12-19T10:00:00Z', '2026-12-19T12:00:00Z'),
        $segment('2026-12-20T10:00:00Z', null),
        // Started, not over: still on the schedule.
        $segment('2026-12-21T10:00:00Z', '2026-12-21T14:00:00Z'),
        // Without an end it stays for three hours.
        $segment('2026-12-21T09:00:00Z', null),
        $segment('2026-12-21T09:01:00Z', null),
    ];
    for ($day = 0; $day < 25; $day++) {
        $segments[] = $segment(Carbon::parse('2026-12-22T18:00:00Z')->addDays($day)->format('Y-m-d\TH:i:s\Z'), null);
    }
    $body = aboutFixture();
    $body['data']['user']['channel']['schedule'] = plannedStreams($segments);
    fakeAbout($body);

    $schedule = app(TwitchGqlService::class)->channelAbout('hasanabi')['schedule'];

    expect($schedule)->toHaveCount(27)
        ->and($schedule[0]['start_at'])->toBe('2026-12-21T09:01:00Z')
        ->and($schedule[1])->toBe(['start_at' => '2026-12-21T10:00:00Z', 'end_at' => '2026-12-21T14:00:00Z', 'title' => null, 'category' => null])
        ->and($schedule[2]['start_at'])->toBe('2026-12-22T18:00:00Z');
});

test('social names are lowercased and titles are trimmed or null', function () {
    $body = aboutFixture();
    $body['data']['user']['channel']['socialMedias'] = [
        ['name' => 'YouTube', 'title' => ' youtube ', 'url' => 'https://YouTube.com/lirik?sub_confirmation=1'],
        ['name' => 'amazon', 'title' => 'Free !Prime Sub', 'url' => 'https://twitch.amazon.com/tp'],
        ['name' => 'Twitter', 'title' => '', 'url' => 'https://twitter.com/x'],
        ['name' => 'tiktok', 'url' => 'https://tiktok.com/@x'],
    ];
    fakeAbout($body);

    expect(app(TwitchGqlService::class)->channelAbout('hasanabi')['socials'])->toBe([
        ['name' => 'youtube', 'title' => 'youtube', 'url' => 'https://YouTube.com/lirik?sub_confirmation=1'],
        ['name' => 'amazon', 'title' => 'Free !Prime Sub', 'url' => 'https://twitch.amazon.com/tp'],
        ['name' => 'twitter', 'title' => null, 'url' => 'https://twitter.com/x'],
        ['name' => 'tiktok', 'title' => null, 'url' => 'https://tiktok.com/@x'],
    ]);
});

test('links with userinfo are rejected', function () {
    $body = aboutFixture();
    $panel = fn (string $link) => ['__typename' => 'DefaultPanel', 'title' => 'T', 'description' => null, 'imageURL' => null, 'linkURL' => $link];
    $body['data']['user']['panels'] = [
        $panel('https://user@evil.example/'),
        $panel('https://user:pass@evil.example/x'),
        $panel('https://good.example/path?q=1'),
    ];
    $body['data']['user']['channel']['socialMedias'] = [
        ['name' => 'discord', 'title' => 'Discord', 'url' => 'https://discord.gg@evil.example/'],
        ['name' => 'twitter', 'title' => 'Twitter', 'url' => 'https://twitter.com/x'],
    ];
    fakeAbout($body);

    $about = app(TwitchGqlService::class)->channelAbout('hasanabi');

    expect(array_column($about['panels'], 'link_url'))->toBe([null, null, 'https://good.example/path?q=1'])
        ->and(array_column($about['socials'], 'name'))->toBe(['twitter']);
});

test('schedule segments are sorted by start', function () {
    $segment = fn (string $start) => ['startAt' => $start, 'endAt' => null, 'title' => '', 'categories' => []];
    $starts = [];
    for ($day = 0; $day < 22; $day++) {
        $starts[] = Carbon::parse('2026-12-22T18:00:00Z')->addDays($day)->format('Y-m-d\TH:i:s\Z');
    }
    // Newest first, with an offset timestamp and a past segment mixed in.
    $segments = array_map($segment, array_reverse($starts));
    array_splice($segments, 5, 0, [$segment('2026-12-20T10:00:00Z'), $segment('2026-12-22T10:00:00-05:00')]);
    $body = aboutFixture();
    $body['data']['user']['channel']['schedule'] = plannedStreams($segments);
    fakeAbout($body);

    $schedule = array_column(app(TwitchGqlService::class)->channelAbout('hasanabi')['schedule'], 'start_at');

    // 10:00 at -05:00 is 15:00 UTC, before 18:00 UTC the same day.
    expect($schedule)->toBe(['2026-12-22T10:00:00-05:00', ...$starts]);
});

test('about is null for an unknown user', function () {
    fakeAbout(['data' => ['user' => null]]);

    expect(app(TwitchGqlService::class)->channelAbout('nosuchuser'))->toBeNull();
});

test('about is cached for 10 minutes per login', function () {
    fakeAbout(aboutFixture());
    $twitch = app(TwitchGqlService::class);

    $twitch->channelAbout('hasanabi');
    $twitch->channelAbout('HasanAbi');
    Http::assertSentCount(1);

    $twitch->channelAbout('shroud');
    Http::assertSentCount(2);

    Carbon::setTestNow(now()->addMinutes(11));
    $twitch->channelAbout('hasanabi');
    Http::assertSentCount(3);
});

test('cancelled streams and those in an announced break are left out', function () {
    $segment = fn (string $start, bool $cancelled = false) => ['startAt' => $start, 'endAt' => null, 'title' => '', 'isCancelled' => $cancelled, 'categories' => []];
    $segments = [
        $segment('2026-12-22T18:00:00Z'),
        $segment('2026-12-23T18:00:00Z', true),
        $segment('2026-12-24T18:00:00Z'),
        $segment('2026-12-25T17:00:00Z'),
        $segment('2026-12-26T18:00:00Z'),
    ];
    $body = aboutFixture();
    $body['data']['user']['channel']['schedule'] = plannedStreams($segments, ['startAt' => '2026-12-24T18:00:00Z', 'endAt' => '2026-12-26T18:00:00Z']);
    fakeAbout($body);

    expect(array_column(app(TwitchGqlService::class)->channelAbout('hasanabi')['schedule'], 'start_at'))
        ->toBe(['2026-12-22T18:00:00Z', '2026-12-26T18:00:00Z']);
});

test('scheduleByUsers merges the next 7 days of all channels, next one first', function () {
    $segment = fn (string $start, ?string $end = null) => ['startAt' => $start, 'endAt' => $end, 'title' => 'x', 'categories' => [['name' => 'Chess']]];
    $user = fn (string $login, ?array $schedule) => ['id' => $login, 'login' => $login, 'displayName' => ucfirst($login), 'profileImageURL' => null, 'channel' => ['schedule' => $schedule]];
    fakeAbout(['data' => ['users' => [
        // Running, soon and just too late.
        $user('anna', plannedStreams([$segment('2026-12-21T10:00:00Z', '2026-12-21T14:00:00Z'), $segment('2026-12-28T11:59:00Z'), $segment('2026-12-28T12:00:00Z')])),
        $user('bert', plannedStreams([$segment('2026-12-21T08:00:00Z', '2026-12-21T11:00:00Z'), $segment('2026-12-22T10:00:00Z')])),
        $user('cleo', null),
        null,
    ]]]);

    $service = app(TwitchGqlService::class);
    $schedule = $service->scheduleByUsers(['Bert', 'anna', 'cleo', 'gone', 'bert']);

    expect(array_map(fn (array $s) => [$s['owner']['login'], $s['start_at']], $schedule))->toBe([
        ['anna', '2026-12-21T10:00:00Z'],
        ['bert', '2026-12-22T10:00:00Z'],
        ['anna', '2026-12-28T11:59:00Z'],
    ])
        ->and($schedule[1])->toBe([
            'start_at' => '2026-12-22T10:00:00Z', 'end_at' => null, 'title' => 'x', 'category' => 'Chess',
            'owner' => ['id' => 'bert', 'login' => 'bert', 'display_name' => 'Bert', 'profile_image_url' => null],
        ]);
    Http::assertSent(fn (Request $r) => $r->data()['variables'] === ['logins' => ['anna', 'bert', 'cleo', 'gone']]);

    $service->scheduleByUsers(['anna', 'bert', 'cleo', 'gone']);
    Http::assertSentCount(1);
});

test('scheduleByUsers reads what Twitch answers', function () {
    Carbon::setTestNow('2026-12-25T21:00:00Z');
    fakeAbout(json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/users_schedule.json')), true));

    $schedule = app(TwitchGqlService::class)->scheduleByUsers(['cohhcarnage', 'itmejp']);

    expect(array_map(fn (array $s) => [$s['owner']['login'], $s['start_at'], $s['title']], array_slice($schedule, 0, 3)))->toBe([
        ['itmejp', '2026-12-25T18:00:00Z', 'A little game called Path of Exile 2'],
        ['cohhcarnage', '2026-12-26T13:00:00Z', 'Saturday Stream!'],
        ['itmejp', '2026-12-26T18:00:00Z', 'PoE2'],
    ]);
});

test('scheduleByUsers keeps only what it can show in the cache', function (int $channels, int $kept) {
    $user = fn (int $i) => ['id' => "{$i}", 'login' => "user{$i}", 'displayName' => "User{$i}", 'channel' => ['schedule' => plannedStreams(array_map(
        fn (int $hours) => ['startAt' => now()->addHours($hours)->toIso8601ZuluString(), 'endAt' => null, 'title' => '', 'categories' => []],
        range(1, 30 * 12, 12),
    ))]];
    fakeAbout(['data' => ['users' => array_map($user, range(1, $channels))]]);
    Cache::spy()->shouldReceive('remember')->once()->andReturnUsing(function ($key, $seconds, $load) use (&$cached) {
        return $cached = $load();
    });

    app(TwitchGqlService::class)->scheduleByUsers(['anna']);

    expect($cached)->toHaveCount($kept)->and(end($cached)['start_at'])->toBeLessThan('2026-12-28T12:05:00Z');
})->with([[10, 140], [100, 1000]]);

test('scheduleByUsers does not take a failed lookup for an empty schedule', function () {
    fakeAbout([
        'data' => ['users' => [['id' => '1', 'login' => 'anna', 'channel' => ['schedule' => null]]]],
        'errors' => [['message' => 'service timeout', 'path' => ['users', 0, 'channel', 'schedule']]],
    ]);

    expect(fn () => app(TwitchGqlService::class)->scheduleByUsers(['anna']))->toThrow(TwitchUnavailable::class);

    // One channel less doesn't hide the others.
    $planned = plannedStreams([['startAt' => '2026-12-22T10:00:00Z', 'endAt' => null, 'title' => '', 'categories' => []]]);
    fakeAbout([
        'data' => ['users' => [['id' => '1', 'login' => 'anna', 'channel' => ['schedule' => null]], ['id' => '2', 'login' => 'bert', 'channel' => ['schedule' => $planned]]]],
        'errors' => [['message' => 'service timeout', 'path' => ['users', 0, 'channel', 'schedule']]],
    ]);
    expect(app(TwitchGqlService::class)->scheduleByUsers(['anna', 'bert']))->toHaveCount(1);
});

test('scheduleByUsers sends nothing without channels', function () {
    fakeAbout([]);

    expect(app(TwitchGqlService::class)->scheduleByUsers([]))->toBe([]);
    Http::assertNothingSent();
});
