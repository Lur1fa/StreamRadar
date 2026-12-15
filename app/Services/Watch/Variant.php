<?php

namespace App\Services\Watch;

final readonly class Variant
{
    public function __construct(
        public string $name,
        public string $url,
        public int $bandwidth,
        public ?string $resolution,
        public ?string $codecs,
        public ?float $frameRate,
    ) {}
}
