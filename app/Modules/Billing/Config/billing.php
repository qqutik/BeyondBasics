<?php

declare(strict_types=1);

return [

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
