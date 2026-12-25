<?php

declare(strict_types=1);

return [

    // The platform's part of a sale in basis points (2000 = 20%). Copied into order_items at purchase time:
    // a new value applies only to new orders.
    'platform_fee_bps' => 2000,

    'pagination' => [
        'per_page' => 20,
        'max_per_page' => 100,
    ],

    'checkout' => [
        // Most courses in one order (one cart).
        'max_items' => 20,
        // Used when the buyer does not choose a provider. A PaymentProviderEnum value.
        'default_provider' => 'stripe',
    ],
];
