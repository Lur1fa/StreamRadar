<?php

namespace App\Services\Watch;

use InvalidArgumentException;

final readonly class MediaPlaylist
{
    /**
     * @param  list<Segment>  $segments
     * @param  list<DateRange>  $dateRanges
     */
    public function __construct(
        public int $targetDuration,
        public int $mediaSequence,
        public bool $ended,
        public ?string $mapUri,
        public array $segments,
        public array $dateRanges,
        public ?string $playlistType = null,
    ) {}

    public static function parse(string $text): self
    {
        $lines = preg_split('/\r\n|\n|\r/', ltrim($text, "\xEF\xBB\xBF"));
        if (trim($lines[0] ?? '') !== '#EXTM3U') {
            throw new InvalidArgumentException('Not an HLS playlist.');
        }

        $targetDuration = 0;
        $mediaSequence = 0;
        $ended = false;
        $mapUri = null;
        $playlistType = null;
        $segments = [];
        $dateRanges = [];
        $pdt = null;
        $discontinuity = false;
        $extinf = null;

        foreach (array_slice($lines, 1) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if ($line[0] !== '#') {
                if ($extinf !== null) {
                    $segments[] = new Segment($mediaSequence + count($segments), $line, $extinf[0], $extinf[1], $pdt, $discontinuity);
                    $extinf = null;
                    $pdt = null;
                    $discontinuity = false;
                }

                continue;
            }

            if (str_starts_with($line, '#EXT-X-TARGETDURATION:')) {
                $targetDuration = (int) substr($line, 22);
            } elseif (str_starts_with($line, '#EXT-X-MEDIA-SEQUENCE:')) {
                $mediaSequence = (int) substr($line, 22);
            } elseif (str_starts_with($line, '#EXT-X-PLAYLIST-TYPE:')) {
                $playlistType = trim(substr($line, 21));
            } elseif ($line === '#EXT-X-ENDLIST') {
                $ended = true;
            } elseif (str_starts_with($line, '#EXT-X-MAP:')) {
                $mapUri = HlsAttributes::parse(substr($line, 11))['URI'] ?? null;
            } elseif ($line === '#EXT-X-DISCONTINUITY') {
                $discontinuity = true;
            } elseif (str_starts_with($line, '#EXT-X-PROGRAM-DATE-TIME:')) {
                $pdt = substr($line, 25);
            } elseif (str_starts_with($line, '#EXTINF:')) {
                $value = substr($line, 8);
                $comma = strpos($value, ',');
                $extinf = $comma === false
                    ? [(float) $value, '']
                    : [(float) substr($value, 0, $comma), trim(substr($value, $comma + 1))];
            } elseif (str_starts_with($line, '#EXT-X-DATERANGE:')) {
                $a = HlsAttributes::parse(substr($line, 17));
                $dateRanges[] = new DateRange(
                    $a['ID'] ?? '',
                    $a['CLASS'] ?? '',
                    $a['START-DATE'] ?? '',
                    isset($a['DURATION']) ? (float) $a['DURATION'] : null,
                    self::integer($a['X-TV-TWITCH-AD-POD-POSITION'] ?? ''),
                    self::integer($a['X-TV-TWITCH-AD-POD-LENGTH'] ?? ''),
                );
            }
        }

        return new self($targetDuration, $mediaSequence, $ended, $mapUri, $segments, $dateRanges, $playlistType);
    }

    private static function integer(string $value): ?int
    {
        return ctype_digit($value) ? (int) $value : null;
    }
}
