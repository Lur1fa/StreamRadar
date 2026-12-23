<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Concerns\RelaysImages;
use App\Support\Twitch;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property string|null $box_art_url */
class Category extends Model
{
    use BelongsToOwner, HasFactory, RelaysImages;

    /** @var array<int, string> */
    protected array $relayedImages = ['box_art_url'];

    /** Columns in a configuration backup. */
    public const EXPORT_COLUMNS = ['twitch_id', 'name', 'box_art_url', 'is_active', 'notifications_enabled', 'use_global_filters', 'filter_source', 'min_viewers', 'min_avg_viewers', 'languages', 'keywords', 'tags'];

    protected $fillable = [
        'twitch_id',
        'name',
        'box_art_url',
        'is_active',
        'notifications_enabled',
        'use_global_filters',
        'filter_source',
        'min_viewers',
        'min_avg_viewers',
        'languages',
        'keywords',
        'tags',
    ];

    /**
     * The given ids that are categories of the account, in the given order.
     *
     * @param  array<int, int|string>  $ids
     * @return list<int>
     */
    public static function ownIds(User|int $owner, array $ids): array
    {
        $own = static::ownedBy($owner)->whereIn('id', $ids)->pluck('id')->all();

        return array_values(array_intersect(array_map('intval', $ids), $own));
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'notifications_enabled' => 'boolean',
            'use_global_filters' => 'boolean',
            'min_viewers' => 'integer',
            'min_avg_viewers' => 'integer',
            'languages' => 'array',
            'keywords' => 'array',
            'tags' => 'array',
        ];
    }

    /**
     * Box art is kept as a `{width}x{height}` template, so every view can ask for its own size. Twitch's old
     * category search (Helix) handed out 52x72 URLs, which no view could enlarge.
     */
    protected function boxArtUrl(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => Twitch::templateFromSized($value));
    }

    /** @return HasMany<Stream, $this> */
    public function streams(): HasMany
    {
        return $this->hasMany(Stream::class);
    }

    /** @return HasMany<AlertRule, $this> */
    public function alertRules(): HasMany
    {
        return $this->hasMany(AlertRule::class);
    }

    /** global, custom or tag:X; falls back to the legacy use_global_filters flag. */
    public function effectiveFilterSource(): string
    {
        return $this->filter_source ?: ($this->use_global_filters ? 'global' : 'custom');
    }

    public function effectiveFilters(): array
    {
        $source = $this->effectiveFilterSource();

        if (str_starts_with($source, 'tag:')) {
            $tag = substr($source, 4);
            $tagFilter = TagFilter::ownedBy((int) $this->owner_id)->where('tag', $tag)->first();
            if ($tagFilter) {
                return [
                    'min_viewers' => $tagFilter->min_viewers,
                    'min_avg_viewers' => $tagFilter->min_avg_viewers,
                    'languages' => $tagFilter->languages ?? [],
                    'keywords' => $tagFilter->keywords ?? [],
                ];
            }
        }

        if ($source === 'custom') {
            return [
                'min_viewers' => $this->min_viewers,
                'min_avg_viewers' => $this->min_avg_viewers,
                'languages' => $this->languages ?? [],
                'keywords' => $this->keywords ?? [],
            ];
        }

        // The account's own default filters
        $defaults = UserSetting::defaultFilters((int) $this->owner_id);

        return [
            ...$defaults,
            'min_viewers' => $defaults['min_viewers'] ?: null,
            'min_avg_viewers' => $defaults['min_avg_viewers'] ?: null,
        ];
    }

    /** The slug the category page route accepts, as resources/js/utils categoryUrl() builds it from a name. */
    public static function routeSlug(string $name): string
    {
        $slug = preg_replace('/-+/', '-', preg_replace('/\s+/u', '-', preg_replace('/[^a-z0-9\s-]/', '', str_replace('&', 'and', mb_strtolower($name)))));

        return substr($slug, 0, 100) ?: '-';
    }

    /**
     * Every tag used by the account's followed categories: the tags a tag filter can be made for.
     *
     * @return list<string>
     */
    public static function tagsFor(User|int $owner): array
    {
        return self::ownedBy($owner)->pluck('tags')->flatten()
            ->filter(fn ($tag) => is_string($tag) && $tag !== '')->unique()->sort()->values()->all();
    }

    public function getBoxArtUrlSized(int $width = 188, int $height = 250): ?string
    {
        return Twitch::sizedImage($this->box_art_url, $width, $height);
    }
}
