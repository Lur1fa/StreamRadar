<?php

namespace App\Services\Watch;

final class MasterPlaylist
{
    /**
     * @return list<Variant>
     */
    public static function parse(string $text): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $text);
        $variants = [];
        $pending = null;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, '#EXT-X-STREAM-INF:')) {
                $pending = HlsAttributes::parse(substr($line, 18));

                continue;
            }

            if ($line[0] === '#' || $pending === null) {
                continue;
            }

            $index = count($variants);
            $raw = $pending['STABLE-VARIANT-ID'] ?? $pending['IVS-NAME'] ?? 'v'.$index;
            $name = preg_replace('/[^a-z0-9_]/', '_', strtolower($raw));

            $variants[] = new Variant(
                $name,
                $line,
                (int) ($pending['BANDWIDTH'] ?? 0),
                $pending['RESOLUTION'] ?? null,
                $pending['CODECS'] ?? null,
                isset($pending['FRAME-RATE']) ? (float) $pending['FRAME-RATE'] : null,
            );
            $pending = null;
        }

        return $variants;
    }
}
