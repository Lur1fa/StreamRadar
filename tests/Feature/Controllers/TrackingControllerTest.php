<?php

use App\Models\Category;
use App\Models\Stream;
use App\Models\TagFilter;
use App\Models\TrackedChannel;
use App\Services\Radar\RadarSnapshot;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Services\TwitchTrackerService;

test('GET /tracking/search searches Twitch categories', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('searchCategories')->andReturn([
            ['id' => '33214', 'name' => 'Fortnite', 'box_art_url' => 'https://example.com/art.jpg'],
        ]);
    });

    $this->getJson('/tracking/search?query=fortnite')
        ->assertOk()
        ->assertJsonCount(1);
});

test('POST /tracking/categories creates a new category', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    });

    $this->post('/tracking/categories', [
        'twitch_id' => '12345',
        'name' => 'Just Chatting',
        'box_art_url' => 'https://example.com/art.jpg',
    ])->assertRedirect();

    $this->assertDatabaseHas('categories', ['twitch_id' => '12345', 'name' => 'Just Chatting']);
});

test('POST /tracking/categories validates unique twitch_id', function () {
    Category::factory()->create(['twitch_id' => '12345']);

    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
    });

    $this->from('/tracking')
        ->post('/tracking/categories', [
            'twitch_id' => '12345',
            'name' => 'Duplicate',
        ])->assertRedirect('/tracking')
        ->assertSessionHasErrors('twitch_id');
});

test('an administrator can limit how many categories an account follows', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
    $this->put('/settings', ['max_categories_per_account' => 2])->assertSessionHasNoErrors();
    Category::factory()->for(regularUser(), 'owner')->count(3)->create();
    Category::factory()->create(['twitch_id' => '1']);

    $this->post('/tracking/categories', ['twitch_id' => '2', 'name' => 'Second'])->assertSessionHas('success');
    $this->post('/tracking/categories', ['twitch_id' => '3', 'name' => 'Third'])
        ->assertSessionHas('error', fn (string $message) => str_contains($message, 'You follow 2 categories'));
    expect(Category::ownedBy(testOwner())->count())->toBe(2);

    $this->put('/settings', ['max_categories_per_account' => ''])->assertSessionHasNoErrors();
    $this->post('/tracking/categories', ['twitch_id' => '3', 'name' => 'Third'])->assertSessionHas('success');
});

test('PUT /tracking/categories/{id} updates category settings', function () {
    $category = Category::factory()->create(['is_active' => true]);

    $this->put("/tracking/categories/{$category->id}", [
        'is_active' => false,
        'min_viewers' => 50,
    ])->assertRedirect();

    $category->refresh();
    expect($category->is_active)->toBeFalse()
        ->and($category->min_viewers)->toBe(50);
});

test('PUT /tracking/categories/{id} applies new filters to the kept streams at once', function () {
    $category = Category::factory()->create(['is_active' => true]);
    Stream::factory()->forCategory($category)->create(['user_login' => 'english', 'language' => 'en']);
    Stream::factory()->forCategory($category)->create(['user_login' => 'russian', 'language' => 'ru']);
    $this->mock(SyncService::class)->shouldReceive('syncCategory')->once()
        ->withArgs(fn ($c, $before) => $c->is($category) && $before instanceof RadarSnapshot)->andReturn([]);

    $this->put("/tracking/categories/{$category->id}", ['filter_source' => 'custom', 'languages' => ['en']])->assertRedirect();

    expect(Stream::pluck('user_login')->all())->toBe(['english']);
});

test('DELETE /tracking/categories/{id} deletes category and streams', function () {
    $category = Category::factory()->create();
    Stream::factory()->forCategory($category)->count(3)->create();

    $this->delete("/tracking/categories/{$category->id}")->assertRedirect();

    $this->assertDatabaseMissing('categories', ['id' => $category->id]);
    expect(Stream::where('category_id', $category->id)->count())->toBe(0);
});

test('unfollowing a category keeps the streams of followed channels', function () {
    $category = Category::factory()->create();
    TrackedChannel::factory()->create(['user_login' => 'followed']);
    Stream::factory()->forCategory($category)->create(['user_login' => 'followed']);
    Stream::factory()->forCategory($category)->create(['user_login' => 'other']);

    $this->delete("/tracking/categories/{$category->id}")->assertRedirect();

    expect(Stream::pluck('category_id', 'user_login')->all())->toBe(['followed' => null]);
});

test('POST /tracking/categories/{id}/sync keeps a followed channel that does not pass the filters', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
    $this->mock(TwitchTrackerService::class);
    $category = Category::factory()->create();
    TrackedChannel::factory()->create(['user_login' => 'followed']);
    Stream::factory()->forCategory($category)->create(['user_login' => 'followed']);

    $this->post("/tracking/categories/{$category->id}/sync")->assertRedirect();

    $this->assertDatabaseHas('streams', ['user_login' => 'followed']);
});

