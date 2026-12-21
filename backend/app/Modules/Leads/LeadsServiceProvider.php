<?php

namespace App\Modules\Leads;

use App\Modules\Leads\Jobs\AnalyzeConversations;
use App\Modules\Leads\Jobs\SendFollowUps;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class LeadsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Defaults live in the module's config.php, merged under 'services' (survives config:cache; anything set in config/services.php wins).
        $this->mergeConfigFrom(__DIR__.'/config.php', 'services');

        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);
            $schedule->call(fn () => app(AnalyzeConversations::class)())->name('leads:analyze-conversations')->everyFiveMinutes()->withoutOverlapping();
            $schedule->call(fn () => app(SendFollowUps::class)(app(Support\WhatsAppSender::class)))->name('leads:ai-followups')->everyFifteenMinutes()->withoutOverlapping();
        });
    }
}
