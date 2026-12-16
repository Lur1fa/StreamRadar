<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function tabFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

/** Answers channel, videos and clips queries from the fixtures; $channel picks the live or offline channel. */
function fakeChannelTabs(string $channel = 'channel_offline'): void
{
    Http::fake(['gql.twitch.tv/*' => function (Request $request) use ($channel) {
        $query = $request->data()['query'] ?? '';

        return Http::response(match (true) {
            str_contains($query, 'videos(') => tabFixture('channel_videos'),
            str_contains($query, 'clips(') => tabFixture('channel_clips'),
            default => tabFixture($channel),
        });
    }]);
}

function sentVariables(string $needle): array
{
    $sent = Http::recorded(fn (Request $r) => str_contains($r->data()['query'] ?? '', $needle));

    return $sent->values()->map(fn ($pair) => $pair[0]->data()["variables"])->all();
}

beforeEach(fn () => Cache::flush());

test('an offline channel defaults to the videos tab with relayed thumbnails', function () {
    fakeChannelTabs('channel_offline');

    $response = $this->get('/channel/twitch')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Channel')
            ->where('tab', 'videos')
            ->where('videoFilters', ['type' => 'archive', 'sort' => 'time'])
            ->has('videos.items.0', fn ($v) => $v->hasAll(['id', 'title', 'length_seconds', 'views', 'published_at', 'thumbnail_url'])->etc())
            ->missing('clips'));

    expect($response->inertiaProps('videos.items.0.thumbnail_url'))->toStartWith('/relay/img/')
        ->and($response->inertiaProps('videos.items.0.thumbnail_url'))->not->toContain('//thumb');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('a live channel defaults to the live tab and loads no list', function () {
    fakeChannelTabs('channel_live');

    $this->get('/channel/tumblurr')
        ->assertInertia(fn ($page) => $page->where('tab', 'live')->missing('videos')->missing('clips'));

    expect(sentVariables('videos('))->toBe([])
        ->and(sentVariables('clips('))->toBe([]);
});

test('the clips tab lists relayed clips with the default period', function () {
    fakeChannelTabs('channel_live');

    $response = $this->get('/channel/tumblurr?tab=clips')
        ->assertInertia(fn ($page) => $page
            ->where('tab', 'clips')
            ->where('clipFilters', ['period' => 'week'])
            ->has('clips.items.0', fn ($c) => $c->hasAll(['id', 'slug', 'title', 'views', 'duration_seconds', 'created_at', 'thumbnail_url', 'broadcaster', 'curator'])->etc())
            ->missing('videos'));

    expect($response->inertiaProps('clips.items.0.thumbnail_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
    expect(sentVariables('clips(')[0]['period'])->toBe('LAST_WEEK');
});

test('type, sort and period filters reach twitch', function () {
    fakeChannelTabs();

    $this->get('/channel/twitch?tab=videos&type=highlight&sort=views')
        ->assertInertia(fn ($page) => $page->where('videoFilters', ['type' => 'highlight', 'sort' => 'views']));
    $this->get('/channel/twitch?tab=clips&period=month')
        ->assertInertia(fn ($page) => $page->where('clipFilters', ['period' => 'month']));

    expect(sentVariables('videos(')[0])->toMatchArray(['type' => 'HIGHLIGHT', 'sort' => 'VIEWS', 'login' => 'twitch'])
        ->and(sentVariables('clips(')[0]['period'])->toBe('LAST_MONTH');
});

test('invalid tab and filter values fall back to the defaults', function () {
    fakeChannelTabs();

    $this->get('/channel/twitch?tab=nope&type=zzz&sort=zzz')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tab', 'videos')->where('videoFilters', ['type' => 'archive', 'sort' => 'time']));
    $this->get('/channel/twitch?tab=clips&period=zzz')
        ->assertInertia(fn ($page) => $page->where('clipFilters', ['period' => 'week']));
    $this->getJson('/channel/twitch/videos?type[]=x&sort=zzz')->assertOk();
    $this->getJson('/channel/twitch/clips?period=zzz')->assertOk();
});

test('the videos more endpoint passes the cursor and relays thumbnails', function () {
    fakeChannelTabs();

    $response = $this->getJson('/channel/twitch/videos?type=upload&sort=views&cursor=abc')
        ->assertOk()
        ->assertJsonStructure(['items' => [['id', 'title', 'length_seconds', 'views', 'published_at', 'thumbnail_url']], 'cursor']);

    assertNoThirdPartyImageUrls($response->json());
    expect($response->json('items.0.thumbnail_url'))->toStartWith('/relay/img/')
        ->and(sentVariables('videos(')[0])->toMatchArray(['type' => 'UPLOAD', 'sort' => 'VIEWS', 'after' => 'abc']);
});

test('the clips more endpoint passes the cursor and relays thumbnails', function () {
    fakeChannelTabs();

    $response = $this->getJson('/channel/twitch/clips?period=day&cursor=abc')
        ->assertOk()
        ->assertJsonStructure(['items' => [['id', 'slug', 'title', 'thumbnail_url']], 'cursor']);

    assertNoThirdPartyImageUrls($response->json());
    expect(sentVariables('clips(')[0])->toMatchArray(['period' => 'LAST_DAY', 'after' => 'abc']);
});

test('lists are cached raw for a minute', function () {
    fakeChannelTabs();

    $this->getJson('/channel/twitch/videos')->assertOk();
    $this->getJson('/channel/twitch/videos')->assertOk();

    expect(sentVariables('videos('))->toHaveCount(1);
});

test('a failing list renders an unavailable tab and a 503 from the endpoint', function () {
    Http::fake(['gql.twitch.tv/*' => function (Request $request) {
        return str_contains($request->data()['query'] ?? '', 'videos(')
            ? Http::response('nope', 500)
            : Http::response(tabFixture('channel_offline'));
    }]);

    $this->get('/channel/twitch?tab=videos')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('videos.items', [])->where('videos.cursor', null)->where('tabUnavailable', true));
    $this->getJson('/channel/twitch/videos')->assertStatus(503);
});

test('the more endpoints reject invalid logins and unknown channels still 404 on the page', function () {
    Http::fake();
    $this->getJson('/channel/bad-name/videos')->assertNotFound();
    $this->getJson('/channel/bad-name/clips')->assertNotFound();
});

test('guests are redirected', function () {
    auth()->logout();

    $this->get('/channel/twitch?tab=videos')->assertRedirect('/login');
    $this->getJson('/channel/twitch/videos')->assertUnauthorized();
    $this->getJson('/channel/twitch/clips')->assertUnauthorized();
});
