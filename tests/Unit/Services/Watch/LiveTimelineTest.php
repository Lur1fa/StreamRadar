<?php

use App\Services\Watch\AdDetector;
use App\Services\Watch\LiveNumbering;
use App\Services\Watch\LiveTimeline;
use App\Services\Watch\MediaPlaylist;

/**
 * @param  list<array{0: 'live'|'ad', 1: int}>  $chunks  kind and PDT offset in seconds (null offset = no PDT)
 */
function ltPlaylist(array $chunks, int $mediaSequence = 100, bool $ended = false, bool $pdt = true, ?string $rawPdt = null, int $shiftMs = 0): MediaPlaylist
{
    $base = (new DateTimeImmutable('2026-01-01T00:00:00.000Z'))->modify("{$shiftMs} milliseconds");
    $lines = ['#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-TARGETDURATION:2', "#EXT-X-MEDIA-SEQUENCE:{$mediaSequence}"];
    // Real Twitch always announces stitched ads with a DATERANGE.
    $adOffsets = array_map(fn ($c) => $c[1], array_filter($chunks, fn ($c) => $c[0] === 'ad'));
    if ($adOffsets && $pdt && $rawPdt === null) {
        $start = $base->modify('+'.min($adOffsets).' seconds')->format('Y-m-d\TH:i:s.000\Z');
        $lines[] = '#EXT-X-DATERANGE:ID="stitched-ad-1",CLASS="twitch-stitched-ad",START-DATE="'.$start.'",DURATION='.(max($adOffsets) - min($adOffsets) + 2).'.000';
    }
    foreach ($chunks as $i => [$kind, $offset]) {
        if ($rawPdt !== null) {
            $lines[] = '#EXT-X-PROGRAM-DATE-TIME:'.$rawPdt;
        } elseif ($pdt) {
            $lines[] = '#EXT-X-PROGRAM-DATE-TIME:'.$base->modify("+{$offset} seconds")->format('Y-m-d\TH:i:s.v\Z');
        }
        $title = $kind === 'ad' ? 'Amazon|1' : 'live';
        $lines[] = "#EXTINF:2.000,{$title}";
        $lines[] = "https://video.example/{$kind}-{$offset}-{$i}.ts";
    }
    if ($ended) {
        $lines[] = '#EXT-X-ENDLIST';
    }

    return MediaPlaylist::parse(implode("\n", $lines)."\n");
}

/** @return list<array{0: 'live'|'ad', 1: int}> */
function ltChunks(string $kind, int $from, int $count): array
{
    return array_map(fn ($i) => [$kind, ($from + $i) * 2], range(0, $count - 1));
}

function ltTimeline(): LiveTimeline
{
    return LiveTimeline::fromState(null);
}

function ltRendered(LiveTimeline $t): string
{
    return $t->render(fn (string $u) => $u);
}

function ltLines(string $text): array
{
    return explode("\n", trim($text));
}

test('first ingest of five live chunks starts at sequence 0 without discontinuities', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 5)), new AdDetector);
    $out = ltRendered($t);

    expect($out)->toContain('#EXT-X-MEDIA-SEQUENCE:0')
        ->and($out)->toContain('#EXT-X-TARGETDURATION:2')
        ->and($out)->toContain('#EXTINF:2.000,live')
        ->and(substr_count($out, '#EXTINF'))->toBe(5)
        ->and($out)->not->toContain('#EXT-X-DISCONTINUITY'."\n")
        ->and($out)->toContain('#EXT-X-DISCONTINUITY-SEQUENCE:0')
        ->and($out)->toContain('#EXT-X-PROGRAM-DATE-TIME:2026-01-01T00:00:00.000Z')
        ->and($t->adBreak())->toBeNull()
        ->and($t->isEmpty())->toBeFalse();
});

