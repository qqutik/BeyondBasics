<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\DTO\Order\OrderFilterDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Filters\Order\OrderFilters;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\LazyCollection;

final readonly class OrderRepository
{
    public function __construct(
        private OrderFilters $filters,
    ) {}

    /**
     * Orders of one user, newest first. The user scope is not a filter: it is always applied.
     *
     * @return LengthAwarePaginator<int, Order>
     */
    public function findAll(OrderFilterDTO $filterDTO, int $userId): LengthAwarePaginator
    {
        return $this->filters
            ->apply(Order::query()->byUserId($userId), $filterDTO)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($filterDTO->perPage)
            ->withQueryString();
    }

    /**
     * One order with its items.
     * 404 when the order does not exist or belongs to another user (never reveals someone else's order).
     */
    public function findOneByUuid(string $uuid, int $userId): Order
    {
        return Order::query()
            ->byUserId($userId)
            ->where('uuid', $uuid)
            ->with(['items' => static fn (HasMany $query) => $query->orderBy('id')])
            ->firstOrFail();
    }

    public function findOneById(int $orderId): Order
    {
        return Order::query()->findOrFail($orderId);
    }

    /**
     * There is at most one, see the orders_one_pending_per_user index.
     */
    public function findOnePending(int $userId): ?Order
    {
        return Order::query()->byUserId($userId)->where('status', OrderStatusEnum::PENDING)->first();
    }

    /**
     * Pending orders created before the given time, read in chunks.
     *
     * An order with a payment_id was paid with a wrong amount: its money has been received,
     * so it must not be expired like an unpaid one. A person has to look at it.
     *
     * @return LazyCollection<int, Order>
     */
    public function findStalePending(CarbonInterface $createdBefore): LazyCollection
    {
        return Order::query()
            ->where('status', OrderStatusEnum::PENDING)
            ->where('created_at', '<', $createdBefore)
            ->whereNull('payment_id')
            ->lazyById(100);
    }

    /**
     * The order with its row locked until the end of the transaction. Call it inside one.
     */
    public function findOneByIdForUpdate(int $orderId): Order
    {
        return Order::query()->lockForUpdate()->findOrFail($orderId);
    }

    /**
     * The user's order, locked until the end of the transaction. Call it inside one.
     * 404 like findOneByUuid().
     */
    public function findOneByUuidForUpdate(string $uuid, int $userId): Order
    {
        return Order::query()->byUserId($userId)->where('uuid', $uuid)->lockForUpdate()->firstOrFail();
    }

    /**
     * The order of a payment session, locked until the end of the transaction. Call it inside one.
     *
     * The uuid is for an order whose session id is not saved yet. One query on purpose: if the id is being saved
     * right now, Postgres waits for the lock and checks the row again, and it still matches by the session id.
     */
    public function findOneByCheckoutForUpdate(
        PaymentProviderEnum $providerEnum,
        string $checkoutId,
        ?string $orderUuid,
    ): ?Order {
        return Order::query()
            ->where('provider', $providerEnum)
            ->where(static fn (Builder $query) => $query
                ->where('checkout_id', $checkoutId)
                ->when($orderUuid !== null, static fn (Builder $query) => $query
                    ->orWhere(static fn (Builder $query) => $query
                        ->whereNull('checkout_id')
                        ->where('uuid', $orderUuid))))
            ->lockForUpdate()
            ->first();
    }

    /**
     * Did the user pay for an order with this coupon? A refund does not give the coupon back.
     * Pending orders do not count here: a new checkout cancels them and frees their coupon.
     */
    public function hasPaidWithCoupon(int $userId, int $couponId): bool
    {
        return Order::query()
            ->byUserId($userId)
            ->where('coupon_id', $couponId)
            ->whereIn('status', array_filter(
                OrderStatusEnum::cases(),
                static fn (OrderStatusEnum $statusEnum): bool => $statusEnum->wasPaid(),
            ))
            ->exists();
    }

    /**
     * Orders in any status: also a closed one keeps its link to the coupon.
     */
    public function hasAnyWithCoupon(int $couponId): bool
    {
        return Order::query()->where('coupon_id', $couponId)->exists();
    }

    /**
     * Does the user already own any of the courses? A refunded one can be bought again:
     * a fully refunded order does not count, nor does a refunded course of a partially refunded one.
     *
     * @param  list<int>  $courseIds
     */
    public function hasBoughtAny(int $userId, array $courseIds): bool
    {
        return Order::query()
            ->byUserId($userId)
            ->whereIn('status', [OrderStatusEnum::SUCCESS, OrderStatusEnum::PARTIALLY_REFUNDED])
            ->whereHas('items', static fn (Builder $query) => $query
                ->whereIn('course_id', $courseIds)
                ->whereDoesntHave('refunds', static fn (Builder $query) => $query
                    ->where('status', RefundStatusEnum::SUCCEEDED)))
            ->exists();
    }

    /**
     * @param  list<OrderItem>  $items
     */
    public function store(Order $order, array $items): void
    {
        $order->save();
        $order->items()->saveMany($items);
    }

    public function updateCheckoutId(Order $order, string $checkoutId): void
    {
        $order->checkout_id = $checkoutId;
        $order->save();
    }

    public function updatePayment(Order $order, string $checkoutId, ?string $paymentId): void
    {
        $order->checkout_id = $checkoutId;
        $order->payment_id = $paymentId;
        $order->save();
    }

    public function updateStatus(Order $order, OrderStatusEnum $statusEnum): void
    {
        $order->status = $statusEnum;
        $order->save();
    }
}
