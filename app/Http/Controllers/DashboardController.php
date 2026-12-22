<?php

namespace App\Http\Controllers;

use App\Models\Stream;
use App\Models\UserSetting;
use App\Services\Radar\KeptStreams;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $filters = KeptStreams::filtersFrom($request);
        $streams = KeptStreams::query($user, $filters)->get()->map->toLiveStream();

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
            'filters' => $filters,
            'defaultLanguages' => UserSetting::defaultFilters($user)['languages'],
        ]);
    }
}
