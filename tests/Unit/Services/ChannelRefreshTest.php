<?php

use App\Models\AlertPreset;
use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\ChannelRefresh;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use Illuminate\Console\Scheduling\Schedule;

function twitchUser(string $id, string $login, ?string $avatar = null): array
{
    return ['id' => $id, 'login' => $login, 'display_name' => ucfirst($login), 'profile_image_url' => $avatar];
}

/** Twitch knows these users, by id and by login. */
function twitchKnows(array ...$users): void
{
    test()->mock(TwitchGqlService::class, function ($mock) use ($users) {
        $mock->shouldReceive('getUsersByIds')->andReturnUsing(fn (array $ids) => array_values(array_filter($users, fn ($u) => in_array($u['id'], $ids, true))));
        $mock->shouldReceive('getUsers')->andReturnUsing(fn (array $logins) => array_values(array_filter($users, fn ($u) => in_array($u['login'], $logins, true))));
    });
}

test('a followed channel and its alert rules get the new name after a rename', function () {
    $channel = TrackedChannel::factory()->create(['twitch_user_id' => '7', 'user_login' => 'oldname', 'user_name' => 'OldName']);
    $rule = AlertRule::factory()->create(['streamer_login' => 'OldName']);
    $other = AlertRule::factory()->create(['streamer_login' => 'someoneelse']);
    twitchKnows(twitchUser('7', 'newname', 'https://static-cdn.jtvnw.net/new.png'));

    app(ChannelRefresh::class)->run();

    expect($channel->fresh()->only(['user_login', 'user_name']))->toBe(['user_login' => 'newname', 'user_name' => 'Newname'])
        ->and($channel->fresh()->getRawOriginal('profile_image_url'))->toBe('https://static-cdn.jtvnw.net/new.png')
        ->and($rule->fresh()->streamer_login)->toBe('newname')
        ->and($other->fresh()->streamer_login)->toBe('someoneelse');
});

test('another account keeps its own alert rules', function () {
    TrackedChannel::factory()->create(['twitch_user_id' => '7', 'user_login' => 'oldname']);
    $foreign = AlertRule::factory()->create(['streamer_login' => 'oldname', 'owner_id' => User::factory()->create()->id]);
    twitchKnows(twitchUser('7', 'newname'));

    app(ChannelRefresh::class)->run();

    expect($foreign->fresh()->streamer_login)->toBe('oldname');
});

test('a blocked channel stays blocked after a rename', function () {
    $rule = BlacklistRule::factory()->create(['type' => 'channel', 'value' => 'oldname', 'twitch_user_id' => '7']);
    twitchKnows(twitchUser('7', 'newname'));

    app(ChannelRefresh::class)->run();

    expect($rule->fresh()->value)->toBe('newname');
});

test('a channel followed while Twitch was down gets its id later', function () {
    $channel = TrackedChannel::factory()->create(['twitch_user_id' => 'streamer', 'user_login' => 'streamer']);
    twitchKnows(twitchUser('9', 'streamer'));

    app(ChannelRefresh::class)->run();

    expect($channel->fresh()->twitch_user_id)->toBe('9');
});

test('a channel that turns out to be followed twice is kept once', function () {
    $known = TrackedChannel::factory()->create(['twitch_user_id' => '9', 'user_login' => 'oldname']);
    TrackedChannel::factory()->create(['twitch_user_id' => 'streamer', 'user_login' => 'streamer']);
    twitchKnows(twitchUser('9', 'streamer'));

    app(ChannelRefresh::class)->run();

    expect(TrackedChannel::sole()->only(['id', 'twitch_user_id', 'user_login']))
        ->toBe(['id' => $known->id, 'twitch_user_id' => '9', 'user_login' => 'streamer']);
});

test('a channel that is gone from Twitch, or that Twitch could not look up, is left alone', function (Closure $twitch) {
    TrackedChannel::factory()->create(['twitch_user_id' => '7', 'user_login' => 'oldname']);
    $twitch();

    app(ChannelRefresh::class)->run();

    expect(TrackedChannel::sole()->user_login)->toBe('oldname');
})->with([
    'gone' => [fn () => twitchKnows()],
    'unavailable' => [fn () => test()->mock(TwitchGqlService::class)->shouldReceive('getUsersByIds', 'getUsers')->andThrow(new TwitchUnavailable('down'))],
]);

