<?php

namespace App\Services;

use App\Models\AlertRule;
use App\Models\BlacklistRule;
use App\Models\TrackedChannel;
use App\Services\Twitch\TwitchGqlService;
use App\Services\Twitch\TwitchUnavailable;
use App\Support\Redactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Keeps followed and blocked channels working after a rename. Everything else
 * finds them by login, which a streamer can change; their Twitch id stays.
 */
class ChannelRefresh
{
    public function __construct(private TwitchGqlService $twitch) {}

    /** Changes nothing when Twitch can't be reached or no longer knows a channel. */
    public function run(): void
    {
        try {
            $this->fillMissingIds();
            $this->followRenames();
        } catch (TwitchUnavailable $e) {
            Log::warning('Could not refresh the followed channels: '.Redactor::message($e->getMessage()));
        }
    }

    /** A channel followed while Twitch was down has its login in place of its id. */
    private function fillMissingIds(): void
    {
        $channels = TrackedChannel::query()->whereColumn('twitch_user_id', 'user_login')->get();
        $ids = collect($this->twitch->getUsers($channels->pluck('user_login')->unique()->values()->all()))
            ->mapWithKeys(fn (array $user) => [strtolower($user['login']) => (string) $user['id']]);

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
}
