<?php

namespace App\Services\Watch;

final readonly class DateRange
{
    public function __construct(
        public string $id,
        public string $class,
        public string $startDate,
        public ?float $duration,
        /** The place of an ad in its break, from 0, and how many ads the break has. */
        public ?int $podPosition = null,
        public ?int $podLength = null,
    ) {}
}
