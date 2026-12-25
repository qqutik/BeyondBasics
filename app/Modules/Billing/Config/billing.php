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
        // How long the payment page lives. Stripe accepts 30 minutes to 24 hours.
        'ttl_minutes' => 30,
        // Smallest total the provider can charge, in minor units. Stripe: 0.50 for USD and EUR. UAH has no
        // published minimum, the charge must be worth the minimum of the payout currency: 30 UAH leaves a margin.
        'min_totals' => [
            'USD' => 50,
            'EUR' => 50,
            'UAH' => 3000,
        ],
        // Pages of the client app (identity.frontend_url) the provider sends the buyer back to.
        'success_path' => '/orders/{uuid}?checkout=success',
        'cancel_path' => '/orders/{uuid}?checkout=canceled',
    ],

    // billing:reconcile, the safety net for lost webhooks.
    'reconciliation' => [
        // How long after checkout.ttl_minutes the webhook may still come on its own.
        'order_grace_minutes' => 15,
        // Must be longer than all attempts of ProcessWebhookJob with their pauses (about 22 minutes).
        'webhook_stuck_minutes' => 30,
    ],
];
