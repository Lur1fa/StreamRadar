<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Services\Notifications\DestinationType;
use App\Support\AlertConditions;
use App\Support\TitleWords;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property array<int, string|array{text: string, whole_word?: bool, case?: bool}>|null $keywords
 * @property array<string, array>|null $exclude
 * @property int[]|null $category_ids
 * @property string[]|null $category_tags
 * @property array<string, mixed>|null $notification_template
 */
class AlertRule extends Model
{
    use BelongsToOwner, HasFactory;

    protected $fillable = [
        'name',
        'streamer_login',
        'category_id',
        'category_ids',
        'lost_category',
        'category_tags',
        'match_mode',
        'min_viewers',
        'min_avg_viewers',
        'language',
        'keywords',
        'exclude',
        'notify_email',
        'notify_discord',
        'notify_telegram',
        'notify_webhook',
        'notify_ntfy',
        'notify_on_category_change',
        'notify_on_stream_start',
        'notification_template',
        'is_active',
    ];

    /**
     * Columns in a configuration backup. Categories are exported by Twitch
     * id instead (see SettingsController::export).
     *
     * @return string[]
     */
    public static function exportColumns(): array
    {
        return [
            'name', 'streamer_login', 'lost_category', 'category_tags', 'match_mode', 'min_viewers', 'min_avg_viewers', 'language', 'keywords', 'exclude',
            ...DestinationType::ruleFlags(),
            'notify_on_category_change', 'notify_on_stream_start', 'notification_template', 'is_active',
        ];
    }

    protected function casts(): array
    {
        return [
            'min_viewers' => 'integer',
            'min_avg_viewers' => 'integer',
            'keywords' => 'array',
            'exclude' => 'array',
            'category_ids' => 'array',
            'category_tags' => 'array',
            ...array_fill_keys(DestinationType::ruleFlags(), 'boolean'),
            'notify_on_category_change' => 'boolean',
            'notify_on_stream_start' => 'boolean',
            'is_active' => 'boolean',
            'notification_template' => 'array',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return HasMany<StreamAlertTracking, $this> */
    public function trackings(): HasMany
    {
        return $this->hasMany(StreamAlertTracking::class);
    }

    /** @return HasOne<StreamAlertTracking, $this> */
    public function latestTracking(): HasOne
    {
        return $this->hasOne(StreamAlertTracking::class)->whereNotNull('triggered_at')->latestOfMany('triggered_at');
    }

    /** Streams the rule would have alerted for, had "Don't alert if" not kept it quiet. */
    public function silenced(): HasMany
    {
        return $this->trackings()->whereNotNull('silenced_at');
    }

    public function isForSpecificStreamer(): bool
    {
        return $this->streamer_login !== null;
    }

    /**
     * An account stops following a category: its rules go on with their other categories. A rule without any other
     * is paused (`lost_category` holds the name) until its categories are chosen again.
     *
     * @return int rules paused
     */
    public static function loseCategory(Category $category): int
    {
        $paused = 0;
        foreach (self::ownedBy((int) $category->owner_id)->get() as $rule) {
            $ids = $rule->category_ids ?: array_filter([$rule->category_id]);
            if (! in_array($category->id, $ids)) {
                continue;
            }

            $left = array_values(array_diff(Category::ownIds((int) $category->owner_id, $ids), [$category->id]));
            $rule->update(['category_id' => null, 'category_ids' => $left, 'lost_category' => $left === [] ? $category->name : null]);
            $paused += $left === [] ? 1 : 0;
        }

        return $paused;
    }

    public function matchesStream(Stream $stream): bool
    {
        return $this->fitsConditions($stream) && ! $this->excludes($stream);
    }

    /** Whether the rule would alert for the stream without its "don't alert if" entries. */
    public function fitsConditions(Stream $stream): bool
    {
        if ($this->lost_category !== null) {
            return false;
        }

        if ($this->streamer_login && strtolower($this->streamer_login) !== strtolower($stream->user_login)) {
            return false;
        }

        if (! empty($this->category_ids)) {
            if (! in_array($stream->category_id, $this->category_ids)) {
                return false;
            }
        } elseif ($this->category_id && $this->category_id !== $stream->category_id) {
            return false;
        }

        if (! empty($this->category_tags)) {
            $categoryTags = $stream->category?->tags ?? [];
            $matched = ! empty(array_intersect(
                array_map('strtolower', $this->category_tags),
                array_map('strtolower', $categoryTags),
            ));
            if (! $matched) {
                return false;
            }
        }

        if ($this->min_viewers && $stream->viewer_count < $this->min_viewers) {
            return false;
        }

        if ($this->min_avg_viewers) {
            $avg = $stream->avg_viewers ?? $stream->viewer_count;
            if ($avg < $this->min_avg_viewers) {
                return false;
            }
        }

        if ($this->language && strtolower($this->language) !== strtolower($stream->language ?? '')) {
            return false;
        }

        if (! empty($this->keywords) && ! TitleWords::inTitle((string) $stream->title, $this->keywords)) {
            return false;
        }

        return true;
    }

    /** Whether one of the rule's "don't alert if" entries fits the stream. */
    public function excludes(Stream $stream): bool
    {
        return AlertConditions::excludes($this->exclude, (string) $stream->title, $stream->tags ?? [], (string) $stream->user_login);
    }
}