test('re-ingesting an overlapping playlist adds only new chunks', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 5)), new AdDetector);
    $t->ingest(ltPlaylist(ltChunks('live', 2, 5), 102), new AdDetector);
    $out = ltRendered($t);

    expect(substr_count($out, '#EXTINF'))->toBe(7)
        ->and($out)->toContain('#EXT-X-MEDIA-SEQUENCE:0')
        ->and($t->toState()['next_seq'])->toBe(7)
        ->and(array_column($t->toState()['segments'], 'seq'))->toBe([0, 1, 2, 3, 4, 5, 6]);
});

test('ads in the middle are removed and a discontinuity marks the return', function () {
    $t = ltTimeline();
    $mix = [...ltChunks('live', 0, 3), ...ltChunks('ad', 3, 2), ...ltChunks('live', 5, 2)];
    $t->ingest(ltPlaylist($mix), new AdDetector);
    $l = ltLines(ltRendered($t));

    expect(substr_count(implode("\n", $l), '#EXT-X-DISCONTINUITY'."\n"))->toBe(1)
        ->and(count(array_filter($l, fn ($x) => str_starts_with($x, '#EXTINF'))))->toBe(5);

    $disc = array_search('#EXT-X-DISCONTINUITY', $l, true);
    $extinfs = array_keys(array_filter($l, fn ($x) => str_starts_with($x, '#EXTINF')));
    expect($extinfs[3])->toBeGreaterThan($disc)
        ->and($extinfs[2])->toBeLessThan($disc)
        ->and($l[$disc + 1])->toStartWith('#EXT-X-PROGRAM-DATE-TIME')
        ->and($l[$disc + 2])->toStartWith('#EXTINF');
});

test("another session's chunks for the time of an ad go where the ad was", function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist([...ltChunks('live', 0, 3), ...ltChunks('ad', 3, 2)]), new AdDetector);
    expect($t->adBreak())->not->toBeNull();

    $t->ingest(ltPlaylist(ltChunks('live', 0, 6)), new AdDetector);
    $out = ltRendered($t);

    expect(substr_count($out, '#EXTINF'))->toBe(6)
        ->and(substr_count($out, '#EXT-X-DISCONTINUITY'."\n"))->toBe(1)
        ->and($t->adBreak())->toBeNull();
});

test('all-ads first ingest renders an empty playlist and an ad break', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('ad', 0, 3)), new AdDetector);
    $out = ltRendered($t);

    expect($out)->not->toContain('#EXTINF')
        ->and($out)->toContain('#EXT-X-MEDIA-SEQUENCE:0')
        ->and($t->adBreak())->not->toBeNull()
        ->and($t->isEmpty())->toBeTrue();

    $t->ingest(ltPlaylist([...ltChunks('ad', 0, 3), ...ltChunks('live', 3, 2)]), new AdDetector);
    $out = ltRendered($t);

    expect(substr_count($out, '#EXTINF'))->toBe(2)
        ->and($out)->not->toContain('#EXT-X-DISCONTINUITY'."\n")
        ->and($t->adBreak())->toBeNull();
});

test('the window keeps fifteen chunks and counts discontinuities that slide out', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist([...ltChunks('live', 0, 2), ...ltChunks('ad', 2, 1), ...ltChunks('live', 3, 19)]), new AdDetector);
    $state = $t->toState();

    expect(LiveTimeline::WINDOW)->toBe(15)
        ->and($state['segments'])->toHaveCount(15)
        ->and($state['segments'][0]['seq'])->toBe(6)
        ->and($state['disc_seq'])->toBe(1)
        ->and(ltRendered($t))->toContain('#EXT-X-MEDIA-SEQUENCE:6')
        ->and(ltRendered($t))->toContain('#EXT-X-DISCONTINUITY-SEQUENCE:1');
});

test('chunks without PDT are deduplicated by upstream sequence', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 4), 50, pdt: false), new AdDetector);
    $t->ingest(ltPlaylist(ltChunks('live', 2, 4), 52, pdt: false), new AdDetector);
    $out = ltRendered($t);

    expect(substr_count($out, '#EXTINF'))->toBe(6)
        ->and($out)->not->toContain('#EXT-X-PROGRAM-DATE-TIME');
});

