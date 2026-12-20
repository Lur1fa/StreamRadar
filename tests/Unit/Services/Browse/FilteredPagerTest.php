<?php

use App\Services\Browse\FilteredPager;
use App\Services\Browse\SlicedPage;

function fakeUpstream(array $pages, int &$calls, array &$cursors = []): Closure
{
    return function (?string $cursor) use ($pages, &$calls, &$cursors) {
        $cursors[] = $cursor;
        $calls++;
        $i = $cursor === null ? 0 : (int) $cursor;
        $next = $i + 1 < count($pages) ? (string) ($i + 1) : null;

        return ['items' => $pages[$i], 'cursor' => $next];
    };
}

function ids(int $from, int $count): array
{
    return array_map(fn ($n) => ['id' => $n], range($from, $from + $count - 1));
}

test('fills a page across several upstream pages', function () {
    $calls = 0;
    $pages = [ids(1, 20), ids(21, 20), ids(41, 20)];
    $keep = fn ($s) => $s['id'] % 2 === 0;

    $result = app(FilteredPager::class)->page(fakeUpstream($pages, $calls), $keep, null, 30);

    expect($calls)->toBe(3)
        ->and($result['items'])->toHaveCount(30)
        ->and($result['cursor'])->toBeNull();
});

test('never drops fetched items', function () {
    $calls = 0;
    $pages = [ids(1, 30), ids(31, 30)];

    $result = app(FilteredPager::class)->page(fakeUpstream($pages, $calls), fn () => true, null, 30);

    expect($result['items'])->toHaveCount(30)->and($calls)->toBe(1)->and($result['cursor'])->toBe('1');

    $calls = 0;
    $result = app(FilteredPager::class)->page(fakeUpstream([ids(1, 40), ids(41, 5)], $calls), fn () => true, null, 30);
    expect($result['items'])->toHaveCount(40)->and($calls)->toBe(1);
});

test('stops when upstream is exhausted', function () {
    $calls = 0;
    $result = app(FilteredPager::class)->page(fakeUpstream([ids(1, 5), ids(6, 5)], $calls), fn () => true, null, 30);

    expect($calls)->toBe(2)->and($result['items'])->toHaveCount(10)->and($result['cursor'])->toBeNull();
});

test('stops after five requests and reports more available', function () {
    $calls = 0;
    $pages = array_fill(0, 10, ids(1, 5));

    $result = app(FilteredPager::class)->page(fakeUpstream($pages, $calls), fn () => false, null, 30);

    expect($calls)->toBe(5)->and($result['items'])->toBe([])->and($result['cursor'])->toBe('5');
});

test('starts from the given cursor', function () {
    $calls = 0;
    $cursors = [];
    $pages = [ids(1, 5), ids(6, 5), ids(11, 5)];

    $result = app(FilteredPager::class)->page(fakeUpstream($pages, $calls, $cursors), fn () => true, '1', 30);

    expect($cursors)->toBe(['1', '2'])->and($result['items'][0]['id'])->toBe(6)->and($result['items'])->toHaveCount(10);
});

test('rejects non positive size or max requests', function () {
    $f = fn () => ['items' => [], 'cursor' => null];
    expect(fn () => app(FilteredPager::class)->page($f, fn () => true, null, 0))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(FilteredPager::class)->page($f, fn () => true, null, 30, 0))->toThrow(InvalidArgumentException::class);
});

test('an id returned on two upstream pages comes back once', function () {
    $calls = 0;
    $pages = [[['id' => 1], ['id' => 2]], [['id' => 2], ['id' => 3], ['title' => 'no id'], ['title' => 'no id']]];

    $result = app(FilteredPager::class)->page(fakeUpstream($pages, $calls), fn () => true, null, 30);

    expect($result['items'])->toHaveCount(5)
        ->and(array_column($result['items'], 'id'))->toBe([1, 2, 3])
        ->and($calls)->toBe(2);
});

test('heavy blacklist ends cleanly', function () {
    $all = ids(1, 100);
    $fetches = 0;
    $fetch = function (?string $cursor) use ($all, &$fetches) {
        $fetches++;

        return SlicedPage::slice($all, $cursor, 30);
    };

    $result = app(FilteredPager::class)->page($fetch, fn ($s) => $s['id'] % 20 === 0, null, 30);

    expect($result['items'])->toHaveCount(5)
        ->and($result['cursor'])->toBeNull()
        ->and($fetches)->toBeLessThanOrEqual(4);
});
