<?php

return [
    'vapid' => [
        'subject' => env('VAPID_SUBJECT', 'mailto:admin@rahimaenterprise.com'),
        'public_key' => env('VAPID_PUBLIC_KEY', ''),
        'private_key' => env('VAPID_PRIVATE_KEY', ''),
    ],

    // 5-second HTTP timeout so push delivery never stalls user actions or cPanel PHP workers
    'timeout' => (int) env('WEBPUSH_TIMEOUT', 5),

    // Default push headers: high urgency + 24h TTL
    'ttl' => 86400,
    'urgency' => 'high',
];
