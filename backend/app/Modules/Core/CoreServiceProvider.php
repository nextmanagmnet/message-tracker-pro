<?php

namespace App\Modules\Core;

use App\Modules\Core\Console\SupabaseImport;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;

class CoreServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The reset mail links to the React app, not to a Laravel web route.
        ResetPassword::createUrlUsing(fn ($user, string $token) => (Invites::origins()[0] ?? '').'/reset-password?token='.$token.'&email='.urlencode($user->email));
        $this->commands([SupabaseImport::class]);
    }
}
