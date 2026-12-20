<?php

namespace App\Providers;

use App\Services\Billing\StripeGateway;
use App\Services\Billing\StripeSdkGateway;
use App\Services\Settings;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Tests swap this for Tests\Fakes\FakeStripeGateway.
        $this->app->singleton(StripeGateway::class, StripeSdkGateway::class);

        // Super-admin settings, memoised for one request/job.
        $this->app->scoped(Settings::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
