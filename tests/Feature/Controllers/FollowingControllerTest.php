<?php

use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\TrackedChannel;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function usersFixture(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/users_by_login.json')), true);
}

beforeEach(fn () => Cache::flush());

test('splits live and offline channels', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch', 'profile_image_url' => 'https://static-cdn.jtvnw.net/jtv_user_pictures/x-300x300.png']);
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'user_name' => 'Tumblurr']);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $response = $this->get('/following')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Following')
            ->where('unavailable', false)
            ->has('live', 1)
            ->where('live.0.login', 'tumblurr')
            ->where('live.0.viewers', 39676)
            ->has('offline', 1)
            ->where('offline.0.login', 'twitch')
            ->where('offline.0.display_name', 'Twitch'));

    expect($response->inertiaProps('offline.0.profile_image_url'))->toStartWith('/relay/img/');
    expect($response->inertiaProps('live.0.profile_image_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('only this accounts tracked channels', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch']);
    TrackedChannel::factory()->create(['user_login' => 'someoneelse', 'owner_id' => User::factory()->create()->id]);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $this->get('/following')->assertInertia(fn ($page) => $page
        ->has('offline', 1)->where('offline.0.login', 'twitch'));

    Http::assertSent(fn ($r) => str_contains($r->body(), 'twitch')
        && ! str_contains($r->body(), 'someoneelse'));
});

test('no tracked channels sends no request', function () {
    Http::fake();

    $this->get('/following')->assertOk()
        ->assertInertia(fn ($page) => $page->where('live', [])->where('offline', [])->where('unavailable', false));
    Http::assertNothingSent();
});

test('caches twitch results for a minute', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch']);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $this->get('/following')->assertOk();
    $this->get('/following')->assertOk();

    Http::assertSentCount(1);
});

test('degrades when twitch is unavailable', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch']);
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'user_name' => 'Tumblurr']);
    Http::fake(['gql.twitch.tv/*' => Http::response('boom', 500)]);

    $this->get('/following')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('unavailable', true)
            ->where('live', [])
            ->has('offline', 2));
});

test('guests are redirected', function () {
    auth()->logout();

    $this->get('/following')->assertRedirect('/login');
});

test('blacklisted tracked channels still appear', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch']);
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'user_name' => 'Tumblurr']);
    BlacklistRule::factory()->channel('tumblurr')->create();
    BlacklistRule::factory()->channel('twitch')->create();
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $this->get('/following')->assertOk()
        ->assertInertia(fn ($page) => $page->has('live', 1)->has('offline', 1));
});

test('old urls redirect', function () {
    $this->get('/')->assertRedirect('/following');
    $this->get('/tracking')->assertRedirect('/following/categories');
    $this->get('/tracking?tab=channels')->assertRedirect('/following/channels');
    $this->get('/tracking?tab=categories')->assertRedirect('/following/categories');
});

test('signing in lands on following', function () {
    auth()->logout();
    User::factory()->create(['email' => 'landing@example.com']);

    Http::fake();

    $this->followingRedirects()
        ->post('/login', ['email' => 'landing@example.com', 'password' => 'correct horse battery staple'])
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Following')->where('tab', 'live')->url('/following'));
});

test('empty account sees empty states', function () {
    Http::fake();

    $this->get('/following')->assertOk()
        ->assertInertia(fn ($page) => $page->component('Following')->where('tab', 'live')->where('live', [])->where('offline', []));
    $this->get('/following/channels')->assertOk()
        ->assertInertia(fn ($page) => $page->component('Following')->where('tab', 'channels')->where('channels', []));
    $this->get('/following/categories')->assertOk();
    $this->get('/following/categories/all')->assertOk();
    Http::assertNothingSent();
});

test('channels tab lists followed channels with live state', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch', 'profile_image_url' => 'https://static-cdn.jtvnw.net/jtv_user_pictures/x-300x300.png']);
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'user_name' => 'Tumblurr']);
    TrackedChannel::factory()->create(['user_login' => 'someoneelse', 'owner_id' => User::factory()->create()->id]);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersFixture())]);

    $response = $this->get('/following/channels')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Following')
            ->where('tab', 'channels')
            ->where('unavailable', false)
            ->has('channels', 2)
            ->where('channels.0.login', 'tumblurr')
            ->where('channels.0.is_live', true)
            ->where('channels.1.login', 'twitch')
            ->where('channels.1.is_live', false));

    expect($response->inertiaProps('channels.1.profile_image_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('channels tab degrades when twitch is unavailable', function () {
    TrackedChannel::factory()->create(['user_login' => 'twitch', 'user_name' => 'Twitch']);
    Http::fake(['gql.twitch.tv/*' => Http::response('boom', 500)]);

    $this->get('/following/channels')->assertOk()
        ->assertInertia(fn ($page) => $page->where('unavailable', true)->has('channels', 1)->where('channels.0.is_live', false));
});

