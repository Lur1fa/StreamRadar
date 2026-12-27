<?php

namespace App\Services\Watch;

use Carbon\CarbonImmutable;

/**
 * A live playlist we own: upstream chunks minus ads, renumbered so viewers
 * never see sequence gaps. One per channel and quality, persisted as state.
 *
 * Given the channel's LiveNumbering, chunks take the channel's numbers, so
 * every quality numbers the same chunk alike; without it (or for chunks with
 * no PDT) the timeline numbers its own chunks from zero.
 */
final class LiveTimeline
{
    public const WINDOW = 15;

    /**
     * @param  list<array{seq: int, uri: string, duration: float, pdt: ?string, disc: bool, cc?: int, at?: int}>  $segments  cc: the channel's discontinuity sequence number, for shared numbers; at: when the chunk was first listed (epoch seconds)
     * @param  array{remaining: ?int, ad?: ?int, ads?: ?int, at?: float}|null  $ad
     */
    private function __construct(
        private int $nextSeq = 0,
        private int $discSeq = 0,
        private ?string $lastPdt = null,
        private ?int $lastUseq = null,
        private bool $pendingDisc = false,
        private int $target = 0,
        private bool $ended = false,
        private ?array $ad = null,
        private ?string $map = null,
        private ?int $mapAt = null,
        private array $segments = [],
    ) {}

    /**
     * Malformed or partial state falls back to a fresh timeline (fail open).
     *
     * @param  array<string, mixed>|null  $state
     */
    public static function fromState(?array $state): self
    {
        if ($state === null) {
            return new self;
        }

        try {
            return self::hydrate($state) ?? new self;
        } catch (\Throwable) {
            return new self;
        }
    }

    /** @param  array<string, mixed>  $state */
    private static function hydrate(array $state): ?self
    {
        foreach (['next_seq', 'disc_seq'] as $k) {
            if (! isset($state[$k]) || ! is_numeric($state[$k])) {
                return null;
            }
        }
        if (! isset($state['segments']) || ! is_array($state['segments'])) {
            return null;
        }
        $segments = [];
        foreach ($state['segments'] as $s) {
            if (! is_array($s)
                || ! isset($s['seq'], $s['duration'], $s['uri'])
                || ! is_numeric($s['seq']) || ! is_numeric($s['duration']) || ! is_string($s['uri'])
                || ! array_key_exists('disc', $s)
                || (isset($s['pdt']) && ! is_string($s['pdt']))
                || (array_key_exists('cc', $s) && ! is_numeric($s['cc']))
                || (array_key_exists('at', $s) && ! is_numeric($s['at']))) {
                return null;
            }
            $segment = [
                'seq' => (int) $s['seq'],
                'uri' => $s['uri'],
                'duration' => (float) $s['duration'],
                'pdt' => $s['pdt'] ?? null,
                'disc' => (bool) $s['disc'],
            ];
            foreach (['cc', 'at'] as $k) {
                if (array_key_exists($k, $s)) {
                    $segment[$k] = (int) $s[$k];
                }
            }
            $segments[] = $segment;
        }

        return new self(
            nextSeq: (int) $state['next_seq'],
            discSeq: (int) $state['disc_seq'],
            lastPdt: is_string($state['last_pdt'] ?? null) ? $state['last_pdt'] : null,
            lastUseq: isset($state['last_useq']) && is_numeric($state['last_useq']) ? (int) $state['last_useq'] : null,
            pendingDisc: (bool) ($state['pending_disc'] ?? false),
            target: (int) ($state['target'] ?? 0),
            ended: (bool) ($state['ended'] ?? false),
            ad: is_array($state['ad'] ?? null) ? $state['ad'] : null,
            map: is_string($state['map'] ?? null) ? $state['map'] : null,
            mapAt: isset($state['map_at']) && is_numeric($state['map_at']) ? (int) $state['map_at'] : null,
            segments: $segments,
        );
    }

    /** @return array<string, mixed> */
    public function toState(): array
    {
        return [
            'next_seq' => $this->nextSeq,
            'disc_seq' => $this->discSeq,
            'last_pdt' => $this->lastPdt,
            'last_useq' => $this->lastUseq,
            'pending_disc' => $this->pendingDisc,
            'target' => $this->target,
            'ended' => $this->ended,
            'ad' => $this->ad,
            'map' => $this->map,
            'map_at' => $this->mapAt,
            'segments' => $this->segments,
        ];
    }

