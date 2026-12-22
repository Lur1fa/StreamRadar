<?php

namespace App\Http\Controllers;

use App\Models\AlertPreset;
use App\Models\AlertRule;
use App\Rules\TwitchLanguage;
use App\Services\AlertPresetInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The signed-in account's presets (Alerts → Presets). Another account's preset is a 404. */
class AlertPresetController extends Controller
{
    public function store(Request $request, AlertPresetInput $input): RedirectResponse
    {
        AlertPreset::createFor($request->user(), $this->validated($request, $input));

        return back()->with('success', 'Preset saved.');
    }

    public function update(Request $request, AlertPreset $preset, AlertPresetInput $input): RedirectResponse
    {
        $preset->update($this->validated($request, $input));

        return back()->with('success', 'Preset saved.');
    }

    /** Not in AlertPresetInput: a backup may hold a language that was accepted before. */
    private function validated(Request $request, AlertPresetInput $input): array
    {
        $request->validate(['parts.only_if.language' => ['nullable', new TwitchLanguage]]);

        return $input->validate($request->user(), $request->all());
    }

    public function destroy(AlertPreset $preset): RedirectResponse
    {
        $preset->delete();

        return back()->with('success', 'Preset deleted.');
    }

    /** Copy the preset into existing rules of the account. */
    public function apply(Request $request, AlertPreset $preset): RedirectResponse
    {
        $ids = $request->validate(['rule_ids' => ['required', 'array'], 'rule_ids.*' => ['integer']])['rule_ids'];

        $rules = AlertRule::ownedBy($request->user())->whereKey($ids)->get();
        DB::transaction(fn () => $rules->each(function (AlertRule $rule) use ($preset) {
            $preset->applyTo($rule);
            $rule->save();
        }));

        return back()->with('success', "Added \"{$preset->name}\" to {$rules->count()} ".($rules->count() === 1 ? 'rule.' : 'rules.'));
    }
}
