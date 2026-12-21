<?php

use App\Services\Chat\ChatEventMapper;
use App\Services\Chat\IrcMessage;
use App\Services\Chat\SevenTvCosmetics;
use App\Services\Relay\ImageRelay;
use App\Services\Relay\RelaySigner;

beforeEach(function () {
    $this->mapper = new ChatEventMapper(new class(app(RelaySigner::class)) extends ImageRelay
    {
        public function url(?string $url): ?string
        {
            return $url === null ? null : '/relay/test?u='.$url;
        }
    }, userBadges(['1001' => [['key' => 'ffz:3', 'title' => 'FFZ Supporter', 'url' => '/relay/x']]]), app(SevenTvCosmetics::class));
    $this->map = fn (string $line) => $this->mapper->map(IrcMessage::parse($line));
});

test('maps a PRIVMSG', function () {
    $e = ($this->map)('@badges=subscriber/3,moderator/1;color=#FF4500;display-name=Viewer_One;emotes=1902:6-10/25:0-4,12-16;id=m1;tmi-sent-ts=1700000000123 :viewer_one!viewer_one@viewer_one.tmi.twitch.tv PRIVMSG #chan :Kappa Keepo Kappa');

    expect($e)->toMatchArray([
        'type' => 'message', 'channel' => 'chan', 'id' => 'm1', 'login' => 'viewer_one', 'name' => 'Viewer_One',
        'color' => '#FF4500', 'text' => 'Kappa Keepo Kappa', 'action' => false, 'reply' => null, 'ts' => 1700000000123,
        'badges' => [['set' => 'subscriber', 'version' => '3'], ['set' => 'moderator', 'version' => '1']],
    ]);
    expect(array_map(fn ($x) => [$x['id'], $x['start'], $x['end']], $e['emotes']))->toBe([['25', 0, 4], ['1902', 6, 10], ['25', 12, 16]])
        ->and($e['emotes'][0]['url'])->toContain('https://static-cdn.jtvnw.net/emoticons/v2/25/default/dark/1.0')
        ->and($e['emotes'][0]['url2'])->toContain('https://static-cdn.jtvnw.net/emoticons/v2/25/default/dark/2.0');
});

test('falls back to login, null color and zero ts', function () {
    $e = ($this->map)('@display-name=;color=;id=m1 :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :hi');
    expect($e['name'])->toBe('viewer1')->and($e['color'])->toBeNull()->and($e['ts'])->toBe(0)->and($e['emotes'])->toBe([]);
});

test('strips ACTION wrapper and keeps emote positions as sent', function () {
    $e = ($this->map)("@emotes=25:0-4;id=m1 :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :\x01ACTION Kappa waves\x01");
    expect($e['action'])->toBeTrue()->and($e['text'])->toBe('Kappa waves')
        ->and($e['emotes'][0]['start'])->toBe(0)->and($e['emotes'][0]['end'])->toBe(4);
});

test('emote positions count code points', function () {
    $e = ($this->map)('@emotes=25:2-6;id=a;tmi-sent-ts=1 :u!u@u.tmi.twitch.tv PRIVMSG #chan :😀 Kappa');
    expect(mb_substr($e['text'], $e['emotes'][0]['start'], $e['emotes'][0]['end'] - $e['emotes'][0]['start'] + 1))->toBe('Kappa');
});

test('maps reply info unescaped', function () {
    $e = ($this->map)('@id=m1;reply-parent-user-login=viewer2;reply-parent-msg-body=hello\sthere :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :@viewer2 yes');
    expect($e['reply'])->toBe(['login' => 'viewer2', 'text' => 'hello there']);
});

test('maps USERNOTICE with and without a message', function () {
    $e = ($this->map)('@id=n1;system-msg=5\sraiders\sfrom\sViewerX :tmi.twitch.tv USERNOTICE #chan');
    expect($e)->toBe(['type' => 'notice', 'channel' => 'chan', 'id' => 'n1', 'text' => '5 raiders from ViewerX', 'source_room_id' => null, 'message' => null]);

    $e = ($this->map)('@id=n2;system-msg=Sub;display-name=Viewer1 :tmi.twitch.tv USERNOTICE #chan :great stream');
    expect($e['message'])->toMatchArray(['id' => 'n2', 'text' => 'great stream', 'name' => 'Viewer1'])
        ->and($e['message'])->not->toHaveKey('channel');
});

test('a single deletion carries login and text', function () {
    expect(($this->map)('@login=viewer1;target-msg-id=abc;tmi-sent-ts=1700000000123 :tmi.twitch.tv CLEARMSG #chan :bad'))
        ->toBe(['type' => 'delete', 'channel' => 'chan', 'id' => 'abc', 'login' => 'viewer1', 'text' => 'bad', 'ts' => 1700000000123]);
});

test('a timeout carries its duration and a ban has none', function () {
    expect(($this->map)('@ban-duration=600;tmi-sent-ts=1700000000123 :tmi.twitch.tv CLEARCHAT #chan :viewer1'))
        ->toBe(['type' => 'clear_user', 'channel' => 'chan', 'login' => 'viewer1', 'duration' => 600, 'ts' => 1700000000123])
        ->and(($this->map)(':tmi.twitch.tv CLEARCHAT #chan :viewer1')['duration'])->toBeNull()
        ->and(($this->map)(':tmi.twitch.tv CLEARCHAT #chan'))->toBe(['type' => 'clear_all', 'channel' => 'chan', 'ts' => 0]);
});