test('an ended upstream renders ENDLIST', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 2), ended: true), new AdDetector);

    expect(ltRendered($t))->toEndWith("#EXT-X-ENDLIST\n");

    $t2 = ltTimeline();
    $t2->ingest(ltPlaylist(ltChunks('live', 0, 2)), new AdDetector);
    expect(ltRendered($t2))->not->toContain('#EXT-X-ENDLIST');
});

test('state round-trips', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist([...ltChunks('live', 0, 3), ...ltChunks('ad', 3, 2)]), new AdDetector);
    $state = $t->toState();
    $copy = LiveTimeline::fromState(json_decode(json_encode($state), true));

    expect($copy->toState())->toBe($state)
        ->and(ltRendered($copy))->toBe(ltRendered($t))
        ->and($copy->adBreak())->toBe($t->adBreak());

    $copy->ingest(ltPlaylist([...ltChunks('live', 0, 3), ...ltChunks('ad', 3, 2), ...ltChunks('live', 5, 1)]), new AdDetector);
    expect($copy->toState()['pending_disc'])->toBeFalse()
        ->and(substr_count(ltRendered($copy), '#EXTINF'))->toBe(4)
        ->and(ltRendered($copy))->toContain('#EXT-X-DISCONTINUITY'."\n");
});

test('renders the same sequence numbers for different signers', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 4)), new AdDetector);
    $a = ltLines($t->render(fn ($u) => "/relay/a/{$u}"));
    $b = ltLines($t->render(fn ($u) => "/relay/b/{$u}"));
    $pick = fn (array $l) => array_values(array_filter($l, fn ($x) => str_starts_with($x, '#EXTINF') || str_starts_with($x, '#EXT-X-MEDIA-SEQUENCE')));

    expect($pick($a))->toBe($pick($b))
        ->and($a)->not->toBe($b);
});

test('an upstream restart without PDT is appended with one discontinuity', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 4), 500, pdt: false), new AdDetector);
    $t->ingest(ltPlaylist(ltChunks('live', 0, 3), 7, pdt: false), new AdDetector);
    $out = ltRendered($t);

    expect(array_column($t->toState()['segments'], 'seq'))->toBe([0, 1, 2, 3, 4, 5, 6])
        ->and(substr_count($out, '#EXT-X-DISCONTINUITY'."\n"))->toBe(1)
        ->and(array_column($t->toState()['segments'], 'disc'))->toBe([false, false, false, false, true, false, false]);

    $t->ingest(ltPlaylist(ltChunks('live', 0, 3), 7, pdt: false), new AdDetector);
    expect($t->toState()['next_seq'])->toBe(7);
});

test('a PDT gap marks a discontinuity and consecutive chunks do not', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 3)), new AdDetector);
    expect(substr_count(ltRendered($t), '#EXT-X-DISCONTINUITY'."\n"))->toBe(0);

    $t->ingest(ltPlaylist([...ltChunks('live', 0, 3), ...ltChunks('live', 18, 2)]), new AdDetector);
    expect(array_column($t->toState()['segments'], 'disc'))->toBe([false, false, false, true, false]);
});

test('malformed state falls back to a fresh timeline', function () {
    $fresh = ltTimeline()->toState();
    $good = ltTimeline();
    $good->ingest(ltPlaylist(ltChunks('live', 0, 2)), new AdDetector);
    $broken = $good->toState();
    unset($broken['segments'][1]['uri']);

    foreach ([['segments' => 'x'], $broken, [], ['next_seq' => 'a', 'disc_seq' => 0, 'segments' => []]] as $bad) {
        expect(LiveTimeline::fromState($bad)->toState())->toBe($fresh);
    }
    expect(LiveTimeline::fromState(null)->toState())->toBe($fresh);
});

test('an empty or unparseable PDT is deduplicated by sequence', function () {
    foreach (['', 'garbage'] as $raw) {
        $t = ltTimeline();
        $p = ltPlaylist(ltChunks('live', 0, 1), 10, rawPdt: $raw);
        $t->ingest($p, new AdDetector);
        $t->ingest($p, new AdDetector);

        expect($t->toState()['next_seq'])->toBe(1)
            ->and($t->toState()['last_pdt'])->toBeNull();
    }
});

