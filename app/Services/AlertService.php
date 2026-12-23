<?php

namespace App\Services;

use App\Mail\StreamAlertMail;
use App\Models\AlertDelivery;
use App\Models\AlertRule;
use App\Models\HistoryEvent;
use App\Models\NotificationDestination;
use App\Models\Stream;
use App\Models\StreamAlertTracking;
use App\Models\TrackedChannel;
use App\Models\User;
use App\Services\Http\SafeHttpClient;
use App\Services\Mail\SmtpSettings;
use App\Services\Notifications\AlertPresenter;
use App\Services\Notifications\DeliveryFailed;
use App\Services\Notifications\DestinationType;
use App\Services\Notifications\NoMailServer;
use App\Support\Brand;
use App\Support\Redactor;
use App\Support\Text;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AlertService
{
    public function __construct(
        private AlertPresenter $presenter,
        private SafeHttpClient $http,
    ) {}

    /**
     * @param  bool  $silent  If true, records tracking but does not trigger notifications (used for initial sync)
     * @return array<array{rule: AlertRule, stream: Stream}> the alerts that now wait for sendPending()
     */
    public function checkAlerts(Stream $stream, ?Stream $oldStream, bool $silent = false): array
    {
        $triggeredAlerts = [];
        $muted = null;
        // Only the rules of the account this stream row belongs to.
        $rules = AlertRule::ownedBy((int) $stream->owner_id)->where('is_active', true)->get();

        foreach ($rules as $rule) {
            if (! $rule->fitsConditions($stream)) {
                continue;
            }

            if ($rule->excludes($stream)) {
                if (! $silent && ! ($muted ??= self::isMuted($stream))) {
                    self::noteSilenced($rule, $stream, $oldStream);
                }

                continue;
            }

            if (! self::isNews($rule, $stream, $oldStream)) {
                continue;
            }

            $silent = $silent || ($muted ??= self::isMuted($stream));
            if (! $silent) {
                self::queue($rule, $stream);
            }
            self::track($rule, $stream, triggered: ! $silent);

            if (! $silent) {
                $triggeredAlerts[] = ['rule' => $rule, 'stream' => $stream];
            }
        }

        if (! empty($triggeredAlerts)) {
            HistoryEvent::createFor((int) $stream->owner_id, [
                'type' => HistoryEvent::ALERT_TRIGGERED,
                ...HistoryEvent::streamColumns($stream),
                'metadata' => [
                    'rule_names' => array_map(fn ($a) => $a['rule']->name, $triggeredAlerts),
                    'rule_ids' => array_map(fn ($a) => $a['rule']->id, $triggeredAlerts),
                ],
            ]);
        }

        return $triggeredAlerts;
    }

    /** Whether a stream that a rule matches is a reason to alert: it went live for the rule (once per broadcast) or changed category. */
    private static function isNews(AlertRule $rule, Stream $stream, ?Stream $oldStream): bool
    {
        $changed = $oldStream !== null && $rule->notify_on_category_change && $oldStream->game_name !== $stream->game_name;
        if ($oldStream !== null && ! $changed && (! $rule->notify_on_stream_start || $rule->matchesStream($oldStream))) {
            return false;
        }

        $seen = StreamAlertTracking::where('alert_rule_id', $rule->id)->where('stream_twitch_id', $stream->twitch_id)->whereNull('silenced_at')->first();
        if ($seen === null) {
            return $changed || $rule->notify_on_stream_start;
        }
        if ($rule->match_mode === 'first_time') {
            return false;
        }

        // Back after it was dropped, for example by a filter.
        return $changed || ($oldStream === null && $rule->notify_on_category_change
            && $seen->game_name !== null && $seen->game_name !== $stream->game_name);
    }

    /** Count a stream once that only "don't alert if" keeps a rule quiet about. The rule still alerts if the entry stops fitting. */
    private static function noteSilenced(AlertRule $rule, Stream $stream, ?Stream $oldStream): void
    {
        $started = $rule->notify_on_stream_start && ($oldStream === null || ! $rule->fitsConditions($oldStream));
        $changed = $rule->notify_on_category_change && $oldStream !== null && $oldStream->game_name !== $stream->game_name;

        if ($started || $changed) {
            StreamAlertTracking::firstOrCreate(
                ['alert_rule_id' => $rule->id, 'stream_twitch_id' => $stream->twitch_id],
                ['streamer_login' => $stream->user_login, 'game_name' => $stream->game_name, 'silenced_at' => now()],
            );
        }
    }

    /** Only kept because of a category that has its notifications off. */
    private static function isMuted(Stream $stream): bool
    {
        return $stream->category !== null
            && ! $stream->category->notifications_enabled
            && ! TrackedChannel::follows((int) $stream->owner_id, strtolower($stream->user_login));
    }

    public function seedTrackingForRule(AlertRule $rule): void
    {
        foreach (Stream::ownedBy((int) $rule->owner_id)->get() as $stream) {
            if ($rule->matchesStream($stream)) {
                self::track($rule, $stream, triggered: false);
            }
        }
    }

    /**
     * Remember that a rule has seen a stream, so it does not alert for it
     * again. $triggered also stamps the time an alert went out.
     */
    private static function track(AlertRule $rule, Stream $stream, bool $triggered): void
    {
        StreamAlertTracking::updateOrCreate(
            ['alert_rule_id' => $rule->id, 'stream_twitch_id' => $stream->twitch_id],
            ['streamer_login' => $stream->user_login, 'game_name' => $stream->game_name, 'silenced_at' => null, ...($triggered ? ['triggered_at' => now()] : [])],
        );
    }

    /**
     * Note an alert for every destination that should receive it: the enabled
     * ones whose type the rule has switched on. sendPending() sends them.
     */
    private static function queue(AlertRule $rule, Stream $stream): void
    {
        foreach (NotificationDestination::ownedBy((int) $rule->owner_id)->where('enabled', true)->get() as $destination) {
            if ($rule->getAttribute($destination->type->ruleFlag()) && $destination->isComplete()) {
                AlertDelivery::query()->insertOrIgnore([
                    'notification_destination_id' => $destination->id,
                    'alert_rule_id' => $rule->id,
                    'stream_id' => $stream->id,
                ]);
            }
        }
    }

    /**
     * Send the alerts an account's destinations are still waiting for. What
     * fails stays for the next call, up to AlertDelivery::MAX_ATTEMPTS times.
     * Failures are logged and never propagate to the caller, so a scheduled
     * sync always completes and one destination cannot hold up another.
     */
    public function sendPending(User|int $owner): void
    {
        $ownerId = $owner instanceof User ? (int) $owner->id : $owner;

        // Syncs can overlap, and two of them must not send the same alert. The one that
        // finds the lock taken leaves its alerts to the next sync.
        Cache::lock(self::sendLockKey($ownerId), 600)->get(function () use ($ownerId) {
            foreach (NotificationDestination::ownedBy($ownerId)->orderBy('id')->get() as $destination) {
                $waiting = AlertDelivery::query()->where('notification_destination_id', $destination->id);

                if ($destination->enabled && $destination->isComplete()) {
                    // A stream Twitch no longer lists waits: it is back with the next sync, or gone and this with it.
                    $this->sendWaiting($destination, $waiting->whereRelation('stream', 'missing_since', null)->with(['rule', 'stream.category'])->orderBy('id')->get());
                } else {
                    $waiting->delete();
                }
            }
        });
    }

    public static function sendLockKey(int $ownerId): string
    {
        return "alerts:send:{$ownerId}";
    }

    /** @param  Collection<int, AlertDelivery>  $waiting */
    private function sendWaiting(NotificationDestination $destination, Collection $waiting): void
    {
        $alerts = $waiting->map(fn (AlertDelivery $d) => ['rule' => $d->rule, 'stream' => $d->stream, 'delivery' => $d->id])->all();

        $failure = null;

        foreach (self::messages($destination, $alerts) as $message) {
            $deliveries = AlertDelivery::query()->whereKey(array_column($message, 'delivery'));

            try {
                $this->sendMessage($destination, $message);
                $deliveries->delete();
            } catch (Throwable $e) {
                $failure ??= $e;
                $this->logFailure("Failed to send alerts to a {$destination->type->label()} destination", $e, $destination);
                $deliveries->clone()->increment('attempts');
                $deliveries->where('attempts', '>=', AlertDelivery::MAX_ATTEMPTS)->delete();

                if ($e instanceof ConnectionException) {
                    break; // Every further message would wait for the same timeout.
                }
            }
        }

        if ($failure !== null) {
            $destination->recordFailure($failure);
        } elseif ($alerts !== []) {
            $destination->clearFailure();
        }
    }

    /**
     * Send alerts to one destination, whether or not it is enabled. Every
     * message is attempted; the first failure is rethrown afterwards, so a
     * test from the Settings page can report it.
     *
     * @param  array<array{rule: AlertRule, stream: Stream}>  $alerts
     *
     * @throws Throwable
     */
    public function deliver(NotificationDestination $destination, array $alerts): void
    {
        $failure = null;

        foreach (self::messages($destination, $alerts) as $message) {
            try {
                $this->sendMessage($destination, $message);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * The alerts split into what a destination receives as one message: a
     * stream for ntfy and Telegram, ten streams for Discord (its limit), and
     * everything at once for a webhook or an e-mail.
     *
     * @param  array<array{rule: AlertRule, stream: Stream}>  $alerts
     * @return array<array<array{rule: AlertRule, stream: Stream}>>
     */
    private static function messages(NotificationDestination $destination, array $alerts): array
    {
        $perStream = array_column(AlertPresenter::group($alerts), 'alerts');

        return match ($destination->type) {
            DestinationType::Ntfy, DestinationType::Telegram => $perStream,
            DestinationType::Discord => array_map(fn (array $streams) => array_merge(...$streams), array_chunk($perStream, 10)),
            DestinationType::Webhook, DestinationType::Email => $alerts === [] ? [] : [$alerts],
        };
    }

    /**
     * @param  array<array{rule: AlertRule, stream: Stream}>  $alerts  one entry of messages()
     *
     * @throws Throwable
     */
    private function sendMessage(NotificationDestination $destination, array $alerts): void
    {
        match ($destination->type) {
            DestinationType::Ntfy => $this->sendNtfy($destination, $alerts),
            DestinationType::Webhook => $this->sendWebhook($destination, $alerts),
            DestinationType::Email => $this->sendEmail($destination, $alerts),
            DestinationType::Telegram => $this->sendTelegram($destination, $alerts),
            DestinationType::Discord => $this->sendDiscord($destination, $alerts),
        };
    }

    private static function ensureSuccessful(Response $response, string $service): void
    {
        if (! $response->successful()) {
            throw DeliveryFailed::fromResponse($service, $response);
        }
    }

    // ── Discord ──────────────────────────────────────────────────────────

    private function sendDiscord(NotificationDestination $destination, array $alerts): void
    {
        $webhookUrl = (string) $destination->secret('webhook_url');

        $embeds = [];
        foreach (AlertPresenter::group($alerts) as $entry) {
            $p = AlertPresenter::details($entry['stream'], 188, 250);
            $notification = $this->presenter->options($entry);
            $headline = AlertPresenter::headline($entry['stream']);

            $embed = [
                'title' => $headline,
                'color' => Brand::colorInt(),
                'author' => ['name' => $headline],
                'timestamp' => now()->toIso8601String(),
                'description' => $this->presenter->message($entry, 'discord'),
            ];

            if ($notification['click'] !== null) {
                $embed['url'] = $notification['click'];
                $embed['author']['url'] = $notification['click'];
            }
            if ($p['avatar']) {
                $embed['author']['icon_url'] = $p['avatar'];
            }
            if ($image = AlertPresenter::attachment($p, $notification['attachment'])) {
                $embed['image'] = ['url' => $image];
            }
            // The box art is the small corner image, unless it already is the big one.
            if ($p['category_box_art'] && $notification['attachment'] !== 'box_art') {
                $embed['thumbnail'] = ['url' => $p['category_box_art']];
            }

            $embeds[] = $embed;
        }

        self::ensureSuccessful($this->http->post($webhookUrl, [
            'embeds' => $embeds,
            // Stream titles are attacker-controlled; never let them ping anyone.
            'allowed_mentions' => ['parse' => []],
        ], [], self::discordPolicy()), 'Discord');
    }

    /**
     * Where a Discord webhook may point. Validation of a saved URL uses the
     * same policy (SafeWebhookUrl::discord()).
     *
     * @return array{allowed_hosts: string[], require_https: bool, path_prefix: string}
     */
    public static function discordPolicy(): array
    {
        return [
            'allowed_hosts' => (array) config('security.webhook.discord.hosts'),
            'require_https' => true,
            'path_prefix' => (string) config('security.webhook.discord.path_prefix'),
        ];
    }

    // ── Telegram ─────────────────────────────────────────────────────────

    private function sendTelegram(NotificationDestination $destination, array $alerts): void
    {
        $token = (string) $destination->secret('bot_token');
        $chatId = (string) ($destination->config['chat_id'] ?? '');

        $apiBase = "https://api.telegram.org/bot{$token}";
        $policy = ['allowed_hosts' => ['api.telegram.org'], 'require_https' => true];

        [$entry] = AlertPresenter::group($alerts);
        $thumbnail = AlertPresenter::attachment(AlertPresenter::details($entry['stream'], 188, 250), $this->presenter->options($entry)['attachment']);

        $caption = '<b>'.htmlspecialchars(AlertPresenter::headline($entry['stream']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."</b>\n"
            .$this->presenter->message($entry, 'telegram');

        $response = $thumbnail
            ? $this->http->post("{$apiBase}/sendPhoto", [
                'chat_id' => $chatId,
                'photo' => $thumbnail,
                'caption' => $caption,
                'parse_mode' => 'HTML',
            ], [], $policy)
            : $this->http->post("{$apiBase}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $caption,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ], [], $policy);

        self::ensureSuccessful($response, 'Telegram');
    }

    // ── Webhook ──────────────────────────────────────────────────────────

    /**
     * One request per batch with a fixed JSON payload (event
     * `stream.alerts.batch`), using the destination's method, headers,
     * query parameters and authentication.
     */
    private function sendWebhook(NotificationDestination $destination, array $alerts): void
    {
        $config = $destination->config ?? [];

        $payload = [];
        foreach (AlertPresenter::group($alerts) as $entry) {
            $s = $entry['stream'];
            $p = AlertPresenter::details($s, 188, 250);

            $payload[] = [
                'event' => 'stream.alert',
                'rules' => $entry['rules'],
                'channel' => $s->user_name,
                'channel_login' => $s->user_login,
                'title' => $s->title,
                'game' => $p['category'],
                'viewers' => $s->viewer_count,
                'language' => $s->language,
                'url' => $p['url'],
                'thumbnail' => $p['thumbnail'],
                'avatar' => $p['avatar'],
                'category_box_art' => $p['category_box_art'],
                'started_at' => $s->started_at?->toIso8601String(),
                'is_mature' => $s->is_mature,
                'tags' => $s->tags,
            ];
        }

        $options = ['query' => $destination->queryParameters()];
        $auth = $config['auth'] ?? 'none';
        if ($auth === 'basic') {
            $options['basic_auth'] = [(string) ($config['auth_username'] ?? ''), (string) $destination->secret('auth_password')];
        } elseif ($auth === 'bearer') {
            $options['bearer_token'] = (string) $destination->secret('auth_token');
        }

        $headers = [];
        foreach ($destination->headers() as $name => $value) {
            $replacesAuth = $auth !== 'none' && strcasecmp($name, 'Authorization') === 0;
            if (! $replacesAuth && ! NotificationDestination::isReservedHeader($name) && ! Text::hasControlChars($name.$value)) {
                $headers[$name] = $value;
            }
        }

        $response = $this->http->send((string) ($config['method'] ?? 'POST'), (string) $destination->secret('url'), [
            'event' => 'stream.alerts.batch',
            'count' => count($payload),
            'alerts' => $payload,
        ], $headers, $options);

        self::ensureSuccessful($response, 'The webhook endpoint');
    }

    // ── ntfy ─────────────────────────────────────────────────────────────

    /**
     * One plain-text message per stream, with title, avatar, and the rule's
     * click action, attachment and action buttons. An access token is sent
     * as a Bearer header, a user name and password as Basic authentication.
     */
    private function sendNtfy(NotificationDestination $destination, array $alerts): void
    {
        $config = $destination->config ?? [];
        $url = rtrim((string) ($config['server_url'] ?? ''), '/').'/'.rawurlencode((string) ($config['topic'] ?? ''));
        $prefix = trim((string) ($config['title_prefix'] ?? ''));

        $options = ['content_type' => 'text/plain'];
        if ($token = $destination->secret('access_token')) {
            $options['bearer_token'] = $token;
        } elseif (trim((string) ($config['username'] ?? '')) !== '') {
            $options['basic_auth'] = [(string) $config['username'], (string) $destination->secret('password')];
        }

        [$entry] = AlertPresenter::group($alerts);
        $p = AlertPresenter::details($entry['stream'], 188, 250);
        $notification = $this->presenter->options($entry);
        $title = trim($prefix.' '.AlertPresenter::headline($entry['stream']));

        $headers = [
            'Title' => '=?UTF-8?B?'.base64_encode($title).'?=',
        ];

        // Never put a value with whitespace or control characters into a
        // header (links from the presenter are checked already).
        if ($notification['click'] !== null && ! preg_match('/\s/', $notification['click']) && ! Text::hasControlChars($notification['click'])) {
            $headers['Click'] = $notification['click'];
        }
        if ($attach = AlertPresenter::attachment($p, $notification['attachment'])) {
            [$headers['Attach'], $headers['Filename']] = self::ntfyAttachment($attach, $notification['attachment']);
        }
        if ($p['avatar']) {
            $headers['Icon'] = $p['avatar'];
        }
        if ($notification['actions'] !== []) {
            // The JSON form of the header; json_encode() escapes every
            // non-ASCII and control character, so the value is plain ASCII.
            $headers['Actions'] = json_encode(array_map(fn (array $action) => [
                'action' => 'view',
                'label' => $action['label'],
                'url' => $action['url'],
            ], $notification['actions']), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        self::ensureSuccessful($this->http->send('POST', $url, $this->presenter->message($entry, 'plain'), $headers, $options), 'ntfy');
    }

    /**
     * The Attach URL and file name of an image. The stream preview gets a
     * cache-busting query, since Twitch keeps its URL while the picture changes.
     *
     * @return array{string, string}
     */
    private static function ntfyAttachment(string $url, string $kind): array
    {
        if ($kind === 'preview') {
            return [$url.'?t='.time(), 'preview.jpg'];
        }

        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $extension = in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) ? $extension : 'jpg';

        return [$url, ($kind === 'avatar' ? 'avatar' : 'box-art').'.'.$extension];
    }

    // ── Email ────────────────────────────────────────────────────────────

    /**
     * The recipients are the account's own; the SMTP server is the
     * installation's, set by an administrator.
     */
    private function sendEmail(NotificationDestination $destination, array $alerts): void
    {
        SmtpSettings::apply();
        // Laravel's default without a mail server: messages only go to a log.
        if (config('mail.default') === 'log') {
            throw new NoMailServer('No mail server is set up yet.');
        }

        $prefix = trim((string) ($destination->config['subject_prefix'] ?? ''));

        Mail::to($destination->recipients())->send(new StreamAlertMail($alerts, $prefix !== '' ? $prefix : null));
    }

    private function logFailure(string $message, Throwable $e, ?NotificationDestination $destination = null): void
    {
        Log::warning($message, array_filter([
            'destination' => $destination?->id,
            'exception' => $e::class,
            'error' => Redactor::message($e->getMessage()),
        ], fn ($value) => $value !== null));
    }
}
