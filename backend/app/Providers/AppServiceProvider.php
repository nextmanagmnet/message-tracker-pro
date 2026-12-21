<?php

namespace App\Providers;

use App\Models\Client;
use App\Models\User;
use App\Modules\Wallet\Whish\WhishClient;
use App\Modules\Wallet\Whish\WhishPayments;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Each module may ship app/Modules/<Name>/<Name>ServiceProvider.php; registered automatically.
        foreach (glob(app_path('Modules/*/*ServiceProvider.php')) as $f) {
            $this->app->register('App\\Modules\\'.basename(dirname($f)).'\\'.basename($f, '.php'));
        }
        $this->app->bind(WhishClient::class, fn () => new WhishClient(config('services.whish')));
        $this->app->bind(WhishPayments::class, fn ($app) => new WhishPayments($app->make(WhishClient::class), config('services.whish')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('access-client', fn (User $user, Client $client) => $user->canAccessClient($client));
    }
}
