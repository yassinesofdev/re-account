<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Free organization plans
    |--------------------------------------------------------------------------
    |
    | Plans are not defined by seat numbers: an org's seat limit for a product
    | is the quantity it bought (min 2). Free org plans (price 0) still need a
    | cap to prevent abuse; this one global value applies to all of them.
    |
    */

    'free_org_max_seats' => (int) env('FREE_ORG_MAX_SEATS', 3),

    /*
    |--------------------------------------------------------------------------
    | Stripe's minimum charge per currency (minor units)
    |--------------------------------------------------------------------------
    |
    | From https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts
    | (checked 2026-11-26). A discounted credit top-up below this is granted
    | without Checkout. Unknown currencies use `min_charge_default`.
    | JPY/KRW are zero-decimal (50 = 50 yen); the rest are two-decimal.
    |
    */

    'min_charge_minor' => [
        'usd' => 50, 'aed' => 200, 'ars' => 50, 'aud' => 50, 'brl' => 50, 'cad' => 50, 'chf' => 50,
        'cop' => 50, 'czk' => 1500, 'dkk' => 250, 'eur' => 50, 'gbp' => 30, 'hkd' => 400, 'huf' => 17500,
        'idr' => 50, 'ils' => 50, 'inr' => 50, 'jpy' => 50, 'krw' => 50, 'mxn' => 1000, 'myr' => 200,
        'nok' => 300, 'nzd' => 50, 'php' => 50, 'pln' => 200, 'ron' => 200, 'rub' => 50, 'sek' => 300,
        'sgd' => 50, 'thb' => 1000, 'zar' => 50,
    ],

    'min_charge_default' => 50,

];
