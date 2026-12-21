<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Concerns\RelaysImages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Where an account stopped in a past broadcast. Title, channel and picture are
 * copies, so the "Continue watching" row needs no request to Twitch.
 */
class WatchPosition extends Model
{
    use BelongsToOwner, RelaysImages;

    /** @var array<int, string> */
    protected array $relayedImages = ['thumbnail_url'];

    /** Less than this is not worth resuming. */
    public const MIN_SECONDS = 60;

    /** Entries in the "Continue watching" row. */
    public const ROW_SIZE = 12;

    private const KEEP_DAYS = 90;

    protected $fillable = ['video_id', 'position', 'length', 'title', 'channel_login', 'channel_name', 'thumbnail_url'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'length' => 'integer'];
    }

    protected static function booted(): void
    {
        static::created(function (WatchPosition $position) {
            static::ownedBy((int) $position->owner_id)->where('updated_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        });
    }

    /** Only the credits are left: the last 2%, but at least 2 and at most 10 minutes. */
    public static function nearEnd(int $position, int $length): bool
    {
        return $length - $position < min(600, max(120, $length * 0.02));
    }

    /**
     * What is copied from TwitchGqlService::video().
     *
     * @param  array<string, mixed>  $video
     * @return array<string, mixed>
     */
    public static function videoColumns(array $video): array
    {
        return [
            'title' => mb_substr($video['title'], 0, 500),
            'channel_login' => $video['owner']['login'],
            'channel_name' => $video['owner']['display_name'],
            'thumbnail_url' => $video['thumbnail_url'],
        ];
    }

    /**
     * Adds how far the account is in each video of a list (0 to 1, null when not started).
     *
     * @param  array{items: list<array<string, mixed>>, cursor: ?string}  $page
     * @return array{items: list<array<string, mixed>>, cursor: ?string}
     */
    public static function withProgress(array $page, User $user): array
    {
        $positions = static::ownedBy($user)->whereIn('video_id', array_column($page['items'], 'id'))->get()->keyBy('video_id');
        $page['items'] = array_map(function (array $video) use ($positions) {
            $p = $positions->get($video['id']);

            return [...$video, 'progress' => $p ? round($p->position / max(1, $p->length), 4) : null];
        }, $page['items']);

        return $page;
    }

    /** @return list<array<string, mixed>> the "Continue watching" row, newest first */
    public static function row(User $user): array
    {
        return static::ownedBy($user)->latest('updated_at')->latest('id')->limit(self::ROW_SIZE)->get()
            ->map(fn (WatchPosition $p) => Arr::only($p->toArray(), $p->getFillable()))
            ->all();
    }
}
