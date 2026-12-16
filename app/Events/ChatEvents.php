<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A batch of mapped chat events for one channel. Published synchronously: no queue worker runs in the container. */
class ChatEvents implements ShouldBroadcastNow
{
    use Dispatchable;

    /** @param list<array<string, mixed>> $events */
    public function __construct(public string $login, public array $events) {}

    public function broadcastOn(): Channel
    {
        return new PrivateChannel("chat.{$this->login}");
    }

    public function broadcastAs(): string
    {
        return 'chat';
    }

    /** @return array{events: list<array<string, mixed>>} */
    public function broadcastWith(): array
    {
        return ['events' => $this->events];
    }
}
