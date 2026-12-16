<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks the browser to the StreamRadar origin. Skipped while the Vite dev
 * server runs, because it serves assets and HMR from another origin.
 */
class ContentSecurityPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        return $this->apply($request, $next($request));
    }

    /**
     * Also called for error pages: a request that matches no route never
     * reaches the web middleware, so the exception handler applies it too.
     */
    public function apply(Request $request, Response $response): Response
    {
        if (Vite::isRunningHot()) {
            return $response;
        }

        $nonce = Vite::cspNonce();
        $host = $request->getHttpHost();

        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'unsafe-inline'",
            'img-src \'self\' data: blob:',
            "media-src 'self' blob: data:",
            "connect-src 'self' ws://{$host} wss://{$host}",
            "font-src 'self'",
            "worker-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]));

        return $response;
    }
}
