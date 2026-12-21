<?php

use App\Services\Chat\IrcMessage;

test('parses tags, prefix, command, params and trailing', function () {
    $m = IrcMessage::parse('@a=1;b=;c :viewer1!viewer1@viewer1.tmi.twitch.tv PRIVMSG #chan :hello world');

    expect($m->tags)->toBe(['a' => '1', 'b' => '', 'c' => ''])
        ->and($m->prefix)->toBe('viewer1!viewer1@viewer1.tmi.twitch.tv')
        ->and($m->login())->toBe('viewer1')
        ->and($m->command)->toBe('PRIVMSG')
        ->and($m->params)->toBe(['#chan'])
        ->and($m->trailing)->toBe('hello world');
});

test('parses lines without tags and with several params', function () {
    $m = IrcMessage::parse(":tmi.twitch.tv 353 justinfan1 = #chan :a b\r\n");

    expect($m->tags)->toBe([])
        ->and($m->command)->toBe('353')
        ->and($m->params)->toBe(['justinfan1', '=', '#chan'])
        ->and($m->trailing)->toBe('a b');
});

test('parses PING', function () {
    $m = IrcMessage::parse('PING :tmi.twitch.tv');
    expect($m->command)->toBe('PING')->and($m->prefix)->toBeNull()->and($m->trailing)->toBe('tmi.twitch.tv');
});

test('tag values are unescaped', function () {
    $m = IrcMessage::parse('@x=5\sraiders\:\\\\a\rb\nc\qd\ ROOMSTATE #c');
    expect($m->tags['x'])->toBe("5 raiders;\\a\rb\ncqd");
});

test('malformed lines return null', function (string $line) {
    expect(IrcMessage::parse($line))->toBeNull();
})->with(['', '@', '@a=1', ':only-prefix', '   ']);

test('a one-word text may come without its colon', function (string $line, string $channel, string $text) {
    $m = IrcMessage::parse($line);

    expect($m->params)->toBe([$channel])->and($m->trailing)->toBe($text);
})->with([
    [':a!a@a.tmi.twitch.tv PRIVMSG #chan !shop', '#chan', '!shop'],
    [':tmi.twitch.tv USERNOTICE #chan hello', '#chan', 'hello'],
    [':tmi.twitch.tv CLEARCHAT #chan viewer1', '#chan', 'viewer1'],
    [':tmi.twitch.tv CLEARMSG #chan hello', '#chan', 'hello'],
]);

test('a chat command without a text has no trailing', function () {
    $m = IrcMessage::parse(':tmi.twitch.tv CLEARCHAT #chan');

    expect($m->params)->toBe(['#chan'])->and($m->trailing)->toBeNull();
});