test('POST /tracking/categories/{id}/sync syncs category', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
    $this->mock(TwitchTrackerService::class);

    $category = Category::factory()->create();

    $this->post("/tracking/categories/{$category->id}/sync")->assertRedirect();
});

test('POST /tracking/categories/{id}/sync removes stale streams that no longer pass filters', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
    $this->mock(TwitchTrackerService::class);

    $category = Category::factory()->create(['filter_source' => 'custom', 'use_global_filters' => false, 'min_viewers' => 100]);
    // Old stream that no longer passes filter (API returns empty → no stream_ids)
    Stream::factory()->forCategory($category)->create(['twitch_id' => 'stale_stream']);

    $this->post("/tracking/categories/{$category->id}/sync")->assertRedirect();

    $this->assertDatabaseMissing('streams', ['twitch_id' => 'stale_stream']);
});

test('POST /tracking/categories/{id}/sync keeps the matches when Twitch is unreachable', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andThrow(new TwitchUnavailable('Twitch is unavailable.'));
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
    $this->mock(TwitchTrackerService::class);

    $category = Category::factory()->create(['name' => 'Hades']);
    Stream::factory()->forCategory($category)->create(['twitch_id' => 'kept_stream']);

    $this->from('/category/hades')->post("/tracking/categories/{$category->id}/sync")
        ->assertRedirect('/category/hades')
        ->assertSessionHas('error', 'Could not reach Twitch to sync "Hades". Your matches are unchanged.')
        ->assertSessionMissing('success');

    $this->assertDatabaseHas('streams', ['twitch_id' => 'kept_stream']);
});

test('POST /tracking/channels creates a tracked channel', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getUsers')->andReturn([
            ['id' => '123', 'login' => 'shroud', 'display_name' => 'shroud', 'profile_image_url' => 'https://example.com/avatar.jpg'],
        ]);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->post('/tracking/channels', ['user_login' => 'shroud'])->assertRedirect();

    $this->assertDatabaseHas('tracked_channels', ['user_login' => 'shroud']);
});

test('POST /tracking/channels rejects duplicate', function () {
    TrackedChannel::factory()->create(['user_login' => 'shroud']);

    $this->post('/tracking/channels', ['user_login' => 'shroud'])
        ->assertRedirect()
        ->assertSessionHas('error');
});

test('unfollowing a channel deletes it', function () {
    $channel = TrackedChannel::factory()->create();

    $this->delete("/tracking/channels/by-login/{$channel->user_login}")->assertRedirect();

    $this->assertDatabaseMissing('tracked_channels', ['id' => $channel->id]);
});

test('flash messages use follow wording', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getUsers')->andReturn([
            ['id' => '123', 'login' => 'shroud', 'display_name' => 'shroud', 'profile_image_url' => null],
        ]);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->post('/tracking/categories', ['twitch_id' => '12345', 'name' => 'Just Chatting'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'Following') && ! str_contains(strtolower($m), 'track'));

    $this->post('/tracking/channels', ['user_login' => 'shroud'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'Following') && ! str_contains(strtolower($m), 'track'));

    $this->post('/tracking/channels', ['user_login' => 'shroud'])
        ->assertSessionHas('error', fn ($m) => str_contains($m, 'already follow'));

    $this->delete('/tracking/channels/by-login/shroud')
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'Unfollowed'));

    $this->from('/tracking')->post('/tracking/categories', ['twitch_id' => '12345', 'name' => 'Again'])
        ->assertSessionHasErrors(['twitch_id' => 'You already follow this category.']);

    $this->delete('/tracking/categories/'.Category::where('name', 'Just Chatting')->value('id'))
        ->assertSessionHas('success', 'Unfollowed "Just Chatting".');
});

test('following a category says how many streams the first sync found', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->post('/tracking/categories', ['twitch_id' => '12345', 'name' => 'Hades'])
        ->assertSessionHas('success', 'Following "Hades" — 0 streams found.');
});

test('following a category while Twitch is unreachable says its streams come with the next sync', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getAllStreamsForCategory')->andThrow(new TwitchUnavailable('Twitch is unavailable.'));
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->post('/tracking/categories', ['twitch_id' => '12345', 'name' => 'Hades'])
        ->assertSessionHas('success', 'Following "Hades". Twitch couldn\'t be reached, so its streams will appear after the next sync.');

    $this->assertDatabaseHas('categories', ['twitch_id' => '12345', 'name' => 'Hades']);
});

