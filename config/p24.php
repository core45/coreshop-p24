<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Configuration for Przelewy24
    |--------------------------------------------------------------------------
    |
    */

    // Host default preserved: inactive by default, but still shown on frontend
    // (config/payment-methods.php previously listed ID 1 as active=false,
    // show_on_frontend=true). Both flags still key off the same P24_ENABLED
    // toggle, so setting it explicitly to false hides the method too.
    'active' => env('P24_ENABLED', false),
    'show_on_frontend' => env('P24_ENABLED', true),

    'crc' => env('P24_CRC', null), // in P24 panel is called "Klucz do CRC"
    'key' => env('P24_KEY', null), // in P24 panel is called "Klucz do raportów"
    'merchantId' => env('P24_MERCHANT_ID', null), // in P24 is the name of the account
    'posId' => env('P24_POS_ID', null), // usually is the same as merchantId
    'country' => env('P24_COUNTRY', 'PL'),
    'currency' => env('P24_CURRENCY', 'PLN'),
    'allow_multi_currency' => env('P24_ALLOW_MULTI_CURRENCY', false),
    // The checkout success page (route front.checkout.payment.success). It reads the order
    // reference P24PaymentMethod appends, so it is also the fallback for an unset or empty value.
    'url_return' => env('P24_URL_RETURN') ?: '/payment/success',
    'url_status' => env('P24_URL_STATUS', null),
    'production' => env('P24_PRODUCTION', false),

];
