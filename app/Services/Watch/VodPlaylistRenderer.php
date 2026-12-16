<?php

namespace App\Services\Watch;

use Closure;

/**
 * Turns an upstream VOD media playlist (relative chunk URIs) into the one the
 * player gets: every URI resolved against the playlist's own URL, then signed.
 */
class VodPlaylistRenderer
{
    /** @param  Closure(string): string  $chunkUrl  signs an absolute upstream URL */
    public function render(MediaPlaylist $playlist, string $baseUrl, Closure $chunkUrl): string
    {
        $out = [
            '#EXTM3U',
            '#EXT-X-VERSION:6',
            '#EXT-X-TARGETDURATION:'.$playlist->targetDuration,
            '#EXT-X-MEDIA-SEQUENCE:0',
        ];
        if ($playlist->playlistType !== null) {
            $out[] = '#EXT-X-PLAYLIST-TYPE:'.$playlist->playlistType;
        }
        if ($playlist->mapUri !== null) {
            $out[] = '#EXT-X-MAP:URI="'.$chunkUrl($this->resolve($baseUrl, $playlist->mapUri)).'"';
        }
        foreach ($playlist->segments as $segment) {
            if ($segment->discontinuity) {
                $out[] = '#EXT-X-DISCONTINUITY';
            }
            $out[] = '#EXTINF:'.number_format($segment->duration, 3, '.', '').',';
            $out[] = $chunkUrl($this->resolve($baseUrl, $segment->uri));
        }
        if ($playlist->ended) {
            $out[] = '#EXT-X-ENDLIST';
        }

        return implode("\n", $out)."\n";
    }

    /** RFC 3986 section 5.2 for an absolute https base and the reference forms playlists use. */
    private function resolve(string $base, string $ref): string
    {
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $ref)) {
            return $ref;
        }

        $b = parse_url($base) ?: [];
        $origin = ($b['scheme'] ?? 'https').'://'.($b['host'] ?? '').(isset($b['port']) ? ':'.$b['port'] : '');

        if (str_starts_with($ref, '//')) {
            return ($b['scheme'] ?? 'https').':'.$ref;
        }

        $query = '';
        if (($q = strpos($ref, '?')) !== false) {
            $query = substr($ref, $q);
            $ref = substr($ref, 0, $q);
        }

        if (str_starts_with($ref, '/')) {
            $path = $ref;
        } else {
            $basePath = $b['path'] ?? '/';
            $path = substr($basePath, 0, strrpos($basePath, '/') + 1).$ref;
        }

        return $origin.$this->removeDotSegments($path).$query;
    }

    private function removeDotSegments(string $path): string
    {
        $out = [];
        $segments = explode('/', $path);
        $last = array_key_last($segments);
        foreach ($segments as $i => $segment) {
            if ($segment === '..') {
                if (count($out) > 1) {
                    array_pop($out);
                }
                if ($i === $last) {
                    $out[] = '';
                }
            } elseif ($segment === '.') {
                if ($i === $last) {
                    $out[] = '';
                }
            } else {
                $out[] = $segment;
            }
        }

        return implode('/', $out);
    }
}
