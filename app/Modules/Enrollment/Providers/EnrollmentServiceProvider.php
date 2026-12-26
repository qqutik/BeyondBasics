<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Providers;

use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Events\OrderRefundedEvent;
use App\Modules\Enrollment\Contracts\EnrollmentContract;
use App\Modules\Enrollment\Listeners\GrantAccessListener;
use App\Modules\Enrollment\Listeners\RevokeAccessListener;
use App\Modules\Enrollment\Services\EnrollmentService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class EnrollmentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/enrollment.php', 'enrollment');

        $this->app->bind(EnrollmentContract::class, EnrollmentService::class);
    }

    public function boot(): void
    {
        RateLimiter::for('enroll', static fn (Request $request): Limit => Limit::perMinute(10)
            ->by('enroll|'.(Auth::id() ?? $request->ip())));

        // The player reports every 10-15 seconds, this leaves room for a second tab.
        RateLimiter::for('lesson-progress', static fn (Request $request): Limit => Limit::perMinute(30)
            ->by('lesson-progress|'.(Auth::id() ?? $request->ip())));

        Route::middleware('api')
            ->prefix('api')
            ->group(__DIR__.'/../Routes/api.php');

        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        Event::listen(OrderPaidEvent::class, GrantAccessListener::class);
        Event::listen(OrderRefundedEvent::class, RevokeAccessListener::class);
    }
}
