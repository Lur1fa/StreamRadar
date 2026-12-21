<?php

use App\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    $this->actingAs(User::factory()->create());
});

/** Fakes the stream's recording and the recording's playback token. */
function rewindFake(?array $stream, array $token = []): void
{
    Http::fake(fn (ClientRequest $r) => str_contains($r->body(), 'archiveVideo')
        ? Http::response(['data' => ['user' => ['stream' => $stream]]])
        : Http::response(['data' => ['videoPlaybackAccessToken' => ['value' => json_encode($token), 'signature' => 'sig']]]));
}

$stream = ['createdAt' => '2026-12-21T18:57:29Z', 'archiveVideo' => ['id' => '2965142017']];
$none = ['video_id' => null, 'uptime' => null];

test('a live stream is rewound in its running recording', function () use ($stream) {
    $this->travelTo('2026-12-21T19:00:00Z');
    rewindFake($stream, ['authorization' => ['forbidden' => false], 'chansub' => ['restricted_bitrates' => []]]);

    $this->getJson('/watch/live/Shroud/rewind')
        ->assertOk()
        ->assertExactJson(['video_id' => '2965142017', 'uptime' => 151]);
    $this->getJson('/watch/live/shroud/rewind')->assertOk();

    Http::assertSentCount(2);
});

test('a recording for subscribers cannot be rewound', function () use ($stream, $none) {
    rewindFake($stream, ['chansub' => ['restricted_bitrates' => ['chunked', '720p60']]]);

    $this->getJson('/watch/live/shroud/rewind')->assertOk()->assertExactJson($none);
});

test('a channel without a recording cannot be rewound, and is not asked for again at once', function () use ($none) {
    rewindFake(['createdAt' => '2026-12-21T18:57:29Z', 'archiveVideo' => null]);

    $this->getJson('/watch/live/shroud/rewind')->assertOk()->assertExactJson($none);
    $this->getJson('/watch/live/shroud/rewind')->assertOk()->assertExactJson($none);
    Http::assertSentCount(1);
});

test('an offline channel cannot be rewound', function () use ($none) {
    rewindFake(null);

    $this->getJson('/watch/live/shroud/rewind')->assertOk()->assertExactJson($none);
});

test('a failing Twitch answers 503 and is asked again', function () {
    Http::fake(['*' => Http::response('', 500)]);

    $this->getJson('/watch/live/shroud/rewind')->assertStatus(503);
    $this->getJson('/watch/live/shroud/rewind')->assertStatus(503);
    Http::assertSentCount(2);
});
