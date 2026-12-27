<?php

use App\Services\Chat\WebSocketConnector;
use React\EventLoop\StreamSelectLoop;

test('host names are looked up at DNS_RESOLVER', function () {
    $dns = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    config(['relay.dns_resolver' => stream_socket_get_name($dns, false)]);

    $loop = new StreamSelectLoop;
    $asked = '';
    $loop->addReadStream($dns, function ($dns) use ($loop, &$asked) {
        $asked = stream_socket_recvfrom($dns, 512);
        $loop->stop();
    });
    $loop->addTimer(5, fn () => $loop->stop());

    WebSocketConnector::make($loop)('wss://chat.example.test');
    $loop->run();

    // A DNS query spells names as length-prefixed labels.
    expect($asked)->toContain("\x04chat\x07example\x04test");
});

test('no WebSocket goes around the DNS_RESOLVER setting', function () {
    $direct = array_filter(
        [...glob(app_path('Services/Chat/*.php')), app_path('Console/Commands/ChatRelayCommand.php')],
        fn (string $file) => str_contains(file_get_contents($file), 'use Ratchet\Client\Connector;'),
    );

    expect(array_map('basename', array_values($direct)))->toBe(['WebSocketConnector.php']);
});
