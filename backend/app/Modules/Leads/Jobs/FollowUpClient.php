<?php

namespace App\Modules\Leads\Jobs;

use App\Modules\Leads\Support\WhatsAppSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

// Follow-ups for one client (from SendFollowUps::fanOut()). tries=1: a rerun after a crash could message someone twice; the next tick retries instead.
class FollowUpClient implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public string $clientId) {}

    public function handle(SendFollowUps $job, WhatsAppSender $sender): void
    {
        $job($sender, [$this->clientId]);
    }
}
