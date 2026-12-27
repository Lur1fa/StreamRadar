<?php

use App\Events\ChatEvents;
use App\Services\Chat\ChatEventMapper;
use App\Services\Chat\ChatRelay;
use App\Services\Chat\SevenTvCosmetics;
use App\Services\Relay\ImageRelay;
use App\Services\Relay\RelaySigner;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

function chatRelay(): ChatRelay
{
    return new ChatRelay(new ChatEventMapper(new class(app(RelaySigner::class)) extends ImageRelay
    {
        public function url(?string $url): ?string
        {
            return $url === null ? null : '/relay/test?u='.$url;
        }
    }, userBadges(), app(SevenTvCosmetics::class)));
}

function privmsg(string $channel, string $text, string $id = 'm1'): string
{
    return "@id={$id};display-name=V :v!v@v.tmi.twitch.tv PRIVMSG #{$channel} :{$text}\r\n";
}

test('reconcile joins missing, parts unwanted and caps joins', function () {
    $r = chatRelay()->reconcile(['c', 'a', 'b'], ['b', 'x']);
    expect($r)->toBe(['join' => ['a', 'c'], 'part' => ['x']]);

    $r = chatRelay()->reconcile(['e', 'd', 'c', 'b', 'a'], [], 2);
    expect($r['join'])->toBe(['a', 'b']);
});

test('reconcile never joins invalid logins', function () {
    $r = chatRelay()->reconcile(['good', 'bad name', 'x,#y', ''], []);
    expect($r['join'])->toBe(['good']);
});

test('joinCommands groups ten per line', function () {
    $logins = array_map(fn ($i) => "c{$i}", range(1, 12));
    expect(chatRelay()->joinCommands($logins))->toBe([
        'JOIN #c1,#c2,#c3,#c4,#c5,#c6,#c7,#c8,#c9,#c10',
        'JOIN #c11,#c12',
    ]);
    expect(chatRelay()->partCommands(['a', 'b']))->toBe(['PART #a,#b']);
});

test('receive answers PING', function () {
    expect(chatRelay()->receive("PING :tmi.twitch.tv\r\n"))->toBe(['PONG :tmi.twitch.tv']);
});

test('receive buffers a PRIVMSG and flush dispatches ChatEvents', function () {
    Event::fake([ChatEvents::class]);
    $relay = chatRelay();
    $relay->receive(privmsg('chan', 'hello'));
    $relay->flush();

    Event::assertDispatched(ChatEvents::class, fn ($e) => $e->login === 'chan'
        && count($e->events) === 1 && $e->events[0]['text'] === 'hello');

    Event::fake([ChatEvents::class]);
    $relay->flush();
    Event::assertNotDispatched(ChatEvents::class);
});

test('flush splits batches over 8000 bytes', function () {
    Event::fake([ChatEvents::class]);
    $relay = chatRelay();
    foreach (range(1, 4) as $i) {
        $relay->receive(privmsg('chan', str_repeat('a', 3000), "m{$i}"));
    }
    $relay->flush();

    Event::assertDispatchedTimes(ChatEvents::class, 2);
    Event::assertDispatched(ChatEvents::class, fn ($e) => strlen(json_encode($e->events)) <= 8000);
});

test('an oversized single event is sent alone', function () {
    Event::fake([ChatEvents::class]);
    $relay = chatRelay();
    $relay->receive(privmsg('chan', 'small', 'm0'));
    $relay->receive(privmsg('chan', str_repeat('b', 9000), 'm1'));
    $relay->flush();

    Event::assertDispatchedTimes(ChatEvents::class, 2);
});

test('invalid UTF-8 does not break buffering or flushing', function () {
    Event::fake([ChatEvents::class]);
    $relay = chatRelay();
    $relay->receive(privmsg('chan', "bad \xC3\x28 bytes"));
    $relay->flush();

    Event::assertDispatched(ChatEvents::class, function ($e) {
        return json_encode($e->events) !== false && mb_check_encoding($e->events[0]['text'], 'UTF-8');
    });
});

test('a failing broadcast is logged and dropped, not thrown', function () {
    Log::spy();
    $relay = chatRelay();
    $relay->receive(privmsg('chan', 'x'));
    Event::listen(ChatEvents::class, fn () => throw new RuntimeException('secret-detail'));

    $relay->flush();

    Log::shouldHaveReceived('warning')->once();
    // buffer was cleared: nothing is retried
    Event::fake([ChatEvents::class]);
    $relay->flush();
    Event::assertNotDispatched(ChatEvents::class);
});

test('RECONNECT sets the flag', function () {
    $relay = chatRelay();
    expect($relay->reconnectRequested())->toBeFalse();
    $relay->receive(":tmi.twitch.tv RECONNECT\r\n");
    expect($relay->reconnectRequested())->toBeTrue();
});

test('handshake nick is an anonymous justinfan', function () {
    $h = chatRelay()->handshake();
    expect($h[0])->toBe('CAP REQ :twitch.tv/tags twitch.tv/commands')
        ->and($h[1])->toMatch('/^NICK justinfan\d+$/');
});

