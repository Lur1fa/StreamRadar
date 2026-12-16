<?php

namespace App\Services\Watch;

final class HlsAttributes
{
    /**
     * Parse an HLS attribute list (KEY=value,KEY="quoted, value").
     *
     * @return array<string, string>
     */
    public static function parse(string $list): array
    {
        preg_match_all('/([A-Za-z0-9_-]+)=("([^"]*)"|[^,]*)/', $list, $m, PREG_SET_ORDER);

        $out = [];
        foreach ($m as $match) {
            $out[$match[1]] = isset($match[3]) && $match[2][0] === '"' ? $match[3] : $match[2];
        }

        return $out;
    }
}
