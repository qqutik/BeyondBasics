<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Providers;

use Illuminate\Support\ServiceProvider;

final class EnrollmentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}
