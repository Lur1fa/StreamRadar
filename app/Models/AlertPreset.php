<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Services\Notifications\DestinationType;
use App\Support\AlertConditions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Alert rule settings kept under a name. `parts` holds the rule columns of each part the preset fills in.
 * Applying it copies them: rules never depend on a preset. The browser does the same for a rule that is being
 * edited (resources/js/utils/alertPresets.ts).
 */
class AlertPreset extends Model
{
    use BelongsToOwner, HasFactory;

    public const MAX_NAME = 100;

    protected $fillable = ['name', 'parts'];

    protected function casts(): array
    {
        return ['parts' => 'array'];
    }

    /** @return array<string, string[]> part => rule columns */
    public static function columns(): array
    {
        return [
            'when' => ['notify_on_stream_start', 'notify_on_category_change', 'category_ids', 'category_tags'],
            'only_if' => ['min_viewers', 'min_avg_viewers', 'language', 'keywords'],
            'dont_alert' => ['exclude'],
            'send_to' => DestinationType::ruleFlags(),
            'notification' => ['notification_template'],
        ];
    }

    /** Copy the preset into a rule: "don't alert" entries are added, everything else is replaced. */
    public function applyTo(AlertRule $rule): void
    {
        foreach (self::columns() as $part => $columns) {
            $values = array_intersect_key($this->parts[$part] ?? [], array_flip($columns));

            if ($part === 'dont_alert') {
                $rule->exclude = AlertConditions::mergeExclusions($rule->exclude, $values['exclude'] ?? null);
                if ($rule->isForSpecificStreamer() && $rule->exclude !== null) {
                    $rule->fill(AlertConditions::normalize(['exclude' => ['channels' => []] + $rule->exclude]));
                }

                continue;
            }

            if (! empty($values['category_ids'])) {
                $values['category_ids'] = Category::ownIds((int) $rule->owner_id, $values['category_ids']);
                // Its categories are all gone: keep the rule's own rather than widen it to any category.
                if ($values['category_ids'] === []) {
                    unset($values['category_ids'], $values['category_tags']);
                }
            }
            if (array_key_exists('category_ids', $values)) {
                $values['category_id'] = null;
                $values['lost_category'] = null;
            }

            $rule->fill($values);
        }
    }
}
