<?php

namespace App\Settings;

/**
 * Every system integration that is configured from /admin, in one place.
 * Source of the list: the product spec section 8.6 and docs/ARCHITECTURE.md
 * section 9.7.
 *
 * A field with `->config('a.b.c')` overrides that config value when an admin
 * has saved it, so the rest of the app keeps reading plain `config()`.
 */
class IntegrationCatalog
{
    /** @var array<string, Integration>|null */
    private ?array $integrations = null;

    /**
     * @return array<string, Integration>
     */
    public function all(): array
    {
        return $this->integrations ??= collect($this->definitions())
            ->keyBy(fn (Integration $integration) => $integration->group)
            ->all();
    }

    public function get(string $group): ?Integration
    {
        return $this->all()[$group] ?? null;
    }

    /**
     * Find the field definition behind a full setting key ("auth.google.client_id").
     */
    public function fieldFor(string $key): ?Field
    {
        foreach ($this->all() as $integration) {
            if (str_starts_with($key, $integration->group.'.')) {
                return $integration->field(substr($key, strlen($integration->group) + 1));
            }
        }

        return null;
    }

    /**
     * @return list<Integration>
     */
    private function definitions(): array
    {
        return [
            new Integration(
                group: 'auth.google',
                name: 'Google sign-in',
                description: 'Let people sign in and register with their Google account.',
                fields: [
                    Field::text('client_id', 'Client ID')->required()->config('services.google.client_id'),
                    Field::secret('client_secret', 'Client secret')->required()->config('services.google.client_secret'),
                    Field::toggle('enabled', 'Show "Continue with Google"')->config('services.google.enabled'),
                ],
                urls: ['Authorized redirect URI' => '/auth/google/callback'],
                consoleUrl: 'https://console.cloud.google.com/apis/credentials',
            ),
            new Integration(
                group: 'auth.github',
                name: 'GitHub sign-in',
                description: 'Let people sign in and register with their GitHub account.',
                fields: [
                    Field::text('client_id', 'Client ID')->required()->config('services.github.client_id'),
                    Field::secret('client_secret', 'Client secret')->required()->config('services.github.client_secret'),
                    Field::toggle('enabled', 'Show "Continue with GitHub"')->config('services.github.enabled'),
                ],
                urls: ['Authorization callback URL' => '/auth/github/callback'],
                consoleUrl: 'https://github.com/settings/developers',
            ),
            new Integration(
                group: 'mail.sendscape',
                name: 'Sendscape',
                description: 'Transactional email, and the bounce and complaint webhook.',
                fields: [
                    Field::secret('api_key', 'API key')->required()->config('services.sendscape.key'),
                    Field::secret('webhook_secret', 'Webhook signing secret')->config('services.sendscape.webhook_secret')
                        ->help('Verifies bounce and complaint webhooks.'),
                    Field::email('from_address', 'From address')->config('mail.from.address')
                        ->help('Must be on a sender domain verified in Sendscape.'),
                    Field::text('from_name', 'From name')->config('mail.from.name'),
                    Field::toggle('enabled', 'Send all mail through Sendscape')->config('mail.default', [true => 'sendscape'])
                        ->help('Off leaves the mailer from the environment (MAIL_MAILER) in place.'),
                ],
                urls: ['Webhook URL' => '/webhooks/sendscape'],
            ),
            new Integration(
                group: 'billing.stripe',
                name: 'Stripe',
                description: 'Card payments and subscriptions, in any currency.',
                fields: [
                    Field::text('publishable_key', 'Publishable key')->required()->config('services.stripe.key'),
                    Field::secret('secret_key', 'Secret key')->required()->config('services.stripe.secret'),
                    Field::secret('webhook_secret', 'Webhook signing secret')->config('services.stripe.webhook_secret'),
                    Field::select('mode', 'Mode', ['test' => 'Test', 'live' => 'Live'])->default('test')->config('services.stripe.mode'),
                ],
                urls: ['Webhook URL' => '/webhooks/stripe'],
                consoleUrl: 'https://dashboard.stripe.com/apikeys',
                note: 'Add the webhook URL in Stripe (Developers, Webhooks) with these events: checkout.session.completed, customer.subscription.created, customer.subscription.updated, customer.subscription.deleted, invoice.paid, invoice.payment_failed, charge.refunded. Paste its signing secret (whsec_...) here. Switch on the customer portal in Stripe so people can change their card.',
            ),
            new Integration(
                group: 'billing.chip',
                name: 'CHIP',
                description: 'FPX, Malaysian cards and e-wallets, in MYR.',
                fields: [
                    Field::text('brand_id', 'Brand ID')->required()->config('services.chip.brand_id'),
                    Field::secret('api_key', 'API key')->required()->config('services.chip.api_key'),
                    Field::secret('webhook_public_key', 'Webhook public key')->config('services.chip.webhook_public_key'),
                    Field::select('mode', 'Mode', ['test' => 'Test', 'live' => 'Live'])->default('test')->config('services.chip.mode'),
                ],
                urls: ['Webhook URL' => '/webhooks/chip'],
                consoleUrl: 'https://gate.chip-in.asia',
                note: 'Add the webhook URL in CHIP (Developers, Webhooks) for purchase events, and paste the public key CHIP shows for that webhook here, as PEM. Test and live differ by API key only.',
            ),
            new Integration(
                group: 'billing.tax',
                name: 'Invoices and tax',
                description: 'The SST rate and the business details printed on invoices.',
                fields: [
                    Field::text('rate', 'SST rate (%)')->config('billing.tax.rate')
                        ->help('For example 8. Leave empty or 0 to charge no tax. Charged to customers billed in Malaysia.'),
                    Field::text('business_name', 'Business name')->config('billing.business.name'),
                    Field::text('registration_no', 'Company registration number')->config('billing.business.registration_no'),
                    Field::text('tax_no', 'SST registration number')->config('billing.business.tax_no'),
                    Field::text('address', 'Business address')->config('billing.business.address'),
                    Field::email('email', 'Billing contact email')->config('billing.business.email'),
                    Field::text('invoice_prefix', 'Invoice number prefix')->config('billing.invoice.prefix')
                        ->help('Invoices are numbered PREFIX-YEAR-000001. Defaults to ZN.'),
                ],
                note: 'Invoices already issued keep the details and the rate they were issued with.',
            ),
            new Integration(
                group: 'storage.r2',
                name: 'Cloudflare R2',
                description: 'Media storage (media phase).',
                fields: [
                    Field::text('account_id', 'Account ID')->required()->config('services.r2.account_id'),
                    Field::text('access_key_id', 'Access key ID')->required()->config('services.r2.access_key_id'),
                    Field::secret('secret_access_key', 'Secret access key')->required()->config('services.r2.secret_access_key'),
                    Field::text('bucket', 'Bucket')->required()->config('services.r2.bucket'),
                    Field::url('public_url', 'Public URL')->config('services.r2.public_url')
                        ->help('Base URL that media is served from.'),
                ],
                consoleUrl: 'https://dash.cloudflare.com/?to=/:account/r2',
                note: 'Stored now, used when media uploads are built.',
            ),
            new Integration(
                group: 'security.turnstile',
                name: 'Cloudflare Turnstile',
                description: 'Bot check on sign-up and password reset.',
                fields: [
                    Field::text('site_key', 'Site key')->required()->config('services.turnstile.site_key'),
                    Field::secret('secret_key', 'Secret key')->required()->config('services.turnstile.secret_key'),
                    Field::toggle('enabled', 'Enabled')->config('services.turnstile.enabled'),
                ],
                consoleUrl: 'https://dash.cloudflare.com/?to=/:account/turnstile',
                note: 'When enabled, the register and forgot-password forms refuse a post that Turnstile has not passed.',
            ),
            new Integration(
                group: 'observability.sentry',
                name: 'Sentry',
                description: 'Error reporting.',
                fields: [
                    Field::secret('dsn', 'DSN')->required()->config('services.sentry.dsn'),
                    Field::text('environment', 'Environment')->config('services.sentry.environment')
                        ->help('Defaults to the app environment.'),
                    Field::toggle('enabled', 'Enabled')->config('services.sentry.enabled'),
                ],
                consoleUrl: 'https://sentry.io',
                note: 'Errors from the web app, the queue worker and the scheduler are sent while this is on. No request bodies, cookies or IP addresses are sent, and tokens and keys are filtered out (App\Support\SentryScrubber). Browser errors are not sent.',
            ),
            new Integration(
                group: 'analytics.posthog',
                name: 'PostHog',
                description: 'Product analytics.',
                fields: [
                    Field::text('project_key', 'Project API key')->required()->config('services.posthog.project_key'),
                    Field::url('host', 'Host')->default('https://us.i.posthog.com')->config('services.posthog.host'),
                    Field::toggle('enabled', 'Enabled')->config('services.posthog.enabled'),
                ],
                consoleUrl: 'https://app.posthog.com',
                note: 'While this is on, pages send page views and clicks with every text masked, and the signed-in person by internal id only (no name or email). No session recordings or surveys. Use the host of your region: https://us.i.posthog.com or https://eu.i.posthog.com.',
            ),
        ];
    }
}
