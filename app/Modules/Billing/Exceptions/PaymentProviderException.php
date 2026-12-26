<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A call to the payment provider failed: refused, timed out or returned something unexpected.
 * The buyer gets a neutral 502, the provider's message goes only to the log.
 */
final class PaymentProviderException extends RuntimeException
{
    /**
     * @param  string|null  $providerCode  error code in the provider's system
     * @param  int|null  $httpStatus  null when there was no response at all
     */
    public function __construct(
        string $message,
        public readonly ?string $providerCode = null,
        public readonly ?int $httpStatus = null,
        public readonly ?string $requestId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }

    /**
     * The provider understood the request and said no: nothing was done and a repeat would get the same answer.
     * Anything else (timeout, 5xx, rate limit, a wrong key on our side) leaves the result unknown or is worth repeating.
     */
    public function isRefusal(): bool
    {
        return in_array(
            $this->httpStatus,
            [Response::HTTP_BAD_REQUEST, Response::HTTP_PAYMENT_REQUIRED, Response::HTTP_NOT_FOUND],
            true,
        );
    }

    /**
     * The provider does not know the object: for example, the account or its keys were changed after it was created.
     */
    public function isNotFound(): bool
    {
        return $this->httpStatus === Response::HTTP_NOT_FOUND;
    }

    /**
     * @return array<string, int|string|null>
     */
    public function context(): array
    {
        return [
            'provider_code' => $this->providerCode,
            'http_status' => $this->httpStatus,
            'request_id' => $this->requestId,
        ];
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(
            ['message' => 'The payment provider is unavailable. Please try again later.'],
            Response::HTTP_BAD_GATEWAY,
        );
    }
}
