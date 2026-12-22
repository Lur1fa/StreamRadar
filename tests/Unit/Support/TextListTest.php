<?php

use App\Rules\TextList;
use Illuminate\Support\Facades\Validator;

test('a filter list holds texts of at most 100 characters', function (mixed $list, bool $valid) {
    expect(Validator::make(['keywords' => $list], ['keywords' => [new TextList]])->passes())->toBe($valid);
})->with([
    'texts' => [['speedrun', 'any%'], true],
    'empty' => [[], true],
    'JSON, as the settings form sends it' => ['["speedrun"]', true],
    'something else in the list' => [[['a' => 1]], false],
    'the same in JSON' => ['[{"a":1}]', false],
    'a text that is too long' => [[str_repeat('a', 101)], false],
    'too many' => [array_map(strval(...), range(1, 201)), false],
    'not a list' => [['a' => 'b'], false],
    'not JSON' => ['speedrun', false],
]);
