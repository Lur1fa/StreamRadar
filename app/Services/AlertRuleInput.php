<?php

namespace App\Services;

use App\Models\Category;
use App\Models\User;
use App\Rules\TextList;
use App\Rules\ViewerLimit;
use App\Services\Notifications\DestinationType;
use App\Support\AlertConditions;
use Illuminate\Validation\ValidationException;

/** The settings that alert rules and presets have in common: how they are validated and stored. */
class AlertRuleInput
{
    public function __construct(private AlertTemplateValidator $templates) {}

    /**
     * @param  bool  $creating  when editing, a field that is not sent stays as it is
     * @return array<string, mixed>
     */
    public static function rules(bool $creating): array
    {
        $optional = $creating ? [] : ['sometimes'];

        return [
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['integer'],
            'category_tags' => ['nullable', 'array', new TextList],
            'min_viewers' => ViewerLimit::rules(),
            'min_avg_viewers' => ViewerLimit::rules(),
            'language' => ['nullable', 'string', 'max:10'],
            ...AlertConditions::rules(),
            ...array_fill_keys([...DestinationType::ruleFlags(), 'notify_on_category_change', 'notify_on_stream_start'], [...$optional, 'boolean']),
            'notification_template' => [...$optional, 'nullable', 'array'],
        ];
    }

    /**
     * Validated input as stored: own categories only, the template checked, the word lists tidied.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function prepare(User $owner, array $validated): array
    {
        // Ids of categories removed since the rule was written are dropped, so an old rule
        // stays editable. Without any left, the rule would be for any category.
        if (! empty($validated['category_ids'])) {
            $validated['category_ids'] = Category::ownIds($owner, $validated['category_ids']);
            if ($validated['category_ids'] === []) {
                throw ValidationException::withMessages(['category_ids' => 'You no longer follow these categories. Choose others.']);
            }
        }

        if (array_key_exists('notification_template', $validated)) {
            $validated['notification_template'] = $this->templates->validate($validated['notification_template']);
        }

        return AlertConditions::normalize($validated);
    }
}
