<?php

namespace App\Http\Controllers;

use App\Services\Relay\ImageRelay;
use App\Services\Relay\RelaySigner;
use App\Services\Relay\VideoRelay;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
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

    /** Same checks as the nginx /relay/v/ location: signature (with the session cookie), then expiry. */
    public function video(Request $request, string $sig, string $expires, string $host, string $path, VideoRelay $videos): Response
    {
        $token = $request->cookies->get(config('relay.cookie'));
        // The raw query, as nginx's $args: Symfony's getQueryString() normalises it.
        $query = (string) $request->server->get('QUERY_STRING', '');
        $hostPathQuery = "{$host}/{$path}".($query !== '' ? "?{$query}" : '');

        if (! is_string($token) || $token === '' || ! $videos->verify($sig, (int) $expires, $hostPathQuery, $token)) {
            abort(403);
        }
        if ((int) $expires < now()->timestamp) {
            abort(410);
        }

        try {
            $upstream = Http::withHeaders(['User-Agent' => config('relay.user_agent')] + $this->rangeHeaders($request))
                ->withoutRedirecting()
                ->withOptions(['stream' => true])
                ->connectTimeout(3)
                ->timeout(15)
                ->get("https://{$hostPathQuery}");
        } catch (ConnectionException) {
            return response('', 502);
        }

        if ($upstream->clientError() || $upstream->serverError()) {
            return response('', $upstream->status());
        }
        if (! $upstream->successful()) {
            return response('', 502);
        }

        $body = $upstream->toPsrResponse()->getBody();

        $headers = [
            'Content-Type' => $upstream->header('Content-Type') ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=60',
        ];
        foreach (['Content-Range', 'Accept-Ranges', 'Content-Length'] as $name) {
            if ($upstream->hasHeader($name)) {
                $headers[$name] = $upstream->header($name);
            }
        }

        return response()->stream(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(65536);
                flush();
            }
        }, $upstream->status() === 206 ? 206 : 200, $headers);
    }

    /** Only Range and If-Range go upstream, like the nginx location. */
    private function rangeHeaders(Request $request): array
    {
        return array_filter([
            'Range' => $request->headers->get('Range'),
            'If-Range' => $request->headers->get('If-Range'),
        ]);
    }
}
