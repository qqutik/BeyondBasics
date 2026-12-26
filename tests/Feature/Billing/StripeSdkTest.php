<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use App\Modules\Billing\Exceptions\InvalidWebhookException;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Sdk\DTO\CheckoutLineItemDTO;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionRequestDTO;
use App\Modules\Billing\Sdk\DTO\RefundRequestDTO;
use App\Modules\Billing\Sdk\PaymentGatewayFactory;
use App\Modules\Billing\Sdk\PaymentGatewayInterface;
use App\Shared\Enums\CurrencyEnum;
use App\Shared\ValueObjects\Money;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\WebhookSignature;
use Tests\Fakes\FakeStripeHttpClient;

const STRIPE_TEST_KEY = 'sk_test_not_a_real_key';
const STRIPE_TEST_WEBHOOK_SECRET = 'whsec_not_a_real_secret';

beforeEach(function () {
    config([
        'services.stripe.secret' => STRIPE_TEST_KEY,
        'services.stripe.webhook_secret' => STRIPE_TEST_WEBHOOK_SECRET,
    ]);
});

// The library keeps its HTTP client in a static property: do not leak the fake into other tests.
afterEach(function () {
    ApiRequestor::setHttpClient(new CurlClient);
});

function stripeSdk(?FakeStripeHttpClient $httpClient = null): PaymentGatewayInterface
{
    ApiRequestor::setHttpClient($httpClient ?? new FakeStripeHttpClient(null));

    return app(PaymentGatewayFactory::class)->make(PaymentProviderEnum::STRIPE);
}

/**
 * Stripe always sends every field, the unused ones as null.
 *
 * @param  array<string, mixed>  $session
 * @return array<string, mixed>
 */
function stripeSession(array $session): array
{
    return [
        'url' => null,
        'payment_status' => 'unpaid',
        'amount_total' => 1999,
        'currency' => 'eur',
        'payment_intent' => null,
        'client_reference_id' => null,
        ...$session,
    ];
}

function checkoutSessionRequest(): CheckoutSessionRequestDTO
{
    return new CheckoutSessionRequestDTO(
        orderUuid: 'order-uuid',
        lineItems: [
            new CheckoutLineItemDTO('PHP', Money::of(1999, CurrencyEnum::EUR)),
            new CheckoutLineItemDTO('Gift', Money::of(0, CurrencyEnum::EUR)),
        ],
        successUrl: 'https://front.test/ok',
        cancelUrl: 'https://front.test/no',
        expiresAt: new DateTimeImmutable('2026-12-25 12:30:00 UTC'),
    );
}

