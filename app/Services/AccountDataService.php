<?php

namespace App\Services;

use App\Models\NotificationDestination;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Notifications\LegacyDestinations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Everything an account owns, handled as one unit: adopting data that has no
 * owner yet, moving it between accounts, and deleting it.
 */
class AccountDataService
{
    /** What an account configures. A target account must not have any of this before data is moved into it. */
    public const CONFIG_TABLES = ['categories', 'tag_filters', 'tracked_channels', 'blacklist_rules', 'alert_rules'];

    /** What the sync derives from that configuration. */
    public const DERIVED_TABLES = ['streams', 'history_events'];

    /**
     * Where the account's alerts go. Treated like its settings: moved along
     * with the rest, kept when a move replaces the target's data, and never
     * a reason to refuse a move.
     */
    public const DESTINATION_TABLES = ['notification_destinations'];

    /**
     * Handled like destinations. Not in TABLES: a migration from before this
     * table existed looks for data without an owner in those.
     */
    public const PRESET_TABLES = ['alert_presets'];

    public const TABLES = [...self::CONFIG_TABLES, ...self::DESTINATION_TABLES, ...self::DERIVED_TABLES];

    /**
     * Data that always had an owner. Kept out of TABLES, which older
     * migrations read before these tables exist.
     */
    public const PERSONAL_TABLES = ['watch_positions'];

    public function hasOrphans(): bool
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->whereNull('owner_id')->exists()) {
                return true;
            }
        }

        return DB::table('settings')->whereIn('key', [...Setting::ACCOUNT_KEYS, ...LegacyDestinations::KEYS])->exists();
    }

    /**
     * Give data without an owner to an account. Such data only exists when
     * the installation was upgraded from the time everything was shared:
     * rows with no owner, and per-account settings still in the shared table.
     *
     * @return array<string, int> rows adopted per table
     */
    public function adoptOrphans(User $user): array
    {
        return DB::transaction(function () use ($user) {
            $counts = [];

            foreach (self::TABLES as $table) {
                $counts[$table] = DB::table($table)->whereNull('owner_id')->update(['owner_id' => $user->id]);
            }

            // Values are copied as stored, so secrets stay encrypted throughout.
            $legacy = DB::table('settings')->whereIn('key', Setting::ACCOUNT_KEYS)->get();
            foreach ($legacy as $row) {
                $exists = DB::table('user_settings')->where('user_id', $user->id)->where('key', $row->key)->exists();
                if (! $exists) {
                    DB::table('user_settings')->insert([
                        'user_id' => $user->id,
                        'key' => $row->key,
                        'value' => $row->value,
                        'created_at' => $row->created_at ?? now(),
                        'updated_at' => now(),
                    ]);
                }
                Cache::forget("setting.{$row->key}");
            }
            DB::table('settings')->whereIn('key', Setting::ACCOUNT_KEYS)->delete();
            $counts['settings'] = $legacy->count();

            // Alert destinations of that time were settings keys; they become destinations.
            $old = DB::table('settings')->whereIn('key', LegacyDestinations::KEYS)->get();
            if ($old->isNotEmpty()) {
                $values = [];
                foreach ($old as $row) {
                    $values[$row->key] = LegacyDestinations::decode($row->key, $row->value);
                    Cache::forget("setting.{$row->key}");
                }
                $counts['notification_destinations'] = LegacyDestinations::import($user->id, $values);
                DB::table('settings')->whereIn('key', LegacyDestinations::KEYS)->delete();
            }

            self::flushSecretCaches();

            return $counts;
        });
    }

    /**
     * @return array<string, int> rows per table
     */
    public function counts(User $user): array
    {
        $counts = [];
        foreach ([...self::TABLES, ...self::PERSONAL_TABLES, ...self::PRESET_TABLES] as $table) {
            $counts[$table] = DB::table($table)->where('owner_id', $user->id)->count();
        }
        $counts['settings'] = DB::table('user_settings')->where('user_id', $user->id)->count();

        return $counts;
    }

    /** Whether the account has tracking, alert or blacklist configuration of its own. */
    public function hasConfiguration(User $user): bool
    {
        foreach (self::CONFIG_TABLES as $table) {
            if (DB::table($table)->where('owner_id', $user->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Move everything one account owns to another account. The source ends
     * up empty. The target must not have configuration of its own unless
     * $replace is set, in which case its data is deleted first.
     *
     * @return array<string, int> rows moved per table
     */
    public function move(User $from, User $to, bool $replace = false): array
    {
        if ($from->is($to)) {
            throw new \InvalidArgumentException('Source and target are the same account.');
        }

        if (! $replace && $this->hasConfiguration($to)) {
            throw new \RuntimeException('The target account already has followed categories, alerts or other data of its own.');
        }

        return DB::transaction(function () use ($from, $to, $replace) {
            if ($replace) {
                $this->purge($to, includingSettings: false);
            } else {
                // Derived rows of an account without configuration are leftovers.
                DB::table('streams')->where('owner_id', $to->id)->delete();
            }

            // One position per video and account: the source's wins.
            DB::table('watch_positions')->where('owner_id', $to->id)
                ->whereIn('video_id', DB::table('watch_positions')->where('owner_id', $from->id)->select('video_id'))
                ->delete();

            $counts = [];
            foreach ([...self::TABLES, ...self::PERSONAL_TABLES, ...self::PRESET_TABLES] as $table) {
                $counts[$table] = DB::table($table)->where('owner_id', $from->id)->update(['owner_id' => $to->id]);
            }

            // The source's settings win key by key; other settings of the target stay.
            $keys = DB::table('user_settings')->where('user_id', $from->id)->pluck('key');
            DB::table('user_settings')->where('user_id', $to->id)->whereIn('key', $keys)->delete();
            $counts['settings'] = DB::table('user_settings')->where('user_id', $from->id)->update(['user_id' => $to->id]);

            self::flushSecretCaches();

            return $counts;
        });
    }

    public function purge(User $user, bool $includingSettings = true): void
    {
        DB::transaction(function () use ($user, $includingSettings) {
            // stream_alert_tracking rows go with their alert rule (cascade).
            foreach (array_reverse([...self::CONFIG_TABLES, ...self::DERIVED_TABLES, ...self::PERSONAL_TABLES]) as $table) {
                DB::table($table)->where('owner_id', $user->id)->delete();
            }

            if ($includingSettings) {
                DB::table('user_settings')->where('user_id', $user->id)->delete();
                foreach ([...self::DESTINATION_TABLES, ...self::PRESET_TABLES] as $table) {
                    DB::table($table)->where('owner_id', $user->id)->delete();
                }
                self::flushSecretCaches();
            }
        });
    }

    /** The log redactor keeps decrypted secrets per store; data that moved invalidates both. */
    private static function flushSecretCaches(): void
    {
        UserSetting::flushSecretCache();
        NotificationDestination::flushSecretCache();
    }
}
