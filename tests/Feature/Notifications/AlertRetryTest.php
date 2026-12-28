<?php

use App\Models\AlertRule;
use App\Models\Category;
use App\Models\NotificationDestination;
use App\Models\Stream;
use App\Services\AlertService;
use App\Services\SyncService;
use App\Services\Twitch\TwitchGqlService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Twitch lists these logins as live in one followed category, on every sync. */
function twitchLists(string ...$logins): void
{
    $category = Category::factory()->create();
    $streams = array_map(fn (string $login) => [
        'id' => "stream-{$login}", 'user_id' => "id-{$login}", 'user_login' => $login, 'user_name' => $login,
        'game_id' => $category->twitch_id, 'game_name' => $category->name, 'title' => 'Live', 'viewer_count' => 10,
    ], $logins);

    test()->mock(TwitchGqlService::class, function ($mock) use ($streams) {
        $mock->shouldReceive('getAllStreamsForCategory')->andReturn($streams);
        $mock->shouldReceive('getStreamsByUsers')->andReturn([]);
        $mock->shouldReceive('getUsersByIds')->andReturn([]);
    });
}

function syncTimes(int $times): void
{
    foreach (range(1, $times) as $_) {
        app(SyncService::class)->sync();
    }
}

function ntfy(string $topic): void
{
    destination('ntfy', ['server_url' => 'https://ntfy.example.com', 'topic' => $topic], name: $topic);
}

beforeEach(fn () => AlertRule::factory()->withNtfy()->create());

test('a refused alert is sent again with the next sync, and only until it arrives', function () {
    ntfy('alerts');
    twitchLists('one');
    Http::fake(['*' => Http::sequence()->pushStatus(500)->whenEmpty(Http::response())]);

    syncTimes(1);
    Http::assertSentCount(1);
    syncTimes(2);
    Http::assertSentCount(2);
});

test('a retry skips the destinations and messages that arrived', function () {
    ntfy('works');
    ntfy('refuses-one');
    twitchLists('one', 'two');
    Http::fake([
        'ntfy.example.com/works' => Http::response(),
        'ntfy.example.com/refuses-one' => Http::sequence()->pushStatus(200)->pushStatus(500)->whenEmpty(Http::response()),
    ]);

    syncTimes(2);

    $sent = Http::recorded()->map(fn (array $pair) => basename($pair[0]->url()))->countBy()->all();
    expect($sent)->toBe(['works' => 2, 'refuses-one' => 3]);
});

test('an alert is given up after five attempts', function () {
    ntfy('alerts');
    twitchLists('one');
    Http::fake(['*' => Http::response('', 500)]);

    syncTimes(7);

    Http::assertSentCount(5);
});

test('a destination that cannot be reached is tried once per sync, not once per message', function () {
    ntfy('alerts');
    twitchLists('one', 'two', 'three');
    Http::fake(['*' => fn () => throw new ConnectionException('timed out')]);

    syncTimes(1);
    Http::assertSentCount(0);
    expect(DB::table('alert_deliveries')->sum('attempts'))->toEqual(1);

    Http::swap(new Factory);
    Http::fake();
    syncTimes(1);
    Http::assertSentCount(3);
});

test('an alert found before the sync failed is still sent', function () {
    ntfy('alerts');
    twitchLists('one', 'two');
    Http::fake();
    Stream::creating(fn (Stream $stream) => $stream->user_login === 'two' ? throw new RuntimeException('database is locked') : null);

    syncTimes(1);

    Http::assertSentCount(1);
});

test('an alert for a stream that is gone is not sent late', function () {
    ntfy('alerts');
    twitchLists('one');
    Http::fake(['*' => Http::response('', 500)]);
    syncTimes(1);

    Stream::query()->delete();

    $this->assertDatabaseCount('alert_deliveries', 0);
});

test('an alert waits while Twitch does not list the stream', function () {
    ntfy('alerts');
    twitchLists('one');
    Http::fake(['*' => Http::response('', 500)]);
    syncTimes(1);

    Stream::query()->update(['missing_since' => now()]);
    app(AlertService::class)->sendPending(testOwner());

    Http::assertSentCount(1);
    $this->assertDatabaseCount('alert_deliveries', 1);
});

test('switching a destination off drops the alerts waiting for it', function () {
    ntfy('alerts');
    twitchLists('one');
    Http::fake(['*' => Http::response('', 500)]);
    syncTimes(1);

    NotificationDestination::query()->update(['enabled' => false]);
    syncTimes(1);

    Http::assertSentCount(1);
    $this->assertDatabaseCount('alert_deliveries', 0);
});

test('a destination remembers why its last alert failed until one arrives', function () {
    $this->freezeSecond();
    ntfy('alerts');
    twitchLists('one');
    Http::fake(['*' => Http::sequence()->push('topic is full', 507)->whenEmpty(Http::response())]);

    syncTimes(1);
    expect(NotificationDestination::sole()->toBrowser()['failure'])
        ->toBe(['at' => now()->toIso8601String(), 'message' => 'ntfy answered with HTTP 507 (topic is full).']);

    syncTimes(1);
    expect(NotificationDestination::sole()->toBrowser()['failure'])->toBeNull();
});

test('a remembered failure holds no address or credentials', function () {
    destination('webhook', ['method' => 'POST', 'auth' => 'none'], ['url' => 'https://hooks.example.com/secret-path-123']);
    AlertRule::query()->update(['notify_webhook' => true]);
    twitchLists('one');
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: timed out for https://hooks.example.com/secret-path-123')]);

    syncTimes(1);

    expect(NotificationDestination::sole()->toBrowser()['failure']['message'])->toBe('Could not connect: cURL error 28: timed out.');
});
