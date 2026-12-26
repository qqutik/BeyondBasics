<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\DTO\BaseDTO;
use App\Modules\Billing\Enums\PaymentProviderLogTypeEnum;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\PaymentProviderLog;
use App\Modules\Billing\Repositories\PaymentProviderLogRepository;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionRequestDTO;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionResponseDTO;
use App\Modules\Billing\Sdk\DTO\RefundRequestDTO;
use App\Modules\Billing\Sdk\DTO\RefundResponseDTO;
use App\Modules\Billing\Sdk\PaymentGatewayFactory;
use App\Modules\Billing\Sdk\PaymentGatewayInterface;
use Closure;
use Illuminate\Support\Facades\Config;

/**
 * Outgoing calls to the order's payment provider, each written to payment_provider_logs.
 *
 * Call it outside DB transactions: a rollback would erase the log of a request that did happen,
 * and an HTTP call would keep the rows locked.
 */
final readonly class PaymentService
{
    public function __construct(
        private PaymentGatewayFactory $gatewayFactory,
        private PaymentProviderLogRepository $logRepository,
    ) {}

    /**
     * @throws PaymentProviderException
     */
    public function createCheckout(Order $order, CheckoutSessionRequestDTO $requestDTO): CheckoutSessionResponseDTO
    {
        return $this->call(
            $order,
            PaymentProviderLogTypeEnum::CHECKOUT_CREATE,
            static fn (PaymentGatewayInterface $gateway): CheckoutSessionResponseDTO => $gateway->createCheckout($requestDTO),
            requestDTO: $requestDTO,
        );
    }

    /**
     * @throws PaymentProviderException
     */
    public function getCheckout(Order $order, string $checkoutId): CheckoutSessionResponseDTO
    {
        return $this->call(
            $order,
            PaymentProviderLogTypeEnum::CHECKOUT_GET,
            static fn (PaymentGatewayInterface $gateway): CheckoutSessionResponseDTO => $gateway->getCheckout($checkoutId),
            externalId: $checkoutId,
        );
    }

    /**
     * @throws PaymentProviderException also when the session is already complete or expired
     */
    public function expireCheckout(Order $order, string $checkoutId): CheckoutSessionResponseDTO
    {
        return $this->call(
            $order,
            PaymentProviderLogTypeEnum::CHECKOUT_EXPIRE,
            static fn (PaymentGatewayInterface $gateway): CheckoutSessionResponseDTO => $gateway->expireCheckout($checkoutId),
            externalId: $checkoutId,
        );
    }

    /**
     * @throws PaymentProviderException
     */
    public function createRefund(Order $order, RefundRequestDTO $requestDTO): RefundResponseDTO
    {
        return $this->call(
            $order,
            PaymentProviderLogTypeEnum::REFUND_CREATE,
            static fn (PaymentGatewayInterface $gateway): RefundResponseDTO => $gateway->createRefund($requestDTO),
            requestDTO: $requestDTO,
        );
    }

    /**
     * @throws PaymentProviderException
     */
    public function getRefund(Order $order, string $providerRefundId): RefundResponseDTO
    {
        return $this->call(
            $order,
            PaymentProviderLogTypeEnum::REFUND_GET,
            static fn (PaymentGatewayInterface $gateway): RefundResponseDTO => $gateway->getRefund($providerRefundId),
            externalId: $providerRefundId,
        );
    }

    /**
     * Deletes the logs that are older than the retention period.
     *
     * @return int how many were deleted
     */
    public function pruneLogs(): int
    {
        $createdBefore = now()->subDays(Config::integer('billing.retention.days'));
        $batch = Config::integer('billing.retention.batch');
        $total = 0;

        do {
            $deleted = $this->logRepository->destroyOlderThan($createdBefore, $batch);
            $total += $deleted;
        } while ($deleted === $batch);

        return $total;
    }

    /**
     * @template TResponse of CheckoutSessionResponseDTO|RefundResponseDTO
     *
     * @param  Closure(PaymentGatewayInterface): TResponse  $request
     * @return TResponse
     */
    private function call(
        Order $order,
        PaymentProviderLogTypeEnum $typeEnum,
        Closure $request,
        ?BaseDTO $requestDTO = null,
        ?string $externalId = null,
    ): CheckoutSessionResponseDTO|RefundResponseDTO {
        // Only our own DTOs are logged, never raw provider data: they hold no keys and no personal data.
        $log = new PaymentProviderLog([
            'order_id' => $order->id,
            'provider' => $order->provider,
            'type' => $typeEnum,
            'external_id' => $externalId,
            'request' => $requestDTO?->toArray(),
        ]);

        try {
            $responseDTO = $request($this->gatewayFactory->make($order->provider));
        } catch (PaymentProviderException $exception) {
            $log->http_status = $exception->httpStatus;
            $log->response = ['error' => [
                'code' => $exception->providerCode,
                'message' => $exception->getMessage(),
                'request_id' => $exception->requestId,
            ]];
            $this->logRepository->store($log);

            throw $exception;
        }

        $log->external_id = $responseDTO->id;
        $log->http_status = $responseDTO->httpStatus;
        // Without the URL: anyone who has it can open the payment page.
        $log->response = ['id' => $responseDTO->id, 'status' => $responseDTO->status->value];
        $this->logRepository->store($log);

        return $responseDTO;
    }
}
