<?php

declare(strict_types=1);

namespace App\Modules\Billing\Repositories;

use App\Modules\Billing\DTO\Order\OrderFilterDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Filters\Order\OrderFilters;
use App\Modules\Billing\Models\Order;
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

    public function updateStatus(Order $order, OrderStatusEnum $statusEnum): void
    {
        $order->status = $statusEnum;
        $order->save();
    }
}
