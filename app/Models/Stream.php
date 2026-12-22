<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Concerns\RelaysImages;
use App\Support\Twitch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Stream extends Model
{
    use BelongsToOwner, HasFactory, RelaysImages;

    /** @var array<int, string> */
    protected array $relayedImages = ['thumbnail_url', 'profile_image_url', 'game_box_art_url'];

    protected $fillable = [
        'twitch_id',
        'user_id',
        'user_login',
        'user_name',
        'category_id',
        'game_name',
        'game_box_art_url',
        'title',
        'viewer_count',
        'avg_viewers',
        'language',
        'thumbnail_url',
        'profile_image_url',
        'started_at',
        'tags',
        'is_mature',
        'synced_at',
        'missing_since',
    ];

    protected function casts(): array
    {
        return [
            'viewer_count' => 'integer',
            'avg_viewers' => 'integer',
            'started_at' => 'datetime',
            'synced_at' => 'datetime',
            'missing_since' => 'datetime',
            'tags' => 'array',
            'is_mature' => 'boolean',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The stream in the shape Twitch's own lists have on the page (LiveStream), plus what the radar knows.
     *
     * @return array<string, mixed>
     */
    public function toLiveStream(): array
    {
        $images = $this->attributesToArray();

        return [
            'id' => $this->twitch_id,
            'login' => $this->user_login,
            'name' => $this->user_name,
            'title' => $this->title,
            'viewers' => $this->viewer_count,
            'language' => $this->language,
            'started_at' => $this->started_at,
            'tags' => $this->tags ?? [],
            'is_mature' => $this->is_mature,
            'category' => ($this->game_name ?: $this->category?->name) ?: null,
            'thumbnail_url' => $images['thumbnail_url'],
            'profile_image_url' => $images['profile_image_url'],
            'box_art_url' => $images['game_box_art_url'] ?: ($this->category?->attributesToArray()['box_art_url'] ?? null),
            'category_followed' => (bool) $this->category?->is_active,
            'created_at' => $this->created_at,
        ];
    }

    public function scopeForActiveCategories(Builder $query): Builder
    {
        return $query->whereHas('category', fn (Builder $q) => $q->where('is_active', true));
    }

    public function getThumbnailUrlSized(int $width = 440, int $height = 248): ?string
    {
        return Twitch::sizedImage($this->thumbnail_url, $width, $height);
    }

    public function getTwitchUrl(): string
    {
        return Twitch::channelUrl((string) $this->user_login);
    }
}
