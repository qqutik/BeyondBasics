<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Models\Refund;
use Carbon\CarbonInterface;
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

    public function store(Refund $refund): void
    {
        $refund->save();
    }

    /**
     * Until the provider has accepted a refund, updated_at is the time it was queued last.
     */
    public function markAsQueued(Refund $refund): void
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
