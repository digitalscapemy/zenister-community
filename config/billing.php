<?php

/*
| Billing: gateways, dunning, invoices and tax.
|
| Gateway keys live in config/services.php (`services.stripe`, `services.chip`)
| and are entered in /admin, Integrations. The tax rate and the business
| details printed on invoices are entered there too ("Invoices and tax");
| the values below are what applies until an admin saves something.
*/

return [

    // Currencies plans can be priced in. Amounts are stored in minor units
    // (sen, cents); both currencies here have two decimals.
    'currencies' => ['MYR', 'USD'],

    // Which gateways can take a currency, the default first. A gateway that
    // is not configured in /admin is skipped. "*" is every other currency.
    'gateways' => [
        'MYR' => ['chip', 'stripe'],
        '*' => ['stripe'],
    ],

    'trial' => [
        // The "your trial is ending" email goes out this many days before the end.
        'reminder_days' => 3,
    ],

    'dunning' => [
        // After a payment fails: try the saved payment method again this many
        // days later, counted from the first failure. Each failed try sends an email.
        'retry_days' => [1, 3, 5],
        // The workspace keeps its plan this many days after the first failure.
        // When they are over the subscription ends and the workspace goes
        // back to the default plan.
        'grace_days' => 7,
    ],

    // A checkout that was opened and never finished is closed after this long.
    'checkout_ttl_hours' => 24,

    'invoice' => [
        // Invoice numbers look like ZN-2026-000123.
        'prefix' => env('BILLING_INVOICE_PREFIX', 'ZN'),
    ],

    'tax' => [
        // Percent, e.g. "8" or "8.00". 0 or empty: no tax line.
        'rate' => env('BILLING_SST_RATE', 0),
        'label' => env('BILLING_TAX_LABEL', 'SST'),
        // Tax is charged to customers billed in this country. When a
        // workspace has not told us its country, a MYR price counts as local.
        'country' => 'MY',
    ],

    // The seller, as printed on invoices.
    'business' => [
        'name' => env('BILLING_BUSINESS_NAME', env('APP_NAME', 'Zenister')),
        'registration_no' => env('BILLING_BUSINESS_REGISTRATION_NO'),
        'tax_no' => env('BILLING_BUSINESS_TAX_NO'),
        'address' => env('BILLING_BUSINESS_ADDRESS'),
        'email' => env('BILLING_BUSINESS_EMAIL'),
    ],

    'stripe' => [
        'base_url' => 'https://api.stripe.com/v1',
        // Requests are pinned to this API version so response shapes do not
        // move under us. The webhook endpoint in Stripe should use the same.
        'version' => '2024-06-20',
        // How old a webhook's timestamp may be, in seconds.
        'webhook_tolerance' => 300,
    ],

    'chip' => [
        'base_url' => 'https://gate.chip-in.asia/api/v1',
    ],

];
