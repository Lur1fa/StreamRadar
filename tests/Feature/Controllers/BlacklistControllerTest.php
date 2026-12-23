<?php

use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\Stream;
use App\Services\Radar\RadarSnapshot;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;

test('GET /blacklist returns 200 and lists rules by type', function () {
    BlacklistRule::factory()->channel()->count(2)->create();
    BlacklistRule::factory()->keyword()->create();

    $this->get('/blacklist')
        ->assertStatus(200)
        ->assertInertia(fn ($page) => $page
            ->component('Blacklist')
            ->has('channels', 2)
            ->has('keywords', 1)
        );
});

test('POST /blacklist creates a channel rule lowercased', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getUsers')->andReturn([]);
    });

    $this->post('/blacklist', [
        'type' => 'channel',
        'value' => 'MyChannel',
    ])->assertRedirect();

    $this->assertDatabaseHas('blacklist_rules', ['type' => 'channel', 'value' => 'mychannel']);
});

test('POST /blacklist says when Twitch has no such channel', function () {
    $this->mock(TwitchGqlService::class)->shouldReceive('getUsers')->andReturn([]);

    $this->post('/blacklist', ['type' => 'channel', 'value' => 'typo'])
        ->assertSessionHas('error', 'Twitch has no channel "typo". It is on your list anyway, but check the spelling.');
});

test('POST /blacklist blocks what was typed when Twitch does not answer', function () {
    $this->mock(TwitchGqlService::class)->shouldReceive('getUsers')->andThrow(new RuntimeException('down'));

    $this->post('/blacklist', ['type' => 'channel', 'value' => 'someone'])->assertSessionHas('success', 'Blocked "someone".');
    $this->assertDatabaseHas('blacklist_rules', ['type' => 'channel', 'value' => 'someone']);
});

test('POST /blacklist creates a keyword rule', function () {
    $this->post('/blacklist', [
        'type' => 'keyword',
        'value' => 'gambling',
    ])->assertRedirect();

    $this->assertDatabaseHas('blacklist_rules', ['type' => 'keyword', 'value' => 'gambling']);
});

test('POST /blacklist creates a tag rule', function () {
    $this->post('/blacklist', [
        'type' => 'tag',
        'value' => 'NSFW',
    ])->assertRedirect();

    $this->assertDatabaseHas('blacklist_rules', ['type' => 'tag', 'value' => 'NSFW']);
});

test('POST /blacklist deletes matching streams for channel', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getUsers')->andReturn([]);
    });

    Stream::factory()->create(['user_login' => 'baduser']);

    $this->post('/blacklist', ['type' => 'channel', 'value' => 'baduser']);

    $this->assertDatabaseMissing('streams', ['user_login' => 'baduser']);
});

test('POST /blacklist deletes matching streams for keyword in title', function () {
    Stream::factory()->create(['title' => 'Come watch gambling streams']);
    Stream::factory()->create(['title' => 'Normal stream']);

    $this->post('/blacklist', ['type' => 'keyword', 'value' => 'gambling']);

    expect(Stream::count())->toBe(1);
});

test('POST /blacklist deletes streams whose title writes the keyword another way', function () {
    Stream::factory()->create(['title' => '𝗚𝗔𝗠𝗕𝗟𝗜𝗡𝗚 night']);
    Stream::factory()->create(['title' => '100 days challenge']);

    $this->post('/blacklist', ['type' => 'keyword', 'value' => 'gambling']);
    $this->post('/blacklist', ['type' => 'keyword', 'value' => '100%']);

    expect(Stream::pluck('title')->all())->toBe(['100 days challenge']);
});

test('POST /blacklist validates required type and value', function () {
    $this->post('/blacklist', [])->assertSessionHasErrors(['type', 'value']);
});

test('DELETE /blacklist/{id} deletes the rule', function () {
    $rule = BlacklistRule::factory()->create();

    $this->delete("/blacklist/{$rule->id}")->assertRedirect();

    $this->assertDatabaseMissing('blacklist_rules', ['id' => $rule->id]);
});

test('POST /blacklist handles duplicate gracefully', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getUsers')->andReturn([]);
    });

    BlacklistRule::factory()->channel('existing')->create();

    $this->post('/blacklist', ['type' => 'channel', 'value' => 'existing'])->assertRedirect();

    expect(BlacklistRule::where('value', 'existing')->count())->toBe(1);
});

test('blocking and unblocking offer a way back', function () {
    $this->post('/blacklist', ['type' => 'keyword', 'value' => 'rerun']);
    $rule = BlacklistRule::firstOrFail();
    expect(session('undo'))->toBe(['method' => 'delete', 'url' => "/blacklist/{$rule->id}"]);

    $this->delete("/blacklist/{$rule->id}");
    expect(session('undo'))->toBe(['method' => 'post', 'url' => '/blacklist', 'data' => ['type' => 'keyword', 'value' => 'rerun']]);
});

test('blocking what is already blocked has nothing to undo', function () {
    BlacklistRule::factory()->create(['type' => 'keyword', 'value' => 'rerun']);

    $this->post('/blacklist', ['type' => 'keyword', 'value' => 'rerun'])->assertSessionMissing('undo');
});

test('blocking a channel reads a name the way following does', function (string $typed) {
    $this->mock(TwitchGqlService::class)->shouldReceive('getUsers')->andThrow(new RuntimeException('down'));

    $this->post('/blacklist', ['type' => 'channel', 'value' => $typed])->assertSessionHas('success', 'Blocked "someone".');
})->with(['@SomeOne', 'https://www.twitch.tv/SomeOne', ' someone ']);

test('what can not be a channel name is refused, also while Twitch is down', function () {
    $this->mock(TwitchGqlService::class)->shouldReceive('getUsers')->andThrow(new RuntimeException('down'));

    $this->post('/blacklist', ['type' => 'channel', 'value' => 'not a name'])->assertSessionHasErrors(['value' => '“not a name” is not a Twitch channel name.']);
    $this->post('/tracking/channels', ['user_login' => 'not a name'])->assertSessionHasErrors('user_login');
    $this->post('/blacklist', ['type' => 'keyword', 'value' => 'any words'])->assertSessionHasNoErrors();

    expect(BlacklistRule::sole()->value)->toBe('any words');
});

test('unblocking fetches what comes back once the response is sent', function () {
    $category = Category::factory()->create();
    Category::factory()->inactive()->create();
    $rule = BlacklistRule::factory()->create(['type' => 'tag', 'value' => 'english']);
    $sync = $this->mock(SyncService::class);
    $sync->shouldReceive('syncCategory')->once()->withArgs(fn ($c, $before) => $c->is($category) && $before instanceof RadarSnapshot);
    $sync->shouldReceive('syncTrackedChannels')->once()->withArgs(fn ($user, $before) => $user->is(testOwner()) && $before instanceof RadarSnapshot);

    $this->delete("/blacklist/{$rule->id}")->assertSessionHas('success');
});
