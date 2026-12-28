<?php

namespace App\Services;

use App\Http\Requests\NotificationDestinationRequest;
use App\Http\Requests\UpdateSettingsRequest;
use App\Models\AlertPreset;
use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\Category;
use App\Models\NotificationDestination;
use App\Models\Setting;
use App\Models\TagFilter;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Rules\SafeWebhookUrl;
use App\Rules\TextList;
use App\Rules\TitleWordList;
use App\Rules\TwitchLanguageList;
use App\Rules\ViewerLimit;
use App\Services\Notifications\DestinationType;
use App\Services\Notifications\LegacyDestinations;
use App\Support\AlertConditions;
use App\Support\SettingValue;
use App\Support\Text;
use App\Support\Twitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validates a configuration backup against an explicit schema and applies it
 * atomically. Every section is optional; unknown keys are rejected, every
 * setting goes through the same rules as the Settings page, and alert
 * templates through AlertTemplateValidator.
 */
class ConfigImportService
{
    public const MAX_ITEMS = 2000;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(private AlertTemplateValidator $templates, private AlertPresetInput $presets) {}

    /**
     * What the last import or validation left out, for the person to read.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Import into one account. Tracking, blacklist, alerts and destinations
     * become that account's own; installation settings in the file are
     * applied only when the account is an administrator.
     *
     * A backup never contains secrets, so an imported destination that needs
     * a token or URL is listed as incomplete until it is entered.
     *
     * @return array<string, int> counts per section
     *
     * @throws ValidationException
     */
    public function import(array $data, User $owner): array
    {
        $validated = $this->validate($data);

        return DB::transaction(function () use ($validated, $owner) {
            $counts = ['settings' => 0, 'categories' => 0, 'channels' => 0, 'blacklist' => 0, 'tag_filters' => 0, 'alerts' => 0, 'alert_presets' => 0, 'destinations' => 0];

            $settings = array_intersect_key(
                UpdateSettingsRequest::normalize($validated['settings'] ?? []),
                array_flip(UpdateSettingsRequest::writableKeys($owner)),
            );
            Setting::storeFor($owner, $settings);
            $counts['settings'] = count($settings);

            foreach ($validated['categories'] ?? [] as $cat) {
                Category::updateOrCreateFor($owner, ['twitch_id' => $cat['twitch_id']], collect($cat)->except('twitch_id')->toArray());
                $counts['categories']++;
            }

            foreach ($validated['channels'] ?? [] as $ch) {
                unset($ch['is_active']); // Channels could be paused in older versions.
                $ch['user_login'] = strtolower($ch['user_login']);
                TrackedChannel::updateOrCreateFor($owner, ['twitch_user_id' => $ch['twitch_user_id']], collect($ch)->except('twitch_user_id')->toArray());
                $counts['channels']++;
            }

            foreach ($validated['blacklist'] ?? [] as $rule) {
                BlacklistRule::updateOrCreateFor($owner, ['type' => $rule['type'], 'value' => $rule['value']], collect($rule)->except(['type', 'value'])->toArray());
                $counts['blacklist']++;
            }

            foreach ($validated['tag_filters'] ?? [] as $tf) {
                TagFilter::updateOrCreateFor($owner, ['tag' => $tf['tag']], collect($tf)->except('tag')->toArray());
                $counts['tag_filters']++;
            }

            if (! empty($validated['alerts'])) {
                $twitchToId = Category::ownedBy($owner)->pluck('id', 'twitch_id')->toArray();

                foreach ($validated['alerts'] as $alert) {
                    $data = collect($alert)->except(['name', 'category_twitch_id', 'category_twitch_ids'])->toArray();
                    $data['category_id'] = ! empty($alert['category_twitch_id']) ? ($twitchToId[$alert['category_twitch_id']] ?? null) : null;
                    $data['category_ids'] = ! empty($alert['category_twitch_ids'])
                        ? array_values(array_filter(array_map(fn ($tid) => $twitchToId[$tid] ?? null, $alert['category_twitch_ids'])))
                        : null;
                    // None of them is known here: paused, as no category would mean any.
                    if (! $data['category_id'] && ! $data['category_ids'] && (! empty($alert['category_twitch_id']) || ! empty($alert['category_twitch_ids']))) {
                        $data['lost_category'] ??= '';
                    }
                    $data['lost_category'] ??= null;
                    $data['match_mode'] = $alert['match_mode'] ?? 'always';
                    $data['notification_template'] = $this->templates->validate($alert['notification_template'] ?? null);
                    if (! empty($data['streamer_login'])) {
                        $data['streamer_login'] = strtolower($data['streamer_login']);
                    }

                    AlertRule::updateOrCreateFor($owner, ['name' => $alert['name']], AlertConditions::normalize($data));
                    $counts['alerts']++;
                }
            }

            $twitchToId ??= Category::ownedBy($owner)->pluck('id', 'twitch_id')->toArray();
            foreach ($validated['alert_presets'] ?? [] as $i => $preset) {
                if (is_array($preset['parts']['when'] ?? null)) {
                    $wanted = array_filter((array) ($preset['parts']['when']['category_twitch_ids'] ?? []), is_scalar(...));
                    $found = array_values(array_filter(array_map(fn ($tid) => $twitchToId[$tid] ?? null, $wanted)));
                    if ($wanted && ! $found) {
                        unset($preset['parts']['when']['category_tags']);
                    } elseif (array_key_exists('category_twitch_ids', $preset['parts']['when'])) {
                        $preset['parts']['when']['category_ids'] = $found;
                    }
                }
                try {
                    $preset = $this->presets->validate($owner, $preset);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(["alert_presets.{$i}" => "Alert preset \"{$preset['name']}\": ".$e->getMessage()]);
                }
                AlertPreset::updateOrCreateFor($owner, ['name' => $preset['name']], $preset);
                $counts['alert_presets']++;
            }

            foreach ($validated['destinations'] ?? [] as $destination) {
                // Matched by name and type, so a destination's stored secrets survive a re-import.
                NotificationDestination::updateOrCreateFor($owner,
                    ['name' => $destination['name'], 'type' => $destination['type']],
                    ['enabled' => $destination['enabled'] ?? true, 'config' => $destination['config']]);
                $counts['destinations']++;
            }

            // Backups made before destinations existed carry them as settings.
            if (! empty($validated['legacy_destinations'])) {
                $counts['destinations'] += LegacyDestinations::import($owner->id, $validated['legacy_destinations']);
            }

            return $counts;
        });
    }

