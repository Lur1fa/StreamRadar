<?php

namespace App\Services\Notifications;

use App\Rules\SafeWebhookUrl;
use App\Services\Http\UnsafeUrlException;
use App\Support\Redactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Why an alert could not be delivered, as its account sees it: the
 * destination's own answer, or the error with every URL cut down to its host
 * and every known secret removed.
 */
final class FailureReason
{
    public static function of(Throwable $e): string
    {
        return match (true) {
            $e instanceof NoMailServer => $e->getMessage(),
            $e instanceof DeliveryFailed => Redactor::message($e->getMessage()),
            $e instanceof UnsafeUrlException => 'The address is not allowed: '.$e->getMessage().($e->allowable ? ' '.SafeWebhookUrl::localNetworkHint() : ''),
            $e instanceof ConnectionException => 'Could not connect: '.self::clean($e->getMessage()),
            default => 'Sending failed: '.class_basename($e).': '.self::clean($e->getMessage()),
        };
    }

    /**
     * "cURL error 60: SSL certificate problem: … (see https://curl.se/…) for
     * https://ntfy.example.com/topic" becomes "cURL error 60: SSL certificate
     * problem: …".
     */
    private static function clean(string $message): string
    {
        $message = (string) preg_replace('/\s*\(see https?:\/\/[^)]*\)/i', '', $message);
        $message = (string) preg_replace('/\s+for https?:\/\/\S+\s*$/i', '', $message);
        $message = rtrim(Redactor::message($message), '. ');

        return Str::limit($message, 240, '…').'.';
    }
}
