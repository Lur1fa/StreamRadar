<?php

namespace App\Http\Controllers;

use App\Models\AlertPreset;
use App\Models\AlertRule;
use App\Models\Category;
use App\Models\NotificationDestination;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Rules\TwitchLanguage;
use App\Services\AlertRuleInput;
use App\Services\AlertService;
use App\Services\AlertTemplateRenderer;
use App\Services\AlertTemplateValidator;
use App\Services\Mail\SmtpSettings;
use App\Services\Notifications\DestinationType;
use App\Services\Notifications\SampleAlerts;
use App\Services\Twitch\TwitchUnavailable;
use App\Services\TwitchUserLookup;
use App\Support\Twitch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AlertController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $alertRules = AlertRule::ownedBy($user)
            ->with('category', 'latestTracking')
            ->withCount('silenced')
            ->orderByDesc('created_at')
            ->get();

        $categories = Category::ownedBy($user)->orderBy('name')->get(['id', 'name', 'tags']);

        // Types the account can deliver to: an enabled, complete destination
        // (e-mail also needs the installation's mail server).
        $readyTypes = NotificationDestination::ownedBy($user)->where('enabled', true)->get()
            ->filter(fn (NotificationDestination $d) => $d->isComplete())
            ->map(fn (NotificationDestination $d) => $d->type)
            ->reject(fn (DestinationType $type) => $type === DestinationType::Email && ! SmtpSettings::configured())
            ->map(fn (DestinationType $type) => $type->value)
            ->unique()->values();

        return Inertia::render('Alerts', [
            'tab' => self::option($request, 'tab', ['rules', 'presets'], 'rules'),
            'alertRules' => $alertRules,
            'alertPresets' => AlertPreset::ownedBy($user)->orderBy('name')->get(['id', 'name', 'parts']),
            'categories' => $categories,
            'readyTypes' => $readyTypes,
            'destinationTypes' => DestinationType::forBrowser(),
            ...self::templateProps(),
        ]);
    }

    /**
     * What the notification editor needs: every template field with its
     * label, description and the value it has for a sample stream, and the
     * built-in message as blocks.
     *
     * @return array{templateFields: array<string, array{label: string, description: string, sample: string}>, templateDefaultMessage: array}
     */
    private static function templateProps(): array
    {
        $sample = SampleAlerts::preview();
        $values = app(AlertTemplateRenderer::class)->values($sample['stream'], ['rules' => [$sample['rule']->name]]);

        $fields = [];
        foreach (AlertTemplateValidator::fields() as $field => $info) {
            $fields[$field] = [...$info, 'sample' => $values[$field] ?? ''];
        }

        return [
            'templateFields' => $fields,
            'templateDefaultMessage' => AlertTemplateValidator::DEFAULT_MESSAGE,
        ];
    }

    public function store(Request $request, AlertService $alertService, TwitchUserLookup $lookup): RedirectResponse
    {
        $validated = $this->prepare($request, $request->validate($this->rules($request, creating: true)), $lookup);
        $validated['match_mode'] = 'always';

        $rule = AlertRule::createFor($request->user(), $validated);

        // Seed tracking for existing streams so they don't spam on next sync
        $alertService->seedTrackingForRule($rule);

        return back()->with('success', 'Alert rule saved.');
    }

    public function update(Request $request, AlertRule $alert, TwitchUserLookup $lookup): RedirectResponse
    {
        $alert->update($this->prepare($request, $request->validate($this->rules($request, creating: false)), $lookup, $alert->streamer_login));

        return back()->with('success', 'Alert rule saved.');
    }

    /** A copy of the rule, which like a new one stays quiet about streams that are already live. */
    public function duplicate(AlertRule $alert, AlertService $alertService): RedirectResponse
    {
        $copy = $alert->replicate();
        $copy->name = Str::limit($alert->name, 248, '').' (copy)';
        $copy->save();
        $alertService->seedTrackingForRule($copy);

        return back()->with('success', 'Alert rule duplicated.');
    }

    public function destroy(AlertRule $alert): RedirectResponse
    {
        $alert->trackings()->delete();
        $alert->delete();

        return back()->with('success', 'Alert rule deleted.');
    }

    /**
     * One set of rules for creating and editing; when editing, a field that
     * is not sent stays as it is. A rule may only point at categories of the
     * same account.
     *
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $creating): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'streamer_login' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('owner_id', $request->user()->id)],
            ...AlertRuleInput::rules($creating),
            'language' => ['nullable', 'string', new TwitchLanguage],
        ];
    }

    /**
     * Validated input as stored (AlertRuleInput), the streamer as a login
     * and tracked. `$current` is the channel the rule already has.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function prepare(Request $request, array $validated, TwitchUserLookup $lookup, ?string $current = null): array
    {
        if (! empty($validated['streamer_login'])) {
            $validated['streamer_login'] = Twitch::loginFrom($validated['streamer_login']);
            $this->ensureChannelTracked($request->user(), $validated['streamer_login'], $lookup, $current);
        }
        if (! empty($validated['language'])) {
            $validated['language'] = strtolower($validated['language']);
        }

        if (array_key_exists('category_ids', $validated)) {
            $validated['lost_category'] = null;
        }

        return app(AlertRuleInput::class)->prepare($request->user(), $validated);
    }

    /** @throws ValidationException when Twitch has no such channel, unless the rule already had it */
    private function ensureChannelTracked(User $owner, string $login, TwitchUserLookup $lookup, ?string $current): void
    {
        if (TrackedChannel::ownedBy($owner)->where('user_login', $login)->exists()) {
            return;
        }

        try {
            $user = preg_match(Twitch::LOGIN_PATTERN, $login) === 1 ? $lookup->find($login) : null;
            if ($user === null && $login !== $current) {
                throw ValidationException::withMessages(['streamer_login' => "Channel \"{$login}\" not found on Twitch."]);
            }
        } catch (TwitchUnavailable) {
            $user = null; // Carry on with what was typed.
        }
        $userId = $user['id'] ?? $login;

        if (TrackedChannel::ownedBy($owner)->where('twitch_user_id', $userId)->exists()) {
            return;
        }

        TrackedChannel::createFor($owner, [
            'twitch_user_id' => $userId,
            'user_login' => $login,
            'user_name' => $user['display_name'] ?? $login,
            'profile_image_url' => $user['profile_image_url'] ?? null,
        ]);
    }
}
