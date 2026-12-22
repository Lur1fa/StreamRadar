<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

test('an unknown address gets the app\'s error page', function () {
    $this->actingAs(User::factory()->create())->get('/nope')->assertNotFound()
        ->assertInertia(fn ($page) => $page->component('Error')->where('status', 404)->has('auth.user.name'));
});

test('a channel page says when Twitch does not answer', function () {
    Http::fake(['*' => Http::response(null, 500)]);

    $this->actingAs(User::factory()->create())->get('/channel/shroud')->assertStatus(503)
        ->assertInertia(fn ($page) => $page->component('Error')->where('status', 503));
});

test('data requests keep their plain answer', function () {
    $this->getJson('/nope')->assertNotFound()->assertJsonStructure(['message']);
    $this->get('/nope', ['Accept' => 'image/avif,image/webp,*/*;q=0.8'])->assertNotFound()->assertDontSee('data-page', false);
});

test('a server error shows details only while debugging', function () {
    Route::middleware('web')->get('/boom', fn () => throw new RuntimeException('secret detail'));

    config(['app.debug' => false]);
    $this->get('/boom')->assertStatus(500)->assertDontSee('secret detail')
        ->assertInertia(fn ($page) => $page->component('Error')->where('status', 500));
});

test('someone who is not signed in gets it too', function () {
    $this->get('/nope')->assertNotFound()->assertInertia(fn ($page) => $page->component('Error')->where('auth.user', null));
});
