<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\DTO\Order\OrderFilterDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Filters\Order\OrderFilters;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;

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
     * The order with its row locked until the end of the transaction. Call it inside one.
     */
    public function findOneByIdForUpdate(int $orderId): Order
    {
        return Order::query()->lockForUpdate()->findOrFail($orderId);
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
     * Does the user already own any of the courses? A fully refunded order does not count.
     * A partially refunded one does: which of its courses came back is not known here yet.
     *
     * @param  list<int>  $courseIds
     */
    public function hasBoughtAny(int $userId, array $courseIds): bool
    {
        return Order::query()
            ->byUserId($userId)
            ->whereIn('status', [OrderStatusEnum::SUCCESS, OrderStatusEnum::PARTIALLY_REFUNDED])
            ->whereHas('items', static fn (Builder $query) => $query->whereIn('course_id', $courseIds))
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

    public function updateStatus(Order $order, OrderStatusEnum $statusEnum): void
    {
        $order->status = $statusEnum;
        $order->save();
    }
}
