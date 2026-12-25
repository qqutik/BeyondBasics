<?php

declare(strict_types=1);

namespace App\Modules\Billing\Filters\Coupon;

use App\Modules\Billing\DTO\Coupon\CouponFilterDTO;
use App\Modules\Billing\Filters\QueryFilterInterface;
use App\Modules\Billing\Models\Coupon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Coupons whose code contains the text. "_" is a normal character of a code, not a wildcard.
 *
 * @implements QueryFilterInterface<Coupon, CouponFilterDTO>
 */
final class CodeFilter implements QueryFilterInterface
{
    public function apply(Builder $query, object $filter): void
    {
        if ($filter->code === null) {
            return;
        }

        $query->where('code', 'like', '%'.addcslashes($filter->code, '\\%_').'%');
    }
}
