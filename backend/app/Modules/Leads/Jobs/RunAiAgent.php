<?php

namespace App\Modules\Leads\Jobs;

use App\Modules\Leads\AiAgent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

// Live AI reply to one conversation (the ai-agent edge function's webhook-triggered path). The webhook dispatches it with an
// 8 second delay; $inboundMs is the last_inbound_at it saw, so a burst of messages is answered once, by the newest trigger.
class RunAiAgent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public string $conversationId, public ?int $inboundMs = null) {}

    public function handle(AiAgent $agent): void
    {
        $agent->live($this->conversationId, $this->inboundMs);
    }
}
