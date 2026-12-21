<?php

namespace App\Modules\Ads\Jobs;

use App\Modules\Ads\Support\AdOptimizer;
use App\Modules\Ads\Support\Audiences;
use App\Modules\Ads\Support\Scheduled;
use App\Modules\Ads\Support\Sync;
use App\Modules\Ads\Support\WeeklyReport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// One queued job per scheduled task, so a slow provider never blocks the scheduler.
class RunAdsTask implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct(public string $task, public array $args = []) {}

    public function handle(): void
    {
        match ($this->task) {
            'sync-campaigns' => Sync::run($this->args['clientId'] ?? null, $this->args['days'] ?? 7),
            'refresh-tokens' => Scheduled::refreshTokens(),
            'conversion-retry' => Scheduled::retryConversions(),
            'tiktok-audiences' => Audiences::refreshAll(),
            'ad-optimizer' => AdOptimizer::runAll(),
            'weekly-report' => WeeklyReport::runCron(),
            'ad-clicks-retention' => Scheduled::purgeAdClicks(),
        };
    }
}
