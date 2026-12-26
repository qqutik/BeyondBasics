<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk\Stripe;

use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Exceptions\InvalidWebhookException;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Sdk\DTO\CheckoutLineItemDTO;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionRequestDTO;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionResponseDTO;
use App\Modules\Billing\Sdk\DTO\RefundRequestDTO;
use App\Modules\Billing\Sdk\DTO\RefundResponseDTO;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;
use App\Modules\Billing\Sdk\PaymentGatewayInterface;
use App\Shared\Enums\CurrencyEnum;
use App\Shared\ValueObjects\Money;
use Closure;
use Illuminate\Support\Str;
use SensitiveParameter;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\ExceptionInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\StripeClient;
use Stripe\Webhook;

/**
 * The only class that knows Stripe: nothing from \Stripe\* leaves it.
 */
final readonly class StripeSdk implements PaymentGatewayInterface
{
    private StripeClient $client;

    public function __construct(
        #[SensitiveParameter] string $secretKey,
        #[SensitiveParameter] private string $webhookSecret,
        int $connectTimeout,
        int $timeout,
        int $maxRetries,
    ) {
        // An empty key makes the client's constructor throw. Null fails on the first call instead,
        // as an authentication error that callers already handle.
        $this->client = new StripeClient([
            'api_key' => $secretKey === '' ? null : $secretKey,
            'max_network_retries' => $maxRetries,
        ]);

        // Stripe has no per-client timeouts, only this shared HTTP client (80 seconds by default).
        $httpClient = CurlClient::instance();

        if ($httpClient instanceof CurlClient) {
            $httpClient->setConnectTimeout($connectTimeout);
            $httpClient->setTimeout($timeout);
        }
    }

    public function createCheckout(CheckoutSessionRequestDTO $requestDTO): CheckoutSessionResponseDTO
    {
        return $this->call(fn (): CheckoutSessionResponseDTO => $this->toCheckoutDTO($this->client->checkout->sessions->create([
            'mode' => 'payment',
            // Delayed methods are confirmed days later, long after the order has expired.
            'payment_method_types' => ['card'],
            'client_reference_id' => $requestDTO->orderUuid,
            'line_items' => array_map(static fn (CheckoutLineItemDTO $lineItemDTO): array => [
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($lineItemDTO->price->currency()->value),
                    'unit_amount' => $lineItemDTO->price->amount(),
                    'product_data' => ['name' => $lineItemDTO->title],
                ],
            ], $requestDTO->lineItems),
            'success_url' => $requestDTO->successUrl,
            'cancel_url' => $requestDTO->cancelUrl,
            // Stripe refuses less than 30 minutes counted from the moment IT gets the request,
            // so a 30-minute session needs a margin for the network and clock difference.
            'expires_at' => $requestDTO->expiresAt->getTimestamp() + 60,
        ], ['idempotency_key' => $requestDTO->orderUuid])));
    }

    public function getCheckout(string $checkoutId): CheckoutSessionResponseDTO
    {
        return $this->call(fn (): CheckoutSessionResponseDTO => $this->toCheckoutDTO(
            $this->client->checkout->sessions->retrieve($checkoutId),
        ));
    }

    public function expireCheckout(string $checkoutId): CheckoutSessionResponseDTO
    {
        return $this->call(fn (): CheckoutSessionResponseDTO => $this->toCheckoutDTO(
            $this->client->checkout->sessions->expire($checkoutId),
        ));
    }

    public function createRefund(RefundRequestDTO $requestDTO): RefundResponseDTO
    {
        return $this->call(fn (): RefundResponseDTO => $this->toRefundDTO($this->client->refunds->create([
            'payment_intent' => $requestDTO->paymentId,
            'amount' => $requestDTO->amount->amount(),
            // Webhooks bring it back, so a refund is found even when the answer to this request was lost.
            'metadata' => ['refund_uuid' => $requestDTO->refundUuid],
        ], ['idempotency_key' => $requestDTO->refundUuid])));
    }

    public function getRefund(string $providerRefundId): RefundResponseDTO
    {
        return $this->call(fn (): RefundResponseDTO => $this->toRefundDTO($this->client->refunds->retrieve($providerRefundId)));
    }

    public function getWebhookSignatureHeader(): string
    {
        return 'Stripe-Signature';
    }

    public function parseWebhook(string $payload, string $signature): WebhookEventDTO
    {
        // The library reads a missing array key on a header part without "=", which would be a 500, not a refusal.
        if (preg_match('/^[^=,]+=[^,]*(,[^=,]+=[^,]*)*$/', $signature) !== 1) {
            throw new InvalidWebhookException('The webhook signature header is malformed.');
        }

        try {
            $event = Webhook::constructEvent($payload, $signature, $this->webhookSecret);
        } catch (ExceptionInterface $exception) {
            throw new InvalidWebhookException('The webhook signature or body is not valid.', previous: $exception);
        }

        return new WebhookEventDTO(id: $event->id, type: $event->type, payload: $event->toArray());
    }

    public function findWebhookCheckout(string $type, array $payload): ?CheckoutSessionResponseDTO
    {
        // payment_intent.payment_failed is not here on purpose: the buyer can try another card in the same session.
        if (! in_array($type, [Event::CHECKOUT_SESSION_COMPLETED, Event::CHECKOUT_SESSION_EXPIRED], true)) {
            return null;
        }

        $session = Event::constructFrom($payload)->data->object ?? null;

        if (! $session instanceof Session) {
            throw new PaymentProviderException("The Stripe event {$type} has no checkout session.");
        }

        return $this->toCheckoutDTO($session);
    }

    public function findWebhookRefund(string $type, array $payload): ?RefundResponseDTO
    {
        if (! in_array($type, [Event::REFUND_CREATED, Event::REFUND_UPDATED, Event::REFUND_FAILED], true)) {
            return null;
        }

        $refund = Event::constructFrom($payload)->data->object ?? null;

        if (! $refund instanceof Refund) {
            throw new PaymentProviderException("The Stripe event {$type} has no refund.");
        }

        return $this->toRefundDTO($refund);
    }

    private function toRefundDTO(Refund $refund): RefundResponseDTO
    {
        $refundUuid = $refund->metadata?->offsetGet('refund_uuid');

        return new RefundResponseDTO(
            id: $refund->id,
            status: match ($refund->status) {
                Refund::STATUS_SUCCEEDED => RefundStatusEnum::SUCCEEDED,
                Refund::STATUS_PENDING, Refund::STATUS_REQUIRES_ACTION => RefundStatusEnum::PENDING,
                Refund::STATUS_FAILED, Refund::STATUS_CANCELED => RefundStatusEnum::FAILED,
                default => throw new PaymentProviderException('Stripe returned an unknown refund status.'),
            },
            httpStatus: $refund->getLastResponse()?->code,
            // Anything else was not set by us, and Postgres would refuse to compare it with a uuid column.
            refundUuid: is_string($refundUuid) && Str::isUuid($refundUuid) ? $refundUuid : null,
        );
    }

    private function toCheckoutDTO(Session $session): CheckoutSessionResponseDTO
    {
        // Stripe writes currencies in lower case.
        $currencyEnum = CurrencyEnum::tryFrom(strtoupper((string) $session->currency));
        $payment = $session->payment_intent;
        $orderUuid = $session->client_reference_id;

        return new CheckoutSessionResponseDTO(
            id: $session->id,
            status: CheckoutSessionStatusEnum::tryFrom((string) $session->status)
                ?? throw new PaymentProviderException('Stripe returned an unknown checkout session status.'),
            url: $session->url,
            httpStatus: $session->getLastResponse()?->code,
            isPaid: $session->payment_status === Session::PAYMENT_STATUS_PAID,
            total: $currencyEnum === null || $session->amount_total === null
                ? null
                : Money::of($session->amount_total, $currencyEnum),
            paymentId: $payment instanceof PaymentIntent ? $payment->id : $payment,
            // Anything else was not set by us, and Postgres would refuse to compare it with a uuid column.
            orderUuid: Str::isUuid($orderUuid) ? $orderUuid : null,
        );
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $request
     * @return TResult
     *
     * @throws PaymentProviderException
     */
    private function call(Closure $request): mixed
    {
        try {
            return $request();
        } catch (AuthenticationException $exception) {
            // Stripe quotes a part of the key in this message: neither the message nor the original goes further.
            throw new PaymentProviderException(
                'Stripe did not accept the API key.',
                httpStatus: $exception->getHttpStatus(),
                requestId: $exception->getRequestId(),
            );
        } catch (ApiErrorException $exception) {
            throw new PaymentProviderException(
                $exception->getMessage(),
                providerCode: $exception->getStripeCode(),
                httpStatus: $exception->getHttpStatus(),
                requestId: $exception->getRequestId(),
                previous: $exception,
            );
        } catch (ExceptionInterface $exception) {
            throw new PaymentProviderException($exception->getMessage(), previous: $exception);
        }
    }
}
