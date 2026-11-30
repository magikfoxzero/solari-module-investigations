<?php

namespace NewSolari\Investigations\Events;

use NewSolari\Core\Contracts\IdentityUserContract;
use NewSolari\Investigations\Models\InvestigationConnection;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConnectionUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    // Named 'investigationConnection' to avoid conflict with Laravel's queue $connection lookup
    public InvestigationConnection $investigationConnection;

    public IdentityUserContract $user;

    public function __construct(InvestigationConnection $investigationConnection, IdentityUserContract $user)
    {
        $this->investigationConnection = $investigationConnection;
        $this->user = $user;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PresenceChannel('investigation.canvas.'.$this->investigationConnection->investigation_id),
        ];
    }

    /**
     * Get the data to broadcast.
     *
     * Ids and geometry only — see ConnectionAdded::broadcastWith(): REST masks what was written
     * about the relationship per viewer, so clients refetch instead of trusting a shared payload.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'connection' => ConnectionBroadcast::geometry($this->investigationConnection),
            'user' => [
                'record_id' => $this->user->getRecordId(),
                'username' => $this->user->getUsername(),
            ],
            'timestamp' => now()->toISOString(),
        ];
    }

    /**
     * The event's broadcast name.
     */
    public function broadcastAs(): string
    {
        return 'connection.updated';
    }
}
