<?php

use App\Support\FixtureScrubber;

test('redacts sig, token and dna query values', function () {
    expect(FixtureScrubber::scrub('https://usher.ttvnw.net/x.m3u8?sig=abcdef0123&token=%7B%22a%22%7D&allow_source=true&dna=xyz123'))
        ->toBe('https://usher.ttvnw.net/x.m3u8?sig=REDACTED&token=REDACTED&allow_source=true&dna=REDACTED');
});

test('redacts user_ip, plain and JSON-escaped', function () {
    expect(FixtureScrubber::scrub('{"user_ip":"198.51.100.7","a":1}'))->toBe('{"user_ip":"203.0.113.1","a":1}')
        ->and(FixtureScrubber::scrub('{"value":"{\"user_ip\":\"198.51.100.7\"}"}'))->toBe('{"value":"{\"user_ip\":\"203.0.113.1\"}"}');
});

test('resets the TV session id', function () {
    expect(FixtureScrubber::scrub('#EXT-X-SESSION-DATA:X-TV-TWITCH-SESSIONID="9876543210",A="b"'))
        ->toBe('#EXT-X-SESSION-DATA:X-TV-TWITCH-SESSIONID="0",A="b"');
});

test('replaces trigger URLs', function () {
    expect(FixtureScrubber::scrub('#EXT-X-TWITCH-PREFETCH:https://video-weaver.fra02.hls.ttvnw.net/x\nhttps://abc.playlist.ttvnw.net/trigger/v1/AAA/BBB?x=1\nnext'))
        ->toBe('#EXT-X-TWITCH-PREFETCH:https://video-weaver.fra02.hls.ttvnw.net/x\nhttps://example.invalid/trigger\nnext');
    expect(FixtureScrubber::scrub("a https://abc.playlist.ttvnw.net/trigger/v1/AAA\nb"))->toBe("a https://example.invalid/trigger\nb");
});

test('zeroes a token signature', function () {
    $zeros = str_repeat('0', 40);
    expect(FixtureScrubber::scrub('{"streamPlaybackAccessToken":{"value":"v","signature":"0123456789abcdef0123456789abcdef01234567"}}'))
        ->toBe('{"streamPlaybackAccessToken":{"value":"v","signature":"'.$zeros.'"}}');
});

test('scrubbing is idempotent', function () {
    $input = 'u?sig=abcdef&token=t&dna=d {"user_ip":"198.51.100.7","signature":"0123456789abcdef0123456789abcdef01234567"} X-TV-TWITCH-SESSIONID="55" https://a.playlist.ttvnw.net/trigger/v1/x';
    $once = FixtureScrubber::scrub($input);
    expect(FixtureScrubber::scrub($once))->toBe($once);
});

test('redacts session data in master playlists', function () {
    $in = "#EXT-X-SESSION-DATA:DATA-ID=\"USER-IP\",VALUE=\"198.51.100.7\"\n#EXT-X-SESSION-DATA:DATA-ID=\"SERVING-ID\",VALUE=\"abc123\"\n#EXT-X-SESSION-DATA:DATA-ID=\"VIDEO-SESSION-ID\",VALUE=\"2153\"\n#EXT-X-SESSION-DATA:DATA-ID=\"CLUSTER\",VALUE=\"keep\"";
    expect(FixtureScrubber::scrub($in))->toBe("#EXT-X-SESSION-DATA:DATA-ID=\"USER-IP\",VALUE=\"203.0.113.1\"\n#EXT-X-SESSION-DATA:DATA-ID=\"SERVING-ID\",VALUE=\"0\"\n#EXT-X-SESSION-DATA:DATA-ID=\"VIDEO-SESSION-ID\",VALUE=\"0\"\n#EXT-X-SESSION-DATA:DATA-ID=\"CLUSTER\",VALUE=\"keep\"");
});

test('numbers signed playlist and segment path blobs per call', function () {
    $in = "https://use23.playlist.ttvnw.net/v1/playlist/AbC-_123.m3u8\nhttps://x.hls.ttvnw.net/v1/segment/Zz9_-q.ts?dna=REDACTED\nhttps://use23.playlist.ttvnw.net/v1/playlist/Other.m3u8";
    $out = FixtureScrubber::scrub($in);
    expect($out)->toBe("https://use23.playlist.ttvnw.net/v1/playlist/REDACTED-1.m3u8\nhttps://x.hls.ttvnw.net/v1/segment/REDACTED-2.ts?dna=REDACTED\nhttps://use23.playlist.ttvnw.net/v1/playlist/REDACTED-3.m3u8")
        ->and(FixtureScrubber::scrub($out))->toBe($out);
});
