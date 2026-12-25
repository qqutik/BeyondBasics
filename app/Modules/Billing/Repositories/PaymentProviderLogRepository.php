<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\Models\PaymentProviderLog;
use Carbon\CarbonInterface;

final readonly class PaymentProviderLogRepository
{
    public function store(PaymentProviderLog $log): void
    {
        $log->save();
    }

    /**
     * @param  int  $limit  a batch: one huge DELETE would keep its locks for too long
     * @return int how many rows were deleted, less than the limit when nothing is left
     */
    public function destroyOlderThan(CarbonInterface $createdBefore, int $limit): int
    {
        $deleted = PaymentProviderLog::query()->where('created_at', '<', $createdBefore)->limit($limit)->delete();

        return is_int($deleted) ? $deleted : 0;
    }
}
