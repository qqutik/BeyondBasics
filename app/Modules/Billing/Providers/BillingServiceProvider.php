<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Sdk\Stripe\StripeSdk;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/billing.php', 'billing');

        $this->app->singleton(StripeSdk::class, static fn (): StripeSdk => new StripeSdk(
            secretKey: Config::string('services.stripe.secret'),
            webhookSecret: Config::string('services.stripe.webhook_secret'),
            connectTimeout: Config::integer('services.stripe.connect_timeout'),
            timeout: Config::integer('services.stripe.timeout'),
            maxRetries: Config::integer('services.stripe.max_retries'),
        ));
    }

    public function boot(): void
    {
        // Every checkout makes several calls to the payment provider. The route requires a login.
        RateLimiter::for('checkout', static fn (Request $request): Limit => Limit::perMinute(10)
            ->by('checkout|'.(Auth::id() ?? $request->ip())));

        Route::middleware('api')
            ->prefix('api')
            ->group(__DIR__.'/../Routes/api.php');

        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}
