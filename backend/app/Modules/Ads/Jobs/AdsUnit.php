<?php

namespace App\Modules\Ads\Jobs;

use App\Modules\Ads\Support\AdOptimizer;
use App\Modules\Ads\Support\Audiences;
use App\Modules\Ads\Support\RateLimited;
use App\Modules\Ads\Support\Scheduled;
use App\Modules\Ads\Support\Sync;
use App\Modules\Ads\Support\WeeklyReport;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited as RateLimitMiddleware;

// One unit of scheduled work (one ad account, client, audience, or a chunk of events). Idempotent: unique while queued,
// every task re-checks its own preconditions, writes are upserts. A provider rate limit releases the job for later.
class AdsUnit implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 0; // bounded by retryUntil / maxExceptions instead, so rate-limit releases are free

    public int $maxExceptions = 2;

    public int $uniqueFor = 900;

    public function __construct(public string $task, public array $ids = [], public array $args = [])
    {
        // Well under the worker's 300 s: a unit makes a handful of 20-30 s provider calls at worst.
        $this->timeout = $task === 'ad-optimizer' ? 200 : ($task === 'ad-clicks-retention' ? 150 : 120);
    }

    public function uniqueId(): string
    {
        return $this->task.':'.md5(json_encode($this->ids));
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHour();
    }

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function middleware(): array
    {
        return in_array($this->task, ['ad-clicks-retention', 'weekly-report'], true) ? [] : [new RateLimitMiddleware('ads-provider')];
    }

    public function handle(): void
    {
        try {
            $this->run();
        } catch (RateLimited $e) {
            $this->release($e->retryAfter);
        }
    }

    private function run(): void
    {
        $id = $this->ids[0] ?? null;
        match ($this->task) {
            'sync-campaigns' => ($this->args['kind'] ?? 'tiktok') === 'meta' ? Sync::metaUnit($id, $this->args['days'] ?? 7) : Sync::tiktokUnit($id, $this->args['days'] ?? 7),
            'refresh-tokens' => $id === 'whatsapp-token' ? Scheduled::checkWhatsappToken() : Scheduled::refreshAccount($id),
            'conversion-retry' => Scheduled::retryChunk($this->ids),
            'tiktok-audiences' => Audiences::refreshOne($id),
            'ad-optimizer' => AdOptimizer::runOne($id),
            'weekly-report' => WeeklyReport::runOne($id),
            'ad-clicks-retention' => [Scheduled::purgeAdClicks(), Scheduled::purgeJobLogs()],
        };
    }
}