test('unknown chunk titles with no stitched-ad range are all kept (fail open)', function () {
    $lines = ['#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-TARGETDURATION:2', '#EXT-X-MEDIA-SEQUENCE:5'];
    foreach (range(0, 3) as $i) {
        $lines[] = '#EXT-X-PROGRAM-DATE-TIME:2026-01-01T00:00:0'.($i * 2).'.000Z';
        $lines[] = '#EXTINF:2.000,segment';
        $lines[] = "https://video.example/s{$i}.ts";
    }
    $p = MediaPlaylist::parse(implode("\n", $lines)."\n");

    $t = ltTimeline();
    $t->ingest($p, new AdDetector);

    expect(AdDetector::titlesTrusted($p))->toBeFalse()
        ->and(substr_count(ltRendered($t), '#EXTINF'))->toBe(4)
        ->and($t->adBreak())->toBeNull();
});

/**
 * Sequence and discontinuity sequence number of every chunk in a rendered playlist, keyed by PDT.
 *
 * @return array<string, array{seq: int, cc: int}>
 */
function ltNumbers(string $playlist): array
{
    $seq = $cc = null;
    $pdt = null;
    $out = [];
    foreach (ltLines($playlist) as $line) {
        if (str_starts_with($line, '#EXT-X-MEDIA-SEQUENCE:')) {
            $seq = (int) substr($line, 22);
        } elseif (str_starts_with($line, '#EXT-X-DISCONTINUITY-SEQUENCE:')) {
            $cc = (int) substr($line, 30);
        } elseif ($line === '#EXT-X-DISCONTINUITY') {
            $cc++;
        } elseif (str_starts_with($line, '#EXT-X-PROGRAM-DATE-TIME:')) {
            $pdt = substr($line, 25);
        } elseif (str_starts_with($line, '#EXTINF')) {
            $out[$pdt] = ['seq' => $seq, 'cc' => $cc];
            $seq++;
        }
    }

    return $out;
}

/**
 * One variant's ingest against the channel's numbering store, persisted through
 * state the way LivePlaylistService keeps it in the cache.
 */
function ltShared(LiveTimeline $t, array &$store, MediaPlaylist $p): void
{
    $numbering = LiveNumbering::fromState(json_decode(json_encode($store), true));
    $t->ingest($p, new AdDetector, $numbering);
    $store = $numbering->toState();
}

/** Chunks present in both renders must carry identical numbers, and there must be some. */
function ltExpectAligned(LiveTimeline $a, LiveTimeline $b, int $minShared = 1): void
{
    $na = ltNumbers(ltRendered($a));
    $nb = ltNumbers(ltRendered($b));
    $shared = array_intersect_key($na, $nb);

    expect(count($shared))->toBeGreaterThanOrEqual($minShared)
        ->and(array_intersect_key($nb, $na))->toBe($shared);
}

/** Rendered sequence numbers run without gaps (implicit in HLS) and match the stored ones. */
function ltExpectGapless(LiveTimeline $t): void
{
    $seqs = array_column($t->toState()['segments'], 'seq');
    expect($seqs)->toBe($seqs === [] ? [] : range($seqs[0], $seqs[0] + count($seqs) - 1))
        ->and(array_column(ltNumbers(ltRendered($t)), 'seq'))->toBe($seqs);
}

