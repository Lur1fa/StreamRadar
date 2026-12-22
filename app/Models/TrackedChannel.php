<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Concerns\RelaysImages;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TrackedChannel extends Model
{
    use BelongsToOwner, HasFactory, RelaysImages;

    /** @var array<int, string> */
    protected array $relayedImages = ['profile_image_url'];

    /** Columns in a configuration backup. */
    public const EXPORT_COLUMNS = ['twitch_user_id', 'user_login', 'user_name', 'profile_image_url', 'is_active'];

    protected $fillable = [
        'twitch_user_id',
        'user_login',
        'user_name',
        'profile_image_url',
        'is_active',
    ];

    /** Whether the account follows the channel; a paused one does not count. $login is lowercase, as Twitch keeps it. */
    public static function follows(User|int $user, string $login): bool
    {
        return self::ownedBy($user)->where('user_login', $login)->where('is_active', true)->exists();
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
