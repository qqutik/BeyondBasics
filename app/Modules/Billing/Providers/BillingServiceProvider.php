<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Console\PruneProviderDataCommand;
use App\Modules\Billing\Console\ReconcilePaymentsCommand;
use App\Modules\Billing\Sdk\Stripe\StripeSdk;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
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

        RateLimiter::for('coupon', static fn (Request $request): Limit => Limit::perMinute(10)
            ->by('coupon|'.(Auth::id() ?? $request->ip())));

        Route::middleware('api')
            ->prefix('api')
            ->group(__DIR__.'/../Routes/api.php');

        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([ReconcilePaymentsCommand::class, PruneProviderDataCommand::class]);
        }

        // The lock expires after 30 minutes, not after a day: a killed run must not stop the next ones for long.
        // Two runs at once are harmless, they only ask the provider twice.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(ReconcilePaymentsCommand::class)->everyFiveMinutes()->withoutOverlapping(30);
            $schedule->command(PruneProviderDataCommand::class)->dailyAt('03:30')->withoutOverlapping(60);
        });
    }
}