    public function ingest(MediaPlaylist $upstream, AdDetector $ads, ?LiveNumbering $numbering = null): void
    {
        if ($numbering !== null) {
            $this->seed($numbering);
        }
        $listedAt = (int) now()->timestamp;

        $this->target = max($this->target, $upstream->targetDuration);
        $this->ended = $upstream->ended;
        if ($upstream->mapUri !== $this->map || $this->mapAt === null) {
            $this->mapAt = $listedAt; // the init segment keeps one URL for as long as it is listed
        }
        $this->map = $upstream->mapUri;

        $lastMs = self::time($this->lastPdt);
        // Duration of the previous chunk (last in the window, then each upstream chunk in turn),
        // used to tell a contiguous chunk from one that follows a gap.
        $prevDurMs = (int) round(($this->segments[array_key_last($this->segments)]['duration'] ?? 0) * 1000);

        // Upstream restart: the whole window (even its newest chunk) is behind what we have seen.
        // Only detectable by sequence, so only for chunks without a usable PDT.
        $first = $upstream->segments[0] ?? null;
        $newest = $upstream->segments[array_key_last($upstream->segments)] ?? null;
        if ($first !== null && $this->lastUseq !== null && self::time($newest->programDateTime) === null
            && $newest->sequence < $this->lastUseq) {
            $this->lastUseq = $first->sequence - 1;
            $this->pendingDisc = true;
        }

        $titlesTrusted = $ads->titlesTrusted($upstream);

        foreach ($upstream->segments as $s) {
            $ms = self::time($s->programDateTime);

            $seen = $ms !== null
                ? ($lastMs !== null && $ms <= $lastMs + LiveNumbering::tolerance($prevDurMs))
                : ($this->lastUseq !== null && $s->sequence <= $this->lastUseq);
            if ($seen) {
                continue;
            }

            $this->lastUseq = $s->sequence;

            // An ad's PDT is not marked as seen: another session can still list the stream's own chunk for that time.
            if ($ads->isAd($s, $upstream->dateRanges, $titlesTrusted)) {
                $this->pendingDisc = true;

                continue;
            }

            $gap = $ms !== null && $lastMs !== null && $ms > $lastMs + $prevDurMs + 1000;
            if ($ms !== null) {
                $this->lastPdt = $s->programDateTime;
                $lastMs = $ms;
            }
            $prevDurMs = (int) round($s->duration * 1000);

            // After an ad always: the session that fills the gap can time its chunks a little differently.
            $disc = $this->pendingDisc || $gap || $s->discontinuity;
            $this->pendingDisc = false;

            if ($numbering !== null && $ms !== null) {
                $this->appendShared($numbering, $s, $ms, $disc, $listedAt);

                continue;
            }

            $this->segments[] = [
                'seq' => $this->nextSeq,
                'uri' => $s->uri,
                'duration' => $s->duration,
                'pdt' => $s->programDateTime,
                'disc' => $disc && $this->nextSeq > 0,
                'at' => $listedAt,
            ];
            $this->nextSeq++;
        }

        while (count($this->segments) > self::WINDOW) {
            $dropped = array_shift($this->segments);
            if ($dropped['disc']) {
                $this->discSeq++;
            }
        }
        // With shared numbers the channel's count of discontinuities is authoritative.
        $head = $this->segments[0] ?? null;
        if ($head !== null && isset($head['cc'])) {
            $this->discSeq = $head['cc'] - ($head['disc'] ? 1 : 0);
        }

        $ad = $ads->adBreak($upstream);
        $this->ad = $ad === null ? null : [...$ad, 'at' => (float) now()->format('U.u')];
    }

    /** The channel has gone offline: what is listed is all there will be. */
    public function end(): void
    {
        $this->ended = true;
        $this->ad = null;
    }

