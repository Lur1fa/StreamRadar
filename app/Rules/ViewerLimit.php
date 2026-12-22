<?php

namespace App\Rules;

/** A minimum number of viewers, the same for filters, alerts, settings and backups. */
final class ViewerLimit
{
    public const MAX = 100_000_000;

    /** @return list<string> */
    public static function rules(): array
    {
        return ['nullable', 'integer', 'min:0', 'max:'.self::MAX];
    }
}
