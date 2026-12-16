<?php

namespace App\Services\Watch;

final readonly class DateRange
{
    public function __construct(
        public string $id,
        public string $class,
        public string $startDate,
        public ?float $duration,
    ) {}
}
