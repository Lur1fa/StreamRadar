<?php

use App\Http\Middleware\ContentSecurityPolicy;
use App\Http\Middleware\EndStaleSessions;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\UseConfiguredOrigin;
use App\Support\ErrorPage;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth']])
    ->withMiddleware(function (Middleware $middleware): void {
        // An https:// APP_URL is authoritative for every URL the app builds.
        $middleware->prepend(UseConfiguredOrigin::class);

        $middleware->web(append: [
            EndStaleSessions::class,
            HandleInertiaRequests::class,
            ContentSecurityPolicy::class,
        ]);

        // Spaces and line breaks around the text of a notification template
        // are part of the message.
        $middleware->trimStrings(except: ['notification_template.*']);

        // Invalidate every other session of a user when their password changes.
        $middleware->authenticateSessions();

        // nginx compares the raw value of the relay cookie.
        $middleware->encryptCookies(except: ['sr_relay']);

        $middleware->redirectGuestsTo(fn (Request $request) => route('login'));
        $middleware->redirectUsersTo('/');

        // Only trust X-Forwarded-* headers from explicitly configured proxies.
        // Needed for the real client IP (login throttling, logs) behind a proxy.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Inertia form submissions that hit an authorization failure get a
        // readable flash message instead of a bare error page.
        $exceptions->respond(function ($response, Throwable $e, Request $request) {
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403 && $request->header('X-Inertia') && ! $request->isMethod('GET')) {
                return back()->with('error', 'You do not have permission to perform this action.');
            }

            // A rate-limited page visit goes back with a message instead of Inertia's raw error modal.
            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 429 && $request->header('X-Inertia')) {
                // A form submission (say Sync now from a category's Filters) goes back to its page.
                // A page visit going back to itself, or to another throttled page, would only hit the limiter again.
                $loops = false;
                if ($request->isMethod('GET')) {
                    $previous = url()->previous();
                    $route = null;
                    try {
                        $route = app('router')->getRoutes()->match(Request::create($previous));
                    } catch (Throwable) {
                    }
                    $loops = $previous === $request->fullUrl()
                        || in_array('throttle:browse', $route?->gatherMiddleware() ?? [], true);
                }
                // Followed categories are read from the database, so that page has no limiter.
                $redirect = $loops ? redirect()->route('following.categories') : back();

                return app(ContentSecurityPolicy::class)->apply($request, $redirect->with('error', 'Too many requests, try again in a minute.'));
            }

            // A maintenance page never passes through the web middleware.
            return app(ContentSecurityPolicy::class)->apply($request, ErrorPage::for($request, $response) ?? $response);
        });
    })->create();
