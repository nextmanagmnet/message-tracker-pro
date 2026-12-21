<?php

namespace App\Modules\Studio\Jobs;

use App\Modules\Studio\JobRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunStudioJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1; // a retry would re-run paid work; failure refunds instead

    public int $timeout = 900;

    public function __construct(public string $jobId)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        JobRunner::run($this->jobId);
    }
}
