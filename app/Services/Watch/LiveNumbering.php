<?php

namespace App\Services\Watch;

/**
 * A channel's live chunk numbering, shared by all its qualities: each content
 * chunk's program-date-time maps to one media sequence number and one
 * discontinuity sequence number, given by whichever quality saw it first.
 * Numbers are gapless and grow with the PDT; ads never get one.
 */
final class LiveNumbering
{
    /** Chunks kept, newest first: four timeline windows, so a lagging quality still finds its chunks. */
    public const KEEP = 4 * LiveTimeline::WINDOW;

    /**
     * @param  array<int, array{0: int, 1: int, 2: bool}>  $chunks  PDT (epoch ms) => [seq, cc, disc], in PDT order
     */
    private function __construct(
        private int $next = 0,
        private int $cc = 0,
        private ?int $lastMs = null,
        private int $lastDurMs = 0,
        private array $chunks = [],
    ) {}

    /**
     * Malformed or partial state falls back to a fresh numbering (fail open).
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
        foreach (['next', 'cc', 'last_dur'] as $k) {
            if (! isset($state[$k]) || ! is_int($state[$k])) {
                return null;
            }
        }
        if (! array_key_exists('last_ms', $state) || ($state['last_ms'] !== null && ! is_int($state['last_ms']))
            || ! isset($state['chunks']) || ! is_array($state['chunks'])) {
            return null;
        }
        $chunks = [];
        foreach ($state['chunks'] as $ms => $c) {
            if (! is_int($ms) || ! is_array($c) || count($c) !== 3
                || ! is_int($c[0] ?? null) || ! is_int($c[1] ?? null) || ! is_bool($c[2] ?? null)) {
                return null;
            }
            $chunks[$ms] = [$c[0], $c[1], $c[2]];
        }

        return new self($state['next'], $state['cc'], $state['last_ms'], $state['last_dur'], $chunks);
    }

    /** @return array<string, mixed> */
    public function toState(): array
    {
        return [
            'next' => $this->next,
            'cc' => $this->cc,
            'last_ms' => $this->lastMs,
            'last_dur' => $this->lastDurMs,
            'chunks' => $this->chunks,
        ];
    }

    /**
     * Start a numbering nobody has used yet where the asking timeline left off:
     * after its last number and discontinuity, and after its last chunk's PDT
     * when known, so a gap since then is still a discontinuity. The timeline's
     * own numbers then never run backwards (after an upgrade, or once the store
     * has expired while the timeline survived).
     */
    public function seed(int $next, int $cc = 0, ?int $lastMs = null, int $lastDurMs = 0): void
    {
        if ($this->lastMs === null && $this->next === 0 && $this->chunks === []) {
            $this->next = $next;
            $this->cc = $cc;
            $this->lastMs = $lastMs;
            $this->lastDurMs = $lastDurMs;
        }
    }

    /** The number most recently given out, or null before the first. */
    public function last(): ?int
    {
        return $this->lastMs === null ? null : $this->next - 1;
    }

    /**
     * The numbers for the content chunk starting at $ms, assigning the next ones
     * if the channel has not seen it. Null when the channel's numbering has
     * already moved past it: it cannot be numbered without breaking the order.
     *
     * @param  bool  $disc  this quality saw a discontinuity right before it
     * @return array{seq: int, cc: int, disc: bool}|null
     */
    public function number(int $ms, int $durMs, bool $disc): ?array
    {
        if (isset($this->chunks[$ms])) {
            [$seq, $cc, $d] = $this->chunks[$ms];

            return ['seq' => $seq, 'cc' => $cc, 'disc' => $d];
        }
        if ($this->lastMs !== null && $ms <= $this->lastMs) {
            return null;
        }

        // A PDT gap since the channel's last chunk (an ad cut out, a stall) is a discontinuity.
        $gap = $this->lastMs !== null && $ms > $this->lastMs + $this->lastDurMs + 1000;
        $d = $this->lastMs !== null && ($disc || $gap);
        if ($d) {
            $this->cc++;
        }
        $this->chunks[$ms] = [$this->next, $this->cc, $d];
        $this->lastMs = $ms;
        $this->lastDurMs = $durMs;
        $this->next++;

        if (count($this->chunks) > self::KEEP) {
            $this->chunks = array_slice($this->chunks, -self::KEEP, null, true);
        }

        return ['seq' => $this->next - 1, 'cc' => $this->cc, 'disc' => $d];
    }
}
