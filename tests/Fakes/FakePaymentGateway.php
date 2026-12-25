<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Exceptions\InvalidWebhookException;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionRequestDTO;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionResponseDTO;
use App\Modules\Billing\Sdk\DTO\RefundRequestDTO;
use App\Modules\Billing\Sdk\DTO\RefundResponseDTO;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;
use App\Modules\Billing\Sdk\PaymentGatewayInterface;
use Closure;

/**
 * A payment provider in memory. Sessions behave like Stripe's: only an open one can be expired.
 */
final class FakePaymentGateway implements PaymentGatewayInterface
{
    /** @var list<CheckoutSessionRequestDTO> */
    public array $checkoutRequests = [];

    /** @var array<string, CheckoutSessionStatusEnum> by session id */
    public array $sessions = [];

    /** The provider is down: every call fails with this. */
    public ?PaymentProviderException $failure = null;

    /** @var (Closure(CheckoutSessionRequestDTO): void)|null Runs while the provider "creates" the session. */
    public ?Closure $whileCreating = null;

    public function createCheckout(CheckoutSessionRequestDTO $requestDTO): CheckoutSessionResponseDTO
    {
        $this->checkoutRequests[] = $requestDTO;

        if ($this->whileCreating !== null) {
            ($this->whileCreating)($requestDTO);
        }

        $this->failIfDown();
        $id = 'cs_'.$requestDTO->orderUuid;
        $this->sessions[$id] = CheckoutSessionStatusEnum::OPEN;

        return $this->respond($id);
    }

    public function getCheckout(string $checkoutId): CheckoutSessionResponseDTO
    {
        $this->failIfDown();

        return $this->respond($checkoutId);
    }

    public function expireCheckout(string $checkoutId): CheckoutSessionResponseDTO
    {
        $this->failIfDown();

        // Unknown here: created by another process of a concurrency test.
        if (($this->sessions[$checkoutId] ?? CheckoutSessionStatusEnum::OPEN) !== CheckoutSessionStatusEnum::OPEN) {
            throw new PaymentProviderException('Only an open session can be expired.', httpStatus: 400);
        }

        $this->sessions[$checkoutId] = CheckoutSessionStatusEnum::EXPIRED;

        return $this->respond($checkoutId);
    }

    public function createRefund(RefundRequestDTO $requestDTO): RefundResponseDTO
    {
        $this->failIfDown();

        return new RefundResponseDTO('re_'.$requestDTO->refundUuid, RefundStatusEnum::SUCCEEDED, 200);
    }

    public function getWebhookSignatureHeader(): string
    {
        return 'Fake-Signature';
    }

    public function parseWebhook(string $payload, string $signature): WebhookEventDTO
    {
        throw new InvalidWebhookException('Test webhooks against the real SDK with a generated signature.');
    }

    public function findWebhookCheckout(string $type, array $payload): ?CheckoutSessionResponseDTO
    {
        throw new PaymentProviderException('Test webhooks against the real SDK.');
    }

    private function failIfDown(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    private function respond(string $id): CheckoutSessionResponseDTO
    {
        $status = $this->sessions[$id] ?? CheckoutSessionStatusEnum::OPEN;

        return new CheckoutSessionResponseDTO(
            id: $id,
            status: $status,
            url: $status === CheckoutSessionStatusEnum::OPEN ? "https://pay.test/{$id}" : null,
            httpStatus: 200,
            isPaid: $status === CheckoutSessionStatusEnum::COMPLETE,
            total: null,
            paymentId: null,
            orderUuid: null,
        );
    }
}