    /**
     * @throws ValidationException
     */
    public function validate(array $data): array
    {
        $this->warnings = [];

        $unknown = array_diff(array_keys($data), ['settings', 'categories', 'channels', 'blacklist', 'tag_filters', 'alerts', 'alert_presets', 'destinations', 'exported_at', 'format', 'app']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['file' => 'Unsupported section(s): '.implode(', ', array_map('strval', $unknown))]);
        }

        $max = self::MAX_ITEMS;
        $login = 'regex:'.Twitch::LOGIN_PATTERN;
        $stringList = ['nullable', 'array', 'max:200'];

        $rules = [
            'settings' => ['sometimes', 'array'],
            'categories' => ['sometimes', 'array', "max:{$max}"],
            'categories.*.twitch_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'categories.*.name' => ['required', 'string', 'max:255'],
            'categories.*.box_art_url' => ['nullable', 'string', 'max:1000', 'starts_with:https://'],
            'categories.*.is_active' => ['sometimes', 'boolean'],
            'categories.*.notifications_enabled' => ['sometimes', 'boolean'],
            'categories.*.use_global_filters' => ['sometimes', 'boolean'],
            'categories.*.filter_source' => ['nullable', 'string', 'max:100'],
            'categories.*.min_viewers' => ViewerLimit::rules(),
            'categories.*.min_avg_viewers' => ViewerLimit::rules(),
            'categories.*.languages' => $stringList,
            'categories.*.languages.*' => ['string', 'max:10'],
            'categories.*.keywords' => ['nullable', 'array', new TitleWordList],
            'categories.*.tags' => ['nullable', 'array', new TextList],

            'channels' => ['sometimes', 'array', "max:{$max}"],
            'channels.*.twitch_user_id' => ['required', 'string', 'max:64'],
            'channels.*.user_login' => ['required', 'string', $login],
            'channels.*.user_name' => ['nullable', 'string', 'max:255'],
            'channels.*.profile_image_url' => ['nullable', 'string', 'max:1000', 'starts_with:https://'],
            'channels.*.is_active' => ['sometimes', 'boolean'],

            'blacklist' => ['sometimes', 'array', "max:{$max}"],
            'blacklist.*.type' => ['required', Rule::in(BlacklistRule::TYPES)],
            'blacklist.*.value' => ['required', 'string', 'max:255'],
            'blacklist.*.whole_word' => ['sometimes', 'boolean'],
            'blacklist.*.case' => ['sometimes', 'boolean'],
            'blacklist.*.regex' => ['sometimes', 'boolean'],
            'blacklist.*.twitch_user_id' => ['nullable', 'string', 'max:64'],
            'blacklist.*.profile_image_url' => ['nullable', 'string', 'max:1000', 'starts_with:https://'],

            'tag_filters' => ['sometimes', 'array', "max:{$max}"],
            'tag_filters.*.tag' => ['required', 'string', 'max:100'],
            'tag_filters.*.min_viewers' => ViewerLimit::rules(),
            'tag_filters.*.min_avg_viewers' => ViewerLimit::rules(),
            'tag_filters.*.languages' => $stringList,
            'tag_filters.*.languages.*' => ['string', 'max:10'],
            'tag_filters.*.keywords' => ['nullable', 'array', new TitleWordList],

            'alerts' => ['sometimes', 'array', "max:{$max}"],
            'alerts.*.name' => ['required', 'string', 'max:255'],
            'alerts.*.streamer_login' => ['nullable', 'string', $login],
            'alerts.*.category_twitch_id' => ['nullable', 'string', 'max:64'],
            'alerts.*.category_twitch_ids' => ['nullable', 'array', 'max:200'],
            'alerts.*.category_twitch_ids.*' => ['string', 'max:64'],
            'alerts.*.lost_category' => ['nullable', 'string', 'max:255'],
            'alerts.*.category_tags' => $stringList,
            'alerts.*.category_tags.*' => ['string', 'max:100'],
            'alerts.*.match_mode' => ['nullable', 'in:always,first_time'],
            'alerts.*.min_viewers' => ViewerLimit::rules(),
            'alerts.*.min_avg_viewers' => ViewerLimit::rules(),
            'alerts.*.language' => ['nullable', 'string', 'max:10'],
            ...AlertConditions::rules('alerts.*.'),
            ...collect(DestinationType::ruleFlags())->mapWithKeys(fn (string $flag) => ["alerts.*.{$flag}" => ['sometimes', 'boolean']])->all(),
            'alerts.*.notify_on_category_change' => ['sometimes', 'boolean'],
            'alerts.*.notify_on_stream_start' => ['sometimes', 'boolean'],
            'alerts.*.is_active' => ['sometimes', 'boolean'],
            'alerts.*.notification_template' => ['nullable', 'array'],

            // Their parts are checked like an alert rule, once the categories are known (AlertPresetInput).
            'alert_presets' => ['sometimes', 'array', "max:{$max}"],
            'alert_presets.*.name' => ['required', 'string', 'max:'.AlertPreset::MAX_NAME],
            'alert_presets.*.parts' => ['required', 'array'],

            'destinations' => ['sometimes', 'array', 'max:100'],
            'destinations.*.name' => ['required', 'string', 'max:100', Text::PRINTABLE_RULE],
            'destinations.*.type' => ['required', Rule::enum(DestinationType::class)],
            'destinations.*.enabled' => ['sometimes', 'boolean'],
            'destinations.*.config' => ['nullable', 'array'],
        ];

