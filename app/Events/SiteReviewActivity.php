<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

// "This project's site reviews changed" -- a new pin, a reply, a pin
// checked off or reopened -- for anyone with its Site Reviews tab open, who
// then asks the API for the list again. Carries no content. Clients' dev
// sites don't listen (they check in every so often instead).
class SiteReviewActivity implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $projectId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("site-reviews.{$this->projectId}")];
    }

    public function broadcastAs(): string
    {
        return 'site-reviews.activity';
    }

    public function broadcastWith(): array
    {
        return ['project_id' => $this->projectId];
    }
}
