<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\Models\Coupon;
use Illuminate\Database\Eloquent\Builder;

final readonly class CouponRepository
{
    /**
     * @param  string  $code  upper case, as stored
     */
    public function findOneByCode(string $code): ?Coupon
    {
        return Coupon::query()->where('code', $code)->first();
    }

    /**
     * Takes one use. The limit is checked by the UPDATE itself, so parallel buyers cannot exceed it.
     *
     * @return bool false when no uses are left
     */
    public function reserve(int $couponId): bool
    {
        return Coupon::query()
            ->whereKey($couponId)
            ->where(static fn (Builder $query) => $query
                ->whereNull('max_uses')
                ->orWhereColumn('used_count', '<', 'max_uses'))
            ->increment('used_count') === 1;
    }

    /**
     * Gives one use back. No "used_count > 0" guard on purpose: releasing more than was reserved is a bug,
     * and the coupons_uses_valid CHECK makes it visible.
     */
    public function release(int $couponId): void
    {
        Coupon::query()->whereKey($couponId)->decrement('used_count');
    }
}
