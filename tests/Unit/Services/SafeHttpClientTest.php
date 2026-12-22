<?php

use App\Services\Http\OutboundUrlGuard;
use App\Services\Http\SafeHttpClient;
use Illuminate\Http\Client\ConnectionException;
use Symfony\Component\Process\Process;

/*
 * Http::fake() never reaches cURL, so the notification tests cannot see the
 * transport options. These tests go through the real HTTP client.
 */

test('a real request is accepted by the HTTP client and reaches the network', function () {
    // Guzzle 8 rejects raw cURL options outside its allow-list before sending
    // anything (InvalidArgumentException), which broke every notification.
    $client = new SafeHttpClient(new OutboundUrlGuard(fn () => [], ['127.0.0.1']));

    try {
        $client->post('http://127.0.0.1:9/', 'ping');
    } catch (ConnectionException) {
        // Nothing listens there: the request got as far as connecting.
    }

    expect(true)->toBeTrue();
});

test('requests are pinned to the vetted address', function () {
    $guard = new OutboundUrlGuard(fn () => ['93.184.216.34']);
    $options = (new SafeHttpClient($guard))->pendingRequest($guard->validate('https://hooks.example.com/in'))->getOptions();

    expect($options['curl'][CURLOPT_RESOLVE])->toBe(['hooks.example.com:443:93.184.216.34'])
        ->and($options['protocols'])->toBe(['http', 'https'])
        ->and($options['allow_redirects'])->toBeFalse();
});

/** Run a one-request HTTP server that sends $bytes without a Content-Length; returns its process and URL. */
function serveWithoutLength(int $bytes, bool $gzip = false): array
{
    $code = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $client = stream_socket_accept($server, 10);
        fread($client, 8192);
        if ($argv[2]) {
            fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Encoding: gzip\r\n\r\n".gzencode(str_repeat('x', (int) $argv[1])));
            exit;
        }
        fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n");
        for ($left = (int) $argv[1]; $left > 0 && @fwrite($client, str_repeat('x', min($left, 1024))); $left -= 1024);
        PHP;
    $process = new Process([PHP_BINARY, '-r', $code, '--', (string) $bytes, $gzip ? '1' : '0']);
    $process->start();
    $process->waitUntil(fn ($type, $output) => str_contains($output, "\n"));

    return [$process, 'http://'.trim($process->getOutput()).'/'];
}

test('a response without a length is cut off at the size limit', function (int $bytes, bool $accepted) {
    config(['security.webhook.max_response_bytes' => 65536]);
    [$process, $url] = serveWithoutLength($bytes);
    $client = new SafeHttpClient(new OutboundUrlGuard(fn () => [], ['127.0.0.1']));

    try {
        $length = strlen($client->post($url, 'ping')->body());
    } catch (Throwable $e) {
        $length = null;
    } finally {
        $process->stop(0);
    }

    expect($length)->toBe($accepted ? $bytes : null);
    if (! $accepted) {
        expect($e->getMessage())->toContain('exceeds the allowed size');
    }
})->with([
    'within the limit' => [65536, true],
    'over the limit' => [8 * 1024 * 1024, false],
]);

test('a compressed response is not unpacked past the size limit', function () {
    config(['security.webhook.max_response_bytes' => 65536]);
    [$process, $url] = serveWithoutLength(8 * 1024 * 1024, gzip: true);
    $client = new SafeHttpClient(new OutboundUrlGuard(fn () => [], ['127.0.0.1']));

    $length = strlen($client->post($url, 'ping')->body());
    $process->stop(0);

    expect($length)->toBeLessThanOrEqual(65536);
});
