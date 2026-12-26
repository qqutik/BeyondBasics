<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Providers;

use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Events\OrderRefundedEvent;
use App\Modules\Enrollment\Listeners\GrantAccessListener;
use App\Modules\Enrollment\Listeners\RevokeAccessListener;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class EnrollmentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        Event::listen(OrderPaidEvent::class, GrantAccessListener::class);
        Event::listen(OrderRefundedEvent::class, RevokeAccessListener::class);
    }
}
