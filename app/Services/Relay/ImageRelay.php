<?php

namespace App\Services\Relay;

class ImageRelay
{
    public function __construct(private RelaySigner $signer) {}

    /** The browser fills in {width}x{height}, so sized and templated forms share one signature. */
    public function signingKey(string $hostAndPath): string
    {
        return preg_replace('/-\d+x\d+(\.[A-Za-z0-9]+)$/', '-{width}x{height}$1', $hostAndPath) ?? $hostAndPath;
    }

    public function url(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || isset($parts['query']) || isset($parts['fragment'])
            || isset($parts['user']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        // Some CDN paths contain `//` (VOD thumbnails); the CDN serves the single-slash form too.
        $path = ltrim(preg_replace('#/{2,}#', '/', $parts['path'] ?? '') ?? '', '/');
        if ($path === '' || ! in_array($host, config('relay.image_hosts'), true)) {
            return null;
        }

        $sig = $this->signer->sign($this->signingKey("{$host}/{$path}"));

        return "/relay/img/{$sig}/{$host}/{$path}";
    }

    public function unwrap(?string $relayUrl): ?string
    {
        if ($relayUrl === null || ! preg_match('#^/relay/img/([A-Za-z0-9_-]{22})/([^/]+)/(.+)$#', $relayUrl, $m)) {
            return null;
        }

        [, $sig, $host, $path] = $m;

        if (! in_array($host, config('relay.image_hosts'), true)
            || ! $this->signer->verify($this->signingKey("{$host}/{$path}"), $sig)) {
            return null;
        }

        return "https://{$host}/{$path}";
    }
}
