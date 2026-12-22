<?php

namespace App\Support;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** The app's own error page, with its header and a way on, in place of the framework's bare one. */
final class ErrorPage
{
    private const STATUSES = [403, 404, 500, 503];

    /** Null when the framework's own answer is right: for data, images and forms, and for the debug page. */
    public static function for(Request $request, Response $response): ?Response
    {
        $status = $response->getStatusCode();
        $isPage = $request->isMethod('GET') && ! $request->expectsJson()
            && ($request->header('X-Inertia') || str_contains((string) $request->header('Accept'), 'text/html'));

        if (! $isPage || ! in_array($status, self::STATUSES, true) || ($status === 500 && config('app.debug'))) {
            return null;
        }

        try {
            return Inertia::render('Error', ['status' => $status])->toResponse($request)->setStatusCode($status);
        } catch (Throwable) {
            return null; // Whatever broke the page breaks this one too, such as the database.
        }
    }
}
