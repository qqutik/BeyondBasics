<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk;

use App\Modules\Billing\Exceptions\InvalidWebhookException;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionRequestDTO;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionResponseDTO;
use App\Modules\Billing\Sdk\DTO\RefundRequestDTO;
use App\Modules\Billing\Sdk\DTO\RefundResponseDTO;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;

/**
 * What Billing needs from a payment provider. Internal to the module.
 *
 * Services do not call it directly for outgoing requests: PaymentService does, and logs every call.
 * These are HTTP requests, never make them inside a DB transaction.
 */
interface PaymentGatewayInterface
{
    /**
     * @throws PaymentProviderException
     */
    public function createCheckout(CheckoutSessionRequestDTO $requestDTO): CheckoutSessionResponseDTO;

    /**
     * @throws PaymentProviderException
     */
    public function getCheckout(string $checkoutId): CheckoutSessionResponseDTO;

    /**
     * Closes an open session, so it can no longer be paid.
     *
     * @throws PaymentProviderException also when the session is already complete or expired
     */
    public function expireCheckout(string $checkoutId): CheckoutSessionResponseDTO;

    /**
     * @throws PaymentProviderException
     */
    public function createRefund(RefundRequestDTO $requestDTO): RefundResponseDTO;

    /**
     * @throws PaymentProviderException
     */
    public function getRefund(string $providerRefundId): RefundResponseDTO;

    /**
     * Name of the HTTP header that carries the webhook signature.
     */
    public function getWebhookSignatureHeader(): string;

    /**
     * @param  string  $payload  raw request body: the signature is calculated from the exact bytes
     *
     * @throws InvalidWebhookException
     */
    public function parseWebhook(string $payload, string $signature): WebhookEventDTO;

    /**
     * The checkout session a stored webhook event is about.
     *
     * @param  array<array-key, mixed>  $payload  WebhookEventDTO::$payload
     * @return CheckoutSessionResponseDTO|null null when an event of this type does not finish a session
     *
     * @throws PaymentProviderException the event cannot be read
     */
    public function findWebhookCheckout(string $type, array $payload): ?CheckoutSessionResponseDTO;

    /**
     * The refund a stored webhook event is about.
     *
     * @param  array<array-key, mixed>  $payload  WebhookEventDTO::$payload
     * @return RefundResponseDTO|null null when an event of this type is not about a refund
     *
     * @throws PaymentProviderException the event cannot be read
     */
    public function findWebhookRefund(string $type, array $payload): ?RefundResponseDTO;
}