test('a channel in a "don\'t alert" list gets the new name after a rename', function () {
    $channels = fn (array $logins) => ['titles' => [], 'tags' => ['Rerun'], 'channels' => $logins];
    $rule = AlertRule::factory()->create(['exclude' => $channels(['oldname', 'someoneelse'])]);
    $foreign = AlertRule::factory()->create(['exclude' => $channels(['oldname']), 'owner_id' => User::factory()->create()->id]);
    $preset = AlertPreset::factory()->create(['parts' => ['dont_alert' => ['exclude' => $channels(['oldname'])]]]);

    twitchKnows(twitchUser('7', 'oldname'), twitchUser('8', 'someoneelse'));
    app(ChannelRefresh::class)->run();
    expect($rule->fresh()->exclude)->toBe($channels(['oldname', 'someoneelse']));

    twitchKnows(twitchUser('7', 'newname'), twitchUser('8', 'someoneelse'));
    app(ChannelRefresh::class)->run();

    expect($rule->fresh()->exclude)->toBe($channels(['newname', 'someoneelse']))
        ->and($foreign->fresh()->exclude)->toBe($channels(['newname']))
        ->and($preset->fresh()->parts['dont_alert']['exclude'])->toBe($channels(['newname']));

    twitchKnows(twitchUser('7', 'newestname'), twitchUser('8', 'someoneelse'));
    app(ChannelRefresh::class)->run();
    expect($foreign->fresh()->exclude['channels'])->toBe(['newestname']);
});

test('a list that already has the new name keeps it once', function () {
    $rule = AlertRule::factory()->create(['exclude' => ['channels' => ['oldname']]]);
    twitchKnows(twitchUser('7', 'oldname'));
    app(ChannelRefresh::class)->run();
    $rule->update(['exclude' => ['channels' => ['oldname', 'newname']]]);
    twitchKnows(twitchUser('7', 'newname'));

    app(ChannelRefresh::class)->run();

    expect($rule->fresh()->exclude['channels'])->toBe(['newname']);
});

test('a name taken over by another channel after a rename belongs to that channel', function () {
    $rule = AlertRule::factory()->create(['exclude' => ['channels' => ['first']]]);
    twitchKnows(twitchUser('7', 'first'));
    app(ChannelRefresh::class)->run();
    twitchKnows(twitchUser('7', 'second'));
    app(ChannelRefresh::class)->run();

    $rule->update(['exclude' => ['channels' => ['first', 'second']]]);
    twitchKnows(twitchUser('7', 'second'), twitchUser('8', 'first'));
    app(ChannelRefresh::class)->run();
    twitchKnows(twitchUser('7', 'first'), twitchUser('8', 'third'));
    app(ChannelRefresh::class)->run();

    expect($rule->fresh()->exclude['channels'])->toBe(['third', 'first']);
});

test('a listed channel that is gone from Twitch, or that Twitch could not look up, stays in the list', function (Closure $twitch) {
    $rule = AlertRule::factory()->create(['exclude' => ['channels' => ['oldname']]]);
    twitchKnows(twitchUser('7', 'oldname'));
    app(ChannelRefresh::class)->run();
    $twitch();

    app(ChannelRefresh::class)->run();
    expect($rule->fresh()->exclude['channels'])->toBe(['oldname']);

    twitchKnows(twitchUser('7', 'newname'));
    app(ChannelRefresh::class)->run();
    expect($rule->fresh()->exclude['channels'])->toBe(['newname']);
})->with([
    'gone' => [fn () => twitchKnows()],
    'unavailable' => [fn () => test()->mock(TwitchGqlService::class)->shouldReceive('getUsersByIds', 'getUsers')->andThrow(new TwitchUnavailable('down'))],
]);

test('channels are refreshed once a day', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn ($event) => $event->description === 'channels:refresh');

    expect($event->expression)->toBe('30 4 * * *');
});

test('a channel blocked while Twitch was down gets its id later, under its login', function (string $stored) {
    $rule = BlacklistRule::factory()->create(['type' => 'channel', 'value' => $stored, 'twitch_user_id' => null]);
    $unreadable = BlacklistRule::factory()->create(['type' => 'channel', 'value' => 'not a name', 'twitch_user_id' => null]);
    twitchKnows(twitchUser('9', 'streamer'));

    app(ChannelRefresh::class)->run();

    expect($rule->fresh()->only(['value', 'twitch_user_id']))->toBe(['value' => 'streamer', 'twitch_user_id' => '9'])
        ->and($unreadable->fresh()->value)->toBe('not a name');
})->with(['streamer', '@streamer', 'https://www.twitch.tv/streamer']);

test('a channel that turns out to be blocked twice is kept once', function () {
    $known = BlacklistRule::factory()->create(['type' => 'channel', 'value' => 'streamer', 'twitch_user_id' => '9']);
    BlacklistRule::factory()->create(['type' => 'channel', 'value' => '@streamer', 'twitch_user_id' => null]);
    twitchKnows(twitchUser('9', 'streamer'));

    app(ChannelRefresh::class)->run();

    expect(BlacklistRule::sole()->id)->toBe($known->id);
});
