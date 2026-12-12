<?php

namespace App\Domain\Connections\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class KeepMatched implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $connectionId,
        public int $userA,
        public int $userB,
        public string $type
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("user.{$this->userA}"),
            new PrivateChannel("user.{$this->userB}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'keep.matched';
    }
}
