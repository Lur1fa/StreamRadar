<?php

namespace App\Http\Controllers;

use App\Models\TrackedChannel;
use App\Services\Blacklist;
use App\Services\Relay\ImageRelay;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Twitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ChannelController extends Controller
{
    public function show(Request $request, string $login, TwitchGqlService $twitch, ImageRelay $images): Response|RedirectResponse
    {
        abort_unless(preg_match(Twitch::LOGIN_PATTERN, $login) === 1, 404);

        if ($login !== strtolower($login)) {
            return redirect()->route('channel.show', ['login' => strtolower($login)], 301);
        }

        try {
            $channel = $twitch->getChannel($login);
        } catch (TwitchUnavailable) {
            abort(503);
        }

        abort_if($channel === null, 404);

        $channel['profile_image_url'] = $images->url($channel['profile_image_url']);

        return Inertia::render('Channel', [
            'channel' => $channel,
            'tracked' => TrackedChannel::ownedBy($request->user())
                ->where('user_login', $channel['login'])
                ->where('is_active', true)
                ->exists(),
            'blacklistRuleId' => Blacklist::for($request->user())->channelRule($channel['login'])?->id,
            'twitchUrl' => Twitch::channelUrl($channel['login']),
        ]);
    }

    public function search(Request $request): RedirectResponse
    {
        $login = trim((string) $request->query('login', ''));

        if (preg_match(Twitch::LOGIN_PATTERN, $login) !== 1) {
            return back()->withErrors(['login' => 'Not a Twitch channel name.']);
        }

        return redirect()->route('channel.show', ['login' => strtolower($login)]);
    }
}
