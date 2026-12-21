<?php

namespace App\Services;

use App\Models\AlertPreset;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** A preset as sent by the browser or read from a backup, checked like an alert rule. */
class AlertPresetInput
{
    public function __construct(private AlertRuleInput $rule) {}

    /**
     * Errors are keyed by rule column (`exclude.channels.0`), as in the alert rule form.
     *
     * @param  array<string, mixed>  $data
     * @return array{name: string, parts: array<string, array<string, mixed>>}
     *
     * @throws ValidationException
     */
    public function validate(User $owner, array $data): array
    {
        $columns = AlertPreset::columns();
        $sent = is_array($data['parts'] ?? null) ? array_filter(array_intersect_key($data['parts'], $columns), is_array(...)) : [];

        $settings = [];
        foreach ($sent as $part => $values) {
            $settings += array_intersect_key($values, array_flip($columns[$part]));
        }

        $validated = Validator::make(
            ['name' => $data['name'] ?? null, 'parts' => array_keys($sent)] + $settings,
            ['name' => ['required', 'string', 'max:'.AlertPreset::MAX_NAME], 'parts' => ['required', 'array']] + AlertRuleInput::rules(creating: false),
            ['parts.required' => 'Choose what the preset fills in.'],
        )->validate();

        $settings = $this->rule->prepare($owner, $validated);

        return [
            'name' => $validated['name'],
            'parts' => array_map(
                fn (array $columns) => array_intersect_key($settings, array_flip($columns)),
                array_intersect_key($columns, $sent),
            ),
        ];
    }
}
