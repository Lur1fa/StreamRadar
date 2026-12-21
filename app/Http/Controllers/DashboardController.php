<?php

namespace App\Http\Controllers;

use App\Models\Stream;
use App\Services\Radar\KeptStreams;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $filters = $request->only(['lang', 'min_viewers', 'hide_mature', 'search', 'sort']);
        $streams = KeptStreams::query($user, $filters)->get();

        // Available languages for filter
        $languages = Stream::ownedBy($user)->whereNotNull('language')
            ->select('language')
            ->distinct()
            ->pluck('language')
            ->sort()
            ->values();

        return Inertia::render('Dashboard', [
            'streams' => $streams,
            'trackedLogins' => KeptStreams::followedLogins($user),
            'languages' => $languages,
            'filters' => [
                'sort' => (string) $request->string('sort', 'viewers_desc'),
                'search' => $request->input('search'),
                'lang' => $request->input('lang'),
                'min_viewers' => $request->input('min_viewers'),
                'hide_mature' => $request->input('hide_mature'),
            ],
        ]);
    }
}
