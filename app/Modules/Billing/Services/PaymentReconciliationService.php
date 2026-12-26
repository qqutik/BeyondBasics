<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\Refund;
use App\Modules\Billing\Repositories\OrderRepository;
use App\Modules\Billing\Repositories\RefundRepository;
use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\LazyCollection;
use Throwable;

/**
 * Compares our unfinished records with the payment provider when its webhook has not arrived in time.
 */
final readonly class PaymentReconciliationService
{
    public function __construct(
        private OrderRepository $orderRepository,
        private OrderService $orderService,
        private PaymentService $paymentService,
        private RefundRepository $refundRepository,
        private RefundService $refundService,
    ) {}

    /**
     * Completes or expires pending orders whose payment page must be closed by now.
     *
     * @return int how many orders were checked
     */
    public function syncStaleOrders(): int
    {
        $createdBefore = now()->subMinutes(
            Config::integer('billing.checkout.ttl_minutes') + Config::integer('billing.reconciliation.order_grace_minutes'),
        );

        return $this->syncEach($this->orderRepository->findStalePending($createdBefore), $this->syncOrder(...));
    }

    /**
     * Finishes the refunds the provider has accepted but whose result never reached us.
     *
     * @return int how many refunds were checked
     */
    public function syncAcceptedRefunds(): int
    {
        $checkedBefore = now()->subMinutes(Config::integer('billing.reconciliation.refund_stuck_minutes'));

        return $this->syncEach($this->refundRepository->findAccepted($checkedBefore), function (Refund $refund): void {
            // Marked first: a refund may stay pending for days, it is not asked about on every run.
            $this->refundRepository->markAsAttempted($refund);
            $this->refundService->sync($refund);
        });
    }

    /**
     * Repeats the refunds of closed orders that the provider refused: the buyer cannot ask for them.
     *
     * @return int how many new attempts were made
     */
    public function retryClosedOrderRefunds(): int
    {
        $failedRefunds = $this->refundRepository->findFailedOfClosedOrders(
            now()->subHours(Config::integer('billing.refunds.closed_order_retry_hours')),
            Config::integer('billing.refunds.closed_order_attempts'),
        );
        $retried = 0;

        foreach ($failedRefunds as $refund) {
            if ($this->refundService->retryClosedOrder($refund)) {
                $retried++;
            }
        }

        return $retried;
    }

    /**
     * @template TRecord of Order|Refund
     *
     * @param  LazyCollection<int, TRecord>  $records
     * @param  Closure(TRecord): void  $sync
     * @return int how many records were checked
     */
    private function syncEach(LazyCollection $records, Closure $sync): int
    {
        $checked = 0;

        foreach ($records as $record) {
            try {
                $sync($record);
                $checked++;
            } catch (Throwable $exception) {
                // One broken record must not keep the others from being checked, a later run tries it again.
                report($exception);

                // No response at all: every other record would only wait for the same timeout.
                if ($exception instanceof PaymentProviderException && $exception->httpStatus === null) {
                    break;
                }
            }
        }

        return $checked;
    }

    private function syncOrder(Order $order): void
    {
        if ($order->checkout_id === null) {
            // The checkout broke off before its session was saved: the buyer never got the URL, so it cannot be paid.
            $this->orderService->abandon($order->id, OrderStatusEnum::EXPIRED);

            return;
        }

        try {
            $sessionDTO = $this->paymentService->getCheckout($order, $order->checkout_id);
        } catch (PaymentProviderException $exception) {
            if (! $exception->isNotFound()) {
                throw $exception;
            }

            // Nobody can pay in a session the provider does not know.
            $this->orderService->abandon($order->id, OrderStatusEnum::EXPIRED);

            return;
        }

        if ($sessionDTO->status === CheckoutSessionStatusEnum::OPEN) {
            // Closed first, otherwise the buyer could still pay for an expired order.
            $sessionDTO = $this->paymentService->expireCheckout($order, $order->checkout_id);
        }

        $this->orderService->applyCheckout($order->provider, $sessionDTO);
    }
}