test('following a category whose first sync throws says its streams come with the next sync', function () {
    $this->mock(SyncService::class, function ($mock) {
        $mock->shouldReceive('syncCategory')->andThrow(new RuntimeException('boom'));
    });

    $this->post('/tracking/categories', ['twitch_id' => '12345', 'name' => 'Hades'])
        ->assertSessionHas('success', 'Following "Hades". Twitch couldn\'t be reached, so its streams will appear after the next sync.');

    $this->assertDatabaseHas('categories', ['twitch_id' => '12345', 'name' => 'Hades']);
});

test('category and tag filters take only languages Twitch has', function () {
    $category = Category::factory()->create();
    $filter = TagFilter::createFor(testOwner(), ['tag' => 'retro']);
    $wrong = ['languages' => ['de', 'english']];
    $error = ['languages' => 'Twitch has no language "english". Use codes such as en or de.'];

    $this->put("/tracking/categories/{$category->id}", ['filter_source' => 'custom', ...$wrong])->assertSessionHasErrors($error);
    $this->post('/tracking/tag-filters', ['tag' => 'cozy', ...$wrong])->assertSessionHasErrors($error);
    $this->put("/tracking/tag-filters/{$filter->id}", $wrong)->assertSessionHasErrors($error);

    expect($category->fresh()->languages)->toBe($category->languages)->and(TagFilter::count())->toBe(1);
});

test('filter lists that are not texts are refused everywhere they can be saved', function () {
    $category = Category::factory()->create();
    $tagFilter = TagFilter::createFor(testOwner(), ['tag' => 'FPS']);
    $bad = [['a' => 1]];

    $this->put("/tracking/categories/{$category->id}", ['keywords' => $bad])->assertSessionHasErrors('keywords');
    $this->put("/tracking/categories/{$category->id}", ['tags' => $bad])->assertSessionHasErrors('tags');
    $this->post('/tracking/tag-filters', ['tag' => 'RPG', 'keywords' => $bad])->assertSessionHasErrors('keywords');
    $this->put("/tracking/tag-filters/{$tagFilter->id}", ['keywords' => $bad])->assertSessionHasErrors('keywords');
    $this->put('/settings', ['global_keywords' => json_encode($bad)])->assertSessionHasErrors('global_keywords');
});

test('following a channel while Twitch is unreachable says its stream comes with the next sync', function () {
    $this->mock(TwitchGqlService::class, function ($mock) {
        $mock->shouldReceive('getUsers')->andThrow(new RuntimeException('down'));
        $mock->shouldReceive('getStreamsByUsers')->andThrow(new RuntimeException('down'));
    });

    $this->post('/tracking/channels', ['user_login' => 'shroud'])
        ->assertSessionHas('success', 'Following "shroud". Twitch couldn\'t be reached, so its stream will appear after the next sync if it is live.');
});

test('the category search answers an outage as the other lists do, and does not hide faults', function () {
    $twitch = $this->mock(TwitchGqlService::class);
    $twitch->shouldReceive('searchCategories')->once()->andThrow(new TwitchUnavailable('down'));
    $this->getJson('/tracking/search?query=chess')->assertStatus(503)->assertExactJson(['error' => 'unavailable']);

    $twitch->shouldReceive('searchCategories')->once()->andThrow(new RuntimeException('a bug'));
    $this->getJson('/tracking/search?query=chess')->assertStatus(500);

    $this->getJson('/tracking/search?query='.str_repeat('x', 101))->assertStatus(422);
});

test('the category search puts the best names first', function () {
    $this->mock(TwitchGqlService::class)->shouldReceive('searchCategories')
        ->andReturn(array_map(fn ($name) => ['id' => $name, 'name' => $name, 'box_art_url' => null], ['Speed Chess', 'Chess 2025', 'Chess', 'Chessy']));

    expect(array_column($this->getJson('/tracking/search?query=chess')->json(), 'name'))->toBe(['Chess', 'Chessy', 'Chess 2025', 'Speed Chess']);
});

test('syncing a category keeps the streams of a language Twitch did not answer for, and says so', function () {
    $category = Category::factory()->withLocalFilters(0, ['de', 'fr'])->create(['name' => 'Hades', 'filter_source' => 'custom']);
    Stream::factory()->forCategory($category)->create(['user_login' => 'deutsch', 'language' => 'de']);
    Stream::factory()->forCategory($category)->create(['user_login' => 'francais', 'language' => 'fr']);
    $this->mock(TwitchGqlService::class, function ($mock) use ($category) {
        $mock->shouldReceive('getAllStreamsForCategory')->with($category->twitch_id, ['de'])->andReturn([]);
        $mock->shouldReceive('getAllStreamsForCategory')->with($category->twitch_id, ['fr'])->andThrow(new TwitchUnavailable('timeout'));
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });

    $this->post("/tracking/categories/{$category->id}/sync")
        ->assertSessionHas('error', '"Hades" synced, but Twitch did not answer for these languages: fr. Their streams are unchanged.');

    expect(Stream::pluck('user_login')->all())->toBe(['francais']);
});