        $validated = Validator::make($data, $rules)->validate();

        if (isset($data['settings'])) {
            $settings = is_array($data['settings']) ? $data['settings'] : [];

            $legacy = array_intersect_key($settings, array_flip(LegacyDestinations::KEYS));
            $settings = array_diff_key($settings, $legacy, array_flip(Setting::RETIRED_KEYS));
            $validated['legacy_destinations'] = $this->validateLegacyDestinations($legacy);

            $unknownKeys = array_diff(array_keys($settings), Setting::MANAGED_KEYS);
            if ($unknownKeys !== []) {
                throw ValidationException::withMessages(['settings' => 'Unsupported setting(s): '.implode(', ', array_map('strval', $unknownKeys))]);
            }
            foreach ($settings as $key => $value) {
                if (! is_scalar($value) && $value !== null) {
                    throw ValidationException::withMessages(["settings.{$key}" => 'Setting values must be scalar.']);
                }
                if (Setting::isSecret($key) && UpdateSettingsRequest::looksMasked($value)) {
                    unset($settings[$key]);
                }
            }
            $settings = $this->dropUnknownLooks($this->dropUnknownLanguages($settings));
            $validated['settings'] = Validator::make($settings, UpdateSettingsRequest::settingRules())->validate();
        }

        foreach ($validated['destinations'] ?? [] as $i => $destination) {
            $validated['destinations'][$i] = $this->validateDestination($destination);
        }

