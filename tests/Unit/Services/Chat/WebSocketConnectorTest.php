<?php

use App\Services\Chat\WebSocketConnector;
use React\EventLoop\StreamSelectLoop;

test('host names are looked up at DNS_RESOLVER, again after each failure', function () {
    $dns = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    config(['relay.dns_resolver' => stream_socket_get_name($dns, false)]);

    $loop = new StreamSelectLoop;
    $asked = [];
    $loop->addReadStream($dns, function ($dns) use (&$asked) {
        $query = stream_socket_recvfrom($dns, 512, 0, $client);
        $asked[] = $query;
        // The same query, marked as an answer with SERVFAIL.
        stream_socket_sendto($dns, substr($query, 0, 2)."\x81\x82".substr($query, 4), 0, $client);
    });
    $loop->addTimer(5, fn () => $loop->stop());

    $connect = WebSocketConnector::make($loop);
    $perAttempt = [];
    $attempt = function () use ($connect, $loop, &$asked, &$perAttempt, &$attempt) {
        $connect('wss://chat.example.test')->then(null, function () use ($loop, &$asked, &$perAttempt, &$attempt) {
            $perAttempt[] = count($asked);
            count($perAttempt) === 1 ? $attempt() : $loop->stop();
        });
    };
    $attempt();
    $loop->run();

    // A DNS query spells names as length-prefixed labels.
    expect($asked[0])->toContain("\x04chat\x07example\x04test")
        ->and($perAttempt)->toHaveCount(2)
        ->and($perAttempt[1])->toBeGreaterThan($perAttempt[0]);
});

test('the log gets the reason of a failure in one line', function () {
    expect(WebSocketConnector::reason(new DomainException("HTTP/1.1 403 Forbidden\r\nServer: x\r\n\r\n<html>")))->toBe('HTTP/1.1 403 Forbidden')
        ->and(WebSocketConnector::reason(new RuntimeException))->toBe('RuntimeException');
});

test('no WebSocket goes around the DNS_RESOLVER setting', function () {
    $direct = array_filter(
        [...glob(app_path('Services/Chat/*.php')), app_path('Console/Commands/ChatRelayCommand.php')],
        fn (string $file) => preg_match('/Ratchet\\\\Client\\\\connect(or)?\b/i', file_get_contents($file)) === 1,
    );

    expect(array_map('basename', array_values($direct)))->toBe(['WebSocketConnector.php']);
});
