<?php

return [
    'enabled' => (bool) env('WEBPUSH_ENABLED', false),
    'vapid' => [
        'subject' => env('WEBPUSH_VAPID_SUBJECT'),
        'public_key' => env('WEBPUSH_VAPID_PUBLIC_KEY'),
        'private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY'),
        'key_id' => env('WEBPUSH_VAPID_KEY_ID', 'primary'),
    ],
    'previous_keys' => json_decode(env('WEBPUSH_PREVIOUS_KEYS', '{}'), true) ?: [],
    'queue' => 'webpush',
    'confirmation_queue' => 'webpush-confirmations',
    'confirmation_connection' => 'database',
    'batch_size' => 50,
    'max_devices' => 10,
    'binding_days' => 30,
    'ttl' => 3600,
    'challenge_ttl' => 300,
    'max_attempts' => 5,
    'http_timeout' => 10,
    'lease_seconds' => 60,
    'skip_read' => true,
    'allowed_hosts' => ['fcm.googleapis.com', 'updates.push.services.mozilla.com'],
    'allowed_suffixes' => ['push.apple.com', 'notify.windows.com'],
];
