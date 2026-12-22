<?php

use App\Models\HistoryEvent;

test('GET /history returns 200', function () {
    $this->get('/history')->assertStatus(200);
});

test('GET /history excludes sync_completed events by default', function () {
    HistoryEvent::factory()->ofType('stream_online')->create();
    HistoryEvent::factory()->syncCompleted()->create();

    $this->get('/history')
        ->assertInertia(fn ($page) => $page
            ->component('History')
            ->has('events.data', 1)
        );
});

test('GET /history filters by type', function () {
    HistoryEvent::factory()->ofType('stream_online')->count(2)->create();
    HistoryEvent::factory()->ofType('alert_triggered')->create();

    $this->get('/history?type=stream_online')
        ->assertInertia(fn ($page) => $page
            ->has('events.data', 2)
        );
});

test('GET /history filters by search term', function () {
    HistoryEvent::factory()->create(['streamer_name' => 'TargetStreamer']);
    HistoryEvent::factory()->create(['streamer_name' => 'OtherPerson']);

    $this->get('/history?search=Target')
        ->assertInertia(fn ($page) => $page
            ->has('events.data', 1)
        );
});

test('GET /history prunes expired events for this account and returns its retention setting', function () {
    $other = regularUser();
    HistoryEvent::factory()->create(['created_at' => now()->subDays(31)]);
    HistoryEvent::factory()->create(['created_at' => now()]);
    HistoryEvent::factory()->for($other, 'owner')->create(['created_at' => now()->subDays(31)]);
    setAccountSetting('history_retention_days', '30');

    $this->get('/history')
        ->assertInertia(fn ($page) => $page
            ->where('historyRetentionDays', 30)
            ->has('events.data', 1)
        );

    expect(HistoryEvent::ownedBy(testOwner())->count())->toBe(1)
        ->and(HistoryEvent::ownedBy($other)->count())->toBe(1);
});

test('new history events prune expired events according to their account retention setting', function () {
    HistoryEvent::factory()->create(['created_at' => now()->subDays(8)]);
    setAccountSetting('history_retention_days', '7');

    HistoryEvent::createFor(testOwner(), ['type' => HistoryEvent::STREAM_ONLINE]);

    expect(HistoryEvent::ownedBy(testOwner())->count())->toBe(1);
});

test('DELETE /history truncates all events', function () {
    HistoryEvent::factory()->count(5)->create();

    $this->delete('/history')->assertRedirect();

    expect(HistoryEvent::count())->toBe(0);
});

test('"%" and "_" in a search mean themselves', function (string $search, array $found) {
    foreach (['just_chatting', 'justXchatting', '100% done'] as $name) {
        HistoryEvent::factory()->create(['streamer_login' => 'x', 'streamer_name' => 'x', 'category_name' => null, 'title' => $name]);
    }

    $this->get('/history?search='.urlencode($search))
        ->assertInertia(fn ($page) => $page->where('events.data', fn ($events) => $events->pluck('title')->sort()->values()->all() === $found));
})->with([
    ['JUST_chat', ['just_chatting']],
    ['0%', ['100% done']],
    ['chatting', ['justXchatting', 'just_chatting']],
]);
