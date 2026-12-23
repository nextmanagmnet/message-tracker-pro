<?php

namespace App\Modules\Ads\Jobs;

use App\Modules\Ads\Support\AdOptimizer;
use App\Modules\Ads\Support\Audiences;
use App\Modules\Ads\Support\Scheduled;
use App\Modules\Ads\Support\Sync;
use App\Modules\Ads\Support\WeeklyReport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

// The scheduler's entry point. It only fans out: one small AdsUnit job per ad account / client / audience / event chunk,
// so a slow provider or one broken account never blocks the rest, and no job runs near the worker's 300 s limit.
class RunAdsTask implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public const CHUNK = 200;

    public function __construct(public string $task, public array $args = []) {}

    private function unit(array $ids, array $args = []): void
    {
        dispatch(new AdsUnit($this->task, $ids, $args));
    }

    /** Dispatches a unit per id (select('id') query), reading the table in chunks. */
    private function perId($query, string $col = 'id', array $args = []): void
    {
        $query->chunkById(self::CHUNK, function ($rows) use ($col, $args) {
            foreach ($rows as $r) {
                $this->unit([$r->{$col}], $args);
            }
        }, $col);
    }

    public function handle(): void
    {
        $days = (int) ($this->args['days'] ?? 7);
        $client = $this->args['clientId'] ?? null;
        switch ($this->task) {
            case 'sync-campaigns':
                foreach (Sync::ids($client) as $kind => $q) {
                    $this->perId($q, 'id', ['kind' => $kind, 'days' => $days]);
                }
                break;
            case 'refresh-tokens':
                $this->perId(Scheduled::expiringAccounts());
                $this->unit(['whatsapp-token']);
                break;
            case 'conversion-retry':
                // Newest cap of 1000 per tick; the rest is picked up by the next one. 20 events per job.
                foreach (array_chunk(Scheduled::retryable()->orderBy('created_at')->limit(1000)->pluck('id')->all(), 20) as $ids) {
                    $this->unit($ids);
                }
                break;
            case 'tiktok-audiences':
                $this->perId(Audiences::refreshable()->select('id'));
                break;
            case 'ad-optimizer':
                // distinct() cannot be chunked by id, so page through the client ids.
                $this->perId(DB::table('clients')->whereIn('id', AdOptimizer::clientIds())->select('id'));
                break;
            case 'weekly-report':
                $this->perId(WeeklyReport::candidates()->select('client_id'), 'client_id');
                break;
            case 'ad-clicks-retention':
                $this->unit([]);
                break;
        }
    }
}
