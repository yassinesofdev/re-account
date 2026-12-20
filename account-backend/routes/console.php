<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Monthly credit grants (also granted lazily on any product balance/usage call).
// Run by the account-scheduler container (`schedule:work`).
Schedule::command('credits:grant')->hourly()->withoutOverlapping();

// Credits past their expiry date (bought credits, and monthly credits in "months" expiry mode).
Schedule::command('credits:expire')->hourly()->withoutOverlapping();
