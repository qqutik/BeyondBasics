<?php

declare(strict_types=1);

namespace App\Modules\Billing\Sdk;

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Sdk\Stripe\StripeSdk;
use Illuminate\Contracts\Container\Container;

/**
 * An existing order must always go to the provider it was created with, whatever the default is now.
 */
final readonly class PaymentGatewayFactory
{
    public function __construct(private Container $container) {}

    public function make(PaymentProviderEnum $providerEnum): PaymentGatewayInterface
    {
        return $this->container->make(match ($providerEnum) {
            PaymentProviderEnum::STRIPE => StripeSdk::class,
        });
    }
}
