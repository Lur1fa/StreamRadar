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

/**
 * The sqlite settings as config/database.php returns them with these
 * environment variables set, and the previous environment restored after.
 *
 * @param  array<string, string>  $values
 */
function sqliteConfigWithEnv(array $values): array
{
    $previous = [];
    foreach ($values as $name => $value) {
        $previous[$name] = [
            'getenv' => getenv($name),
            'env' => array_key_exists($name, $_ENV) ? [$_ENV[$name]] : null,
            'server' => array_key_exists($name, $_SERVER) ? [$_SERVER[$name]] : null,
        ];
        putenv("$name=$value");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    try {
        return (require config_path('database.php'))['connections']['sqlite'];
    } finally {
        foreach ($previous as $name => $was) {
            $was['getenv'] === false ? putenv($name) : putenv("$name={$was['getenv']}");
            foreach (['env' => &$_ENV, 'server' => &$_SERVER] as $key => &$superglobal) {
                $was[$key] === null ? $superglobal = array_diff_key($superglobal, [$name => 1]) : $superglobal[$name] = $was[$key][0];
            }
            unset($superglobal);
        }
    }
}

test('empty sqlite env values fall back to the defaults', function () {
    $sqlite = sqliteConfigWithEnv([
        'DB_BUSY_TIMEOUT' => '',
        'DB_JOURNAL_MODE' => '',
        'DB_SYNCHRONOUS' => '',
        'DB_TRANSACTION_MODE' => '',
    ]);

    expect($sqlite['journal_mode'])->toBe('WAL')
        ->and((int) $sqlite['busy_timeout'])->toBe(5000)
        ->and($sqlite['synchronous'])->toBe('NORMAL')
        ->and($sqlite['transaction_mode'])->toBe('IMMEDIATE');
});

test('a sqlite env value of 0 is kept, not replaced by the default', function () {
    $sqlite = sqliteConfigWithEnv(['DB_BUSY_TIMEOUT' => '0', 'DB_SYNCHRONOUS' => '0']);

    expect((int) $sqlite['busy_timeout'])->toBe(0)
        ->and((string) $sqlite['synchronous'])->toBe('0');
});

test('the test environment is restored after reading the config', function () {
    $_ENV['DB_BUSY_TIMEOUT'] = $_SERVER['DB_BUSY_TIMEOUT'] = '123';
    putenv('DB_BUSY_TIMEOUT=123');

    try {
        sqliteConfigWithEnv(['DB_BUSY_TIMEOUT' => '0']);

        expect($_ENV['DB_BUSY_TIMEOUT'])->toBe('123')
            ->and($_SERVER['DB_BUSY_TIMEOUT'])->toBe('123')
            ->and(getenv('DB_BUSY_TIMEOUT'))->toBe('123');
    } finally {
        putenv('DB_BUSY_TIMEOUT');
        unset($_ENV['DB_BUSY_TIMEOUT'], $_SERVER['DB_BUSY_TIMEOUT']);
    }
});
