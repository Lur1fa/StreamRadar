<?php

namespace App\Services\Watch;

use Carbon\CarbonImmutable;

final class AdDetector
{
    private const AD_CLASS = 'twitch-stitched-ad';

    /**
     * @param  list<DateRange>  $dateRanges
     */
    public static function isAd(Segment $s, array $dateRanges): bool
    {
        if ($s->title !== '' && ! str_starts_with($s->title, 'live')) {
            return true;
        }

        return self::coveringRange($s, $dateRanges) !== null;
    }

    /**
     * @return array{remaining: ?int}|null
     */
    public static function adBreak(MediaPlaylist $p): ?array
    {
        $last = $p->segments[array_key_last($p->segments)] ?? null;
        if ($last === null || ! self::isAd($last, $p->dateRanges)) {
            return null;
        }

        $range = self::coveringRange($last, $p->dateRanges);
        if ($range === null) {
            return ['remaining' => null];
        }

        $rangeEnd = self::time($range->startDate) + $range->duration;
        $lastEnd = self::time($last->programDateTime) + $last->duration;

        return ['remaining' => max(0, (int) ceil($rangeEnd - $lastEnd))];
    }

    /**
     * @param  list<DateRange>  $dateRanges
     */
    private static function coveringRange(Segment $s, array $dateRanges): ?DateRange
    {
        if ($s->programDateTime === null) {
            return null;
        }
        $t = self::time($s->programDateTime);
        if ($t === null) {
            return null;
        }

        foreach ($dateRanges as $r) {
            if ($r->class !== self::AD_CLASS || $r->duration === null) {
                continue;
            }
            $start = self::time($r->startDate);
            if ($start !== null && $t >= $start && $t < $start + $r->duration) {
                return $r;
            }
        }

        return null;
    }

    private static function time(?string $iso): ?float
    {
        if ($iso === null) {
            return null;
        }
        try {
            return (float) CarbonImmutable::parse($iso)->format('U.u');
        } catch (\Throwable) {
            return null;
        }
    }
}
