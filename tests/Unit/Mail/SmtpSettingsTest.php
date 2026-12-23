<?php

use App\Models\Setting;
use App\Services\Mail\SmtpSettings;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

test('the encryption setting decides how the mail server is reached', function (?string $encryption, string $port, bool $fromTheStart, bool $required) {
    Setting::set('smtp_host', 'mail.example.com');
    Setting::set('smtp_port', $port);
    Setting::set('smtp_encryption', $encryption);
    SmtpSettings::apply();
    Mail::purge('smtp');

    $transport = Mail::mailer('smtp')->getSymfonyTransport();
    $stream = $transport->getStream();

    expect($transport)->toBeInstanceOf(EsmtpTransport::class)
        ->and($stream)->toBeInstanceOf(SocketStream::class)
        ->and($stream->isTLS())->toBe($fromTheStart)
        ->and($transport->isTlsRequired())->toBe($required)
        ->and($transport->isAutoTls())->toBeTrue();
})->with([
    'STARTTLS' => ['tls', '587', false, true],
    'STARTTLS, as older settings call it' => ['starttls', '587', false, true],
    'TLS on another port' => ['ssl', '2465', true, true],
    'STARTTLS chosen for the TLS port' => ['tls', '465', true, true],
    'nothing chosen' => [null, '587', false, false],
    'nothing chosen for the TLS port' => ['', '465', true, false],
]);
