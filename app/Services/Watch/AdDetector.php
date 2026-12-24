<?php

namespace App\Services\Watch;

use Carbon\CarbonImmutable;

final class AdDetector
{
    private const AD_CLASS = 'twitch-stitched-ad';

    /**
     * Chunk titles are only evidence of an ad when this playlist shows they are
     * meaningful: it has a stitched-ad DATERANGE or at least one `live` chunk.
     * Otherwise (e.g. Twitch renames its live titles) only DATERANGEs count, so
     * detection fails open and never drops the whole stream.
     */
    public static function titlesTrusted(MediaPlaylist $p): bool
    {
        foreach ($p->dateRanges as $r) {
            if ($r->class === self::AD_CLASS) {
                return true;
            }
        }
        foreach ($p->segments as $s) {
            if (str_starts_with($s->title, 'live')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<DateRange>  $dateRanges
     * @param  bool  $titlesTrusted  see titlesTrusted(); pass false to use DATERANGEs only
     */
    public static function isAd(Segment $s, array $dateRanges, bool $titlesTrusted = true): bool
    {
        if ($titlesTrusted && $s->title !== '' && ! str_starts_with($s->title, 'live')) {
            return true;
        }

        return self::coveringRange($s, $dateRanges) !== null;
    }

    public static function hasAd(MediaPlaylist $p): bool
    {
        $trusted = self::titlesTrusted($p);
        foreach ($p->segments as $s) {
            if (self::isAd($s, $p->dateRanges, $trusted)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The seconds left of the ad at the end of the playlist, and which of how many ads of the break it is.
     *
     * @return array{remaining: ?int, ad: ?int, ads: ?int}|null
     */
    public static function adBreak(MediaPlaylist $p): ?array
    {
        $last = $p->segments[array_key_last($p->segments)] ?? null;
        if ($last === null || ! self::isAd($last, $p->dateRanges, self::titlesTrusted($p))) {
            return null;
        }

        $range = self::coveringRange($last, $p->dateRanges);
        if ($range === null) {
            return ['remaining' => null, 'ad' => null, 'ads' => null];
        }

        $rangeEnd = self::time($range->startDate) + self::ms($range->duration);
        $lastEnd = self::time($last->programDateTime) + self::ms($last->duration);

        $numbered = $range->podPosition !== null && $range->podLength !== null && $range->podPosition >= 0 && $range->podPosition < $range->podLength;

        return [
            'remaining' => max(0, intdiv($rangeEnd - $lastEnd + 999, 1000)),
            'ad' => $numbered ? $range->podPosition + 1 : null,
            'ads' => $numbered ? $range->podLength : null,
        ];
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
            if ($start !== null && $t >= $start && $t < $start + self::ms($r->duration)) {
                return $r;
            }
        }

        return null;
    }

    private static function ms(float $seconds): int
    {
        return (int) round($seconds * 1000);
    }

    /** Epoch milliseconds, or null when unparseable. */
    private static function time(?string $iso): ?int
    {
        if ($iso === null) {
            return null;
        }
        try {
            $c = CarbonImmutable::parse($iso);

            return $c->getTimestamp() * 1000 + (int) $c->format('v');
        } catch (\Throwable) {
            return null;
        }
    }
}
