<?php

use App\Services\Browse\SlicedPage;

function sliceItems(int $n): array
{
    return array_map(fn ($i) => ['id' => $i], range(0, $n - 1));
}

test('the first slice has a cursor of the next offset', function () {
    $page = SlicedPage::slice(sliceItems(100), null);

    expect($page['items'])->toHaveCount(30)
        ->and($page['items'][0]['id'])->toBe(0)
        ->and($page['cursor'])->toBe('30');
});

test('a middle slice continues from the offset', function () {
    $page = SlicedPage::slice(sliceItems(100), '30');

    expect($page['items'][0]['id'])->toBe(30)
        ->and($page['items'])->toHaveCount(30)
        ->and($page['cursor'])->toBe('60');
});

test('the last partial slice has no cursor', function () {
    $page = SlicedPage::slice(sliceItems(100), '90');

    expect($page['items'])->toHaveCount(10)->and($page['cursor'])->toBeNull();
});

test('exact boundary has no next cursor', function () {
    $page = SlicedPage::slice(sliceItems(60), '30');

    expect($page['items'])->toHaveCount(30)
        ->and($page['items'][29]['id'])->toBe(59)
        ->and($page['cursor'])->toBeNull();
});

test('a non-offset cursor ends the list', function () {
    expect(SlicedPage::slice(sliceItems(100), 'eyJzIjozMCwiZCI6ZmFsc2UsInQiOnRydWV9'))->toBe(['items' => [], 'cursor' => null]);
});

test('a cursor at or beyond the count ends the list', function (string $cursor) {
    expect(SlicedPage::slice(sliceItems(60), $cursor))->toBe(['items' => [], 'cursor' => null]);
})->with(['60', '90', '999']);

test('a negative or leading-zero cursor ends the list', function (string $cursor) {
    expect(SlicedPage::slice(sliceItems(60), $cursor))->toBe(['items' => [], 'cursor' => null]);
})->with(['-30', '030', '00', '1000', '', ' 30', '30.5', "30\n"]);

test('an empty list gives an empty page and no cursor', function () {
    expect(SlicedPage::slice([], null))->toBe(['items' => [], 'cursor' => null]);
});

test('a custom size slices by that size', function () {
    $page = SlicedPage::slice(sliceItems(25), null, 10);

    expect($page['items'])->toHaveCount(10)->and($page['cursor'])->toBe('10');
});
