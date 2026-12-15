<?php

use App\Services\Watch\AdDetector;
use App\Services\Watch\LiveTimeline;
use App\Services\Watch\MediaPlaylist;

/**
 * @param  list<array{0: 'live'|'ad', 1: int}>  $chunks  kind and PDT offset in seconds (null offset = no PDT)
 */
function playlist(array $chunks, int $mediaSequence = 100, bool $ended = false, bool $pdt = true): MediaPlaylist
{
    $base = new DateTimeImmutable('2026-01-01T00:00:00.000Z');
    $lines = ['#EXTM3U', '#EXT-X-VERSION:3', '#EXT-X-TARGETDURATION:2', "#EXT-X-MEDIA-SEQUENCE:{$mediaSequence}"];
    foreach ($chunks as $i => [$kind, $offset]) {
        if ($pdt) {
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
function chunks(string $kind, int $from, int $count): array
{
    return array_map(fn ($i) => [$kind, ($from + $i) * 2], range(0, $count - 1));
}

function timeline(): LiveTimeline
{
    return LiveTimeline::fromState(null);
}

function rendered(LiveTimeline $t): string
{
    return $t->render(fn (string $u) => $u);
}

function lines(string $text): array
{
    return explode("\n", trim($text));
}

test('first ingest of five live chunks starts at sequence 0 without discontinuities', function () {
    $t = timeline();
    $t->ingest(playlist(chunks('live', 0, 5)), new AdDetector);
    $out = rendered($t);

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
    $t = timeline();
    $t->ingest(playlist(chunks('live', 0, 5)), new AdDetector);
    $t->ingest(playlist(chunks('live', 2, 5), 102), new AdDetector);
    $out = rendered($t);

    expect(substr_count($out, '#EXTINF'))->toBe(7)
        ->and($out)->toContain('#EXT-X-MEDIA-SEQUENCE:0')
        ->and($t->toState()['next_seq'])->toBe(7)
        ->and(array_column($t->toState()['segments'], 'seq'))->toBe([0, 1, 2, 3, 4, 5, 6]);
});

test('ads in the middle are removed and a discontinuity marks the return', function () {
    $t = timeline();
    $mix = [...chunks('live', 0, 3), ...chunks('ad', 3, 2), ...chunks('live', 5, 2)];
    $t->ingest(playlist($mix), new AdDetector);
    $l = lines(rendered($t));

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
    $t = timeline();
    $t->ingest(playlist(chunks('ad', 0, 3)), new AdDetector);
    $out = rendered($t);

    expect($out)->not->toContain('#EXTINF')
        ->and($out)->toContain('#EXT-X-MEDIA-SEQUENCE:0')
        ->and($t->adBreak())->not->toBeNull()
        ->and($t->isEmpty())->toBeTrue();

    $t->ingest(playlist([...chunks('ad', 0, 3), ...chunks('live', 3, 2)]), new AdDetector);
    $out = rendered($t);

    expect(substr_count($out, '#EXTINF'))->toBe(2)
        ->and($out)->not->toContain('#EXT-X-DISCONTINUITY'."\n")
        ->and($t->adBreak())->toBeNull();
});

test('the window keeps fifteen chunks and counts discontinuities that slide out', function () {
    $t = timeline();
    $t->ingest(playlist([...chunks('live', 0, 2), ...chunks('ad', 2, 1), ...chunks('live', 3, 19)]), new AdDetector);
    $state = $t->toState();

    expect(LiveTimeline::WINDOW)->toBe(15)
        ->and($state['segments'])->toHaveCount(15)
        ->and($state['segments'][0]['seq'])->toBe(6)
        ->and($state['disc_seq'])->toBe(1)
        ->and(rendered($t))->toContain('#EXT-X-MEDIA-SEQUENCE:6')
        ->and(rendered($t))->toContain('#EXT-X-DISCONTINUITY-SEQUENCE:1');
});

test('chunks without PDT are deduplicated by upstream sequence', function () {
    $t = timeline();
    $t->ingest(playlist(chunks('live', 0, 4), 50, pdt: false), new AdDetector);
    $t->ingest(playlist(chunks('live', 2, 4), 52, pdt: false), new AdDetector);
    $out = rendered($t);

    expect(substr_count($out, '#EXTINF'))->toBe(6)
        ->and($out)->not->toContain('#EXT-X-PROGRAM-DATE-TIME');
});

test('an ended upstream renders ENDLIST', function () {
    $t = timeline();
    $t->ingest(playlist(chunks('live', 0, 2), ended: true), new AdDetector);

    expect(rendered($t))->toEndWith("#EXT-X-ENDLIST\n");

    $t2 = timeline();
    $t2->ingest(playlist(chunks('live', 0, 2)), new AdDetector);
    expect(rendered($t2))->not->toContain('#EXT-X-ENDLIST');
});

test('state round-trips', function () {
    $t = timeline();
    $t->ingest(playlist([...chunks('live', 0, 3), ...chunks('ad', 3, 2)]), new AdDetector);
    $state = $t->toState();
    $copy = LiveTimeline::fromState(json_decode(json_encode($state), true));

    expect($copy->toState())->toBe($state)
        ->and(rendered($copy))->toBe(rendered($t))
        ->and($copy->adBreak())->toBe($t->adBreak());

    $copy->ingest(playlist([...chunks('live', 0, 3), ...chunks('ad', 3, 2), ...chunks('live', 5, 1)]), new AdDetector);
    expect($copy->toState()['pending_disc'])->toBeFalse()
        ->and(substr_count(rendered($copy), '#EXTINF'))->toBe(4)
        ->and(rendered($copy))->toContain('#EXT-X-DISCONTINUITY'."\n");
});

test('renders the same sequence numbers for different signers', function () {
    $t = timeline();
    $t->ingest(playlist(chunks('live', 0, 4)), new AdDetector);
    $a = lines($t->render(fn ($u) => "/relay/a/{$u}"));
    $b = lines($t->render(fn ($u) => "/relay/b/{$u}"));
    $pick = fn (array $l) => array_values(array_filter($l, fn ($x) => str_starts_with($x, '#EXTINF') || str_starts_with($x, '#EXT-X-MEDIA-SEQUENCE')));

    expect($pick($a))->toBe($pick($b))
        ->and($a)->not->toBe($b);
});