        foreach ($validated['alerts'] ?? [] as $i => $alert) {
            try {
                $this->templates->validate($alert['notification_template'] ?? null);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(["alerts.{$i}.notification_template" => 'Alert "'.$alert['name'].'" has an invalid notification template.']);
            }
        }

        // Explicitly drop anything that did not pass through a rule (e.g. extra keys per item).
        foreach (['categories', 'channels', 'blacklist', 'tag_filters', 'alerts', 'alert_presets', 'destinations'] as $section) {
            if (isset($validated[$section])) {
                $validated[$section] = array_values($validated[$section]);
            }
        }

        return $this->dropWhatNeverMatches($validated);
    }

    /**
     * Language codes and blocked channels that the forms refuse, because nothing on Twitch can match them. Older versions
     * accepted them, so a backup is applied without them and the person is told.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function dropWhatNeverMatches(array $validated): array
    {
        foreach (['categories' => 'name', 'tag_filters' => 'tag'] as $section => $label) {
            foreach ($validated[$section] ?? [] as $i => $item) {
                $unknown = TwitchLanguageList::unknown($item['languages'] ?? []);
                if ($unknown !== []) {
                    $kept = array_values(array_diff($item['languages'], $unknown));
                    $validated[$section][$i]['languages'] = $kept;
                    $this->warnings[] = "Ignored languages Twitch does not know in the filter of \"{$item[$label]}\": ".implode(', ', $unknown).'.'.($kept === [] ? ' It now lets every language through.' : '');
                }
            }
        }

        foreach ($validated['alerts'] ?? [] as $i => $alert) {
            if (filled($alert['language'] ?? null) && TwitchLanguageList::unknown([$alert['language']]) !== []) {
                // Without a language it would alert for every one of them.
                $validated['alerts'][$i] = ['language' => null, 'is_active' => false] + $alert;
                $this->warnings[] = "Alert \"{$alert['name']}\" is off, because Twitch does not know its language \"{$alert['language']}\".";
            }
        }

        foreach ($validated['blacklist'] ?? [] as $i => $rule) {
            if ($rule['type'] !== BlacklistRule::CHANNEL) {
                continue;
            }
            $login = Twitch::loginFrom($rule['value']);
            if (preg_match(Twitch::LOGIN_PATTERN, $login) === 1) {
                $validated['blacklist'][$i]['value'] = $login;
            } else {
                unset($validated['blacklist'][$i]);
                $this->warnings[] = "Ignored the blocked channel \"{$rule['value']}\", which is not a Twitch channel name.";
            }
        }

        return $validated;
    }

    /**
     * The default languages of a backup, without codes Twitch does not accept
     * (the Settings page rejects those; a backup is applied without them).
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function dropUnknownLanguages(array $settings): array
    {
        $codes = is_string($settings['global_languages'] ?? null) ? json_decode($settings['global_languages'], true) : null;
        if (! is_array($codes) || ! array_is_list($codes)) {
            return $settings; // left to the rule, which rejects it
        }

        $unknown = TwitchLanguageList::unknown($codes);
        $kept = array_map('strtolower', array_filter($codes, fn ($code) => ! in_array($code, $unknown, true)));
        $settings['global_languages'] = json_encode(array_values($kept));
        if ($unknown !== []) {
            $this->warnings[] = 'Ignored language codes Twitch does not accept: '.implode(', ', array_map(fn ($code) => is_scalar($code) ? (string) $code : 'invalid', $unknown)).'.';
        }

        return $settings;
    }

    /**
     * The settings of a backup, without a color or design this version does not offer, so that the account keeps its own.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function dropUnknownLooks(array $settings): array
    {
        foreach (['color_scheme' => ['color', Setting::COLOR_SCHEMES], 'design' => ['design', Setting::DESIGNS]] as $key => [$name, $choices]) {
            $value = $settings[$key] ?? null;
            if ($value !== null && ! in_array($value, $choices, true)) {
                unset($settings[$key]);
                $this->warnings[] = "Ignored the {$name} \"{$value}\", which this version does not offer.";
            }
        }

        return $settings;
    }

    /**
     * One destination of a backup: its plain settings go through the same
     * rules as the Settings page.
     *
     * @param  array<string, mixed>  $destination
     * @return array{name: string, type: string, enabled: bool, config: array<string, mixed>}
     *
     * @throws ValidationException
     */
    private function validateDestination(array $destination): array
    {
        $type = DestinationType::from($destination['type']);
        $config = array_intersect_key((array) ($destination['config'] ?? []), array_flip($type->configKeys()));

        $hadToken = $type === DestinationType::Ntfy && ($destination['config'][NotificationDestination::HAD_TOKEN] ?? false) === true;

        $validator = Validator::make($config, NotificationDestinationRequest::configRules($type, ''));
        if ($validator->fails()) {
            throw ValidationException::withMessages(['destinations' => 'Destination "'.$destination['name'].'": '.$validator->errors()->first()]);
        }

        return [
            'name' => $destination['name'],
            'type' => $type->value,
            'enabled' => (bool) ($destination['enabled'] ?? true),
            'config' => $type->normalizeConfig($config) + ($hadToken ? [NotificationDestination::HAD_TOKEN => true] : []),
        ];
    }

    /**
     * Destination settings of a backup made before destinations existed,
     * with the rules those settings had.
     *
     * @param  array<string, mixed>  $legacy
     * @return array<string, string|null>
     *
     * @throws ValidationException
     */
    private function validateLegacyDestinations(array $legacy): array
    {
        foreach ($legacy as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                throw ValidationException::withMessages(["settings.{$key}" => 'Setting values must be scalar.']);
            }
            if (UpdateSettingsRequest::looksMasked($value)) {
                unset($legacy[$key]);
            }
        }

        $validated = Validator::make($legacy, [
            'mail_to' => ['nullable', 'email:rfc', 'max:255'],
            'discord_webhook_url' => ['nullable', 'string', 'max:2048', SafeWebhookUrl::discord()],
            'telegram_bot_token' => ['nullable', 'string', 'max:255', 'regex:'.DestinationType::TELEGRAM_BOT_TOKEN],
            'telegram_chat_id' => ['nullable', 'string', 'max:64', 'regex:'.DestinationType::TELEGRAM_CHAT_ID],
            'webhook_url' => ['nullable', 'string', 'max:2048', new SafeWebhookUrl],
            'webhook_format' => ['nullable', 'in:json,ntfy'],
            'notifications_email_enabled' => ['nullable', 'boolean'],
            'notifications_discord_enabled' => ['nullable', 'boolean'],
            'notifications_telegram_enabled' => ['nullable', 'boolean'],
            'notifications_webhook_enabled' => ['nullable', 'boolean'],
        ])->validate();

        return array_map(SettingValue::encode(...), $validated);
    }
}
