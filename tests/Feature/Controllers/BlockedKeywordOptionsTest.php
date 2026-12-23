<?php

use App\Models\BlacklistRule;
use App\Services\Blacklist;

test('a keyword is matched as its options say, and changing them keeps its place in the list', function () {
    $this->travel(-1)->days();
    $this->post('/blacklist', ['type' => 'keyword', 'value' => 'LAN']);
    $this->travelBack();
    $first = BlacklistRule::firstOrFail();
    $blocks = fn (string $title) => Blacklist::for(testOwner())->blocks(['user_login' => 'someone', 'title' => $title]);
    expect($blocks('My plans'))->toBeTrue();

    $this->post('/blacklist', ['type' => 'keyword', 'value' => 'LAN', 'whole_word' => true, 'case' => true])
        ->assertSessionHas('success', 'Changed how "LAN" is matched.');

    $rule = BlacklistRule::sole();
    expect($rule->created_at->equalTo($first->created_at))->toBeTrue()
        ->and($blocks('My plans'))->toBeFalse()
        ->and($blocks('lan party'))->toBeFalse()
        ->and($blocks('LAN party'))->toBeTrue();

    $this->delete("/blacklist/{$rule->id}")
        ->assertSessionHas('undo.data', ['type' => 'keyword', 'value' => 'LAN', 'whole_word' => true, 'case' => true]);
});

test('a keyword can be a regular expression, and a broken one is refused', function () {
    $this->post('/blacklist', ['type' => 'keyword', 'value' => '(re|', 'regex' => true])->assertSessionHasErrors('value');
    $this->post('/blacklist', ['type' => 'keyword', 'value' => '^\[?re-?run', 'regex' => true, 'whole_word' => true])->assertSessionHasNoErrors();

    $blacklist = Blacklist::for(testOwner());
    expect($blacklist->blocks(['title' => '[Re-Run] finals']))->toBeTrue()
        ->and($blacklist->blocks(['title' => 'No rerun']))->toBeFalse()
        ->and(BlacklistRule::sole()->whole_word)->toBeFalse();
});
