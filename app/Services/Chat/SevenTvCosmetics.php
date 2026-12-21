<?php

namespace App\Services\Chat;

use App\Services\Relay\ImageRelay;
use Illuminate\Support\Facades\Cache;

/**
 * 7TV badges and name paints per Twitch user. The chat relay feeds in 7TV's events
 * (SevenTvFeed); the cache shares them with web requests. What was read is also kept
 * in the process for a while, since the relay asks for every chat message.
 */
class SevenTvCosmetics
{
    private const USER_TTL = 43200;

    /** Definitions rarely change; they are only sent again with a new connection. */
    private const DEFINITION_TTL = 604800;

    private const MEMORY_TTL = 300;

    private const MEMORY_MAX = 5000;

    private const NONE = ['badge' => null, 'paint' => null];

    /** @var array<string, array{until: int, value: array<string, mixed>}> */
    private array $memory = [];

    public function __construct(private ImageRelay $images) {}

    /** @return array{badge: ?array{key: string, title: string, url: string}, paint: ?string} */
    public function forUser(string $twitchUserId): array
    {
        if ($twitchUserId === '') {
            return self::NONE;
        }
        $user = $this->read("7tv:user:{$twitchUserId}") ?: self::NONE;
        $badge = $user['badge'] === null ? null : ($this->read("7tv:badge:{$user['badge']}") ?: null);

        return ['badge' => $badge, 'paint' => $user['paint']];
    }

    /**
     * Read many users in one query (a page of recent messages).
     *
     * @param  list<string>  $twitchUserIds
     */
    public function preload(array $twitchUserIds): void
    {
        $keys = array_map(fn ($id) => "7tv:user:{$id}", array_values(array_unique(array_filter($twitchUserIds))));
        foreach ($keys === [] ? [] : Cache::many($keys) as $key => $value) {
            $this->remember($key, is_array($value) ? $value : []);
        }
    }

