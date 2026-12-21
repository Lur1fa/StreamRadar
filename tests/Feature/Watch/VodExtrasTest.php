<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const EXTRAS_URL = '/watch/video/2955176565/extras';

beforeEach(function () {
    config(['relay.secret' => 'test-secret']);
    Cache::flush();
    $this->travelTo(CarbonImmutable::createFromTimestamp(1797364980));
});

/** The recorded Twitch answer, with changes to the video. */
function vodExtrasVideo(array $changes = []): array
{
    $body = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/video_extras.json')), true);
    $body['data']['video'] = [...$body['data']['video'], ...$changes];

    return $body;
}

function vodExtrasFake(array $changes = [], int $storyboard = 200): void
{
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(vodExtrasVideo($changes)),
        '*.cloudfront.net/*' => Http::response($storyboard === 200 ? file_get_contents(base_path('tests/Fixtures/twitch/storyboard.json')) : '', $storyboard),
    ]);
}

function vodExtrasRequests(string $needle): int
{
    return count(Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), $needle)));
}

function vodExtrasMoment(int $ms, string $name): array
{
    return ['node' => ['description' => $name, 'positionMilliseconds' => $ms, 'details' => ['game' => ['displayName' => $name]]]];
}

test('guests are redirected', function () {
    $this->get(EXTRAS_URL)->assertRedirect();
});

test('chapters, muted parts and previews come with the relay cookie', function () {
    $this->actingAs(User::factory()->create());
    vodExtrasFake();

    $response = $this->get(EXTRAS_URL)->assertOk()->assertPlainCookie('sr_relay');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->json('chapters'))->toBe([
            ['start' => 0, 'title' => 'Just Chatting'],
            ['start' => 1347, 'title' => 'Special Events'],
            ['start' => 1547, 'title' => 'The Game Awards'],
            ['start' => 15247, 'title' => 'Just Chatting'],
            ['start' => 16913, 'title' => 'ROBLOX'],
            ['start' => 18206, 'title' => 'Just Chatting'],
        ])
        // Twitch lists blocks of three minutes: blocks that follow each other are one part.
        ->and($response->json('muted'))->toBe([
            ['start' => 0, 'end' => 180],
            ['start' => 6506, 'end' => 6687],
            ['start' => 13193, 'end' => 13375],
            ['start' => 15902, 'end' => 16082],
            ['start' => 16802, 'end' => 16982],
            ['start' => 17706, 'end' => 17886],
            ['start' => 18247, 'end' => 18427],
            ['start' => 18967, 'end' => 19147],
            ['start' => 19867, 'end' => 20227],
            ['start' => 21847, 'end' => 22027],
        ])
        ->and($response->json('previews.interval'))->toBe(125)
        ->and($response->json('previews.width'))->toBe(220)
        ->and($response->json('previews.height'))->toBe(124)
        ->and($response->json('previews.cols'))->toBe(5)
        ->and($response->json('previews.rows'))->toBe(10)
        ->and($response->json('previews.count'))->toBe(200)
        ->and($response->json('previews.images'))->toHaveCount(4);

    foreach ($response->json('previews.images') as $i => $url) {
        expect($url)->toMatch('#^/relay/v/[A-Za-z0-9_-]{22}/'.(1797364980 + 21600)."/d2vi6trrdongqn\\.cloudfront\\.net/[^/]+/storyboards/2955176565-high-{$i}\\.jpg$#");
    }
});

test('a single chapter says nothing', function () {
    $this->actingAs(User::factory()->create());
    vodExtrasFake(['moments' => ['edges' => [vodExtrasMoment(0, 'Chess')]]]);

    $this->get(EXTRAS_URL)->assertOk()->assertJsonPath('chapters', []);
});

test('the same category twice in a row is one chapter', function () {
    $this->actingAs(User::factory()->create());
    vodExtrasFake(['moments' => ['edges' => [vodExtrasMoment(0, 'Chess'), vodExtrasMoment(60_000, 'Chess'), vodExtrasMoment(90_500, 'Dota 2')]]]);

    $this->get(EXTRAS_URL)->assertOk()->assertJsonPath('chapters', [['start' => 0, 'title' => 'Chess'], ['start' => 90, 'title' => 'Dota 2']]);
});

test('a video without any of it answers empty', function () {
    $this->actingAs(User::factory()->create());
    vodExtrasFake(['moments' => null, 'muteInfo' => null, 'seekPreviewsURL' => null]);

    $this->get(EXTRAS_URL)->assertOk()->assertExactJson(['chapters' => [], 'muted' => [], 'previews' => null]);
});

test('a running recording has no previews yet, and Twitch is not asked for them', function () {
    $this->actingAs(User::factory()->create());
    vodExtrasFake(['status' => 'RECORDING']);

    $response = $this->get(EXTRAS_URL)->assertOk()->assertJsonPath('previews', null);
    expect($response->json('chapters'))->toHaveCount(6)
        ->and(vodExtrasRequests('cloudfront.net'))->toBe(0);
});

test('refused or unusable previews leave the rest', function (int $status, mixed $body) {
    $this->actingAs(User::factory()->create());
    Http::fake([
        '*gql.twitch.tv/*' => Http::response(vodExtrasVideo()),
        '*.cloudfront.net/*' => Http::response($body, $status),
    ]);

    $response = $this->get(EXTRAS_URL)->assertOk()->assertJsonPath('previews', null);
    expect($response->json('chapters'))->toHaveCount(6);
})->with([
    'refused' => [403, ''],
    'not JSON' => [200, '<html>'],
    'no sheets' => [200, [['count' => 200, 'width' => 220, 'height' => 124, 'rows' => 10, 'cols' => 5, 'interval' => 125, 'images' => []]]],
    'zero interval' => [200, [['count' => 200, 'width' => 220, 'height' => 124, 'rows' => 10, 'cols' => 5, 'interval' => 0, 'images' => ['a.jpg']]]],
    'a sheet elsewhere' => [200, [['count' => 200, 'width' => 220, 'height' => 124, 'rows' => 10, 'cols' => 5, 'interval' => 125, 'images' => ['../../a.jpg']]]],
]);

test('Twitch is asked once for everyone, the links are per session', function () {
    vodExtrasFake();
    $this->actingAs(User::factory()->create());
    $first = $this->get(EXTRAS_URL)->assertOk()->json('previews.images.0');
    $this->flushSession();
    $this->actingAs(User::factory()->create());
    $second = $this->get(EXTRAS_URL)->assertOk()->json('previews.images.0');

    expect($second)->not->toBe($first)
        ->and(vodExtrasRequests('gql.twitch.tv'))->toBe(1)
        ->and(vodExtrasRequests('cloudfront.net'))->toBe(1);
});

test('an unknown video is 404, an unreachable Twitch 503', function () {
    $this->actingAs(User::factory()->create());
    Http::fake(['*gql.twitch.tv/*' => Http::sequence()->push(['data' => ['video' => null]])->whenEmpty(Http::response('', 500))]);

    $this->get(EXTRAS_URL)->assertNotFound();
    $this->get('/watch/video/1/extras')->assertStatus(503);
});
