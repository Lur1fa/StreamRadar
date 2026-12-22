<?php

use App\Models\User;
use App\Models\WatchPosition;
use App\Services\AccountDataService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** The fixture video: 20498 s long, so its last 410 s count as the end. */
function fakePositionVideo(array $video = []): void
{
    $body = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/video.json')), true);
    $body['data']['video'] = [...$body['data']['video'], ...$video];
    Http::fake(['gql.twitch.tv/*' => Http::response($body)]);
}

function savePosition(int $position, string $id = '2958742009', int $length = 20498)
{
    return test()->putJson("/videos/{$id}/position", ['position' => $position, 'length' => $length]);
}

function positionOf(User $user, string $id = '2958742009'): ?int
{
    return WatchPosition::ownedBy($user)->where('video_id', $id)->value('position');
}

function storedPosition(User $user, string $id, array $values = []): WatchPosition
{
    return WatchPosition::createFor($user, [
        'video_id' => $id, 'position' => 500, 'length' => 1000, 'title' => 'Video '.$id,
        'channel_login' => 'shroud', 'channel_name' => 'shroud', 'thumbnail_url' => null, ...$values,
    ]);
}

beforeEach(function () {
    Cache::flush();
    $this->user = auth()->user();
});

test('a saved position is where the video opens', function () {
    fakePositionVideo();

    savePosition(5025)->assertNoContent();

    $this->get('/videos/2958742009')
        ->assertInertia(fn ($page) => $page->where('startAt', null)->where('resumeAt', 5025));
});

test('a link with a time wins over the saved position', function () {
    fakePositionVideo();
    savePosition(5025);

    $this->get('/videos/2958742009?t=60')
        ->assertInertia(fn ($page) => $page->where('startAt', 60)->where('resumeAt', null));
});

test('a later position replaces the earlier one without asking Twitch again', function () {
    fakePositionVideo();
    savePosition(5025);
    $this->travel(2)->minutes();
    savePosition(300)->assertNoContent();

    expect(positionOf($this->user))->toBe(300)
        ->and(WatchPosition::count())->toBe(1);
    Http::assertSentCount(1);
});

test('the first minute is not remembered and leaves an earlier position alone', function () {
    fakePositionVideo();

    savePosition(59)->assertNoContent();
    expect(WatchPosition::count())->toBe(0);
    Http::assertNothingSent();

    savePosition(5025);
    savePosition(10);
    expect(positionOf($this->user))->toBe(5025);
});

test('a video watched to the end is forgotten', function () {
    fakePositionVideo();
    savePosition(20000);
    expect(positionOf($this->user))->toBe(20000);

    savePosition(20498 - 400)->assertNoContent();
    expect(positionOf($this->user))->toBeNull();
});

test('a broadcast still being recorded never counts as watched', function () {
    fakePositionVideo(['status' => 'RECORDING']);

    savePosition(20498)->assertNoContent();

    expect(positionOf($this->user))->toBe(20498);
});

test('the end is the last 2 percent, at least 2 and at most 10 minutes', function (int $length, int $end) {
    expect(WatchPosition::nearEnd($length - $end, $length))->toBeFalse()
        ->and(WatchPosition::nearEnd($length - $end + 1, $length))->toBeTrue();
})->with([[1800, 120], [15000, 300], [90000, 600]]);

test('an invalid position is refused', function (array $body) {
    $this->putJson('/videos/2958742009/position', $body)->assertUnprocessable();
})->with([
    'empty' => [[]],
    'negative' => [['position' => -1, 'length' => 100]],
    'text' => [['position' => 'abc', 'length' => 100]],
    'no length' => [['position' => 100, 'length' => 0]],
]);

test('nothing is saved for an unknown video or while Twitch is down', function () {
    Http::fake(['gql.twitch.tv/*' => Http::sequence()->push(['data' => ['video' => null]])->whenEmpty(Http::response('nope', 500))]);

    savePosition(5025)->assertNotFound();
    savePosition(5025, '7')->assertStatus(503);
    expect(WatchPosition::count())->toBe(0);
});

test('a video that Twitch deleted leaves the row of every account', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['video' => null]])]);
    storedPosition($this->user, '1');
    storedPosition(User::factory()->create(), '1');

    $this->get('/videos/1')->assertNotFound();

    expect(WatchPosition::count())->toBe(0);
});

test('opening a video refreshes its copied title but not its place in the row', function () {
    fakePositionVideo(['title' => 'New title']);
    $position = storedPosition($this->user, '2958742009', ['title' => 'Old title']);
    $this->travel(1)->hours();

    $this->get('/videos/2958742009')->assertOk();

    expect($position->fresh()->title)->toBe('New title')
        ->and($position->fresh()->updated_at->eq($position->updated_at->startOfSecond()))->toBeTrue();
});

test('Following shows the newest positions of this account with relayed pictures', function () {
    foreach (range(1, 14) as $i) {
        $this->travel(1)->minutes();
        storedPosition($this->user, (string) $i, ['thumbnail_url' => 'https://static-cdn.jtvnw.net/cf_vods/x/thumb/thumb0-{width}x{height}.jpg']);
    }
    storedPosition(User::factory()->create(), '99');

    $response = $this->get('/following')->assertOk();
    $row = $response->inertiaProps('continueWatching');

    expect(array_column($row, 'video_id'))->toBe(array_map(strval(...), range(14, 3)))
        ->and($row[0])->toHaveKeys(['position', 'length', 'title', 'channel_login', 'channel_name'])
        ->and($row[0])->not->toHaveKey('owner_id')
        ->and($row[0]['thumbnail_url'])->toStartWith('/relay/img/');
});

test('removing an entry forgets only this account\'s position', function () {
    $other = User::factory()->create();
    storedPosition($this->user, '1');
    storedPosition($other, '1');

    $this->from('/following')->delete('/videos/1/position')->assertRedirect('/following');

    expect(positionOf($this->user, '1'))->toBeNull()
        ->and(positionOf($other, '1'))->toBe(500);
});

test('video lists say how far the account is', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/channel_videos.json')), true))]);
    $id = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/channel_videos.json')), true)['data']['user']['videos']['edges'][0]['node']['id'];
    storedPosition($this->user, $id, ['position' => 250]);

    $items = $this->getJson('/channel/shroud/videos?cursor=0')->assertOk()->json('items');

    expect($items[0]['progress'])->toBe(0.25)
        ->and($items[1]['progress'])->toBeNull();
});

test('positions not touched for 90 days go when a new one is saved', function () {
    storedPosition($this->user, '1');
    $this->travel(91)->days();
    storedPosition($this->user, '2');

    expect(WatchPosition::pluck('video_id')->all())->toBe(['2']);
});

test('positions move and go with the account', function () {
    $other = User::factory()->create();
    storedPosition($this->user, '1', ['position' => 100]);
    storedPosition($this->user, '2');
    storedPosition($other, '1', ['position' => 900]);

    app(AccountDataService::class)->move($this->user, $other);
    expect(positionOf($other, '1'))->toBe(100)
        ->and(WatchPosition::ownedBy($other)->count())->toBe(2);

    app(AccountDataService::class)->purge($other);
    expect(WatchPosition::count())->toBe(0);
});

test('guests cannot save a position', function () {
    auth()->logout();

    savePosition(5025)->assertUnauthorized();
});