    /**
     * Paint definitions by id; unknown ones are left out.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    public function paints(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $paint = $this->read("7tv:paint:{$id}");
            if ($paint !== []) {
                $out[$id] = $paint;
            }
        }

        return $out;
    }

    /**
     * One event of 7TV's event API (the `d` of an op 0 frame).
     *
     * @param  array<string, mixed>  $event
     */
    public function handle(array $event): void
    {
        $object = data_get($event, 'body.object');
        if (! is_array($object)) {
            return;
        }

        match ($event['type'] ?? null) {
            'cosmetic.create' => $this->define($object),
            'entitlement.create' => $this->entitle($object, true),
            'entitlement.delete' => $this->entitle($object, false),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $object */
    private function define(array $object): void
    {
        $data = is_array($object['data'] ?? null) ? $object['data'] : [];
        $id = $this->id($data['id'] ?? $object['id'] ?? null);
        if ($id === null) {
            return;
        }

        if (($object['kind'] ?? null) === 'BADGE') {
            $host = data_get($data, 'host.url');
            $url = is_string($host) ? $this->images->url('https:'.preg_replace('#^https?:#', '', $host).'/2x.webp') : null;
            if ($url !== null) {
                $title = $data['tooltip'] ?? $data['name'] ?? '';
                $this->write("7tv:badge:{$id}", ['key' => "7tv:{$id}", 'title' => is_string($title) ? $title : '', 'url' => $url], self::DEFINITION_TTL);
            }
        } elseif (($object['kind'] ?? null) === 'PAINT' && ($paint = $this->paint($data)) !== null) {
            $this->write("7tv:paint:{$id}", $paint, self::DEFINITION_TTL);
        }
    }

    /** @param  array<string, mixed>  $object */
    private function entitle(array $object, bool $has): void
    {
        $field = ['BADGE' => 'badge', 'PAINT' => 'paint'][$object['kind'] ?? ''] ?? null;
        $ref = $this->id($object['ref_id'] ?? null);
        if ($field === null || $ref === null) {
            return;
        }

        $connections = data_get($object, 'user.connections');
        foreach (is_array($connections) ? $connections : [] as $connection) {
            $twitchId = (string) ($connection['id'] ?? '');
            if (($connection['platform'] ?? null) !== 'TWITCH' || ! ctype_digit($twitchId)) {
                continue;
            }
            $user = $this->read("7tv:user:{$twitchId}") ?: self::NONE;
            if ($has) {
                $user[$field] = $ref;
            } elseif ($user[$field] === $ref) {
                $user[$field] = null;
            }
            $this->write("7tv:user:{$twitchId}", $user, self::USER_TTL);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return ?array{function: string, angle: int, shape: string, repeat: bool, stops: list<array{at: float, color: string}>, image: ?string, color: ?string, shadows: list<array{x: float, y: float, radius: float, color: string}>}
     */
    private function paint(array $data): ?array
    {
        $function = $data['function'] ?? null;
        $image = $function === 'URL' && is_string($data['image_url'] ?? null) ? $this->images->url($data['image_url']) : null;
        $stops = [];
        foreach (is_array($data['stops'] ?? null) ? $data['stops'] : [] as $stop) {
            if (is_numeric($stop['at'] ?? null) && is_int($stop['color'] ?? null)) {
                $stops[] = ['at' => round((float) $stop['at'], 4), 'color' => $this->color($stop['color'])];
            }
        }

        $usable = match ($function) {
            'URL' => $image !== null,
            'LINEAR_GRADIENT', 'RADIAL_GRADIENT' => $stops !== [],
            default => false,
        };
        if (! $usable) {
            return null;
        }

        $shadows = [];
        foreach (array_slice(is_array($data['shadows'] ?? null) ? $data['shadows'] : [], 0, 10) as $shadow) {
            if (is_int($shadow['color'] ?? null)) {
                $shadows[] = [
                    'x' => (float) ($shadow['x_offset'] ?? 0),
                    'y' => (float) ($shadow['y_offset'] ?? 0),
                    'radius' => (float) ($shadow['radius'] ?? 0),
                    'color' => $this->color($shadow['color']),
                ];
            }
        }

        return [
            'function' => $function,
            'angle' => (int) ($data['angle'] ?? 0),
            'shape' => ($data['shape'] ?? null) === 'ellipse' ? 'ellipse' : 'circle',
            'repeat' => ($data['repeat'] ?? false) === true,
            'stops' => $stops,
            'image' => $image,
            'color' => is_int($data['color'] ?? null) ? $this->color($data['color']) : null,
            'shadows' => $shadows,
        ];
    }

    /** 7TV colors are signed 32-bit RGBA. */
    private function color(int $rgba): string
    {
        return sprintf('#%08x', $rgba & 0xFFFFFFFF);
    }

    private function id(mixed $id): ?string
    {
        return is_string($id) && preg_match('/^[0-9A-Za-z]{1,40}$/', $id) ? $id : null;
    }

    /** @return array<string, mixed> empty when unknown */
    private function read(string $key): array
    {
        $kept = $this->memory[$key] ?? null;
        if ($kept !== null && $kept['until'] > now()->getTimestamp()) {
            return $kept['value'];
        }
        $value = Cache::get($key);

        return $this->remember($key, is_array($value) ? $value : []);
    }

    /** @param  array<string, mixed>  $value */
    private function write(string $key, array $value, int $ttl): void
    {
        Cache::put($key, $value, $ttl);
        $this->remember($key, $value);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function remember(string $key, array $value): array
    {
        unset($this->memory[$key]);
        $this->memory[$key] = ['until' => now()->getTimestamp() + self::MEMORY_TTL, 'value' => $value];
        if (count($this->memory) > self::MEMORY_MAX) {
            unset($this->memory[array_key_first($this->memory)]);
        }

        return $value;
    }
}
