<?php

use App\Models\TrackedChannel;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const CLIP_SLUG = 'AgreeableOnerousButterCurseLit-y2omuy9MyuHi7q6e';

function fakeClip(?array $body = null): void
{
    $body ??= json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/clip.json')), true);
    Http::fake(['gql.twitch.tv/*' => Http::response($body)]);
}

beforeEach(fn () => Cache::flush());

test('the clip page has relayed images, no tokens and the Twitch link', function () {
    fakeClip();

    $response = $this->get('/clip/'.CLIP_SLUG)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Clip')
            ->where('clip.slug', CLIP_SLUG)
            ->where('clip.title', 'shroud nerfed')
            ->where('clip.broadcaster.login', 'shroud')
            ->where('clip.curator.login', 'sirstyx98')
            ->where('clip.category', 'Path of Exile 2')
            // Twitch's offset (6898) is the end of the 24 s clip.
            ->where('clip.replay', ['video_id' => '2324539283', 'start' => 6874])
            ->where('twitchUrl', 'https://clips.twitch.tv/'.CLIP_SLUG)
            ->where('unavailable', false)
            ->missing('clip.token')
            ->missing('clip.qualities'));

    expect($response->inertiaProps('clip.thumbnail_url'))->toStartWith('/relay/img/');
    expect($response->inertiaProps('clip.broadcaster.profile_image_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
    expect(json_encode($response->inertiaProps()))->not->toContain('cloudfront')->not->toContain('sourceURL');
});

test('a clip whose past broadcast is gone has no chat replay', function () {
    $body = json_decode(file_get_contents(base_path('tests/Fixtures/twitch/gql/clip.json')), true);
    $body['data']['clip']['video'] = null;
    $body['data']['clip']['videoOffsetSeconds'] = null;
    fakeClip($body);

    $this->get('/clip/'.CLIP_SLUG)->assertOk()->assertInertia(fn ($page) => $page->where('clip.replay', null));
});

test('tracked tells whether the account follows the channel', function () {
    fakeClip();
    $other = User::factory()->create();
    TrackedChannel::factory()->create(['user_login' => 'shroud', 'owner_id' => $other->id]);

    $this->get('/clip/'.CLIP_SLUG)->assertInertia(fn ($page) => $page->where('tracked', false));

    $channel = TrackedChannel::factory()->create(['user_login' => 'shroud', 'is_active' => false]);
    $this->get('/clip/'.CLIP_SLUG)->assertInertia(fn ($page) => $page->where('tracked', false));

    $channel->update(['is_active' => true]);
    $this->get('/clip/'.CLIP_SLUG)->assertInertia(fn ($page) => $page->where('tracked', true));
});

test('an unknown clip is 404', function () {
    fakeClip(['data' => ['clip' => null]]);

    $this->get('/clip/nope')->assertNotFound();
});

test('an invalid slug is 404 without asking Twitch', function () {
    Http::fake();

    $this->get('/clip/bad.slug')->assertNotFound();
    Http::assertNothingSent();
});

test('the clip page loads Twitch once for the page and the sources', function () {
    fakeClip();

    $this->get('/clip/'.CLIP_SLUG)->assertOk();
    $this->getJson('/watch/clip/'.CLIP_SLUG)->assertOk();

    Http::assertSentCount(1);
});

test('Twitch being down shows the unavailable state', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->get('/clip/'.CLIP_SLUG)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Clip')
            ->where('unavailable', true)
            ->where('clip', null)
            ->where('twitchUrl', 'https://clips.twitch.tv/'.CLIP_SLUG));
});

test('guests are redirected', function () {
    auth()->logout();

    $this->get('/clip/'.CLIP_SLUG)->assertRedirect('/login');
});
