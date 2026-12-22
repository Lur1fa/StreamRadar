<?php

namespace App\Services;

use App\Models\BlacklistRule;
use App\Models\User;
use App\Support\TitleWords;

/**
 * An account's blacklist: channels, title keywords and tags. Capitals only
 * count for a keyword that says so. Shared by the sync and the browsing pages.
 */
final class Blacklist
{
    /**
     * @param  array<string, BlacklistRule>  $channelRules  keyed by lower-cased login
     * @param  list<array{text: string, whole_word: bool, case: bool, regex: bool}>  $keywords
     * @param  string[]  $tags  lower-cased
     */
    private function __construct(
        private readonly array $channelRules,
        private readonly array $keywords,
        private readonly array $tags,
    ) {}

    public static function for(User|int $owner): self
    {
        $channels = [];
        $keywords = [];
        $tags = [];

        foreach (BlacklistRule::ownedBy($owner)->get(['id', 'type', 'value', ...BlacklistRule::WORD_OPTIONS]) as $rule) {
            $value = strtolower($rule->value);

            match ($rule->type) {
                BlacklistRule::CHANNEL => $channels[$value] ??= $rule,
                BlacklistRule::KEYWORD => $keywords[] = ['text' => $rule->value, ...$rule->only(BlacklistRule::WORD_OPTIONS)],
                BlacklistRule::TAG => $tags[] = $value,
                default => null,
            };
        }

        return new self($channels, $keywords, $tags);
    }

    /**
     * @param  array<string, mixed>  $stream  Helix-shaped stream
     */
    public function blocks(array $stream): bool
    {
        if ($this->blocksChannel($stream['user_login'] ?? '')) {
            return true;
        }

        if (TitleWords::inTitle($stream['title'] ?? '', $this->keywords)) {
            return true;
        }

        return array_intersect($this->tags, array_map('strtolower', $stream['tags'] ?? [])) !== [];
    }

    public function blocksChannel(string $login): bool
    {
        return isset($this->channelRules[strtolower($login)]);
    }

    public function channelRule(string $login): ?BlacklistRule
    {
        return $this->channelRules[strtolower($login)] ?? null;
    }
}