it('creates a card-only session with the order uuid as the idempotency key', function () {
    $httpClient = new FakeStripeHttpClient(
        stripeSession(['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'open', 'url' => 'https://checkout.stripe.com/c/1']),
    );

    $responseDTO = stripeSdk($httpClient)->createCheckout(checkoutSessionRequest());

    expect($responseDTO->id)->toBe('cs_1')
        ->and($responseDTO->status)->toBe(CheckoutSessionStatusEnum::OPEN)
        ->and($responseDTO->url)->toBe('https://checkout.stripe.com/c/1')
        ->and($responseDTO->httpStatus)->toBe(200)
        ->and($httpClient->method)->toBe('post')
        ->and($httpClient->url)->toEndWith('/v1/checkout/sessions')
        ->and($httpClient->headers)->toContain('Idempotency-Key: order-uuid')
        ->and($httpClient->params)->toBe([
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'client_reference_id' => 'order-uuid',
            'line_items' => [
                ['quantity' => 1, 'price_data' => ['currency' => 'eur', 'unit_amount' => 1999, 'product_data' => ['name' => 'PHP']]],
                ['quantity' => 1, 'price_data' => ['currency' => 'eur', 'unit_amount' => 0, 'product_data' => ['name' => 'Gift']]],
            ],
            'success_url' => 'https://front.test/ok',
            'cancel_url' => 'https://front.test/no',
            // One minute over the requested time: Stripe refuses anything under 30 minutes by its own clock.
            'expires_at' => (new DateTimeImmutable('2026-12-25 12:31:00 UTC'))->getTimestamp(),
        ]);
});

it('reads a session', function () {
    $httpClient = new FakeStripeHttpClient(stripeSession(['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'complete', 'url' => null]));

    $responseDTO = stripeSdk($httpClient)->getCheckout('cs_1');

    expect($responseDTO->status)->toBe(CheckoutSessionStatusEnum::COMPLETE)
        ->and($responseDTO->url)->toBeNull()
        ->and($httpClient->method)->toBe('get')
        ->and($httpClient->url)->toEndWith('/v1/checkout/sessions/cs_1');
});

it('expires a session', function () {
    $httpClient = new FakeStripeHttpClient(stripeSession(['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'expired', 'url' => null]));

    expect(stripeSdk($httpClient)->expireCheckout('cs_1')->status)->toBe(CheckoutSessionStatusEnum::EXPIRED)
        ->and($httpClient->method)->toBe('post')
        ->and($httpClient->url)->toEndWith('/v1/checkout/sessions/cs_1/expire');
});

it('creates a refund and translates its status', function (string $stripeStatus, RefundStatusEnum $expected) {
    $uuid = '01a2acd9-6a64-7ab0-9d37-7a6bb362b0fc';
    $httpClient = new FakeStripeHttpClient([
        'id' => 're_1', 'object' => 'refund', 'status' => $stripeStatus, 'metadata' => ['refund_uuid' => $uuid],
    ]);

    $responseDTO = stripeSdk($httpClient)
        ->createRefund(new RefundRequestDTO($uuid, 'pi_1', Money::of(500, CurrencyEnum::USD)));

    expect($responseDTO->id)->toBe('re_1')
        ->and($responseDTO->status)->toBe($expected)
        ->and($responseDTO->refundUuid)->toBe($uuid)
        ->and($httpClient->headers)->toContain("Idempotency-Key: {$uuid}")
        ->and($httpClient->params)
        ->toBe(['payment_intent' => 'pi_1', 'amount' => 500, 'metadata' => ['refund_uuid' => $uuid]]);
})->with([
    ['succeeded', RefundStatusEnum::SUCCEEDED],
    ['pending', RefundStatusEnum::PENDING],
    ['requires_action', RefundStatusEnum::PENDING],
    ['failed', RefundStatusEnum::FAILED],
    ['canceled', RefundStatusEnum::FAILED],
]);

it('reads a refund', function () {
    $httpClient = new FakeStripeHttpClient(['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded', 'metadata' => []]);

    $responseDTO = stripeSdk($httpClient)->getRefund('re_1');

    expect($responseDTO->id)->toBe('re_1')
        ->and($responseDTO->status)->toBe(RefundStatusEnum::SUCCEEDED)
        ->and($httpClient->method)->toBe('get')
        ->and($httpClient->url)->toEndWith('/v1/refunds/re_1');
});

/**
 * The exception a failed call ends with.
 */
function stripeFailure(FakeStripeHttpClient $httpClient): PaymentProviderException
{
    try {
        stripeSdk($httpClient)->getCheckout('cs_1');
    } catch (PaymentProviderException $exception) {
        return $exception;
    }

    throw new LogicException('The call did not fail.');
}

it('turns a Stripe error into its own exception with the code, status and request id', function () {
    $exception = stripeFailure(new FakeStripeHttpClient(
        ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such session']],
        404,
    ));

    expect($exception->context())
        ->toBe(['provider_code' => 'resource_missing', 'http_status' => 404, 'request_id' => 'req_test'])
        ->and($exception->getMessage())->toContain('No such session');
});

it('reports no http status when Stripe cannot be reached', function () {
    expect(stripeFailure(new FakeStripeHttpClient(null))->httpStatus)->toBeNull();
});

it('does not repeat the part of the key Stripe quotes in an authentication error', function () {
    $exception = stripeFailure(new FakeStripeHttpClient(
        ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided: sk_test_****_key']],
        401,
    ));

    expect((string) $exception)->not->toContain('sk_test')
        ->and($exception->httpStatus)->toBe(401);
});

it('fails as a provider error when the key is not configured', function () {
    config(['services.stripe.secret' => '']);

    expect(stripeFailure(new FakeStripeHttpClient(['id' => 'cs_1']))->getMessage())
        ->toBe('Stripe did not accept the API key.');
});

it('refuses a session status it does not know', function () {
    $exception = stripeFailure(new FakeStripeHttpClient(stripeSession(['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'paused'])));

    expect($exception->getMessage())->toContain('unknown checkout session status');
});

it('reads a webhook with a valid signature', function () {
    $payload = '{"id":"evt_1","object":"event","type":"checkout.session.completed","data":{"object":{"id":"cs_1"}}}';

    $eventDTO = stripeSdk()->parseWebhook(
        $payload,
        WebhookSignature::generateSignatureHeader($payload, STRIPE_TEST_WEBHOOK_SECRET),
    );

    expect($eventDTO->id)->toBe('evt_1')
        ->and($eventDTO->type)->toBe('checkout.session.completed')
        ->and($eventDTO->payload)->toEqual(json_decode($payload, true));
});

it('refuses a webhook it cannot trust', function (Closure $signature) {
    $header = $signature('{"id":"evt_1","object":"event","type":"x"}');

    stripeSdk()->parseWebhook('{"id":"evt_1","object":"event","type":"x"}', is_string($header) ? $header : '');
})->with([
    'other secret' => [fn (string $payload): string => WebhookSignature::generateSignatureHeader($payload, 'whsec_other')],
    'other body' => [fn (): string => WebhookSignature::generateSignatureHeader('{}', STRIPE_TEST_WEBHOOK_SECRET)],
    'expired' => [fn (string $payload): string => WebhookSignature::generateSignatureHeader($payload, STRIPE_TEST_WEBHOOK_SECRET, time() - 3600)],
    'no signature' => [fn (): string => ''],
    'malformed header' => [fn (): string => 't'],
])->throws(InvalidWebhookException::class);

it('refuses every webhook while the signing secret is not configured', function () {
    config(['services.stripe.webhook_secret' => '']);

    stripeSdk()->parseWebhook('{}', 't='.time().',v1='.hash_hmac('sha256', time().'.{}', ''));
})->throws(InvalidWebhookException::class);
