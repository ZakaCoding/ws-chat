<?php

namespace App\Events;

use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class WorkDeskCursorMoved implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public string $id, public ?float $x, public ?float $y) {}

    /** @return array<int, PresenceChannel> */
    public function broadcastOn(): array
    {
        return [new PresenceChannel('work.desk')];
    }

    public function broadcastAs(): string
    {
        return 'work.cursor';
    }

    /** @return array{id: string, x: float|null, y: float|null} */
    public function broadcastWith(): array
    {
        return ['id' => $this->id, 'x' => $this->x, 'y' => $this->y];
    }
}
