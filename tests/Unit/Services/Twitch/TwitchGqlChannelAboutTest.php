<?php

use App\Services\Twitch\TwitchGqlService;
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
            ['name' => 'instagram', 'url' => 'https://www.instagram.com/hasandpiker'],
            ['name' => 'discord', 'url' => 'https://www.discord.gg/hasan'],
            ['name' => 'twitter', 'url' => 'https://www.twitter.com/hasanthehun'],
            ['name' => 'youtube', 'url' => 'https://www.youtube.com/hasanabi'],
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
        ['name' => 'site', 'url' => 'http://example.com'],
        ['name' => 'discord', 'url' => 'https://discord.gg/x'],
        ['name' => null, 'url' => 'https://example.com/nameless'],
    ];
    fakeAbout($body);

    $about = app(TwitchGqlService::class)->channelAbout('hasanabi');

    expect($about['description'])->toBeNull()
        ->and($about['schedule'])->toBe([])
        ->and($about['panels'])->toBe([
            ['title' => 'Rules', 'description' => 'Be nice', 'image_url' => null, 'link_url' => null],
            ['title' => null, 'description' => null, 'image_url' => 'https://panels.twitch.tv/panel-1-image-a', 'link_url' => null],
        ])
        ->and($about['socials'])->toBe([['name' => 'discord', 'url' => 'https://discord.gg/x']]);
});

test('about without a channel, panels or segments gives empty lists', function () {
    fakeAbout(['data' => ['user' => ['description' => null, 'panels' => null, 'channel' => null]]]);

    expect(app(TwitchGqlService::class)->channelAbout('hasanabi'))
        ->toBe(['description' => null, 'panels' => [], 'socials' => [], 'schedule' => []]);

    Cache::flush();
    fakeAbout(['data' => ['user' => ['description' => null, 'panels' => [], 'channel' => ['socialMedias' => null, 'schedule' => ['segments' => null]]]]]);

    expect(app(TwitchGqlService::class)->channelAbout('hasanabi')['schedule'])->toBe([]);

    Cache::flush();
    fakeAbout(['data' => ['user' => ['description' => null, 'panels' => [], 'channel' => ['socialMedias' => [], 'schedule' => ['segments' => [
        ['startAt' => 'not a time', 'endAt' => null, 'title' => 'x', 'categories' => []],
        ['startAt' => null, 'endAt' => '2027-01-01T00:00:00Z', 'title' => 'y', 'categories' => null],
        ['startAt' => '2027-01-01T00:00:00Z', 'endAt' => 'garbage', 'title' => null, 'categories' => null],
    ]]]]]]);

    expect(app(TwitchGqlService::class)->channelAbout('hasanabi')['schedule'])
        ->toBe([['start_at' => '2027-01-01T00:00:00Z', 'end_at' => null, 'title' => null, 'category' => null]]);
});

test('about keeps at most 20 upcoming segments and drops past ones', function () {
    $segment = fn (string $start, ?string $end) => ['startAt' => $start, 'endAt' => $end, 'title' => '', 'categories' => []];
    $segments = [
        $segment('2026-12-19T10:00:00Z', '2026-12-19T12:00:00Z'),
        $segment('2026-12-20T10:00:00Z', null),
        // Started, not over: still on the schedule.
        $segment('2026-12-21T10:00:00Z', '2026-12-21T14:00:00Z'),
    ];
    for ($day = 0; $day < 25; $day++) {
        $segments[] = $segment(Carbon::parse('2026-12-22T18:00:00Z')->addDays($day)->format('Y-m-d\TH:i:s\Z'), null);
    }
    $body = aboutFixture();
    $body['data']['user']['channel']['schedule']['segments'] = $segments;
    fakeAbout($body);

    $schedule = app(TwitchGqlService::class)->channelAbout('hasanabi')['schedule'];

    expect($schedule)->toHaveCount(20)
        ->and($schedule[0])->toBe(['start_at' => '2026-12-21T10:00:00Z', 'end_at' => '2026-12-21T14:00:00Z', 'title' => null, 'category' => null])
        ->and($schedule[1]['start_at'])->toBe('2026-12-22T18:00:00Z')
        ->and($schedule[19]['start_at'])->toBe('2027-01-09T18:00:00Z');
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