test('maps ROOMSTATE with only the present keys', function () {
    expect(($this->map)('@slow=30;followers-only=-1;subs-only=1;emote-only=0;r9k=1 :tmi.twitch.tv ROOMSTATE #chan'))
        ->toBe(['type' => 'room_state', 'channel' => 'chan', 'slow' => 30, 'subs_only' => true, 'emote_only' => false, 'followers_only' => -1, 'r9k' => true]);
    expect(($this->map)('@slow=0 :tmi.twitch.tv ROOMSTATE #chan'))->toBe(['type' => 'room_state', 'channel' => 'chan', 'slow' => 0]);
});

test('unknown commands, PING and numerics map to null', function () {
    expect(($this->map)('PING :tmi.twitch.tv'))->toBeNull()
        ->and(($this->map)(':tmi.twitch.tv 001 justinfan1 :Welcome'))->toBeNull()
        ->and(($this->map)(':x!x@x.tmi.twitch.tv JOIN #chan'))->toBeNull();
});

test('fixture lines parse without throwing', function () {
    foreach (file(base_path('tests/Fixtures/chat/lines.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $m = IrcMessage::parse($line);
        expect($m)->not->toBeNull();
        $this->mapper->map($m);
    }
});

test('USERNOTICE message takes login from the login tag when the prefix has none', function () {
    $e = ($this->map)('@display-name=Viewer_Two;id=n3;login=viewer2;msg-id=resub;system-msg=Viewer_Two\ssubscribed :tmi.twitch.tv USERNOTICE #chan :thanks all');
    expect($e['message'])->toMatchArray(['login' => 'viewer2', 'name' => 'Viewer_Two', 'text' => 'thanks all']);
});

test('USERNOTICE message name falls back to the login tag', function () {
    $e = ($this->map)('@display-name=;id=n4;login=Viewer2;msg-id=resub;system-msg=x :tmi.twitch.tv USERNOTICE #chan :hi');
    expect($e['message'])->toMatchArray(['login' => 'viewer2', 'name' => 'viewer2']);
});

test('the mapper adds user_id and extra_badges', function () {
    $e = ($this->map)('@id=m1;user-id=1001 :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :hi');
    expect($e['user_id'])->toBe('1001')->and(array_column($e['extra_badges'], 'key'))->toBe(['ffz:3']);

    $e = ($this->map)('@id=m2 :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :hi');
    expect($e['user_id'])->toBe('')->and($e['extra_badges'])->toBe([]);
});

test('shared chat messages carry the source room, own messages none', function () {
    $line = fn (string $source) => "@id=m1;room-id=1000{$source} :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :hi";

    expect(($this->map)($line(';source-room-id=2000'))['source_room_id'])->toBe('2000')
        ->and(($this->map)($line(';source-room-id=1000'))['source_room_id'])->toBeNull()
        ->and(($this->map)($line(''))['source_room_id'])->toBeNull()
        ->and(($this->map)('@id=n1;room-id=1000;source-room-id=2000;msg-id=sharedchatnotice;system-msg=x :tmi.twitch.tv USERNOTICE #chan')['source_room_id'])->toBe('2000');
});

test('gifs are parsed and asked for by id, without the tracking query', function () {
    $e = ($this->map)(trim(file_get_contents(base_path('tests/Fixtures/chat/gif_lines.txt'))));

    expect($e['text'])->toBe('[No Way What GIF by Freeform]')
        ->and($e['gifs'])->toBe([[
            'id' => 'JhSL4vfyXR1HVgYm3s', 'start' => 0, 'end' => 28,
            'url' => '/relay/test?u=https://media.giphy.com/media/JhSL4vfyXR1HVgYm3s/200.webp',
        ]]);
});

test('a malformed gifs tag is ignored', function (string $tag) {
    expect(($this->map)("@id=m1;gifs={$tag} :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :hi")['gifs'])->toBe([]);
})->with(['x', '0-4', '0-4|../x|https://media1.giphy.com/a', '0-4|abc|https://evil.example/media1.giphy.com/', '0-4|abc|']);

test('the mapper attaches the 7TV badge and paint', function () {
    $sevenTv = app(SevenTvCosmetics::class);
    foreach (json_decode(file_get_contents(base_path('tests/Fixtures/7tv/events.json')), true) as $event) {
        $sevenTv->handle($event);
    }

    $e = ($this->map)('@id=m1;user-id=2002 :viewer2!viewer2@viewer2.tmi.twitch.tv PRIVMSG #chan :hi');
    expect(array_column($e['extra_badges'], 'key'))->toBe(['7tv:01BADGE'])->and($e['paint'])->toBe('01LINEAR');

    $e = ($this->map)('@id=m2;user-id=1001 :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :hi');
    expect(array_column($e['extra_badges'], 'key'))->toBe(['ffz:3'])->and($e['paint'])->toBeNull();
});
