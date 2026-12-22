<?php

use App\Models\TrackedChannel;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

function fakeVideo(?array $body = null): void
{
    $body ??= json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/video.json')), true);
    Http::fake(['gql.twitch.tv/*' => Http::response($body)]);
}

beforeEach(fn () => Cache::flush());

test('the video page has relayed images and the Twitch link', function () {
    fakeVideo();

    $response = $this->get('/videos/2958742009')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Video')
            ->where('video.id', '2958742009')
            ->where('video.owner.login', 'shroud')
            ->where('video.category.name', 'Path of Exile 2')
            ->where('startAt', null)
            ->where('twitchUrl', 'https://www.twitch.tv/videos/2958742009')
            ->where('unavailable', false));

    expect($response->inertiaProps('video.owner.profile_image_url'))->toStartWith('/relay/img/')
        ->and($response->inertiaProps('video.thumbnail_url'))->toStartWith('/relay/img/')
        ->and($response->inertiaProps('video.thumbnail_url'))->not->toContain('//thumb');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

test('tracked tells whether the account follows the channel', function () {
    fakeVideo();
    $other = User::factory()->create();
    TrackedChannel::factory()->create(['user_login' => 'shroud', 'owner_id' => $other->id]);

    $this->get('/videos/2958742009')->assertInertia(fn ($page) => $page->where('tracked', false));

    TrackedChannel::factory()->create(['user_login' => 'shroud']);
    $this->get('/videos/2958742009')->assertInertia(fn ($page) => $page->where('tracked', true));
});

test('an unknown video is 404', function () {
    fakeVideo(['data' => ['video' => null]]);

    $this->get('/videos/1')->assertNotFound();
});

test('an invalid id is 404 without asking Twitch', function () {
    Http::fake();

    $this->get('/videos/abc')->assertNotFound();
    $this->get('/videos/123456789012345678901')->assertNotFound();
    Http::assertNothingSent();
});

test('t is a time in the video, or nothing when it is not one', function (string $t, ?int $expected) {
    fakeVideo();

    $this->get('/videos/2958742009?t='.$t)
        ->assertInertia(fn ($page) => $page->where('startAt', $expected));
})->with([
    'in range' => ['120', 120],
    'past the end' => ['999999', 20498],
    'the beginning' => ['0', 0],
    'hours, minutes and seconds' => ['1h2m3s', 3723],
    'with leading zeros' => ['01h02m03s', 3723],
    'minutes only' => ['5m', 300],
    'seconds only' => ['90s', 90],
    'hours past the end' => ['99h', 20498],
    'negative' => ['-5', null],
    'garbage' => ['abc', null],
    'wrong order' => ['3s2m', null],
    'empty' => ['', null],
    'decimal' => ['1.5', null],
    'huge' => ['99999999999999999999999', null],
]);

test('the metadata is cached briefly and shared', function () {
    fakeVideo();

    $this->get('/videos/2958742009')->assertOk();
    $this->get('/videos/2958742009?t=5')->assertOk();

    Http::assertSentCount(1);
});

test('twitch being unavailable renders the page in its unavailable state', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->get('/videos/2958742009?t=30')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Video')
            ->where('unavailable', true)
            ->where('video', null)
            ->where('startAt', 30)
            ->where('twitchUrl', 'https://www.twitch.tv/videos/2958742009'));
});

test('guests are redirected', function () {
    auth()->logout();

    $this->get('/videos/2958742009')->assertRedirect('/login');
});

test('a video that does not exist is looked up once a minute', function () {
    fakeVideo(['data' => ['video' => null]]);

    $this->get('/videos/1')->assertNotFound();
    $this->get('/videos/1')->assertNotFound();

    Http::assertSentCount(1);
});
