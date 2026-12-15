<?php

namespace App\Http\Controllers;

use App\Services\Relay\ImageRelay;
use App\Services\Relay\RelaySigner;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/** Local-development stand-in for the nginx /relay/ locations. */
class RelayController extends Controller
{
    public function image(string $sig, string $host, string $path, ImageRelay $images, RelaySigner $signer): Response
    {
        if (! in_array($host, config('relay.image_hosts'), true)
            || ! $signer->verify($images->signingKey("{$host}/{$path}"), $sig)) {
            abort(403);
        }

        $upstream = Http::withHeaders(['User-Agent' => config('relay.user_agent')])
            ->timeout(10)
            ->get("https://{$host}/{$path}");

        if (! $upstream->successful()) {
            return response('', $upstream->status());
        }

        return response($upstream->body(), 200, [
            'Content-Type' => $upstream->header('Content-Type'),
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
