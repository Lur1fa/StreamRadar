<?php

namespace App\Services;

use App\Models\AlertPreset;
use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\ExcludedChannel;
use App\Models\TrackedChannel;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\AlertConditions;
use App\Support\Redactor;
use App\Support\Twitch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps followed and blocked channels, and those in "don't alert" lists, working
 * after a rename. Everything else finds them by login, which a streamer can
 * change; their Twitch id stays.
 */
class ChannelRefresh
{
    public function __construct(private TwitchGqlService $twitch) {}

    /** Changes nothing when Twitch can't be reached or no longer knows a channel. */
    public function run(): void
    {
        try {
            $this->fillMissingIds();
            $this->fillMissingBlockedIds();
            $this->followRenames();
            $this->followRenamesInExclusions();
        } catch (TwitchUnavailable $e) {
            Log::warning('Could not refresh the followed channels: '.Redactor::message($e->getMessage()));
        }
    }

    /** A channel followed while Twitch was down has its login in place of its id. */
    private function fillMissingIds(): void
    {
        $channels = TrackedChannel::query()->whereColumn('twitch_user_id', 'user_login')->get();
        $ids = $this->idsByLogin($channels->pluck('user_login')->unique()->values()->all());

        foreach ($channels as $channel) {
            $id = $ids[$channel->user_login] ?? null;
            if ($id === null) {
                continue;
            }

            // Also followed under an earlier name: followRenames() updates that one.
            if (TrackedChannel::ownedBy((int) $channel->owner_id)->where('twitch_user_id', $id)->whereKeyNot($channel->id)->exists()) {
                $channel->delete();
            } else {
                $channel->update(['twitch_user_id' => $id]);
            }
        }
    }

    /** A channel blocked while Twitch was down has no id, so a rename would unblock it. */
    private function fillMissingBlockedIds(): void
    {
        $rules = BlacklistRule::query()->channels()->whereNull('twitch_user_id')->get();
        // An @name or a twitch.tv address may be stored as it was typed: older versions did not read them.
        $logins = $rules->mapWithKeys(fn (BlacklistRule $rule) => [$rule->id => Twitch::loginFrom($rule->value)])
            ->filter(fn (string $login) => preg_match(Twitch::LOGIN_PATTERN, $login) === 1);
        $ids = $this->idsByLogin($logins->unique()->values()->all());

        foreach ($rules as $rule) {
            $login = $logins->get($rule->id);
            if ($login === null || ! $ids->has($login)) {
                continue;
            }

            if (BlacklistRule::ownedBy((int) $rule->owner_id)->channels()->where('value', $login)->whereKeyNot($rule->id)->exists()) {
                $rule->delete();
            } else {
                $rule->update(['value' => $login, 'twitch_user_id' => $ids[$login]]);
            }
        }
    }

    private function followRenames(): void
    {
        $channels = TrackedChannel::query()->whereColumn('twitch_user_id', '!=', 'user_login')->get();
        $blocked = BlacklistRule::query()->channels()->whereNotNull('twitch_user_id')->get();
        $users = collect($this->twitch->getUsersByIds($channels->concat($blocked)->pluck('twitch_user_id')->unique()->values()->all()))
            ->keyBy('id');

        foreach ($channels as $channel) {
            if ($user = $users->get($channel->twitch_user_id)) {
                DB::transaction(fn () => $this->updateChannel($channel, $user));
            }
        }

        foreach ($blocked as $rule) {
            $login = strtolower($users->get($rule->twitch_user_id)['login'] ?? $rule->value);
            if ($login === strtolower($rule->value)) {
                continue;
            }

            if (BlacklistRule::ownedBy((int) $rule->owner_id)->channels()->where('value', $login)->exists()) {
                $rule->delete();
            } else {
                $rule->update(['value' => $login]);
            }
        }
    }

    /** @param  array{id: string, login: string, display_name: string, profile_image_url: ?string}  $user */
    private function updateChannel(TrackedChannel $channel, array $user): void
    {
        $login = strtolower($user['login']);

        if ($login !== $channel->user_login) {
            AlertRule::ownedBy((int) $channel->owner_id)
                ->whereRaw('lower(streamer_login) = ?', [$channel->user_login])
                ->update(['streamer_login' => $login]);
        }

        $channel->update([
            'user_login' => $login,
            'user_name' => $user['display_name'],
            'profile_image_url' => $user['profile_image_url'] ?? $channel->profile_image_url,
        ]);
    }

    private function followRenamesInExclusions(): void
    {
        $listed = $this->excludedLogins();
        // Only what is still listed: a name that was renamed or removed may belong to another channel by now.
        $known = ExcludedChannel::query()->pluck('twitch_user_id', 'login')->only($listed);
        $new = $this->idsByLogin(array_values(array_filter($listed, fn (string $login) => ! $known->has($login))));
        $logins = collect($this->twitch->getUsersByIds($known->unique()->values()->all()))
            ->mapWithKeys(fn (array $user) => [$user['id'] => strtolower($user['login'])]);

        $renames = $known->map(fn (string $id, string|int $login) => $logins[$id] ?? (string) $login)
            ->reject(fn (string $current, string|int $login) => $current === (string) $login);
        $ids = $new->all();
        foreach ($known as $login => $id) {
            $ids[$renames[$login] ?? $login] = $id;
        }

        DB::transaction(function () use ($renames, $ids) {
            if ($renames->isNotEmpty()) {
                $this->renameExclusions($renames->all());
            }

            ExcludedChannel::query()->delete();
            foreach ($ids as $login => $id) {
                ExcludedChannel::create(['login' => (string) $login, 'twitch_user_id' => $id]);
            }
        });
    }

    /** @return list<string> */
    private function excludedLogins(): array
    {
        return AlertRule::query()->whereNotNull('exclude')->pluck('exclude')
            ->concat(AlertPreset::query()->pluck('parts')->map(fn (array $parts) => $parts['dont_alert']['exclude'] ?? null))
            ->flatMap(fn (?array $exclude) => $exclude['channels'] ?? [])
            ->map(strtolower(...))
            ->unique()->values()->all();
    }

    /** @param  array<string, string>  $renames  old login => new login */
    private function renameExclusions(array $renames): void
    {
        foreach (AlertRule::query()->whereNotNull('exclude')->get() as $rule) {
            $rule->update(['exclude' => AlertConditions::renameChannels($rule->exclude, $renames)]);
        }

        foreach (AlertPreset::all() as $preset) {
            $parts = $preset->parts;
            if (isset($parts['dont_alert']['exclude'])) {
                $parts['dont_alert']['exclude'] = AlertConditions::renameChannels($parts['dont_alert']['exclude'], $renames);
                $preset->update(['parts' => $parts]);
            }
        }
    }

    /**
     * @param  list<string>  $logins
     * @return Collection<string, string> login => Twitch id, without the logins Twitch does not know
     */
    private function idsByLogin(array $logins): Collection
    {
        return collect($this->twitch->getUsers($logins))
            ->mapWithKeys(fn (array $user) => [strtolower($user['login']) => (string) $user['id']]);
    }
}
