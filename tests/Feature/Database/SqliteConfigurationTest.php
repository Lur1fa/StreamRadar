<?php

use Illuminate\Support\Facades\DB;

test('the sqlite connection is configured for concurrent use', function () {
    $config = config('database.connections.sqlite');

    expect($config['journal_mode'])->toBe('WAL')
        ->and((int) $config['busy_timeout'])->toBe(5000)
        ->and($config['synchronous'])->toBe('NORMAL')
        ->and($config['transaction_mode'])->toBe('IMMEDIATE');
});

test('the pragmas are in effect on a file based sqlite connection', function () {
    // :memory: databases cannot use WAL, so use a temporary file.
    $file = tempnam(sys_get_temp_dir(), 'sr-sqlite-');

    try {
        config(['database.connections.sqlite_file' => array_merge(config('database.connections.sqlite'), [
            'database' => $file,
            'url' => null,
        ])]);
        DB::purge('sqlite_file');
        $connection = DB::connection('sqlite_file');

        expect($connection->selectOne('pragma journal_mode')->journal_mode)->toBe('wal')
            ->and($connection->selectOne('pragma busy_timeout')->timeout)->toBe(5000)
            ->and($connection->selectOne('pragma synchronous')->synchronous)->toBe(1); // NORMAL
    } finally {
        DB::purge('sqlite_file');
        foreach ([$file, $file.'-wal', $file.'-shm'] as $path) {
            @unlink($path);
        }
    }
});
