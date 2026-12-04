<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Two-factor authentication for /admin
    |--------------------------------------------------------------------------
    |
    | A superadmin must have confirmed two-factor authentication (or a
    | passkey) before any /admin screen opens. Setting this to false only
    | has an effect when APP_ENV is "local": every other environment always
    | requires it, whatever this says. See App\Support\AdminTwoFactor.
    |
    */

    'require_two_factor' => (bool) env('ADMIN_REQUIRE_2FA', true),

];
