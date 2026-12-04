<?php

use App\Support\Cloud;

/*
| Edition settings.
|
| SELF_HOSTED=true (the default when the private `cloud/` folder is not
| installed) lifts every plan limit and hides plans, checkout and invoices.
| Set SELF_HOSTED=false to run your own paid service with the billing engine.
*/

return [

    'self_hosted' => (bool) env('SELF_HOSTED', ! Cloud::installed()),

    // Where the "Privacy" and "Terms" links on the sign-up screens point when
    // the cloud edition (which has its own legal pages) is not installed.
    // Empty hides the links.
    'legal' => [
        'privacy_url' => env('ZENISTER_PRIVACY_URL'),
        'terms_url' => env('ZENISTER_TERMS_URL'),
    ],

];
