<?php

namespace App\Http\Controllers;

use App\Http\Requests\NotificationDestinationRequest;
use App\Models\NotificationDestination;
use App\Rules\SafeWebhookUrl;
use App\Services\AlertService;
use App\Services\Http\UnsafeUrlException;
use App\Services\Notifications\DeliveryFailed;
use App\Services\Notifications\DestinationType;
use App\Services\Notifications\NoMailServer;
use App\Services\Notifications\SampleAlerts;
use App\Support\Redactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The signed-in account's alert destinations (Settings → Notifications).
 * Route model binding only resolves the account's own destinations, so
 * another account's destination is a 404.
 */
class NotificationDestinationController extends Controller
{
    public function store(NotificationDestinationRequest $request): RedirectResponse
    {
        NotificationDestination::createFor($request->user(), $request->destinationAttributes());

        return back()->with('success', 'Destination saved.');
    }

    public function update(NotificationDestinationRequest $request, NotificationDestination $destination): RedirectResponse
    {
        $destination->fill($request->destinationAttributes())->save();

        return back()->with('success', 'Destination saved.');
    }

    public function destroy(NotificationDestination $destination): RedirectResponse
    {
        $destination->delete();

        return back()->with('success', 'Destination deleted.');
    }

    /**
     * Send made-up alerts through the same code real alerts use. The answer
     * says why it failed without revealing the URL or credentials; details
     * go to the log, scrubbed.
     */
    public function test(Request $request, NotificationDestination $destination, AlertService $alerts, SampleAlerts $samples): JsonResponse
    {
        if (! $destination->isComplete()) {
            return response()->json(['success' => false, 'message' => 'This destination is not complete yet. Edit it and fill in the missing fields.']);
        }

        try {
            $alerts->deliver($destination, $samples->make($destination->type === DestinationType::Email ? 2 : 1));

            return response()->json(['success' => true, 'message' => 'Test sent.']);
        } catch (Throwable $e) {
            Log::warning('Destination test failed', [
                'destination' => $destination->id,
                'type' => $destination->type->value,
                'exception' => $e::class,
                'error' => Redactor::message($e->getMessage()),
                'at' => $e->getFile().':'.$e->getLine(),
            ]);

            return response()->json(['success' => false, 'message' => $this->failureMessage($request, $destination, $e)]);
        }
    }

    private function failureMessage(Request $request, NotificationDestination $destination, Throwable $e): string
    {
        if ($e instanceof NoMailServer) {
            return $e->getMessage().($request->user()->isAdmin() ? ' Set it up under Mail Server.' : ' Ask an administrator to set it up.');
        }

        $status = $e instanceof DeliveryFailed ? $e->status : null;
        $refused = in_array($status, [401, 403], true);

        // The account sees why: its own server's answer, or the error with
        // every URL cut down to its host and every known secret removed.
        $reason = match (true) {
            $e instanceof DeliveryFailed => Redactor::message($e->getMessage()),
            $e instanceof UnsafeUrlException => 'The address is not allowed: '.$e->getMessage().($e->allowable ? ' '.SafeWebhookUrl::localNetworkHint() : ''),
            $e instanceof ConnectionException => 'Could not connect: '.self::cleanError($e->getMessage()),
            default => 'Sending failed: '.class_basename($e).': '.self::cleanError($e->getMessage()),
        };

        $check = match ($destination->type) {
            DestinationType::Ntfy => $refused ? 'Check the access token, or the user name and password.' : 'Check the server URL and topic.',
            DestinationType::Webhook => $refused ? 'Check the authentication, headers and query parameters.' : 'Check the URL and method.',
            DestinationType::Email => $request->user()->isAdmin()
                ? 'Check the addresses and the mail server under Mail Server.'
                : 'Check the addresses, or ask an administrator to check the mail server.',
            DestinationType::Telegram => 'Check the bot token and chat ID.',
            DestinationType::Discord => 'Check the webhook URL.',
        };

        return $e instanceof UnsafeUrlException ? $reason : "{$reason} {$check}";
    }

    /**
     * "cURL error 60: SSL certificate problem: … (see https://curl.se/…) for
     * https://ntfy.example.com/topic" becomes "cURL error 60: SSL certificate
     * problem: …".
     */
    private static function cleanError(string $message): string
    {
        $message = (string) preg_replace('/\s*\(see https?:\/\/[^)]*\)/i', '', $message);
        $message = (string) preg_replace('/\s+for https?:\/\/\S+\s*$/i', '', $message);
        $message = rtrim(Redactor::message($message), '. ');

        return Str::limit($message, 240, '…').'.';
    }
}
