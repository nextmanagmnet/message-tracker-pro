<?php

namespace App\Modules\Leads\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

// A few chats from AnalyzeConversations::fanOut(). Idempotent: chats that are no longer due are skipped.
class AnalyzeBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 240;

    /** @param  string[]  $ids */
    public function __construct(public array $ids) {}

    public function handle(AnalyzeConversations $job): void
    {
        $job($this->ids);
    }
}
