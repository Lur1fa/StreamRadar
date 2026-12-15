<?php

namespace App\Models\Concerns;

use App\Services\Relay\ImageRelay;

/**
 * Models that carry Twitch CDN image URLs output them through the image
 * relay. Only serialisation changes: getAttribute(), only() and exports stay raw.
 *
 * @property array<int, string> $relayedImages
 */
trait RelaysImages
{
    public function attributesToArray(): array
    {
        $attributes = parent::attributesToArray();
        $relay = app(ImageRelay::class);

        foreach ($this->relayedImages as $key) {
            if (array_key_exists($key, $attributes)) {
                $attributes[$key] = $relay->url($attributes[$key]);
            }
        }

        return $attributes;
    }
}
