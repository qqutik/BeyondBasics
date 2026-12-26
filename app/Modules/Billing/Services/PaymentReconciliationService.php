<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Repositories\OrderRepository;
use Illuminate\Support\Facades\Config;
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
        $checked = 0;

        foreach ($this->orderRepository->findStalePending($createdBefore) as $order) {
            try {
                $this->syncOrder($order);
                $checked++;
            } catch (Throwable $exception) {
                // One broken order must not keep the others from being checked, the next run tries it again.
                report($exception);

                // No response at all: every other order would only wait for the same timeout.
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
