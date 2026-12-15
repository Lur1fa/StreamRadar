<?php

namespace App\Services\Watch;

final readonly class Segment
{
    public function __construct(
        public int $sequence,
        public string $uri,
        public float $duration,
        public string $title,
        public ?string $programDateTime,
        public bool $discontinuity,
    ) {}
}
