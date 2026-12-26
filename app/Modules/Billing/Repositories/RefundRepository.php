<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\Enums\RefundReasonEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Models\Refund;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\LazyCollection;

/**
 * There is no lock here: refunds are created and finished only while their order is locked.
 */
final readonly class RefundRepository
{
    public function findOneById(int $refundId): Refund
    {
        return Refund::query()->with('order')->findOrFail($refundId);
    }

    public function findOneByUuid(string $uuid): ?Refund
    {
        return Refund::query()->where('uuid', $uuid)->first();
    }

    public function hasAny(int $orderId): bool
    {
        return Refund::query()->where('order_id', $orderId)->exists();
    }

    public function hasPending(int $orderId): bool
    {
        return Refund::query()->where('order_id', $orderId)->where('status', RefundStatusEnum::PENDING)->exists();
    }

    /**
     * @return list<Refund>
     */
    public function findSucceeded(int $orderId): array
    {
        return array_values(Refund::query()
            ->where('order_id', $orderId)
            ->where('status', RefundStatusEnum::SUCCEEDED)
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * Refunds the provider has not accepted yet and that have not been queued since the given time, read in chunks.
     *
     * @return LazyCollection<int, Refund>
     */
    public function findUnsent(CarbonInterface $queuedBefore): LazyCollection
    {
        return Refund::query()
            ->where('status', RefundStatusEnum::PENDING)
            ->whereNull('provider_refund_id')
            ->where('updated_at', '<', $queuedBefore)
            ->lazyById(100);
    }

    /**
     * Refunds the provider has accepted but not finished, and that have not been checked since the given time, read in chunks.
     *
     * @return LazyCollection<int, Refund>
     */
    public function findAccepted(CarbonInterface $checkedBefore): LazyCollection
    {
        return Refund::query()
            ->with('order')
            ->where('status', RefundStatusEnum::PENDING)
            ->whereNotNull('provider_refund_id')
            ->where('updated_at', '<', $checkedBefore)
            ->lazyById(100);
    }

    /**
     * The last failed attempt to give back the payment of a closed order, while the order has attempts left, read in chunks.
     *
     * @return LazyCollection<int, Refund>
     */
    public function findFailedOfClosedOrders(CarbonInterface $failedBefore, int $maxAttempts): LazyCollection
    {
        return Refund::query()
            ->where('reason', RefundReasonEnum::CLOSED_ORDER)
            ->where('status', RefundStatusEnum::FAILED)
            ->where('updated_at', '<', $failedBefore)
            ->whereNotExists(Refund::query()
                ->from('refunds as newer')
                ->whereColumn('newer.order_id', 'refunds.order_id')
                ->whereColumn('newer.id', '>', 'refunds.id'))
            ->where(static fn (Builder $query) => $query
                ->from('refunds as attempts')
                ->selectRaw('count(*)')
                ->whereColumn('attempts.order_id', 'refunds.order_id'), '<', $maxAttempts)
            ->lazyById(100);
    }

    public function hasNewer(Refund $refund): bool
    {
        return Refund::query()->where('order_id', $refund->order_id)->where('id', '>', $refund->id)->exists();
    }

    public function store(Refund $refund): void
    {
        $refund->save();
    }

    /**
     * While a refund is pending, updated_at is the time it was queued or checked last.
     */
    public function markAsAttempted(Refund $refund): void
    {
        $refund->touch();
    }

    public function updateResult(Refund $refund, RefundStatusEnum $statusEnum, ?string $providerRefundId): void
    {
        $refund->status = $statusEnum;
        $refund->provider_refund_id = $providerRefundId ?? $refund->provider_refund_id;
        $refund->save();
    }
}
