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

test('empty sqlite env values fall back to the defaults', function () {
    $names = ['DB_BUSY_TIMEOUT', 'DB_JOURNAL_MODE', 'DB_SYNCHRONOUS', 'DB_TRANSACTION_MODE'];
    $previous = [];
    foreach ($names as $name) {
        $previous[$name] = getenv($name);
        putenv("$name=");
        $_ENV[$name] = $_SERVER[$name] = '';
    }

    try {
        $config = require config_path('database.php');
    } finally {
        foreach ($names as $name) {
            $previous[$name] === false ? putenv($name) : putenv("$name={$previous[$name]}");
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    $sqlite = $config['connections']['sqlite'];

    expect($sqlite['journal_mode'])->toBe('WAL')
        ->and((int) $sqlite['busy_timeout'])->toBe(5000)
        ->and($sqlite['synchronous'])->toBe('NORMAL')
        ->and($sqlite['transaction_mode'])->toBe('IMMEDIATE');
});