test('keepalive pings after 4 minutes of silence and reconnects after 6', function () {
    $relay = chatRelay();
    expect($relay->keepalive(1000.0, 900.0))->toBe('none')
        ->and($relay->keepalive(1240.0, 1000.0))->toBe('ping')
        ->and($relay->keepalive(1359.0, 1000.0))->toBe('ping')
        ->and($relay->keepalive(1360.0, 1000.0))->toBe('reconnect');
});

test('sync joins at most ten and then waits five seconds before more', function () {
    $relay = chatRelay();
    $wanted = array_map(fn ($i) => sprintf('c%02d', $i), range(1, 25));

    $first = $relay->sync($wanted, 100.0);
    expect($first['join'])->toHaveCount(10);

    expect($relay->sync($wanted, 102.0)['join'])->toBe([]);

    $next = $relay->sync($wanted, 105.0);
    expect($next['join'])->toHaveCount(10)->and(array_intersect($next['join'], $first['join']))->toBe([]);
});

test('a pending join is not repeated until it times out, a confirmed one never is', function () {
    $relay = chatRelay();

    expect($relay->sync(['a', 'b'], 100.0)['join'])->toBe(['a', 'b']);
    $relay->receive(":justinfan1234!justinfan1234@justinfan1234.tmi.twitch.tv JOIN #a\r\n");

    expect($relay->sync(['a', 'b'], 110.0)['join'])->toBe([])      // b still pending (10 s)
        ->and($relay->sync(['a', 'b'], 116.0)['join'])->toBe(['b']) // b unconfirmed after 15 s: retry
        ->and($relay->sync(['a', 'b'], 132.0)['join'])->toBe(['b']);
});

test('a ROOMSTATE also confirms a join', function () {
    $relay = chatRelay();
    $relay->sync(['a'], 100.0);
    $relay->receive("@room-id=1 :tmi.twitch.tv ROOMSTATE #a\r\n");

    expect($relay->sync(['a'], 200.0))->toBe(['join' => [], 'part' => []]);
});

test('sync parts channels no longer wanted and resetConnection forgets joins', function () {
    $relay = chatRelay();
    $relay->sync(['a', 'b'], 100.0);
    $relay->receive(":x!x@x.tmi.twitch.tv JOIN #a\r\n");
    $relay->receive(":x!x@x.tmi.twitch.tv JOIN #b\r\n");

    expect($relay->sync(['a'], 110.0)['part'])->toBe(['b']);

    $relay->resetConnection();
    expect($relay->sync(['a'], 111.0)['join'])->toBe(['a']);
});

test('a failing broadcast logs at most once per 30 s and counts the rest', function () {
    Event::shouldReceive('dispatch')->andThrow(new RuntimeException('down'));
    $logged = [];
    Log::shouldReceive('warning')->andReturnUsing(function ($m, $ctx) use (&$logged) {
        $logged[] = $ctx;
    });

    $relay = chatRelay();
    foreach ([100.0, 100.25, 100.5, 130.1] as $now) {
        $relay->receive(privmsg('chan', 'hello', 'id'.$now));
        $relay->flush($now);
    }

    expect($logged)->toHaveCount(2)
        ->and($logged[0])->toBe(['exception' => RuntimeException::class, 'error' => 'down', 'suppressed' => 0])
        ->and($logged[1]['suppressed'])->toBe(2);
});

test('room ids are known from ROOMSTATE until the channel is parted', function () {
    $relay = chatRelay();
    $relay->sync(['a'], 0.0);
    $relay->receive("@room-id=1001 :tmi.twitch.tv ROOMSTATE #a\r\n");
    $relay->receive("@slow=5;room-id=1001 :tmi.twitch.tv ROOMSTATE #a\r\n");
    expect($relay->roomIds())->toBe(['1001']);

    $relay->sync([], 10.0);
    expect($relay->roomIds())->toBe([]);
});

test('new cosmetics go to every joined channel, once per user and after the messages', function () {
    Event::fake([ChatEvents::class]);
    $relay = chatRelay();
    $relay->sync(['one', 'two'], 0.0);
    $relay->receive(":j!j@j JOIN #one\r\n:j!j@j JOIN #two\r\n".privmsg('one', 'hello'));
    $relay->cosmetics('2002', ['badge' => null, 'paint' => null, 'emote_set' => 'S']);
    $relay->cosmetics('2002', ['badge' => null, 'paint' => 'P', 'emote_set' => 'S']);
    $relay->flush();
    $relay->flush();

    $event = fn (string $channel) => ['type' => 'cosmetics', 'user_id' => '2002', 'badge' => null, 'paint' => 'P', 'emote_set' => 'S', 'channel' => $channel];
    Event::assertDispatchedTimes(ChatEvents::class, 2);
    Event::assertDispatched(ChatEvents::class, fn ($e) => $e->login === 'one' && count($e->events) === 2 && $e->events[1] === $event('one'));
    Event::assertDispatched(ChatEvents::class, fn ($e) => $e->login === 'two' && $e->events === [$event('two')]);
});
