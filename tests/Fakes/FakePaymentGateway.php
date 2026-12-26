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
use App\Shared\ValueObjects\Money;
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

    /** @var array<string, Money> what the buyer paid, by session id */
    public array $payments = [];

    /** @var list<string> ids of sessions the provider does not know */
    public array $unknownSessions = [];

    /** @var list<string> ids of the refunds that were read */
    public array $readRefunds = [];

    /** @var list<RefundRequestDTO> */
    public array $refundRequests = [];

    /** The answer to every new refund and to every question about an old one. */
    public RefundStatusEnum $refundStatus = RefundStatusEnum::SUCCEEDED;

    /** The provider is down: every call fails with this. */
    public ?PaymentProviderException $failure = null;

    /** @var (Closure(CheckoutSessionRequestDTO): void)|null Runs while the provider "creates" the session. */
    public ?Closure $whileCreating = null;

    /** @var (Closure(string): mixed)|null Runs while the provider "reads" the session, gets its id. */
    public ?Closure $whileReading = null;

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
        $this->failIfUnknown($checkoutId);
        $responseDTO = $this->respond($checkoutId);

        if ($this->whileReading !== null) {
            ($this->whileReading)($checkoutId);
        }

        return $responseDTO;
    }

    public function expireCheckout(string $checkoutId): CheckoutSessionResponseDTO
    {
        $this->failIfDown();
        $this->failIfUnknown($checkoutId);

        // Not in the list: created by another process of a concurrency test.
        if (($this->sessions[$checkoutId] ?? CheckoutSessionStatusEnum::OPEN) !== CheckoutSessionStatusEnum::OPEN) {
            throw new PaymentProviderException('Only an open session can be expired.', httpStatus: 400);
        }

        $this->sessions[$checkoutId] = CheckoutSessionStatusEnum::EXPIRED;

        return $this->respond($checkoutId);
    }

    public function createRefund(RefundRequestDTO $requestDTO): RefundResponseDTO
    {
        $this->refundRequests[] = $requestDTO;
        $this->failIfDown();

        return new RefundResponseDTO(
            're_'.$requestDTO->refundUuid,
            $this->refundStatus,
            200,
            $requestDTO->refundUuid,
        );
    }

    public function getRefund(string $providerRefundId): RefundResponseDTO
    {
        $this->readRefunds[] = $providerRefundId;
        $this->failIfDown();

        return new RefundResponseDTO($providerRefundId, $this->refundStatus, 200, refundUuid: null);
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

    public function findWebhookRefund(string $type, array $payload): ?RefundResponseDTO
    {
        throw new PaymentProviderException('Test webhooks against the real SDK.');
    }

    /**
     * The buyer pays on the provider's page. No webhook is sent.
     */
    public function pay(string $checkoutId, Money $total): void
    {
        $this->sessions[$checkoutId] = CheckoutSessionStatusEnum::COMPLETE;
        $this->payments[$checkoutId] = $total;
    }

    private function failIfDown(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }

    private function failIfUnknown(string $checkoutId): void
    {
        if (in_array($checkoutId, $this->unknownSessions, true)) {
            throw new PaymentProviderException('No such session.', providerCode: 'resource_missing', httpStatus: 404);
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
            total: $this->payments[$id] ?? null,
            paymentId: isset($this->payments[$id]) ? "pi_{$id}" : null,
            orderUuid: null,
        );
    }
}
