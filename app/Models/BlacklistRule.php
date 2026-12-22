<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Concerns\RelaysImages;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BlacklistRule extends Model
{
    use BelongsToOwner, HasFactory, RelaysImages;

    /** @var array<int, string> */
    protected array $relayedImages = ['profile_image_url'];

    public const CHANNEL = 'channel';

    public const KEYWORD = 'keyword';

    public const TAG = 'tag';

    public const TYPES = [self::CHANNEL, self::KEYWORD, self::TAG];

    /** How a keyword is looked for in a title (App\Support\TitleWords). */
    public const WORD_OPTIONS = ['whole_word', 'case', 'regex'];

    /** Columns in a configuration backup. */
    public const EXPORT_COLUMNS = ['type', 'value', 'twitch_user_id', 'profile_image_url', ...self::WORD_OPTIONS];

    protected $fillable = [
        'type',
        'value',
        'twitch_user_id',
        'profile_image_url',
        ...self::WORD_OPTIONS,
    ];

    protected $attributes = ['whole_word' => false, 'case' => false, 'regex' => false];

    protected function casts(): array
    {
        return array_fill_keys(self::WORD_OPTIONS, 'boolean');
    }

    public function scopeChannels($query)
    {
        return $query->where('type', self::CHANNEL);
    }

    public function scopeKeywords($query)
    {
        return $query->where('type', self::KEYWORD);
    }

    public function scopeTags($query)
    {
        return $query->where('type', self::TAG);
    }
}