test('following pages redirect guests', function (string $url) {
    auth()->logout();

    $this->get($url)->assertRedirect('/login');
})->with(['/following', '/following/videos', '/following/clips', '/following/schedule', '/following/channels', '/following/categories', '/following/categories/all', '/', '/tracking']);

test('flash messages survive the redirects from old urls', function () {
    Http::fake();

    foreach (['/' => '/following', '/tracking' => '/following/categories'] as $from => $to) {
        $this->withSession(['success' => 'Hello there'])->get($from)->assertRedirect($to)->assertSessionHas('success', 'Hello there');
    }

    $this->withSession(['success' => 'Hello there'])->followingRedirects()->get('/')
        ->assertInertia(fn ($page) => $page->component('Following')->where('flash.success', 'Hello there'));
});

test('following a channel with an over-long login returns a validation error', function () {
    $this->from('/following/channels')->post('/tracking/channels', ['user_login' => str_repeat('a', 300)])
        ->assertRedirect('/following/channels')->assertSessionHasErrors('user_login');
});

function usersVideosFixture(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/users_videos.json')), true);
}

test('videos tab defers the videos of this accounts channels', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    TrackedChannel::factory()->create(['user_login' => 'gorgc']);
    TrackedChannel::factory()->create(['user_login' => 'someoneelse', 'owner_id' => User::factory()->create()->id]);
    BlacklistRule::factory()->channel('gorgc')->create();
    Http::fake(['gql.twitch.tv/*' => Http::response(usersVideosFixture())]);

    $this->get('/following/videos')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('FollowingVideos')
            ->where('type', 'all')
            ->where('hasChannels', true)
            ->missing('videos')
            ->loadDeferredProps(function ($reload) {
                $reload->has('videos.items', 6)->where('videos.cursor', null);
                expect($reload->toArray()['props']['videos']['items'][0]['owner']['profile_image_url'])->toStartWith('/relay/img/');
                assertNoThirdPartyImageUrls($reload->toArray()['props']);
            }));

    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['variables']['logins'] === ['gorgc', 'shroud'] && $r['variables']['type'] === null);
});

test('videos tab filters by type and ignores unknown types', function (string $query, string $type, ?string $sent) {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersVideosFixture())]);

    $this->get('/following/videos'.$query)->assertOk()
        ->assertInertia(fn ($page) => $page->where('type', $type)->loadDeferredProps(fn ($reload) => $reload->has('videos.items')));
    Http::assertSent(fn ($r) => $r['variables']['type'] === $sent);
})->with([
    ['?type=highlight', 'highlight', 'HIGHLIGHT'],
    ['?type=bogus', 'all', null],
    ['?type[]=archive', 'all', null],
]);

test('videos tab without channels sends no request', function () {
    Http::fake();

    $this->get('/following/videos')->assertOk()
        ->assertInertia(fn ($page) => $page->where('hasChannels', false)
            ->loadDeferredProps(fn ($reload) => $reload->where('videos.items', [])));
    Http::assertNothingSent();
});

test('more videos returns the next slice', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    $body = usersVideosFixture();
    $node = $body['data']['users'][0]['videos']['edges'][0]['node'];
    $body['data']['users'][0]['videos']['edges'] = array_map(fn (int $i) => ['node' => ['id' => (string) $i] + $node], range(1, 40));
    $body['data']['users'] = [$body['data']['users'][0]];
    Http::fake(['gql.twitch.tv/*' => Http::response($body)]);

    $response = $this->getJson('/following/videos/more?cursor=30')->assertOk()->assertJsonCount(10, 'items')->assertJsonPath('cursor', null);
    assertNoThirdPartyImageUrls($response->json());
});

test('videos tab degrades when twitch is unavailable', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    Http::fake(['gql.twitch.tv/*' => Http::response('boom', 500)]);

    $this->get('/following/videos')->assertOk()
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload->where('videos', null)));
    $this->getJson('/following/videos/more?cursor=30')->assertStatus(503);
});

