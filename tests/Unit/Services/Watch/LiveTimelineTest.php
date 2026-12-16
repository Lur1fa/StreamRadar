<?php

use App\Services\Watch\AdDetector;
use App\Services\Watch\LiveTimeline;
use App\Services\Watch\MediaPlaylist;

/**
 * @param  list<array{0: 'live'|'ad', 1: int}>  $chunks  kind and PDT offset in seconds (null offset = no PDT)
 */
function ltPlaylist(array $chunks, int $mediaSequence = 100, bool $ended = false, bool $pdt = true, ?string $rawPdt = null): MediaPlaylist
{
    $base = new DateTimeImmutable('2026-01-01T00:00:00.000Z');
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
            $lines[] = '#EXT-X-PROGRAM-DATE-TIME:'.$base->modify("+{$offset} seconds")->format('Y-m-d\TH:i:s.000\Z');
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
