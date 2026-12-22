<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

final class Search
{
    /**
     * Rows with $text in one of the columns, whatever the case of A to Z. Unlike LIKE, "%" and "_" are ordinary
     * characters here, as someone who searches for "just_chatting" expects.
     *
     * @param  list<string>  $columns
     */
    public static function anyContains(Builder $query, array $columns, string $text): void
    {
        foreach ($columns as $column) {
            $query->orWhereRaw('instr(lower('.$query->getQuery()->getGrammar()->wrap($column).'), lower(?)) > 0', [$text]);
        }
    }
}
