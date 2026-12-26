<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\DTO\Order\OrderPaidItemDTO;
use App\Modules\Billing\DTO\Order\OrderRefundedDTO;
use App\Modules\Billing\DTO\Order\RefundDTO;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\RefundReasonEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Events\OrderRefundedEvent;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Jobs\ProcessRefundJob;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use App\Modules\Billing\Models\Refund;
use App\Modules\Billing\Repositories\OrderRepository;
use App\Modules\Billing\Repositories\RefundRepository;
use App\Modules\Billing\Sdk\DTO\RefundRequestDTO;
use App\Modules\Billing\Sdk\DTO\RefundResponseDTO;
use App\Shared\ValueObjects\Money;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * A refund is stored first and sent to the provider after the commit, so money never moves without a record.
 * The order row is the lock for all refunds of the order.
 */
final readonly class RefundService
{
    public function __construct(
        private RefundRepository $repository,
        private OrderRepository $orderRepository,
        private PaymentService $paymentService,
    ) {}

    /**
     * Gives back the whole rest of the buyer's order or one of its courses.
     *
     * @return Refund still pending when the provider did not answer or needs time: it will be finished in the background
     *
     * @throws ValidationException the order or the course cannot be refunded
     * @throws PaymentProviderException the provider refused, the refund has failed and may be requested again
     */
    public function request(RefundDTO $refundDTO): Refund
    {
        $refund = DB::transaction(function () use ($refundDTO): Refund {
            $order = $this->orderRepository->findOneByUuidForUpdate($refundDTO->orderUuid, $refundDTO->userId);
            $this->assertRefundable($order);

            $succeededRefunds = $this->repository->findSucceeded($order->id);
            $item = $refundDTO->courseId === null
                ? null
                : $this->getRefundableItem($order, $refundDTO->courseId, $succeededRefunds);

            return $this->store(
                $order,
                $item,
                $item?->paidMoney($order->currency) ?? $order->totalMoney()->subtract($this->sum($order, $succeededRefunds)),
                RefundReasonEnum::BUYER_REQUEST,
            );
        });

        try {
            $this->submit($refund->id);
        } catch (PaymentProviderException $exception) {
            if ($exception->isRefusal()) {
                throw $exception;
            }

            // The money may already be on its way, so this is not a failure yet.
            report($exception);
            ProcessRefundJob::dispatch($refund->id)->delay(10);
        }

        return $this->repository->findOneById($refund->id);
    }

    /**
     * Gives back a payment that came after the order had been closed. Call it inside the transaction that locked the order.
     *
     * @param  Order  $order  locked, with payment_id
     */
    public function refundClosedOrder(Order $order): void
    {
        // The provider may report the same payment again.
        if ($this->repository->hasAny($order->id)) {
            return;
        }

        $this->storeForClosedOrder($order);
    }

    /**
     * Sends a pending refund to the provider. Call it outside DB transactions.
     *
     * @throws PaymentProviderException
     */
    public function submit(int $refundId): void
    {
        $refund = $this->repository->findOneById($refundId);
        $order = $refund->order;

        if (! $refund->isPending() || $refund->provider_refund_id !== null) {
            return;
        }

        if ($refund->created_at->lt(now()->subHours(Config::integer('billing.refunds.retry_hours'))) || $order->payment_id === null) {
            Log::error('A refund cannot be sent safely anymore, check it in the provider\'s dashboard.', ['refund_id' => $refund->id]);

            return;
        }

        try {
            $responseDTO = $this->paymentService->createRefund($order, new RefundRequestDTO(
                refundUuid: $refund->uuid,
                paymentId: $order->payment_id,
                amount: Money::of($refund->amount, $order->currency),
            ));
        } catch (PaymentProviderException $exception) {
            if ($exception->isRefusal()) {
                $this->applyResult($refund->id, RefundStatusEnum::FAILED);
            }

            throw $exception;
        }

        $this->applyResult($refund->id, $responseDTO->status, $responseDTO->id);
    }

    /**
     * Applies what the provider's webhook says about a refund. Safe to repeat, and in any order.
     */
    public function applyWebhook(RefundResponseDTO $responseDTO): void
    {
        $refund = $responseDTO->refundUuid === null ? null : $this->repository->findOneByUuid($responseDTO->refundUuid);

        if ($refund === null) {
            Log::error('A refund was made outside the application, the order does not know about it.', [
                'provider_refund_id' => $responseDTO->id,
            ]);

            return;
        }

        $this->applyResult($refund->id, $responseDTO->status, $responseDTO->id);
    }

    /**
     * Asks the provider how an accepted refund ended, in case its webhook was lost. Call it outside DB transactions.
     *
     * @throws PaymentProviderException
     */
    public function sync(Refund $refund): void
    {
        if ($refund->provider_refund_id === null) {
            return;
        }

        $responseDTO = $this->paymentService->getRefund($refund->order, $refund->provider_refund_id);

        $this->applyResult($refund->id, $responseDTO->status, $responseDTO->id);
    }

    /**
     * Tries once more to give back the payment of a closed order. A new refund, because the provider
     * answers a repeated key with the same refusal. The provider never returns more than was paid.
     *
     * @return bool false when another attempt has already been made
     */
    public function retryClosedOrder(Refund $failedRefund): bool
    {
        return DB::transaction(function () use ($failedRefund): bool {
            $order = $this->orderRepository->findOneByIdForUpdate($failedRefund->order_id);

            if ($this->repository->hasNewer($failedRefund)) {
                return false;
            }

            $this->storeForClosedOrder($order);

            return true;
        });
    }

    /**
     * Queues again the refunds whose job was lost or has used up its attempts.
     *
     * @return int how many refunds were queued
     */
    public function requeueUnsent(): int
    {
        $queuedBefore = now()->subMinutes(Config::integer('billing.reconciliation.refund_stuck_minutes'));
        $queued = 0;

        foreach ($this->repository->findUnsent($queuedBefore) as $refund) {
            $this->repository->markAsAttempted($refund);
            ProcessRefundJob::dispatch($refund->id);
            $queued++;
        }

        return $queued;
    }

    private function assertRefundable(Order $order): void
    {
        if (! $order->status->canTransitionTo(OrderStatusEnum::REFUNDED) || $order->paid_at === null) {
            $this->refuse('order', 'Only a paid order can be refunded.');
        }

        $windowDays = Config::integer('billing.refunds.window_days');

        if ($order->paid_at->addDays($windowDays)->isPast()) {
            $this->refuse('order', "An order can be refunded within {$windowDays} days after the payment.");
        }

        if ($this->repository->hasPending($order->id)) {
            $this->refuse('order', 'Another refund of this order is still in progress.');
        }

        if ($order->payment_id === null) {
            $this->refuse('order', 'Nothing was paid for this order.');
        }
    }

    /**
     * @param  list<Refund>  $succeededRefunds
     */
    private function getRefundableItem(Order $order, int $courseId, array $succeededRefunds): OrderItem
    {
        $item = $order->items->firstWhere('course_id', $courseId);

        if ($item === null) {
            $this->refuse('course_id', 'This course is not in the order.');
        }

        if (in_array($item->id, array_column($succeededRefunds, 'order_item_id'), true)) {
            $this->refuse('course_id', 'This course has already been refunded.');
        }

        if ($item->paidMoney($order->currency)->isZero()) {
            $this->refuse('course_id', 'Nothing was paid for this course.');
        }

        return $item;
    }

    private function storeForClosedOrder(Order $order): void
    {
        $refund = $this->store($order, null, $order->totalMoney(), RefundReasonEnum::CLOSED_ORDER);

        ProcessRefundJob::dispatch($refund->id);
    }

    private function store(Order $order, ?OrderItem $item, Money $amount, RefundReasonEnum $reasonEnum): Refund
    {
        $refund = new Refund([
            'order_id' => $order->id,
            'order_item_id' => $item?->id,
            'amount' => $amount->amount(),
            'reason' => $reasonEnum,
        ]);
        $this->repository->store($refund);

        return $refund;
    }

    /**
     * Finishes a pending refund once: the answer to our request and the webhook may bring the same result.
     */
    private function applyResult(int $refundId, RefundStatusEnum $statusEnum, ?string $providerRefundId = null): void
    {
        DB::transaction(function () use ($refundId, $statusEnum, $providerRefundId): void {
            $order = $this->orderRepository->findOneByIdForUpdate($this->repository->findOneById($refundId)->order_id);
            // Read again: it may have been finished while we waited for the lock.
            $refund = $this->repository->findOneById($refundId);
            $context = ['refund_id' => $refund->id, 'order_id' => $order->id];

            if (! $refund->isPending()) {
                if ($refund->status === RefundStatusEnum::SUCCEEDED && $statusEnum === RefundStatusEnum::FAILED) {
                    Log::error('A completed refund was returned by the bank, the buyer has to be paid another way.', $context);
                }

                return;
            }

            $this->repository->updateResult($refund, $statusEnum, $providerRefundId);

            if ($statusEnum === RefundStatusEnum::FAILED) {
                Log::error('A refund has failed.', $context);
            }

            // A closed order stays closed: it was never completed, there is nothing to take back.
            if ($statusEnum === RefundStatusEnum::SUCCEEDED && $order->status->wasPaid()) {
                $this->completeRefund($order, $refund);
            }
        });
    }

    /**
     * @param  Order  $order  locked
     */
    private function completeRefund(Order $order, Refund $refund): void
    {
        $succeededRefunds = $this->repository->findSucceeded($order->id);
        $isFullyRefunded = $this->sum($order, $succeededRefunds)->equals($order->totalMoney());

        $this->orderRepository->updateStatus(
            $order,
            $isFullyRefunded ? OrderStatusEnum::REFUNDED : OrderStatusEnum::PARTIALLY_REFUNDED,
        );

        $refundedItemIds = array_column($succeededRefunds, 'order_item_id');
        $items = $order->items->filter(static fn (OrderItem $item): bool => match (true) {
            $item->id === $refund->order_item_id => true,
            // The rest of the order: everything that was not refunded on its own before.
            $refund->order_item_id === null => ! in_array($item->id, $refundedItemIds, true),
            // An item the coupon made free cannot be refunded on its own, it goes together with the last paid one.
            default => $isFullyRefunded && $item->paidMoney($order->currency)->isZero(),
        });

        event(new OrderRefundedEvent(new OrderRefundedDTO(
            refundId: $refund->id,
            orderId: $order->id,
            userId: $order->user_id,
            items: array_values($items
                ->map(static fn (OrderItem $item): OrderPaidItemDTO => $item->toPaidItemDTO($order->currency))
                ->all()),
        )));
    }

    /**
     * @param  list<Refund>  $refunds
     */
    private function sum(Order $order, array $refunds): Money
    {
        return Money::of(array_sum(array_column($refunds, 'amount')), $order->currency);
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
