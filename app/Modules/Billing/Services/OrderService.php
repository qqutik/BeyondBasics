<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\DTO\Order\OrderFilterDTO;
use App\Modules\Billing\DTO\Order\OrderPaidDTO;
use App\Modules\Billing\DTO\Order\OrderPaidItemDTO;
use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Events\PaymentFailedEvent;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use App\Modules\Billing\Repositories\CouponRepository;
use App\Modules\Billing\Repositories\OrderRepository;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionResponseDTO;
use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Shared\ValueObjects\Money;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

final readonly class OrderService
{
    public function __construct(
        private OrderRepository $repository,
        private CouponRepository $couponRepository,
        private CourseDirectoryContract $courseDirectoryContract,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Order>
     */
    public function findAll(OrderFilterDTO $DTO, int $userId): LengthAwarePaginator
    {
        return $this->repository->findAll($DTO, $userId);
    }

    public function findOneByUuid(string $uuid, int $userId): Order
    {
        return $this->repository->findOneByUuid($uuid, $userId);
    }

    /**
     * Courses of the order's items. A course deleted from the catalog is missing from the result.
     *
     * @return array<int, CourseDirectoryDTO> keyed by course id
     */
    public function getCourses(Order $order): array
    {
        return $this->courseDirectoryContract->findMany(
            array_values($order->items->map(static fn (OrderItem $item): int => $item->course_id)->all()),
        );
    }

    /**
     * Remembers the payment session of a pending order.
     *
     * @return bool false when the order is no longer pending: the session must not be given to the buyer
     */
    public function attachCheckout(int $orderId, string $checkoutId): bool
    {
        return DB::transaction(function () use ($orderId, $checkoutId): bool {
            $order = $this->repository->findOneByIdForUpdate($orderId);

            if (! $order->isPending()) {
                return false;
            }

            $this->repository->updateCheckoutId($order, $checkoutId);

            return true;
        });
    }

    /**
     * Brings the order in line with its finished payment session. Safe to repeat, and in any order:
     * a session that is still open or not paid yet changes nothing.
     */
    public function applyCheckout(PaymentProviderEnum $providerEnum, CheckoutSessionResponseDTO $sessionDTO): void
    {
        $isPaid = $sessionDTO->status === CheckoutSessionStatusEnum::COMPLETE && $sessionDTO->isPaid;

        if (! $isPaid && $sessionDTO->status !== CheckoutSessionStatusEnum::EXPIRED) {
            return;
        }

        DB::transaction(function () use ($providerEnum, $sessionDTO, $isPaid): void {
            $order = $this->repository
                ->findOneByCheckoutForUpdate($providerEnum, $sessionDTO->id, $sessionDTO->orderUuid);

            if ($order === null) {
                // The order is committed before its session is created, so a retry would not find it either.
                Log::error('A payment session has no order.', ['checkout_id' => $sessionDTO->id, 'is_paid' => $isPaid]);

                return;
            }

            if ($isPaid) {
                $this->acceptPayment($order, $sessionDTO);
            } else {
                $this->abandon($order->id, OrderStatusEnum::EXPIRED);
            }
        });
    }

    /**
     * Moves a pending order to success and tells the other modules, once per order.
     *
     * @return bool false when the order is no longer pending, nothing is changed then
     */
    public function markAsPaid(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId): bool {
            $order = $this->repository->findOneByIdForUpdate($orderId);

            if (! $order->status->canTransitionTo(OrderStatusEnum::SUCCESS)) {
                return false;
            }

            $order->paid_at = now();
            $this->repository->updateStatus($order, OrderStatusEnum::SUCCESS);

            event(new OrderPaidEvent($this->makeOrderPaidDTO($order)));

            return true;
        });
    }

    /**
     * Closes a pending order that will not be paid and gives its coupon use back, in one transaction.
     * The only place that releases a coupon: an order leaves pending once, so the use is returned once.
     *
     * @param  OrderStatusEnum  $statusEnum  FAILED, EXPIRED or CANCELED
     * @return bool false when the order is no longer pending (paid or already closed), nothing is changed then
     */
    public function abandon(int $orderId, OrderStatusEnum $statusEnum): bool
    {
        if (! $statusEnum->isAbandoned()) {
            throw new InvalidArgumentException("An order cannot be abandoned as {$statusEnum->value}.");
        }

        return DB::transaction(function () use ($orderId, $statusEnum): bool {
            $order = $this->repository->findOneByIdForUpdate($orderId);

            if (! $order->status->canTransitionTo($statusEnum)) {
                return false;
            }

            $this->repository->updateStatus($order, $statusEnum);

            if ($statusEnum === OrderStatusEnum::EXPIRED) {
                event(new PaymentFailedEvent($order->id, $order->user_id));
            }

            if ($order->coupon_id !== null) {
                $this->couponRepository->release($order->coupon_id);
            }

            return true;
        });
    }

    /**
     * The money has been received, so payment_id is saved even when the order cannot be completed:
     * without it the payment could not be found and refunded.
     *
     * @param  Order  $order  locked
     */
    private function acceptPayment(Order $order, CheckoutSessionResponseDTO $sessionDTO): void
    {
        if ($order->status->wasPaid()) {
            return;
        }

        $this->repository->updatePayment($order, $sessionDTO->id, $sessionDTO->paymentId);
        $context = ['order_id' => $order->id, 'status' => $order->status->value, 'payment_id' => $sessionDTO->paymentId];

        if (! $order->status->canTransitionTo(OrderStatusEnum::SUCCESS)) {
            Log::error('A closed order has been paid, the payment must be refunded.', $context);

            return;
        }

        if ($sessionDTO->total === null || ! $sessionDTO->total->equals($order->totalMoney())) {
            Log::error('The paid amount differs from the order total.', [
                ...$context,
                'expected' => $order->totalMoney()->format(),
                'paid' => $sessionDTO->total?->format(),
            ]);

            return;
        }

        $this->markAsPaid($order->id);
    }

    private function makeOrderPaidDTO(Order $order): OrderPaidDTO
    {
        return new OrderPaidDTO(
            orderId: $order->id,
            userId: $order->user_id,
            items: array_values($order->items->map(static fn (OrderItem $item): OrderPaidItemDTO => new OrderPaidItemDTO(
                orderItemId: $item->id,
                courseId: $item->course_id,
                courseVersionId: $item->course_version_id,
                authorId: $item->author_id,
                price: Money::of($item->price, $order->currency),
                discount: Money::of($item->discount, $order->currency),
                authorShare: Money::of($item->author_share, $order->currency),
                platformFee: Money::of($item->platform_fee, $order->currency),
            ))->all()),
        );
    }
}
