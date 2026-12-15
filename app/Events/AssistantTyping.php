<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class AssistantTyping implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public string $conversationId, public bool $typing) {}

    /** @return array<int, PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('conversation.'.$this->conversationId)];
    }

    public function broadcastAs(): string
    {
        return 'assistant.typing';
    }

    /** @return array{typing: bool} */
    public function broadcastWith(): array
    {
        return ['typing' => $this->typing];
    }
}
