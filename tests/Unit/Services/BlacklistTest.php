<?php

use App\Models\BlacklistRule;
use App\Models\User;
use App\Services\Blacklist;

function blacklistOwner(): User
{
    return User::factory()->create();
}

test('blocks a channel by login, in any case', function () {
    $owner = blacklistOwner();
    BlacklistRule::factory()->channel('Streamer')->create(['owner_id' => $owner->id]);
    $blacklist = Blacklist::for($owner);

    expect($blacklist->blocks(['user_login' => 'streamer', 'title' => 'x', 'tags' => []]))->toBeTrue()
        ->and($blacklist->blocks(['user_login' => 'STREAMER']))->toBeTrue()
        ->and($blacklist->blocksChannel('sTrEaMeR'))->toBeTrue();
});

test('blocks a keyword in the title, in any case', function () {
    $owner = blacklistOwner();
    BlacklistRule::factory()->keyword('Gambling')->create(['owner_id' => $owner->id]);

    expect(Blacklist::for($owner)->blocks(['user_login' => 'a', 'title' => 'Big GAMBLING night']))->toBeTrue();
});

test('blocks a tag, in any case', function () {
    $owner = blacklistOwner();
    BlacklistRule::factory()->tag('Slots')->create(['owner_id' => $owner->id]);

    expect(Blacklist::for($owner)->blocks(['user_login' => 'a', 'title' => 't', 'tags' => ['English', 'SLOTS']]))->toBeTrue();
});

test('does not block other streams', function () {
    $owner = blacklistOwner();
    BlacklistRule::factory()->channel('bad')->create(['owner_id' => $owner->id]);
    BlacklistRule::factory()->keyword('gambling')->create(['owner_id' => $owner->id]);
    BlacklistRule::factory()->tag('slots')->create(['owner_id' => $owner->id]);
    $blacklist = Blacklist::for($owner->id);

    expect($blacklist->blocks(['user_login' => 'good', 'title' => 'Chill', 'tags' => ['English']]))->toBeFalse()
        ->and($blacklist->blocks([]))->toBeFalse()
        ->and($blacklist->blocksChannel('good'))->toBeFalse();
});

test('rules of another account do not apply', function () {
    $owner = blacklistOwner();
    $other = blacklistOwner();
    BlacklistRule::factory()->channel('bad')->create(['owner_id' => $other->id]);

    expect(Blacklist::for($owner)->blocksChannel('bad'))->toBeFalse();
});

test('channelRule returns the rule or null', function () {
    $owner = blacklistOwner();
    $rule = BlacklistRule::factory()->channel('Bad')->create(['owner_id' => $owner->id]);
    BlacklistRule::factory()->keyword('bad')->create(['owner_id' => $owner->id]);
    $blacklist = Blacklist::for($owner);

    expect($blacklist->channelRule('bAD')?->id)->toBe($rule->id)
        ->and($blacklist->channelRule('good'))->toBeNull();
});
