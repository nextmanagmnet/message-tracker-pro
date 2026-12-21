<?php

namespace App\Modules\Ads;

use App\Modules\Ads\Jobs\RunAdsTask;
use App\Modules\Ads\Support\Pixel;
use App\Modules\Core\Events\AgencyInviteAccepted;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AdsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'ads');
    }

    public function boot(): void
    {
        // agency-join ran ensurePixel after linking an ad account; failures only log (the link itself already succeeded).
        Event::listen(AgencyInviteAccepted::class, fn (AgencyInviteAccepted $e) => rescue(fn () => Pixel::ensure($e->clientId)));
        // Replaces the pg_cron + pg_net jobs. Times are the Supabase ones (UTC).
        $this->app->booted(function () {
            $s = $this->app->make(Schedule::class);
            $job = fn (string $t) => $s->job(new RunAdsTask($t), null, null)->name("ads:{$t}")->withoutOverlapping();
            $job('sync-campaigns')->everyFifteenMinutes();
            $job('refresh-tokens')->hourly();
            $job('conversion-retry')->everyThirtyMinutes();
            $job('tiktok-audiences')->weeklyOn(1, '03:30');
            $job('ad-optimizer')->weeklyOn(1, '06:00');
            $job('weekly-report')->hourlyAt(5);
            $job('ad-clicks-retention')->dailyAt('03:30');
        });
    }
}