/** Twitch's answer for the clips of one channel. */
function usersClipsAnswer(int $count): array
{
    $node = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/channel_clips.json')), true)['data']['user']['clips']['edges'][0]['node'];

    return ['data' => ['users' => [['clips' => ['edges' => array_map(fn (int $i) => ['node' => ['id' => (string) $i] + $node], range(1, $count))]]]]];
}

test('clips tab defers the clips of this accounts channels', function (string $query, string $period, string $sent) {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    TrackedChannel::factory()->create(['user_login' => 'someoneelse', 'owner_id' => User::factory()->create()->id]);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersClipsAnswer(3))]);

    $this->get('/following/clips'.$query)->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('FollowingClips')
            ->where('period', $period)
            ->where('hasChannels', true)
            ->missing('clips')
            ->loadDeferredProps(function ($reload) {
                $reload->has('clips.items', 3);
                expect($reload->toArray()['props']['clips']['items'][0]['thumbnail_url'])->toStartWith('/relay/img/');
                assertNoThirdPartyImageUrls($reload->toArray()['props']);
            }));

    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['variables']['logins'] === ['shroud'] && $r['variables']['period'] === $sent);
})->with([
    ['', 'week', 'LAST_WEEK'],
    ['?period=all', 'all', 'ALL_TIME'],
    ['?period=bogus', 'week', 'LAST_WEEK'],
]);

test('clips tab without channels sends no request', function () {
    Http::fake();

    $this->get('/following/clips')->assertOk()
        ->assertInertia(fn ($page) => $page->where('hasChannels', false)
            ->loadDeferredProps(fn ($reload) => $reload->where('clips.items', [])));
    Http::assertNothingSent();
});

test('more clips returns the next slice', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    Http::fake(['gql.twitch.tv/*' => Http::response(usersClipsAnswer(40))]);

    $response = $this->getJson('/following/clips/more?cursor=30&period=day')->assertOk()->assertJsonCount(10, 'items')->assertJsonPath('cursor', null);
    Http::assertSent(fn ($r) => $r['variables']['period'] === 'LAST_DAY');
    assertNoThirdPartyImageUrls($response->json());
});

test('clips tab degrades when twitch is unavailable', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    Http::fake(['gql.twitch.tv/*' => Http::response('boom', 500)]);

    $this->get('/following/clips')->assertOk()
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload->where('clips', null)));
    $this->getJson('/following/clips/more?cursor=30')->assertStatus(503);
});

test('schedule tab defers what this accounts channels have planned', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    TrackedChannel::factory()->create(['user_login' => 'someoneelse', 'owner_id' => User::factory()->create()->id]);
    $segment = ['startAt' => now()->addDay()->toIso8601ZuluString(), 'endAt' => null, 'title' => 'Chess', 'isCancelled' => false, 'categories' => []];
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['users' => [[
        'id' => '1', 'login' => 'shroud', 'displayName' => 'Shroud', 'profileImageURL' => 'https://static-cdn.jtvnw.net/a-300x300.png',
        'channel' => ['schedule' => ['interruption' => null, 'segmentList' => ['edges' => [['node' => $segment]]]]],
    ]]]])]);

    $this->get('/following/schedule')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('FollowingSchedule')
            ->where('hasChannels', true)
            ->missing('schedule')
            ->loadDeferredProps(function ($reload) {
                $reload->has('schedule', 1)->where('schedule.0.title', 'Chess')->where('schedule.0.owner.login', 'shroud');
                expect($reload->toArray()['props']['schedule'][0]['owner']['profile_image_url'])->toStartWith('/relay/img/');
                assertNoThirdPartyImageUrls($reload->toArray()['props']);
            }));
    Http::assertSent(fn ($r) => $r['variables'] === ['logins' => ['shroud']]);
});

test('schedule tab without channels sends no request', function () {
    Http::fake();

    $this->get('/following/schedule')->assertOk()
        ->assertInertia(fn ($page) => $page->where('hasChannels', false)
            ->loadDeferredProps(fn ($reload) => $reload->where('schedule', [])));
    Http::assertNothingSent();
});

test('schedule tab degrades when twitch is unavailable', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    Http::fake(['gql.twitch.tv/*' => Http::response('boom', 500)]);

    $this->get('/following/schedule')->assertOk()
        ->assertInertia(fn ($page) => $page->loadDeferredProps(fn ($reload) => $reload->where('schedule', null)));
});

test('the Live tab says when an account follows nothing yet', function () {
    $this->get('/following')->assertInertia(fn ($page) => $page->where('followsNothing', true));

    Category::factory()->create();

    $this->get('/following')->assertInertia(fn ($page) => $page->where('followsNothing', false));
});
