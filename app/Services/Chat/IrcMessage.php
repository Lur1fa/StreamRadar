<?php

namespace App\Services\Chat;

final class IrcMessage
{
    private const WITH_TEXT = ['PRIVMSG', 'USERNOTICE', 'CLEARCHAT', 'CLEARMSG'];

    /**
     * @param  array<string, string>  $tags
     * @param  list<string>  $params
     */
    public function __construct(
        public readonly array $tags,
        public readonly ?string $prefix,
        public readonly string $command,
        public readonly array $params,
        public readonly ?string $trailing,
    ) {}

    public static function parse(string $line): ?self
    {
        $line = rtrim($line, "\r\n");
        $tags = [];
        $prefix = null;

        if (str_starts_with($line, '@')) {
            $space = strpos($line, ' ');
            if ($space === false) {
                return null;
            }
            foreach (explode(';', substr($line, 1, $space - 1)) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $eq = strpos($pair, '=');
                $key = $eq === false ? $pair : substr($pair, 0, $eq);
                $tags[$key] = $eq === false ? '' : self::unescape(substr($pair, $eq + 1));
            }
            $line = ltrim(substr($line, $space + 1), ' ');
        }

        if (str_starts_with($line, ':')) {
            $space = strpos($line, ' ');
            if ($space === false) {
                return null;
            }
            $prefix = substr($line, 1, $space - 1);
            $line = ltrim(substr($line, $space + 1), ' ');
        }

        $trailing = null;
        $pos = strpos($line, ' :');
        if ($pos !== false) {
            $trailing = substr($line, $pos + 2);
            $line = substr($line, 0, $pos);
        }

        $parts = preg_split('/ +/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
        if ($parts === false || $parts === []) {
            return null;
        }

        $command = array_shift($parts);

        // The colon is optional for a one-word text; the message history leaves it out.
        if ($trailing === null && count($parts) > 1 && in_array($command, self::WITH_TEXT, true)) {
            $trailing = array_pop($parts);
        }

        return new self($tags, $prefix, $command, array_values($parts), $trailing);
    }

    /** The login from a `login!login@login.tmi.twitch.tv` prefix, lowercased. */
    public function login(): ?string
    {
        if ($this->prefix === null || ! str_contains($this->prefix, '!')) {
            return null;
        }

        return strtolower(strstr($this->prefix, '!', true));
    }

    private static function unescape(string $value): string
    {
        if (! str_contains($value, '\\')) {
            return $value;
        }

        $out = '';
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($c !== '\\') {
                $out .= $c;

                continue;
            }
            $i++;
            if ($i >= $len) {
                break;
            }
            $out .= match ($value[$i]) {
                ':' => ';',
                's' => ' ',
                'r' => "\r",
                'n' => "\n",
                default => $value[$i],
            };
        }

        return $out;
    }
}
