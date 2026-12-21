<?php

use App\Models\Category;
use App\Models\Stream;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\Radar\KeptStreams;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    // Same Twitch category the other category tests use (Just Chatting, id 509658).
    Http::fake(['gql.twitch.tv/*' => function ($request) {
        $body = $request->body();
        if (str_contains($body, 'game(slug') || str_contains($body, 'game(name')) {
            return Http::response(categoryFixture('category_by_slug'));
        }

        return Http::response(categoryFixture('category_streams_filtered'));
    }]);
});

function followJustChatting(array $state = []): Category
{
    return Category::factory()->create(['twitch_id' => '509658', 'name' => 'Just Chatting', ...$state]);
}

test('followed category defaults to matches', function () {
    $category = followJustChatting(['min_viewers' => 5]);

    $this->get('/category/just-chatting')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Category')
            ->where('view', 'matches')
            ->missing('tracked')
            ->missing('trackedId')
            ->where('followed.id', $category->id)
            ->where('followed.is_active', true)
            ->where('followed.filter_source', 'global')
            ->where('followed.min_viewers', 5)
            ->has('followed.languages')
            ->has('followed.keywords')
            ->has('followed.tags')
            ->has('followed.notifications_enabled')
            ->has('followed.min_avg_viewers')
            ->has('matches.items')
            ->has('tagFilters')
            ->has('globalFilters'));
});

test('view=live on a followed category shows the live page', function () {
    followJustChatting();

    $this->get('/category/just-chatting?view=live')
        ->assertInertia(fn ($page) => $page
            ->where('view', 'live')
            ->where('matches', null)
            ->has('streams.items', 30));
});

test('matches view lists only this category\'s kept streams', function () {
    $category = followJustChatting();
    $other = Category::factory()->create(['name' => 'Other']);
    Stream::factory()->forCategory($category)->withViewers(10)->create(['user_login' => 'here', 'user_name' => 'Here']);
    Stream::factory()->forCategory($category)->withViewers(500)->create(['user_login' => 'gone', 'user_name' => 'Gone', 'missing_since' => now()]);
    Stream::factory()->forCategory($other)->withViewers(900)->create(['user_login' => 'elsewhere', 'user_name' => 'Elsewhere']);
    // A followed channel streaming in another category is not a match for this one.
    Stream::factory()->forCategory(Category::factory()->inactive()->create())->withViewers(800)->create(['user_login' => 'viachannel']);
    TrackedChannel::factory()->create(['user_login' => 'viachannel']);

    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page
            ->has('matches.items', 1)
            ->where('matches.items.0.user_login', 'here')
            ->where('matches.paused', false));
});

test('matches view applies the list filters and sort', function () {
    $category = followJustChatting();
    Stream::factory()->forCategory($category)->withViewers(10)->create(['user_login' => 'small', 'user_name' => 'Small']);
    Stream::factory()->forCategory($category)->withViewers(300)->create(['user_login' => 'big', 'user_name' => 'Big']);

    $this->get('/category/just-chatting?min_viewers=100')
        ->assertInertia(fn ($page) => $page
            ->has('matches.items', 1)
            ->where('matches.items.0.user_login', 'big')
            ->where('matches.filters.min_viewers', '100'));

    $this->get('/category/just-chatting?sort=viewers_asc')
        ->assertInertia(fn ($page) => $page->where('matches.items.0.user_login', 'small'));
});

test('paused category explains itself', function () {
    $category = followJustChatting(['is_active' => false]);
    Stream::factory()->forCategory($category)->create(['user_login' => 'stale']);

    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page
            ->where('view', 'matches')
            ->where('followed.is_active', false)
            ->where('matches.paused', true)
            ->has('matches.items', 0));
});

test('unfollowed category is the live view with a follow action', function () {
    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page
            ->where('view', 'live')
            ->where('followed', null)
            ->where('matches', null)
            ->has('streams.items', 30));

    // view=matches means nothing without a follow.
    $this->get('/category/just-chatting?view=matches')
        ->assertInertia(fn ($page) => $page->where('view', 'live')->where('matches', null));
});

test('another account\'s follow does not count', function () {
    Category::factory()->create(['twitch_id' => '509658', 'owner_id' => User::factory()->create()->id]);

    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page->where('followed', null)->where('view', 'live'));
});

test('filters update reuses tracking.update-category', function () {
    $category = followJustChatting();

    $this->put(route('tracking.update-category', $category), [
        'is_active' => true,
        'notifications_enabled' => false,
        'filter_source' => 'custom',
        'min_viewers' => 250,
        'min_avg_viewers' => null,
        'languages' => ['en'],
        'keywords' => ['speedrun'],
        'tags' => ['english'],
    ])->assertRedirect();

    $category->refresh();
    expect($category->min_viewers)->toBe(250)
        ->and($category->use_global_filters)->toBeFalse()
        ->and($category->notifications_enabled)->toBeFalse();

    $this->get('/category/just-chatting')
        ->assertInertia(fn ($page) => $page
            ->where('followed.min_viewers', 250)
            ->where('followed.filter_source', 'custom')
            ->where('followed.languages', ['en']));
});

test('KeptStreams category_id narrows to one category', function () {
    $a = Category::factory()->create();
    $b = Category::factory()->create();
    Stream::factory()->forCategory($a)->create(['user_login' => 'ina']);
    Stream::factory()->forCategory($b)->create(['user_login' => 'inb']);

    $logins = KeptStreams::query(testOwner(), ['category_id' => $a->id])->pluck('user_login');

    expect($logins->all())->toBe(['ina']);
});

test('KeptStreams category_id of another owner yields nothing', function () {
    $stranger = User::factory()->create();
    $theirs = Category::factory()->create(['owner_id' => $stranger->id]);
    Stream::factory()->forCategory($theirs)->create(['user_login' => 'theirs', 'owner_id' => $stranger->id]);

    expect(KeptStreams::query(testOwner(), ['category_id' => $theirs->id])->count())->toBe(0);
});

test('filter sources offer the tags of all followed categories', function () {
    followJustChatting(['tags' => ['speedrun']]);
    Category::factory()->create(['tags' => ['chill', 'speedrun']]);
    Category::factory()->create(['owner_id' => User::factory()->create()->id, 'tags' => ['hidden']]);

    foreach (['', '?view=live'] as $query) {
        $this->get('/category/just-chatting'.$query)
            ->assertInertia(fn ($page) => $page->where('availableTags', ['chill', 'speedrun']));
    }
});

test('the Your matches count ignores the page filters and is shown on both views', function () {
    $category = followJustChatting();
    Stream::factory()->forCategory($category)->count(3)->create(['language' => 'en']);
    Stream::factory()->forCategory($category)->create(['language' => 'de']);

    $this->get('/category/just-chatting?view=matches&languages[]=de')
        ->assertInertia(fn ($page) => $page->where('matchCount', 4)->has('matches.items', 1));
    $this->get('/category/just-chatting?view=live')
        ->assertInertia(fn ($page) => $page->where('matchCount', 4));
});

test('a paused or unfollowed category has no match count', function () {
    followJustChatting(['is_active' => false]);

    $this->get('/category/just-chatting')->assertInertia(fn ($page) => $page->where('matchCount', null));
});