    /**
     * List what another quality of the channel lists, and go on after its last chunk. Only for chunks that need no init
     * segment (one is listed for the whole playlist) and have the channel's numbers, and not once the stream is over.
     */
    public function continueFrom(self $other): void
    {
        $last = $other->segments[array_key_last($other->segments)] ?? null;
        if ($last === null || ! isset($last['cc']) || $other->nextSeq <= $this->nextSeq
            || $this->map !== null || $other->map !== null || $this->ended || $other->ended) {
            return;
        }
        $this->segments = $other->segments;
        $this->nextSeq = $other->nextSeq;
        $this->discSeq = $other->discSeq;
        $this->lastPdt = $other->lastPdt;
        $this->target = max($this->target, $other->target);
        $this->pendingDisc = true;
    }

    /** Hand a numbering nobody has used yet (new, or expired) our last chunk to carry on from. */
    private function seed(LiveNumbering $numbering): void
    {
        $last = $this->segments[array_key_last($this->segments)] ?? null;
        $lastMs = $last !== null && isset($last['cc']) ? self::time($last['pdt']) : null;
        if ($last === null || $lastMs === null) {
            $numbering->seed($this->nextSeq);

            return;
        }
        $numbering->seed($last['seq'] + 1, $last['cc'], $lastMs, (int) round($last['duration'] * 1000));
    }

    /** Append a content chunk under the channel's numbers. */
    private function appendShared(LiveNumbering $numbering, Segment $s, int $ms, bool $disc, int $listedAt): void
    {
        $last = $this->segments[array_key_last($this->segments)] ?? null;
        // What this quality saw before the chunk only speaks for the channel when
        // this quality holds the channel's latest chunk; otherwise the PDT decides.
        $followsChannel = $last !== null && isset($last['cc']) && $last['seq'] === $numbering->last();
        $n = $numbering->number(
            $ms,
            (int) round($s->duration * 1000),
            $s->discontinuity || ($disc && $followsChannel),
            $last === null ? null : (int) round($last['duration'] * 1000),
        );
        if ($n === null) {
            // The channel has numbered past this chunk without it: leave it out.
            return;
        }

        if ($last !== null && (! isset($last['cc']) || $last['seq'] !== $n['seq'] - 1)) {
            // Our window no longer joins the channel's numbers (this quality fell
            // behind, or its state predates them): restart it from this chunk.
            $this->segments = [];
        }
        $this->segments[] = [
            'seq' => $n['seq'],
            'uri' => $s->uri,
            'duration' => $s->duration,
            'pdt' => $s->programDateTime,
            'disc' => $n['disc'],
            'cc' => $n['cc'],
            'at' => $listedAt,
        ];
        $this->nextSeq = $n['seq'] + 1;
    }

    /**
     * @param  \Closure(string, ?int): string  $chunkUrl  signs an upstream URL; gets the time the
     *                                                    chunk was first listed (the map's too) so
     *                                                    a chunk can keep one URL across reloads
     */
    public function render(\Closure $chunkUrl): string
    {
        $out = [
            '#EXTM3U',
            '#EXT-X-VERSION:6',
            '#EXT-X-TARGETDURATION:'.max(1, $this->target),
            '#EXT-X-MEDIA-SEQUENCE:'.($this->segments[0]['seq'] ?? $this->nextSeq),
            '#EXT-X-DISCONTINUITY-SEQUENCE:'.$this->discSeq,
        ];
        if ($this->map !== null) {
            $out[] = '#EXT-X-MAP:URI="'.$chunkUrl($this->map, $this->mapAt).'"';
        }
        foreach ($this->segments as $s) {
            if ($s['disc']) {
                $out[] = '#EXT-X-DISCONTINUITY';
            }
            if ($s['pdt'] !== null) {
                $out[] = '#EXT-X-PROGRAM-DATE-TIME:'.$s['pdt'];
            }
            $out[] = '#EXTINF:'.number_format($s['duration'], 3, '.', '').',live';
            $out[] = $chunkUrl($s['uri'], $s['at'] ?? null);
        }
        if ($this->ended) {
            $out[] = '#EXT-X-ENDLIST';
        }

        return implode("\n", $out)."\n";
    }

    /** @return array{remaining: ?int, ad?: ?int, ads?: ?int, at?: float}|null `at`: when the playlist was read, which `remaining` counts from */
    public function adBreak(): ?array
    {
        return $this->ad;
    }

    public function isEmpty(): bool
    {
        return $this->segments === [];
    }

    /** Epoch milliseconds, or null when absent or unparseable. */
    private static function time(?string $iso): ?int
    {
        if ($iso === null || trim($iso) === '') {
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
