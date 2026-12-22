<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * A query parameter that picks one of a fixed set; the default when it is missing or not one of them.
     *
     * @param  array<int, string>  $allowed
     */
    protected static function option(Request $request, string $key, array $allowed, ?string $default): ?string
    {
        $value = $request->query($key);

        return in_array($value, $allowed, true) ? $value : $default;
    }
}
