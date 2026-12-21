<?php

use App\Models\BlacklistRule;
use App\Models\TrackedChannel;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

function channelFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/twitch/gql/{$name}.json")), true);
}

test('shows a live channel', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(channelFixture('channel_live'))]);

    $response = $this->get('/channel/tumblurr')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Channel')
            ->where('channel.login', 'tumblurr')
            ->where('channel.display_name', 'Tumblurr')
            ->whereNot('channel.stream', null)
            ->where('channel.stream.category.name', 'Just Chatting')
            ->where('channel.stream.tags', ['Italiano', 'DropAbilitati'])
            ->where('tracked', false)
            ->where('twitchUrl', 'https://www.twitch.tv/tumblurr')
        );

    expect($response->inertiaProps('channel.profile_image_url'))->toStartWith('/relay/img/');
    assertNoThirdPartyImageUrls($response->inertiaProps());
});

/** The live channel, with About data answered from $about (an array body, or a status code). */
function fakeChannelWithAbout(array|int $about): void
{
    Http::fake(['gql.twitch.tv/*' => fn (Request $request) => str_contains($request->data()['query'] ?? '', 'panels {')
        ? (is_int($about) ? Http::response('nope', $about) : Http::response($about))
        : Http::response(channelFixture('channel_live'))]);
}

/** The GQL requests sent so far that asked for About data. */
function aboutRequests(): int
{
    return Http::recorded(fn (Request $r) => str_contains($r->data()['query'] ?? '', 'panels {'))->count();
}

test('about is deferred so the page does not wait for it', function () {
    fakeChannelWithAbout(channelFixture('channel_about'));

    $response = $this->get('/channel/tumblurr')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('channel.login', 'tumblurr')->missing('about'));

    expect($response->viewData('page')['deferredProps']['about'] ?? null)->toBe(['about'])
        ->and(aboutRequests())->toBe(0);
});

test('the deferred About reload does not ask Twitch for the channel again', function () {
    fakeChannelWithAbout(channelFixture('channel_about'));

    $this->get('/channel/tumblurr')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->loadDeferredProps('about', fn ($reload) => $reload->has('about.panels')->missing('channel')));

    $channelRequests = Http::recorded(fn (Request $r) => ! str_contains($r->data()['query'] ?? '', 'panels {'))->count();
    expect($channelRequests)->toBe(1)->and(aboutRequests())->toBe(1);
});

test('a partial reload of the blacklist rule needs no channel lookup', function () {
    fakeChannelWithAbout(channelFixture('channel_about'));
    $rule = BlacklistRule::factory()->channel('tumblurr')->create();

    $this->get('/channel/tumblurr')
        ->assertInertia(fn ($page) => $page->reloadOnly('blacklistRuleId', fn ($reload) => $reload->where('blacklistRuleId', $rule->id)->missing('channel')));

    expect(Http::recorded()->count())->toBe(1);
});

test('panel images are relayed', function () {
    Carbon::setTestNow('2026-12-21T12:00:00Z');
    fakeChannelWithAbout(channelFixture('channel_about'));

    $this->get('/channel/tumblurr')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->loadDeferredProps('about', function ($reload) {
            $reload
                ->where('about.description', "i'm a political commentator irl trying to avoid heated gaming moments")
                ->has('about.panels', 3)
                ->where('about.panels.0.title', 'DONO IF YOU WANT IDC NO TTS')
                ->where('about.panels.0.link_url', 'https://streamlabs.com/hasanabi/tip')
                ->has('about.socials', 4)
                ->has('about.schedule', 6)
                ->where('about.schedule.0.category', 'Just Chatting');

            $props = $reload->toArray()['props'];
            foreach ($props['about']['panels'] as $panel) {
                expect($panel['image_url'])->toStartWith('/relay/img/')->toContain('/panels.twitch.tv/panel-207813352-image-');
            }
            assertNoThirdPartyImageUrls($props);
        }));

    expect(aboutRequests())->toBe(1);
    Carbon::setTestNow();
});

