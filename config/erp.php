<?php

return [
    'company_name' => env('ERP_COMPANY_NAME', 'Rahima Enterprise'),
    'company_tagline' => env('ERP_COMPANY_TAGLINE', 'Get your best choice'),
    'company_address' => env('ERP_COMPANY_ADDRESS', 'Showroom Address (Demo), Dhaka, Bangladesh'),
    'company_phone' => env('ERP_COMPANY_PHONE', '01700000000'),
    'whatsapp_number' => env('ERP_WHATSAPP_NUMBER', '8801700000000'),
    'logo_path' => public_path('images/logo.jpg'),
    'display_timezone' => env('ERP_DISPLAY_TIMEZONE', 'Asia/Dhaka'),

    'security' => [
        'staff_password_min_length' => 10,
        'super_admin_password_min_length' => 12,
        'math_challenge_ttl_seconds' => 120,
        'max_failed_attempts' => 5,
        'attempt_window_minutes' => 10,
        'lockout_minutes' => 15,
        'idle_timeout_minutes' => [
            'super_admin' => 30,
            'admin' => 30,
            'showroom_manager' => 30,
            'sales_manager' => 60,
            'factory_manager' => 60,
        ],
    ],

    'public_tracking' => [
        'search_rate_limit_per_minute' => 10,
    ],
];
