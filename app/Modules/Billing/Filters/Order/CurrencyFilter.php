<?php

declare(strict_types=1);

namespace App\Modules\Billing\Filters\Order;

use App\Modules\Billing\DTO\Order\OrderFilterDTO;
use App\Modules\Billing\Filters\QueryFilterInterface;
use App\Modules\Billing\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * Orders in one currency.
 *
 * @implements QueryFilterInterface<Order, OrderFilterDTO>
 */
final class CurrencyFilter implements QueryFilterInterface
{
    public function apply(Builder $query, object $filter): void
    {
        if ($filter->currency === null) {
            return;
        }

        $query->where('currency', $filter->currency->value);
    }
}
