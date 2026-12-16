<?php

namespace App\Events;

use App\Models\AppNotification;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\Middleware\Skip;
use Illuminate\Queue\SerializesModels;

class AppNotificationCreated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public const QUEUE = 'broadcasts';

    /** A live banner older than this is stale; the stored notification remains available. */
    public const MAX_AGE_SECONDS = 60;

    public int $tries = 3;

    public int $timeout = 15;

    /** @var array<int, int> */
    public array $backoff = [5, 15];

    public bool $afterCommit = true;

    public function __construct(
        public AppNotification $notification,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('users.'.$this->notification->user_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    public function broadcastQueue(): string
    {
        return self::QUEUE;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            Skip::when(fn (): bool => $this->isStale()),
        ];
    }

    public function isStale(): bool
    {
        return $this->notification->created_at?->lt(now()->subSeconds(self::MAX_AGE_SECONDS)) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->notification->toApiArray();
    }
}
