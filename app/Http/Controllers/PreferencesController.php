<?php

namespace App\Http\Controllers;

use App\Support\Preferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Saves the account's chat and player options as they are changed in Settings. */
class PreferencesController extends Controller
{
    /** Body: `{chat?: object, player?: object}`; each is merged over what is stored. */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $rules = [];
        foreach (Preferences::KINDS as $kind) {
            $rules[$kind] = ['sometimes', 'array'];
        }
        $validated = $request->validate($rules);

        // Check every kind before storing any, so a bad player value does not leave chat half saved.
        $errors = [];
        foreach ($validated as $kind => $patch) {
            if (! array_is_list($patch) || $patch === []) {
                $errors += Preferences::errors($kind, $patch);
            } else {
                $errors[$kind] = 'Must be an object.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($validated as $kind => $patch) {
            Preferences::save($user, $kind, $patch);
        }

        return response()->json(Preferences::forUser($user));
    }
}
