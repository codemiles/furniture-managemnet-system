<?php

return [
    'company_name' => env('COMPANY_NAME', env('ERP_COMPANY_NAME', 'RAHIMA ENTERPRISE')),
    'company_tagline' => env('COMPANY_TAGLINE', env('ERP_COMPANY_TAGLINE', 'Furniture manufacturer & Interior design Creator')),
    'company_address' => env('COMPANY_ADDRESS', env('ERP_COMPANY_ADDRESS', 'Shop No-24/32 Rupnagar R/A (Main Road), Mirpur, Dhaka-1216')),
    'company_phone' => env('COMPANY_PHONES', env('ERP_COMPANY_PHONE', '01901090672, 01777251612')),
    'whatsapp_number' => env('ERP_WHATSAPP_NUMBER', '8801901090672'),
    'logo_path' => public_path('images/logo.png'),
    'display_timezone' => env('ERP_DISPLAY_TIMEZONE', 'Asia/Dhaka'),

    'security' => [
        'staff_password_min_length' => 8,
        'super_admin_password_min_length' => 8,
        'math_challenge_ttl_seconds' => 120,
        'max_failed_attempts' => 5,
        'attempt_window_minutes' => 10,
        'lockout_minutes' => 15,
        'idle_timeout_minutes' => [
            'super_admin' => 43200,
            'admin' => 43200,
            'showroom_manager' => 43200,
            'sales_manager' => 43200,
            'factory_manager' => 43200,
        ],
    ],

    'public_tracking' => [
        'search_rate_limit_per_minute' => 10,
    ],

    'backup' => [
        'keep_db' => max(1, (int) env('BACKUP_KEEP_DB', 1)),
        'keep_files' => max(1, (int) env('BACKUP_KEEP_FILES', 1)),
    ],
];
