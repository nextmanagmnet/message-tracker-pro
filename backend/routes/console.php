<?php

use App\Modules\Wallet\Whish\WhishPayments;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Whish: re-check open payments in case a callback never arrived (Whish recommends polling as the fallback).
Schedule::call(fn () => app(WhishPayments::class)->recheckOpen())
    ->everyFiveMinutes()->name('whish-recheck')->withoutOverlapping();
