<?php

namespace App\Services\Relay;

use InvalidArgumentException;

/**
 * Signed, expiring, per-session URLs for Twitch video chunks. The signature
 * equals nginx's secure_link_md5 "$rexp$rhost/$rpath$is_args$args $cookie_sr_relay <secret>"
 * in the /relay/v/ location of docker/nginx.conf.template.
 */
class VideoRelay
{
    /** Hosts nginx accepts (the same pattern as its location), before the suffix check. */
    private const HOST = '/^[a-z0-9-]+(\.[a-z0-9-]+)*$/';

    /**
     * Path characters that nginx and Laravel both see unchanged (no percent
     * escapes, no dot segments, no empty segments), so both sign the same bytes.
     */
    private const PATH = '#^[A-Za-z0-9._~!$&\'()*+,;=:@-]+(/[A-Za-z0-9._~!$&\'()*+,;=:@-]+)*$#';

    public function __construct(private RelaySigner $signer) {}

    public function chunkUrl(string $upstreamUrl, string $sessionToken, int $expires): string
    {
        $parts = parse_url($upstreamUrl);

        if ($parts === false || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Not an https video URL.');
        }

        $host = strtolower($parts['host'] ?? '');
        if (! $this->allowedHost($host) || ! preg_match(self::HOST, $host)) {
            throw new InvalidArgumentException('Not a Twitch video host.');
        }

        $path = substr($parts['path'] ?? '', 1);
        if (! preg_match(self::PATH, $path) || preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            throw new InvalidArgumentException('Unsupported video path.');
        }

        $hostPathQuery = "{$host}/{$path}".(isset($parts['query']) ? '?'.$parts['query'] : '');

        return "/relay/v/{$this->sign($expires, $hostPathQuery, $sessionToken)}/{$expires}/{$hostPathQuery}";
    }

    public function verify(string $sig, int $expires, string $hostPathQuery, string $sessionToken): bool
    {
        return hash_equals($this->sign($expires, $hostPathQuery, $sessionToken), $sig);
    }

    private function allowedHost(string $host): bool
    {
        foreach (config('relay.video_host_suffixes') as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function sign(int $expires, string $hostPathQuery, string $sessionToken): string
    {
        return $this->signer->sign("{$expires}{$hostPathQuery} {$sessionToken}");
    }
}
