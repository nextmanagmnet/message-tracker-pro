<?php

namespace App\Modules\Studio;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Throwable;

class StudioServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'studio');
    }

    // The pg_cron/pg_net studio-cron jobs become scheduler entries.
    public function boot(): void
    {
        $this->app->booted(function () {
            $s = $this->app->make(Schedule::class);
            foreach (['stale' => 'everyFiveMinutes', 'publish' => 'everyTenMinutes', 'autopilot' => 'hourly', 'grants' => 'daily'] as $action => $every) {
                $s->call(function () use ($action) {
                    try {
                        Log::info("studio-cron:$action", Cron::$action());
                    } catch (Throwable $e) {
                        Log::error("studio-cron:$action failed", ['error' => $e->getMessage()]);
                    }
                })->name("studio-cron:$action")->$every()->withoutOverlapping();
            }
        });
    }
}
