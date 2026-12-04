<?php

/*
|--------------------------------------------------------------------------
| The public site
|--------------------------------------------------------------------------
|
| Who runs Zenister and how to reach them, as shown on the landing page,
| the legal pages and in structured data. Every value in square brackets
| or ending in example.com is a PLACEHOLDER the owner must replace (in
| .env) before launch.
|
*/

return [

    // The legal entity behind the product. Printed on /privacy, /terms and /security.
    'company' => [
        'name' => env('SITE_COMPANY_NAME', '[Company legal name]'),
        'registration' => env('SITE_COMPANY_REGISTRATION', '[Company registration number]'),
        'address' => env('SITE_COMPANY_ADDRESS', '[Registered business address, Malaysia]'),
    ],

    // Where people write to. One mailbox may serve all four.
    'contact' => [
        'support' => env('SITE_SUPPORT_EMAIL', 'support@example.com'),
        'privacy' => env('SITE_PRIVACY_EMAIL', 'privacy@example.com'),
        'security' => env('SITE_SECURITY_EMAIL', 'security@example.com'),
        'legal' => env('SITE_LEGAL_EMAIL', 'legal@example.com'),
    ],

    'legal' => [
        // "Last updated" on the legal pages, as YYYY-MM-DD.
        'updated' => env('SITE_LEGAL_UPDATED', '2026-11-25'),
        // Shows the "draft for legal review" banner on each legal page.
        // Switch it off only after a lawyer has signed the text off.
        'draft' => (bool) env('SITE_LEGAL_DRAFT', true),
    ],

    // The open-source repository, as owner/name. Its star count shows in the
    // site header once the repository is public; empty hides the button.
    'github' => [
        'repo' => env('SITE_GITHUB_REPO'),
    ],

    // Whether search engines may index the public pages. Off everywhere but
    // production, so a staging copy never ends up in search results.
    'indexable' => (bool) env('SITE_INDEXABLE', env('APP_ENV') === 'production'),

    // Image for link previews (Open Graph, X). A path under public/ or a full
    // address. PLACEHOLDER: the app icon, until a 1200x630 image exists.
    'og_image' => env('SITE_OG_IMAGE', '/apple-touch-icon.png'),

];