test('variants first requested at different times share sequence numbers', function () {
    $store = [];
    $a = ltTimeline();
    $b = ltTimeline();

    ltShared($a, $store, ltPlaylist(ltChunks('live', 0, 6), 100));
    ltShared($a, $store, ltPlaylist(ltChunks('live', 3, 6), 103));
    ltShared($a, $store, ltPlaylist(ltChunks('live', 6, 6), 106));
    ltShared($b, $store, ltPlaylist(ltChunks('live', 6, 6), 106));

    expect(ltNumbers(ltRendered($b))['2026-01-01T00:00:12.000Z']['seq'])->toBe(6);
    ltExpectAligned($a, $b, 6);
    ltExpectGapless($a);
    ltExpectGapless($b);

    // Both keep polling, in either order, and stay aligned as their windows slide.
    foreach (range(4, 12) as $w) {
        $p = ltPlaylist(ltChunks('live', $w * 3, 6), 100 + $w * 3);
        $w % 2 ? ltShared($b, $store, $p) : ltShared($a, $store, $p);
        $w % 2 ? ltShared($a, $store, $p) : ltShared($b, $store, $p);
        ltExpectAligned($a, $b, 6);
    }
    ltExpectGapless($a);
    ltExpectGapless($b);
});

test('a session that times the same chunks a little differently repeats and drops none', function (int $shiftMs) {
    $store = [];
    [$a, $b] = [ltTimeline(), ltTimeline()];
    ltShared($a, $store, ltPlaylist([...ltChunks('live', 0, 3), ...ltChunks('ad', 3, 2)]));
    ltShared($b, $store, ltPlaylist(ltChunks('live', 0, 2)));

    ltShared($a, $store, ltPlaylist(ltChunks('live', 0, 6), shiftMs: $shiftMs));
    ltShared($b, $store, ltPlaylist(ltChunks('live', 0, 7), shiftMs: $shiftMs));
    ltShared($a, $store, ltPlaylist(ltChunks('live', 1, 7), shiftMs: $shiftMs));

    $chunks = fn (LiveTimeline $t) => array_map(fn (array $s) => [$s['seq'], explode('-', $s['uri'])[1]], $t->toState()['segments']);
    expect($chunks($a))->toBe(array_map(fn (int $i) => [$i, (string) ($i * 2)], range(0, 7)))
        ->and($chunks($b))->toBe(array_map(fn (int $i) => [$i, (string) ($i * 2)], range(0, 6)));
})->with([2, -2, 400, -400]);

test('the chunk after a very short one gets its own number in every quality', function () {
    $list = fn (int $count) => MediaPlaylist::parse(implode("\n", ['#EXTM3U', '#EXT-X-TARGETDURATION:2', '#EXT-X-MEDIA-SEQUENCE:0', ...array_merge(...array_slice([
        ['#EXT-X-PROGRAM-DATE-TIME:2026-01-01T00:00:00.000Z', '#EXTINF:2.000,live', 'https://video.example/0.ts'],
        ['#EXT-X-PROGRAM-DATE-TIME:2026-01-01T00:00:02.000Z', '#EXTINF:0.235,live', 'https://video.example/1.ts'],
        ['#EXT-X-PROGRAM-DATE-TIME:2026-01-01T00:00:02.235Z', '#EXTINF:1.000,live', 'https://video.example/2.ts'],
        ['#EXT-X-PROGRAM-DATE-TIME:2026-01-01T00:00:03.235Z', '#EXTINF:2.000,live', 'https://video.example/3.ts'],
    ], 0, $count))])."\n");
    $store = [];
    [$a, $b] = [ltTimeline(), ltTimeline()];
    ltShared($a, $store, $list(2));
    ltShared($b, $store, $list(3));
    ltShared($a, $store, $list(4));
    ltShared($b, $store, $list(4));

    foreach ([$a, $b] as $t) {
        expect(array_column($t->toState()['segments'], 'uri', 'seq'))
            ->toBe(array_map(fn (int $i) => "https://video.example/{$i}.ts", range(0, 3)));
    }
});

test('a chunk that starts more than half a second after another is not the same one', function () {
    $numbering = LiveNumbering::fromState(null);
    $first = $numbering->number(10_000, 4000, false);

    expect($numbering->number(10_500, 4000, false)['seq'])->toBe($first['seq'])
        ->and($numbering->number(10_600, 4000, false)['seq'])->toBe($first['seq'] + 1);
});

