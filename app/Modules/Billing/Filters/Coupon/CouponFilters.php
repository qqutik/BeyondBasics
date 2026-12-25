<?php

declare(strict_types=1);

namespace App\Modules\Billing\Filters\Coupon;

use App\Modules\Billing\DTO\Coupon\CouponFilterDTO;
use App\Modules\Billing\Filters\QueryFilterInterface;
use App\Modules\Billing\Models\Coupon;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;

final readonly class CouponFilters
{
    /**
     * @var list<class-string<QueryFilterInterface<Coupon, CouponFilterDTO>>>
     */
    private const array FILTERS = [
        CodeFilter::class,
    ];

    public function __construct(
        private Container $container,
    ) {}

    /**
     * @param  Builder<Coupon>  $query
     * @return Builder<Coupon>
     */
    public function apply(Builder $query, CouponFilterDTO $filter): Builder
    {
        foreach (self::FILTERS as $class) {
            $this->container->make($class)->apply($query, $filter);
        }

        return $query;
    }
}
