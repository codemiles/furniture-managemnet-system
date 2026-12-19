<?php

return [
    'name' => env('COMPANY_NAME', 'RAHIMA ENTERPRISE'),
    'tagline' => env('COMPANY_TAGLINE', 'Furniture manufacturer & Interior design Creator'),
    'address' => env('COMPANY_ADDRESS', 'Shop No-24/32 Rupnagar R/A (Main Road), Mirpur, Dhaka-1216'),
    'phones' => env('COMPANY_PHONES', '01901090672, 01777251612'),
    'logo' => env('COMPANY_LOGO', 'public/images/logo.png'),

    /*
    |--------------------------------------------------------------------------
    | Invoice Terms & Conditions (Printed text only — editable)
    |--------------------------------------------------------------------------
    | Placeholders {COMPANY_PHONES} and {COMPANY_ADDRESS} are filled
    | automatically from the company details above.
    */
    'terms' => [
        'Advance deposit of the ordered product is non-refundable.',
        'If the delivery is not taken within 45 days, the order will be considered canceled.',
        'Furniture is handmade, so measurements and finishing may not be 100% machine-accurate.',
        'The actual color may vary slightly from the photo or sample.',
        'Due to natural weather changes, wood may slightly expand or shrink over time.',
        'For service, contact: {COMPANY_PHONES} · {COMPANY_ADDRESS}',
    ],
];