test('the end of a stream ends its ad break', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist([...ltChunks('live', 0, 3), ...ltChunks('ad', 3, 2)]), new AdDetector);
    expect($t->adBreak())->not->toBeNull();

    $t->end();
    expect($t->adBreak())->toBeNull();
});

test('variants stay aligned across an ad break', function () {
    $store = [];
    $a = ltTimeline();
    $b = ltTimeline();
    $ad = [...ltChunks('live', 0, 4), ...ltChunks('ad', 4, 3), ...ltChunks('live', 7, 4)];

    ltShared($a, $store, ltPlaylist(ltChunks('live', 0, 4)));
    // B is first to see the end of the break; its numbering must hold for A too.
    ltShared($b, $store, ltPlaylist($ad));
    ltShared($a, $store, ltPlaylist($ad));

    foreach ([$a, $b] as $t) {
        expect(substr_count(ltRendered($t), '#EXTINF'))->toBe(8)
            ->and(ltRendered($t))->not->toContain('ad-')
            ->and(substr_count(ltRendered($t), '#EXT-X-DISCONTINUITY'."\n"))->toBe(1);
        ltExpectGapless($t);
    }
    ltExpectAligned($a, $b, 8);
    expect(ltNumbers(ltRendered($a))['2026-01-01T00:00:14.000Z'])->toBe(['seq' => 4, 'cc' => 1]);

    // A third variant joins mid-break and still lands on the same numbers.
    $c = ltTimeline();
    ltShared($c, $store, ltPlaylist([...ltChunks('ad', 5, 2), ...ltChunks('live', 7, 4)], 105));
    ltExpectAligned($a, $c, 4);
    expect(ltRendered($c))->not->toContain('ad-');

    // Once the discontinuity slides out of every window the sequences still agree.
    foreach (range(1, 8) as $w) {
        $p = ltPlaylist(ltChunks('live', 7 + $w * 3, 6), 107 + $w * 3);
        foreach ([$a, $b, $c] as $t) {
            ltShared($t, $store, $p);
        }
    }
    foreach ([$a, $b, $c] as $t) {
        expect(ltRendered($t))->toContain('#EXT-X-DISCONTINUITY-SEQUENCE:1')
            ->and(ltRendered($t))->not->toContain('#EXT-X-DISCONTINUITY'."\n");
        ltExpectGapless($t);
    }
    ltExpectAligned($a, $b, 15);
    ltExpectAligned($a, $c, 15);
});

test('numbering survives an upstream session restart', function () {
    $store = [];
    $a = ltTimeline();
    $b = ltTimeline();

    ltShared($a, $store, ltPlaylist(ltChunks('live', 0, 5), 4000));
    ltShared($b, $store, ltPlaylist(ltChunks('live', 0, 5), 4000));
    // New playback session: upstream sequence restarts at 0, PDTs carry on.
    ltShared($a, $store, ltPlaylist(ltChunks('live', 3, 5), 0));
    ltShared($b, $store, ltPlaylist(ltChunks('live', 5, 5), 0));
    ltShared($a, $store, ltPlaylist(ltChunks('live', 5, 5), 2));

    expect(array_column($a->toState()['segments'], 'seq'))->toBe(range(0, 9))
        ->and(array_column($b->toState()['segments'], 'seq'))->toBe(range(0, 9))
        ->and(ltRendered($a))->not->toContain('#EXT-X-DISCONTINUITY'."\n");
    ltExpectAligned($a, $b, 10);
});

test('a variant that falls behind the channel catches up on the shared numbers', function () {
    $store = [];
    $a = ltTimeline();
    $b = ltTimeline();

    ltShared($a, $store, ltPlaylist(ltChunks('live', 0, 6)));
    ltShared($b, $store, ltPlaylist(ltChunks('live', 0, 6)));
    // B is not polled while A moves on past what B's next window still holds.
    foreach (range(1, 5) as $w) {
        ltShared($a, $store, ltPlaylist(ltChunks('live', $w * 4, 6)));
    }
    ltShared($b, $store, ltPlaylist(ltChunks('live', 22, 6)));

    ltExpectGapless($b);
    ltExpectAligned($a, $b, 4);
    expect(ltNumbers(ltRendered($b)))->toHaveKey('2026-01-01T00:00:54.000Z');
});

