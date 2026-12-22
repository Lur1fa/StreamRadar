<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateSettingsRequest;
use App\Models\AlertPreset;
use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\NotificationDestination;
use App\Models\Setting;
use App\Models\TagFilter;
use App\Models\TrackedChannel;
use App\Models\UserSetting;
use App\Rules\TwitchLanguageList;
use App\Services\ConfigImportService;
use App\Services\Mail\SmtpSettings;
use App\Services\Notifications\DestinationType;
use App\Services\Radar\FilterChange;
use App\Services\Radar\KeptStreams;
use App\Services\Twitch\GqlClient;
use App\Services\Twitch\TwitchHealthCheck;
use App\Services\Watch\PlayerTypes;
use App\Support\LanguageFlags;
use App\Support\Preferences;
use App\Support\Redactor;
use App\Support\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Settings page serves two audiences. Every account reads and writes its
 * own settings (default filters, appearance) and manages where its alerts go
 * (NotificationDestinationController). The installation's settings (Twitch
 * connection, scanning, SMTP server), the Twitch test and the backup are
 * administrator-only (see routes/web.php and UpdateSettingsRequest).
 *
 * Secret handling: secrets never leave the server. The page receives only
 * `<key>_set` / `<key>_masked`; updates ignore empty or masked values; the
 * export omits every secret; test endpoints return generic results.
 */
class SettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $settings = UserSetting::publicView($user, Setting::ACCOUNT_KEYS, Setting::DEFAULTS);
        if ($user->isAdmin()) {
            $settings += Setting::publicView(Setting::SERVER_KEYS, Setting::DEFAULTS);
        }

        // Codes Twitch does not accept are ignored everywhere they are read; do not hand them back to be saved.
        if (is_string($settings['global_languages'] ?? null)) {
            $codes = json_decode($settings['global_languages'], true);
            if (is_array($codes) && array_is_list($codes)) {
                $settings['global_languages'] = json_encode(array_values(array_filter($codes, fn ($code) => is_string($code) && TwitchLanguageList::unknown([$code]) === [])));
            }
        }

        return Inertia::render('Settings', [
            'settings' => $settings,
            'tagFilters' => TagFilter::ownedBy($user)->orderBy('tag')->get(),
            // Tags of the followed categories: the ones a tag filter can be created for.
            'availableTags' => Category::tagsFor($user),
            'destinations' => NotificationDestination::ownedBy($user)->orderBy('id')->get()
                ->map(fn (NotificationDestination $d) => $d->toBrowser())->values(),
            // Internal host names: shown in the administrators' Access section only.
            'webhookAllowedHosts' => $user->isAdmin() ? (array) config('security.webhook.allowed_hosts', []) : [],
            'emailAvailable' => SmtpSettings::configured(),
            'flagChoices' => LanguageFlags::CHOICES,
            // What an empty override means: shown as placeholders in the Advanced section.
            'twitchDefaults' => $user->isAdmin() ? [
                'client_id' => GqlClient::DEFAULT_CLIENT_ID,
                'playback_hash' => GqlClient::DEFAULT_PLAYBACK_HASH,
                'player_types' => PlayerTypes::DEFAULT,
            ] : null,
            // Lists the page would otherwise keep its own copy of.
            'serverKeys' => Setting::SERVER_KEYS,
            'destinationTypes' => DestinationType::forBrowser(),
        ]);
    }

    public function update(UpdateSettingsRequest $request, FilterChange $filters): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        // The request has already dropped every key this account may not write.
        foreach ((array) $request->input('clear_secrets', []) as $key) {
            if (! Setting::isSecret($key)) {
                continue;
            }
            if (Setting::isAccountKey($key)) {
                UserSetting::forget($user, $key);
            } elseif ($user->isAdmin()) {
                Setting::forget($key);
            }
        }

        $prefs = Arr::only($validated, Preferences::KINDS);
        $data = UpdateSettingsRequest::normalize(Arr::except($validated, Preferences::KINDS));

        // Secrets: only overwrite when a new non-empty value was supplied.
        foreach (Setting::SECRET_KEYS as $key) {
            if (array_key_exists($key, $data) && ($data[$key] === null || $data[$key] === '')) {
                unset($data[$key]);
            }
        }

        $playerTypesBefore = Setting::get('twitch_player_types');

        // Categories on Global filters follow the new defaults.
        $filters->apply($user, fn () => Setting::storeFor($user, $data));
        foreach ($prefs as $kind => $patch) {
            Preferences::save($user, $kind, $patch);
        }

        // A different list starts every channel from the top of it again.
        if ($user->isAdmin() && array_key_exists('twitch_player_types', $data) && $data['twitch_player_types'] !== $playerTypesBefore) {
            (new PlayerTypes)->clearAll();
        }

        if (array_intersect_key($data, array_flip(SmtpSettings::KEYS))) {
            SmtpSettings::apply();
        }

        return back()->with('success', 'Settings saved.');
    }

    /**
     * Backup of the installation settings and of the signed-in
     * administrator's own account data.
     */
    public function export(Request $request): JsonResponse
    {
        $user = $request->user();
        $exportable = Setting::exportableKeys();
        $twitchIds = Category::ownedBy($user)->pluck('twitch_id', 'id')->all();
        SecurityLog::event('Backup exported');

        return response()->json([
            'format' => 3,
            'app' => 'StreamRadar',
            'exported_at' => now()->toIso8601String(),
            // Never includes secrets (SMTP password, destination credentials).
            'settings' => [
                ...Setting::getMany(array_values(array_intersect($exportable, Setting::SERVER_KEYS))),
                ...UserSetting::getMany($user, array_values(array_intersect($exportable, Setting::ACCOUNT_KEYS))),
            ],
            'categories' => Category::ownedBy($user)->get(Category::EXPORT_COLUMNS)->map(fn ($row) => $row->only(Category::EXPORT_COLUMNS))->all(),
            'channels' => TrackedChannel::ownedBy($user)->get(TrackedChannel::EXPORT_COLUMNS)->map(fn ($row) => $row->only(TrackedChannel::EXPORT_COLUMNS))->all(),
            'blacklist' => BlacklistRule::ownedBy($user)->get(BlacklistRule::EXPORT_COLUMNS)->map(fn ($row) => $row->only(BlacklistRule::EXPORT_COLUMNS))->all(),
            'tag_filters' => TagFilter::ownedBy($user)->get(TagFilter::EXPORT_COLUMNS)->toArray(),
            // Without their secrets: a restored destination may need its token or URL again.
            'destinations' => NotificationDestination::ownedBy($user)->orderBy('id')->get()->map(fn (NotificationDestination $d) => [
                'name' => $d->name,
                'type' => $d->type->value,
                'enabled' => $d->enabled,
                'config' => $d->backupConfig(),
            ])->toArray(),
            // Categories by Twitch id: database ids mean nothing in another installation.
            'alerts' => AlertRule::ownedBy($user)->get()->map(fn (AlertRule $rule) => [
                ...$rule->only(AlertRule::exportColumns()),
                'category_twitch_id' => $rule->category_id === null ? null : ($twitchIds[$rule->category_id] ?? null),
                'category_twitch_ids' => array_values(array_filter(array_map(fn ($id) => $twitchIds[$id] ?? null, $rule->category_ids ?? []))),
            ])->toArray(),
            'alert_presets' => AlertPreset::ownedBy($user)->orderBy('id')->get()->map(function (AlertPreset $preset) use ($twitchIds) {
                $parts = $preset->parts;
                if (isset($parts['when'])) {
                    $ids = $parts['when']['category_ids'] ?? [];
                    unset($parts['when']['category_ids']);
                    $found = array_values(array_filter(array_map(fn ($id) => $twitchIds[$id] ?? null, $ids ?? [])));
                    if ($ids && ! $found) {
                        unset($parts['when']['category_tags']); // All gone: say nothing, as none would mean any category.
                    } else {
                        $parts['when']['category_twitch_ids'] = $found;
                    }
                }

                return ['name' => $preset->name, 'parts' => $parts];
            })->toArray(),
        ]);
    }

    public function import(Request $request, ConfigImportService $importer): RedirectResponse
    {
        $request->validate(['file' => 'required|file|mimes:json|max:1024']);

        $raw = file_get_contents($request->file('file')->getRealPath());
        $data = json_decode((string) $raw, true, 32);

        if (! is_array($data)) {
            return back()->with('error', 'Invalid JSON file.');
        }

        try {
            $counts = $importer->import($data, $request->user());
        } catch (ValidationException $e) {
            $first = collect($e->errors())->flatten()->first();

            return back()->with('error', 'Import rejected: '.$first);
        }

        SecurityLog::event('Backup imported');

        $summary = collect($counts)->filter()->map(fn ($n, $k) => "{$n} ".($k === 'blacklist' ? Str::plural('blocked entry', $n) : str_replace('_', ' ', $k)))->implode(', ');

        $notes = collect($importer->warnings())->map(fn (string $warning) => " {$warning}")->implode('');
        if ($notes !== '') {
            Log::warning('Configuration import left something out', ['warnings' => $importer->warnings()]);
        }

        KeptStreams::prune($request->user());

        return back()->with('success', 'Configuration imported successfully'.($summary ? " ({$summary})." : '.').$notes);
    }

    // ── Test endpoints (generic results only; details go to the log, scrubbed) ──

    /** Tries the values typed on the page (the saved ones where none are sent) without saving them. */
    public function testTwitch(Request $request, TwitchHealthCheck $health): JsonResponse
    {
        $keys = ['twitch_gql_client_id', 'twitch_playback_hash', 'twitch_player_types'];
        $typed = $request->validate(Arr::only(UpdateSettingsRequest::settingRules(), $keys));

        $checks = Setting::using($typed, fn () => $health->run());
        $success = collect($checks)->every(fn (array $check) => $check['ok']);

        if (! $success) {
            Log::info('Twitch connection test failed', ['checks' => Redactor::array($checks)]);
        }

        return response()->json([
            'success' => $success,
            'message' => $success ? 'Connection successful' : 'Connection failed. See the checks below.',
            'checks' => $checks,
        ]);
    }
}
