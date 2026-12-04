<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'sendscape' => [
        'key' => env('SENDSCAPE_API_KEY'),
        'base_url' => env('SENDSCAPE_BASE_URL', 'https://api.sendscape.ai/v1'),
        'webhook_secret' => env('SENDSCAPE_WEBHOOK_SECRET'),
        'timeout' => (int) env('SENDSCAPE_TIMEOUT', 15),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrations managed from /admin
    |--------------------------------------------------------------------------
    |
    | The values below are only the .env fallback. Anything saved under
    | /admin → Integrations is written over these keys at boot (see
    | App\Settings\IntegrationCatalog), so code simply reads config().
    |
    */

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
        'enabled' => (bool) env('GOOGLE_SIGN_IN_ENABLED', false),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URI', '/auth/github/callback'),
        'enabled' => (bool) env('GITHUB_SIGN_IN_ENABLED', false),
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'mode' => env('STRIPE_MODE', 'test'),
    ],

    'chip' => [
        'brand_id' => env('CHIP_BRAND_ID'),
        'api_key' => env('CHIP_API_KEY'),
        'webhook_public_key' => env('CHIP_WEBHOOK_PUBLIC_KEY'),
        'mode' => env('CHIP_MODE', 'test'),
    ],

    'r2' => [
        'account_id' => env('R2_ACCOUNT_ID'),
        'access_key_id' => env('R2_ACCESS_KEY_ID'),
        'secret_access_key' => env('R2_SECRET_ACCESS_KEY'),
        'bucket' => env('R2_BUCKET'),
        'public_url' => env('R2_PUBLIC_URL'),
    ],

    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'enabled' => (bool) env('TURNSTILE_ENABLED', false),
    ],

    'sentry' => [
        'dsn' => env('SENTRY_LARAVEL_DSN'),
        'environment' => env('SENTRY_ENVIRONMENT'),
        'enabled' => (bool) env('SENTRY_ENABLED', false),
    ],

    'posthog' => [
        'project_key' => env('POSTHOG_PROJECT_KEY'),
        'host' => env('POSTHOG_HOST', 'https://us.i.posthog.com'),
        'enabled' => (bool) env('POSTHOG_ENABLED', false),
    ],

];
