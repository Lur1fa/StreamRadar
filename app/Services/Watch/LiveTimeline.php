<?php

namespace App\Services\Watch;

use Carbon\CarbonImmutable;

/**
 * A live playlist we own: upstream chunks minus ads, renumbered from zero so
 * viewers never see sequence gaps. Shared per channel and persisted as state.
 */
final class LiveTimeline
{
    public const WINDOW = 15;

    /**
     * @param  list<array{seq: int, uri: string, duration: float, pdt: ?string, disc: bool}>  $segments
     * @param  array{remaining: ?int}|null  $ad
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
        private array $segments = [],
    ) {}

    /** @param  array<string, mixed>|null  $state */
    public static function fromState(?array $state): self
    {
        if ($state === null) {
            return new self;
        }

        return new self(
            nextSeq: (int) ($state['next_seq'] ?? 0),
            discSeq: (int) ($state['disc_seq'] ?? 0),
            lastPdt: $state['last_pdt'] ?? null,
            lastUseq: isset($state['last_useq']) ? (int) $state['last_useq'] : null,
            pendingDisc: (bool) ($state['pending_disc'] ?? false),
            target: (int) ($state['target'] ?? 0),
            ended: (bool) ($state['ended'] ?? false),
            ad: $state['ad'] ?? null,
            map: $state['map'] ?? null,
            segments: array_map(fn (array $s) => [
                'seq' => (int) $s['seq'],
                'uri' => (string) $s['uri'],
                'duration' => (float) $s['duration'],
                'pdt' => $s['pdt'] ?? null,
                'disc' => (bool) $s['disc'],
            ], array_values($state['segments'] ?? [])),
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
            'segments' => $this->segments,
        ];
    }

    public function ingest(MediaPlaylist $upstream, AdDetector $ads): void
    {
        $this->target = max($this->target, $upstream->targetDuration);
        $this->ended = $upstream->ended;
        $this->map = $upstream->mapUri;

        $lastMs = self::time($this->lastPdt);

        foreach ($upstream->segments as $s) {
            $ms = self::time($s->programDateTime);
            $seen = ($ms !== null && $lastMs !== null && $ms <= $lastMs)
                || ($s->programDateTime === null && $this->lastUseq !== null && $s->sequence <= $this->lastUseq);
            if ($seen) {
                continue;
            }

            if ($ms !== null) {
                $this->lastPdt = $s->programDateTime;
                $lastMs = $ms;
            }
            $this->lastUseq = $s->sequence;

            if ($ads->isAd($s, $upstream->dateRanges)) {
                $this->pendingDisc = true;

                continue;
            }

            $this->segments[] = [
                'seq' => $this->nextSeq,
                'uri' => $s->uri,
                'duration' => $s->duration,
                'pdt' => $s->programDateTime,
                'disc' => ($this->pendingDisc || $s->discontinuity) && $this->nextSeq > 0,
            ];
            $this->nextSeq++;
            $this->pendingDisc = false;
        }

        while (count($this->segments) > self::WINDOW) {
            $dropped = array_shift($this->segments);
            if ($dropped['disc']) {
                $this->discSeq++;
            }
        }

        $this->ad = $ads->adBreak($upstream);
    }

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
            $out[] = '#EXT-X-MAP:URI="'.$chunkUrl($this->map).'"';
        }
        foreach ($this->segments as $s) {
            if ($s['disc']) {
                $out[] = '#EXT-X-DISCONTINUITY';
            }
            if ($s['pdt'] !== null) {
                $out[] = '#EXT-X-PROGRAM-DATE-TIME:'.$s['pdt'];
            }
            $out[] = '#EXTINF:'.number_format($s['duration'], 3, '.', '').',live';
            $out[] = $chunkUrl($s['uri']);
        }
        if ($this->ended) {
            $out[] = '#EXT-X-ENDLIST';
        }

        return implode("\n", $out)."\n";
    }

    /** @return array{remaining: ?int}|null */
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