test('about drops panel images outside the relay and has an empty schedule when there is none', function () {
    $about = channelFixture('channel_about');
    $about['data']['user']['channel']['schedule'] = null;
    $about['data']['user']['panels'][0]['imageURL'] = 'https://evil.example/panel.png';
    fakeChannelWithAbout($about);

    $this->get('/channel/tumblurr')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->loadDeferredProps('about', fn ($reload) => $reload
            ->where('about.panels.0.image_url', null)
            ->where('about.panels.0.title', 'DONO IF YOU WANT IDC NO TTS')
            ->where('about.schedule', [])));
});

test('the page still renders when the About data is unavailable', function () {
    fakeChannelWithAbout(500);

    $this->get('/channel/tumblurr')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('channel.login', 'tumblurr')
            ->missing('about')
            ->loadDeferredProps('about', fn ($reload) => $reload->where('about', null)));
});

test('shows an offline channel with its last broadcast', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(channelFixture('channel_offline'))]);

    $this->get('/channel/twitch')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Channel')
            ->where('channel.stream', null)
            ->where('channel.last_broadcast.title', 'Gifting subs and donating to charity! #Twitchmas')
            ->where('channel.last_broadcast.category', 'Just Chatting')
        );
});

test('unknown channels are 404', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(['data' => ['user' => null]])]);

    $this->get('/channel/nosuchuser')->assertNotFound();
});

test('invalid logins are 404', function () {
    Http::fake();

    $this->get('/channel/'.str_repeat('a', 26))->assertNotFound();
    $this->get('/channel/bad-name')->assertNotFound();
    Http::assertNothingSent();
});

test('mixed case redirects to lowercase', function () {
    Http::fake();

    $this->get('/channel/TumBlurr')->assertStatus(301)->assertRedirect('/channel/tumblurr');
    Http::assertNothingSent();
});

test('twitch being unavailable is 503', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response('nope', 500)]);

    $this->get('/channel/tumblurr')->assertStatus(503);
});

test('tracked reflects only the signed-in account\'s channels', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(channelFixture('channel_live'))]);

    $other = User::factory()->create();
    TrackedChannel::factory()->create(['user_login' => 'tumblurr', 'owner_id' => $other->id]);

    $this->get('/channel/tumblurr')->assertInertia(fn ($page) => $page->where('tracked', false));

    TrackedChannel::factory()->create(['user_login' => 'tumblurr']);

    $this->get('/channel/tumblurr')->assertInertia(fn ($page) => $page->where('tracked', true));
});

test('blacklistRuleId is set for a blacklisted channel, case-insensitively', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(channelFixture('channel_live'))]);

    $rule = BlacklistRule::factory()->channel('TumBlurr')->create();

    $this->get('/channel/tumblurr')->assertInertia(fn ($page) => $page->where('blacklistRuleId', $rule->id));
});

test('blacklistRuleId is null when not blacklisted or only another account blacklisted it', function () {
    Http::fake(['gql.twitch.tv/*' => Http::response(channelFixture('channel_live'))]);

    $this->get('/channel/tumblurr')->assertInertia(fn ($page) => $page->where('blacklistRuleId', null));

    $other = User::factory()->create();
    BlacklistRule::factory()->channel('tumblurr')->create(['owner_id' => $other->id]);

    $this->get('/channel/tumblurr')->assertInertia(fn ($page) => $page->where('blacklistRuleId', null));
});

test('nav search redirects to the channel', function () {
    $this->get('/channel?login=TumBlurr')->assertRedirect('/channel/tumblurr');
});

test('nav search rejects invalid names', function () {
    $this->from('/history')->get('/channel?login=not+a+name')
        ->assertRedirect('/history')
        ->assertSessionHasErrors(['login' => 'Not a Twitch channel name.']);
});
