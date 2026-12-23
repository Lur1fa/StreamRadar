<?php

use App\Rules\TitleWordList;
use App\Services\Radar\StreamFilters;
use App\Support\TitleWords;
use Illuminate\Support\Facades\Validator;

test('a filter list holds plain words, words with options and regular expressions', function (mixed $list, bool $valid) {
    expect(Validator::make(['keywords' => $list], ['keywords' => [new TitleWordList]])->passes())->toBe($valid);
})->with([
    'words' => [['rerun', ['text' => 'LAN', 'whole_word' => true, 'case' => true]], true],
    'a JSON list' => ['["rerun",{"text":"^any%","regex":true}]', true],
    'a broken expression' => [[['text' => '(re', 'regex' => true]], false],
    'an option that is not on or off' => [[['text' => 'a', 'regex' => 'yes']], false],
    'an entry without text' => [[['a' => 1]], false],
    'a map' => [['a' => 'b'], false],
]);

test('filters use the options of their keywords', function () {
    $passes = fn (string $title, mixed $keyword) => StreamFilters::passes(['title' => $title], ['keywords' => [$keyword]]);

    expect($passes('My plans', 'lan'))->toBeTrue()
        ->and($passes('My plans', ['text' => 'lan', 'whole_word' => true]))->toBeFalse()
        ->and($passes('Any% attempts', ['text' => '^any%', 'regex' => true]))->toBeTrue();
});

test('a regular expression keeps its own entry next to the same word', function () {
    expect(TitleWords::normalize(['run', ['text' => 'run', 'regex' => true, 'whole_word' => true], 'RUN']))
        ->toBe(['run', ['text' => 'run', 'whole_word' => false, 'case' => false, 'regex' => true]]);
});
