<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\CaseInsensitiveArray;

/**
 * Answers the Stripe library instead of the network and remembers what it was asked.
 */
final class FakeStripeHttpClient implements ClientInterface
{
    public string $method = '';

    public string $url = '';

    /** @var array<array-key, mixed> */
    public array $headers = [];

    /** @var array<array-key, mixed> */
    public array $params = [];

    /**
     * @param  array<string, mixed>|null  $body  null: no connection
     */
    public function __construct(private readonly ?array $body, private readonly int $status = 200) {}

    /**
     * @param  array<array-key, mixed>  $headers
     * @param  array<array-key, mixed>  $params
     * @return array{string, int, CaseInsensitiveArray}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $this->method = $method;
        $this->url = $absUrl;
        $this->headers = $headers;
        $this->params = $params;

        if ($this->body === null) {
            throw new ApiConnectionException('Could not connect to Stripe.');
        }

        return [json_encode($this->body, JSON_THROW_ON_ERROR), $this->status, new CaseInsensitiveArray(['request-id' => 'req_test'])];
    }
}
