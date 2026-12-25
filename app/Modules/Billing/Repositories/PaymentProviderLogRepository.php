<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\Models\PaymentProviderLog;

final readonly class PaymentProviderLogRepository
{
    public function store(PaymentProviderLog $log): void
    {
        $log->save();
    }
}
