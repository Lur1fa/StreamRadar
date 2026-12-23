<?php

namespace App\Http\Controllers;

use App\Models\BlacklistRule;
use App\Rules\TwitchChannel;
use App\Services\Radar\FilterChange;
use App\Services\Radar\KeptStreams;
use App\Services\TwitchUserLookup;
use App\Support\TitleMatch;
use App\Support\Twitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BlacklistController extends Controller
{
    /** Blacklist page tab of each rule type. */
    private const TABS = [
        BlacklistRule::CHANNEL => 'channels',
        BlacklistRule::KEYWORD => 'keywords',
        BlacklistRule::TAG => 'tags',
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Blacklist', [
            'channels' => BlacklistRule::ownedBy($user)->channels()->orderByDesc('created_at')->get(),
            'keywords' => BlacklistRule::ownedBy($user)->keywords()->orderByDesc('created_at')->get(),
            'tags' => BlacklistRule::ownedBy($user)->tags()->orderByDesc('created_at')->get(),
            'tab' => self::option($request, 'tab', array_values(self::TABS), 'channels'),
        ]);
    }

    public function store(Request $request, TwitchUserLookup $lookup, FilterChange $filters): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(BlacklistRule::TYPES)],
            'value' => ['required', 'string', 'max:255', Rule::when($request->input('type') === BlacklistRule::CHANNEL, [new TwitchChannel])],
            'whole_word' => ['sometimes', 'boolean'],
            'case' => ['sometimes', 'boolean'],
            'regex' => ['sometimes', 'boolean'],
        ]);

        $type = $validated['type'];
        $value = $type === BlacklistRule::CHANNEL ? Twitch::loginFrom($validated['value']) : $validated['value'];
        $extra = $type === BlacklistRule::KEYWORD && $request->hasAny(BlacklistRule::WORD_OPTIONS) ? self::wordOptions($request) : [];
        if (($extra['regex'] ?? false) && ! TitleMatch::validPattern($value)) {
            throw ValidationException::withMessages(['value' => 'This is not a valid regular expression.']);
        }

        $unknown = false;

        // Channels get their Twitch id and avatar when Twitch knows them.
        if ($type === BlacklistRule::CHANNEL) {
            $user = rescue(fn () => $lookup->find($value), false, report: false); // False: Twitch did not answer.
            $unknown = $user === null;
            if ($user) {
                $extra = ['twitch_user_id' => $user['id'], 'profile_image_url' => $user['profile_image_url']];
                $value = $user['login'];
            }
        }

        $owner = $request->user();

        $keyword = $type === BlacklistRule::KEYWORD && $extra !== [] ? BlacklistRule::ownedBy($owner)->keywords()->firstWhere('value', $value) : null;
        if ($keyword !== null && $keyword->only(BlacklistRule::WORD_OPTIONS) !== $extra) {
            // Unblocked and blocked again, so that streams the keyword no longer fits come back.
            $filters->apply($owner, function () use ($keyword, $extra) {
                $keyword->delete();
                $keyword->replicate()->fill($extra)->forceFill(['created_at' => $keyword->created_at])->save();
            });

            return back()->with('success', "Changed how \"{$value}\" is matched.");
        }

        $rule = BlacklistRule::updateOrCreateFor($owner, ['type' => $type, 'value' => $value], $extra);
        if ($rule->wasRecentlyCreated) {
            $request->session()->flash('undo', ['method' => 'delete', 'url' => route('blacklist.destroy', $rule, false)]);
        }

        KeptStreams::prune($owner);

        $flash = $unknown
            ? ['error' => "Twitch has no channel \"{$value}\". It is on your list anyway, but check the spelling."]
            : ['success' => "Blocked \"{$value}\"."];

        // From the blacklist page, go to the rule's tab; otherwise stay on the current page.
        if (str_contains($request->headers->get('referer', ''), '/blacklist')) {
            return redirect()->route('blacklist.index', ['tab' => self::TABS[$type]])->with($flash);
        }

        return back()->with($flash);
    }

    public function destroy(Request $request, BlacklistRule $blacklist, FilterChange $filters): RedirectResponse
    {
        $filters->apply($request->user(), fn () => $blacklist->delete());

        return back()
            ->with('success', "Unblocked \"{$blacklist->value}\".")
            ->with('undo', ['method' => 'post', 'url' => route('blacklist.store', [], false), 'data' => [...$blacklist->only('type', 'value'), ...array_filter($blacklist->only(BlacklistRule::WORD_OPTIONS))]]);
    }

    /** @return array<string, bool> */
    private static function wordOptions(Request $request): array
    {
        $regex = $request->boolean('regex');

        return ['whole_word' => ! $regex && $request->boolean('whole_word'), 'case' => $request->boolean('case'), 'regex' => $regex];
    }
}