test('a chunk the channel numbering has already passed is left out', function () {
    $store = [];
    $a = ltTimeline();
    $b = ltTimeline();

    ltShared($a, $store, ltPlaylist(ltChunks('live', 4, 4)));
    // B's window reaches further back than anything A numbered.
    ltShared($b, $store, ltPlaylist(ltChunks('live', 0, 8)));

    expect(array_keys(ltNumbers(ltRendered($b))))->toBe(array_keys(ltNumbers(ltRendered($a))));
    ltExpectAligned($a, $b, 4);
    ltExpectGapless($b);
});

test('a timeline from before shared numbering moves onto the shared numbers', function () {
    $store = [];
    $a = ltTimeline();
    ltShared($a, $store, ltPlaylist(ltChunks('live', 0, 30)));

    // Per-variant state written before the upgrade: its own numbers, no shared ones.
    $legacy = ltTimeline();
    $legacy->ingest(ltPlaylist(ltChunks('live', 20, 10)), new AdDetector);
    $old = LiveTimeline::fromState(json_decode(json_encode($legacy->toState()), true));

    $p = ltPlaylist(ltChunks('live', 26, 6));
    ltShared($a, $store, $p);
    ltShared($old, $store, $p);

    ltExpectGapless($old);
    ltExpectAligned($a, $old, 2);
});

test('chunks without PDT keep per-variant numbering under a shared store', function () {
    $store = [];
    $t = ltTimeline();
    ltShared($t, $store, ltPlaylist(ltChunks('live', 0, 4), 50, pdt: false));
    ltShared($t, $store, ltPlaylist(ltChunks('live', 2, 4), 52, pdt: false));

    expect(array_column($t->toState()['segments'], 'seq'))->toBe(range(0, 5));
});

test('the numbering store round-trips, prunes old chunks and fails open', function () {
    $store = [];
    $t = ltTimeline();
    foreach (range(0, 200) as $w) {
        ltShared($t, $store, ltPlaylist(ltChunks('live', $w * 5, 5)));
    }
    $n = LiveNumbering::fromState($store);

    expect($n->toState())->toBe($store)
        ->and(count($store['chunks']))->toBeLessThanOrEqual(LiveNumbering::KEEP)
        ->and($store['next'])->toBe(1005);

    $fresh = LiveNumbering::fromState(null)->toState();
    foreach ([[], ['next' => 'x'], ['next' => 1, 'cc' => 0, 'chunks' => 'x'], ['next' => 1, 'cc' => 0, 'chunks' => [['a']]]] as $bad) {
        expect(LiveNumbering::fromState($bad)->toState())->toBe($fresh);
    }
});

test('an empty numbering store resumes from the timeline that survived it', function () {
    $store = [];
    $t = ltTimeline();
    ltShared($t, $store, ltPlaylist([...ltChunks('live', 0, 3), ...ltChunks('ad', 3, 1), ...ltChunks('live', 4, 3)]));
    expect(ltRendered($t))->toContain('#EXT-X-DISCONTINUITY'."\n");

    // The store expired; the timeline's state did not. Upstream resumes after a gap.
    $store = [];
    ltShared($t, $store, ltPlaylist(ltChunks('live', 40, 3)));
    $n = ltNumbers(ltRendered($t));

    expect(array_column($n, 'seq'))->toBe(range(0, 8))
        ->and(array_column($n, 'cc'))->toBe([0, 0, 0, 1, 1, 1, 2, 2, 2])
        ->and($store['cc'])->toBe(2)
        ->and($store['next'])->toBe(9);
});

