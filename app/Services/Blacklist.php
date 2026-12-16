<?php

namespace App\Services;

use App\Models\BlacklistRule;
use App\Models\User;
use App\Support\Text;

/**
 * An account's blacklist: channels, title keywords and tags, matched
 * case-insensitively. Shared by the sync and the browsing pages.
 */
final class Blacklist
{
    /**
     * @param  array<string, BlacklistRule>  $channelRules  keyed by lower-cased login
     * @param  string[]  $keywords  lower-cased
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

        foreach (BlacklistRule::ownedBy($owner)->get(['id', 'type', 'value']) as $rule) {
            $value = strtolower($rule->value);

            match ($rule->type) {
                BlacklistRule::CHANNEL => $channels[$value] ??= $rule,
                BlacklistRule::KEYWORD => $keywords[] = $value,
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

        if (Text::containsAny($stream['title'] ?? '', $this->keywords)) {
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
