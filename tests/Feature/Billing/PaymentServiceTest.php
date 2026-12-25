<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Enums\PaymentProviderLogTypeEnum;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Models\PaymentProviderLog;
use App\Modules\Billing\Sdk\DTO\CheckoutLineItemDTO;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionRequestDTO;
use App\Modules\Billing\Services\PaymentService;

it('logs a successful call without the payment page URL', function () {
    fakePaymentGateway();
    $order = billingOrder();

    $responseDTO = app(PaymentService::class)->createCheckout($order, new CheckoutSessionRequestDTO(
        orderUuid: $order->uuid,
        lineItems: [new CheckoutLineItemDTO('PHP', $order->totalMoney())],
        successUrl: 'https://front.test/ok',
        cancelUrl: 'https://front.test/no',
        expiresAt: new DateTimeImmutable('2026-12-25T12:30:00+00:00'),
    ));

    $log = PaymentProviderLog::query()->sole();

    expect($log->order_id)->toBe($order->id)
        ->and($log->provider)->toBe(PaymentProviderEnum::STRIPE)
        ->and($log->type)->toBe(PaymentProviderLogTypeEnum::CHECKOUT_CREATE)
        ->and($log->external_id)->toBe($responseDTO->id)
        ->and($log->http_status)->toBe(200)
        ->and($log->request)->toEqual([
            'order_uuid' => $order->uuid,
            'line_items' => [['title' => 'PHP', 'price' => ['amount' => 4498, 'currency' => 'USD']]],
            'success_url' => 'https://front.test/ok',
            'cancel_url' => 'https://front.test/no',
            'expires_at' => '2026-12-25T12:30:00+00:00',
        ])
        ->and($log->response)->toEqual(['id' => $responseDTO->id, 'status' => 'open']);
});

it('logs a failed call and passes the error on', function () {
    $gateway = fakePaymentGateway();
    $gateway->failure = new PaymentProviderException('No such session', 'resource_missing', 404, 'req_1');
    $order = billingOrder();

    expect(fn () => app(PaymentService::class)->getCheckout($order, 'cs_lost'))->toThrow($gateway->failure);

    $log = PaymentProviderLog::query()->sole();

    expect($log->type)->toBe(PaymentProviderLogTypeEnum::CHECKOUT_GET)
        ->and($log->external_id)->toBe('cs_lost')
        ->and($log->request)->toBeNull()
        ->and($log->http_status)->toBe(404)
        ->and($log->response)
        ->toEqual(['error' => ['code' => 'resource_missing', 'message' => 'No such session', 'request_id' => 'req_1']]);
});
