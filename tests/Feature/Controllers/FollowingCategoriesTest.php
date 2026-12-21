<?php

use App\Models\Category;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Models\User;

test('categories tab lists followed categories with badges, paused last', function () {
    $zeta = Category::factory()->create(['name' => 'Zeta']);
    $alpha = Category::factory()->create(['name' => 'Alpha']);
    $paused = Category::factory()->inactive()->create(['name' => 'Aardvark']);
    Stream::factory()->forCategory($zeta)->withViewers(40)->count(2)->create();
    Stream::factory()->forCategory($alpha)->withViewers(15)->create();
    Stream::factory()->forCategory($alpha)->withViewers(500)->create(['missing_since' => now()]);

    $this->get('/following/categories')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('FollowingCategories')
            ->has('categories', 3)
            ->where('categories.0.name', 'Alpha')
            ->where('categories.0.slug', 'alpha')
            ->where('categories.0.matches', 1)
            ->where('categories.0.viewers', 15)
            ->where('categories.0.is_active', true)
            ->where('categories.1.name', 'Zeta')
            ->where('categories.1.matches', 2)
            ->where('categories.1.viewers', 80)
            ->where('categories.2.name', 'Aardvark')
            ->where('categories.2.is_active', false)
            ->where('categories.2.matches', 0)
            ->where('categories.2.viewers', 0)
            ->where('totalMatches', 3));
});

test('categories tab only lists this accounts categories', function () {
    Category::factory()->create(['name' => 'Mine']);
    $other = User::factory()->create();
    Category::factory()->create(['name' => 'Theirs', 'owner_id' => $other->id]);

    $this->get('/following/categories')
        ->assertInertia(fn ($page) => $page->has('categories', 1)->where('categories.0.name', 'Mine'));
});

test('empty account sees an empty categories tab', function () {
    $this->get('/following/categories')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('categories', 0)->where('totalMatches', 0));
});

test('all categories shows today\'s dashboard list', function () {
    $cat = Category::factory()->create();
    Stream::factory()->forCategory($cat)->withViewers(50)->create(['user_login' => 'incat', 'user_name' => 'InCat']);
    Stream::factory()->forCategory(Category::factory()->inactive()->create())->withViewers(900)->create(['user_login' => 'viachannel', 'user_name' => 'ViaChannel']);
    TrackedChannel::factory()->create(['user_login' => 'viachannel']);

    $this->get('/following/categories/all')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->has('streams', 2)
            ->where('streams.0.user_login', 'viachannel'));

    $this->get('/following/categories/all?search=incat')
        ->assertInertia(fn ($page) => $page->has('streams', 1)->where('streams.0.user_login', 'incat'));

    $this->get('/following/categories/all?sort=viewers_asc')
        ->assertInertia(fn ($page) => $page->where('streams.0.user_login', 'incat'));
});

test('categories tab says which categories have notifications off', function () {
    Category::factory()->create(['name' => 'Loud']);
    Category::factory()->create(['name' => 'Quiet', 'notifications_enabled' => false]);

    $this->get('/following/categories')
        ->assertInertia(fn ($page) => $page
            ->where('categories.0.name', 'Loud')
            ->where('categories.0.notifications_enabled', true)
            ->where('categories.1.name', 'Quiet')
            ->where('categories.1.notifications_enabled', false));
});
