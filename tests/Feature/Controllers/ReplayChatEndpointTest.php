<?php

use App\Models\User;
use App\Services\Chat\ReplayChat;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Support\Facades\Cache;

beforeEach(fn () => Cache::flush());

test('guests are redirected', function () {
    auth()->logout();
    $this->mock(ReplayChat::class)->shouldNotReceive('at');
    $this->get('/chat/video/99?offset=0')->assertRedirect('/login');
});

test('returns replay messages for an offset', function () {
    $this->mock(ReplayChat::class)->shouldReceive('at')->once()->with('99', 120)->andReturn([['id' => 'a', 'offset' => 121]]);

    $this->actingAs(User::factory()->create())
        ->getJson('/chat/video/99?offset=120')
        ->assertOk()
        ->assertExactJson(['messages' => [['id' => 'a', 'offset' => 121]]]);
});

test('offset defaults to zero', function () {
    $this->mock(ReplayChat::class)->shouldReceive('at')->once()->with('99', 0)->andReturn([]);

    $this->actingAs(User::factory()->create())->getJson('/chat/video/99')->assertOk();
});

test('offset must be an integer between 0 and 172800', function (string $offset) {
    $this->mock(ReplayChat::class)->shouldNotReceive('at');

    $this->actingAs(User::factory()->create())->getJson('/chat/video/99?offset='.$offset)->assertStatus(422);
})->with(['-1', 'abc', '1.5', '172801']);

test('the video id must be numeric', function () {
    $this->actingAs(User::factory()->create())->getJson('/chat/video/abc?offset=0')->assertNotFound();
});

test('503 when twitch is unavailable', function () {
    $this->mock(ReplayChat::class)->shouldReceive('at')->andThrow(new TwitchUnavailable('down'));

    $this->actingAs(User::factory()->create())->getJson('/chat/video/99?offset=0')->assertStatus(503)->assertJson(['error' => 'unavailable']);
});

test('replay requests do not use up the live chat budget', function () {
    $this->mock(ReplayChat::class)->shouldReceive('at')->andReturn([]);
    $this->actingAs(User::factory()->create());

    foreach (range(1, 61) as $i) {
        $this->getJson('/chat/video/99')->assertOk();
    }

    expect($this->getJson('/chat/somechannel/bootstrap')->status())->not->toBe(429);
});

test('replay answers 429 after 180 requests a minute', function () {
    $this->mock(ReplayChat::class)->shouldReceive('at')->andReturn([]);
    $this->actingAs(User::factory()->create());

    foreach (range(1, 180) as $i) {
        $this->getJson('/chat/video/99')->assertOk();
    }

    $this->getJson('/chat/video/99')->assertStatus(429);
});