test('each chunk remembers when it was first listed', function () {
    $t = ltTimeline();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 2)), new AdDetector);
    test()->travel(5)->seconds();
    $t->ingest(ltPlaylist(ltChunks('live', 0, 3)), new AdDetector);

    $seen = [];
    $t->render(function (string $u, ?int $listedAt) use (&$seen) {
        $seen[] = $listedAt;

        return $u;
    });
    $at = now()->timestamp;

    expect($seen)->toBe([$at - 5, $at - 5, $at])
        ->and(LiveTimeline::fromState(json_decode(json_encode($t->toState()), true))->toState())->toBe($t->toState());

    $bad = $t->toState();
    $bad['segments'][0]['at'] = 'soon';
    expect(LiveTimeline::fromState($bad)->toState())->toBe(ltTimeline()->toState());
});

test('the init segment keeps one listing time across reloads and gets a new one when it changes', function () {
    $withMap = function (string $map, int $from) {
        $p = ltPlaylist(ltChunks('live', $from, 3));
        $raw = "#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-TARGETDURATION:2\n#EXT-X-MEDIA-SEQUENCE:100\n#EXT-X-MAP:URI=\"{$map}\"\n";
        foreach ($p->segments as $s) {
            $raw .= '#EXT-X-PROGRAM-DATE-TIME:'.$s->programDateTime."\n#EXTINF:2.000,live\n{$s->uri}\n";
        }

        return MediaPlaylist::parse($raw);
    };
    $mapAt = function (LiveTimeline $t) {
        $at = 'none';
        $t->render(function (string $u, ?int $listedAt) use (&$at) {
            if (str_contains($u, 'init')) {
                $at = $listedAt;
            }

            return $u;
        });

        return $at;
    };

    $t = ltTimeline();
    $t->ingest($withMap('https://video.example/init-a.mp4', 0), new AdDetector);
    $first = $mapAt($t);
    test()->travel(6)->seconds();
    $t->ingest($withMap('https://video.example/init-a.mp4', 0), new AdDetector);

    expect($first)->toBe(now()->timestamp - 6)->and($mapAt($t))->toBe($first);

    $t = LiveTimeline::fromState(json_decode(json_encode($t->toState()), true));
    test()->travel(4)->seconds();
    $t->ingest($withMap('https://video.example/init-b.mp4', 0), new AdDetector);

    expect($mapAt($t))->toBe(now()->timestamp);
});

test('a timeline goes on from the one of another quality without a gap or a repeated chunk', function () {
    $numbering = LiveNumbering::fromState(null);
    $watched = ltTimeline();
    $watched->ingest(ltPlaylist(ltChunks('live', 0, 5)), new AdDetector, $numbering);
    $opened = ltTimeline();
    $opened->continueFrom($watched);
    expect(ltRendered($opened))->toBe(ltRendered($watched));

    $opened->ingest(ltPlaylist(ltChunks('live', 3, 4), 103), new AdDetector, $numbering);
    expect(substr_count(ltRendered($opened), '#EXTINF'))->toBe(7)
        ->and(substr_count(ltRendered($opened), "#EXT-X-DISCONTINUITY\n"))->toBe(1);
});

test('a timeline takes nothing over that it could not go on from', function (Closure $watched) {
    $opened = ltTimeline();
    $opened->continueFrom($watched());
    expect($opened->isEmpty())->toBeTrue();
})->with([
    'chunks that need an init segment' => [fn () => ltListed(['map' => 'https://video.example/init.mp4'])],
    'a stream that is over' => [fn () => ltListed(['ended' => true])],
    'chunks without the numbers of the channel' => [function () {
        $timeline = ltTimeline();
        $timeline->ingest(ltPlaylist(ltChunks('live', 0, 5), pdt: false), new AdDetector);

        return $timeline;
    }],
]);

/** @param array<string, mixed> $state what differs from a timeline that lists five chunks */
function ltListed(array $state): LiveTimeline
{
    $timeline = ltTimeline();
    $timeline->ingest(ltPlaylist(ltChunks('live', 0, 5)), new AdDetector, LiveNumbering::fromState(null));

    return LiveTimeline::fromState([...$timeline->toState(), ...$state]);
}
